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
 * Deterministic races between real, independent processes (issues #9, #22, #24).
 *
 *     php local/stackmathgame/tests/race/race_runner.php [--scenario=NAME] [--keep]
 *
 * Run from the Moodle root of a development site with STACK, block_stash and a CAS (never a
 * production site: it creates a course, users and attempts per scenario and deletes them afterwards
 * unless --keep is given).
 *
 * Each scenario prepares a real game quiz, then starts process A with a race_barrier pause point
 * and waits until A has reached it. Then it starts process B and waits up to HOLD seconds: B either
 * finishes (it did not depend on anything A holds) or is still waiting for a lock A holds. Then A
 * is let go and both are waited for. The outcome is checked in the database. No sleep decides
 * the order: A is provably at its point before B starts, and B's state is observed, not assumed.
 *
 * Exit code 0 when every check of every scenario passed.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');
// The data generators build questions with the question engine's test helpers, which need the
// development dependencies (PHPUnit) a site installs with composer for its own tests.
// From Moodle 5.1 on they lie beside public/, not in it.
require_once((is_dir($CFG->dirroot . '/vendor') ? $CFG->dirroot : dirname($CFG->dirroot)) . '/vendor/autoload.php');
require_once($CFG->libdir . '/testing/generator/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');

use local_stackmathgame\local\service\flow_service;
use local_stackmathgame\local\service\profile_service;

[$options] = cli_get_params(['scenario' => '', 'keep' => false, 'help' => false], ['h' => 'help']);
if ($options['help']) {
    echo "php local/stackmathgame/tests/race/race_runner.php [--scenario=NAME] [--keep]\n";
    exit(0);
}

/** Seconds B is given while A holds its point. */
const RACE_HOLD = 4;

// The fixtures use shortanswer questions in place of STACK, also in page groups (issue #9).
\local_stackmathgame\local\service\page_group_resolver::$testgroupqtypes = ['shortanswer'];

$generator = new testing_data_generator();
$failures = 0;
$checks = 0;

/**
 * Record one check.
 *
 * @param bool $ok Whether it held.
 * @param string $what What was checked.
 */
function race_check(bool $ok, string $what): void {
    global $failures, $checks;
    $checks++;
    if (!$ok) {
        $failures++;
    }
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . "\n";
}

/**
 * Start a child process.
 *
 * @param array $args The child's JSON argument.
 * @return array [process, pipes]
 */
function race_start(array $args): array {
    $cmd = [PHP_BINARY, __DIR__ . '/race_child.php', json_encode($args)];
    $process = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    return [$process, $pipes, ''];
}

/**
 * Whether a child is still running; collects its output meanwhile.
 *
 * @param array $child From race_start().
 * @return bool True while it runs.
 */
function race_running(array &$child): bool {
    $child[2] .= stream_get_contents($child[1][1]) . stream_get_contents($child[1][2]);
    return proc_get_status($child[0])['running'];
}

/**
 * Wait for a child and return its result line.
 *
 * @param array $child From race_start().
 * @return array The decoded result.
 */
function race_wait(array &$child): array {
    while (race_running($child)) {
        usleep(20000);
    }
    $child[2] .= stream_get_contents($child[1][1]) . stream_get_contents($child[1][2]);
    proc_close($child[0]);
    foreach (array_reverse(explode("\n", trim($child[2]))) as $line) {
        $decoded = json_decode($line, true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }
    return ['ok' => false, 'error' => 'no result: ' . substr($child[2], -500)];
}

/**
 * Run A up to its pause point, then B, then let A go.
 *
 * @param array $a A's arguments (without dir/pause).
 * @param string $point A's pause point.
 * @param array $b B's arguments.
 * @return array ['a' => result, 'b' => result, 'bwaited' => bool (B was still running while A held its point)]
 */
function race_interleave(array $a, string $point, array $b): array {
    $dir = make_request_directory();
    $childa = race_start($a + ['dir' => $dir, 'pause' => $point]);
    $until = microtime(true) + 60;
    while (!file_exists($dir . '/' . $point . '.reached')) {
        if (!race_running($childa) || microtime(true) > $until) {
            return ['a' => race_wait($childa), 'b' => ['ok' => false, 'error' => 'A never reached ' . $point], 'bwaited' => false];
        }
        usleep(20000);
    }
    $childb = race_start($b);
    $until = microtime(true) + RACE_HOLD;
    while (race_running($childb) && microtime(true) < $until) {
        usleep(20000);
    }
    $bwaited = race_running($childb);
    touch($dir . '/' . $point . '.go');
    $resulta = race_wait($childa);
    $resultb = race_wait($childb);
    return ['a' => $resulta, 'b' => $resultb, 'bwaited' => $bwaited];
}

/**
 * A game quiz: $count shortanswer questions (score 10, XP 6 each) and the STACK question, a student.
 *
 * @param int $count Shortanswer questions.
 * @return array course, quiz, cmid, student, questions
 */
function race_fixture(int $count = 3): array {
    global $DB, $generator;
    \core\session\manager::set_user(get_admin());
    // A fresh generator per fixture: it caches the question bank it created, which went with the
    // previous fixture's course.
    $generator = new testing_data_generator();
    $course = $generator->create_course(['fullname' => 'Race fixture', 'shortname' => 'race' . random_string(6)]);
    $quiz = $generator->create_module('quiz', [
        'course' => $course->id,
        'preferredbehaviour' => 'stackmathgame',
        'questionsperpage' => 1,
    ]);
    $qgen = $generator->get_plugin_generator('core_question');
    $category = $qgen->create_question_category();
    for ($i = 0; $i < $count; $i++) {
        quiz_add_quiz_question($qgen->create_question('shortanswer', null, ['category' => $category->id])->id, $quiz);
    }
    quiz_add_quiz_question($qgen->create_question('stack', 'test3', ['category' => $category->id])->id, $quiz, 0);
    \mod_quiz\quiz_settings::create($quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
    $cmid = (int)get_coursemodule_from_instance('quiz', $quiz->id, $course->id, false, MUST_EXIST)->id;
    \local_stackmathgame\game\theme_manager::seed_default_theme();
    $config = \local_stackmathgame\game\quiz_configurator::ensure_default($cmid);
    $config->enabled = 1;
    $DB->update_record('local_stackmathgame', $config);
    \local_stackmathgame\local\service\question_map_service::ensure_for_cmid($cmid);
    for ($slot = 1; $slot <= $count; $slot++) {
        $card = flow_service::get_slot_config($cmid, $slot);
        $card['rewards']['score'] = 10;
        $card['rewards']['xp'] = 6;
        flow_service::save_slot_config($cmid, $slot, $card);
    }
    $student = $generator->create_user();
    $generator->enrol_user($student->id, $course->id, 'student');
    return ['course' => $course, 'quiz' => $quiz, 'cmid' => $cmid, 'student' => $student];
}

/**
 * Start an attempt for the fixture's student.
 *
 * @param array $f The fixture.
 * @param int $number The attempt number.
 * @return int The attempt ID.
 */
function race_attempt(array $f, int $number): int {
    global $DB;
    $quizobj = \mod_quiz\quiz_settings::create($f['quiz']->id, $f['student']->id);
    $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
    // As the unit tests do: the shortanswer questions keep the races free of the CAS, and
    // stackmathgame (adaptivemultipart) accepts only questions with parts.
    $quba->set_preferred_behaviour('immediatefeedback');
    $attempt = quiz_create_attempt($quizobj, $number, false, time(), false, $f['student']->id);
    quiz_start_new_attempt($quizobj, $quba, $attempt, $number, time());
    quiz_attempt_save_started($quizobj, $quba, $attempt);
    // Open for a while already, as an attempt is by the time somebody answers in it.
    $DB->set_field('quiz_attempts', 'timestart', time() - 600, ['id' => $attempt->id]);
    return (int)$attempt->id;
}

/**
 * Answer in this process (setup), through the production submit path.
 *
 * @param array $f The fixture.
 * @param int $attemptid The attempt.
 * @param int $slot The slot.
 * @param string $answer The answer.
 * @return array The result.
 */
function race_answer(array $f, int $attemptid, int $slot, string $answer): array {
    \core\session\manager::set_user($f['student']);
    $_POST['sesskey'] = sesskey();
    $attemptobj = \mod_quiz\quiz_attempt::create($attemptid);
    $qa = $attemptobj->get_question_attempt($slot);
    $result = \local_stackmathgame\external\submit_answer::execute($attemptid, $slot, [
        ['name' => $qa->get_qt_field_name('answer'), 'value' => $answer],
        ['name' => $qa->get_control_field_name('sequencecheck'), 'value' => (string)$qa->get_sequence_check_count()],
    ]);
    \core\session\manager::set_user(get_admin());
    return $result;
}

/**
 * Swap the questions of two slots, as a reorder leaves them, and forget cached layouts.
 *
 * @param array $f The fixture.
 * @param int $a A slot.
 * @param int $b Another slot.
 */
function race_swap(array $f, int $a, int $b): void {
    global $DB;
    $ida = $DB->get_field('quiz_slots', 'id', ['quizid' => $f['quiz']->id, 'slot' => $a]);
    $idb = $DB->get_field('quiz_slots', 'id', ['quizid' => $f['quiz']->id, 'slot' => $b]);
    $DB->set_field('quiz_slots', 'slot', -1, ['id' => $ida]);
    $DB->set_field('quiz_slots', 'slot', $a, ['id' => $idb]);
    $DB->set_field('quiz_slots', 'slot', $b, ['id' => $ida]);
    race_forget();
}

/**
 * Forget every cached layout and map view in this process.
 */
function race_forget(): void {
    foreach (['mapview', 'mapentries', 'mapsync'] as $area) {
        \cache::make_from_params(\cache_store::MODE_REQUEST, 'local_stackmathgame', $area)->purge();
    }
    \cache_helper::purge_all();
}

/**
 * The student's profile and its scenes on the quiz as it is now.
 *
 * @param array $f The fixture.
 * @return array [profile, scenes (current slot => entry), raw progress]
 */
function race_state(array $f): array {
    race_forget();
    $profile = profile_service::get_or_create_for_quiz((int)$f['student']->id, (int)$f['quiz']->id);
    $progress = profile_service::decode_json_field($profile->progressjson);
    return [$profile, profile_service::scene_slots($progress, $f['cmid']), $progress];
}

/**
 * A block_stash item in the fixture course, set as the reward of the given slots.
 *
 * @param array $f The fixture.
 * @param int[] $slots The slots.
 * @return int The item ID.
 */
function race_stash_item(array $f, array $slots): int {
    global $DB, $generator;
    $context = \context_course::instance($f['course']->id);
    $generator->create_block('stash', ['parentcontextid' => $context->id]);
    // The generator of block_stash does not match its persistents in the release tested here
    // (it sets properties the item persistent refuses), so the stash and the item are inserted.
    $stashid = $DB->insert_record('block_stash', (object)['courseid' => $f['course']->id,
        'name' => 'Race stash', 'timecreated' => time(), 'timemodified' => time()]);
    $itemid = $DB->insert_record('block_stash_items', (object)['stashid' => $stashid, 'name' => 'Race item',
        'maxnumber' => null, 'detail' => '', 'detailformat' => FORMAT_HTML, 'timecreated' => time(), 'timemodified' => time()]);
    foreach ($slots as $slot) {
        $card = flow_service::get_slot_config($f['cmid'], $slot);
        $card['rewards']['stash'] = ['itemid' => (int)$itemid, 'quantity' => 1];
        flow_service::save_slot_config($f['cmid'], $slot, $card);
    }
    race_forget();
    return (int)$itemid;
}

/**
 * The quantity of an item a user holds.
 *
 * @param int $userid The user.
 * @param int $itemid The item.
 * @return int The quantity.
 */
function race_quantity(int $userid, int $itemid): int {
    global $DB;
    return (int)$DB->get_field('block_stash_user_items', 'quantity', ['userid' => $userid, 'itemid' => $itemid]);
}

/**
 * Remove a fixture's course and user.
 *
 * @param array $f The fixture.
 */
function race_cleanup(array $f): void {
    global $options;
    if ($options['keep']) {
        return;
    }
    \core\session\manager::set_user(get_admin());
    // Without the recycle bin, whose backup reports every step on stdout.
    $bin = get_config('tool_recyclebin', 'categorybinenable');
    set_config('categorybinenable', 0, 'tool_recyclebin');
    delete_course($f['course'], false);
    delete_user($f['student']);
    set_config('categorybinenable', $bin, 'tool_recyclebin');
}

/**
 * The errors of both sides, for a check's message.
 *
 * @param array $r The result of race_interleave().
 * @return string The errors as JSON.
 */
function race_errors(array $r): string {
    return json_encode([$r['a']['error'] ?? '', $r['b']['error'] ?? '']);
}

/**
 * Whether a refused grant was logged with a reason.
 *
 * @param \stdClass $profile The profile.
 * @param string $reason The reason.
 * @return bool True when logged.
 */
function race_refused(\stdClass $profile, string $reason): bool {
    global $DB;
    $rows = $DB->get_records('local_stackmathgame_eventlog', ['profileid' => $profile->id, 'eventtype' => 'grant_refused']);
    foreach ($rows as $row) {
        if (strpos((string)$row->payloadjson, '"' . $reason . '"') !== false) {
            return true;
        }
    }
    return false;
}

$scenarios = [];

// L22b: two scenes that moved (A <-> B) are answered at the same time. A's write was computed from
// the layout state before B's; without one profile-wide read-modify-write it put B's old entry
// back, and B's solve was lost.
$scenarios['submit_submit_after_reorder'] = static function (): void {
    $f = race_fixture(3);
    $first = race_attempt($f, 1);
    race_answer($f, $first, 1, 'toad');
    race_answer($f, $first, 2, 'toad');
    race_swap($f, 1, 2);
    [$before] = race_state($f);
    $attempt = race_attempt($f, 2);
    $r = race_interleave(
        ['action' => 'submit', 'userid' => $f['student']->id, 'attemptid' => $attempt, 'slot' => 1, 'answer' => 'frog'],
        'submit_before_write',
        ['action' => 'submit', 'userid' => $f['student']->id, 'attemptid' => $attempt, 'slot' => 2, 'answer' => 'frog']
    );
    [$profile, $scenes] = race_state($f);
    race_check($r['a']['ok'] && $r['b']['ok'] && $r['a']['processed'] && $r['b']['processed'], 'both answers processed '
        . race_errors($r));
    race_check($r['bwaited'], 'B waited for the profile lock A held while deciding');
    race_check(!empty($scenes[1]['solved']) && !empty($scenes[2]['solved']), 'both moved scenes are solved');
    race_check((float)($scenes[1]['fraction'] ?? 0) === 1.0 && (float)($scenes[2]['fraction'] ?? 0) === 1.0, 'no fraction lost');
    race_check(!empty($scenes[1]['solvedat']) && !empty($scenes[2]['solvedat']), 'solvedat kept for both');
    race_check((int)$profile->xp - (int)$before->xp === 6, 'XP: exactly the two remainders (3 + 3)');
    race_check($r['a']['firstsolve'] && $r['b']['firstsolve'], 'each scene had exactly one first solve');
    race_cleanup($f);
};

// L22b + L24: an answer on one moved scene while the stash ledger of the other is written by the
// retry task. The answer's write relocates the other scene's entry; computed from a read before the
// ledger, it erased the ledger, and the item would be paid again.
$scenarios['submit_vs_ledger_after_reorder'] = static function (): void {
    $f = race_fixture(3);
    $itemid = race_stash_item($f, [2]);
    $first = race_attempt($f, 1);
    race_answer($f, $first, 1, 'toad');
    // Slot 2 solved, its grant owed (as after a failed first try).
    $stash = \local_stackmathgame\local\integration\stash_bridge::class;
    $stash::$faultbeforeledger = static function (): void {
        throw new \dml_write_exception('simulated');
    };
    race_answer($f, $first, 2, 'frog');
    $stash::$faultbeforeledger = null;
    race_swap($f, 1, 2);
    [, , $progress] = race_state($f);
    $qbe = 0;
    $pendingid = '';
    foreach (profile_service::node_slots($progress, $f['cmid']) as $entry) {
        if (!empty($entry['pendinggrant'])) {
            $qbe = (int)$entry['qbe'];
            // The task the failed grant queued is bound to its note (re-audit 21.12., #24).
            $pendingid = (string)($entry['pendinggrant']['id'] ?? '');
        }
    }
    $attempt = race_attempt($f, 2);
    $r = race_interleave(
        ['action' => 'submit', 'userid' => $f['student']->id, 'attemptid' => $attempt, 'slot' => 2, 'answer' => 'frog'],
        'submit_before_write',
        ['action' => 'retry', 'data' => ['profileid' => race_state($f)[0]->id, 'cmid' => $f['cmid'],
            'quizid' => $f['quiz']->id, 'slot' => 2, 'qbe' => $qbe, 'stashitemid' => $itemid, 'itemkey' => '',
            'pendingid' => $pendingid, 'attempt' => 1]]
    );
    [, $scenes] = race_state($f);
    race_check($r['a']['ok'] && $r['b']['ok'], 'answer and retry completed ' . race_errors($r));
    race_check($r['bwaited'], 'the retry waited for the profile lock the answer held');
    race_check(race_quantity((int)$f['student']->id, $itemid) === 1, 'item paid exactly once');
    race_check(!empty($scenes[1]['grants']['stash']['itemkey']), 'the ledger of the moved scene survived the answer');
    race_check(!empty($scenes[2]['solved']), 'the answered scene is solved');
    // A second retry finds the ledger.
    $again = race_start(['action' => 'retry', 'data' => ['profileid' => race_state($f)[0]->id, 'cmid' => $f['cmid'],
        'quizid' => $f['quiz']->id, 'slot' => 2, 'qbe' => $qbe, 'stashitemid' => $itemid, 'itemkey' => '',
        'pendingid' => $pendingid, 'attempt' => 1]]);
    race_wait($again);
    race_check(race_quantity((int)$f['student']->id, $itemid) === 1, 'a second retry pays nothing');
    race_cleanup($f);
};

// L22b: an answer while the teacher resets the progress. The reset is the later operation and must
// win; written from a read before it, the answer resurrected the cleared scenes.
$scenarios['submit_vs_reset'] = static function (): void {
    $f = race_fixture(3);
    $first = race_attempt($f, 1);
    race_answer($f, $first, 1, 'frog');
    $attempt = race_attempt($f, 2);
    $r = race_interleave(
        ['action' => 'submit', 'userid' => $f['student']->id, 'attemptid' => $attempt, 'slot' => 2, 'answer' => 'frog'],
        'submit_before_write',
        ['action' => 'reset', 'cmids' => [$f['cmid']]]
    );
    [, , $progress] = race_state($f);
    race_check($r['a']['ok'] && $r['b']['ok'], 'answer and reset completed');
    race_check($r['bwaited'], 'the reset waited for the profile lock the answer held');
    race_check(profile_service::node_slots($progress, $f['cmid']) === [], 'nothing of the activity survives the later reset');
    race_cleanup($f);
};

/**
 * A solved scene whose stash grant is still owed: the first payment failed before its ledger.
 *
 * @return array [fixture, stash item id, profile, the retry task's data]
 */
function race_owed_grant(): array {
    $f = race_fixture(3);
    $itemid = race_stash_item($f, [1]);
    $stash = \local_stackmathgame\local\integration\stash_bridge::class;
    $stash::$faultbeforeledger = static function (): void {
        throw new \dml_write_exception('simulated');
    };
    race_answer($f, race_attempt($f, 1), 1, 'frog');
    $stash::$faultbeforeledger = null;
    [$profile, $scenes] = race_state($f);
    $data = ['profileid' => $profile->id, 'cmid' => $f['cmid'], 'quizid' => $f['quiz']->id, 'slot' => 1,
        'qbe' => (int)$scenes[1]['qbe'], 'stashitemid' => $itemid, 'itemkey' => '', 'attempt' => 1];
    return [$f, $itemid, $profile, $data];
}

// L24a: a retry has decided to pay, then the progress is reset before it takes the profile lock.
// Decided again under the lock, the grant finds no solved scene: no item, no ghost ledger.
$scenarios['grant_vs_reset'] = static function (): void {
    [$f, $itemid, $profile, $data] = race_owed_grant();
    $r = race_interleave(
        ['action' => 'retry', 'data' => $data],
        'grant_before_profile_lock',
        ['action' => 'reset', 'cmids' => [$f['cmid']]]
    );
    [, , $progress] = race_state($f);
    race_check($r['a']['ok'] && $r['b']['ok'], 'retry and reset completed ' . race_errors($r));
    race_check(!$r['bwaited'], 'the reset did not have to wait (the retry held no profile lock yet)');
    race_check(race_quantity((int)$f['student']->id, $itemid) === 0, 'no item paid after the reset');
    race_check(profile_service::node_slots($progress, $f['cmid']) === [], 'no ghost ledger written after the reset');
    race_check(race_refused($profile, 'notsolved'), 'the refusal is logged with its reason');
    race_cleanup($f);
};

// L24a: a retry has decided to pay, then the teacher replaces the question.
$scenarios['grant_vs_replace'] = static function (): void {
    [$f, $itemid, $profile, $data] = race_owed_grant();
    $r = race_interleave(
        ['action' => 'retry', 'data' => $data],
        'grant_before_profile_lock',
        ['action' => 'replace', 'quizid' => $f['quiz']->id, 'slot' => 1]
    );
    race_check($r['a']['ok'] && $r['b']['ok'], 'retry and replacement completed');
    race_check(race_quantity((int)$f['student']->id, $itemid) === 0, 'no item paid for a question that is gone');
    race_check(race_refused($profile, 'questiongone'), 'refused as questiongone, and logged');
    race_cleanup($f);
};

// L24a/L23: a retry has decided to pay, then the user's data is deleted (privacy).
$scenarios['grant_vs_privacy_delete'] = static function (): void {
    global $DB;
    [$f, $itemid, $profile, $data] = race_owed_grant();
    $r = race_interleave(
        ['action' => 'retry', 'data' => $data],
        'grant_before_profile_lock',
        ['action' => 'privacy', 'userid' => $f['student']->id]
    );
    race_check($r['a']['ok'] && $r['b']['ok'], 'retry and deletion completed ' . race_errors($r));
    race_check(!$DB->record_exists('local_stackmathgame_profile', ['id' => $profile->id]), 'the profile is gone');
    race_check(race_quantity((int)$f['student']->id, $itemid) === 0, 'no item paid to a deleted profile');
    race_check(!$DB->record_exists_select(
        'task_adhoc',
        $DB->sql_like('customdata', ':p'),
        ['p' => '%"profileid":' . (int)$profile->id . ',%']
    ), 'no retry task left for the deleted profile');
    race_cleanup($f);
};

// L24c: two scenes rewarding the same item are solved at the same time. The second grant waits for
// the item lock the first holds until its commit (A stops after taking it); both are paid, each once.
$scenarios['two_scenes_same_item'] = static function (): void {
    $f = race_fixture(3);
    $itemid = race_stash_item($f, [1, 2]);
    $attempt = race_attempt($f, 1);
    $r = race_interleave(
        ['action' => 'submit', 'userid' => $f['student']->id, 'attemptid' => $attempt, 'slot' => 1, 'answer' => 'frog'],
        'grant_before_profile_lock',
        ['action' => 'submit', 'userid' => $f['student']->id, 'attemptid' => $attempt, 'slot' => 2, 'answer' => 'frog']
    );
    [$profile, $scenes] = race_state($f);
    $bothfirst = $r['a']['ok'] && $r['b']['ok'] && $r['a']['firstsolve'] && $r['b']['firstsolve'];
    race_check($bothfirst, 'both scenes solved for the first time');
    race_check($r['bwaited'], 'the second grant waited for the item lock');
    race_check(race_quantity((int)$f['student']->id, $itemid) === 2, 'two scenes, two items');
    race_check(!empty($scenes[1]['grants']['stash']) && !empty($scenes[2]['grants']['stash']), 'both ledgers written');
    race_check((int)$profile->xp === 12, 'XP of two scenes, nothing twice');
    race_cleanup($f);
};

// L09a: two variants of a pick-2 node answered at the same time: two positions, each paid once.
$scenarios['node_two_variants'] = static function (): void {
    global $DB;
    $f = race_fixture(3);
    $DB->set_field_select('quiz_slots', 'page', 1, 'quizid = ? AND slot <= 3', [$f['quiz']->id]);
    race_forget();
    $card = flow_service::get_slot_config($f['cmid'], 1);
    $card['group'] = ['mode' => 'alternatives', 'pick' => 2, 'strategy' => 'first'];
    flow_service::save_slot_config($f['cmid'], 1, $card);
    race_forget();
    $attempt = race_attempt($f, 1);
    $r = race_interleave(
        ['action' => 'submit', 'userid' => $f['student']->id, 'attemptid' => $attempt, 'slot' => 1, 'answer' => 'frog'],
        'submit_before_write',
        ['action' => 'submit', 'userid' => $f['student']->id, 'attemptid' => $attempt, 'slot' => 2, 'answer' => 'frog']
    );
    [$profile] = race_state($f);
    race_check($r['a']['ok'] && $r['b']['ok'], 'both answers completed ' . json_encode([$r['a'], $r['b']]));
    race_check($r['bwaited'], 'the second variant waited for the node lock');
    race_check((int)$profile->xp === 12 && (int)$profile->score === 20, 'pick 2: two positions paid, each once');
    race_cleanup($f);
};

// L22c: an answer has read the profile and resolved its scene; before it takes the profile lock the
// player's data is deleted. Under the lock it finds no profile under the ID it locked: nothing is
// written, no new profile is made, and the lock it releases is the one it took.
$scenarios['submit_vs_profile_delete'] = static function (): void {
    global $DB;
    $f = race_fixture(3);
    $first = race_attempt($f, 1);
    race_answer($f, $first, 1, 'frog');
    $attempt = race_attempt($f, 2);
    $r = race_interleave(
        ['action' => 'submit', 'userid' => $f['student']->id, 'attemptid' => $attempt, 'slot' => 2, 'answer' => 'frog'],
        'submit_before_profile_lock',
        ['action' => 'privacy', 'userid' => $f['student']->id]
    );
    race_check($r['a']['ok'] && $r['b']['ok'], 'answer and deletion completed ' . race_errors($r));
    race_check(empty($r['a']['processed']), 'the answer was not counted for a deleted profile');
    race_check(
        !$DB->record_exists('local_stackmathgame_profile', ['userid' => $f['student']->id]),
        'no profile written or created after the deletion'
    );
    // The lock was released: the next answer is processed at once.
    $next = race_attempt($f, 3);
    $after = race_start(['action' => 'submit', 'userid' => $f['student']->id, 'attemptid' => $next,
        'slot' => 3, 'answer' => 'frog']);
    $done = race_wait($after);
    race_check(!empty($done['processed']), 'the next answer is processed (no lock left behind) ' . json_encode($done));
    race_cleanup($f);
};

// L22c: the teacher moves the activity to another campaign label between the answer's read and its
// profile lock. The profile locked is no longer this activity's: nothing is written to either.
$scenarios['submit_vs_label_change'] = static function (): void {
    global $DB;
    $f = race_fixture(3);
    $first = race_attempt($f, 1);
    race_answer($f, $first, 1, 'frog');
    [$profile] = race_state($f);
    $attempt = race_attempt($f, 2);
    $r = race_interleave(
        ['action' => 'submit', 'userid' => $f['student']->id, 'attemptid' => $attempt, 'slot' => 2, 'answer' => 'frog'],
        'submit_before_profile_lock',
        ['action' => 'relabel', 'cmid' => $f['cmid']]
    );
    race_check($r['a']['ok'] && $r['b']['ok'], 'answer and label change completed ' . race_errors($r));
    race_check(empty($r['a']['processed']), 'the answer was not counted under the old label');
    $old = $DB->get_record('local_stackmathgame_profile', ['id' => $profile->id]);
    race_check(
        $old->progressjson === $profile->progressjson && (int)$old->xp === (int)$profile->xp,
        'the old label\'s profile is unchanged'
    );
    race_check(
        $DB->count_records('local_stackmathgame_profile', ['userid' => $f['student']->id]) === 1,
        'no profile of the new label written under the old lock'
    );
    race_cleanup($f);
};

// L24c: a grant has failed and is about to be noted as owed; before the note takes the profile lock
// the teacher resets the progress. Decided again under the lock, nothing is owed: no note, no task.
$scenarios['pending_vs_reset'] = static function (): void {
    global $DB;
    $f = race_fixture(3);
    $itemid = race_stash_item($f, [1]);
    $attempt = race_attempt($f, 1);
    $r = race_interleave(
        ['action' => 'submit', 'userid' => $f['student']->id, 'attemptid' => $attempt, 'slot' => 1, 'answer' => 'frog',
            'faultledger' => true],
        'pending_before_profile_lock',
        ['action' => 'reset', 'cmids' => [$f['cmid']]]
    );
    [$profile, , $progress] = race_state($f);
    race_check($r['a']['ok'] && $r['b']['ok'], 'answer and reset completed ' . race_errors($r));
    race_check(profile_service::node_slots($progress, $f['cmid']) === [], 'no owed note after the reset');
    race_check(!$DB->record_exists_select(
        'task_adhoc',
        $DB->sql_like('customdata', ':p'),
        ['p' => '%"profileid":' . (int)$profile->id . ',%']
    ), 'no retry task for a debt that is gone');
    race_check(race_quantity((int)$f['student']->id, $itemid) === 0, 'nothing paid');
    race_cleanup($f);
};

// L24c: as above, the player's data is deleted instead: no note on a profile that is gone, no task.
$scenarios['pending_vs_delete'] = static function (): void {
    global $DB;
    $f = race_fixture(3);
    race_stash_item($f, [1]);
    $attempt = race_attempt($f, 1);
    [$profile] = race_state($f);
    $r = race_interleave(
        ['action' => 'submit', 'userid' => $f['student']->id, 'attemptid' => $attempt, 'slot' => 1, 'answer' => 'frog',
            'faultledger' => true],
        'pending_before_profile_lock',
        ['action' => 'privacy', 'userid' => $f['student']->id]
    );
    race_check($r['a']['ok'] && $r['b']['ok'], 'answer and deletion completed ' . race_errors($r));
    race_check(!$DB->record_exists('local_stackmathgame_profile', ['userid' => $f['student']->id]), 'no profile written');
    race_check(!$DB->record_exists_select(
        'task_adhoc',
        $DB->sql_like('customdata', ':p'),
        ['p' => '%"profileid":' . (int)$profile->id . ',%']
    ), 'no retry task for a deleted profile');
    race_cleanup($f);
};

/**
 * Run A to its pause point, do $between in this process, then let A go (custom interleavings).
 *
 * @param array $a Process A's arguments.
 * @param string $point A's pause point.
 * @param callable $between What happens while A waits there.
 * @return array A's result.
 */
function race_hold(array $a, string $point, callable $between): array {
    $dir = make_request_directory();
    $childa = race_start($a + ['dir' => $dir, 'pause' => $point]);
    $until = microtime(true) + 60;
    while (!file_exists($dir . '/' . $point . '.reached')) {
        if (!race_running($childa) || microtime(true) > $until) {
            return race_wait($childa) + ['ok' => false, 'error' => 'A never reached ' . $point];
        }
        usleep(20000);
    }
    $between();
    touch($dir . '/' . $point . '.go');
    return race_wait($childa);
}

/**
 * Turn one solved scene of the fixture's student into an entry of the time before 2026121500:
 * no question, no acquisition number, solved at the given time.
 *
 * @param array $f The fixture.
 * @param int $slot The slot.
 */
function race_make_legacy(array $f, int $slot): void {
    global $DB;
    [$profile, , $progress] = race_state($f);
    $entry = &$progress['activities'][(string)$f['cmid']]['slots'][(string)$slot];
    unset($entry['qbe'], $entry['tameseq']);
    unset($entry);
    $progress['tameseq'] = 0;
    $DB->set_field('local_stackmathgame_profile', 'progressjson', json_encode($progress), ['id' => $profile->id]);
}

// B (re-audit 21.12.): the scene decision runs on a live site. It has read the profile and decided
// slot 1; before it takes the profile lock the player solves slot 2. Under the lock it reads again:
// slot 1 gets its question, slot 2 keeps everything the answer wrote (nothing overwritten by the
// task's earlier read), and a second run changes nothing.
$scenarios['migration_vs_submit'] = static function (): void {
    $f = race_fixture(3);
    race_answer($f, race_attempt($f, 1), 1, 'frog');
    race_make_legacy($f, 1);
    [$profile] = race_state($f);
    $attempt = race_attempt($f, 2);
    $before = null;
    $a = race_hold(
        ['action' => 'migrate', 'profileid' => (int)$profile->id],
        'migration_before_profile_lock',
        static function () use ($f, $attempt, &$before): void {
            $before = race_answer($f, $attempt, 2, 'frog');
        }
    );
    [$after, $scenes, $progress] = race_state($f);
    race_check(!empty($a['ok']) && !empty($before['processed']), 'decision and answer completed ' . json_encode([$a, $before]));
    race_check((int)($a['report']['attributed'] ?? 0) === 1, 'slot 1 was given its question ' . json_encode($a['report'] ?? []));
    race_check(!empty($scenes[2]['solved']) && !empty($scenes[2]['qbe']), 'slot 2 keeps the answer written meanwhile');
    race_check(!empty($scenes[1]['solved']) && !empty($scenes[1]['qbe']), 'slot 1 counts with its question');
    race_check((int)$after->xp === 12, 'XP of both scenes kept (' . $after->xp . ')');
    $again = race_wait(race_start(['action' => 'migrate', 'profileid' => (int)$profile->id]));
    race_check((int)($again['report']['profiles'] ?? -1) === 0, 'a second run changes nothing');
    race_cleanup($f);
};

// B: the decision has read slot 1 as an old entry; before its lock the player answers slot 1 again.
// The entry is now the answer's own (with its question): the task leaves it ("skipped"), it does not
// put back the old read.
$scenarios['migration_vs_same_scene'] = static function (): void {
    $f = race_fixture(3);
    race_answer($f, race_attempt($f, 1), 1, 'frog');
    race_make_legacy($f, 1);
    [$profile] = race_state($f);
    $attempt = race_attempt($f, 2);
    $a = race_hold(
        ['action' => 'migrate', 'profileid' => (int)$profile->id],
        'migration_before_profile_lock',
        static function () use ($f, $attempt): void {
            race_answer($f, $attempt, 1, 'frog');
        }
    );
    [, $scenes, $progress] = race_state($f);
    race_check(!empty($a['ok']), 'decision completed ' . json_encode($a));
    race_check(
        (int)($a['report']['skipped'] ?? 0) === 1,
        'the answered entry was left as answered ' . json_encode($a['report'] ?? [])
    );
    race_check(
        !empty($scenes[1]['qbe']) && !empty($scenes[1]['solved']) && isset($scenes[1]['replaced']),
        'the answer\'s entry is kept, the old one only as its trace'
    );
    race_check(empty($progress['unattributed']), 'nothing set apart');
    race_cleanup($f);
};

// B: the teacher resets the progress while the decision waits for its lock: nothing comes back.
$scenarios['migration_vs_reset'] = static function (): void {
    $f = race_fixture(3);
    race_answer($f, race_attempt($f, 1), 1, 'frog');
    race_make_legacy($f, 1);
    [$profile] = race_state($f);
    $r = race_interleave(
        ['action' => 'migrate', 'profileid' => (int)$profile->id],
        'migration_before_profile_lock',
        ['action' => 'reset', 'cmids' => [$f['cmid']]]
    );
    [, , $progress] = race_state($f);
    race_check($r['a']['ok'] && $r['b']['ok'], 'decision and reset completed ' . race_errors($r));
    race_check(profile_service::node_slots($progress, $f['cmid']) === [], 'no entry brought back after the reset');
    race_check(empty($progress['unattributed'][(string)$f['cmid']]), 'nothing set apart from before the reset');
    race_cleanup($f);
};

// B: the player's data is deleted while the decision waits for its lock: no profile comes back.
$scenarios['migration_vs_delete'] = static function (): void {
    global $DB;
    $f = race_fixture(3);
    race_answer($f, race_attempt($f, 1), 1, 'frog');
    race_make_legacy($f, 1);
    [$profile] = race_state($f);
    $r = race_interleave(
        ['action' => 'migrate', 'profileid' => (int)$profile->id],
        'migration_before_profile_lock',
        ['action' => 'privacy', 'userid' => $f['student']->id]
    );
    race_check($r['a']['ok'] && $r['b']['ok'], 'decision and deletion completed ' . race_errors($r));
    race_check(!$DB->record_exists('local_stackmathgame_profile', ['id' => $profile->id]), 'the deleted profile stays deleted');
    race_cleanup($f);
};

// B (#30): the numbers for old successes are given late: two scenes were first solved after the
// upgrade and before the task (one of them while it waits for its lock). The old success comes first,
// the two new ones keep their order after it; no number twice, the counter continues after them.
$scenarios['numbering_vs_two_solves'] = static function (): void {
    $f = race_fixture(3);
    race_answer($f, race_attempt($f, 1), 1, 'frog');
    race_make_legacy($f, 1);
    // An old success: solved long before anything numbered.
    global $DB;
    [$profile, , $progress] = race_state($f);
    $progress['activities'][(string)$f['cmid']]['slots']['1']['qbe'] = (int)$DB->get_field_sql(
        'SELECT r.questionbankentryid FROM {question_references} r JOIN {quiz_slots} s ON s.id = r.itemid
          WHERE r.component = ? AND r.questionarea = ? AND s.quizid = ? AND s.slot = 1',
        ['mod_quiz', 'slot', $f['quiz']->id]
    );
    $progress['activities'][(string)$f['cmid']]['slots']['1']['solvedorder'] = (time() - 86400) * 1000;
    $DB->set_field('local_stackmathgame_profile', 'progressjson', json_encode($progress), ['id' => $profile->id]);
    $attempt = race_attempt($f, 2);
    race_answer($f, $attempt, 2, 'frog');
    $a = race_hold(
        ['action' => 'number', 'profileid' => (int)$profile->id],
        'numbering_before_profile_lock',
        static function () use ($f, $attempt): void {
            race_answer($f, $attempt, 3, 'frog');
        }
    );
    [, , $progress] = race_state($f);
    $slots = profile_service::node_slots($progress, $f['cmid']);
    $numbers = [(int)($slots['1']['tameseq'] ?? 0), (int)($slots['2']['tameseq'] ?? 0), (int)($slots['3']['tameseq'] ?? 0)];
    race_check(!empty($a['ok']), 'numbering completed ' . json_encode($a));
    race_check($numbers === [1, 2, 3], 'old success first, the two new ones after it in their order ' . json_encode($numbers));
    race_check((int)($progress['tameseq'] ?? 0) === 3, 'the counter continues after the highest number');
    $again = race_wait(race_start(['action' => 'number', 'profileid' => (int)$profile->id]));
    race_check((int)($again['report']['profiles'] ?? -1) === 0, 'a second run changes nothing');
    race_cleanup($f);
};

// D (#24): an owed grant's retry finds the scene reset and would clear the note; before it takes the
// profile lock the player solves the scene again and that grant fails too - a new debt with a note
// of its own. The old retry decides again under the lock: not its debt, nothing cleared, nothing
// paid. The new debt's own retry pays it once; the old one, run again, pays nothing.
$scenarios['retry_vs_new_debt'] = static function (): void {
    global $DB;
    $f = race_fixture(3);
    $itemid = race_stash_item($f, [1]);
    $first = race_answer_faulty($f, race_attempt($f, 1), 1);
    $old = race_pending_task($f);
    race_check($old !== null && !empty($old['pendingid']), 'the first debt has a note and a bound task');
    race_wait(race_start(['action' => 'reset', 'cmids' => [$f['cmid']]]));
    $DB->delete_records('task_adhoc', ['classname' => '\\local_stackmathgame\\task\\retry_stash_grant']);
    $attempt = race_attempt($f, 2);
    $a = race_hold(
        ['action' => 'retry', 'data' => $old],
        'grant_before_profile_lock',
        static function () use ($f, $attempt): void {
            race_answer_faulty($f, $attempt, 1);
        }
    );
    [, $scenes] = race_state($f);
    $new = race_pending_task($f);
    race_check(!empty($a['ok']), 'the old retry ran ' . json_encode($a));
    race_check(
        $new !== null && (string)($scenes[1]['pendinggrant']['id'] ?? '') === $new['pendingid']
            && $new['pendingid'] !== $old['pendingid'],
        'the new debt keeps its own note'
    );
    race_check(race_quantity((int)$f['student']->id, $itemid) === 0, 'nothing paid by the old retry');
    race_wait(race_start(['action' => 'retry', 'data' => $new]));
    race_check(race_quantity((int)$f['student']->id, $itemid) === 1, 'the new debt paid once');
    race_wait(race_start(['action' => 'retry', 'data' => $old]));
    race_wait(race_start(['action' => 'retry', 'data' => $new]));
    race_check(race_quantity((int)$f['student']->id, $itemid) === 1, 'no second payment by either task');
    race_cleanup($f);
};

/**
 * Answer right while the grant fails before its ledger: the grant becomes owed.
 *
 * @param array $f The fixture.
 * @param int $attemptid The attempt.
 * @param int $slot The slot.
 * @return array The child's result.
 */
function race_answer_faulty(array $f, int $attemptid, int $slot): array {
    return race_run(['action' => 'submit', 'userid' => $f['student']->id, 'attemptid' => $attemptid,
        'slot' => $slot, 'answer' => 'frog', 'faultledger' => true]);
}

/**
 * The custom data of the queued retry for the fixture's student, or null.
 *
 * @param array $f The fixture.
 * @return array|null The task's data.
 */
function race_pending_task(array $f): ?array {
    global $DB;
    [$profile] = race_state($f);
    $tasks = $DB->get_records('task_adhoc', ['classname' => '\\local_stackmathgame\\task\\retry_stash_grant'], 'id DESC');
    foreach ($tasks as $task) {
        $data = json_decode((string)$task->customdata, true);
        if ((int)($data['profileid'] ?? 0) === (int)$profile->id) {
            return $data;
        }
    }
    return null;
}

/**
 * Start a child and wait for it.
 *
 * @param array $args The child's arguments.
 * @return array The child's result.
 */
function race_run(array $args): array {
    $child = race_start($args);
    return race_wait($child);
}

// C (re-audit 22.12.): the first solve's grant has failed and is about to be noted as owed; before
// the note takes the profile lock the teacher resets the progress and the player answers again. The
// new answer is refused while the old one still holds the scene (one submission per scene at a
// time), so no new solve can slip in between; under the lock the old failure finds the scene reset:
// no note, no task. Answered again afterwards, the scene is a first solve, paid once at once.
$scenarios['pending_vs_reset_and_new_solve'] = static function (): void {
    global $DB;
    $f = race_fixture(3);
    $itemid = race_stash_item($f, [1]);
    $attempt = race_attempt($f, 1);
    $second = race_attempt($f, 2);
    $between = [];
    $a = race_hold(
        ['action' => 'submit', 'userid' => $f['student']->id, 'attemptid' => $attempt, 'slot' => 1, 'answer' => 'frog',
            'faultledger' => true],
        'pending_before_profile_lock',
        static function () use ($f, $second, &$between): void {
            race_run(['action' => 'reset', 'cmids' => [$f['cmid']]]);
            $between = race_answer($f, $second, 1, 'frog');
        }
    );
    race_check(!empty($a['ok']), 'the first answer completed ' . json_encode($a));
    race_check(empty($between['processed']) && empty($between['firstsolve']), 'no new solve while the old debt is noted');
    [, $scenes] = race_state($f);
    race_check(empty($scenes[1]['pendinggrant']) && race_pending_task($f) === null, 'no note, no task for the reset debt');
    $again = race_answer($f, $second, 1, 'frog');
    [, $scenes] = race_state($f);
    race_check(!empty($again['firstsolve']), 'answered again: a first solve');
    race_check(race_quantity((int)$f['student']->id, $itemid) === 1, 'the new solve paid once');
    race_check(!empty($scenes[1]['grants']['stash']) && empty($scenes[1]['pendinggrant']), 'paid at its own entry, nothing owed');
    race_cleanup($f);
};

// C: as above, but the old failure's note cannot be written either, so it takes the fallback and
// queues its retry without a note - after the reset, with the old solve's binding. The scene is then
// solved anew and that grant fails too: a new debt with a note and a task of its own. The fallback
// task carries the old solve's identity: it pays nothing and leaves the new note alone; the new debt
// is paid once by its own task, and running both again pays nothing.
$scenarios['fallback_vs_reset_and_new_solve'] = static function (): void {
    global $DB;
    $f = race_fixture(3);
    $itemid = race_stash_item($f, [1]);
    $attempt = race_attempt($f, 1);
    $second = race_attempt($f, 2);
    $a = race_hold(
        ['action' => 'submit', 'userid' => $f['student']->id, 'attemptid' => $attempt, 'slot' => 1, 'answer' => 'frog',
            'faultledger' => true, 'faultnote' => true],
        'fallback_before_queue',
        static function () use ($f): void {
            race_run(['action' => 'reset', 'cmids' => [$f['cmid']]]);
        }
    );
    race_check(!empty($a['ok']), 'the first answer completed ' . json_encode($a));
    $fallback = race_pending_task($f);
    race_check(
        $fallback !== null && ($fallback['pendingid'] ?? '') === '' && !empty($fallback['solveid']),
        'the fallback task carries its solve identity'
    );
    race_answer_faulty($f, $second, 1);
    [, $scenes] = race_state($f);
    $own = null;
    foreach ($DB->get_records('task_adhoc', ['classname' => '\\local_stackmathgame\\task\\retry_stash_grant']) as $task) {
        $data = json_decode((string)$task->customdata, true);
        if (($data['pendingid'] ?? '') !== '') {
            $own = $data;
        }
    }
    race_check(
        $own !== null && $own['pendingid'] === (string)($scenes[1]['pendinggrant']['id'] ?? ''),
        'the new debt has its own note'
    );
    race_check(
        (string)($scenes[1]['solveid'] ?? '') !== '' && $fallback['solveid'] !== (string)$scenes[1]['solveid'],
        'the fallback is bound to the old solve, not the new one'
    );
    race_run(['action' => 'retry', 'data' => $fallback]);
    [, $scenes] = race_state($f);
    race_check(race_quantity((int)$f['student']->id, $itemid) === 0, 'the old fallback paid nothing');
    race_check(!empty($scenes[1]['pendinggrant']['id']), 'the new note was not cleared by the old fallback');
    race_run(['action' => 'retry', 'data' => $own]);
    race_check(race_quantity((int)$f['student']->id, $itemid) === 1, 'the new debt paid once');
    race_run(['action' => 'retry', 'data' => $fallback]);
    race_run(['action' => 'retry', 'data' => $own]);
    race_check(race_quantity((int)$f['student']->id, $itemid) === 1, 'no second payment by either task');
    race_cleanup($f);
};

// C: the first solve's grant has failed; before its note is written the teacher changes the scene's
// reward to another item. The note and the task carry the item planned at the solve, not the new
// one: the retry pays neither (the reward that was earned is no longer the reward - "itemchanged",
// decided for good in the ledger), and the new item is never paid for a solve that did not earn it.
$scenarios['pending_vs_reward_change'] = static function (): void {
    global $DB;
    $f = race_fixture(3);
    $itemid = race_stash_item($f, [1]);
    $other = (int)$DB->insert_record('block_stash_items', (object)[
        'stashid' => (int)$DB->get_field('block_stash_items', 'stashid', ['id' => $itemid]), 'name' => 'Other item',
        'maxnumber' => null, 'detail' => '', 'detailformat' => FORMAT_HTML, 'timecreated' => time(), 'timemodified' => time(),
    ]);
    $attempt = race_attempt($f, 1);
    $a = race_hold(
        ['action' => 'submit', 'userid' => $f['student']->id, 'attemptid' => $attempt, 'slot' => 1, 'answer' => 'frog',
            'faultledger' => true],
        'pending_before_profile_lock',
        static function () use ($f, $other): void {
            $card = flow_service::get_slot_config($f['cmid'], 1);
            $card['rewards']['stash'] = ['itemid' => $other, 'quantity' => 1];
            flow_service::save_slot_config($f['cmid'], 1, $card);
        }
    );
    race_check(!empty($a['ok']), 'the answer completed ' . json_encode($a));
    [, $scenes] = race_state($f);
    $task = race_pending_task($f);
    race_check((int)($scenes[1]['pendinggrant']['stashitemid'] ?? 0) === $itemid, 'the note names the item planned at the solve');
    race_check($task !== null && (int)$task['stashitemid'] === $itemid, 'the task names the item planned at the solve');
    race_run(['action' => 'retry', 'data' => $task]);
    race_run(['action' => 'retry', 'data' => $task]);
    [, $scenes] = race_state($f);
    race_check(race_quantity((int)$f['student']->id, $other) === 0, 'the new item was not paid for the old solve');
    race_check(race_quantity((int)$f['student']->id, $itemid) === 0, 'the old item is no longer the reward');
    race_check(($scenes[1]['grants']['stash']['refused'] ?? '') === 'itemchanged', 'decided for good as itemchanged');
    race_check(empty($scenes[1]['pendinggrant']), 'nothing owed any more');
    race_cleanup($f);
};

// C, local inventory: as pending_vs_reset_and_new_solve, with block_stash out of play: the reward is
// the local inventory. The old failure owes nothing after the reset; the scene answered again is a
// first solve, paid once.
$scenarios['pending_vs_reset_and_new_solve_local'] = static function (): void {
    global $DB;
    $f = race_fixture(3);
    $DB->set_field('block', 'visible', 0, ['name' => 'stash']);
    race_forget();
    try {
        $attempt = race_attempt($f, 1);
        $second = race_attempt($f, 2);
        $between = [];
        $a = race_hold(
            ['action' => 'submit', 'userid' => $f['student']->id, 'attemptid' => $attempt, 'slot' => 1, 'answer' => 'frog',
                'faultledger' => true],
            'pending_before_profile_lock',
            static function () use ($f, $second, &$between): void {
                race_run(['action' => 'reset', 'cmids' => [$f['cmid']]]);
                $between = race_answer($f, $second, 1, 'frog');
            }
        );
        race_check(!empty($a['ok']), 'the first answer completed ' . json_encode($a));
        race_check(empty($between['firstsolve']), 'no new solve while the old debt is noted');
        race_check(race_pending_task($f) === null, 'no task for the reset debt');
        $again = race_answer($f, $second, 1, 'frog');
        [$profile, $scenes] = race_state($f);
        $held = (int)$DB->get_field_sql(
            'SELECT SUM(quantity) FROM {local_stackmathgame_inventory} WHERE profileid = ?',
            [$profile->id]
        );
        race_check(!empty($again['firstsolve']), 'answered again: a first solve');
        race_check($held === 1, 'the new solve paid once (local inventory)');
        race_check(
            !empty($scenes[1]['grants']['stash']) && empty($scenes[1]['pendinggrant']),
            'paid at its own entry, nothing owed'
        );
    } finally {
        $DB->set_field('block', 'visible', 1, ['name' => 'stash']);
        race_forget();
    }
    race_cleanup($f);
};

// C (re-audit 23.12.): the scene's reward keeps its item and changes its quantity while the debt is
// open - before the item is written at the answer itself, before the owed note, and before the retry.
// Every time the quantity planned at the solve is paid, once, and the ledger names it.
foreach (
    [
        'quantity_change_vs_immediate_grant' => ['grant_before_profile_lock', []],
        'quantity_change_vs_pending' => ['pending_before_profile_lock', ['faultledger' => true]],
        'quantity_change_vs_fallback' => ['fallback_before_queue', ['faultledger' => true, 'faultnote' => true]],
    ] as $name => [$point, $faults]
) {
    $scenarios[$name] = static function () use ($point, $faults): void {
        $f = race_fixture(3);
        $itemid = race_stash_item($f, [1]);
        $card = static function (int $quantity) use ($f, $itemid): void {
            $config = flow_service::get_slot_config($f['cmid'], 1);
            $config['rewards']['stash'] = ['itemid' => $itemid, 'quantity' => $quantity];
            flow_service::save_slot_config($f['cmid'], 1, $config);
            race_forget();
        };
        $card(3);
        $attempt = race_attempt($f, 1);
        $a = race_hold(
            [
                'action' => 'submit',
                'userid' => $f['student']->id,
                'attemptid' => $attempt,
                'slot' => 1,
                'answer' => 'frog',
            ] + $faults,
            $point,
            static function () use ($card): void {
                $card(9);
            }
        );
        race_check(!empty($a['ok']), 'the answer completed ' . json_encode($a));
        [, $scenes] = race_state($f);
        race_check((int)($scenes[1]['rewardplan']['quantity'] ?? 0) === 3, 'the solve planned three');
        if ($faults) {
            $task = race_pending_task($f);
            race_check($task !== null && race_quantity((int)$f['student']->id, $itemid) === 0, 'owed, not paid yet');
            race_run(['action' => 'retry', 'data' => $task]);
            race_run(['action' => 'retry', 'data' => $task]);
        }
        [, $scenes] = race_state($f);
        race_check(race_quantity((int)$f['student']->id, $itemid) === 3, 'three paid, not nine, once');
        race_check((int)($scenes[1]['grants']['stash']['quantity'] ?? 0) === 3, 'the ledger names three');
        race_check(empty($scenes[1]['pendinggrant']), 'nothing owed any more');
        race_cleanup($f);
    };
}

if (!$options['scenario']) {
    // Every scenario in a process of its own: a scenario deletes its course at the end, and what a
    // process has cached about it must not reach the next one.
    $failed = 0;
    foreach (array_keys($scenarios) as $name) {
        passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --scenario=' . escapeshellarg($name)
            . ($options['keep'] ? ' --keep' : ''), $rc);
        $failed += $rc ? 1 : 0;
    }
    echo sprintf("%d scenarios, %d failed\n", count($scenarios), $failed);
    exit($failed ? 1 : 0);
}
$selected = array_intersect_key($scenarios, [$options['scenario'] => true]);
if (!$selected) {
    cli_error('Unknown scenario ' . $options['scenario'] . '; known: ' . implode(', ', array_keys($scenarios)));
}
foreach ($selected as $name => $scenario) {
    echo "== $name\n";
    try {
        $scenario();
    } catch (\Throwable $e) {
        race_check(false, 'scenario aborted: ' . get_class($e) . ': ' . $e->getMessage());
    }
}
echo sprintf("%d checks, %d failed\n", $checks, $failures);
exit($failures ? 1 : 0);
