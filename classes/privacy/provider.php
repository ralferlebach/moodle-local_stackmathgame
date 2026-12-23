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
 * Privacy provider for local_stackmathgame.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_stackmathgame\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy provider: every personal record the plugin keeps, exported and deleted (issue #23).
 *
 * Data inventory - what is written, and where it lives:
 *  - local_stackmathgame_profile: one row per user and label (campaign). Labels are site-wide and
 *    a campaign spans courses, so profiles live in the system context. All fields are exported;
 *    the JSON fields decoded.
 *  - Rows that hang off a profile (profileid): inventory (the local stash fallback writes it),
 *    booster, avatar_upgrade, profile_achievement, shop_transaction. Only inventory has a writer
 *    in this release; the others are schema for planned features and are exported and deleted
 *    all the same, so a later writer cannot leave orphans behind.
 *  - local_stackmathgame_eventlog: the game's own log, by userid and profileid, with payload. Kept
 *    for the number of days set in eventlogretentiondays (task\purge_eventlog), system context.
 *  - Authorship: createdby/modifiedby on labels and designs (system context) and on the game
 *    configuration of an activity (module context). Exported, and on deletion set to null - the
 *    label, design or configuration itself is shared course material and stays.
 *  - block_stash_user_items written by the stash bridge belong to block_stash, whose own provider
 *    covers them. Moodle's standard log holds the plugin's events; core covers it.
 *  - Browser storage: the RPG keeps its derived HUD counters (mana, fairies) in sessionStorage,
 *    keyed by user, label and quiz. sessionStorage ends with the browser tab; entries of another
 *    user are dropped when a page of the game opens, and the server's values replace the copy on
 *    every page. It holds nothing the profile export does not. No localStorage, no cookies.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /** @var string[] Tables whose rows belong to a profile (profileid). */
    const PROFILE_TABLES = [
        'local_stackmathgame_inventory',
        'local_stackmathgame_booster',
        'local_stackmathgame_avatar_upgrade',
        'local_stackmathgame_profile_achievement',
        'local_stackmathgame_shop_transaction',
    ];

    /** @var array<string, string[]> Site-wide tables that record who created or changed a row. */
    const AUTHORED_TABLES = [
        'local_stackmathgame_label' => ['createdby'],
        'local_stackmathgame_design' => ['createdby', 'modifiedby'],
    ];

    /**
     * Describe all personal data fields stored by this plugin.
     *
     * @param collection $collection The metadata collection to populate.
     * @return collection The populated collection.
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table(
            'local_stackmathgame_profile',
            [
                'userid'           => 'privacy:metadata:profile:userid',
                'labelid'          => 'privacy:metadata:profile:labelid',
                'score'            => 'privacy:metadata:profile:score',
                'xp'               => 'privacy:metadata:profile:xp',
                'levelno'          => 'privacy:metadata:profile:levelno',
                'softcurrency'     => 'privacy:metadata:profile:softcurrency',
                'hardcurrency'     => 'privacy:metadata:profile:hardcurrency',
                'avatarconfigjson' => 'privacy:metadata:profile:avatarconfigjson',
                'progressjson'     => 'privacy:metadata:profile:progressjson',
                'statsjson'        => 'privacy:metadata:profile:statsjson',
                'flagsjson'        => 'privacy:metadata:profile:flagsjson',
                'lastquizid'       => 'privacy:metadata:profile:lastquizid',
                'lastaccess'       => 'privacy:metadata:profile:lastaccess',
                'timecreated'      => 'privacy:metadata:profile:timecreated',
            ],
            'privacy:metadata:profile'
        );
        $collection->add_database_table(
            'local_stackmathgame_eventlog',
            [
                'userid'      => 'privacy:metadata:eventlog:userid',
                'labelid'     => 'privacy:metadata:eventlog:labelid',
                'quizid'      => 'privacy:metadata:eventlog:quizid',
                'questionid'  => 'privacy:metadata:eventlog:questionid',
                'eventtype'   => 'privacy:metadata:eventlog:eventtype',
                'payloadjson' => 'privacy:metadata:eventlog:payloadjson',
                'timecreated' => 'privacy:metadata:eventlog:timecreated',
            ],
            'privacy:metadata:eventlog'
        );
        $collection->add_database_table(
            'local_stackmathgame_inventory',
            [
                'profileid' => 'privacy:metadata:dependent:profileid',
                'itemkey' => 'privacy:metadata:inventory:itemkey',
                'quantity' => 'privacy:metadata:inventory:quantity',
                'timecreated' => 'privacy:metadata:dependent:timecreated',
            ],
            'privacy:metadata:inventory'
        );
        foreach (['booster', 'avatar_upgrade', 'profile_achievement', 'shop_transaction'] as $table) {
            $collection->add_database_table(
                'local_stackmathgame_' . $table,
                ['profileid' => 'privacy:metadata:dependent:profileid'],
                'privacy:metadata:planned'
            );
        }
        $collection->add_database_table(
            'local_stackmathgame',
            [
                'createdby' => 'privacy:metadata:authored:createdby',
                'modifiedby' => 'privacy:metadata:authored:modifiedby',
            ],
            'privacy:metadata:authored:config'
        );
        $collection->add_database_table(
            'local_stackmathgame_label',
            ['createdby' => 'privacy:metadata:authored:createdby'],
            'privacy:metadata:authored:label'
        );
        $collection->add_database_table(
            'local_stackmathgame_design',
            [
                'createdby' => 'privacy:metadata:authored:createdby',
                'modifiedby' => 'privacy:metadata:authored:modifiedby',
            ],
            'privacy:metadata:authored:design'
        );
        return $collection;
    }

    /**
     * Get the list of contexts that contain user data for the specified user.
     *
     * @param int $userid The user ID.
     * @return contextlist The context list.
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        if (self::has_system_data($userid)) {
            $contextlist->add_system_context();
        }
        $contextlist->add_from_sql(
            'SELECT ctx.id
               FROM {local_stackmathgame} g
               JOIN {context} ctx ON ctx.instanceid = g.cmid AND ctx.contextlevel = :level
              WHERE g.createdby = :u1 OR g.modifiedby = :u2',
            ['level' => CONTEXT_MODULE, 'u1' => $userid, 'u2' => $userid]
        );
        return $contextlist;
    }

    /**
     * Whether the user has anything in the system context.
     *
     * @param int $userid The user.
     * @return bool True when they do.
     */
    private static function has_system_data(int $userid): bool {
        global $DB;

        if (
            $DB->record_exists('local_stackmathgame_profile', ['userid' => $userid])
                || $DB->record_exists('local_stackmathgame_eventlog', ['userid' => $userid])
        ) {
            return true;
        }
        foreach (self::AUTHORED_TABLES as $table => $fields) {
            foreach ($fields as $field) {
                if ($DB->record_exists($table, [$field => $userid])) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Get the list of users who have data within a context.
     *
     * @param userlist $userlist The userlist to populate.
     * @return void
     */
    public static function get_users_in_context(userlist $userlist): void {
        $context = $userlist->get_context();
        if ($context instanceof \context_system) {
            $userlist->add_from_sql('userid', 'SELECT userid FROM {local_stackmathgame_profile}', []);
            // Event-only users: a profile can be gone while its log rows are still kept.
            $userlist->add_from_sql('userid', 'SELECT userid FROM {local_stackmathgame_eventlog}', []);
            foreach (self::AUTHORED_TABLES as $table => $fields) {
                foreach ($fields as $field) {
                    $userlist->add_from_sql($field, "SELECT {$field} FROM {{$table}} WHERE {$field} IS NOT NULL", []);
                }
            }
            return;
        }
        if ($context instanceof \context_module) {
            foreach (['createdby', 'modifiedby'] as $field) {
                $userlist->add_from_sql(
                    $field,
                    "SELECT {$field} FROM {local_stackmathgame} WHERE cmid = :cmid AND {$field} IS NOT NULL",
                    ['cmid' => $context->instanceid]
                );
            }
        }
    }

    /**
     * Export all data for the supplied user and contexts.
     *
     * @param approved_contextlist $contextlist The approved contextlist.
     * @return void
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;

        $userid = (int)$contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \context_module) {
                $config = $DB->get_record('local_stackmathgame', ['cmid' => $context->instanceid]);
                if ($config) {
                    writer::with_context($context)->export_data(
                        ['local_stackmathgame', 'configuration'],
                        (object)self::authorship($config, $userid)
                    );
                }
                continue;
            }
            if (!$context instanceof \context_system) {
                continue;
            }
            self::export_profiles($context, $userid);
            self::export_events($context, $userid);

            $authored = [];
            foreach (self::AUTHORED_TABLES as $table => $fields) {
                $select = implode(' OR ', array_map(fn($f) => "{$f} = :{$f}", $fields));
                $params = array_fill_keys($fields, $userid);
                foreach ($DB->get_records_select($table, $select, $params) as $row) {
                    $authored[] = ['table' => $table, 'id' => (int)$row->id, 'name' => (string)($row->name ?? '')]
                        + self::authorship($row, $userid);
                }
            }
            if ($authored) {
                writer::with_context($context)->export_data(
                    ['local_stackmathgame', 'authored'],
                    (object)['authored' => $authored]
                );
            }
        }
    }

    /**
     * Which of the authorship fields name the user.
     *
     * @param \stdClass $row The row.
     * @param int $userid The user.
     * @return array createdbyyou/modifiedbyyou and the times.
     */
    private static function authorship(\stdClass $row, int $userid): array {
        return [
            'createdbyyou' => \core_privacy\local\request\transform::yesno((int)($row->createdby ?? 0) === $userid),
            'modifiedbyyou' => \core_privacy\local\request\transform::yesno((int)($row->modifiedby ?? 0) === $userid),
            'timecreated' => \core_privacy\local\request\transform::datetime((int)($row->timecreated ?? 0)),
            'timemodified' => \core_privacy\local\request\transform::datetime((int)($row->timemodified ?? 0)),
        ];
    }

    /**
     * Export the user's profiles with everything that hangs off them.
     *
     * @param \context $context The system context.
     * @param int $userid The user.
     */
    private static function export_profiles(\context $context, int $userid): void {
        global $DB;

        $profiles = $DB->get_records('local_stackmathgame_profile', ['userid' => $userid], 'id');
        if (!$profiles) {
            return;
        }
        $export = [];
        foreach ($profiles as $p) {
            $entry = [
                'labelid' => (int)$p->labelid,
                'label' => (string)$DB->get_field('local_stackmathgame_label', 'name', ['id' => $p->labelid]),
                'score' => (int)$p->score,
                'xp' => (int)$p->xp,
                'levelno' => (int)$p->levelno,
                'softcurrency' => (int)$p->softcurrency,
                'hardcurrency' => (int)$p->hardcurrency,
                'avatar' => json_decode((string)$p->avatarconfigjson, true) ?: [],
                'progress' => json_decode((string)$p->progressjson, true) ?: [],
                'stats' => json_decode((string)$p->statsjson, true) ?: [],
                'flags' => json_decode((string)$p->flagsjson, true) ?: [],
                'lastquizid' => (int)$p->lastquizid,
                'lastdesignid' => (int)$p->lastdesignid,
                'lastaccess' => \core_privacy\local\request\transform::datetime((int)$p->lastaccess),
                'timecreated' => \core_privacy\local\request\transform::datetime((int)$p->timecreated),
                'timemodified' => \core_privacy\local\request\transform::datetime((int)$p->timemodified),
            ];
            foreach (self::PROFILE_TABLES as $table) {
                $rows = $DB->get_records($table, ['profileid' => $p->id], 'id');
                if ($rows) {
                    $entry[substr($table, strlen('local_stackmathgame_'))] = array_values(array_map(
                        static function (\stdClass $row): array {
                            $out = (array)$row;
                            unset($out['id'], $out['profileid']);
                            foreach ($out as $key => $value) {
                                if (substr($key, -4) === 'json') {
                                    $out[$key] = json_decode((string)$value, true);
                                }
                            }
                            return $out;
                        },
                        $rows
                    ));
                }
            }
            $export[] = $entry;
        }
        writer::with_context($context)->export_data(
            ['local_stackmathgame', 'profiles'],
            (object)['profiles' => $export]
        );
    }

    /** @var int Events per exported part of the game log (issue #27): memory stays flat however long the log is. */
    public const EVENT_EXPORT_CHUNK = 500;

    /**
     * Export the user's game log, payload included, in parts of EVENT_EXPORT_CHUNK events.
     *
     * The log can hold tens of thousands of rows per user. Collecting them into one array kept all
     * of them, decoded, in memory at once; each part is now written and released before the next is
     * read, under eventlog/part-0001, part-0002, ... in time order.
     *
     * @param \context $context The system context.
     * @param int $userid The user.
     */
    private static function export_events(\context $context, int $userid): void {
        global $DB;

        $events = [];
        $part = 0;
        $flush = static function () use ($context, &$events, &$part): void {
            if (!$events) {
                return;
            }
            $part++;
            writer::with_context($context)->export_data(
                ['local_stackmathgame', 'eventlog', sprintf('part-%04d', $part)],
                (object)['events' => $events]
            );
            $events = [];
        };
        $rs = $DB->get_recordset('local_stackmathgame_eventlog', ['userid' => $userid], 'timecreated ASC, id ASC');
        foreach ($rs as $e) {
            $events[] = [
                'eventtype' => (string)$e->eventtype,
                'source' => (string)$e->source,
                'labelid' => (int)$e->labelid,
                'quizid' => (int)$e->quizid,
                'questionid' => $e->questionid === null ? null : (int)$e->questionid,
                'designid' => $e->designid === null ? null : (int)$e->designid,
                'valueint' => $e->valueint === null ? null : (int)$e->valueint,
                'valuechar' => $e->valuechar,
                'payload' => json_decode((string)$e->payloadjson, true),
                'timecreated' => \core_privacy\local\request\transform::datetime((int)$e->timecreated),
            ];
            if (count($events) >= self::EVENT_EXPORT_CHUNK) {
                $flush();
            }
        }
        $rs->close();
        $flush();
    }

    /**
     * Remove queued grant retries of the given profiles (issue #23): an owed grant is personal
     * data too, and a retry left behind would pay into a profile that no longer exists.
     *
     * @param int[] $profileids The profiles.
     */
    private static function delete_queued_grants(array $profileids): void {
        global $DB;
        if (!$profileids) {
            return;
        }
        $wanted = array_flip(array_map('intval', $profileids));
        $tasks = $DB->get_records(
            'task_adhoc',
            ['classname' => '\\local_stackmathgame\\task\\retry_stash_grant'],
            '',
            'id, customdata'
        );
        foreach ($tasks as $task) {
            $data = json_decode((string)$task->customdata);
            if (isset($wanted[(int)($data->profileid ?? 0)])) {
                $DB->delete_records('task_adhoc', ['id' => $task->id]);
            }
        }
    }

    /**
     * Delete one user's personal data in the system context.
     *
     * @param int $userid The user.
     */
    private static function delete_user_system_data(int $userid): void {
        global $DB;

        $profileids = $DB->get_fieldset_select('local_stackmathgame_profile', 'id', 'userid = :u', ['u' => $userid]);
        if ($profileids) {
            [$insql, $params] = $DB->get_in_or_equal($profileids, SQL_PARAMS_NAMED);
            foreach (self::PROFILE_TABLES as $table) {
                $DB->delete_records_select($table, "profileid {$insql}", $params);
            }
            $DB->delete_records_select('local_stackmathgame_eventlog', "profileid {$insql}", $params);
            self::delete_queued_grants($profileids);
        }
        $DB->delete_records('local_stackmathgame_eventlog', ['userid' => $userid]);
        $DB->delete_records('local_stackmathgame_profile', ['userid' => $userid]);
        foreach (self::AUTHORED_TABLES as $table => $fields) {
            foreach ($fields as $field) {
                $DB->set_field($table, $field, null, [$field => $userid]);
            }
        }
    }

    /**
     * Remove a user's authorship of an activity's game configuration.
     *
     * @param int $cmid The course-module.
     * @param int|null $userid The user, or null for everyone.
     */
    private static function delete_config_authorship(int $cmid, ?int $userid): void {
        global $DB;

        foreach (['createdby', 'modifiedby'] as $field) {
            $where = ['cmid' => $cmid];
            if ($userid !== null) {
                $where[$field] = $userid;
            }
            $DB->set_field('local_stackmathgame', $field, null, $where);
        }
    }

    /**
     * Delete all data for all users in the specified context.
     *
     * @param \context $context The context to delete data for.
     * @return void
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        global $DB;

        if ($context instanceof \context_module) {
            self::delete_config_authorship((int)$context->instanceid, null);
            return;
        }
        if (!$context instanceof \context_system) {
            return;
        }
        foreach (self::PROFILE_TABLES as $table) {
            $DB->delete_records($table);
        }
        $DB->delete_records('local_stackmathgame_eventlog');
        $DB->delete_records('task_adhoc', ['classname' => '\\local_stackmathgame\\task\\retry_stash_grant']);
        $DB->delete_records('local_stackmathgame_profile');
        foreach (self::AUTHORED_TABLES as $table => $fields) {
            foreach ($fields as $field) {
                $DB->set_field_select($table, $field, null, "{$field} IS NOT NULL");
            }
        }
    }

    /**
     * Delete all data for the specified user in the specified contexts.
     *
     * @param approved_contextlist $contextlist The approved contextlist.
     * @return void
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        $userid = (int)$contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \context_system) {
                self::delete_user_system_data($userid);
            } else if ($context instanceof \context_module) {
                self::delete_config_authorship((int)$context->instanceid, $userid);
            }
        }
    }

    /**
     * Delete multiple users' data within a single context.
     *
     * @param approved_userlist $userlist The approved userlist.
     * @return void
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        $context = $userlist->get_context();
        foreach ($userlist->get_userids() as $userid) {
            if ($context instanceof \context_system) {
                self::delete_user_system_data((int)$userid);
            } else if ($context instanceof \context_module) {
                self::delete_config_authorship((int)$context->instanceid, (int)$userid);
            }
        }
    }
}
