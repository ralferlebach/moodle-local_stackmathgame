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

namespace local_stackmathgame\unit;

use local_stackmathgame\local\integration\availability;
use local_stackmathgame\local\service\flow_service;
use local_stackmathgame\local\service\profile_service;
use local_stackmathgame\tests\course_actions;
use local_stackmathgame\tests\game_quiz_testcase;

/**
 * Backup, restore, duplicate, delete and reset of an activity's game (issue #29).
 *
 * Real Moodle backup and restore controllers, not a simulation. The course holds two game
 * quizzes on one campaign label, so it shows that one activity's lifecycle does not touch the
 * other's configuration or progress.
 *
 * @package    local_stackmathgame
 * @covers     \backup_local_stackmathgame_plugin
 * @covers     \restore_local_stackmathgame_plugin
 * @covers     \local_stackmathgame\local\service\lifecycle
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class lifecycle_test extends game_quiz_testcase {
    /** @var int The campaign label. */
    private int $labelid;
    /** @var array First quiz: cmid, quizid. */
    private array $a;
    /** @var array Second quiz in the same course and label. */
    private array $b;
    /** @var int Stash item of the course, or 0 without block_stash. */
    private int $itemid = 0;

    /**
     * A course with two game quizzes on one named label, direction cards and (when available) a stash.
     */
    protected function setUp(): void {
        global $CFG, $DB;

        parent::setUp();
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        require_once($CFG->dirroot . '/course/lib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->backup_file_logger_level = \backup::LOG_NONE;

        $this->create_game_quiz(3);
        $this->a = ['cmid' => $this->fixturecmid, 'quizid' => $this->fixturequizid];
        $this->labelid = (int)$DB->insert_record('local_stackmathgame_label', (object)[
            'name' => 'Campaign North', 'idnumber' => 'north', 'status' => 1, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $DB->set_field('local_stackmathgame', 'labelid', $this->labelid, ['cmid' => $this->a['cmid']]);
        $DB->set_field('local_stackmathgame', 'teacherdisplayname', 'Into the north', ['cmid' => $this->a['cmid']]);

        // A second game quiz in the same course, same label.
        $quiz = $this->getDataGenerator()->create_module('quiz', [
            'course' => $this->fixturecourse->id, 'preferredbehaviour' => 'stackmathgame', 'questionsperpage' => 1,
        ]);
        $this->b = ['cmid' => (int)$quiz->cmid, 'quizid' => (int)$quiz->id];
        $this->add_quiz_questions($quiz, 1);
        $config = \local_stackmathgame\game\quiz_configurator::ensure_default($this->b['cmid']);
        $DB->update_record('local_stackmathgame', (object)['id' => $config->id, 'labelid' => $this->labelid, 'enabled' => 1]);

        $card = flow_service::get_slot_config($this->a['cmid'], 1);
        $card['branching']['gradedright'] = ['mode' => 'slot', 'target' => 3];
        $card['rewards']['score'] = 25;
        if (availability::has_block_stash()) {
            $stashid = $DB->insert_record('block_stash', (object)['courseid' => $this->fixturecourse->id,
                'timecreated' => time(), 'timemodified' => time()]);
            $this->itemid = (int)$DB->insert_record('block_stash_items', (object)['stashid' => $stashid, 'name' => 'Gem',
                'detail' => '', 'detailformat' => FORMAT_HTML, 'amounttopickup' => 0,
                'timecreated' => time(), 'timemodified' => time()]);
            $card['rewards']['stash'] = ['itemid' => $this->itemid, 'quantity' => 2];
            // No stash block is added to the course: block_stash's own restore fails on the
            // installed version ("Unexpected property 'maxnumber'"), independently of this plugin.
            // Without the block the stash does not travel, and the card must drop the reward.
        }
        $this->assertSame([], flow_service::save_slot_config($this->a['cmid'], 1, $card));
    }

    /**
     * Back up the fixture course and restore it as a new course.
     *
     * @param bool $users Whether the backup includes user data.
     * @return int The new course id.
     */
    private function backup_and_restore(bool $users = false): int {
        global $CFG, $USER;

        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $this->fixturecourse->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_value($users);
        $bc->execute_plan();
        $file = $bc->get_results()['backup_destination'];
        $bc->destroy();
        $dir = 'smg-' . random_string(8);
        $file->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), $CFG->tempdir . '/backup/' . $dir);

        $newcourseid = \restore_dbops::create_new_course('Restored', 'RESTORED' . random_string(4), 1);
        $rc = new \restore_controller(
            $dir,
            $newcourseid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id,
            \backup::TARGET_NEW_COURSE
        );
        if ($users) {
            $rc->get_plan()->get_setting('users')->set_value(true);
        }
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
        return $newcourseid;
    }

    /**
     * The quiz course-module of a course whose name matches the first fixture quiz.
     *
     * @param int $courseid The course.
     * @param int $exclude A course-module to skip.
     * @return \stdClass The configuration row of the game quiz restored from quiz A.
     */
    private function config_like_a(int $courseid, int $exclude = 0): \stdClass {
        global $DB;
        $rows = $DB->get_records_select(
            'local_stackmathgame',
            'courseid = :c AND cmid <> :x AND teacherdisplayname = :n',
            ['c' => $courseid, 'x' => $exclude, 'n' => 'Into the north']
        );
        $this->assertCount(1, $rows);
        return reset($rows);
    }

    /**
     * A restored course gets its own configuration and cards, on the existing campaign.
     */
    public function test_backup_restore_into_new_course(): void {
        global $DB;

        $labels = $DB->count_records('local_stackmathgame_label');
        $newcourseid = $this->backup_and_restore();

        $config = $this->config_like_a($newcourseid);
        $this->assertNotEquals($this->a['cmid'], (int)$config->cmid);
        $this->assertSame($this->labelid, (int)$config->labelid, 'The restore did not reuse the campaign.');
        $this->assertSame($labels, $DB->count_records('local_stackmathgame_label'), 'The restore duplicated a campaign.');
        $this->assertSame(1, (int)$config->enabled);
        $this->assertNull($config->createdby, 'An author travelled without user data.');

        $card = flow_service::get_slot_config((int)$config->cmid, 1);
        $rule = array_intersect_key($card['branching']['gradedright'], ['mode' => 1, 'target' => 1]);
        $this->assertSame(['mode' => 'slot', 'target' => 3], $rule);
        $this->assertSame(25, $card['rewards']['score']);
        // Every card points at a question of the restored quiz.
        $newquizid = (int)$DB->get_field('course_modules', 'instance', ['id' => $config->cmid]);
        foreach ($DB->get_records('local_stackmathgame_questionmap', ['cmid' => $config->cmid]) as $row) {
            $this->assertTrue(
                $DB->record_exists_sql(
                    'SELECT 1 FROM {quiz_slots} s
                       JOIN {question_references} r ON r.itemid = s.id AND r.component = :c AND r.questionarea = :a
                       JOIN {question_versions} v ON v.questionbankentryid = r.questionbankentryid
                      WHERE s.quizid = :q AND s.slot = :slot AND v.questionid = :qid',
                    ['c' => 'mod_quiz', 'a' => 'slot', 'q' => $newquizid, 'slot' => $row->slotnumber, 'qid' => $row->questionid]
                ),
                "Slot {$row->slotnumber} of the restored map points at a question the restored quiz does not use."
            );
        }
        if ($this->itemid) {
            $newitem = (int)$card['rewards']['stash']['itemid'];
            $this->assertNotSame($this->itemid, $newitem, 'The stash reward still points into the source course.');
            $this->assertSame(0, $newitem, 'An item that did not travel must be dropped, not kept.');
        }
        // The source is untouched.
        $this->assertSame(25, flow_service::get_slot_config($this->a['cmid'], 1)['rewards']['score']);
    }

    /**
     * With user data (issue #29): the restored activity has its own ids throughout, the players'
     * game progress does not travel into it (the campaign's profiles stay with the original
     * activities, where they were earned), and deleting or resetting the copy leaves the original's
     * progress, configuration and campaign untouched.
     */
    public function test_backup_restore_with_user_data(): void {
        global $DB;

        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $this->fixturecourse->id, 'student');
        $profile = profile_service::get_or_create((int)$student->id, $this->labelid);
        $qbe = (int)$DB->get_field_sql(
            "SELECT r.questionbankentryid FROM {quiz_slots} s
               JOIN {question_references} r ON r.itemid = s.id AND r.component = 'mod_quiz' AND r.questionarea = 'slot'
              WHERE s.quizid = :q AND s.slot = 1",
            ['q' => $this->a['quizid']]
        );
        profile_service::apply_progress((int)$profile->id, [
            'scoredelta' => 25,
            'progress' => profile_service::node_patch(
                $this->a['cmid'],
                1,
                ['solved' => 1, 'state' => 'gradedright', 'qbe' => $qbe]
            ),
        ]);
        $DB->insert_record('local_stackmathgame_inventory', (object)['profileid' => $profile->id, 'itemkey' => 'gem',
            'quantity' => 2, 'statejson' => '{}', 'timecreated' => time(), 'timemodified' => time()]);
        $profiles = $DB->count_records('local_stackmathgame_profile');
        $labels = $DB->count_records('local_stackmathgame_label');

        $newcourseid = $this->backup_and_restore(true);

        $config = $this->config_like_a($newcourseid);
        $newcmid = (int)$config->cmid;
        $newquizid = (int)$DB->get_field('course_modules', 'instance', ['id' => $newcmid]);
        $this->assertNotEquals($this->a['cmid'], $newcmid);
        $this->assertNotEquals($this->a['quizid'], $newquizid);
        $this->assertSame($this->labelid, (int)$config->labelid);
        $this->assertSame($labels, $DB->count_records('local_stackmathgame_label'), 'The restore duplicated a campaign.');
        $this->assertTrue($DB->record_exists('user_enrolments', ['userid' => $student->id]), 'User data did not travel.');
        // Map rows: the restored quiz's own slots and questions, as many as the source has.
        foreach ($DB->get_records('local_stackmathgame_questionmap', ['cmid' => $newcmid]) as $row) {
            $this->assertTrue($DB->record_exists_sql(
                'SELECT 1 FROM {quiz_slots} s
                   JOIN {question_references} r ON r.itemid = s.id AND r.component = :c AND r.questionarea = :a
                   JOIN {question_versions} v ON v.questionbankentryid = r.questionbankentryid
                  WHERE s.quizid = :q AND s.slot = :slot AND v.questionid = :qid',
                ['c' => 'mod_quiz', 'a' => 'slot', 'q' => $newquizid, 'slot' => $row->slotnumber, 'qid' => $row->questionid]
            ));
        }
        $this->assertSame(
            $DB->count_records('local_stackmathgame_questionmap', ['cmid' => $this->a['cmid']]),
            $DB->count_records('local_stackmathgame_questionmap', ['cmid' => $newcmid])
        );
        // No game data of players in the copy: profiles are the campaign's and stay where they were earned.
        $this->assertSame($profiles, $DB->count_records('local_stackmathgame_profile'), 'A profile was duplicated.');
        $stored = $DB->get_record('local_stackmathgame_profile', ['id' => $profile->id]);
        $this->assertSame([], profile_service::solved_slots($stored, $newcmid), 'Progress appeared in the restored activity.');
        $this->assertSame([1 => true], profile_service::solved_slots($stored, $this->a['cmid']));

        // Reset and delete of the copy leave the original alone.
        reset_course_userdata((object)['id' => $newcourseid, 'reset_quiz_attempts' => 1,
            'reset_start_date' => 0, 'reset_end_date' => 0]);
        delete_course($newcourseid, false);
        $stored = $DB->get_record('local_stackmathgame_profile', ['id' => $profile->id]);
        $this->assertSame([1 => true], profile_service::solved_slots($stored, $this->a['cmid']), 'The original lost progress.');
        $this->assertSame(25, (int)$stored->score);
        $this->assertSame(2, (int)$DB->get_field('local_stackmathgame_inventory', 'quantity', ['profileid' => $profile->id]));
        $this->assertFalse($DB->record_exists('local_stackmathgame', ['cmid' => $newcmid]));
        $this->assertFalse($DB->record_exists('local_stackmathgame_questionmap', ['cmid' => $newcmid]));
        $this->assertSame(25, flow_service::get_slot_config($this->a['cmid'], 1)['rewards']['score']);
        $this->assertTrue($DB->record_exists('local_stackmathgame_label', ['id' => $this->labelid]));
    }

    /**
     * A design the target site does not have: default design, game off, nothing broken.
     */
    public function test_restore_without_the_design_switches_the_game_off(): void {
        global $DB;

        $designid = (int)$DB->insert_record('local_stackmathgame_design', (object)[
            'name' => 'Gone', 'slug' => 'gone_design', 'modecomponent' => 'stackmathgamemode_rpg', 'isbundled' => 0,
            'isactive' => 1, 'versioncode' => 1, 'narrativejson' => '{}', 'uijson' => '{}', 'mechanicsjson' => '{}',
            'assetmanifestjson' => '{}', 'importmetajson' => '{}', 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $DB->set_field('local_stackmathgame', 'designid', $designid, ['cmid' => $this->a['cmid']]);
        $CFG = $GLOBALS['CFG'];
        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $this->fixturecourse->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $GLOBALS['USER']->id
        );
        $bc->get_plan()->get_setting('users')->set_value(false);
        $bc->execute_plan();
        $file = $bc->get_results()['backup_destination'];
        $bc->destroy();
        $DB->set_field(
            'local_stackmathgame',
            'designid',
            \local_stackmathgame\game\theme_manager::ensure_default_design(),
            ['designid' => $designid]
        );
        $DB->delete_records('local_stackmathgame_design', ['id' => $designid]);

        $dir = 'smg-' . random_string(8);
        $file->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), $CFG->tempdir . '/backup/' . $dir);
        $newcourseid = \restore_dbops::create_new_course('R2', 'R2' . random_string(4), 1);
        $rc = new \restore_controller(
            $dir,
            $newcourseid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $GLOBALS['USER']->id,
            \backup::TARGET_NEW_COURSE
        );
        $rc->execute_precheck();
        $rc->execute_plan();
        $rc->destroy();

        $config = $this->config_like_a($newcourseid);
        $this->assertSame(0, (int)$config->enabled);
        $this->assertSame(\local_stackmathgame\game\theme_manager::ensure_default_design(), (int)$config->designid);
    }

    /**
     * Duplicating an activity copies its game into the same course and campaign.
     */
    public function test_duplicate_activity(): void {
        $cm = get_coursemodule_from_id('quiz', $this->a['cmid'], 0, false, MUST_EXIST);
        $newcm = course_actions::duplicate_module(get_course($this->fixturecourse->id), $cm);

        $config = $this->config_like_a((int)$this->fixturecourse->id, $this->a['cmid']);
        $this->assertSame((int)$newcm->id, (int)$config->cmid);
        $this->assertSame($this->labelid, (int)$config->labelid);
        $this->assertSame(25, flow_service::get_slot_config((int)$newcm->id, 1)['rewards']['score']);
        if ($this->itemid) {
            // Same course: the item is the course's own, and stays.
            $this->assertSame($this->itemid, flow_service::get_slot_config((int)$newcm->id, 1)['rewards']['stash']['itemid']);
        }
    }

    /**
     * Deleting an activity removes what it owns - and nothing of its neighbour or the campaign.
     */
    public function test_delete_activity(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $profile = profile_service::get_or_create((int)$user->id, $this->labelid);
        profile_service::apply_progress((int)$profile->id, [
            'scoredelta' => 25,
            'progress' => array_replace_recursive(
                profile_service::node_patch($this->a['cmid'], 1, ['solved' => 1]),
                profile_service::node_patch($this->b['cmid'], 1, ['solved' => 1])
            ),
        ]);
        $DB->insert_record('local_stackmathgame_stashmap', (object)['quizid' => $this->a['quizid'], 'slotnumber' => 1,
            'stashcourseid' => $this->fixturecourse->id, 'stashitemid' => 1, 'grantquantity' => 1, 'mode' => 'firstsolve',
            'enabled' => 1, 'timecreated' => time(), 'timemodified' => time()]);

        course_actions::delete_module($this->a['cmid']);

        $this->assertFalse($DB->record_exists('local_stackmathgame', ['cmid' => $this->a['cmid']]));
        $this->assertFalse($DB->record_exists('local_stackmathgame_questionmap', ['cmid' => $this->a['cmid']]));
        $this->assertFalse($DB->record_exists('local_stackmathgame_stashmap', ['quizid' => $this->a['quizid']]));
        $profile = $DB->get_record('local_stackmathgame_profile', ['id' => $profile->id]);
        $this->assertSame([], profile_service::solved_slots($profile, $this->a['cmid']));
        $this->assertSame([1 => true], profile_service::solved_slots($profile, $this->b['cmid']), 'The neighbour lost progress.');
        $this->assertSame(25, (int)$profile->score, 'Campaign score was taken away.');
        $this->assertTrue($DB->record_exists('local_stackmathgame', ['cmid' => $this->b['cmid']]));
        $this->assertTrue($DB->record_exists('local_stackmathgame_label', ['id' => $this->labelid]));
    }

    /**
     * Deleting the course removes the game of all its activities; the campaign stays.
     */
    public function test_delete_course(): void {
        global $DB;

        delete_course($this->fixturecourse->id, false);

        $this->assertFalse($DB->record_exists('local_stackmathgame', ['courseid' => $this->fixturecourse->id]));
        $this->assertFalse($DB->record_exists_select(
            'local_stackmathgame_questionmap',
            'cmid IN (:a, :b)',
            ['a' => $this->a['cmid'], 'b' => $this->b['cmid']]
        ));
        $this->assertTrue($DB->record_exists('local_stackmathgame_label', ['id' => $this->labelid]));
    }

    /**
     * A reset that deletes quiz attempts clears the scenes of the course's quizzes; configuration stays.
     */
    public function test_reset_clears_scene_progress(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $profile = profile_service::get_or_create((int)$user->id, $this->labelid);
        profile_service::apply_progress((int)$profile->id, [
            'scoredelta' => 25,
            'progress' => profile_service::node_patch($this->a['cmid'], 1, ['solved' => 1]),
        ]);

        reset_course_userdata((object)['id' => $this->fixturecourse->id, 'reset_quiz_attempts' => 1,
            'reset_start_date' => 0, 'reset_end_date' => 0]);

        $profile = $DB->get_record('local_stackmathgame_profile', ['id' => $profile->id]);
        $this->assertSame([], profile_service::solved_slots($profile, $this->a['cmid']));
        $this->assertSame(25, (int)$profile->score);
        $this->assertSame(25, flow_service::get_slot_config($this->a['cmid'], 1)['rewards']['score']);
    }
}
