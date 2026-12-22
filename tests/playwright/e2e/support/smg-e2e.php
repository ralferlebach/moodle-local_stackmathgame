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
 *     php smg-e2e.php seed [complete|quest|alternatives|industry|levels|campaign|multifield|flow<n>] [designslug]
 *                                            a student, a course and a game quiz;
 *                                            "complete" puts a hand-graded reflection first,
 *                                            "flow<n>" n questions and a teacher,
 *                                            "campaign" two more quizzes, same and other label,
 *                                            "multifield" a two-part STACK question first
 *     php smg-e2e.php seed-settings          a quiz without game settings, three roles, many designs
 *     php smg-e2e.php settings-state <cmid> [label]  the stored settings and matching labels
 *     php smg-e2e.php editor on|off          switch the STACK Math Editor on or off site-wide
 *     php smg-e2e.php hold-scene <username> <cmid> <slot> <seconds>  hold the scene's reward lock, as a
 *                                            concurrent answer to the same scene does (issue #5)
 *     php smg-e2e.php companion-limit <cmid> 3|5|7  the companion limit of the quiz's design (a
 *                                            designer's setting, as the Studio stores it)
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

if (strpos($command, 'seed') === 0) {
    // Moodle's welcome tours put a dialogue over the course page on a fresh site. A participant
    // dismisses it once; a test that does not know about it clicks into it. Off for test sites,
    // as .github/e2e-seed.php does for the CI.
    $DB->set_field('tool_usertours_tours', 'enabled', 0);
    \cache_helper::purge_by_definition('tool_usertours', 'tourdata');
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
    if (($argv[2] ?? '') === 'multifield') {
        // Issue #5: a question with two inputs and two response trees in front - one mark per part,
        // so a half-right answer is a real partial mark.
        smg_seed_import_questions(
            $CFG->dirroot . '/local/stackmathgame/tests/fixtures/e2e_multifield_question.xml',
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
    if (preg_match('/^flow(\d+)$/', (string)($argv[2] ?? ''), $m)) {
        // Issue #1: a long quiz for the flow overview - the four fixture questions repeated until
        // the quiz has the asked number of scenes.
        while ($added < (int)$m[1]) {
            $added += smg_seed_import_questions(
                $CFG->dirroot . '/local/stackmathgame/tests/fixtures/e2e_verified_questions.xml',
                $category,
                $course,
                $quiz,
                $context
            );
        }
        // The teacher of the course.
        $teacherid = user_create_user((object)[
            'username' => 'smgteacher' . $stamp, 'password' => $password, 'firstname' => 'Tia', 'lastname' => 'Teacher',
            'email' => 'smgteacher' . $stamp . '@example.invalid', 'confirmed' => 1, 'mnethostid' => $CFG->mnet_localhost_id,
        ], true, false);
        $teacherrole = (int)$DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        enrol_try_internal_enrol((int)$course->id, (int)$teacherid, $teacherrole);
    }
    if (($argv[2] ?? '') === 'industry') {
        // Issue #30: the questions twice over, eight scenes, so machine types repeat.
        $added += smg_seed_import_questions(
            $CFG->dirroot . '/local/stackmathgame/tests/fixtures/e2e_verified_questions.xml',
            $category,
            $course,
            $quiz,
            $context
        );
    }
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
    $variant = $argv[2] ?? '';
    // An optional design by slug as the third argument: the same scenes in another mode.
    $slug = (string)($argv[3] ?? '');
    if ($slug !== '') {
        $byslug = (int)$DB->get_field('local_stackmathgame_design', 'id', ['slug' => $slug]);
        if (!$byslug) {
            fwrite(STDERR, "unknown design {$slug}\n");
            exit(1);
        }
        $DB->set_field('local_stackmathgame', 'designid', $byslug, ['cmid' => (int)$cm->coursemodule]);
    }
    if ($variant === 'levels') {
        // Four scenes, one per page, and a second level from scene 3 on (issue #20 filmstrip).
        $DB->insert_record('quiz_sections', (object)[
            'quizid' => (int)$quiz->id,
            'firstslot' => 3,
            'heading' => 'Level 2: The Mountains',
            'shufflequestions' => 0,
        ]);
        \local_stackmathgame\local\service\question_map_service::ensure_for_cmid((int)$cm->coursemodule);
    }
    if ($variant === 'industry') {
        // The synthetic industry design (tests/fixtures/designs/rpg_industry), imported the way
        // the Studio imports a package, with a companion limit of 3 so the oldest companion is
        // replaced within the journey. Scenes 4 and 8 (equivalence chains) are stepped over:
        // a right answer in scene 3 leads to scene 5.
        // Imported on every seed: a changed fixture replaces the stored design, as a re-import does.
        $designid = 0;
        if (!$designid) {
            $source = $CFG->dirroot . '/local/stackmathgame/tests/fixtures/designs/rpg_industry';
            $zippath = make_request_directory() . '/rpg_industry.zip';
            $zip = new \ZipArchive();
            $zip->open($zippath, \ZipArchive::CREATE);
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                $zip->addFile($file->getPathname(), substr($file->getPathname(), strlen($source) + 1));
            }
            $zip->close();
            $import = \local_stackmathgame\studio\theme_importer::import_file($zippath, 'rpg_industry.zip');
            if (empty($import['success'])) {
                fwrite(STDERR, 'design import failed: ' . $import['error'] . "\n");
                exit(1);
            }
            $designid = (int)$import['designid'];
        }
        $mechanics = json_decode((string)$DB->get_field('local_stackmathgame_design', 'mechanicsjson', ['id' => $designid]), true);
        $mechanics['companions']['limit'] = 3;
        $DB->set_field('local_stackmathgame_design', 'mechanicsjson', json_encode($mechanics), ['id' => $designid]);
        $DB->set_field('local_stackmathgame', 'designid', $designid, ['cmid' => (int)$cm->coursemodule]);
        $cmid = (int)$cm->coursemodule;
        $flowconfig = \local_stackmathgame\local\service\flow_service::get_slot_config($cmid, 3);
        $flowconfig['branching']['gradedright'] = ['mode' => 'slot', 'target' => 5];
        \local_stackmathgame\local\service\flow_service::save_slot_config($cmid, 3, $flowconfig);
    }
    if ($variant === 'quest' || $variant === 'alternatives') {
        // Issue #9. "quest": a three-stage quest on the first page (slots 1-3), then a second
        // level, opened by a quiz section heading, with its first scene (slot 4).
        // "alternatives": two alternatives on the first page (slots 1-2) of which the player is
        // given one at random, then the next scene (slot 3). Every scene pays 10 points.
        $cmid = (int)$cm->coursemodule;
        $groupsize = $variant === 'quest' ? 3 : 2;
        $slotrecords = $DB->get_records('quiz_slots', ['quizid' => (int)$quiz->id], 'slot ASC', 'id, slot');
        foreach ($slotrecords as $record) {
            $page = (int)$record->slot <= $groupsize ? 1 : (int)$record->slot - $groupsize + 1;
            $DB->set_field('quiz_slots', 'page', $page, ['id' => $record->id]);
        }
        if ($variant === 'quest') {
            $DB->insert_record('quiz_sections', (object)[
                'quizid' => (int)$quiz->id,
                'firstslot' => $groupsize + 1,
                'heading' => 'Level 2: The Mountains',
                'shufflequestions' => 0,
            ]);
        }
        \local_stackmathgame\local\service\question_map_service::ensure_for_cmid($cmid);
        $slotnumbers = array_keys(\local_stackmathgame\local\service\navigation_resolver::pages_for_quiz((int)$quiz->id));
        foreach ($slotnumbers as $slotnumber) {
            $flowconfig = \local_stackmathgame\local\service\flow_service::get_slot_config($cmid, $slotnumber);
            $flowconfig['rewards']['score'] = 10;
            if ($slotnumber === 1) {
                $flowconfig['group'] = $variant === 'quest'
                    ? ['mode' => 'quest', 'pick' => 1, 'strategy' => 'first']
                    : ['mode' => 'alternatives', 'pick' => 1, 'strategy' => 'random'];
            }
            $errors = \local_stackmathgame\local\service\flow_service::save_slot_config($cmid, $slotnumber, $flowconfig);
            if ($errors) {
                fwrite(STDERR, implode(' ', $errors) . "\n");
                exit(1);
            }
        }
    }
    $campaign = null;
    if ($variant === 'campaign') {
        // Issue #7: two more quizzes for the same player - one in the same campaign (label), one in
        // a campaign of its own - so the counters can be compared across quizzes and labels.
        $otherlabel = (int)$DB->insert_record('local_stackmathgame_label', (object)[
            'name' => 'Campaign ' . $stamp, 'idnumber' => 'smgc' . $stamp, 'description' => '', 'status' => 1,
            'timecreated' => time(), 'timemodified' => time(), 'createdby' => null, 'timedeleted' => null,
        ]);
        $campaign = [];
        $paid = [(int)$cm->coursemodule];
        foreach (['same' => 0, 'other' => $otherlabel] as $key => $labelid) {
            $extra = smg_seed_create_quiz($course, ($key === 'same' ? 'Second quest ' : 'Other campaign ') . $stamp);
            foreach ($reviewfields as $field) {
                $default = get_config('quiz', $field);
                $DB->set_field('quiz', $field, $default === false ? 0x11110 : (int)$default, ['id' => $extra->instance]);
            }
            $extraquiz = $DB->get_record('quiz', ['id' => $extra->instance], '*', MUST_EXIST);
            $extracontext = \context_module::instance((int)$extra->coursemodule);
            smg_seed_import_questions(
                $CFG->dirroot . '/local/stackmathgame/tests/fixtures/e2e_verified_questions.xml',
                question_make_default_categories([$extracontext]),
                $course,
                $extraquiz,
                $extracontext
            );
            \mod_quiz\quiz_settings::create((int)$extraquiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
            $extraconfig = \local_stackmathgame\game\quiz_configurator::ensure_default((int)$extra->coursemodule);
            $extraconfig->enabled = 1;
            $extraconfig->designid = $config->designid;
            if ($labelid) {
                $extraconfig->labelid = $labelid;
            }
            $DB->update_record('local_stackmathgame', $extraconfig);
            \local_stackmathgame\local\service\question_map_service::ensure_for_cmid((int)$extra->coursemodule);
            $paid[] = (int)$extra->coursemodule;
            $campaign[$key] = [
                'cmid' => (int)$extra->coursemodule,
                'quizname' => (string)$extraquiz->name,
                'labelid' => (int)$extraconfig->labelid,
            ];
        }
        // Every scene of the three quizzes pays 10 points, so the campaign totals tell a solve.
        foreach ($paid as $paidcmid) {
            foreach (\local_stackmathgame\local\service\flow_service::get_slots($paidcmid) as $slotnumber => $unused) {
                $flowconfig = \local_stackmathgame\local\service\flow_service::get_slot_config($paidcmid, (int)$slotnumber);
                $flowconfig['rewards']['score'] = 10;
                \local_stackmathgame\local\service\flow_service::save_slot_config($paidcmid, (int)$slotnumber, $flowconfig);
            }
        }
    }
    $blockers = \local_stackmathgame\local\service\prerequisite_checker::get_blockers((int)$cm->coursemodule);

    smg_e2e_out([
        'username' => $username,
        'password' => $password,
        'teacher' => isset($teacherid) ? 'smgteacher' . $stamp : null,
        'courseid' => (int)$course->id,
        'cmid' => (int)$cm->coursemodule,
        'quizid' => (int)$quiz->id,
        'quizname' => (string)$quiz->name,
        'questions' => $added,
        'labelid' => (int)$config->labelid,
        'campaign' => $campaign,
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

if ($command === 'hold-scene') {
    // Another request answering the same scene: it holds the scene's reward lock while it works.
    // An answer arriving meanwhile is stored by the question engine and then not counted by the
    // game ("busy") - the case a native resubmission would send twice (issue #5).
    $user = $DB->get_record('user', ['username' => $argv[2] ?? ''], '*', MUST_EXIST);
    $cmid = (int)($argv[3] ?? 0);
    $slot = (int)($argv[4] ?? 0);
    $seconds = max(1, min(60, (int)($argv[5] ?? 15)));
    $quizid = (int)$DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST);
    $profile = \local_stackmathgame\local\service\profile_service::get_or_create_for_quiz((int)$user->id, $quizid);
    $qbe = (int)(\local_stackmathgame\local\service\question_map_service::entries_by_slot($cmid)[$slot] ?? 0);
    $group = \local_stackmathgame\local\service\page_group_resolver::alternatives_group($cmid, $slot);
    $key = $group ? '_node' . sha1(implode(',', $group['identity'])) : ($qbe ? '_q' . $qbe : '_slot' . $slot);
    $lock = \core\lock\lock_config::get_lock_factory('local_stackmathgame_reward')
        ->get_lock('profile' . (int)$profile->id . '_cm' . $cmid . $key, 5);
    if (!$lock) {
        fwrite(STDERR, "lock not taken\n");
        exit(1);
    }
    // Said on its own line before the wait, so the caller knows the lock is held.
    echo json_encode(['held' => true, 'key' => $key]), "\n";
    sleep($seconds);
    $lock->release();
    smg_e2e_out(['released' => true]);
}

if ($command === 'companion-limit') {
    // The design's setting, stored as the Studio stores it; nothing of the player's state changes.
    $cmid = (int)($argv[2] ?? 0);
    $limit = (int)($argv[3] ?? 0);
    if (!in_array($limit, \local_stackmathgame\local\service\companion_service::LIMITS, true)) {
        fwrite(STDERR, "limit must be 3, 5 or 7\n");
        exit(1);
    }
    $designid = (int)$DB->get_field('local_stackmathgame', 'designid', ['cmid' => $cmid], MUST_EXIST);
    $mechanics = json_decode((string)$DB->get_field('local_stackmathgame_design', 'mechanicsjson', ['id' => $designid]), true);
    $mechanics['companions']['limit'] = $limit;
    $DB->set_field('local_stackmathgame_design', 'mechanicsjson', json_encode($mechanics), ['id' => $designid]);
    purge_all_caches();
    echo json_encode(['cmid' => $cmid, 'designid' => $designid, 'limit' => $limit]), "\n";
    exit(0);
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
                if ($name === '-submit' || preg_match('/^ans\d+(_val)?$/', $name)) {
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
    // The profile of this quiz's campaign (label); a player has one per label.
    $labelid = (int)$DB->get_field('local_stackmathgame', 'labelid', ['cmid' => (int)$cm->id]);
    $profile = $DB->get_record(
        'local_stackmathgame_profile',
        ['userid' => $user->id, 'labelid' => $labelid],
        'id, progressjson, score',
        IGNORE_MISSING
    );
    $scores = $DB->get_records_menu('local_stackmathgame_profile', ['userid' => $user->id], 'labelid', 'labelid, score');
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
        // Every campaign's score of this player, by label.
        'scores' => array_map('intval', $scores),
    ]);
}

fwrite(STDERR, "usage: php smg-e2e.php seed [complete|quest|alternatives|industry|levels|campaign|multifield|flow<n>] "
    . "[designslug] | seed-settings | settings-state <cmid> [label] | editor on|off | import-sparse-design | "
    . "state <username> <cmid>\n");
exit(1);
