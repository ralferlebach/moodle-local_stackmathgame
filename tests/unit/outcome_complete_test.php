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

use advanced_testcase;
use local_stackmathgame\external\prefetch_next_node;
use local_stackmathgame\external\submit_answer;
use local_stackmathgame\game\quiz_configurator;
use local_stackmathgame\local\service\flow_service;
use local_stackmathgame\local\service\navigation_resolver;
use local_stackmathgame\local\service\question_map_service;
use local_stackmathgame\local\service\slot_config_schema;

/**
 * The "complete" outcome through the real submit path (issue #2).
 *
 * A question that is answered but not marked - here a reflection question that a teacher grades
 * by hand - ends in "complete" with no fraction. The submit used to reduce every outcome to
 * cannext ? gradedright : gradedwrong, so a "complete" rule in the direction card could be
 * configured and was never carried out.
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\external\submit_answer
 * @covers     \local_stackmathgame\local\service\navigation_resolver
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class outcome_complete_test extends advanced_testcase {
    /** @var \stdClass The quiz record. */
    private \stdClass $quiz;
    /** @var int The course-module ID. */
    private int $cmid;
    /** @var \stdClass The student. */
    private \stdClass $student;

    /**
     * A game quiz of three reflection questions, one per page.
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $this->quiz = $generator->create_module('quiz', [
            'course' => $course->id,
            'preferredbehaviour' => 'stackmathgame',
            'questionsperpage' => 1,
        ]);
        $this->cmid = (int)$this->quiz->cmid;
        $questiongenerator = $generator->get_plugin_generator('core_question');
        $category = $questiongenerator->create_question_category();
        for ($i = 0; $i < 3; $i++) {
            $question = $questiongenerator->create_question('essay', 'plain', ['category' => $category->id]);
            quiz_add_quiz_question($question->id, $this->quiz);
        }
        // A STACK question on its own last page: without one the game is not playable and the
        // server refuses every answer (issue #21). It is never answered here.
        if (!\local_stackmathgame\tests\game_quiz_testcase::configure_cas()) {
            $this->markTestSkipped('No working Maxima connection for the STACK question.');
        }
        $stack = $questiongenerator->create_question('stack', 'test3', ['category' => $category->id]);
        quiz_add_quiz_question($stack->id, $this->quiz);
        \mod_quiz\quiz_settings::create($this->quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
        $this->quiz = $DB->get_record('quiz', ['id' => $this->quiz->id], '*', MUST_EXIST);

        quiz_configurator::ensure_default($this->cmid);
        question_map_service::ensure_for_cmid($this->cmid);
        $DB->set_field('local_stackmathgame', 'enabled', 1, ['cmid' => $this->cmid]);

        $this->student = $generator->create_and_enrol(get_course($course->id), 'student');
        $this->setUser($this->student);
    }

    /**
     * Start an attempt as the student.
     *
     * @return \mod_quiz\quiz_attempt The attempt.
     */
    private function start_attempt(): \mod_quiz\quiz_attempt {
        return \local_stackmathgame\tests\game_quiz_testcase::start_attempt_for((int)$this->quiz->id, (int)$this->student->id);
    }

    /**
     * Submit a reflection through the web service.
     *
     * @param \mod_quiz\quiz_attempt $attemptobj The attempt.
     * @param int $slot The slot.
     * @return array The web service result.
     */
    private function submit_reflection(\mod_quiz\quiz_attempt $attemptobj, int $slot): array {
        $_POST['sesskey'] = sesskey();
        $qa = $attemptobj->get_question_attempt($slot);
        $answers = [
            ['name' => $qa->get_qt_field_name('answer'), 'value' => 'The function is odd because f(-x) = -f(x).'],
            ['name' => $qa->get_qt_field_name('answerformat'), 'value' => (string)FORMAT_PLAIN],
            ['name' => $qa->get_control_field_name('sequencecheck'), 'value' => (string)$qa->get_sequence_check_count()],
        ];
        return submit_answer::execute((int)$attemptobj->get_attemptid(), $slot, $answers);
    }

    /**
     * Configure slot 1: an answered reflection ends the run; a correct answer would jump to 3.
     */
    private function configure_distinct_rules(): void {
        $config = flow_service::get_slot_config($this->cmid, 1);
        $config['branching'][slot_config_schema::OUTCOME_COMPLETE] = ['mode' => 'end'];
        $config['branching'][slot_config_schema::OUTCOME_GRADEDRIGHT] = ['mode' => 'slot', 'target' => 3];
        $this->assertSame([], flow_service::save_slot_config($this->cmid, 1, $config));
    }

    /**
     * An answered, unmarked question takes its own "complete" rule - not the gradedright one.
     */
    public function test_submit_carries_out_the_complete_rule(): void {
        $this->configure_distinct_rules();
        $attemptobj = $this->start_attempt();

        $result = $this->submit_reflection($attemptobj, 1);

        $this->assertTrue($result['processed']);
        $this->assertSame('complete', $result['state']);
        $this->assertSame(slot_config_schema::OUTCOME_COMPLETE, $result['outcome']);
        $this->assertSame(navigation_resolver::ACTION_FINISH, $result['navigation']['action']);
    }

    /**
     * The prefetch, given the submit's outcome, resolves the same decision.
     */
    public function test_prefetch_agrees_with_submit(): void {
        $this->configure_distinct_rules();
        $attemptobj = $this->start_attempt();
        $result = $this->submit_reflection($attemptobj, 1);

        $prefetch = prefetch_next_node::execute(
            (int)$this->quiz->id,
            1,
            $result['outcome'],
            (int)$attemptobj->get_attemptid()
        );

        $this->assertSame($result['navigation']['action'], $prefetch['navigation']['action']);
        $this->assertSame($result['navigation']['nextslot'], $prefetch['navigation']['nextslot']);
    }

    /**
     * Without a rule of its own, an answered reflection moves on linearly.
     */
    public function test_complete_without_rule_moves_on(): void {
        $attemptobj = $this->start_attempt();

        $result = $this->submit_reflection($attemptobj, 1);

        $this->assertSame(slot_config_schema::OUTCOME_COMPLETE, $result['outcome']);
        $this->assertSame(navigation_resolver::ACTION_CONTINUE, $result['navigation']['action']);
        $this->assertSame(2, $result['navigation']['nextslot']);
    }
}
