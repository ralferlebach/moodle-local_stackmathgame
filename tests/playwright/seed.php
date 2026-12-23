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
 * CLI seed for the local_stackmathgame Playwright tests.
 *
 * Creates a course with a game-enabled quiz, a teacher who can reach the game settings and a
 * student who can play it, then prints the shell "export" lines the specs consume.
 *
 * Questions come from tests/fixtures/stack_playwright.xml when that file exists, so the
 * browser journeys run against real STACK questions. Without it the seed falls back to plain
 * short-answer questions: the navigation, settings and asset journeys are still meaningful,
 * only the STACK-specific feedback assertions skip themselves.
 *
 * Disposable dev/staging sites only.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);
require(__DIR__ . '/../../../../config.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/user/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->dirroot . '/question/format/xml/format.php');
require_once($CFG->libdir . '/clilib.php');
require_once(__DIR__ . '/../fixtures/seedlib.php');

$now = time();

// The seed prints "export KEY='value'" lines that the caller evaluates, so anything else on
// stdout is noise at best. Welcome messages to @example.invalid addresses produce a debugging
// backtrace; the question importer prints a progress report.
$CFG->noemailever = true;
$CFG->debugdisplay = 0;
$CFG->debug = 0;
// Creating a module checks moodle/course:manageactivities in the course context, so this
// script needs an identity. A CLI script has none by default, and the failure surfaces as
// "Sorry, but you do not currently have permissions to do that" from four calls deep.
\core\session\manager::set_user(get_admin());


// A presentable name: the screenshots of a green run are used as illustrations.
$coursename = 'Algebra adventure';
$coursecategory = \core_course_category::get_default();
$course = create_course((object) [
    'fullname' => $coursename,
    // Unique by construction: two seeds started within the same second would otherwise
    // collide on the shortname and the course could not be created.
    'shortname' => uniqid('SMGPW', true),
    'category' => $coursecategory->id,
    'visible' => 1,
]);

/**
 * Create a game quiz with the fixture questions and the given bundled design.
 *
 * @param \stdClass $course The course.
 * @param string $name The quiz name.
 * @param string $designslug Slug of the bundled design the quiz plays with.
 * @return array [cmid, quizid, 1 when real STACK questions were used]
 */
function smg_seed_game_quiz(\stdClass $course, string $name, string $designslug): array {
    global $DB;
    // One question per page: the branch resolver navigates between pages, so several slots on one
    // page would make the journey assert against a navigation the plugin does not drive.
    $cm = smg_seed_create_quiz($course, $name);
    $cmid = (int)($cm->coursemodule ?? $cm->cmid ?? 0);
    $quizid = (int)$cm->instance;
    $quizrecord = $DB->get_record('quiz', ['id' => $quizid], '*', MUST_EXIST);

    $qcategory = question_make_default_categories([\context_module::instance($cmid)]);
    $context = \context_module::instance($cmid);
    $fixturedir = __DIR__ . '/../fixtures';
    $stackfixture = $fixturedir . '/stack_playwright.xml';

    // Real STACK questions when a fixture is present, plain ones otherwise. The navigation,
    // settings, asset and accessibility journeys are meaningful either way; only the
    // STACK-specific feedback assertions need the real thing.
    $usedstack = 0;
    $added = 0;
    if (is_readable($stackfixture)) {
        $added = smg_seed_import_questions($stackfixture, $qcategory, $course, $quizrecord, $context);
        $usedstack = $added > 0 ? 1 : 0;
    }
    if ($added === 0) {
        $added = smg_seed_import_questions(
            $fixturedir . '/fallback_questions.xml',
            $qcategory,
            $course,
            $quizrecord,
            $context
        );
    }
    if ($added === 0) {
        cli_error('No questions could be imported - check tests/fixtures/.');
    }
    \mod_quiz\quiz_settings::create($quizid)->get_grade_calculator()->recompute_quiz_sumgrades();

    // The design decides which mode plays and which package the assets come from (issue #4).
    $config = \local_stackmathgame\game\quiz_configurator::ensure_default($cmid);
    $config->enabled = 1;
    $config->designid = (int)$DB->get_field('local_stackmathgame_design', 'id', ['slug' => $designslug], MUST_EXIST);
    $DB->update_record('local_stackmathgame', $config);
    \local_stackmathgame\local\service\question_map_service::ensure_for_cmid($cmid);
    return [$cmid, $quizid, $usedstack];
}

\local_stackmathgame\game\theme_manager::seed_default_theme();
// The RPG quiz is the main one: its design has the richest asset manifest, so a missing asset
// shows up as a visible failure rather than a silently absent decoration. One quiz per further
// mode lets the asset journey assert each mode's own package (issue #4, L04).
[$cmid, $quizid, $usedstack] = smg_seed_game_quiz($course, 'The forest of equations', 'rpg_default');
[$cmidexit] = smg_seed_game_quiz($course, 'The locked laboratory', 'exitgames_default');
[$cmidmentor] = smg_seed_game_quiz($course, 'Ask the mentor', 'wisewizzard_default');

/**
 * Import a design package for the preview checks (issue #14): one with a preview image, one without.
 *
 * @param string $source A package directory or a .zip file.
 * @param string $slug The slug the package declares, to find it again on a second seed.
 * @return string The design's display name, '' when the import failed.
 */
function smg_seed_import_design(string $source, string $slug): string {
    global $DB;
    if (!$DB->record_exists('local_stackmathgame_design', ['slug' => $slug])) {
        $zippath = $source;
        if (is_dir($source)) {
            $zippath = make_request_directory() . '/' . $slug . '.zip';
            $zip = new \ZipArchive();
            $zip->open($zippath, \ZipArchive::CREATE);
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                $zip->addFile((string)$file, substr((string)$file, strlen($source) + 1));
            }
            $zip->close();
        }
        $result = \local_stackmathgame\studio\theme_importer::import_file($zippath, $slug . '.zip');
        if (empty($result['success'])) {
            fwrite(STDERR, 'Design import failed (' . $slug . '): ' . $result['error'] . "\n");
            return '';
        }
    }
    return (string)$DB->get_field('local_stackmathgame_design', 'name', ['slug' => $slug]);
}

$designwithpreview = smg_seed_import_design(__DIR__ . '/../fixtures/designs/rpg_industry', 'rpg_industry');
$designwithoutpreview = smg_seed_import_design(__DIR__ . '/../fixtures/demo_design_valid.zip', 'demo_rpg');

/**
 * Create a confirmed user and enrol them into the seeded course.
 *
 * @param string $username The login name.
 * @param string $password The password.
 * @param string $rolename The course role shortname.
 * @return \stdClass The created user record.
 */
function smg_seed_user(string $username, string $password, string $rolename): \stdClass {
    global $CFG, $DB, $course;
    $existing = $DB->get_record('user', ['username' => $username], '*', IGNORE_MISSING);
    if (!$existing) {
        $existing = \core_user::get_user(user_create_user((object) [
            'username'   => $username,
            'password'   => $password,
            'firstname'  => ucfirst($rolename),
            'lastname'   => 'Tester',
            'email'      => $username . '@example.invalid',
            'confirmed'  => 1,
            'mnethostid' => $CFG->mnet_localhost_id,
        ], true, false));
    }
    // ENROL_SEND_EMAIL_FROM_NOREPLY would still queue a message; passing no welcome at all
    // keeps the seed's stdout clean, which the caller parses.
    enrol_try_internal_enrol(
        $course->id,
        $existing->id,
        $DB->get_field('role', 'id', ['shortname' => $rolename], MUST_EXIST)
    );
    return $existing;
}

smg_seed_user('smgteacher', 'Smg-Teach-Pass!1', 'editingteacher');
smg_seed_user('smgstudent', 'Smg-Play-Pass!1', 'student');
// One student per Playwright worker (issue #18): two workers playing as the same student started
// the same quiz at the same moment, Moodle numbered both attempts 1 and the second start failed or
// hung. Each worker now plays as its own student, with its own attempts.
$studentworkers = max(1, (int)(getenv('SMG_STUDENT_WORKERS') ?: 2));
for ($worker = 2; $worker <= $studentworkers; $worker++) {
    smg_seed_user('smgstudent' . $worker, 'Smg-Play-Pass!1', 'student');
}

/**
 * Start one attempt of each quiz as a participant of its own, before the browser does.
 *
 * STACK computes a question it has never shown with Maxima and stores the answers for good: about a
 * dozen starts of Maxima, 25 seconds on two idle cores and 44 with two browsers beside them. The first
 * test to start an attempt paid for that inside its minute and failed as "the game shell does not
 * appear" (issue #18), although nothing of the game had been asked for yet. That cost belongs to
 * setting up the site. Nothing is waited for longer, and no test is easier: every one starts an
 * attempt of its own and waits for the game as before.
 *
 * @param int[] $quizids The quizzes.
 * @return void
 */
function smg_seed_fill_cas_cache(array $quizids): void {
    $user = smg_seed_user('smgwarmup', 'Smg-Warm-Pass!1', 'student');
    $began = time();
    foreach ($quizids as $quizid) {
        $quizobj = \mod_quiz\quiz_settings::create($quizid, $user->id);
        $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
        $quba->set_preferred_behaviour($quizobj->get_quiz()->preferredbehaviour);
        $attempt = quiz_create_attempt($quizobj, 1, false, time(), false, $user->id);
        quiz_start_new_attempt($quizobj, $quba, $attempt, 1, time());
        quiz_attempt_save_started($quizobj, $quba, $attempt);
    }
    // Standard error: the caller parses what is printed on standard output.
    fwrite(STDERR, 'STACK answers computed for ' . count($quizids) . ' quizzes in ' . (time() - $began) . " s.\n");
}
smg_seed_fill_cas_cache(array_map(
    static fn($id) => (int)$DB->get_field('course_modules', 'instance', ['id' => $id], MUST_EXIST),
    [$cmid, $cmidexit, $cmidmentor]
));

// A manager account for the authenticated accessibility checks of the plugin's own pages.
// Created on a throwaway CI site only; the specs skip when the variables are absent.
$manager = $DB->get_record('user', ['username' => 'smga11y'], '*', IGNORE_MISSING);
if (!$manager) {
    $manager = \core_user::get_user(user_create_user((object) [
        'username'   => 'smga11y',
        'password'   => 'Smg-A11y-Pass!1',
        'firstname'  => 'Access',
        'lastname'   => 'Checker',
        'email'      => 'smga11y@example.invalid',
        'confirmed'  => 1,
        'mnethostid' => $CFG->mnet_localhost_id,
    ], true, false));
}
role_assign(
    $DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST),
    $manager->id,
    \context_system::instance()->id
);

echo "export SMG_BASE_URL='" . $CFG->wwwroot . "'\n";
echo "export SMG_COURSE_ID='" . $course->id . "'\n";
echo "export SMG_COURSE_NAME='" . $coursename . "'\n";
echo "export SMG_CMID='" . $cmid . "'\n";
echo "export SMG_QUIZID='" . $quizid . "'\n";
echo "export SMG_CMID_EXIT='" . $cmidexit . "'\n";
echo "export SMG_CMID_MENTOR='" . $cmidmentor . "'\n";
echo "export SMG_DESIGN_WITH_PREVIEW='" . $designwithpreview . "'\n";
echo "export SMG_DESIGN_WITHOUT_PREVIEW='" . $designwithoutpreview . "'\n";
echo "export SMG_HAS_STACK='" . $usedstack . "'\n";
echo "export SMG_TEACHER_USER='smgteacher'\n";
echo "export SMG_TEACHER_PASS='Smg-Teach-Pass!1'\n";
echo "export SMG_STUDENT_USER='smgstudent'\n";
echo "export SMG_STUDENT_PASS='Smg-Play-Pass!1'\n";
echo "export SMG_STUDENT_WORKERS='" . $studentworkers . "'\n";
// Deliberately NOT called SMG_ADMIN_*: this is a manager, not the site administrator.
// Overriding the admin credentials with it denied the specs access to /admin pages that
// require moodle/site:config.
echo "export SMG_MANAGER_USER='smga11y'\n";
echo "export SMG_MANAGER_PASS='Smg-A11y-Pass!1'\n";
