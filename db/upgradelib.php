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
 * Helpers shared by more than one upgrade step.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Add the cmid column to the question map, backfill it from quizid, and index it.
 *
 * Two upgrade steps needed exactly this, and the block was copied between them - forty
 * duplicated lines, which PHPCPD reports and which is worse than it looks: a fix applied to one
 * copy leaves the other wrong, and only sites upgrading across the other version notice.
 *
 * The whole routine is idempotent, which is what makes sharing it safe: every write is guarded
 * by an existence check, so running it twice changes nothing the second time.
 *
 * @return void
 */
function local_stackmathgame_upgrade_questionmap_cmid(): void {
    global $DB;

    $dbman = $DB->get_manager();
    $table = new xmldb_table('local_stackmathgame_questionmap');
    $cmidfield = new xmldb_field('cmid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'id');
    $quizidfield = new xmldb_field('quizid');
    $cmidslotindex = new xmldb_index('lsmg_qmap_cmid_slot_uix', XMLDB_INDEX_UNIQUE, ['cmid', 'slotnumber']);
    $cmidnodeindex = new xmldb_index('lsmg_qmap_cmid_node_uix', XMLDB_INDEX_UNIQUE, ['cmid', 'nodekey']);
    $cmidtypeindex = new xmldb_index('lsmg_qmap_cmid_type_ix', XMLDB_INDEX_NOTUNIQUE, ['cmid', 'nodetype']);

    if (!$dbman->table_exists($table)) {
        return;
    }

    if (!$dbman->field_exists($table, $cmidfield)) {
        $dbman->add_field($table, $cmidfield);
    }

    if ($dbman->field_exists($table, $cmidfield) && $dbman->field_exists($table, $quizidfield)) {
        $rows = $DB->get_records_select(
            'local_stackmathgame_questionmap',
            'cmid IS NULL OR cmid = 0',
            [],
            '',
            'id, quizid, cmid'
        );
        foreach ($rows as $row) {
            if (empty($row->quizid)) {
                continue;
            }
            $cm = get_coursemodule_from_instance('quiz', (int)$row->quizid, 0, false, IGNORE_MISSING);
            if ($cm) {
                $DB->set_field('local_stackmathgame_questionmap', 'cmid', (int)$cm->id, ['id' => $row->id]);
            }
        }
    }

    if (!$dbman->field_exists($table, $cmidfield)) {
        return;
    }
    if (!$dbman->index_exists($table, $cmidslotindex)) {
        $dbman->add_index($table, $cmidslotindex);
    }
    if (!$dbman->index_exists($table, $cmidnodeindex)) {
        $dbman->add_index($table, $cmidnodeindex);
    }
    if (!$dbman->index_exists($table, $cmidtypeindex)) {
        $dbman->add_index($table, $cmidtypeindex);
    }
}

/**
 * Keep one configuration row per course module before the unique cmid index is added.
 *
 * The most recently modified row stays, because it holds what a teacher saved last.
 *
 * @return void
 */
function local_stackmathgame_upgrade_dedupe_config_cmid(): void {
    global $DB;

    $dupes = $DB->get_records_sql(
        'SELECT cmid, COUNT(1) AS n
           FROM {local_stackmathgame}
       GROUP BY cmid
         HAVING COUNT(1) > 1'
    );
    foreach ($dupes as $dupe) {
        $rows = $DB->get_records(
            'local_stackmathgame',
            ['cmid' => $dupe->cmid],
            'timemodified DESC, id DESC',
            'id'
        );
        array_shift($rows);
        if ($rows) {
            $DB->delete_records_list('local_stackmathgame', 'id', array_keys($rows));
        }
    }
}

/**
 * Remove session keys from answer payloads already written to the event log.
 *
 * Up to 2026090250 submit_answer logged the whole request as a list of values - the field names
 * were dropped by array_values() - and the browser sent its session key with every answer, so
 * every logged submission contains one (re-audit N01). Looking for a "sesskey" key therefore finds
 * nothing; the rule has to recognise the value itself.
 *
 * The rule, applied to the "answers" entry of every answer_submitted payload:
 *  - a list of plain values: every value that has the shape of a Moodle session key - exactly ten
 *    characters from [A-Za-z0-9], which is what random_string(10) in sesskey() produces - is
 *    removed. That can also remove a genuine answer of the same shape; this is accepted, because
 *    the authoritative copy of every answer is the question attempt step, and keeping a credential
 *    is the worse error.
 *  - a list of name/value pairs: every pair named "sesskey" is removed.
 *  - a map: the "sesskey" key is removed.
 * A payload that was changed is marked with "sesskeyredacted": 1. Nothing else is touched, and
 * running the routine again changes nothing.
 *
 * @return int The number of event log rows rewritten.
 */
function local_stackmathgame_redact_eventlog_sesskeys(): int {
    global $DB;

    $like = $DB->sql_like('payloadjson', ':needle');
    $rows = $DB->get_recordset_select(
        'local_stackmathgame_eventlog',
        "eventtype = :eventtype AND $like",
        ['eventtype' => 'answer_submitted', 'needle' => '%"answers"%'],
        'id ASC',
        'id, payloadjson'
    );
    $changed = 0;
    foreach ($rows as $row) {
        $payload = json_decode((string)$row->payloadjson, true);
        if (!is_array($payload) || !isset($payload['answers']) || !is_array($payload['answers'])) {
            continue;
        }
        $answers = local_stackmathgame_redact_sesskey_values($payload['answers']);
        if ($answers === $payload['answers']) {
            continue;
        }
        $payload['answers'] = $answers;
        $payload['sesskeyredacted'] = 1;
        $DB->set_field(
            'local_stackmathgame_eventlog',
            'payloadjson',
            json_encode($payload, JSON_UNESCAPED_UNICODE),
            ['id' => (int)$row->id]
        );
        $changed++;
    }
    $rows->close();
    return $changed;
}

/**
 * Apply the session key rule of local_stackmathgame_redact_eventlog_sesskeys() to one list.
 *
 * @param array $answers The logged "answers" entry.
 * @return array The entry without anything that is or looks like a session key.
 */
function local_stackmathgame_redact_sesskey_values(array $answers): array {
    $islist = array_keys($answers) === range(0, count($answers) - 1);
    if (!$islist) {
        unset($answers['sesskey']);
        return $answers;
    }
    $kept = [];
    foreach ($answers as $entry) {
        if (is_array($entry)) {
            if ((string)($entry['name'] ?? '') === 'sesskey') {
                continue;
            }
        } else if (is_scalar($entry) && preg_match('/^[A-Za-z0-9]{10}$/', (string)$entry)) {
            continue;
        }
        $kept[] = $entry;
    }
    return $kept;
}

/**
 * Withdraw the label-creation right that earlier releases gave editing teachers by default.
 *
 * Up to 2026090222 the capability definition granted local/stackmathgame:managelabels to the
 * editingteacher archetype. Moodle keeps a role's capabilities when only the default in
 * db/access.php changes, so every site installed before then still lets each editing teacher add
 * to the site-wide label namespace - the opposite of the documented model (issue #8).
 *
 * Only the old default is withdrawn: an ALLOW in the system context on a role whose archetype is
 * editingteacher. Grants a site made deliberately elsewhere - on other roles, or as an override in
 * a category, course or activity - are left alone and listed, so an administrator can review them.
 *
 * @return array Two lists of strings: 'withdrawn' and 'kept', for the upgrade log.
 */
function local_stackmathgame_upgrade_withdraw_teacher_managelabels(): array {
    global $DB;

    $capability = 'local/stackmathgame:managelabels';
    $systemid = \context_system::instance()->id;
    $report = ['withdrawn' => [], 'kept' => []];

    $teacherroles = $DB->get_records('role', ['archetype' => 'editingteacher'], '', 'id, shortname');
    foreach ($teacherroles as $role) {
        $default = $DB->get_record('role_capabilities', [
            'roleid' => $role->id,
            'capability' => $capability,
            'contextid' => $systemid,
        ]);
        if ($default && (int)$default->permission === CAP_ALLOW) {
            unassign_capability($capability, (int)$role->id, $systemid);
            $report['withdrawn'][] = $role->shortname;
        }
    }
    // The old default and a site's deliberate ALLOW on such a role look the same in the database,
    // so the upgrade cannot tell them apart and withdraws both (issue #8). What it withdrew is
    // kept, and the plugin's settings page lists it, so a site that had meant it grants it again
    // knowingly rather than finding out from a teacher.
    if ($report['withdrawn']) {
        $previous = json_decode((string)get_config('local_stackmathgame', 'managelabelswithdrawn'), true) ?: [];
        set_config('managelabelswithdrawn', json_encode([
            'roles' => array_values(array_unique(array_merge((array)($previous['roles'] ?? []), $report['withdrawn']))),
            'time' => time(),
        ]), 'local_stackmathgame');
    }

    $remaining = $DB->get_records_select(
        'role_capabilities',
        'capability = :cap AND permission = :allow',
        ['cap' => $capability, 'allow' => CAP_ALLOW]
    );
    foreach ($remaining as $grant) {
        $role = $DB->get_record('role', ['id' => $grant->roleid], 'shortname, archetype');
        // The current default - managers, site-wide - is not a decision anybody needs to review.
        if ((int)$grant->contextid === $systemid && $role && $role->archetype === 'manager') {
            continue;
        }
        $report['kept'][] = ($role ? $role->shortname : '?') . '@context' . (int)$grant->contextid;
    }
    return $report;
}


/**
 * Move each profile's scenes from bare slot numbers to their activity (issue #22).
 *
 * Until 2026090254 a profile kept its scenes in progressjson.slots, keyed by slot number alone -
 * and a profile belongs to a label that several quizzes can share, so slot 3 of one quiz and
 * slot 3 of another were the same entry. They now live in progressjson.activities.<cmid>.slots.
 *
 * Old entries carry no quiz, so they are attributed only on evidence (issue #22, AK04):
 *  - exactly one quiz of the label holds attempts by the player: the entries are that quiz's;
 *  - several do, or none does: the entries cannot be told apart and are not attributed. The
 *    quiz last played (lastquizid) is not evidence enough - an active scene is a solve the
 *    navigation and the rewards rely on, and a wrong guess hands out solves for questions the
 *    player never answered there.
 * Whatever was not attributed is kept, unread, under legacyslots, and every profile touched gets
 * a line in progressjson.migrations saying what was done, so a teacher or administrator can trace
 * a missing or doubtful scene back to this step. Players replay such scenes; nothing is paid twice
 * because the totals already earned are left as they are.
 *
 * Idempotent: a profile without progressjson.slots is left alone.
 *
 * @return array Counts: moved (one quiz), guessed (always 0 since 2026090258), kept (unattributed).
 */
function local_stackmathgame_upgrade_scope_progress_by_activity(): array {
    global $DB;

    $report = ['moved' => 0, 'guessed' => 0, 'kept' => 0];
    $like = $DB->sql_like('progressjson', ':needle');
    $rs = $DB->get_recordset_select(
        'local_stackmathgame_profile',
        $like,
        ['needle' => '%"slots"%'],
        'id',
        'id, userid, labelid, lastquizid, progressjson'
    );
    foreach ($rs as $profile) {
        $progress = json_decode((string)$profile->progressjson, true);
        if (!is_array($progress) || !array_key_exists('slots', $progress)) {
            continue;
        }
        $legacy = is_array($progress['slots']) ? $progress['slots'] : [];
        unset($progress['slots']);

        $candidates = array_map('intval', $DB->get_fieldset_sql(
            "SELECT DISTINCT c.cmid
               FROM {local_stackmathgame} c
               JOIN {course_modules} cm ON cm.id = c.cmid
               JOIN {modules} m ON m.id = cm.module AND m.name = :modname
               JOIN {quiz_attempts} qa ON qa.quiz = cm.instance AND qa.userid = :userid
              WHERE c.labelid = :labelid
           ORDER BY c.cmid",
            ['modname' => 'quiz', 'userid' => $profile->userid, 'labelid' => $profile->labelid]
        ));

        $target = 0;
        $how = 'kept';
        if (count($candidates) === 1) {
            $target = $candidates[0];
            $how = 'moved';
        }

        if ($legacy && $target) {
            $key = (string)$target;
            $current = (array)($progress['activities'][$key]['slots'] ?? []);
            // Entries already written in the new shape are newer than the old ones: they win.
            $progress['activities'][$key]['slots'] = array_replace($legacy, $current);
        }
        if ($legacy && $how !== 'moved') {
            $progress['legacyslots'] = $legacy;
        }
        $progress['migrations'][] = [
            'step' => 'scope_progress_by_activity',
            'version' => 2026090254,
            'time' => time(),
            'entries' => count($legacy),
            'result' => $legacy ? $how : 'empty',
            'target' => $target,
            'candidates' => $candidates,
        ];
        $DB->set_field(
            'local_stackmathgame_profile',
            'progressjson',
            json_encode($progress, JSON_UNESCAPED_UNICODE),
            ['id' => $profile->id]
        );
        if ($legacy) {
            $report[$how]++;
        }
    }
    $rs->close();
    return $report;
}

/**
 * Withdraw scene entries the 2026090254 migration attributed without evidence (issue #22, AK04).
 *
 * That step gave a profile's old, quiz-less entries to the quiz last played when several quizzes
 * of the label held attempts ("guessed"), and also when none did (recorded as "moved" with no
 * candidates). Both are now refused by the migration itself; this repairs profiles it already
 * changed. Nothing is reconstructed:
 *  - "guessed": the original entries were kept under legacyslots. An active entry still equal to
 *    its legacy copy came from the guess and is withdrawn; one that differs was written by play
 *    since and stays.
 *  - "moved" without candidates: no copy was kept. The player had no attempt on any quiz of the
 *    label, so an entry can only be genuine if the player has attempted the target quiz since.
 *    Without such an attempt the entries are moved to legacyslots; with one they stay and the
 *    profile is marked "unverifiable".
 * Scores, XP and currencies already earned are not changed. Each profile touched gets a line in
 * progressjson.migrations. Idempotent: a profile that has the line is left alone.
 *
 * @return array Counts: withdrawn (entries), profiles (changed), unverifiable (profiles left as they were).
 */
function local_stackmathgame_upgrade_withdraw_guessed_progress(): array {
    global $DB;

    $report = ['withdrawn' => 0, 'profiles' => 0, 'unverifiable' => 0];
    $like = $DB->sql_like('progressjson', ':needle');
    $rs = $DB->get_recordset_select(
        'local_stackmathgame_profile',
        $like,
        ['needle' => '%scope_progress_by_activity%'],
        'id',
        'id, userid, progressjson'
    );
    foreach ($rs as $profile) {
        $progress = json_decode((string)$profile->progressjson, true);
        if (!is_array($progress) || empty($progress['migrations']) || !is_array($progress['migrations'])) {
            continue;
        }
        $steps = array_column($progress['migrations'], 'step');
        if (in_array('withdraw_guessed_progress', $steps, true)) {
            continue;
        }
        $origin = null;
        foreach ($progress['migrations'] as $line) {
            if (($line['step'] ?? '') === 'scope_progress_by_activity') {
                $origin = $line;
            }
        }
        $result = (string)($origin['result'] ?? '');
        $target = (int)($origin['target'] ?? 0);
        $unproven = $result === 'guessed' || ($result === 'moved' && empty($origin['candidates']));
        if (!$origin || !$unproven || $target <= 0) {
            continue;
        }
        $key = (string)$target;
        $active = (array)($progress['activities'][$key]['slots'] ?? []);
        $legacy = (array)($progress['legacyslots'] ?? []);
        $withdrawn = [];
        $outcome = 'withdrawn';
        if ($result === 'guessed') {
            foreach ($legacy as $slot => $entry) {
                if (array_key_exists($slot, $active) && $active[$slot] == $entry) {
                    unset($active[$slot]);
                    $withdrawn[] = (string)$slot;
                }
            }
        } else {
            $attempted = $DB->record_exists_sql(
                "SELECT 1
                   FROM {course_modules} cm
                   JOIN {quiz_attempts} qa ON qa.quiz = cm.instance AND qa.userid = :userid
                  WHERE cm.id = :cmid",
                ['userid' => $profile->userid, 'cmid' => $target]
            );
            if ($attempted) {
                $outcome = 'unverifiable';
            } else {
                foreach ($active as $slot => $entry) {
                    $legacy[$slot] = $legacy[$slot] ?? $entry;
                    $withdrawn[] = (string)$slot;
                }
                $active = [];
            }
        }
        if ($withdrawn) {
            if ($active) {
                $progress['activities'][$key]['slots'] = $active;
            } else {
                unset($progress['activities'][$key]['slots']);
                if (empty($progress['activities'][$key])) {
                    unset($progress['activities'][$key]);
                }
            }
            $progress['legacyslots'] = $legacy;
        }
        $progress['migrations'][] = [
            'step' => 'withdraw_guessed_progress',
            'version' => 2026090258,
            'time' => time(),
            'from' => $result,
            'target' => $target,
            'withdrawn' => $withdrawn,
            'result' => $outcome,
        ];
        $DB->set_field(
            'local_stackmathgame_profile',
            'progressjson',
            json_encode($progress, JSON_UNESCAPED_UNICODE),
            ['id' => $profile->id]
        );
        $report['withdrawn'] += count($withdrawn);
        $report['profiles']++;
        if ($outcome === 'unverifiable') {
            $report['unverifiable']++;
        }
    }
    $rs->close();
    return $report;
}

/**
 * Give every scene entry without a question identity the question now in its slot (issue #22).
 *
 * Scenes are identified by the question bank entry they were earned for ("qbe"); entries written
 * before that was recorded carry none. They are attributed to the question the quiz holds in that
 * slot at upgrade time. That is a guess where the question was replaced or the quiz reordered
 * before the entry's upgrade; local_stackmathgame_upgrade_attribute_scene_qbe() (2026121600)
 * re-decides every entry given a qbe here from the player's attempts (issue #22, AK04).
 * Entries of slots the quiz no longer has, of random slots and of deleted activities are left as
 * they are: scene_slots() does not count them. Scores, XP and currencies are not changed. Each
 * profile touched gets a line in progressjson.migrations; the step is idempotent.
 *
 * @return array Counts: entries (given a qbe), profiles (changed).
 */
function local_stackmathgame_upgrade_backfill_scene_qbe(): array {
    global $DB;

    $report = ['entries' => 0, 'profiles' => 0];
    $layouts = [];
    $layout = static function (int $cmid) use ($DB, &$layouts): array {
        if (!array_key_exists($cmid, $layouts)) {
            $layouts[$cmid] = [];
            $rows = $DB->get_records_sql(
                "SELECT qs.slot, qr.questionbankentryid
                   FROM {course_modules} cm
                   JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
                   JOIN {quiz_slots} qs ON qs.quizid = cm.instance
                   JOIN {question_references} qr ON qr.itemid = qs.id
                        AND qr.component = 'mod_quiz' AND qr.questionarea = 'slot'
                  WHERE cm.id = :cmid",
                ['cmid' => $cmid]
            );
            foreach ($rows as $row) {
                $layouts[$cmid][(int)$row->slot] = (int)$row->questionbankentryid;
            }
        }
        return $layouts[$cmid];
    };
    $like = $DB->sql_like('progressjson', ':needle');
    $rs = $DB->get_recordset_select('local_stackmathgame_profile', $like, ['needle' => '%"activities"%'], 'id', 'id, progressjson');
    foreach ($rs as $profile) {
        $progress = json_decode((string)$profile->progressjson, true);
        if (!is_array($progress) || empty($progress['activities']) || !is_array($progress['activities'])) {
            continue;
        }
        if (in_array('backfill_scene_qbe', array_column((array)($progress['migrations'] ?? []), 'step'), true)) {
            continue;
        }
        $given = [];
        foreach ($progress['activities'] as $cmid => $activity) {
            foreach ((array)($activity['slots'] ?? []) as $slot => $entry) {
                if (!is_array($entry) || !empty($entry['qbe'])) {
                    continue;
                }
                $qbe = $layout((int)$cmid)[(int)$slot] ?? 0;
                if ($qbe) {
                    $progress['activities'][$cmid]['slots'][$slot]['qbe'] = $qbe;
                    $given[] = $cmid . ':' . $slot;
                }
            }
        }
        if (!$given) {
            continue;
        }
        $progress['migrations'][] = [
            'step' => 'backfill_scene_qbe',
            'version' => 2026121500,
            'time' => time(),
            'given' => $given,
        ];
        $DB->set_field(
            'local_stackmathgame_profile',
            'progressjson',
            json_encode($progress, JSON_UNESCAPED_UNICODE),
            ['id' => $profile->id]
        );
        $report['entries'] += count($given);
        $report['profiles']++;
    }
    $rs->close();
    return $report;
}

/**
 * Give scene entries without a proven question identity the question the player's attempts prove,
 * and keep the others apart (issue #22, AK04).
 *
 * Which question a scene entry was earned for cannot be read from its slot number: before the
 * entry was written the teacher may have replaced the question or reordered the quiz. The
 * 2026121500 step nevertheless gave every entry without "qbe" the question in its slot at upgrade
 * time. This step replaces that guess with evidence:
 *
 * - Candidates are entries without qbe, and entries the 2026121500 step gave a qbe ("given" in its
 *   migration line) that were not written by a submission since (lastsubmitted before that step).
 * - Evidence is the player's own attempts at the activity: the question bank entries of the
 *   questions those attempts hold in that slot. One entry among them is proof. Several are proof
 *   only when the scene was solved and exactly one of them was answered right in some attempt.
 * - Proven: the entry gets (or keeps, or is corrected to) that qbe; it then follows its question
 *   through any reorder, and drops out when the question is gone.
 * - Not proven (no attempt left, or the attempts held different questions): the entry leaves the
 *   active progress and is kept under progressjson.unattributed[cmid][slot] with its reason. It no
 *   longer counts for solves, rewards, quest stages or the HUD. Nothing is deleted.
 * - Random slots keep their slot identity, entries of activities that no longer exist are left as
 *   they are (nothing counts them), and score, XP and currencies are never changed.
 *
 * Every profile touched gets one migration line listing each decision; a profile that has the line
 * is not looked at again, so a second run changes nothing.
 *
 * @return array Counts: attributed, confirmed, corrected, unattributed (entries), profiles (changed).
 */
function local_stackmathgame_upgrade_attribute_scene_qbe(): array {
    global $DB;

    $report = ['attributed' => 0, 'confirmed' => 0, 'corrected' => 0, 'unattributed' => 0, 'profiles' => 0];
    $activities = [];
    $activity = static function (int $cmid) use ($DB, &$activities): ?array {
        if (!array_key_exists($cmid, $activities)) {
            $cm = $DB->get_record_sql(
                "SELECT cm.id, cm.instance
                   FROM {course_modules} cm
                   JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
                  WHERE cm.id = :cmid",
                ['cmid' => $cmid]
            );
            if (!$cm) {
                $activities[$cmid] = null;
            } else {
                $slots = $DB->get_records_menu('quiz_slots', ['quizid' => $cm->instance], 'slot', 'slot, id');
                $fixed = $DB->get_records_sql_menu(
                    "SELECT qs.slot, qr.questionbankentryid
                       FROM {quiz_slots} qs
                       JOIN {question_references} qr ON qr.itemid = qs.id
                            AND qr.component = 'mod_quiz' AND qr.questionarea = 'slot'
                      WHERE qs.quizid = :quizid",
                    ['quizid' => $cm->instance]
                );
                $activities[$cmid] = [
                    'quizid' => (int)$cm->instance,
                    'slots' => array_map('intval', array_keys($slots)),
                    'fixed' => array_map('intval', $fixed),
                ];
            }
        }
        return $activities[$cmid];
    };
    // The questions a player's attempts hold in one slot, with the best mark reached on each.
    $evidence = static function (int $quizid, int $userid, int $slot) use ($DB): array {
        $rows = $DB->get_records_sql(
            "SELECT qa.id, qv.questionbankentryid AS qbe, MAX(qas.fraction) AS best
               FROM {quiz_attempts} quiza
               JOIN {question_attempts} qa ON qa.questionusageid = quiza.uniqueid AND qa.slot = :slot
               JOIN {question_versions} qv ON qv.questionid = qa.questionid
          LEFT JOIN {question_attempt_steps} qas ON qas.questionattemptid = qa.id
              WHERE quiza.quiz = :quizid AND quiza.userid = :userid
           GROUP BY qa.id, qv.questionbankentryid",
            ['quizid' => $quizid, 'userid' => $userid, 'slot' => $slot]
        );
        $result = [];
        foreach ($rows as $row) {
            $qbe = (int)$row->qbe;
            $result[$qbe] = max($result[$qbe] ?? 0.0, (float)($row->best ?? 0.0));
        }
        return $result;
    };

    $like = $DB->sql_like('progressjson', ':needle');
    $rs = $DB->get_recordset_select(
        'local_stackmathgame_profile',
        $like,
        ['needle' => '%"activities"%'],
        'id',
        'id, userid, progressjson'
    );
    foreach ($rs as $profile) {
        $progress = json_decode((string)$profile->progressjson, true);
        if (!is_array($progress) || empty($progress['activities']) || !is_array($progress['activities'])) {
            continue;
        }
        $migrations = (array)($progress['migrations'] ?? []);
        if (in_array('attribute_scene_qbe', array_column($migrations, 'step'), true)) {
            continue;
        }
        $guessed = [];
        foreach ($migrations as $line) {
            if (($line['step'] ?? '') === 'backfill_scene_qbe') {
                foreach ((array)($line['given'] ?? []) as $key) {
                    $guessed[(string)$key] = (int)($line['time'] ?? 0);
                }
            }
        }
        $decisions = ['attributed' => [], 'confirmed' => [], 'corrected' => [], 'unattributed' => []];
        foreach ($progress['activities'] as $cmid => $data) {
            $act = $activity((int)$cmid);
            if ($act === null) {
                continue;
            }
            foreach ((array)($data['slots'] ?? []) as $slot => $entry) {
                $key = $cmid . ':' . $slot;
                $isguess = isset($guessed[$key]) && is_array($entry)
                    && (int)($entry['lastsubmitted'] ?? 0) < $guessed[$key];
                if (is_array($entry) && !empty($entry['qbe']) && !$isguess) {
                    continue;
                }
                if (in_array((int)$slot, $act['slots'], true) && !isset($act['fixed'][(int)$slot])) {
                    // A random slot: its identity is the slot.
                    continue;
                }
                $held = $evidence($act['quizid'], (int)$profile->userid, (int)$slot);
                $proven = 0;
                $reason = '';
                if (!$held) {
                    $reason = 'noattempt';
                } else if (count($held) === 1) {
                    $proven = (int)array_key_first($held);
                } else {
                    $solved = is_array($entry) && !empty($entry['solved']);
                    $right = array_keys(array_filter($held, static fn($best) => $best >= 0.999));
                    if ($solved && count($right) === 1) {
                        $proven = (int)$right[0];
                    } else {
                        $reason = 'ambiguous';
                    }
                }
                if ($proven) {
                    $entry = is_array($entry) ? $entry : ['state' => (string)$entry];
                    $before = (int)($entry['qbe'] ?? 0);
                    $entry['qbe'] = $proven;
                    $progress['activities'][$cmid]['slots'][$slot] = $entry;
                    if (!$before) {
                        $decisions['attributed'][$key] = $proven;
                    } else if ($before === $proven) {
                        $decisions['confirmed'][$key] = $proven;
                    } else {
                        $decisions['corrected'][$key] = ['from' => $before, 'to' => $proven];
                    }
                    continue;
                }
                $kept = is_array($entry) ? $entry : ['state' => (string)$entry];
                if ($isguess) {
                    // The guessed qbe is not evidence; it is kept for tracing only.
                    $kept['guessedqbe'] = (int)$kept['qbe'];
                    unset($kept['qbe']);
                }
                $kept['reason'] = $reason;
                $progress['unattributed'][(string)$cmid][(string)$slot] = $kept;
                unset($progress['activities'][$cmid]['slots'][$slot]);
                $decisions['unattributed'][$key] = $reason;
            }
        }
        if (!array_filter($decisions)) {
            continue;
        }
        $progress['migrations'][] = [
            'step' => 'attribute_scene_qbe',
            'version' => 2026121600,
            'time' => time(),
        ] + array_filter($decisions);
        $DB->set_field(
            'local_stackmathgame_profile',
            'progressjson',
            json_encode($progress, JSON_UNESCAPED_UNICODE),
            ['id' => $profile->id]
        );
        foreach ($decisions as $kind => $list) {
            $report[$kind] += count($list);
        }
        $report['profiles']++;
    }
    $rs->close();
    return $report;
}
