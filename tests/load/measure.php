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
 * One-off measurement (issue #27, L27b): reads, writes, time and memory of the paths that scale.
 *
 * Builds its own fixtures on a disposable development site and removes them afterwards:
 *  - quizzes of 10, 30 and 300 slots (STACK "test3", needs the CAS): the attempt page's map read cold and
 *    warm, an explicit rebuild (sync) with nothing changed and after a removed slot, and a
 *    submission of a wrong answer;
 *  - 10, 100 and 1000 active designs: the Studio gallery's first page and the settings page's
 *    design list;
 *  - a player with 10 000 log entries and a profile across 300 scenes: the privacy export.
 * Each figure is the median and p95 of the repetitions (cold: caches purged before each run).
 *
 * Budgets: the hard ones are the PHPUnit regressions in query_budget_test (constant card lookups,
 * submit independent of the quiz length, no writes on read paths and on an unchanged sync). The
 * figures printed here are informative and are recorded once in the session protocol.
 *
 *   php tests/load/measure.php [repetitions=20] > measure.json
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);
require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/user/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
// The question generator includes the question engine's test helpers, which extend PHPUnit
// classes: the development site's Composer autoloader provides them.
require_once((is_dir($CFG->dirroot . '/vendor') ? $CFG->dirroot : dirname($CFG->dirroot)) . '/vendor/autoload.php');
require_once($CFG->libdir . '/testing/generator/lib.php');

use local_stackmathgame\local\service\question_map_service;

$reps = max(3, (int)($argv[1] ?? 20));
$CFG->debug = 0;
$CFG->debugdisplay = 0;
\core\session\manager::set_user(get_admin());
$generator = new testing_data_generator();
$questiongen = $generator->get_plugin_generator('core_question');

/**
 * Run a callable $reps times and report reads, writes, ms and memory (median, p95, max).
 *
 * @param int $reps Repetitions.
 * @param callable $work The work.
 * @param callable|null $before Run before each repetition, not measured (e.g. purge caches).
 * @return array The figures.
 */
function smg_measure(int $reps, callable $work, ?callable $before = null): array {
    global $DB;
    $runs = [];
    for ($i = 0; $i < $reps; $i++) {
        if ($before) {
            $before();
        }
        gc_collect_cycles();
        $mem = memory_get_usage();
        memory_reset_peak_usage();
        $reads = $DB->perf_get_reads();
        $writes = $DB->perf_get_writes();
        $t = hrtime(true);
        $work();
        $runs[] = [
            'ms' => (hrtime(true) - $t) / 1e6,
            'reads' => $DB->perf_get_reads() - $reads,
            'writes' => $DB->perf_get_writes() - $writes,
            'peakkb' => (memory_get_peak_usage() - $mem) / 1024,
        ];
    }
    $out = [];
    foreach (['ms', 'reads', 'writes', 'peakkb'] as $key) {
        $values = array_column($runs, $key);
        sort($values);
        $out[$key] = [
            'median' => round($values[intdiv(count($values), 2)], 2),
            'p95' => round($values[(int)ceil(0.95 * count($values)) - 1], 2),
            'max' => round(end($values), 2),
        ];
    }
    return $out;
}

$stamp = time() . random_int(100, 999);
$course = $generator->create_course(['fullname' => 'SMG measure ' . $stamp, 'shortname' => 'smgmeasure' . $stamp]);
$category = $questiongen->create_question_category();
$result = ['repetitions' => $reps, 'moodle' => $CFG->release, 'db' => $DB->get_dbfamily(), 'php' => PHP_VERSION];
\local_stackmathgame\game\theme_manager::seed_default_theme();

foreach ([10, 30, 300] as $n) {
    $quiz = $generator->create_module('quiz', ['course' => $course->id, 'preferredbehaviour' => 'stackmathgame',
        'questionsperpage' => 1]);
    for ($i = 0; $i < $n; $i++) {
        // STACK questions: a game runs only on STACK questions (prerequisite_checker), so the
        // submission path is measured as players reach it.
        quiz_add_quiz_question($questiongen->create_question('stack', 'test3', ['category' => $category->id])->id, $quiz);
    }
    \mod_quiz\quiz_settings::create($quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
    $cmid = (int)$quiz->cmid;
    $config = \local_stackmathgame\game\quiz_configurator::ensure_default($cmid);
    $DB->set_field('local_stackmathgame', 'enabled', 1, ['id' => $config->id]);
    $purge = function () {
        question_map_service::reset_request_cache();
        \cache_helper::purge_all();
    };

    $result['slots'][$n]['firstsync'] = smg_measure(1, fn() => question_map_service::ensure_for_cmid($cmid), $purge);
    $mapread = fn() => \local_stackmathgame\external\api::get_question_map($cmid, (int)$quiz->id);
    $result['slots'][$n]['mapread_cold'] = smg_measure($reps, $mapread, $purge);
    $result['slots'][$n]['mapread_warm'] = smg_measure($reps, $mapread);
    $result['slots'][$n]['sync_unchanged'] = smg_measure($reps, fn() => question_map_service::ensure_for_cmid($cmid), $purge);

    // A student's wrong answer to slot 1.
    $student = $generator->create_user(['username' => 'smgmeasure' . $stamp . '_' . $n]);
    $generator->enrol_user($student->id, $course->id, 'student');
    \core\session\manager::set_user($student);
    $_POST['sesskey'] = sesskey();
    $quizobj = \mod_quiz\quiz_settings::create($quiz->id, $student->id);
    $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
    $quba->set_preferred_behaviour('immediatefeedback');
    $attempt = quiz_create_attempt($quizobj, 1, false, time(), false, $student->id);
    quiz_start_new_attempt($quizobj, $quba, $attempt, 1, time());
    quiz_attempt_save_started($quizobj, $quba, $attempt);
    $result['slots'][$n]['submit_wrong'] = smg_measure($reps, function () use ($attempt) {
        $attemptobj = \mod_quiz\quiz_attempt::create($attempt->id);
        $qa = $attemptobj->get_question_attempt(1);
        \local_stackmathgame\external\submit_answer::execute((int)$attempt->id, 1, [
            ['name' => $qa->get_qt_field_name('ans1'), 'value' => 'x^2'],
            ['name' => $qa->get_control_field_name('sequencecheck'), 'value' => (string)$qa->get_sequence_check_count()],
        ]);
    }, fn() => question_map_service::reset_request_cache());
    \core\session\manager::set_user(get_admin());

    // A removed slot: the rebuild that follows the quiz change.
    $DB->delete_records('quiz_slots', ['quizid' => $quiz->id, 'slot' => 1]);
    $result['slots'][$n]['sync_after_removal'] = smg_measure(1, fn() => question_map_service::ensure_for_cmid($cmid), $purge);
}

$made = [];
foreach ([10, 100, 1000] as $designs) {
    while (count($made) < $designs) {
        $made[] = (int)$DB->insert_record('local_stackmathgame_design', (object)[
            'name' => 'Measure ' . count($made), 'slug' => 'measure_' . count($made) . '_' . random_string(4),
            'modecomponent' => 'stackmathgamemode_rpg', 'isbundled' => 0, 'isactive' => 1, 'versioncode' => 1,
            'narrativejson' => '{}', 'uijson' => '{}', 'mechanicsjson' => '{}', 'assetmanifestjson' => '{}',
            'importmetajson' => '{}', 'timecreated' => time(), 'timemodified' => time(),
        ]);
    }
    $result['designs'][$designs]['gallery_page'] = smg_measure(
        $reps,
        fn() => \local_stackmathgame\studio\theme_manager_studio::export_page(0)
    );
    $result['designs'][$designs]['settings_list'] = smg_measure(
        $reps,
        fn() => \local_stackmathgame\game\theme_manager::get_selectable()
    );
}

// The privacy export of a heavy player.
$player = $generator->create_user(['username' => 'smgmeasureplayer' . $stamp]);
$label = \local_stackmathgame\game\quiz_configurator::ensure_default_label();
$profile = \local_stackmathgame\local\service\profile_service::get_or_create((int)$player->id, $label);
$progress = ['activities' => []];
for ($s = 1; $s <= 300; $s++) {
    $progress['activities']['900001']['slots'][(string)$s] = ['solved' => 1, 'fraction' => 1, 'attempts' => 2, 'qbe' => $s];
}
$DB->set_field('local_stackmathgame_profile', 'progressjson', json_encode($progress), ['id' => $profile->id]);
$rows = [];
for ($e = 0; $e < 10000; $e++) {
    $rows[] = (object)['userid' => $player->id, 'labelid' => $label, 'quizid' => null, 'profileid' => $profile->id,
        'eventtype' => 'answer_submitted', 'source' => 'measure', 'payloadjson' => '{"slot":1,"answers":{"ans1":"x"}}',
        'timecreated' => time()];
}
$DB->insert_records('local_stackmathgame_eventlog', $rows);
$contexts = \local_stackmathgame\privacy\provider::get_contexts_for_userid((int)$player->id)->get_contextids();
$contextlist = new \core_privacy\local\request\approved_contextlist($player, 'local_stackmathgame', $contexts);
$result['privacy_export_10000_events_300_scenes'] = smg_measure(3, function () use ($contextlist) {
    \core_privacy\local\request\writer::reset();
    \local_stackmathgame\privacy\provider::export_user_data($contextlist);
});

// Leave nothing behind.
$DB->delete_records('local_stackmathgame_eventlog', ['userid' => $player->id]);
$DB->delete_records('local_stackmathgame_profile', ['userid' => $player->id]);
if ($made) {
    $DB->delete_records_list('local_stackmathgame_design', 'id', $made);
}
delete_course($course, false);

echo json_encode($result, JSON_PRETTY_PRINT) . "\n";
