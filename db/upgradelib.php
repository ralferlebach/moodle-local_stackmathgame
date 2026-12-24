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
 * Give scene entries without a proven question identity the question their own submission proves,
 * and keep the others apart (issue #22, AK04).
 *
 * Which question a scene entry was earned for cannot be read from its slot number: before the
 * entry was written the teacher may have replaced the question or reordered the quiz. The
 * 2026121500 step nevertheless gave every entry without "qbe" the question in its slot at upgrade
 * time. This step replaces that guess with the record of the very submission that wrote the entry:
 *
 * - Candidates are entries without qbe; entries the 2026121500 step gave a qbe ("given" in its
 *   migration line) that were not written by a submission since; and entries an earlier run of
 *   this step decided - by time alone (2026121600, "attempttime", "requestwindow") or by a record
 *   that was merely near ("submitrecord", the 2026122200 run) - that were not written since.
 * - The entry's time T is when it was earned: solvedat for a solved entry, otherwise lastsubmitted.
 *   An entry without either cannot be tied to a submission ("notime").
 * - Evidence is the request that wrote the entry, not something near it. That request did three
 *   things in this order: the question engine stored the graded step (time s), the entry was written
 *   (T), the submission was logged (an "answer_submitted" row of local_stackmathgame_eventlog, time
 *   r) - and it named its attempt, slot and question in that row. A record proves the entry only
 *   when its own attempt still exists and shows exactly this:
 *     1. the attempt is the player's, at this quiz, and holds the record's question in that slot;
 *     2. a graded step of that question with s <= T <= r - the entry was written while that request
 *        ran (r - s at most two minutes, r - T at most 30 seconds). An independent answer to
 *        another question that merely fell near T starts after T or was logged before it;
 *     3. the step's mark is what the entry says: right for a solved entry, never a wrong, partial or
 *        ungraded one; and where T is also the entry's last submission, the record's state is the
 *        entry's state.
 * - A record alone proves nothing (re-audit 23.12.2026): when its attempt was deleted, no recorded
 *   datum ties the entry to it - the entry never stored its attempt - and the only record left near
 *   T may be another question's ("noattempt"). Being the only plausible candidate is no proof.
 * - A matching request is still only a matching request (re-audit 2026122300): another question answered
 *   right in the very same second would match as well, and if the entry's own record were lost it would
 *   be the only one. So the request must also be the only one that can have written the entry. Two
 *   recorded facts exclude every other, and both are required:
 *     4. the attempt was open when the entry was written - started before T, not finished before it.
 *        A player has one open attempt per quiz and only an open attempt takes answers, so no other
 *        attempt, deleted or not, can have answered at T ("notopen" otherwise);
 *     5. the scene's history is complete: the entry counts the submissions that wrote it ("attempts"),
 *        and the log holds exactly that many for this scene. A lost record leaves one too few, a
 *        record from before a reset one too many ("incomplete" otherwise).
 *   Where the old data does not show both, the question stays open: the entry is kept apart.
 * - Records that prove the entry for different questions: "ambiguous". Otherwise the reason names
 *   what was missing: "nosolve" (the step was not right), "nograde" (no graded step), "conflict"
 *   (another player's attempt, another question, another state), "notthisrequest" (the attempt's
 *   steps are not around T), "noattempt"; without any record near T "later", "noevent" or "norecord".
 * - Random slots are decided the same way; the question proven is kept, and it counts for the slot
 *   only while the slot's pool holds it (profile_service::scene_keys()).
 * - Proven: the entry gets (or keeps, or is corrected to) that qbe; it then follows its question
 *   through any reorder, and drops out when the question is gone.
 * - Not proven: the entry leaves the active progress and is kept under
 *   progressjson.unattributed[cmid][slot] with its reason. It no longer counts for solves, rewards,
 *   quest stages or the HUD. Nothing is deleted; score, XP and currencies are never changed.
 * - Entries of activities that no longer exist are left as they are (nothing counts them).
 *
 * Every profile touched gets one migration line listing each decision and its evidence, marked
 * "evidence": "onlyrequest"; a profile with that mark is not looked at again, so a second run
 * changes nothing. Entries earlier runs kept apart stay apart: what wider evidence could not prove
 * is not proven by narrower. An entry the 2026122200 or 2026122300 run attributed and this one cannot prove is
 * kept apart with everything it held - its grant ledger, number and the question assumed then
 * ("guessedqbe") - and nothing is taken back: score, XP and items stay with the player.
 *
 * The evidence is read once per profile and quiz, as a stream that keeps only the records near a
 * candidate's time - not once per entry - and each attempt is loaded once.
 *
 * It runs as an adhoc task on a live site (task\attribute_scenes), so it writes like every other
 * writer: the reading on one read, then each profile under its lock on a fresh read
 * (profile_service::modify_progress()), changing only entries whose submission fields are still the
 * ones decided on. An entry answered, reset or deleted in between keeps what the live path wrote
 * ("skipped" in the line); a deleted profile is not brought back.
 *
 * @param int $version The upgrade step running this.
 * @param int $onlyprofile One profile only (tests, a later re-run by an administrator); 0 for all.
 * @return array Counts: attributed, confirmed, corrected, unattributed, skipped (entries), profiles (changed).
 */
function local_stackmathgame_upgrade_attribute_scene_qbe(int $version = 2026122400, int $onlyprofile = 0): array {
    global $CFG, $DB;
    require_once($CFG->dirroot . '/question/engine/lib.php');

    // The request that wrote an entry logs its record at its end: at T or a few seconds after.
    $recordspan = 30;
    // The request graded its answer before it wrote the entry: the graded step is at T or before.
    $gradespan = 120;
    $report = ['attributed' => 0, 'confirmed' => 0, 'corrected' => 0, 'unattributed' => 0, 'skipped' => 0, 'profiles' => 0];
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
            $activities[$cmid] = $cm ? ['quizid' => (int)$cm->instance] : null;
        }
        return $activities[$cmid];
    };
    $entryofquestion = [];
    $qbeof = static function (int $questionid) use ($DB, &$entryofquestion): int {
        if (!array_key_exists($questionid, $entryofquestion)) {
            $entryofquestion[$questionid] = $questionid
                ? (int)$DB->get_field('question_versions', 'questionbankentryid', ['questionid' => $questionid])
                : 0;
        }
        return $entryofquestion[$questionid];
    };
    // The processed game submissions of a profile in one quiz near the times asked for, read once as
    // a stream; of the others only whether the slot has any before or after.
    $records = static function (int $profileid, int $quizid, array $wanted) use ($DB, $recordspan, $gradespan): array {
        $found = [];
        foreach ($wanted as $key => $want) {
            $found[$key] = ['near' => [], 'earlier' => [], 'before' => false, 'after' => false, 'count' => 0];
        }
        $rows = $DB->get_recordset(
            'local_stackmathgame_eventlog',
            ['profileid' => $profileid, 'quizid' => $quizid, 'eventtype' => 'answer_submitted'],
            'timecreated, id',
            'id, questionid, payloadjson, timecreated'
        );
        foreach ($rows as $row) {
            $payload = json_decode((string)$row->payloadjson, true);
            if (!is_array($payload) || (array_key_exists('processed', $payload) && empty($payload['processed']))) {
                continue;
            }
            $logged = (int)($payload['sceneslot'] ?? ($payload['slot'] ?? 0));
            $at = (int)$row->timecreated;
            foreach ($wanted as $key => $want) {
                if ($want['slot'] !== $logged) {
                    continue;
                }
                $found[$key]['count']++;
                if ($at < $want['time']) {
                    $found[$key]['before'] = true;
                    if ($at >= $want['time'] - $gradespan) {
                        // A submission logged just before: its graded step is its own.
                        $found[$key]['earlier'][] = [(int)($payload['attemptid'] ?? 0), (int)($payload['slot'] ?? $logged), $at];
                    }
                } else if ($at > $want['time'] + $recordspan) {
                    $found[$key]['after'] = true;
                } else {
                    $found[$key]['near'][] = [
                        'time' => $at,
                        'attemptid' => (int)($payload['attemptid'] ?? 0),
                        'qslot' => (int)($payload['slot'] ?? $logged),
                        'questionid' => (int)($row->questionid ?: ($payload['questionid'] ?? 0)),
                        'state' => (string)($payload['state'] ?? ''),
                    ];
                }
            }
        }
        $rows->close();
        return $found;
    };
    // The question attempt a record names, checked for owner and quiz; one attempt loaded at a time.
    $loaded = [0, null];
    $attemptof = static function (array $record, int $quizid, int $userid) use ($DB, &$loaded) {
        if ($loaded[0] !== $record['attemptid']) {
            $fields = 'id, quiz, userid, uniqueid, timestart, timefinish';
            $attempt = $record['attemptid']
                ? $DB->get_record('quiz_attempts', ['id' => $record['attemptid']], $fields)
                : false;
            $quba = null;
            if ($attempt) {
                try {
                    $quba = question_engine::load_questions_usage_by_activity((int)$attempt->uniqueid);
                } catch (\Throwable $e) {
                    // An attempt the question engine cannot read (a question type gone) shows nothing.
                    $attempt = false;
                }
            }
            $loaded = [$record['attemptid'], $attempt ? [$attempt, $quba] : null];
        }
        if ($loaded[1] === null) {
            return 'noattempt';
        }
        [$attempt, $quba] = $loaded[1];
        if ((int)$attempt->quiz !== $quizid || (int)$attempt->userid !== $userid) {
            return 'conflict';
        }
        try {
            return [$quba->get_question_attempt($record['qslot']), $attempt];
        } catch (\Throwable $e) {
            return 'conflict';
        }
    };
    // Whether the request that logged the record is the one that wrote the entry: '' or the reason.
    $contradiction = static function (
        array $record,
        array $earlier,
        int $quizid,
        int $userid,
        int $time,
        bool $solved,
        string $state
    ) use (
        $attemptof,
        $qbeof,
        $gradespan
    ): string {
        $held = $attemptof($record, $quizid, $userid);
        if (is_string($held)) {
            return $held;
        }
        [$qa, $attempt] = $held;
        $qbe = $qbeof($record['questionid']);
        if (!$qbe || (int)($qa->get_question(false)->questionbankentryid ?? 0) !== $qbe) {
            return $qbe ? 'conflict' : 'noquestion';
        }
        // The last graded step at or before the entry's time, within the request's span.
        $stepat = 0;
        $inspan = false;
        foreach ($qa->get_step_iterator() as $seq => $step) {
            $at = (int)$step->get_timecreated();
            if ($seq === 0 || $at < $record['time'] - $gradespan || $at > $record['time']) {
                continue;
            }
            $inspan = true;
            $raw = $step->get_behaviour_var('_rawfraction');
            $parts = array_filter(
                array_keys($step->get_all_data()),
                static fn($name) => strpos((string)$name, '-_rawfraction') === 0
            );
            if ($at > $time) {
                // Stored only after the entry was written: another request, graded or not.
                return 'notthisrequest';
            }
            if ($step->get_fraction() !== null || ($raw !== null && $raw !== '') || $parts) {
                $stepat = $at;
            }
        }
        foreach ($earlier as [$attemptid, $qslot, $at]) {
            if ($stepat && $attemptid === $record['attemptid'] && $qslot === $record['qslot'] && $at >= $stepat) {
                // That step has a record of its own, logged before the entry was written.
                return 'notthisrequest';
            }
        }
        if (!$stepat) {
            return $inspan ? 'nograde' : 'notthisrequest';
        }
        if ($solved) {
            $mark = \local_stackmathgame\local\service\answer_mark::raw_fraction($qa, $stepat);
            if ($mark === null || $mark < 0.999) {
                return 'nosolve';
            }
        }
        // Known when the entry's last submission is this one: its state is what that request wrote.
        if ($state !== '' && $record['state'] !== $state) {
            return 'conflict';
        }
        // The one attempt the player could answer in when the entry was written. Started in that very
        // second is not enough: an earlier attempt's last request may still have been running.
        $finished = (int)$attempt->timefinish;
        return (int)$attempt->timestart < $time && (!$finished || $finished >= $time) ? '' : 'notopen';
    };
    // What a decision rests on: the fields a submission rewrites. A ledger or an owed grant written
    // in the meantime does not change it; a new submission, a reset or a deletion does.
    $fingerprint = static function ($entry): string {
        if (!is_array($entry)) {
            return json_encode(['raw' => $entry]);
        }
        return json_encode(array_intersect_key($entry, array_flip(
            ['qbe', 'solved', 'state', 'fraction', 'solvedat', 'solvedorder', 'lastsubmitted', 'attempts']
        )));
    };

    $like = $DB->sql_like('progressjson', ':needle');
    $rs = $DB->get_recordset_select(
        'local_stackmathgame_profile',
        $like . ($onlyprofile ? ' AND id = :only' : ''),
        ['needle' => '%"activities"%', 'only' => $onlyprofile],
        'id',
        'id, userid, progressjson'
    );
    foreach ($rs as $profile) {
        // Phase 1, from this read: which entries are candidates and what their records prove. The
        // question engine work happens here, without holding the profile.
        $progress = json_decode((string)$profile->progressjson, true);
        if (!is_array($progress) || empty($progress['activities']) || !is_array($progress['activities'])) {
            continue;
        }
        $candidates = local_stackmathgame_upgrade_scene_candidates($progress);
        if ($candidates === null || !$candidates) {
            continue;
        }
        $plan = [];
        $wanted = [];
        $kept = [];
        foreach ($candidates as $key => $candidate) {
            [$cmid, $slot, $entry, $isguess] = $candidate;
            $act = $activity((int)$cmid);
            if ($act === null) {
                continue;
            }
            $entrydata = is_array($entry) ? $entry : ['state' => (string)$entry];
            $solved = !empty($entrydata['solved']) || (string)($entrydata['state'] ?? '') === 'gradedright';
            $last = (int)($entrydata['lastsubmitted'] ?? 0);
            $time = $solved && !empty($entrydata['solvedat']) ? (int)$entrydata['solvedat'] : $last;
            $plan[$key] = [
                'cmid' => (string)$cmid,
                'slot' => (string)$slot,
                'fingerprint' => $fingerprint($entry),
                'isguess' => $isguess,
                'proven' => 0,
                'basis' => '',
                'reason' => 'notime',
            ];
            if ($time > 0) {
                $wanted[$act['quizid']][$key] = ['slot' => (int)$slot, 'time' => $time];
                $kept[$key] = [
                    $solved,
                    $last === $time ? (string)($entrydata['state'] ?? '') : '',
                    (int)($entrydata['attempts'] ?? 0),
                ];
            }
        }
        foreach ($wanted as $quizid => $wants) {
            foreach ($records((int)$profile->id, (int)$quizid, $wants) as $key => $found) {
                [$solved, $state, $submissions] = $kept[$key];
                $proofs = [];
                $why = '';
                foreach ($found['near'] as $record) {
                    $no = $contradiction(
                        $record,
                        $found['earlier'],
                        (int)$quizid,
                        (int)$profile->userid,
                        $wants[$key]['time'],
                        $solved,
                        $state
                    );
                    if ($no === '') {
                        $proofs[$qbeof($record['questionid'])] = true;
                    } else {
                        $why = $why ?: $no;
                    }
                }
                if (count($proofs) === 1 && $found['count'] !== $submissions) {
                    // A submission of this scene is missing from the log, or one too many is in it.
                    $plan[$key]['reason'] = 'incomplete';
                } else if (count($proofs) === 1) {
                    $plan[$key]['proven'] = (int)array_key_first($proofs);
                    $plan[$key]['basis'] = 'onlyrequest';
                    $plan[$key]['reason'] = '';
                } else if ($proofs) {
                    $plan[$key]['reason'] = 'ambiguous';
                } else {
                    $plan[$key]['reason'] = $why
                        ?: ($found['after'] ? 'later' : ($found['before'] ? 'noevent' : 'norecord'));
                }
            }
        }
        if (!$plan) {
            continue;
        }
        // Phase 2, under the profile's lock on a fresh read (the profile persistence contract every
        // writer follows): only entries that are still exactly what was decided on change. A scene
        // answered, reset or deleted in the meantime keeps what the live path wrote; a profile gone
        // stays gone (issue #22, AK05).
        \local_stackmathgame\local\testing\race_barrier::reach('migration_before_profile_lock');
        $decisions = null;
        $skipped = [];
        \local_stackmathgame\local\service\profile_service::modify_progress(
            (int)$profile->id,
            static function (array $fresh) use ($plan, $version, $fingerprint, &$decisions, &$skipped): ?array {
                $decisions = ['attributed' => [], 'confirmed' => [], 'corrected' => [], 'unattributed' => []];
                $skipped = [];
                if (local_stackmathgame_upgrade_scene_candidates($fresh) === null) {
                    return null;
                }
                foreach ($plan as $key => $item) {
                    $entry = $fresh['activities'][$item['cmid']]['slots'][$item['slot']] ?? null;
                    if ($entry === null || $fingerprint($entry) !== $item['fingerprint']) {
                        $skipped[] = $key;
                        continue;
                    }
                    $kept = is_array($entry) ? $entry : ['state' => (string)$entry];
                    if ($item['proven']) {
                        $before = (int)($kept['qbe'] ?? 0);
                        $kept['qbe'] = $item['proven'];
                        $fresh['activities'][$item['cmid']]['slots'][$item['slot']] = $kept;
                        if (!$before) {
                            $decisions['attributed'][$key] = $item['proven'];
                        } else if ($before === $item['proven']) {
                            $decisions['confirmed'][$key] = $item['proven'];
                        } else {
                            $decisions['corrected'][$key] = ['from' => $before, 'to' => $item['proven']];
                        }
                        continue;
                    }
                    if ($item['isguess'] && !empty($kept['qbe'])) {
                        // A qbe given without this evidence is no evidence; it is kept for tracing only.
                        $kept['guessedqbe'] = (int)$kept['qbe'];
                        unset($kept['qbe']);
                    }
                    $kept['reason'] = $item['reason'];
                    $fresh['unattributed'][$item['cmid']][$item['slot']] = $kept;
                    unset($fresh['activities'][$item['cmid']]['slots'][$item['slot']]);
                    $decisions['unattributed'][$key] = $item['reason'];
                }
                if (!array_filter($decisions) && !$skipped) {
                    return null;
                }
                $basis = [];
                foreach ($plan as $key => $item) {
                    if ($item['basis'] !== '' && !in_array($key, $skipped, true)) {
                        $basis[$key] = $item['basis'];
                    }
                }
                $fresh['migrations'][] = [
                    'step' => 'attribute_scene_qbe',
                    'version' => $version,
                    'evidence' => 'onlyrequest',
                    'time' => time(),
                ] + array_filter($decisions) + array_filter(['basis' => $basis, 'skipped' => $skipped]);
                return $fresh;
            }
        );
        if ($decisions === null || (!array_filter($decisions) && !$skipped)) {
            continue;
        }
        foreach ($decisions as $kind => $list) {
            $report[$kind] += count($list);
        }
        $report['skipped'] += count($skipped);
        $report['profiles']++;
    }
    $rs->close();
    return $report;
}

/**
 * The scene entries of a profile whose question identity is still to be decided (issue #22).
 *
 * Entries without qbe; entries the 2026121500 step gave a qbe ("given") that no submission has
 * written since; entries an earlier run of the attribution decided - by time alone (its 2026121600
 * form, "attempttime", "requestwindow"), by a record merely near the entry ("submitrecord",
 * 2026122200) or by a matching request that need not be the only one ("requestbracket",
 * 2026122300) - that no submission has written since. Null when the profile was already decided
 * from the only possible request ("evidence": "onlyrequest"): a second run changes nothing.
 *
 * @param array $progress The decoded progressjson.
 * @return array|null Key "cmid:slot" => [cmid, slot, entry, isguess], or null when already decided.
 */
function local_stackmathgame_upgrade_scene_candidates(array $progress): ?array {
    $guessed = [];
    $recheck = [];
    foreach ((array)($progress['migrations'] ?? []) as $line) {
        $step = $line['step'] ?? '';
        if ($step === 'backfill_scene_qbe') {
            foreach ((array)($line['given'] ?? []) as $key) {
                $guessed[(string)$key] = (int)($line['time'] ?? 0);
            }
        } else if ($step === 'attribute_scene_qbe') {
            if (($line['evidence'] ?? '') === 'onlyrequest') {
                return null;
            }
            // Decisions of the earlier runs rested on time alone - the 2026121700 run
            // ("attempttime") even on answers after the entry's time, the 2026122100 run
            // ("requestwindow") on any answer shortly before it - or on a record that was only near
            // it, even without its attempt (the 2026122200 run, "submitrecord") - or on a request that
            // matched without being the only possible one (the 2026122300 run, "requestbracket"):
            // what they decided is checked again, like a guess (re-audits 23.12.2026).
            foreach (['attributed', 'confirmed', 'corrected'] as $kind) {
                foreach (array_keys((array)($line[$kind] ?? [])) as $key) {
                    $recheck[(string)$key] = (int)($line['time'] ?? 0);
                }
            }
        }
    }
    $candidates = [];
    foreach ((array)($progress['activities'] ?? []) as $cmid => $data) {
        foreach ((array)($data['slots'] ?? []) as $slot => $entry) {
            $key = $cmid . ':' . $slot;
            $since = $guessed[$key] ?? ($recheck[$key] ?? null);
            $isguess = $since !== null && is_array($entry) && (int)($entry['lastsubmitted'] ?? 0) < $since;
            if (is_array($entry) && !empty($entry['qbe']) && !$isguess) {
                continue;
            }
            $candidates[$key] = [(string)$cmid, (string)$slot, $entry, $isguess];
        }
    }
    return $candidates;
}

/**
 * Give scenes solved before acquisition numbers existed their number, once (issue #30).
 *
 * Since 2026121700 the server numbers first solves per profile under the profile's lock
 * ("tameseq"); that number is the companions' identity and order. Older solved entries get numbers
 * here, in the order they were solved: "solvedorder" (ms), else "solvedat", else "lastsubmitted".
 * Where two entries share that time their real order was never recorded; they are numbered in
 * storage order, and the migration line lists them as "ties", so the guess is visible. Scenes first
 * solved after the upgrade and before this task ran keep their order among themselves and come
 * after the older successes (see local_stackmathgame_upgrade_number_tamed_progress()). Runs under
 * each profile's lock on a fresh read. A profile numbered by this version is not looked at again.
 *
 * @param int $onlyprofile One profile only (tests, a later re-run by an administrator); 0 for all.
 * @return array Counts: numbered (entries), ties (entries in a tie), profiles (changed).
 */
function local_stackmathgame_upgrade_number_tamed(int $onlyprofile = 0): array {
    global $DB;

    $report = ['numbered' => 0, 'ties' => 0, 'profiles' => 0];
    $like = $DB->sql_like('progressjson', ':needle');
    $ids = $DB->get_fieldset_select(
        'local_stackmathgame_profile',
        'id',
        $like . ($onlyprofile ? ' AND id = :only' : ''),
        ['needle' => '%"activities"%', 'only' => $onlyprofile]
    );
    foreach ($ids as $profileid) {
        // Under the profile's lock, on a fresh read: a first solve arriving now takes its number
        // from the same counter, after this (issue #30).
        \local_stackmathgame\local\testing\race_barrier::reach('numbering_before_profile_lock');
        $result = null;
        \local_stackmathgame\local\service\profile_service::modify_progress(
            (int)$profileid,
            static function (array $progress) use (&$result): ?array {
                $result = local_stackmathgame_upgrade_number_tamed_progress($progress);
                return $result === null ? null : $result['progress'];
            }
        );
        if ($result !== null) {
            $report['numbered'] += count($result['numbered']);
            $report['ties'] += count($result['ties']);
            $report['profiles']++;
        }
    }
    return $report;
}

/**
 * Number one profile's tamed scenes in the order they were solved (issue #30).
 *
 * All solved entries, numbered or not, are put in the order they were solved: "solvedorder" (ms),
 * else "solvedat", else "lastsubmitted"; among numbered entries their numbers decide where times
 * are equal. Then they are numbered 1, 2, ... in that order. An old success therefore comes before
 * a scene first solved after the upgrade even when the task runs late and that scene already has
 * number 1; numbered entries keep their order among themselves, and only numbers that had to move
 * are listed ("renumbered"). Unnumbered entries sharing a time with another entry are listed as
 * "ties": their real order was never recorded. The counter continues after the highest number.
 *
 * @param array $progress The decoded progressjson.
 * @return array|null ['progress', 'numbered', 'ties'], or null when there is nothing to number.
 */
function local_stackmathgame_upgrade_number_tamed_progress(array $progress): ?array {
    if (empty($progress['activities']) || !is_array($progress['activities'])) {
        return null;
    }
    $lines = array_filter((array)($progress['migrations'] ?? []), static fn($l): bool => ($l['step'] ?? '') === 'number_tamed');
    $versions = array_map(static fn(array $l): int => (int)($l['version'] ?? 0), $lines);
    if ($versions && max($versions) >= 2026122100) {
        return null;
    }
    // A 2026121700 run numbered old successes after scenes first solved before it ran (issue #30):
    // such a profile is put in time order again; one in order already is left as it is.
    $reorder = (bool)$versions;
    $all = [];
    $open = 0;
    $position = 0;
    foreach ($progress['activities'] as $cmid => $data) {
        foreach ((array)($data['slots'] ?? []) as $slot => $entry) {
            if (!is_array($entry) || \local_stackmathgame\local\service\profile_service::entry_status($entry) !== 'solved') {
                continue;
            }
            $time = (int)($entry['solvedorder'] ?? 0)
                ?: ((int)($entry['solvedat'] ?? 0) ?: (int)($entry['lastsubmitted'] ?? 0)) * 1000;
            $number = (int)($entry['tameseq'] ?? 0);
            $open += $number ? 0 : 1;
            $all[] = ['cmid' => (string)$cmid, 'slot' => (string)$slot, 'time' => $time, 'number' => $number,
                'position' => $position++];
        }
    }
    if (!$open && !$reorder) {
        return null;
    }
    usort($all, static function (array $a, array $b): int {
        return [$a['time'], $a['number'] ?: PHP_INT_MAX, $a['position']]
            <=> [$b['time'], $b['number'] ?: PHP_INT_MAX, $b['position']];
    });
    $times = array_count_values(array_map(static fn(array $o): string => (string)$o['time'], $all));
    $numbered = [];
    $renumbered = [];
    $ties = [];
    $next = 0;
    foreach ($all as $item) {
        $next++;
        $key = $item['cmid'] . ':' . $item['slot'];
        $progress['activities'][$item['cmid']]['slots'][$item['slot']]['tameseq'] = $next;
        if (!$item['number']) {
            $numbered[$key] = $next;
            if ($times[(string)$item['time']] > 1) {
                $ties[] = $key;
            }
        } else if ($item['number'] !== $next) {
            $renumbered[$key] = ['from' => $item['number'], 'to' => $next];
        }
    }
    if (!$numbered && !$renumbered) {
        return null;
    }
    $progress['tameseq'] = max((int)($progress['tameseq'] ?? 0), $next);
    $progress['migrations'][] = array_filter([
        'step' => 'number_tamed',
        'version' => 2026122100,
        'time' => time(),
        'numbered' => $numbered,
        'renumbered' => $renumbered,
        'ties' => $ties,
    ]);
    return ['progress' => $progress, 'numbered' => $numbered, 'ties' => $ties];
}
