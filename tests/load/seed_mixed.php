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
 * CLI seed for the one combined load measurement (tests/load/stackmathgame-mixed.js).
 *
 * One playable quiz with 30 STACK scenes, PLAYERS participants (default 25) each with an open attempt, a
 * web service token and the history of a long campaign: HISTORY log rows (default 5000) and solved scenes
 * of 40 other quizzes in the same profile. The measurement then reads and writes as such players do.
 * Prints a JSON document with the site and the players - tokens included, so write it to a file only you
 * can read. Disposable development sites only.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);
require(__DIR__ . '/../../../../config.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/user/lib.php');
require_once($CFG->dirroot . '/lib/externallib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->dirroot . '/question/format/xml/format.php');
require_once($CFG->libdir . '/clilib.php');
require_once(__DIR__ . '/../fixtures/seedlib.php');

$players = max(1, (int)(getenv('PLAYERS') ?: 25));
$history = max(0, (int)(getenv('HISTORY') ?: 5000));
$now = time();
\core\session\manager::set_user(get_admin());
$CFG->noemailever = true;
$CFG->debugdisplay = 0;
$CFG->debug = 0;

$course = create_course((object)[
    'fullname' => 'STACK Math Game mixed load ' . $now,
    'shortname' => uniqid('SMGMIX', true),
    'category' => \core_course_category::get_default()->id,
    'visible' => 1,
]);
$cm = smg_seed_create_quiz($course, 'Mixed load quiz ' . $now);
$cmid = (int)($cm->coursemodule ?? $cm->cmid ?? 0);
$quizid = (int)$cm->instance;
$quizrecord = $DB->get_record('quiz', ['id' => $quizid], '*', MUST_EXIST);
$context = \context_module::instance($cmid);
$category = question_make_default_categories([$context]);
for ($n = 0; $n < 30; $n++) {
    if (!smg_seed_import_questions(__DIR__ . '/../fixtures/stack_playwright.xml', $category, $course, $quizrecord, $context)) {
        cli_error('No questions could be imported - check tests/fixtures/.');
    }
}
\mod_quiz\quiz_settings::create($quizid)->get_grade_calculator()->recompute_quiz_sumgrades();
\local_stackmathgame\game\theme_manager::seed_default_theme();
$config = \local_stackmathgame\game\quiz_configurator::ensure_default($cmid);
$config->enabled = 1;
$DB->update_record('local_stackmathgame', $config);
\local_stackmathgame\local\service\question_map_service::ensure_for_cmid($cmid);

set_config('enablewebservices', 1);
$protocols = (string)get_config('core', 'webserviceprotocols');
if (strpos($protocols, 'rest') === false) {
    set_config('webserviceprotocols', trim($protocols . ',rest', ','));
}
$system = \context_system::instance();
$userrole = $DB->get_field('role', 'id', ['shortname' => 'user'], MUST_EXIST);
role_change_permission($userrole, $system, 'webservice/rest:use', CAP_ALLOW);
$service = $DB->get_record('external_services', ['shortname' => 'local_stackmathgame'], '*', MUST_EXIST);
$DB->set_field('external_services', 'enabled', 1, ['id' => $service->id]);
$studentrole = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);

$out = [];
for ($p = 1; $p <= $players; $p++) {
    $username = 'smgmix' . $now . 'p' . $p;
    $userid = user_create_user((object)[
        'username' => $username, 'password' => 'Smg-Mix-Pass!1', 'firstname' => 'Mixed', 'lastname' => 'Player ' . $p,
        'email' => $username . '@example.invalid', 'confirmed' => 1, 'mnethostid' => $CFG->mnet_localhost_id,
    ], true, false);
    enrol_try_internal_enrol($course->id, $userid, $studentrole);
    $quizobj = \mod_quiz\quiz_settings::create($quizid, $userid);
    $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
    $quba->set_preferred_behaviour($quizobj->get_quiz()->preferredbehaviour);
    $attempt = quiz_create_attempt($quizobj, 1, false, $now, false, $userid);
    quiz_start_new_attempt($quizobj, $quba, $attempt, 1, $now);
    quiz_attempt_save_started($quizobj, $quba, $attempt);
    $qa = \mod_quiz\quiz_attempt::create($attempt->id)->get_question_attempt(1);
    $field = $qa->get_qt_field_name('ans1');

    // The campaign so far: 40 quizzes of 10 scenes, and the log they left.
    $profile = \local_stackmathgame\local\service\profile_service::get_or_create($userid, (int)$config->labelid);
    $activities = [];
    for ($a = 1; $a <= 40; $a++) {
        for ($s = 1; $s <= 10; $s++) {
            $activities[900000 + $a]['slots'][$s] = ['solved' => 1, 'fraction' => 1, 'state' => 'gradedright', 'attempts' => 2,
                'solvedat' => $now - 86400 * $a + $s, 'lastsubmitted' => $now - 86400 * $a + $s, 'qbe' => 800000 + $a * 10 + $s];
        }
    }
    $progress = json_encode(['activities' => $activities]);
    $DB->set_field('local_stackmathgame_profile', 'progressjson', $progress, ['id' => $profile->id]);
    $rows = [];
    for ($r = 0; $r < $history; $r++) {
        $rows[] = (object)['userid' => $userid, 'labelid' => (int)$config->labelid, 'quizid' => 900000 + $r % 40,
            'profileid' => $profile->id, 'eventtype' => 'answer_submitted', 'source' => 'submit_answer',
            'payloadjson' => '{"attemptid":' . (700000 + $r) . ',"slot":' . (1 + $r % 10)
                . ',"processed":true,"state":"gradedright"}',
            'timecreated' => $now - 86400 * 30 + $r];
    }
    foreach (array_chunk($rows, 1000) as $chunk) {
        $DB->insert_records('local_stackmathgame_eventlog', $chunk);
    }
    $out[] = [
        'token' => external_generate_token(EXTERNAL_TOKEN_PERMANENT, $service, $userid, $system),
        'attemptid' => (int)$attempt->id,
        'prefix' => substr($field, 0, strpos($field, ':') + 1),
    ];
}
echo json_encode(['base' => $CFG->wwwroot, 'quizid' => $quizid, 'cmid' => $cmid, 'slots' => 30, 'history' => $history,
    'players' => $out]), "\n";
