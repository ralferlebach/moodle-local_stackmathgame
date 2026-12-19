<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Service for backfilling and rebuilding question-map rows from quiz slots.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_stackmathgame\local\service;

use local_stackmathgame\game\quiz_configurator;
use xmldb_field;
use xmldb_table;

/**
 * Builds canonical local_stackmathgame_questionmap rows keyed by cmid.
 *
 * The service preserves existing per-slot configjson, nodekey, nodetype and
 * sortorder where possible, while backfilling cmid and refreshing question IDs
 * from the current quiz_slots schema.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class question_map_service {
    /**
     * Synchronise the map at most once per request (issue #27).
     *
     * Runtime paths - submit, navigation, prefetch, group resolution - would otherwise run the
     * full synchronisation several times in one answer. The quiz cannot change in the middle of a
     * request, so the first synchronisation of the request stands for the rest. The authoring
     * pages and the explicit "synchronise" action still call ensure_for_cmid() directly.
     *
     * @param int $cmid The quiz course-module ID.
     * @return array Summary counters of the synchronisation this request made.
     */
    public static function ensure_once(int $cmid): array {
        $cache = self::request_cache();
        $summary = $cache->get($cmid);
        if ($summary === false) {
            $summary = self::ensure_for_cmid($cmid);
            $cache->set($cmid, $summary);
        }
        return $summary;
    }

    /**
     * Forget which course-modules were synchronised in this request.
     *
     * @param int|null $cmid One course-module, or null for all.
     */
    public static function reset_request_cache(?int $cmid = null): void {
        $entries = \cache::make_from_params(\cache_store::MODE_REQUEST, 'local_stackmathgame', 'mapentries');
        $draws = \cache::make_from_params(\cache_store::MODE_REQUEST, 'local_stackmathgame', 'mapdraws');
        if ($cmid === null) {
            $draws->purge();
        } else {
            $draws->delete($cmid);
        }
        if ($cmid === null) {
            self::request_cache()->purge();
            self::view_cache()->purge();
            $entries->purge();
        } else {
            self::request_cache()->delete($cmid);
            self::view_cache()->delete($cmid);
            $entries->delete($cmid);
        }
    }

    /**
     * The question bank entry of each slot of an activity, as the quiz now is (issue #22).
     *
     * A scene's stored progress remembers the entry it was earned for; a slot that now holds a
     * different question - after a reorder or a replacement - does not inherit it.
     *
     * @param int $cmid The quiz course-module ID.
     * @return int[] Slot number => question bank entry id; empty when not a supported activity.
     */
    public static function entries_by_slot(int $cmid): array {
        $cache = \cache::make_from_params(\cache_store::MODE_REQUEST, 'local_stackmathgame', 'mapentries');
        $entries = $cache->get($cmid);
        if ($entries !== false) {
            return $entries;
        }
        try {
            $rows = self::view($cmid);
        } catch (\moodle_exception $e) {
            return [];
        }
        $byquestion = self::bank_entries(array_map(static fn($row) => (int)$row->questionid, $rows));
        $entries = [];
        foreach ($rows as $slot => $row) {
            if (isset($byquestion[(int)$row->questionid])) {
                $entries[(int)$slot] = (int)$byquestion[(int)$row->questionid];
            }
        }
        $cache->set($cmid, $entries);
        return $entries;
    }

    /**
     * The slot numbers the quiz has now, in order - with or without a fixed question.
     *
     * @param int $cmid The quiz course-module ID.
     * @return int[] Slot numbers; empty when the activity no longer exists.
     */
    public static function slot_numbers(int $cmid): array {
        try {
            return array_map('intval', array_keys(self::view($cmid)));
        } catch (\moodle_exception $e) {
            return [];
        }
    }

    /**
     * Whether a random slot of the quiz can draw a given question (issue #22).
     *
     * An attempt answering in a slot that is random today counts for that slot only if the question
     * it holds belongs to the slot's pool - the category (and, when the slot includes them, the
     * subcategories) the slot draws from. A question that sat in this slot as a fixed question
     * before the teacher made the slot random, and that the pool does not contain, is not a draw of
     * this slot: its progress is not attributed to it.
     *
     * @param int $cmid The quiz course-module ID.
     * @param int $slot The slot number.
     * @param int $qbe The question bank entry.
     * @return bool True when the slot is random and its pool contains the question.
     */
    public static function random_slot_draws(int $cmid, int $slot, int $qbe): bool {
        // Asked for every random slot whenever scenes are laid out (issue #22): answered once per
        // request, and forgotten with the rest of this request's map by reset_request_cache().
        $cache = \cache::make_from_params(\cache_store::MODE_REQUEST, 'local_stackmathgame', 'mapdraws');
        $known = $cache->get($cmid);
        $known = is_array($known) ? $known : [];
        if (!isset($known[$slot][$qbe])) {
            $known[$slot][$qbe] = self::random_slot_draws_uncached($cmid, $slot, $qbe);
            $cache->set($cmid, $known);
        }
        return $known[$slot][$qbe];
    }

    /**
     * random_slot_draws() without the memo.
     *
     * @param int $cmid The activity.
     * @param int $slot The random slot.
     * @param int $qbe The question bank entry.
     * @return bool True when the slot's pool holds the question.
     */
    private static function random_slot_draws_uncached(int $cmid, int $slot, int $qbe): bool {
        global $DB;

        if ($qbe <= 0 || !$DB->get_manager()->table_exists('question_set_references')) {
            return false;
        }
        $cm = get_coursemodule_from_id('quiz', $cmid, 0, false, IGNORE_MISSING);
        if (!$cm) {
            return false;
        }
        $filter = $DB->get_field_sql(
            "SELECT qsr.filtercondition
               FROM {quiz_slots} qs
               JOIN {question_set_references} qsr ON qsr.itemid = qs.id
                    AND qsr.component = 'mod_quiz' AND qsr.questionarea = 'slot'
              WHERE qs.quizid = :quizid AND qs.slot = :slot",
            ['quizid' => (int)$cm->instance, 'slot' => $slot]
        );
        if ($filter === false) {
            return false;
        }
        $condition = json_decode((string)$filter, true);
        $category = (array)($condition['filter']['category'] ?? []);
        $poolcats = array_map('intval', (array)($category['values'] ?? []));
        $withsub = !empty($category['filteroptions']['includesubcategories']);
        if (!$poolcats && !empty($condition['questioncategoryid'])) {
            // The shape before Moodle 4.3.
            $poolcats = [(int)$condition['questioncategoryid']];
            $withsub = !empty($condition['includingsubcategories']);
        }
        $catid = (int)$DB->get_field('question_bank_entries', 'questioncategoryid', ['id' => $qbe]);
        if (!$poolcats || $catid <= 0) {
            return false;
        }
        // Walk up from the question's category; stop at a pool category (a hit) or at the top.
        for ($depth = 0; $catid > 0 && $depth < 50; $depth++) {
            if (in_array($catid, $poolcats, true)) {
                return $depth === 0 || $withsub;
            }
            $catid = (int)$DB->get_field('question_categories', 'parent', ['id' => $catid]);
        }
        return false;
    }

    /**
     * The request-scoped computed map views (see view()).
     *
     * @return \cache The cache.
     */
    private static function view_cache(): \cache {
        return \cache::make_from_params(\cache_store::MODE_REQUEST, 'local_stackmathgame', 'mapview');
    }

    /**
     * The map as a synchronisation would leave it, computed without writing anything (issue #27).
     *
     * Read paths - the attempt page, prefetch, navigation, the authoring list on GET - use this.
     * It applies the same rules as ensure_for_cmid() (cards follow their question, duplicates
     * resolved, removed slots dropped), so what a reader sees is exactly what the next write will
     * store; only the explicit synchronisation, saving a card, a quiz structure change and the
     * answer submission write. Rows not stored yet have id 0.
     *
     * @param int $cmid The quiz course-module ID.
     * @return \stdClass[] Map rows by slot number, in slot order.
     */
    public static function view(int $cmid): array {
        $cache = self::view_cache();
        $rows = $cache->get($cmid);
        if ($rows !== false) {
            return $rows;
        }
        $config = quiz_configurator::get_plugin_config($cmid) ?? quiz_configurator::build_default($cmid);
        $plan = self::plan($cmid, $config);
        $rows = [];
        foreach ($plan['records'] as $slotnumber => $record) {
            $row = clone $record;
            $row->id = $plan['existing'][$slotnumber] ? (int)$plan['existing'][$slotnumber]->id : 0;
            $rows[$slotnumber] = $row;
        }
        $cache->set($cmid, $rows);
        return $rows;
    }

    /**
     * The request-scoped record of synchronised course-modules (a MUC request cache, which Moodle
     * also empties between unit tests).
     *
     * @return \cache The cache.
     */
    private static function request_cache(): \cache {
        return \cache::make_from_params(\cache_store::MODE_REQUEST, 'local_stackmathgame', 'mapsync');
    }

    /**
     * Ensure question-map rows exist and are canonical for one activity.
     *
     * @param int $cmid The quiz course-module ID.
     * @return array Summary counters.
     */
    public static function ensure_for_cmid(int $cmid): array {
        global $DB;

        $config = quiz_configurator::ensure_default($cmid);
        $plan = self::plan($cmid, $config);
        $now = time();

        $summary = [
            'cmid' => $cmid,
            'quizid' => $plan['quizid'],
            'created' => 0,
            'updated' => 0,
            'deleted' => 0,
            'backfilled' => 0,
            'slots' => count($plan['records']),
        ];

        if ($plan['deleteids']) {
            [$insql, $params] = $DB->get_in_or_equal($plan['deleteids'], SQL_PARAMS_NAMED);
            $DB->delete_records_select('local_stackmathgame_questionmap', 'id ' . $insql, $params);
            $summary['deleted'] += count($plan['deleteids']);
        }

        foreach ($plan['records'] as $slotnumber => $planned) {
            $existing = $plan['existing'][$slotnumber];
            $record = clone $planned;
            $record->timemodified = $now;
            if ($existing) {
                $needsupdate = false;
                foreach ((array)$record as $field => $value) {
                    if ($field === 'timemodified') {
                        continue;
                    }
                    $existingvalue = $existing->{$field} ?? null;
                    if ((string)$existingvalue !== (string)$value) {
                        $needsupdate = true;
                        break;
                    }
                }
                if ($needsupdate || empty($existing->cmid)) {
                    $record->id = (int)$existing->id;
                    $DB->update_record('local_stackmathgame_questionmap', $record);
                    $summary['updated']++;
                    if (empty($existing->cmid)) {
                        $summary['backfilled']++;
                    }
                }
                continue;
            }

            $record->timecreated = $now;
            $DB->insert_record('local_stackmathgame_questionmap', $record);
            $summary['created']++;
        }

        // What this request computed or cached before the write is stale now.
        self::view_cache()->delete($cmid);
        \cache::make_from_params(\cache_store::MODE_REQUEST, 'local_stackmathgame', 'mapentries')->delete($cmid);
        return $summary;
    }

    /**
     * Work out what the map of an activity should be, without writing.
     *
     * @param int $cmid The quiz course-module ID.
     * @param \stdClass $config The activity's game configuration (stored or default).
     * @return array quizid, deleteids, records (slot => row without id/timestamps), existing
     *     (slot => stored row or null).
     */
    private static function plan(int $cmid, \stdClass $config): array {
        $cm = quiz_configurator::get_supported_cm($cmid);
        $quizid = (int)$cm->instance;
        $slots = self::get_quiz_slot_records($quizid);
        $existingrows = self::get_existing_rows($cmid, $quizid);
        $hasquizid = self::questionmap_has_field('quizid');

        $byslot = [];
        $deleteids = [];
        $validslots = array_keys($slots);
        foreach ($existingrows as $row) {
            $slotnumber = (int)$row->slotnumber;
            if (!in_array($slotnumber, $validslots, true)) {
                $deleteids[] = (int)$row->id;
                continue;
            }
            if (!array_key_exists($slotnumber, $byslot)) {
                $byslot[$slotnumber] = $row;
                continue;
            }

            if (self::is_better_row($row, $byslot[$slotnumber], $cmid)) {
                $deleteids[] = (int)$byslot[$slotnumber]->id;
                $byslot[$slotnumber] = $row;
            } else {
                $deleteids[] = (int)$row->id;
            }
        }

        // Every old row counts, also those of slots the quiz no longer has: when a question is
        // removed, the ones behind it move up and their cards sit on slot numbers now gone.
        $oldrows = $byslot;
        foreach ($existingrows as $row) {
            if (!isset($oldrows[(int)$row->slotnumber])) {
                $oldrows[(int)$row->slotnumber] = $row;
            }
        }
        $cards = self::cards_following_questions($oldrows, $slots);

        $records = [];
        $existing = [];
        foreach ($slots as $slotnumber => $slot) {
            $current = $byslot[$slotnumber] ?? null;
            $nodekey = $current && !empty($current->nodekey)
                ? (string)$current->nodekey
                : 'slot_' . $slotnumber;
            $nodetype = $current && !empty($current->nodetype)
                ? (string)$current->nodetype
                : 'question';
            $sortorder = $current ? (int)$current->sortorder : $slotnumber;
            if ($sortorder <= 0) {
                $sortorder = $slotnumber;
            }
            $designid = $current && isset($current->designid)
                ? (int)$current->designid
                : (int)($config->designid ?? 0);
            if ($designid <= 0) {
                $designid = null;
            }

            $record = (object)[
                'cmid' => $cmid,
                'questionid' => (int)$slot->questionid,
                'slotnumber' => $slotnumber,
                'designid' => $designid,
                'nodekey' => $nodekey,
                'nodetype' => $nodetype,
                'sortorder' => $sortorder,
                'configjson' => $cards[$slotnumber],
            ];
            if ($hasquizid) {
                $record->quizid = $quizid;
            }
            $records[$slotnumber] = $record;
            $existing[$slotnumber] = $current;
        }

        return ['quizid' => $quizid, 'deleteids' => $deleteids, 'records' => $records, 'existing' => $existing];
    }

    /**
     * The direction card each slot gets after the quiz changed (issue #1, policy of issue #22).
     *
     * A card belongs to its question, not to the position it happens to have: when a teacher
     * inserts, removes or reorders questions, the card moves with its question. "Its question" is
     * the question bank entry, so a new version of the same question keeps its card. A slot whose
     * question is new to the quiz gets the default card - never the card of the question that
     * used to sit there. Jump targets are moved along with the questions they point at; a target
     * whose question left the quiz is kept as it was and reported by the flow page's validation.
     *
     * Progress is a different matter: it records what a player did in an attempt's slot, and
     * attempts keep their own question layout, so it is not moved (see profile_service).
     *
     * @param array $byslot Existing map rows by old slot number, removed slots included.
     * @param array $slots The quiz's slot records by slot number (questionid).
     * @return array Slot number => configjson for the new layout.
     */
    private static function cards_following_questions(array $byslot, array $slots): array {
        $defaults = json_encode(slot_config_schema::defaults(), JSON_UNESCAPED_UNICODE);
        $questionids = array_filter(array_merge(
            array_map(static fn($row) => (int)$row->questionid, $byslot),
            array_map(static fn($slot) => (int)$slot->questionid, $slots)
        ));
        $entries = self::bank_entries($questionids);
        $entryof = static fn(int $questionid): int => (int)($entries[$questionid] ?? -$questionid);

        // Old slot => entry, and entry => old card.
        $oldentry = [];
        $cardbyentry = [];
        foreach ($byslot as $oldslot => $row) {
            $entry = $entryof((int)$row->questionid);
            $oldentry[(int)$oldslot] = $entry;
            if (!isset($cardbyentry[$entry]) && !empty($row->configjson)) {
                $cardbyentry[$entry] = (string)$row->configjson;
            }
        }
        // Entry => new slot, for moving jump targets.
        $newslotofentry = [];
        foreach ($slots as $slotnumber => $slot) {
            $newslotofentry[$entryof((int)$slot->questionid)] = (int)$slotnumber;
        }

        $result = [];
        foreach ($slots as $slotnumber => $slot) {
            $entry = $entryof((int)$slot->questionid);
            $json = $cardbyentry[$entry] ?? null;
            if ($json === null) {
                $result[$slotnumber] = $defaults;
                continue;
            }
            $card = json_decode($json, true);
            if (is_array($card) && !empty($card['branching']) && is_array($card['branching'])) {
                foreach ($card['branching'] as $outcome => $rule) {
                    $target = (int)($rule['target'] ?? 0);
                    if (($rule['mode'] ?? '') !== 'slot' || $target <= 0 || !isset($oldentry[$target])) {
                        continue;
                    }
                    $moved = $newslotofentry[$oldentry[$target]] ?? null;
                    if ($moved !== null && $moved !== $target) {
                        $card['branching'][$outcome]['target'] = $moved;
                    }
                }
                $json = json_encode($card, JSON_UNESCAPED_UNICODE);
            }
            $result[$slotnumber] = $json;
        }
        return $result;
    }

    /**
     * The question bank entry of each question, where the schema has entries.
     *
     * @param int[] $questionids Question ids.
     * @return array Question id => entry id.
     */
    private static function bank_entries(array $questionids): array {
        global $DB;

        $questionids = array_values(array_unique(array_filter($questionids)));
        if (!$questionids || !$DB->get_manager()->table_exists('question_versions')) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($questionids, SQL_PARAMS_NAMED);
        return array_map('intval', $DB->get_records_select_menu(
            'question_versions',
            "questionid {$insql}",
            $params,
            '',
            'questionid, questionbankentryid'
        ));
    }

    /**
     * Rebuild question-map rows for multiple activities.
     *
     * When $cmids is empty, all configured activities from local_stackmathgame
     * are rebuilt.
     *
     * @param int[] $cmids Optional course-module IDs.
     * @return array Summary with totals and per-cmid entries.
     */
    public static function rebuild_all(array $cmids = []): array {
        global $DB;

        if (empty($cmids)) {
            $cmids = array_map(
                'intval',
                $DB->get_fieldset_select('local_stackmathgame', 'cmid', 'cmid > 0', [])
            );
        }

        $cmids = array_values(array_unique(array_filter($cmids)));
        sort($cmids);

        $summary = [
            'activities' => 0,
            'created' => 0,
            'updated' => 0,
            'deleted' => 0,
            'backfilled' => 0,
            'slots' => 0,
            'results' => [],
        ];

        foreach ($cmids as $cmid) {
            $result = self::ensure_for_cmid((int)$cmid);
            $summary['activities']++;
            $summary['created'] += (int)$result['created'];
            $summary['updated'] += (int)$result['updated'];
            $summary['deleted'] += (int)$result['deleted'];
            $summary['backfilled'] += (int)$result['backfilled'];
            $summary['slots'] += (int)$result['slots'];
            $summary['results'][] = $result;
        }

        return $summary;
    }

    /**
     * Return quiz slot rows with schema-aware question IDs.
     *
     * @param int $quizid The quiz instance ID.
     * @return array<int, \stdClass> Rows keyed by slotnumber.
     */
    public static function get_quiz_slot_records(int $quizid): array {
        global $DB;

        if (self::uses_question_reference_schema()) {
            $sql = 'SELECT slot.id, slot.slot AS slotnumber, COALESCE(qv.questionid, 0) AS questionid'
                . ' FROM {quiz_slots} slot'
                . ' LEFT JOIN {question_references} qr'
                . '   ON qr.component = :component'
                . '  AND qr.questionarea = :questionarea'
                . '  AND qr.itemid = slot.id'
                . ' LEFT JOIN {question_versions} qv'
                . '   ON qv.questionbankentryid = qr.questionbankentryid'
                . '  AND ('
                . '       (qr.version IS NOT NULL AND qv.version = qr.version)'
                . '       OR'
                . '       (qr.version IS NULL AND qv.version = ('
                . '            SELECT MAX(qv2.version)'
                . '              FROM {question_versions} qv2'
                . '             WHERE qv2.questionbankentryid = qr.questionbankentryid'
                . '       ))'
                . '  )'
                . ' WHERE slot.quizid = :quizid'
                . ' ORDER BY slot.slot ASC';
            $records = $DB->get_records_sql($sql, [
                'component' => 'mod_quiz',
                'questionarea' => 'slot',
                'quizid' => $quizid,
            ]);
        } else {
            $questionfield = self::get_quiz_slot_question_field();
            $sql = 'SELECT id, slot AS slotnumber, ' . $questionfield . ' AS questionid'
                . ' FROM {quiz_slots}'
                . ' WHERE quizid = ?'
                . ' ORDER BY slot ASC';
            $records = $DB->get_records_sql($sql, [$quizid]);
        }

        $byslot = [];
        foreach ($records as $record) {
            $byslot[(int)$record->slotnumber] = $record;
        }
        return $byslot;
    }

    /**
     * Return whether local_stackmathgame_questionmap has a given field.
     *
     * @param string $fieldname The field name.
     * @return bool True when the field exists.
     */
    public static function questionmap_has_field(string $fieldname): bool {
        global $DB;

        static $cache = [];
        if (array_key_exists($fieldname, $cache)) {
            return $cache[$fieldname];
        }

        $table = new xmldb_table('local_stackmathgame_questionmap');
        $field = new xmldb_field($fieldname);
        $cache[$fieldname] = $DB->get_manager()->field_exists($table, $field);
        return $cache[$fieldname];
    }

    /**
     * Return the slot field that stores the question reference in quiz_slots.
     *
     * @return string SQL-safe field name, or 0 fallback when unavailable.
     */
    public static function get_quiz_slot_question_field(): string {
        global $DB;

        $manager = $DB->get_manager();
        $table = new xmldb_table('quiz_slots');

        if ($manager->field_exists($table, new xmldb_field('question'))) {
            return 'question';
        }
        if ($manager->field_exists($table, new xmldb_field('questionid'))) {
            return 'questionid';
        }
        return '0';
    }


    /**
     * Determine whether quiz slot question IDs must be resolved via references.
     *
     * Moodle 4.x removed quiz_slots.questionid and stores the mapping through
     * question_references/question_versions instead.
     *
     * @return bool True when the reference schema should be used.
     */
    private static function uses_question_reference_schema(): bool {
        global $DB;

        if (self::get_quiz_slot_question_field() !== '0') {
            return false;
        }

        $manager = $DB->get_manager();
        return $manager->table_exists(new xmldb_table('question_references'))
            && $manager->table_exists(new xmldb_table('question_versions'));
    }

    /**
     * Load existing question-map rows relevant for the activity.
     *
     * @param int $cmid The course-module ID.
     * @param int $quizid The quiz instance ID.
     * @return array<int, \stdClass> Record list.
     */
    private static function get_existing_rows(int $cmid, int $quizid): array {
        global $DB;

        $conditions = [];
        $params = [];
        if (self::questionmap_has_field('cmid')) {
            $conditions[] = 'cmid = :cmid';
            $params['cmid'] = $cmid;
        }
        if (self::questionmap_has_field('quizid')) {
            $conditions[] = 'quizid = :quizid';
            $params['quizid'] = $quizid;
        }
        if (!$conditions) {
            return [];
        }

        $sql = implode(' OR ', $conditions);
        return $DB->get_records_select('local_stackmathgame_questionmap', $sql, $params, 'slotnumber ASC, id ASC');
    }

    /**
     * Decide which duplicate row should be retained for a slot.
     *
     * @param \stdClass $candidate The candidate row.
     * @param \stdClass $current The currently selected row.
     * @param int $cmid The canonical course-module ID.
     * @return bool True when the candidate should replace the current row.
     */
    private static function is_better_row(\stdClass $candidate, \stdClass $current, int $cmid): bool {
        $candidatecmid = (int)($candidate->cmid ?? 0);
        $currentcmid = (int)($current->cmid ?? 0);

        if ($candidatecmid === $cmid && $currentcmid !== $cmid) {
            return true;
        }
        if ($candidatecmid !== $cmid && $currentcmid === $cmid) {
            return false;
        }
        if (!empty($candidate->configjson) && empty($current->configjson)) {
            return true;
        }
        return (int)$candidate->id < (int)$current->id;
    }
}
