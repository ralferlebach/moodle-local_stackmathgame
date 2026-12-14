<?php
// This file is part of Moodle - https://moodle.org/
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
 * CLI for the verified browser journeys: set a game quiz up, and read back what was stored.
 *
 *     php smg-e2e.php seed [complete|quest]  create a student, a course and a game quiz;
 *                                            "complete" puts a hand-graded reflection first
 *     php smg-e2e.php seed-settings          a quiz without game settings, three roles, many designs
 *     php smg-e2e.php settings-state <cmid> [label]  the stored settings and matching labels
 *     php smg-e2e.php editor on|off          switch the STACK Math Editor on or off site-wide
 *     php smg-e2e.php state <username> <cmid> what the question engine stored for the latest attempt
 *
 * Prints one JSON object on stdout and nothing else. The Moodle root is SMG_MOODLE_ROOT, or the
 * directory four levels above the plugin when the plugin is installed in place.
 *
 * The seed builds the course; it does not play. Everything the student does is done in the
 * browser, and "state" only reads - so the journey's assertions compare what the student saw with
 * what the question engine stored (re-audit N09). For disposable test sites only.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

// The site is SMG_MOODLE_ROOT, or the Moodle root six levels up when the plugin is installed in
// place; a tree whose web root is public/ (Moodle 5.1+) keeps config.php there. Resolved inside
// the require itself, because nothing may change global state before config.php is included.
require(
    (getenv('SMG_MOODLE_ROOT') ?: dirname(__DIR__, 6))
    . (file_exists((getenv('SMG_MOODLE_ROOT') ?: dirname(__DIR__, 6)) . '/config.php') ? '' : '/public')
    . '/config.php'
);
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/user/lib.php');
require_once($CFG->libdir . '/enrollib.php');
require_once($CFG->dirroot . '/question/format.php');
require_once($CFG->dirroot . '/question/format/xml/format.php');
require_once($CFG->dirroot . '/local/stackmathgame/tests/fixtures/seedlib.php');

global $DB;

$CFG->noemailever = true;
\core\session\manager::set_user(get_admin());
$command = $argv[1] ?? '';

/**
 * Print a result and stop.
 *
 * @param array $result The result.
 * @return void
 */
function smg_e2e_out(array $result): void {
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

if ($command === 'editor') {
    if (!\core_component::get_component_directory('local_stackmatheditor')) {
        smg_e2e_out(['editor' => 'absent']);
    }
    // Mode 1 is "enabled everywhere", mode 0 "disabled everywhere": no per-quiz override applies.
    set_config('enabled', ($argv[2] ?? '') === 'on' ? 1 : 0, 'local_stackmatheditor');
    purge_caches(['muc' => true]);
    smg_e2e_out(['editor' => ($argv[2] ?? '') === 'on' ? 'on' : 'off']);
}

if ($command === 'seed') {
    $stamp = (string)time() . random_int(100, 999);
    set_config('passwordpolicy', 0);
    $password = 'Smg-Verify-Pass!1';
    $username = 'smgverify' . $stamp;
    $userid = user_create_user((object)[
        'username' => $username,
        'password' => $password,
        'firstname' => 'Vera',
        'lastname' => 'Verify',
        'email' => $username . '@example.invalid',
        'confirmed' => 1,
        'mnethostid' => $CFG->mnet_localhost_id,
    ], true, false);
    $course = create_course((object)[
        'fullname' => 'Verified play ' . $stamp,
        'shortname' => 'SMGV' . $stamp,
        'category' => \core_course_category::get_default()->id,
    ]);
    $studentrole = (int)$DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
    enrol_try_internal_enrol((int)$course->id, (int)$userid, $studentrole);

    $cm = smg_seed_create_quiz($course, 'Verified quest ' . $stamp);
    // The review options as the quiz form would default them. create_module() leaves them at 0,
    // which hides every feedback during the attempt - the student would never see what STACK
    // said about an answer, and neither would this journey.
    $reviewfields = [
        'reviewattempt', 'reviewcorrectness', 'reviewmaxmarks', 'reviewmarks', 'reviewspecificfeedback',
        'reviewgeneralfeedback', 'reviewrightanswer', 'reviewoverallfeedback',
    ];
    foreach ($reviewfields as $field) {
        $default = get_config('quiz', $field);
        $DB->set_field('quiz', $field, $default === false ? 0x11110 : (int)$default, ['id' => $cm->instance]);
    }
    $quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
    $context = \context_module::instance((int)$cm->coursemodule);
    $category = question_make_default_categories([$context]);
    // With "seed complete", a reflection question in front of the STACK questions. A teacher grades it
    // by hand, so once answered it is "complete" with no mark - the one outcome that reaches the
    // "complete" branching rule (issue #2).
    $withreflection = ($argv[2] ?? '') === 'complete';
    if ($withreflection) {
        smg_seed_import_questions(
            $CFG->dirroot . '/local/stackmathgame/tests/fixtures/e2e_reflection_question.xml',
            $category,
            $course,
            $quiz,
            $context
        );
    }
    $added = smg_seed_import_questions(
        $CFG->dirroot . '/local/stackmathgame/tests/fixtures/e2e_verified_questions.xml',
        $category,
        $course,
        $quiz,
        $context
    );
    \mod_quiz\quiz_settings::create((int)$quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();

    \local_stackmathgame\game\theme_manager::seed_default_theme();
    $config = \local_stackmathgame\game\quiz_configurator::ensure_default((int)$cm->coursemodule);
    $config->enabled = 1;
    $config->designid = (int)$DB->get_field('local_stackmathgame_design', 'id', ['slug' => 'rpg_default'], MUST_EXIST);
    $DB->update_record('local_stackmathgame', $config);
    \local_stackmathgame\local\service\question_map_service::ensure_for_cmid((int)$cm->coursemodule);
    if ($withreflection) {
        // An answered reflection ends the run; a correct answer would have jumped to slot 3.
        // Two distinct targets, so the browser can tell which rule was carried out.
        $flowconfig = \local_stackmathgame\local\service\flow_service::get_slot_config((int)$cm->coursemodule, 1);
        $flowconfig['branching']['complete'] = ['mode' => 'end'];
        $flowconfig['branching']['gradedright'] = ['mode' => 'slot', 'target' => 3];
        \local_stackmathgame\local\service\flow_service::save_slot_config((int)$cm->coursemodule, 1, $flowconfig);
    }
    if (($argv[2] ?? '') === 'quest') {
        // A three-stage quest on the first page (slots 1-3) and its follow-up scene on the next
        // page (slot 4): the quest must be played through stage 3, then lead on (issue #9).
        foreach ([1 => 1, 2 => 1, 3 => 1, 4 => 2] as $slotnumber => $page) {
            $DB->set_field('quiz_slots', 'page', $page, ['quizid' => (int)$quiz->id, 'slot' => $slotnumber]);
        }
        \local_stackmathgame\local\service\question_map_service::ensure_for_cmid((int)$cm->coursemodule);
        $cmid = (int)$cm->coursemodule;
        $flowconfig = \local_stackmathgame\local\service\flow_service::get_slot_config($cmid, 1);
        $flowconfig['group'] = ['mode' => 'quest', 'pick' => 1, 'strategy' => 'first'];
        $errors = \local_stackmathgame\local\service\flow_service::save_slot_config($cmid, 1, $flowconfig);
        if ($errors) {
            fwrite(STDERR, implode(' ', $errors) . "\n");
            exit(1);
        }
    }
    $blockers = \local_stackmathgame\local\service\prerequisite_checker::get_blockers((int)$cm->coursemodule);

    smg_e2e_out([
        'username' => $username,
        'password' => $password,
        'courseid' => (int)$course->id,
        'cmid' => (int)$cm->coursemodule,
        'quizid' => (int)$quiz->id,
        'quizname' => (string)$quiz->name,
        'questions' => $added,
        'blockers' => array_column($blockers, 'message'),
    ]);
}

if ($command === 'seed-settings') {
    // A course with one quiz that has no game configuration yet, a manager, an editing teacher
    // and a student - and more active designs than the settings page lists at once, so a design
    // beyond the first page has to be found by name (issue #14).
    $stamp = (string)time() . random_int(100, 999);
    set_config('passwordpolicy', 0);
    $password = 'Smg-Settings-Pass!1';
    $course = create_course((object)[
        'fullname' => 'Settings ' . $stamp,
        'shortname' => 'SMGS' . $stamp,
        'category' => \core_course_category::get_default()->id,
    ]);
    $users = [];
    foreach (['manager', 'editingteacher', 'student'] as $role) {
        $username = 'smg' . $role . $stamp;
        $userid = user_create_user((object)[
            'username' => $username,
            'password' => $password,
            'firstname' => ucfirst($role),
            'lastname' => 'Settings',
            'email' => $username . '@example.invalid',
            'confirmed' => 1,
            'mnethostid' => $CFG->mnet_localhost_id,
        ], true, false);
        $roleid = (int)$DB->get_field('role', 'id', ['shortname' => $role], MUST_EXIST);
        enrol_try_internal_enrol((int)$course->id, (int)$userid, $roleid);
        $users[$role] = $username;
    }
    $cm = smg_seed_create_quiz($course, 'Settings quiz ' . $stamp);

    \local_stackmathgame\game\theme_manager::seed_default_theme();
    $template = $DB->get_record('local_stackmathgame_design', ['slug' => 'rpg_default'], '*', MUST_EXIST);
    $limit = \local_stackmathgame\game\theme_manager::PICKER_LIMIT;
    $existing = $DB->count_records_select('local_stackmathgame_design', $DB->sql_like('slug', ':s'), ['s' => 'bulk_%']);
    for ($i = $existing; $i < $limit + 5; $i++) {
        $copy = clone $template;
        unset($copy->id);
        $copy->name = sprintf('Bulk design %03d', $i);
        $copy->slug = 'bulk_' . $i;
        $copy->isbundled = 0;
        $DB->insert_record('local_stackmathgame_design', $copy);
    }
    \local_stackmathgame\game\theme_manager::purge_cache();

    smg_e2e_out([
        'courseid' => (int)$course->id,
        'cmid' => (int)$cm->coursemodule,
        'quizname' => 'Settings quiz ' . $stamp,
        'password' => $password,
        'users' => $users,
        // Sorts last by name, beyond the first page of the picker.
        'fardesign' => sprintf('Bulk design %03d', $limit + 4),
    ]);
}

if ($command === 'settings-state') {
    // What the settings of a quiz and its labels look like in the database - read only.
    $cmid = (int)($argv[2] ?? 0);
    $config = $DB->get_records('local_stackmathgame', ['cmid' => $cmid]);
    $name = (string)($argv[3] ?? '');
    $labels = $name === '' ? [] : array_values($DB->get_records_select(
        'local_stackmathgame_label',
        $DB->sql_equal('name', ':name', false, false),
        ['name' => $name],
        'id',
        'id, name, status'
    ));
    $row = $config ? reset($config) : null;
    smg_e2e_out([
        'configrows' => count($config),
        'labelid' => $row ? (int)$row->labelid : 0,
        'designid' => $row ? (int)$row->designid : 0,
        'designname' => $row && $row->designid
            ? (string)$DB->get_field('local_stackmathgame_design', 'name', ['id' => $row->designid])
            : '',
        'enabled' => $row ? (int)$row->enabled : 0,
        'labels' => array_map(static fn($l) => ['id' => (int)$l->id, 'name' => $l->name], $labels),
    ]);
}

if ($command === 'import-sparse-design') {
    // An uploaded RPG design that brings only its background: every other asset key of the mode
    // is missing, so the runtime must fall back for each of them (issue #4). Imported through the
    // same importer the studio uses.
    $stamp = (string)time() . random_int(100, 999);
    $path = make_request_directory() . '/sparse.zip';
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE);
    $zip->addFromString('manifest.json', json_encode([
        'name' => 'Sparse RPG ' . $stamp,
        'slug' => 'sparse_rpg_' . $stamp,
        'modecomponent' => 'stackmathgamemode_rpg',
        'version' => 1,
        'assetslots' => ['bg_forest' => 'art/bg.svg'],
    ]));
    $zip->addFromString('art/bg.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 4 3">'
        . '<rect width="4" height="3" fill="#2d6a4f"/></svg>');
    $zip->close();
    $result = \local_stackmathgame\studio\theme_importer::import_file($path, 'sparse.zip');
    if (!$result['success']) {
        fwrite(STDERR, $result['error'] . "\n");
        exit(1);
    }
    smg_e2e_out(['designid' => (int)$result['designid'], 'name' => 'Sparse RPG ' . $stamp]);
}

if ($command === 'state') {
    $user = $DB->get_record('user', ['username' => $argv[2] ?? ''], '*', MUST_EXIST);
    $cm = get_coursemodule_from_id('quiz', (int)($argv[3] ?? 0), 0, false, MUST_EXIST);
    $attempts = $DB->get_records('quiz_attempts', ['quiz' => $cm->instance, 'userid' => $user->id], 'attempt DESC', '*', 0, 1);
    if (!$attempts) {
        smg_e2e_out(['attempt' => null]);
    }
    $attempt = reset($attempts);
    $quba = question_engine::load_questions_usage_by_activity($attempt->uniqueid);
    $slots = [];
    foreach ($quba->get_slots() as $slot) {
        $qa = $quba->get_question_attempt($slot);
        $steps = [];
        foreach ($qa->get_step_iterator() as $step) {
            $data = [];
            foreach ($step->get_all_data() as $name => $value) {
                // Answers and the behaviour's actions; the engine's own bookkeeping (_order,
                // -_rawfraction ...) is left out to keep the report readable.
                if ($name === '-submit' || $name === 'ans1' || $name === 'ans1_val') {
                    $data[$name] = (string)$value;
                }
            }
            $steps[] = ['state' => (string)$step->get_state(), 'fraction' => $step->get_fraction(), 'data' => $data];
        }
        $vars = [];
        foreach ($qa->get_last_qt_data() as $name => $value) {
            $vars[$name] = (string)$value;
        }
        $slots[$slot] = [
            'name' => $qa->get_question()->name,
            'state' => (string)$qa->get_state(),
            'fraction' => $qa->get_fraction(),
            'mark' => $qa->get_mark(),
            'summary' => $qa->get_response_summary(),
            'vars' => $vars,
            'steps' => $steps,
        ];
    }
    $profile = $DB->get_record('local_stackmathgame_profile', ['userid' => $user->id], 'id, progressjson, score', IGNORE_MULTIPLE);
    smg_e2e_out([
        'attempt' => (int)$attempt->id,
        'state' => $attempt->state,
        'sumgrades' => $attempt->sumgrades === null ? null : (float)$attempt->sumgrades,
        'slots' => $slots,
        'profile' => $profile ? [
            'score' => (int)$profile->score,
            'progress' => json_decode((string)$profile->progressjson, true),
            // This quiz's scenes (issue #22: stored per activity, not by bare slot number).
            'nodes' => \local_stackmathgame\local\service\profile_service::node_slots(
                json_decode((string)$profile->progressjson, true) ?: [],
                (int)$cm->id
            ),
        ] : null,
    ]);
}

fwrite(STDERR, "usage: php smg-e2e.php seed [complete] | seed-settings | settings-state <cmid> [label] | editor on|off | "
    . "import-sparse-design | state <username> <cmid>\n");
exit(1);
