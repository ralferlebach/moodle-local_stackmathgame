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

use local_stackmathgame\external\get_question_fragment;
use local_stackmathgame\external\submit_answer;
use local_stackmathgame\local\service\flow_service;
use local_stackmathgame\local\service\profile_service;
use local_stackmathgame\local\service\slot_config_schema;
use local_stackmathgame\tests\game_quiz_testcase;

/**
 * Two quizzes of one label keep their scenes apart (issue #22).
 *
 * Both quizzes use the site's default label, so one profile serves both - which is the point of
 * a label. Slot 1 of quiz A and slot 1 of quiz B are nevertheless different scenes: solving one
 * must neither pay the other's reward away nor open the other's quest stages.
 *
 * Built on shortanswer questions ("frog" is right), which need no CAS.
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\local\service\profile_service
 * @covers     \local_stackmathgame\external\submit_answer
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class progress_scope_test extends game_quiz_testcase {
    /** @var array Quiz A: quizid, cmid. */
    private array $a;
    /** @var array Quiz B: quizid, cmid. */
    private array $b;
    /** @var \stdClass The student, enrolled in both. */
    private \stdClass $student;

    /**
     * Two game quizzes of the default label, in two courses, and a student in both.
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->create_game_quiz(3);
        $this->a = ['quizid' => $this->fixturequizid, 'cmid' => $this->fixturecmid];
        $coursea = $this->fixturecourse;
        $this->create_game_quiz(3);
        $this->b = ['quizid' => $this->fixturequizid, 'cmid' => $this->fixturecmid];

        $this->assertSame(
            (int)$DB->get_field('local_stackmathgame', 'labelid', ['cmid' => $this->a['cmid']]),
            (int)$DB->get_field('local_stackmathgame', 'labelid', ['cmid' => $this->b['cmid']]),
            'The fixture must put both quizzes on one label.'
        );
        $this->student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($this->student->id, $coursea->id, 'student');
        $this->getDataGenerator()->enrol_user($this->student->id, $this->fixturecourse->id, 'student');
        $this->setUser($this->student);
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
     * Start an attempt on a quiz as the student.
     *
     * @param array $quiz Quiz ids.
     * @return \mod_quiz\quiz_attempt The attempt.
     */
    private function start(array $quiz): \mod_quiz\quiz_attempt {
        global $DB;

        $quizobj = \mod_quiz\quiz_settings::create($quiz['quizid'], (int)$this->student->id);
        $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
        $quba->set_preferred_behaviour('immediatefeedback');
        $number = 1 + $DB->count_records('quiz_attempts', ['quiz' => $quiz['quizid'], 'userid' => $this->student->id]);
        // A new attempt is opened only once the earlier one is over, as in the quiz itself.
        $DB->set_field('quiz_attempts', 'state', 'finished', ['quiz' => $quiz['quizid'], 'userid' => $this->student->id]);
        $attempt = quiz_create_attempt($quizobj, $number, false, time(), false, (int)$this->student->id);
        quiz_start_new_attempt($quizobj, $quba, $attempt, $number, time());
        quiz_attempt_save_started($quizobj, $quba, $attempt);
        return \mod_quiz\quiz_attempt::create($attempt->id);
    }

    /**
     * Answer a slot as the browser does.
     *
     * @param \mod_quiz\quiz_attempt $attemptobj The attempt.
     * @param int $slot The slot.
     * @param string $answer The answer.
     * @return array The submit result.
     */
    private function answer(\mod_quiz\quiz_attempt $attemptobj, int $slot, string $answer): array {
        $attemptobj = \mod_quiz\quiz_attempt::create((int)$attemptobj->get_attemptid());
        $qa = $attemptobj->get_question_attempt($slot);
        return submit_answer::execute((int)$attemptobj->get_attemptid(), $slot, [
            ['name' => $qa->get_qt_field_name('answer'), 'value' => $answer],
            ['name' => $qa->get_control_field_name('sequencecheck'), 'value' => (string)$qa->get_sequence_check_count()],
        ]);
    }

    /**
     * The student's one profile.
     *
     * @return \stdClass The profile.
     */
    private function profile(): \stdClass {
        global $DB;
        return $DB->get_record('local_stackmathgame_profile', ['userid' => $this->student->id], '*', MUST_EXIST);
    }

    /**
     * Solving slot 1 in quiz A leaves slot 1 of quiz B unsolved, and B pays its own reward.
     */
    public function test_same_slot_in_two_quizzes_is_two_scenes(): void {
        foreach ([$this->a, $this->b] as $quiz) {
            $config = flow_service::get_slot_config($quiz['cmid'], 1);
            $config['rewards']['score'] = 25;
            $config['rewards']['xp'] = 5;
            $this->assertSame([], flow_service::save_slot_config($quiz['cmid'], 1, $config));
        }
        $first = $this->answer($this->start($this->a), 1, 'frog');
        $this->assertTrue($first['firstsolve']);
        $this->assertGreaterThan(0, $first['scoredelta']);

        $profile = $this->profile();
        $this->assertTrue(profile_service::is_slot_solved($profile, 1, $this->a['cmid']));
        $this->assertFalse(
            profile_service::is_slot_solved($profile, 1, $this->b['cmid']),
            'Quiz B inherited the scene solved in quiz A.'
        );

        $second = $this->answer($this->start($this->b), 1, 'frog');
        $this->assertTrue($second['firstsolve'], 'Quiz B treated its own first solve as a repeat.');
        $this->assertSame($first['scoredelta'], $second['scoredelta'], 'Quiz B paid no reward for its scene.');

        $profile = $this->profile();
        $this->assertSame($first['scoredelta'] + $second['scoredelta'], (int)$profile->score);
        $this->assertSame([1 => true], profile_service::solved_slots($profile, $this->a['cmid']));
        $this->assertSame([1 => true], profile_service::solved_slots($profile, $this->b['cmid']));
        $this->assertSame(2, profile_service::build_summary($profile)['solvedcount']);
    }

    /**
     * A quest stage solved in quiz A does not open the next stage of quiz B's quest.
     */
    public function test_quest_stage_in_one_quiz_does_not_open_another(): void {
        global $DB;

        foreach ([$this->a, $this->b] as $quiz) {
            $DB->set_field('quiz_slots', 'page', 1, ['quizid' => $quiz['quizid']]);
            $config = flow_service::get_slot_config($quiz['cmid'], 1);
            $config['group'] = ['mode' => slot_config_schema::GROUP_MODE_QUEST, 'pick' => 1,
                'strategy' => slot_config_schema::PICK_FIRST];
            $this->assertSame([], flow_service::save_slot_config($quiz['cmid'], 1, $config));
        }

        $attempta = $this->start($this->a);
        $this->assertTrue($this->answer($attempta, 1, 'frog')['firstsolve']);
        // In A, stage 2 is now on offer.
        $this->assertSame('ok', get_question_fragment::execute((int)$attempta->get_attemptid(), 2)['status']);

        // In B, stage 1 has not been solved: stage 2 stays closed.
        $attemptb = $this->start($this->b);
        try {
            get_question_fragment::execute((int)$attemptb->get_attemptid(), 2);
            $this->fail('Quiz B opened stage 2 on the strength of quiz A.');
        } catch (\moodle_exception $e) {
            $this->assertSame('err_slotnotoffered', $e->errorcode);
        }
    }

    /**
     * Writes to different scenes of one profile all survive, and the totals add up.
     *
     * Within one PHP process this proves the merge; the cross-process half - two requests at the
     * same moment - is tests/playwright/e2e/progress-race.spec.js.
     */
    public function test_writes_to_different_scenes_all_survive(): void {
        $profile = profile_service::get_or_create_for_quiz((int)$this->student->id, $this->a['quizid']);
        foreach ([[$this->a['cmid'], 1], [$this->b['cmid'], 1], [$this->a['cmid'], 2], [$this->b['cmid'], 3]] as [$cmid, $slot]) {
            profile_service::apply_progress((int)$profile->id, [
                'scoredelta' => 10,
                'progress' => profile_service::node_patch($cmid, $slot, ['state' => 'gradedright', 'solved' => 1]),
            ]);
        }
        $profile = $this->profile();
        $this->assertSame(40, (int)$profile->score);
        $this->assertSame([1 => true, 2 => true], profile_service::solved_slots($profile, $this->a['cmid']));
        $this->assertSame([1 => true, 3 => true], profile_service::solved_slots($profile, $this->b['cmid']));
    }

    /**
     * Swap the questions of two slots of a quiz, as a teacher reordering it does.
     *
     * @param int $quizid The quiz.
     * @param int $one A slot.
     * @param int $two Another slot.
     */
    private function swap_questions(int $quizid, int $one, int $two): void {
        global $DB;

        $refs = [];
        foreach ([$one, $two] as $slot) {
            $slotid = (int)$DB->get_field('quiz_slots', 'id', ['quizid' => $quizid, 'slot' => $slot]);
            $refs[$slot] = $DB->get_record(
                'question_references',
                ['itemid' => $slotid, 'component' => 'mod_quiz', 'questionarea' => 'slot'],
                '*',
                MUST_EXIST
            );
        }
        $DB->set_field('question_references', 'questionbankentryid', $refs[$two]->questionbankentryid, ['id' => $refs[$one]->id]);
        $DB->set_field('question_references', 'questionbankentryid', $refs[$one]->questionbankentryid, ['id' => $refs[$two]->id]);
        \local_stackmathgame\local\service\question_map_service::reset_request_cache();
    }

    /**
     * A slot that now holds another question does not carry the old question's solve; the solve
     * goes with its question (#22, AK03).
     *
     * Each entry remembers the question it was earned for. After a reorder, slot 1 holds a question
     * the player never answered: it is not solved, pays its reward when solved and does not open
     * what follows it - and the question that moved to slot 2 stays solved there.
     */
    public function test_a_reordered_slot_does_not_inherit_a_solve(): void {
        $config = flow_service::get_slot_config($this->a['cmid'], 1);
        $config['rewards']['score'] = 25;
        $this->assertSame([], flow_service::save_slot_config($this->a['cmid'], 1, $config));
        $first = $this->answer($this->start($this->a), 1, 'frog');
        $this->assertTrue($first['firstsolve']);
        $this->assertTrue(profile_service::is_slot_solved($this->profile(), 1, $this->a['cmid']));

        $this->swap_questions($this->a['quizid'], 1, 2);

        $this->assertFalse(
            profile_service::is_slot_solved($this->profile(), 1, $this->a['cmid']),
            'Slot 1 inherited the solve of the question that moved away.'
        );
        $this->assertSame([2 => true], profile_service::solved_slots($this->profile(), $this->a['cmid']));

        // A new attempt has the new layout; solving slot 1 there is a first solve again, and the
        // moved question's solve is not lost by writing the new one under the old key.
        $again = $this->answer($this->start($this->a), 1, 'frog');
        $this->assertTrue($again['firstsolve'], 'The new question in slot 1 was treated as already solved.');
        $this->assertSame(
            [1 => true, 2 => true],
            profile_service::solved_slots($this->profile(), $this->a['cmid']),
            'The moved question lost its solve when slot 1 was written.'
        );
    }
}
