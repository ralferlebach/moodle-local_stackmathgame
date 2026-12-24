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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Upgrade steps for local_stackmathgame.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrade the plugin.
 *
 * @param int $oldversion The old version.
 * @return bool
 */
function xmldb_local_stackmathgame_upgrade(int $oldversion): bool {
    global $CFG, $DB;

    require_once($CFG->dirroot . '/local/stackmathgame/db/upgradelib.php');
    $dbman = $DB->get_manager();

    if ($oldversion < 2026032827) {
        $oldtable = new xmldb_table('local_stackmathgame_quizcfg');
        if ($dbman->table_exists($oldtable)) {
            $cmidfield = new xmldb_field('cmid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'id');
            if (!$dbman->field_exists($oldtable, $cmidfield)) {
                $dbman->add_field($oldtable, $cmidfield);
            }

            $rows = $DB->get_records('local_stackmathgame_quizcfg', [], '', 'id, quizid');
            foreach ($rows as $row) {
                $cm = get_coursemodule_from_instance('quiz', (int)$row->quizid, 0, false, IGNORE_MISSING);
                if ($cm) {
                    $DB->set_field('local_stackmathgame_quizcfg', 'cmid', (int)$cm->id, ['id' => $row->id]);
                }
            }

            $dbman->rename_table($oldtable, 'local_stackmathgame');

            $newtable = new xmldb_table('local_stackmathgame');
            $index = new xmldb_index('lsmg_cfg_cmid_uix', XMLDB_INDEX_UNIQUE, ['cmid']);
            if (!$dbman->index_exists($newtable, $index)) {
                $dbman->add_index($newtable, $index);
            }
        }

        upgrade_plugin_savepoint(true, 2026032827, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026032828) {
        upgrade_plugin_savepoint(true, 2026032828, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026032829) {
        upgrade_plugin_savepoint(true, 2026032829, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026032830) {
        upgrade_plugin_savepoint(true, 2026032830, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026032831) {
        upgrade_plugin_savepoint(true, 2026032831, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026032832) {
        local_stackmathgame_upgrade_questionmap_cmid();

        upgrade_plugin_savepoint(true, 2026032832, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026032833) {
        $table = new xmldb_table('local_stackmathgame_questionmap');
        $cmidfield = new xmldb_field('cmid');
        $quizidfield = new xmldb_field('quizid');

        if (
            $dbman->table_exists($table)
            && $dbman->field_exists($table, $cmidfield)
            && $dbman->field_exists($table, $quizidfield)
        ) {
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

        upgrade_plugin_savepoint(true, 2026032833, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026032834) {
        // Keep the additive cmid migration schema-safe.
        // quizid remains in place for backwards compatibility until a later,
        // dedicated cleanup step removes obsolete indexes and the legacy field.
        upgrade_plugin_savepoint(true, 2026032834, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026032835) {
        // No schema changes. This savepoint marks the schema-aware quiz_slots
        // question field fallback used by prefetch_next_node.
        upgrade_plugin_savepoint(true, 2026032835, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026032836) {
        // Consolidated release: keep the additive cmid migration and runtime
        // fixes together without additional DDL changes.
        upgrade_plugin_savepoint(true, 2026032836, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026032838) {
        $table = new xmldb_table('local_stackmathgame_stashmap');

        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
            $table->add_field('quizid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_field('slotnumber', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_field('stashcourseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_field('stashitemid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_field('grantquantity', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '1');
            $table->add_field('mode', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'firstsolve');
            $table->add_field('enabled', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '1');
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');

            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('quizid_fk', XMLDB_KEY_FOREIGN, ['quizid'], 'quiz', ['id']);
            $table->add_key('stashcourseid_fk', XMLDB_KEY_FOREIGN, ['stashcourseid'], 'course', ['id']);

            $table->add_index('lsmg_smap_quiz_slot_uix', XMLDB_INDEX_UNIQUE, ['quizid', 'slotnumber']);
            $table->add_index('lsmg_smap_item_ix', XMLDB_INDEX_NOTUNIQUE, ['stashitemid', 'enabled']);

            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026032838, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026032840) {
        local_stackmathgame_upgrade_questionmap_cmid();

        foreach ($DB->get_fieldset_select('local_stackmathgame', 'cmid', 'cmid > 0', []) as $cmid) {
            try {
                \local_stackmathgame\local\service\question_map_service::ensure_for_cmid((int)$cmid);
            } catch (\Throwable $e) {
                debugging(
                    'local_stackmathgame question_map upgrade skipped cmid=' . (int)$cmid . ': ' . $e->getMessage(),
                    DEBUG_DEVELOPER
                );
            }
        }

        upgrade_plugin_savepoint(true, 2026032840, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026032848) {
        upgrade_plugin_savepoint(true, 2026032848, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026032849) {
        // Register activity external functions and wrapper fixes.
        upgrade_plugin_savepoint(true, 2026032849, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026032850) {
        unset_config('installrunning', 'local_stackmathgame');

        try {
            \local_stackmathgame\local\service\question_map_service::rebuild_all();
        } catch (\Throwable $e) {
            debugging(
                'local_stackmathgame question_map rebuild during 2026032850 failed: ' . $e->getMessage(),
                DEBUG_DEVELOPER
            );
        }

        upgrade_plugin_savepoint(true, 2026032850, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026090250) {
        // One configuration per activity. Sites upgraded from the old quizcfg table got this index
        // in 2026032827; sites installed fresh never did, and two simultaneous first saves could
        // insert two rows for the same activity. Duplicates are reduced to the most recently
        // modified row before the index is added (issue #14).
        $table = new xmldb_table('local_stackmathgame');
        $index = new xmldb_index('lsmg_cfg_cmid_uix', XMLDB_INDEX_UNIQUE, ['cmid']);
        if (!$dbman->index_exists($table, $index)) {
            local_stackmathgame_upgrade_dedupe_config_cmid();
            $dbman->add_index($table, $index);
        }
        upgrade_plugin_savepoint(true, 2026090250, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026090251) {
        // Session keys are not logged with an answer; this removes the ones already logged.
        // The rule is documented at the helper.
        local_stackmathgame_redact_eventlog_sesskeys();

        // Every site needs the default label: opening the settings page writes nothing, so a
        // teacher on a site without it has no label to choose and cannot save. The installer
        // creates it; this brings existing sites level.
        \local_stackmathgame\game\quiz_configurator::ensure_default_label();

        upgrade_plugin_savepoint(true, 2026090251, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026090253) {
        // Editing teachers no longer create site-wide labels by default (issue #8). Releases up
        // to 2026090222 granted it, and an upgrade keeps such grants unless they are withdrawn.
        $report = local_stackmathgame_upgrade_withdraw_teacher_managelabels();
        if ($report['withdrawn']) {
            mtrace('local_stackmathgame: managelabels withdrawn from the default of: ' .
                implode(', ', $report['withdrawn']));
        }
        if ($report['kept']) {
            mtrace('local_stackmathgame: managelabels kept as deliberately granted: ' .
                implode(', ', $report['kept']));
        }
        upgrade_plugin_savepoint(true, 2026090253, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026090254) {
        // Scenes are kept per activity instead of by bare slot number (issue #22): two quizzes of
        // one label no longer share "slot 3". How the old entries are attributed is documented
        // at the helper; every profile touched records it in progressjson.migrations.
        $report = local_stackmathgame_upgrade_scope_progress_by_activity();
        mtrace(sprintf(
            'local_stackmathgame: progress by activity - %d moved, %d attributed to the last quiz played, '
                . '%d kept unattributed under legacyslots',
            $report['moved'],
            $report['guessed'],
            $report['kept']
        ));
        upgrade_plugin_savepoint(true, 2026090254, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026090258) {
        // Scenes the 2026090254 step attributed to the last quiz played without evidence are
        // withdrawn from the active progress (issue #22, AK04); see the helper for the rules.
        $report = local_stackmathgame_upgrade_withdraw_guessed_progress();
        mtrace(sprintf(
            'local_stackmathgame: unproven progress attribution - %d entries withdrawn from %d profiles, '
                . '%d profiles left as they were (played since, cannot be told apart)',
            $report['withdrawn'],
            $report['profiles'] - $report['unverifiable'],
            $report['unverifiable']
        ));
        upgrade_plugin_savepoint(true, 2026090258, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026121500) {
        // Scene entries without a question identity get the question now in their slot (issue
        // #22): from here on progress follows its question through a reorder. See the helper.
        $report = local_stackmathgame_upgrade_backfill_scene_qbe();
        mtrace(sprintf(
            'local_stackmathgame: scene identity - %d entries in %d profiles given their question',
            $report['entries'],
            $report['profiles']
        ));
        upgrade_plugin_savepoint(true, 2026121500, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026121600) {
        // The 2026121500 step gave entries without a question identity the question in their slot
        // at upgrade time - a guess (issue #22, AK04). Which question the player's attempts prove
        // is decided by the 2026121700 task below; nothing is done here any more.
        upgrade_plugin_savepoint(true, 2026121600, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026121700) {
        // Queued the scene decision and the acquisition numbers as an adhoc task; both are
        // decided again by the 2026122100 task below, so nothing is queued here any more.
        upgrade_plugin_savepoint(true, 2026121700, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026122100) {
        // Queued the scene decision by the answers shortly before each entry's time; that is decided
        // again by the 2026122200 task below, so nothing is queued here any more.
        upgrade_plugin_savepoint(true, 2026122100, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026122200) {
        // Queued the scene decision by the submission log alone; a record of a deleted attempt could be
        // another question's. Decided again by the 2026122300 task below.
        upgrade_plugin_savepoint(true, 2026122200, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026122300) {
        // Queued the scene decision by a matching request; one that another question's answer in the same
        // second could match as well. Decided again by the 2026122400 task below.
        upgrade_plugin_savepoint(true, 2026122300, 'local', 'stackmathgame');
    }

    if ($oldversion < 2026122400) {
        // Each scene without a question of its own, each earlier guess and each decision of the
        // earlier runs (2026122300 included) is decided against the only request that can have written
        // it: the log record, the attempt open at that moment, its graded step and the scene's complete
        // history; what that does not prove is kept apart as unattributed, with its data (issue #22,
        // AK04). Then scenes solved before 2026121700 get their acquisition number (issue #30). Both run
        // as an adhoc task, not here: the decision reads attempts through the question engine, which
        // fails with the caches an upgrade disables; and both write each profile under its lock on a
        // fresh read (issue #22, AK05). See \local_stackmathgame\task\attribute_scenes.
        \local_stackmathgame\task\attribute_scenes::queue(2026122400);
        mtrace('local_stackmathgame: scene identity and acquisition numbers queued as an adhoc task (next cron run)');
        upgrade_plugin_savepoint(true, 2026122400, 'local', 'stackmathgame');
    }

    return true;
}
