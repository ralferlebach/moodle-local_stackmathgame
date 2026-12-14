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
 * Helper facade for external functions.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_stackmathgame\external;

use context_module;
use local_stackmathgame\game\quiz_configurator;
use local_stackmathgame\game\theme_manager;
use local_stackmathgame\local\service\client_state;
use local_stackmathgame\local\service\profile_service;

/**
 * Helper facade shared by all external function classes.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class api {
    /**
     * Name the answer fields of a question attempt - the ones a student fills in.
     *
     * The question's own list of inputs where the type has one (STACK does), otherwise the data
     * last submitted minus the engine's bookkeeping. Taking the submitted data alone also named
     * STACK's language stamp, step_lang, which STACK stores with every answer but no student
     * ever types.
     *
     * @param \question_attempt $qa The question attempt.
     * @return string[] The input names.
     */
    public static function answer_input_names(\question_attempt $qa): array {
        $question = $qa->get_question();
        if (property_exists($question, 'inputs') && is_array($question->inputs) && $question->inputs) {
            return array_map('strval', array_keys($question->inputs));
        }
        $names = [];
        foreach (array_keys($qa->get_last_qt_data()) as $name) {
            $name = (string)$name;
            if ($name !== '-submit' && $name !== ':sequencecheck' && strpos($name, '_') !== 0) {
                $names[] = $name;
            }
        }
        return $names;
    }

    /**
     * Normalise a raw question payload to canonical keys.
     *
     * @param array $payload Raw payload array.
     * @return array Normalised array with questionid, slot and answers keys.
     */
    public static function normalise_question_payload(array $payload): array {
        return [
            'questionid' => (int)($payload['questionid'] ?? 0),
            'slot' => (int)($payload['slot'] ?? 0),
            'answers' => (array)($payload['answers'] ?? []),
        ];
    }

    /**
     * Resolve a canonical activity identity.
     *
     * The course-module ID is the source of truth. When it is provided the
     * actual activity type and instance ID are derived from Moodle's
     * course_modules table. Legacy quiz-only callers may continue to pass a
     * quizid; this is normalised to the equivalent quiz activity identity.
     *
     * @param int $cmid The course-module ID.
     * @param string $modname Optional module name hint.
     * @param int $instanceid Optional activity instance ID.
     * @param int $quizid Optional legacy quiz instance ID.
     * @return array Canonical identity with cmid, modname, instanceid and quizid.
     */
    public static function resolve_activity_identity(
        int $cmid = 0,
        string $modname = 'quiz',
        int $instanceid = 0,
        int $quizid = 0
    ): array {
        if ($quizid > 0) {
            $modname = 'quiz';
            $instanceid = $quizid;
        }

        if ($cmid > 0) {
            $cm = self::load_cm_by_id($cmid);
        } else {
            $modname = (string)($modname ?: 'quiz');
            if ($instanceid <= 0) {
                throw new \moodle_exception('invalidcoursemodule');
            }
            $cm = get_coursemodule_from_instance($modname, $instanceid, 0, false, IGNORE_MISSING);
            if (!$cm) {
                throw new \moodle_exception('invalidcoursemodule');
            }
            $cm->modname = $modname;
        }

        $resolvedmodname = (string)($cm->modname ?? $modname);
        $resolvedinstanceid = (int)$cm->instance;

        return [
            'cmid' => (int)$cm->id,
            'modname' => $resolvedmodname,
            'instanceid' => $resolvedinstanceid,
            'quizid' => $resolvedmodname === 'quiz' ? $resolvedinstanceid : 0,
        ];
    }

    /**
     * Build a serialisable export array for a canonical activity identity.
     *
     * @param array $activity Canonical activity identity.
     * @return array Serialisable activity export.
     */
    public static function export_activity(array $activity): array {
        return [
            'cmid' => (int)($activity['cmid'] ?? 0),
            'modname' => (string)($activity['modname'] ?? ''),
            'instanceid' => (int)($activity['instanceid'] ?? 0),
            'quizid' => (int)($activity['quizid'] ?? 0),
        ];
    }

    /**
     * Return whether an activity supports quiz-style question flow.
     *
     * This is intentionally stricter than merely checking whether an activity
     * has a configuration row. The runtime question flow currently depends on
     * quiz-specific attempt, slot and question-map semantics.
     *
     * @param array $activity Canonical activity identity.
     * @return bool True when the activity uses quiz question flow.
     */
    public static function activity_supports_question_flow(array $activity): bool {
        return (string)($activity['modname'] ?? '') === 'quiz';
    }

    /**
     * Resolve the course-module and context for a quiz instance.
     *
     * Uses IGNORE_MISSING (4th param only) and throws a moodle_exception when
     * the quiz has no course_modules record rather than crashing with a
     * dml_missing_record_exception.
     *
     * @param int $quizid The quiz instance ID.
     * @return array Two-element array: [$cm, $context].
     * @throws \moodle_exception When no course_modules entry exists.
     */
    public static function get_quiz_context(int $quizid): array {
        [$cm, $context] = self::get_activity_context(0, 'quiz', $quizid);
        return [$cm, $context];
    }

    /**
     * Resolve the course-module and context for an activity.
     *
     * @param int $cmid The course-module ID.
     * @param string $modname Optional module name hint.
     * @param int $instanceid Optional activity instance ID.
     * @param int $quizid Optional legacy quiz instance ID.
     * @return array Three-element array: [$cm, $context, $activity].
     */
    public static function get_activity_context(
        int $cmid = 0,
        string $modname = 'quiz',
        int $instanceid = 0,
        int $quizid = 0
    ): array {
        $activity = self::resolve_activity_identity($cmid, $modname, $instanceid, $quizid);
        $cm = get_coursemodule_from_id(
            $activity['modname'],
            $activity['cmid'],
            0,
            false,
            IGNORE_MISSING
        );
        if (!$cm) {
            throw new \moodle_exception('invalidcoursemodule');
        }
        $cm->modname = $activity['modname'];
        $context = context_module::instance((int)$activity['cmid']);
        return [$cm, $context, $activity];
    }

    /**
     * Validate access to a quiz and return key runtime objects.
     *
     * @param int $quizid The quiz instance ID.
     * @return array Five-element array: [$cm, $context, $config, $profile, $design].
     */
    public static function validate_quiz_access(int $quizid): array {
        [$cm, $context, $config, $profile, $design] = self::validate_activity_access(0, 'quiz', $quizid);
        return [$cm, $context, $config, $profile, $design];
    }

    /**
     * Validate access to an activity and return key runtime objects.
     *
     * @param int $cmid The course-module ID.
     * @param string $modname Optional module name hint.
     * @param int $instanceid Optional activity instance ID.
     * @param int $quizid Optional legacy quiz instance ID.
     * @return array Six-element array: [$cm, $context, $config, $profile, $design, $activity].
     */
    public static function validate_activity_access(
        int $cmid = 0,
        string $modname = 'quiz',
        int $instanceid = 0,
        int $quizid = 0
    ): array {
        [$cm, $context, $activity] = self::get_activity_context($cmid, $modname, $instanceid, $quizid);
        if (class_exists('\core_external\core_external\external_api')) {
            \core_external\core_external\external_api::validate_context($context);
        } else if (class_exists('\core_external\external_api', false)) {
            \core_external\external_api::validate_context($context);
        }
        require_capability('local/stackmathgame:play', $context);

        // Reading must not write (issue #21, AK04): a player opening an activity whose game was
        // never configured, or is switched off, leaves no configuration row and no profile
        // behind. The stored configuration is used when there is one, an unsaved default when
        // not; a profile is created only once the game is running.
        $config = quiz_configurator::get_plugin_config((int)$activity['cmid'])
            ?? quiz_configurator::build_default((int)$activity['cmid'], $activity['modname']);
        if (!empty($config->enabled)) {
            $profile = profile_service::get_or_create_for_activity(
                self::current_userid(),
                (int)$activity['cmid'],
                (string)$activity['modname'],
                (int)$activity['instanceid']
            );
        } else {
            $profile = profile_service::find_or_blank(self::current_userid(), (int)$config->labelid);
        }
        $design = theme_manager::get_theme((int)$config->designid);

        return [$cm, $context, $config, $profile, $design, $activity];
    }

    /**
     * Validate access for a call that changes the player's profile.
     *
     * Like validate_activity_access(), and additionally refuses when the game is not switched on
     * for the activity: a game that is off pays nothing and stores nothing (issue #21, AK04).
     *
     * @param int $cmid The course-module ID.
     * @param string $modname Optional module name hint.
     * @param int $instanceid Optional activity instance ID.
     * @return array Six-element array: [$cm, $context, $config, $profile, $design, $activity].
     * @throws \moodle_exception When the game is off.
     */
    public static function validate_running_activity(
        int $cmid = 0,
        string $modname = 'quiz',
        int $instanceid = 0
    ): array {
        $result = self::validate_activity_access($cmid, $modname, $instanceid);
        if (empty($result[2]->enabled) || empty($result[3]->id)) {
            throw new \moodle_exception('err_gamedisabled', 'local_stackmathgame');
        }
        return $result;
    }

    /**
     * Build a serialisable profile export array.
     *
     * The exported progressjson is the activity's view of the profile (issue #22): "slots" holds
     * the scenes of the activity asked about - the shape the browser has always read - and
     * "client" the browser's own state. Other activities of the label are not sent.
     *
     * @param \stdClass $profile The profile record.
     * @param int $cmid The activity the export is for; 0 sends no scenes.
     * @return array The export array.
     */
    public static function export_profile(\stdClass $profile, int $cmid = 0): array {
        $summary = profile_service::build_summary($profile);
        $stored = profile_service::decode_json_field($profile->progressjson ?? '{}');
        $view = [
            'slots' => $cmid > 0 ? (object)profile_service::node_slots($stored, $cmid) : new \stdClass(),
            client_state::CLIENT_KEY => (object)($stored[client_state::CLIENT_KEY] ?? []),
        ];
        return [
            'id' => (int)$profile->id,
            'userid' => (int)$profile->userid,
            'labelid' => (int)$profile->labelid,
            'score' => (int)$profile->score,
            'xp' => (int)$profile->xp,
            'levelno' => (int)$profile->levelno,
            'softcurrency' => (int)$profile->softcurrency,
            'hardcurrency' => (int)$profile->hardcurrency,
            'avatarconfigjson' => (string)($profile->avatarconfigjson ?? '{}'),
            'progressjson' => json_encode($view, JSON_UNESCAPED_UNICODE),
            'statsjson' => (string)($profile->statsjson ?? '{}'),
            'flagsjson' => (string)($profile->flagsjson ?? '{}'),
            'lastquizid' => (int)($profile->lastquizid ?? 0),
            'lastdesignid' => (int)($profile->lastdesignid ?? 0),
            'lastaccess' => (int)($profile->lastaccess ?? 0),
            'summaryjson' => json_encode($summary, JSON_UNESCAPED_UNICODE),
        ];
    }

    /**
     * Build a serialisable design export array.
     *
     * Returns an empty-value array when $design is null.
     *
     * @param \stdClass|null $design The design record, or null.
     * @return array The export array.
     */
    public static function export_design(?\stdClass $design): array {
        if (!$design) {
            return [
                'id' => 0,
                'name' => '',
                'slug' => '',
                'modecomponent' => '',
                'description' => '',
                'isbundled' => 0,
                'isactive' => 0,
                'narrativejson' => '{}',
                'uijson' => '{}',
                'mechanicsjson' => '{}',
                'assetmanifestjson' => '{}',
                'runtimejson' => '{}',
                'runtimeassets' => [],
                'thumbnailurl' => '',
                'themeclass' => '',
            ];
        }
        $config = theme_manager::get_theme_config((int)$design->id);
        return [
            'id' => (int)$design->id,
            'name' => (string)$design->name,
            'slug' => (string)$design->slug,
            'modecomponent' => (string)$design->modecomponent,
            'description' => (string)($design->description ?? ''),
            'isbundled' => (int)$design->isbundled,
            'isactive' => (int)$design->isactive,
            'narrativejson' => (string)($design->narrativejson ?? '{}'),
            'uijson' => (string)($design->uijson ?? '{}'),
            'mechanicsjson' => (string)($design->mechanicsjson ?? '{}'),
            'assetmanifestjson' => (string)($design->assetmanifestjson ?? '{}'),
            'runtimejson' => json_encode([
                'modekey' => (string)($config['modekey'] ?? ''),
                'themeclass' => (string)($config['themeclass'] ?? ''),
                'thumbnailurl' => (string)($config['thumbnailurl'] ?? ''),
                'runtimeassets' => (array)($config['runtimeassets'] ?? []),
                'ui' => (array)($config['ui'] ?? []),
                'mechanics' => (array)($config['mechanics'] ?? []),
            ], JSON_UNESCAPED_UNICODE),
            // Also exported as a structured field. runtimejson stays for backwards
            // compatibility, but nothing should be reading assets out of it any more: a nested
            // JSON string is exactly the shape that let the client read the wrong level and get
            // an empty map without any error.
            'runtimeassets' => self::export_runtime_assets($config),
            'thumbnailurl' => (string)($config['thumbnailurl'] ?? ''),
            'themeclass' => (string)($config['themeclass'] ?? ''),
        ];
    }

    /**
     * Flatten the resolved asset map into a list of key/url pairs.
     *
     * A list rather than an object because Moodle's external API cannot describe a structure
     * with arbitrary keys, and the keys here come from a package manifest - a design author can
     * introduce new ones without touching this plugin.
     *
     * @param array $config The theme config from theme_manager::get_theme_config().
     * @return array[] List of ['key' => ..., 'url' => ...].
     */
    private static function export_runtime_assets(array $config): array {
        $assets = [];
        $sprites = (array)($config['sprites'] ?? []);
        foreach ((array)($config['runtimeassets'] ?? []) as $key => $url) {
            $url = (string)$url;
            if ($url === '') {
                continue;
            }
            // Sprite geometry travels with the asset it describes, so a mode never has to know
            // which artwork a design ships. A still image reports one frame.
            $meta = (array)($sprites[(string)$key] ?? []);
            $assets[] = [
                'key' => (string)$key,
                'url' => $url,
                'frames' => max(1, (int)($meta['frames'] ?? 1)),
                'framewidth' => (int)($meta['framewidth'] ?? 0),
                'frameheight' => (int)($meta['frameheight'] ?? 0),
                'frameduration' => (int)($meta['frameduration'] ?? 0),
            ];
        }
        return $assets;
    }

    /**
     * Append a row to the game event log.
     *
     * @param \stdClass $profile The profile record.
     * @param int $quizid The quiz ID.
     * @param int $designid The active design ID.
     * @param string $eventtype Short event type string.
     * @param string $source Dotted source path for debugging.
     * @param array $payload Optional context payload.
     * @param int $valueint Optional numeric value.
     * @param string $valuechar Optional char value.
     * @return void
     */
    public static function log_event(
        \stdClass $profile,
        int $quizid,
        int $designid,
        string $eventtype,
        string $source,
        array $payload = [],
        int $valueint = 0,
        string $valuechar = ''
    ): void {
        global $DB;
        if (empty($profile->id)) {
            // An unsaved profile belongs to a game that is off: there is nothing to record.
            return;
        }
        $DB->insert_record('local_stackmathgame_eventlog', (object)[
            'userid' => (int)$profile->userid,
            'labelid' => (int)$profile->labelid,
            'quizid' => $quizid,
            'questionid' => empty($payload['questionid']) ? null : (int)$payload['questionid'],
            'profileid' => (int)$profile->id,
            'designid' => $designid ?: null,
            'eventtype' => $eventtype,
            'source' => $source,
            'valueint' => $valueint ?: null,
            'valuechar' => $valuechar ?: null,
            'payloadjson' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'timecreated' => time(),
        ]);
    }

    /**
     * Build the question map array for a quiz attempt context.
     *
     * Uses cmid when the migrated schema is present, and falls back to quizid
     * for installations where the additive migration has not yet completed.
     *
     * @param int $cmid The course-module ID.
     * @param int $quizid The quiz instance ID.
     * @return array Array of node arrays ordered by sortorder, slotnumber.
     */
    public static function get_question_map(int $cmid, int $quizid): array {
        global $DB;

        if ($cmid > 0) {
            \local_stackmathgame\local\service\question_map_service::ensure_once($cmid);
        }

        [$keyfield, $keyvalue] = self::questionmap_lookup($cmid, $quizid);
        if ($keyvalue <= 0) {
            return [];
        }

        $records = $DB->get_records(
            'local_stackmathgame_questionmap',
            [$keyfield => $keyvalue],
            'sortorder ASC, slotnumber ASC'
        );
        $result = [];
        foreach ($records as $record) {
            $result[] = [
                'slotnumber' => (int)$record->slotnumber,
                'questionid' => (int)$record->questionid,
                'nodekey' => (string)$record->nodekey,
                'nodetype' => (string)$record->nodetype,
                'sortorder' => (int)$record->sortorder,
                'configjson' => (string)($record->configjson ?? '{}'),
            ];
        }
        return $result;
    }

    /**
     * Return question-map records after a slot for the active lookup key.
     *
     * @param int $cmid The course-module ID.
     * @param int $quizid The quiz instance ID.
     * @param int $currentslot The current slot number.
     * @return array Array of record objects keyed by id.
     */
    public static function get_question_map_after_slot(int $cmid, int $quizid, int $currentslot): array {
        global $DB;

        if ($cmid > 0) {
            \local_stackmathgame\local\service\question_map_service::ensure_once($cmid);
        }

        [$keyfield, $keyvalue] = self::questionmap_lookup($cmid, $quizid);
        if ($keyvalue <= 0) {
            return [];
        }

        return $DB->get_records_select(
            'local_stackmathgame_questionmap',
            $keyfield . ' = ? AND slotnumber > ?',
            [$keyvalue, $currentslot],
            'sortorder ASC, slotnumber ASC'
        );
    }

    /**
     * Return the lookup condition for local_stackmathgame_questionmap.
     *
     * @param int $cmid The course-module ID.
     * @param int $quizid The quiz instance ID.
     * @return array Two-element array: [fieldname, value].
     */
    public static function questionmap_lookup(int $cmid, int $quizid): array {
        if (self::questionmap_uses_cmid()) {
            return ['cmid', $cmid];
        }
        return ['quizid', $quizid];
    }

    /**
     * Return whether the migrated question map schema is available.
     *
     * @return bool True when local_stackmathgame_questionmap.cmid exists.
     */
    public static function questionmap_uses_cmid(): bool {
        global $DB;

        static $usescmid = null;
        if ($usescmid !== null) {
            return $usescmid;
        }

        $table = new \xmldb_table('local_stackmathgame_questionmap');
        $field = new \xmldb_field('cmid');
        $usescmid = $DB->get_manager()->field_exists($table, $field);
        return $usescmid;
    }

    /**
     * Load a course-module record together with its module name.
     *
     * @param int $cmid The course-module ID.
     * @return \stdClass The course-module record.
     */
    private static function load_cm_by_id(int $cmid): \stdClass {
        global $DB;

        $sql = "SELECT cm.*, m.name AS modname
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module
                 WHERE cm.id = :cmid";
        $record = $DB->get_record_sql($sql, ['cmid' => $cmid]);
        if (!$record) {
            throw new \moodle_exception('invalidcoursemodule');
        }

        $cm = get_coursemodule_from_id((string)$record->modname, $cmid, 0, false, IGNORE_MISSING);
        if (!$cm) {
            throw new \moodle_exception('invalidcoursemodule');
        }
        $cm->modname = (string)$record->modname;
        return $cm;
    }

    /**
     * Return the current user ID safely (returns 0 for guests or CLI).
     *
     * @return int The user ID.
     */
    private static function current_userid(): int {
        global $USER;
        return (int)($USER->id ?? 0);
    }
}
