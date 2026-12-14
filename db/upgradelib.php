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
 * Old entries carry no quiz, so they are attributed by evidence:
 *  - exactly one quiz of the label holds attempts by the player: the entries are that quiz's;
 *  - several do: the entries go to the quiz the player last played (lastquizid) - the one the
 *    newest entries most likely came from - and the other quizzes start without them;
 *  - none can be told: the entries are not attributed.
 * Whatever was not attributed with certainty is kept, unread, under legacyslots, and every
 * profile touched gets a line in progressjson.migrations saying what was done, so a teacher or
 * administrator can trace a missing or doubtful scene back to this step.
 *
 * Idempotent: a profile without progressjson.slots is left alone.
 *
 * @return array Counts: moved (one quiz), guessed (several, lastquizid used), kept (unattributed).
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
        $lastcmid = 0;
        if (!empty($profile->lastquizid)) {
            $cm = get_coursemodule_from_instance('quiz', (int)$profile->lastquizid, 0, false, IGNORE_MISSING);
            $lastcmid = $cm ? (int)$cm->id : 0;
        }

        $target = 0;
        $how = 'kept';
        if (count($candidates) === 1) {
            $target = $candidates[0];
            $how = 'moved';
        } else if ($lastcmid && (in_array($lastcmid, $candidates, true) || !$candidates)) {
            $target = $lastcmid;
            $how = count($candidates) > 1 ? 'guessed' : 'moved';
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
