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

use local_stackmathgame\external\submit_answer;
use local_stackmathgame\local\integration\availability;
use local_stackmathgame\local\service\flow_service;
use local_stackmathgame\tests\game_quiz_testcase;

/**
 * The optional bridges along the production path: submit_answer → dispatcher → stash/XP (issue #24).
 *
 * A scene pays its item and its question_solved event once - on the submission that solves it -
 * and only items of the quiz's own course stash are granted.
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\local\integration\stash_bridge
 * @covers     \local_stackmathgame\local\integration\xp_bridge
 * @covers     \local_stackmathgame\external\submit_answer
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class bridge_firstsolve_test extends game_quiz_testcase {
    /** @var \stdClass The student. */
    private \stdClass $student;

    /**
     * A running game quiz with a stash block in its course, and a student.
     */
    protected function setUp(): void {
        parent::setUp();
        if (!availability::has_block_stash()) {
            $this->markTestSkipped('block_stash is not installed: the grant path under test does not exist.');
        }
        $this->resetAfterTest();
        // The grant refuses to run inside a caller's transaction (issue #24) - and PHPUnit wraps
        // every test in one unless told not to.
        $this->preventResetByRollback();
        $this->setAdminUser();
        $this->create_game_quiz(2);
        $this->add_stash_block((int)$this->fixturecourse->id);
        $this->student = $this->create_enrolled_student();
        $_POST['sesskey'] = sesskey();
    }

    /**
     * Clean up the request superglobals.
     */
    protected function tearDown(): void {
        unset($_POST['sesskey']);
        parent::tearDown();
    }

    /**
     * Put a stash block into a course.
     *
     * @param int $courseid The course.
     */
    private function add_stash_block(int $courseid): void {
        global $DB;
        $DB->insert_record('block_instances', (object)[
            'blockname' => 'stash', 'parentcontextid' => \context_course::instance($courseid)->id,
            'showinsubcontexts' => 0, 'requiredbytheme' => 0, 'pagetypepattern' => 'course-view-*',
            'defaultregion' => 'side-pre', 'defaultweight' => 0, 'configdata' => '',
            'timecreated' => time(), 'timemodified' => time(),
        ]);
    }

    /**
     * Create a stash item in a course.
     *
     * @param int $courseid The course.
     * @return int The item ID.
     */
    private function make_item(int $courseid): int {
        global $DB;
        $stashid = $DB->get_field('block_stash', 'id', ['courseid' => $courseid])
            ?: $DB->insert_record('block_stash', (object)[
                'courseid' => $courseid,
                'timecreated' => time(),
                'timemodified' => time(),
            ]);
        return (int)$DB->insert_record('block_stash_items', (object)[
            'stashid' => $stashid, 'name' => 'Gem ' . random_int(1, 99999), 'detail' => '', 'detailformat' => FORMAT_HTML,
            'amounttopickup' => 0, 'timecreated' => time(), 'timemodified' => time(),
        ]);
    }

    /**
     * Start an attempt as the student.
     *
     * @param int $number The attempt number.
     * @return \mod_quiz\quiz_attempt The attempt.
     */
    private function start(int $number = 1): \mod_quiz\quiz_attempt {
        $quizobj = \mod_quiz\quiz_settings::create($this->fixturequizid, (int)$this->student->id);
        $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
        $quba->set_preferred_behaviour('immediatefeedback');
        $attempt = quiz_create_attempt($quizobj, $number, false, time(), false, (int)$this->student->id);
        quiz_start_new_attempt($quizobj, $quba, $attempt, $number, time());
        quiz_attempt_save_started($quizobj, $quba, $attempt);
        return \mod_quiz\quiz_attempt::create($attempt->id);
    }

    /**
     * Answer slot 1 correctly.
     *
     * @param \mod_quiz\quiz_attempt $attemptobj The attempt.
     * @return array The submit result.
     */
    private function solve(\mod_quiz\quiz_attempt $attemptobj): array {
        $_POST['sesskey'] = sesskey();
        $qa = $attemptobj->get_question_attempt(1);
        return submit_answer::execute((int)$attemptobj->get_attemptid(), 1, [
            ['name' => $qa->get_qt_field_name('answer'), 'value' => 'frog'],
            ['name' => $qa->get_control_field_name('sequencecheck'), 'value' => (string)$qa->get_sequence_check_count()],
        ]);
    }

    /**
     * The quantity of an item the student holds.
     *
     * @param int $itemid The item.
     * @return int The quantity, 0 when none.
     */
    private function held(int $itemid): int {
        global $DB;
        return (int)$DB->get_field('block_stash_user_items', 'quantity', ['userid' => $this->student->id, 'itemid' => $itemid]);
    }

    /**
     * The first solve grants the item once; a later correct answer to the same scene grants nothing.
     */
    public function test_repeat_of_a_solved_scene_grants_nothing(): void {
        $this->setAdminUser();
        $itemid = $this->make_item((int)$this->fixturecourse->id);
        $config = flow_service::get_slot_config($this->fixturecmid, 1);
        $config['rewards']['stash'] = ['itemid' => $itemid, 'quantity' => 2];
        $this->assertSame([], flow_service::save_slot_config($this->fixturecmid, 1, $config));
        $this->setUser($this->student);

        $sink = $this->redirectEvents();
        $first = $this->solve($this->start(1));
        $this->assertTrue($first['firstsolve']);
        $this->assertSame(2, $this->held($itemid));

        $second = $this->solve($this->start(2));
        $this->assertTrue($second['cannext'], 'The repeat must still let the player on.');
        $this->assertFalse($second['firstsolve']);
        $this->assertSame(2, $this->held($itemid), 'The repeat granted the item again.');

        $names = array_map(fn($e) => $e->eventname, $sink->get_events());
        $sink->close();
        $this->assertSame(1, count(array_keys($names, '\\local_stackmathgame\\event\\stash_item_granted')));
        if (availability::has_block_xp()) {
            $this->assertSame(
                1,
                count(array_keys($names, '\\local_stackmathgame\\event\\question_solved')),
                'question_solved fired for a repeat.'
            );
        }
    }

    /**
     * A direction card cannot name another course's item or one that does not exist.
     */
    public function test_foreign_or_missing_item_is_refused_at_save(): void {
        global $DB;

        $this->setAdminUser();
        $other = $this->getDataGenerator()->create_course();
        $foreign = $this->make_item((int)$other->id);
        $gone = $this->make_item((int)$this->fixturecourse->id);
        $DB->delete_records('block_stash_items', ['id' => $gone]);

        foreach ([$foreign => 'another course', $gone => 'a deleted item'] as $itemid => $why) {
            $config = flow_service::get_slot_config($this->fixturecmid, 1);
            $config['rewards']['stash'] = ['itemid' => $itemid, 'quantity' => 1];
            $this->assertNotEmpty(flow_service::save_slot_config($this->fixturecmid, 1, $config), "Saved {$why}.");
        }
    }

    /**
     * A stored mapping that names another course's item grants nothing at runtime.
     */
    public function test_foreign_item_in_a_stored_mapping_grants_nothing(): void {
        global $DB;

        $this->setAdminUser();
        $other = $this->getDataGenerator()->create_course();
        $this->add_stash_block((int)$other->id);
        $foreign = $this->make_item((int)$other->id);
        // Written behind the validation, as an old site or a hand edit could have it.
        $DB->set_field(
            'local_stackmathgame_questionmap',
            'configjson',
            json_encode(['rewards' => ['stash' => ['itemid' => $foreign, 'quantity' => 1]]]),
            ['cmid' => $this->fixturecmid, 'slotnumber' => 1]
        );
        $DB->insert_record('local_stackmathgame_stashmap', (object)[
            'quizid' => $this->fixturequizid, 'slotnumber' => 1, 'stashcourseid' => (int)$other->id,
            'stashitemid' => $foreign, 'grantquantity' => 1, 'mode' => 'firstsolve', 'enabled' => 1,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $this->setUser($this->student);

        $result = $this->solve($this->start(1));
        $this->resetDebugging();
        $this->assertTrue($result['firstsolve']);
        $this->assertSame(0, $this->held($foreign), 'An item of another course was granted.');
    }
}
