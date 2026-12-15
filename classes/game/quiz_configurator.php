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
 * Quiz configuration persistence for local_stackmathgame.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_stackmathgame\game;

/**
 * Quiz-level configuration persistence.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class quiz_configurator {
    /**
     * Resolve the course-module id from a quiz instance id.
     *
     * @param int $quizid The quiz instance ID.
     * @return int The cmid, or 0 if not found.
     */
    public static function cmid_from_quizid(int $quizid): int {
        $cm = get_coursemodule_from_instance('quiz', $quizid, 0, false, IGNORE_MISSING);
        return $cm ? (int)$cm->id : 0;
    }

    /**
     * Resolve a course-module record for a supported activity.
     *
     * The course-module ID is the source of truth. When an explicit module name
     * is provided and differs from the stored course-module type, the stored type
     * wins so callers can safely pass default values during migration.
     *
     * @param int $cmid The course-module ID.
     * @param string|null $modname Optional module name hint.
     * @return \stdClass The course-module record.
     */
    public static function get_supported_cm(int $cmid, ?string $modname = null): \stdClass {
        global $DB;

        $sql = "SELECT m.name
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module
                 WHERE cm.id = :cmid";
        $actualmodname = $DB->get_field_sql($sql, ['cmid' => $cmid]);
        if (!$actualmodname) {
            throw new \moodle_exception('invalidcoursemodule');
        }

        $modname = (string)$actualmodname;
        $cm = get_coursemodule_from_id($modname, $cmid, 0, false, IGNORE_MISSING);
        if (!$cm) {
            throw new \moodle_exception('invalidcoursemodule');
        }
        $cm->modname = $modname;
        return $cm;
    }

    /**
     * Retrieve the game configuration for a course-module, or null if none exists.
     *
     * The cmid is the source of truth. All lookups use cmid; quizid is
     * derived when quiz-specific tables must be queried.
     *
     * @param int $cmid The course-module ID.
     * @return \stdClass|null The configuration record, or null.
     */
    public static function get_plugin_config(int $cmid): ?\stdClass {
        global $DB;
        return $DB->get_record('local_stackmathgame', ['cmid' => $cmid]) ?: null;
    }

    /**
     * Whether the game really runs on an activity: switched on, and nothing blocks it.
     *
     * One definition for every path that may store or pay something (issue #21, AK04): the attempt
     * page starts the game only under these conditions, so a web service that stored progress,
     * logged an event or created a profile when they do not hold would act for a game no player
     * can see - an activity switched on but missing its design or behaviour, say.
     *
     * @param int $cmid The course-module ID.
     * @param \stdClass|null $config The stored configuration, when the caller has it already.
     * @return bool True when the game is switched on and every prerequisite holds.
     */
    public static function is_running(int $cmid, ?\stdClass $config = null): bool {
        $config = $config ?? self::get_plugin_config($cmid);
        if (!$config || empty($config->enabled)) {
            return false;
        }
        return \local_stackmathgame\local\service\prerequisite_checker::is_playable($cmid);
    }

    /**
     * Ensure a default configuration row exists for the given course-module.
     *
     * @param int $cmid The course-module ID.
     * @param string|null $modname Optional module name hint; the stored type wins when they differ.
     * @return \stdClass The configuration record.
     */
    public static function ensure_default(int $cmid, ?string $modname = null): \stdClass {
        global $DB;

        $record = self::get_plugin_config($cmid);
        if ($record) {
            return $record;
        }

        $id = $DB->insert_record('local_stackmathgame', self::build_default($cmid, $modname));
        return $DB->get_record('local_stackmathgame', ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * The configuration a course-module has before anyone saved one - not stored.
     *
     * Read paths use it so that a player opening an activity whose game was never configured
     * does not write a configuration row as a side effect (issue #21, AK04).
     *
     * @param int $cmid The course-module ID.
     * @param string|null $modname Optional module name hint.
     * @return \stdClass The unsaved record (no id).
     */
    public static function build_default(int $cmid, ?string $modname = null): \stdClass {
        global $USER;

        $cm       = self::get_supported_cm($cmid, $modname);
        $courseid = (int)$cm->course;
        $labelid  = self::ensure_default_label();
        $designid = theme_manager::ensure_default_design();
        $now      = time();
        $data     = (object)[
            'courseid'          => $courseid,
            'cmid'              => $cmid,
            'labelid'           => $labelid,
            'designid'          => $designid,
            'enabled'           => 0,
            'requiresbehaviour' => 1,
            'configjson'        => json_encode([], JSON_UNESCAPED_UNICODE),
            'teacherdisplayname' => null,
            'timecreated'       => $now,
            'timemodified'      => $now,
            'createdby'         => empty($USER->id) ? null : (int)$USER->id,
            'modifiedby'        => empty($USER->id) ? null : (int)$USER->id,
        ];
        return $data;
    }

    /**
     * Persist updated settings for a course-module game configuration.
     *
     * Guards against labelid=0 to prevent FK violations (PostgreSQL).
     *
     * @param int   $cmid   The course-module ID.
     * @param array $data   Form data to persist.
     * @return \stdClass The updated configuration record.
     */
    public static function save_for_quiz(int $cmid, array $data): \stdClass {
        global $DB, $USER;

        $record = self::ensure_default($cmid);

        // Guard: if labelid=0, preserve the existing value to avoid FK violation.
        $newlabelid = (int)($data['labelid'] ?? 0);
        if ($newlabelid <= 0) {
            $newlabelid = (int)$record->labelid;
        }

        // Guard: same for designid.
        $newdesignid = (int)($data['designid'] ?? 0);
        if ($newdesignid <= 0) {
            $newdesignid = (int)$record->designid;
        }

        $configarr = (array)(
            $data['config'] ?? json_decode((string)$record->configjson, true) ?: []
        );

        $update = (object)[
            'id'                => $record->id,
            'labelid'           => $newlabelid,
            'designid'          => $newdesignid,
            'enabled'           => empty($data['enabled']) ? 0 : 1,
            // Never derive this from an absent key. The teacher form does not carry
            // requiresbehaviour, so `empty($data[...]) ? 0 : 1` silently reset the stored 1 to 0
            // on every single save - which switched the behaviour enforcement off exactly when a
            // teacher was configuring the game. The field is only written when a caller states a
            // value for it; otherwise the stored one stands.
            'requiresbehaviour' => array_key_exists('requiresbehaviour', $data)
                ? (empty($data['requiresbehaviour']) ? 0 : 1)
                : (int)$record->requiresbehaviour,
            'teacherdisplayname' => $data['teacherdisplayname'] ?? $record->teacherdisplayname,
            'configjson'        => json_encode($configarr, JSON_UNESCAPED_UNICODE),
            'timemodified'      => time(),
            'modifiedby'        => empty($USER->id) ? null : (int)$USER->id,
        ];

        $DB->update_record('local_stackmathgame', $update);
        return self::get_plugin_config($cmid);
    }

    /**
     * Ensure the default label exists and return its ID.
     *
     * @return int The label ID.
     */
    public static function ensure_default_label(): int {
        global $DB;
        $existing = $DB->get_record('local_stackmathgame_label', ['name' => 'default'], 'id');
        if ($existing) {
            return (int)$existing->id;
        }
        $now = time();
        return (int)$DB->insert_record('local_stackmathgame_label', (object)[
            'name'         => 'default',
            'idnumber'     => 'default',
            'description'  => get_string('defaultlabel_desc', 'local_stackmathgame'),
            'status'       => 1,
            'timecreated'  => $now,
            'timemodified' => $now,
            'createdby'    => null,
            'timedeleted'  => null,
        ]);
    }
}
