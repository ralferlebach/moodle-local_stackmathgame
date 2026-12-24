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
 * One side of a race: a separate PHP process doing one production action (issues #9, #22, #24).
 *
 * Started by race_runner.php, never by hand. The argument is a JSON object: action, its
 * parameters, and optionally dir + pause - then the process stops at that race_barrier point
 * until the runner lets it go. It prints one JSON line with what the action returned.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');

$args = json_decode((string)($argv[1] ?? ''), true);
if (!is_array($args)) {
    fwrite(STDERR, "race_child: JSON argument expected\n");
    exit(2);
}
if (!empty($args['pause'])) {
    // Only this process has them: race_barrier::reach() stops here and nowhere else.
    define('LOCAL_STACKMATHGAME_RACE_DIR', (string)$args['dir']);
    define('LOCAL_STACKMATHGAME_RACE_PAUSE', (string)$args['pause']);
}

// The race fixtures use shortanswer questions in place of STACK, also in page groups (issue #9).
\local_stackmathgame\local\service\page_group_resolver::$testgroupqtypes = ['shortanswer'];

$out = ['action' => $args['action'], 'pid' => getmypid()];
try {
    switch ($args['action']) {
        case 'submit':
            if (!empty($args['faultledger'])) {
                // The first grant fails before its ledger: the grant becomes owed (record_pending).
                \local_stackmathgame\local\integration\stash_bridge::$faultbeforeledger = static function (): void {
                    throw new \dml_write_exception('simulated');
                };
            }
            if (!empty($args['faultnote'])) {
                // ... and its note cannot be written either: the retry is queued without a note.
                \local_stackmathgame\local\integration\stash_bridge::$faultbeforenote = static function (): void {
                    throw new \dml_write_exception('simulated note failure');
                };
            }
            \core\session\manager::set_user($DB->get_record('user', ['id' => (int)$args['userid']], '*', MUST_EXIST));
            $_POST['sesskey'] = sesskey();
            $attemptobj = \mod_quiz\quiz_attempt::create((int)$args['attemptid']);
            $qa = $attemptobj->get_question_attempt((int)$args['slot']);
            $result = \local_stackmathgame\external\submit_answer::execute((int)$args['attemptid'], (int)$args['slot'], [
                ['name' => $qa->get_qt_field_name('answer'), 'value' => (string)$args['answer']],
                ['name' => $qa->get_control_field_name('sequencecheck'), 'value' => (string)$qa->get_sequence_check_count()],
            ]);
            $out += array_intersect_key($result, array_flip(['status', 'processed', 'firstsolve', 'cannext', 'message', 'state']));
            break;
        case 'retry':
            $task = new \local_stackmathgame\task\retry_stash_grant();
            $task->set_custom_data((object)$args['data']);
            ob_start();
            $task->execute();
            $out['log'] = trim(ob_get_clean());
            break;
        case 'reset':
            $out['changed'] = \local_stackmathgame\local\service\lifecycle::clear_progress(array_map('intval', $args['cmids']));
            break;
        case 'relabel':
            // The teacher moves the activity to another campaign label.
            $labelid = $DB->insert_record('local_stackmathgame_label', (object)[
                'name' => 'Other campaign ' . random_string(4), 'status' => 1, 'timecreated' => time(), 'timemodified' => time(),
            ]);
            $DB->set_field('local_stackmathgame', 'labelid', $labelid, ['cmid' => (int)$args['cmid']]);
            \cache_helper::purge_all();
            $out['labelid'] = $labelid;
            break;
        case 'replace':
            $out['qbe'] = race_child_replace((int)$args['quizid'], (int)$args['slot']);
            break;
        case 'migrate':
            // The adhoc task's scene decision, for one profile (issue #22, AK05).
            require_once($CFG->dirroot . '/local/stackmathgame/db/upgradelib.php');
            $out['report'] = local_stackmathgame_upgrade_attribute_scene_qbe(2026122400, (int)$args['profileid']);
            break;
        case 'number':
            // The adhoc task's acquisition numbers, for one profile (issue #30).
            require_once($CFG->dirroot . '/local/stackmathgame/db/upgradelib.php');
            $out['report'] = local_stackmathgame_upgrade_number_tamed((int)$args['profileid']);
            break;
        case 'privacy':
            $user = $DB->get_record('user', ['id' => (int)$args['userid']], '*', MUST_EXIST);
            $contexts = \local_stackmathgame\privacy\provider::get_contexts_for_userid((int)$user->id);
            \local_stackmathgame\privacy\provider::delete_data_for_user(
                new \core_privacy\local\request\approved_contextlist($user, 'local_stackmathgame', $contexts->get_contextids())
            );
            $out['deleted'] = true;
            break;
        default:
            throw new \coding_exception('Unknown action ' . $args['action']);
    }
    $out['ok'] = true;
} catch (\Throwable $e) {
    $out['ok'] = false;
    $out['error'] = get_class($e) . ': ' . $e->getMessage();
}
echo json_encode($out), "\n";

/**
 * Put a new question into a quiz slot, as replacing it in the quiz editor does.
 *
 * @param int $quizid The quiz.
 * @param int $slot The slot.
 * @return int The new question's bank entry.
 */
function race_child_replace(int $quizid, int $slot): int {
    global $CFG, $DB;
    require_once((is_dir($CFG->dirroot . '/vendor') ? $CFG->dirroot : dirname($CFG->dirroot)) . '/vendor/autoload.php');
    require_once($CFG->libdir . '/testing/generator/lib.php');
    $generator = new testing_data_generator();
    $qgen = $generator->get_plugin_generator('core_question');
    $question = $qgen->create_question('shortanswer', null, ['category' => $qgen->create_question_category()->id]);
    $qbe = (int)$DB->get_field('question_versions', 'questionbankentryid', ['questionid' => $question->id]);
    $slotid = $DB->get_field('quiz_slots', 'id', ['quizid' => $quizid, 'slot' => $slot]);
    $DB->set_field('question_references', 'questionbankentryid', $qbe, [
        'component' => 'mod_quiz', 'questionarea' => 'slot', 'itemid' => $slotid,
    ]);
    \cache_helper::purge_all();
    return $qbe;
}
