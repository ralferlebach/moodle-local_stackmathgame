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
require_once($CFG->dirroot . '/vendor/autoload.php');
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
    $quizobj = \mod_quiz\quiz_settings::create($f['quiz']->id, $f['student']->id);
    $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
    // As the unit tests do: the shortanswer questions keep the races free of the CAS, and
    // stackmathgame (adaptivemultipart) accepts only questions with parts.
    $quba->set_preferred_behaviour('immediatefeedback');
    $attempt = quiz_create_attempt($quizobj, $number, false, time(), false, $f['student']->id);
    quiz_start_new_attempt($quizobj, $quba, $attempt, $number, time());
    quiz_attempt_save_started($quizobj, $quba, $attempt);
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
    foreach (profile_service::node_slots($progress, $f['cmid']) as $entry) {
        if (!empty($entry['pendinggrant'])) {
            $qbe = (int)$entry['qbe'];
        }
    }
    $attempt = race_attempt($f, 2);
    $r = race_interleave(
        ['action' => 'submit', 'userid' => $f['student']->id, 'attemptid' => $attempt, 'slot' => 2, 'answer' => 'frog'],
        'submit_before_write',
        ['action' => 'retry', 'data' => ['profileid' => race_state($f)[0]->id, 'cmid' => $f['cmid'],
            'quizid' => $f['quiz']->id, 'slot' => 2, 'qbe' => $qbe, 'stashitemid' => $itemid, 'itemkey' => '', 'attempt' => 1]]
    );
    [, $scenes] = race_state($f);
    race_check($r['a']['ok'] && $r['b']['ok'], 'answer and retry completed ' . race_errors($r));
    race_check($r['bwaited'], 'the retry waited for the profile lock the answer held');
    race_check(race_quantity((int)$f['student']->id, $itemid) === 1, 'item paid exactly once');
    race_check(!empty($scenes[1]['grants']['stash']['itemkey']), 'the ledger of the moved scene survived the answer');
    race_check(!empty($scenes[2]['solved']), 'the answered scene is solved');
    // A second retry finds the ledger.
    $again = race_start(['action' => 'retry', 'data' => ['profileid' => race_state($f)[0]->id, 'cmid' => $f['cmid'],
        'quizid' => $f['quiz']->id, 'slot' => 2, 'qbe' => $qbe, 'stashitemid' => $itemid, 'itemkey' => '', 'attempt' => 1]]);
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
