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
use local_stackmathgame\external\get_question_fragment;
use local_stackmathgame\external\submit_answer;
use local_stackmathgame\game\quiz_configurator;
use local_stackmathgame\local\service\flow_service;
use local_stackmathgame\local\service\profile_service;
use local_stackmathgame\local\service\question_map_service;
use local_stackmathgame\local\service\slot_config_schema;

/**
 * End-to-end tests for the pageless submit path against real STACK questions (issue #5).
 *
 * These need qtype_stack, qbehaviour_stackmathgame and a working Maxima. Where any of those is
 * absent the class skips itself rather than passing quietly: a skipped STACK test is not a
 * passing STACK test, and reporting it as one is worse than reporting nothing.
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\external\submit_answer
 * @covers     \local_stackmathgame\local\service\answer_mark
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class stack_submit_test extends advanced_testcase {
    /** The model answer to the first part of the test-3 fixture ("give an example of an odd function"). */
    const CORRECT_ANSWER = 'x^3';

    /**
     * The model answers to all four parts of the test-3 fixture: only these solve the question.
     *
     * One right part of four is a quarter of the mark, not a solved scene (issue #19/#24: the
     * question engine's own mark decides, weighted over every part).
     */
    const CORRECT_ALL = ['ans1' => 'x^3', 'ans2' => 'x^4', 'ans3' => '0', 'ans4' => 'true'];

    /** Syntactically valid but even, so it is graded wrong rather than rejected as unparseable. */
    const WRONG_ANSWER = 'x^2';

    /** @var \stdClass The quiz record. */
    private \stdClass $quiz;
    /** @var int The course-module ID. */
    private int $cmid;
    /** @var \stdClass The student. */
    private \stdClass $student;

    /**
     * Build a playable STACK quiz, or skip.
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();

        // Registered before anything else, because the CAS probe below talks to Maxima and STACK
        // caches the result in the database. Any write made before this call is reported as an
        // "unexpected database modification" and fails the test - which is what happened on
        // every runner where Maxima actually works, so the check meant to make the suite honest
        // was itself breaking it.
        $this->resetAfterTest();

        foreach (['qtype_stack', 'qbehaviour_stackmathgame'] as $component) {
            if (!\core_component::get_component_directory($component)) {
                $this->markTestSkipped($component . ' is not installed in this tree.');
            }
        }

        // PHPUnit runs against its own database, so whatever a site administrator configured is
        // not present here. Without these three settings STACK has no CAS to talk to and every
        // input stays "invalid" - which looked for a long time like "this environment has no
        // Maxima" when in fact Maxima was installed and simply never wired up.
        // PHPUnit runs against its own database and dataroot, so nothing an administrator
        // configured on the site is present here. Three things are needed, and leaving any of
        // them out looks like a different problem: the CAS settings, maximalocal.mac (which
        // STACK's installer writes into $CFG->dataroot and the test dataroot never receives),
        // and a genuine connect to confirm the result.
        if (!\local_stackmathgame\tests\game_quiz_testcase::configure_cas()) {
            $this->markTestSkipped(
                'No working Maxima connection - STACK cannot grade, so these assertions would '
                    . 'test nothing. Run .github/stack-phpunit-init.php, or install maxima.'
            );
        }

        // Question creation writes into a user file area, so it needs a logged-in user; without
        // this the generator fails with "Invalid user" from deep inside the question type.
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $this->quiz = $generator->create_module('quiz', [
            'course' => $course->id,
            'preferredbehaviour' => 'stackmathgame',
            'questionsperpage' => 1,
        ]);
        $this->cmid = (int)get_coursemodule_from_instance(
            'quiz',
            $this->quiz->id,
            $course->id,
            false,
            MUST_EXIST
        )->id;

        /** @var \core_question_generator $questiongenerator */
        $questiongenerator = $generator->get_plugin_generator('core_question');
        $category = $questiongenerator->create_question_category();
        // Deterministic fixtures only. test1 randomises its integrand, so no literal answer is
        // ever correct and every "correct answer" assertion would be a coin toss.
        // The test-3 fixture has a fixed model answer and a real potential response tree, so it can actually
        // be graded. The input-rendering fixtures have no PRT at all and stay "invalid" forever,
        // and test-1 randomises its integrand, so no literal answer is ever right.
        foreach (['test3', 'test3'] as $variant) {
            $question = $questiongenerator->create_question('stack', $variant, [
                'category' => $category->id,
            ]);
            quiz_add_quiz_question($question->id, $this->quiz);
        }
        // The quiz sumgrades field stays 0 until the questions are counted, and
        // quiz_start_new_attempt
        // refuses to open an attempt on a quiz graded out of 100 whose questions total zero.
        // The old quiz_update_sumgrades() is deprecated in 4.5 and its notice fails the suite
        // under --fail-on-warning.
        \mod_quiz\quiz_settings::create($this->quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
        $this->quiz = $DB->get_record('quiz', ['id' => $this->quiz->id], '*', MUST_EXIST);

        quiz_configurator::ensure_default($this->cmid);
        question_map_service::ensure_for_cmid($this->cmid);
        // The game runs: a game that is off pays nothing and is refused (issue #21).
        $DB->set_field('local_stackmathgame', 'enabled', 1, ['cmid' => $this->cmid]);

        $this->student = $generator->create_user();
        $generator->enrol_user($this->student->id, $course->id, 'student');
        $this->setUser($this->student);
    }

    /**
     * Start an attempt on the seeded quiz.
     *
     * @return \mod_quiz\quiz_attempt The attempt.
     */
    private function start_attempt(): \mod_quiz\quiz_attempt {
        return \local_stackmathgame\tests\game_quiz_testcase::start_attempt_for((int)$this->quiz->id, (int)$this->student->id);
    }

    /**
     * Submit an answer through the web service.
     *
     * @param \mod_quiz\quiz_attempt $attemptobj The attempt.
     * @param int $slot The slot.
     * @param array $values Map of input name suffix to value, e.g. ['ans1' => self::CORRECT_ANSWER].
     * @return array The web service result.
     */
    private function submit(\mod_quiz\quiz_attempt $attemptobj, int $slot, array $values): array {
        // The endpoint requires a session key, exactly as it should for a mutation. Supplying it
        // here keeps that check under test rather than weakening it for the test's convenience.
        $_POST['sesskey'] = sesskey();

        $qa = $attemptobj->get_question_attempt($slot);
        $answers = [];
        foreach ($values as $suffix => $value) {
            $answers[] = ['name' => $qa->get_qt_field_name($suffix), 'value' => (string)$value];
        }
        $answers[] = ['name' => $qa->get_control_field_name('sequencecheck'),
            'value' => (string)$qa->get_sequence_check_count()];

        return submit_answer::execute((int)$attemptobj->get_attemptid(), $slot, $answers);
    }

    /**
     * Submit an answer the way a player does: validate, then grade.
     *
     * STACK asks the student to confirm the interpretation of their input before it is scored.
     * The first submission therefore only validates and leaves the attempt in "todo"; the second
     * one, with the same value, is the one that grades. A test that submits once asserts nothing
     * about grading at all.
     *
     * @param \mod_quiz\quiz_attempt $attemptobj The attempt.
     * @param int $slot The slot.
     * @param array $values Map of input name suffix to value.
     * @return array The result of the grading submission.
     */
    private function submit_and_grade(\mod_quiz\quiz_attempt $attemptobj, int $slot, array $values): array {
        $this->submit($attemptobj, $slot, $values);

        // The grading pass carries the validation field alongside the answer. In the browser the
        // fragment refresh puts that hidden field into the DOM and collectAnswers() picks it up
        // on its own; here it has to be stated.
        $validated = $values;
        foreach ($values as $suffix => $value) {
            $validated[$suffix . '_val'] = $value;
        }

        $fresh = \mod_quiz\quiz_attempt::create((int)$attemptobj->get_attemptid());
        return $this->submit($fresh, $slot, $validated);
    }

    /**
     * The student's score and XP as stored.
     *
     * @return int[] Score and XP.
     */
    private function totals(): array {
        global $DB;
        $profile = $DB->get_record('local_stackmathgame_profile', ['userid' => $this->student->id]);
        return $profile ? [(int)$profile->score, (int)$profile->xp] : [0, 0];
    }

    /**
     * Set the rewards on a slot's direction card.
     *
     * @param int $slot The slot.
     * @param int $score The score reward.
     * @param int $xp The XP reward.
     */
    private function set_rewards(int $slot, int $score, int $xp): void {
        $config = flow_service::get_slot_config($this->cmid, $slot);
        $config['rewards']['score'] = $score;
        $config['rewards']['xp'] = $xp;
        $this->assertSame([], flow_service::save_slot_config($this->cmid, $slot, $config));
    }

    /**
     * A correct answer is processed and pays the reward the teacher configured.
     *
     * The reward figures used to be hardcoded at 10 and 5, so the score and XP fields in the flow
     * editor changed nothing at all.
     */
    public function test_correct_answer_pays_the_configured_reward(): void {
        $this->set_rewards(1, 42, 17);
        $attemptobj = $this->start_attempt();

        $result = $this->submit_and_grade($attemptobj, 1, self::CORRECT_ALL);

        $this->assertTrue($result['processed']);
        $this->assertSame('processed', $result['status']);
        $this->assertFalse($result['requiresnativefallback']);
        // The boolean part is graded already by the validating submission, so the reward can
        // arrive in two steps; what counts is the scene's total, exactly once.
        $this->assertSame([42, 17], $this->totals());
        $this->assertTrue($result['cannext']);
        $this->assertSame('gradedright', $result['outcome'], 'A correct answer must branch as gradedright.');
    }

    /**
     * A wrong answer is processed but pays nothing and offers no way forward.
     */
    public function test_wrong_answer_pays_nothing(): void {
        $this->set_rewards(1, 42, 17);
        $attemptobj = $this->start_attempt();

        $result = $this->submit_and_grade($attemptobj, 1, ['ans1' => self::WRONG_ANSWER]);

        $this->assertTrue($result['processed']);
        $this->assertSame(0, $result['scoredelta']);
        $this->assertSame(0, $result['xpdelta']);
        $this->assertFalse($result['cannext']);
        $this->assertSame('gradedwrong', $result['outcome'], 'A wrong answer must branch as gradedwrong.');
        $this->assertSame('stay', $result['navigation']['action']);
    }

    /**
     * Answering the same question correctly twice pays once.
     *
     * The sequential half of the at-most-once guarantee. The parallel half cannot be shown from a
     * single PHP process - it reads and writes the profile in one database session and always
     * sees its own earlier write - and lives in tests/load/stackmathgame-capacity-race.js.
     */
    public function test_resubmitting_a_solved_question_pays_nothing(): void {
        $this->set_rewards(1, 42, 17);
        $attemptobj = $this->start_attempt();

        $first = $this->submit_and_grade($attemptobj, 1, self::CORRECT_ALL);
        $this->assertTrue($first['cannext']);
        $this->assertSame([42, 17], $this->totals());

        $attemptobj = \mod_quiz\quiz_attempt::create((int)$attemptobj->get_attemptid());
        $second = $this->submit_and_grade($attemptobj, 1, self::CORRECT_ALL);

        $this->assertSame(0, $second['scoredelta'], 'A solved scene paid out twice.');
        $this->assertSame(0, $second['xpdelta'], 'A solved scene paid XP twice.');

        $profile = profile_service::get_or_create_for_quiz((int)$this->student->id, (int)$this->quiz->id);
        $this->assertSame(42, (int)$profile->score);
        $this->assertSame(17, (int)$profile->xp);
    }

    /**
     * A wrong answer followed by a correct one pays the full reward.
     *
     * Retrying is the point of a scene, so it must not be penalised into paying nothing.
     */
    public function test_retry_after_a_wrong_answer_still_pays(): void {
        $this->set_rewards(1, 30, 12);
        $attemptobj = $this->start_attempt();

        $this->submit_and_grade($attemptobj, 1, ['ans1' => self::WRONG_ANSWER]);
        $attemptobj = \mod_quiz\quiz_attempt::create((int)$attemptobj->get_attemptid());
        $result = $this->submit_and_grade($attemptobj, 1, self::CORRECT_ALL);

        $this->assertSame([30, 12], $this->totals());
        $this->assertTrue($result['cannext']);
    }

    /**
     * The state is serialised without calling a method a state may not implement.
     *
     * question_state_todo has no get_name(), which is the defect issue #5 names explicitly.
     */
    public function test_state_is_reported_for_every_stage(): void {
        $attemptobj = $this->start_attempt();

        // Under adaptivemultipart the state stays "todo" for as long as the attempt is open -
        // the mark moves, not the name. What this guards is the original defect: serialising
        // the state threw for question_state_todo, which has no get_name().
        $before = (string)$attemptobj->get_question_attempt(1)->get_state();
        $this->assertNotSame('', $before);

        $result = $this->submit_and_grade($attemptobj, 1, self::CORRECT_ALL);
        $this->assertNotSame('', $result['state']);
        $this->assertTrue($result['processed']);
        $this->assertTrue($result['cannext'], 'A correct answer did not register as solved.');
    }

    /**
     * The input names of the question are reported back, so the client can rebind them.
     */
    public function test_input_names_are_reported(): void {
        $attemptobj = $this->start_attempt();

        $result = $this->submit_and_grade($attemptobj, 1, self::CORRECT_ALL);

        // The question's own inputs - this one has several - and nothing that is not an input.
        $this->assertContains('ans1', $result['inputnames']);
        $this->assertNotContains('step_lang', $result['inputnames']);
    }

    /**
     * Another user's attempt cannot be submitted into.
     *
     * The capability says the user may play in this activity; it does not say the attempt is
     * theirs. Without the owner check the reward would land in the other player's profile.
     */
    public function test_foreign_attempt_is_refused(): void {
        $attemptobj = $this->start_attempt();

        $intruder = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user(
            $intruder->id,
            (int)$this->quiz->course,
            'student'
        );
        $this->setUser($intruder);

        $this->expectException(\moodle_exception::class);
        $this->submit($attemptobj, 1, self::CORRECT_ALL);
    }

    /**
     * A slot the attempt does not contain is refused rather than failing deeper in the engine.
     */
    public function test_unknown_slot_is_refused(): void {
        $attemptobj = $this->start_attempt();

        $this->expectException(\moodle_exception::class);
        submit_answer::execute((int)$attemptobj->get_attemptid(), 99, []);
    }

    /**
     * Solving the last slot finishes the run rather than pointing nowhere.
     */
    public function test_last_slot_finishes_the_run(): void {
        $attemptobj = $this->start_attempt();
        $lastslot = max($attemptobj->get_slots());

        $config = flow_service::get_slot_config($this->cmid, $lastslot);
        $config['branching'][slot_config_schema::OUTCOME_GRADEDRIGHT] =
            ['mode' => slot_config_schema::BRANCH_MODE_END];
        flow_service::save_slot_config($this->cmid, $lastslot, $config);

        $result = $this->submit_and_grade($attemptobj, $lastslot, self::CORRECT_ALL);

        $this->assertContains($result['navigation']['action'], ['finish', 'stay']);
    }
    /**
     * firstsolve fires once and only once.
     *
     * cannext stays true for every later correct answer to a solved scene, which is right for
     * navigation and wrong for a reward. The RPG HUD used cannext and grew its mana bar on every
     * resubmission, while the server correctly granted no score at all.
     */
    public function test_firstsolve_fires_only_once(): void {
        $this->set_rewards(1, 42, 17);
        $attemptobj = $this->start_attempt();

        $first = $this->submit_and_grade($attemptobj, 1, self::CORRECT_ALL);
        $this->assertTrue($first['firstsolve'], 'The solving submission did not report firstsolve.');
        $this->assertTrue($first['cannext']);

        $attemptobj = \mod_quiz\quiz_attempt::create((int)$attemptobj->get_attemptid());
        $second = $this->submit_and_grade($attemptobj, 1, self::CORRECT_ALL);

        $this->assertFalse($second['firstsolve'], 'A repeat submission reported firstsolve again.');
        $this->assertTrue($second['cannext'], 'Navigation must stay available on a solved scene.');
        $this->assertSame(0, $second['scoredelta']);
    }

    /**
     * A wrong answer never reports a first solve.
     */
    public function test_wrong_answer_is_not_a_first_solve(): void {
        $attemptobj = $this->start_attempt();

        $result = $this->submit_and_grade($attemptobj, 1, ['ans1' => self::WRONG_ANSWER]);

        $this->assertFalse($result['firstsolve']);
    }
    /**
     * The event log of a graded STACK answer holds the answer and no session key (re-audit N01).
     *
     * Checked on the payload actually written, with an artificial key the browser might send
     * among the answers next to the real one the request is authorised with.
     */
    public function test_the_logged_payload_holds_no_session_key(): void {
        global $DB;

        $attemptobj = $this->start_attempt();
        $_POST['sesskey'] = sesskey();
        $qa = $attemptobj->get_question_attempt(1);
        $answers = [
            ['name' => $qa->get_qt_field_name('ans1'), 'value' => self::CORRECT_ANSWER],
            ['name' => $qa->get_control_field_name('sequencecheck'), 'value' => (string)$qa->get_sequence_check_count()],
            ['name' => 'sesskey', 'value' => 'Qx9SentKey'],
            ['name' => 'sesskey', 'value' => sesskey()],
            ['name' => 'slots', 'value' => '1'],
        ];
        submit_answer::execute((int)$attemptobj->get_attemptid(), 1, $answers);

        $json = implode("\n", $DB->get_fieldset_select(
            'local_stackmathgame_eventlog',
            'payloadjson',
            'eventtype = ?',
            ['answer_submitted']
        ));
        $this->assertNotSame('', $json);
        $this->assertStringNotContainsString(sesskey(), $json);
        $this->assertStringNotContainsString('Qx9SentKey', $json);
        $payload = json_decode($json, true);
        $this->assertSame(self::CORRECT_ANSWER, $payload['answers']['ans1']);
        $this->assertArrayNotHasKey('slots', $payload['answers']);
    }

    /**
     * The fragment of an owned attempt renders, and names its inputs.
     *
     * The success case of the endpoint, which no test called: it threw on every request, and the
     * engine quietly fell back to refetching the whole page after each check, so the fault never
     * showed. Checked after an answer, when the question has input data to report.
     *
     * @covers \local_stackmathgame\external\get_question_fragment
     */
    public function test_fragment_of_an_owned_attempt_renders_and_names_its_inputs(): void {
        $attemptobj = $this->start_attempt();
        $this->submit_and_grade($attemptobj, 1, self::CORRECT_ALL);

        $fragment = get_question_fragment::execute((int)$attemptobj->get_attemptid(), 1);

        $this->assertSame('ok', $fragment['status']);
        $this->assertNotSame('', $fragment['questionhtml']);
        $this->assertContains('ans1', $fragment['inputnames']);
        // STACK's language stamp is stored with every answer, but nobody types it.
        $this->assertNotContains('step_lang', $fragment['inputnames']);
    }

    /**
     * One right part of a four-part question is partial credit: not solved, no full reward.
     *
     * The mark of the last graded tree alone used to count as the question's mark, so this
     * paid the full reward and opened the next scene.
     */
    public function test_one_right_part_of_four_is_not_a_solve(): void {
        global $DB;

        $this->set_rewards(1, 40, 20);
        $attemptobj = $this->start_attempt();

        $result = $this->submit_and_grade($attemptobj, 1, ['ans1' => self::CORRECT_ANSWER]);

        $this->assertTrue($result['processed']);
        $this->assertFalse($result['cannext'], 'A quarter of the question opened the next scene.');
        $this->assertFalse($result['firstsolve']);
        $factor = \local_stackmathgame\local\service\profile_service::PARTIAL_FACTOR;
        $profile = $DB->get_record('local_stackmathgame_profile', ['userid' => $this->student->id], '*', MUST_EXIST);
        $this->assertSame((int)floor(40 * $factor), (int)$profile->score);
        $this->assertSame((int)floor(20 * $factor), (int)$profile->xp);

        // Completing the remaining parts solves it and pays the rest: the whole reward, once.
        $fresh = \mod_quiz\quiz_attempt::create((int)$attemptobj->get_attemptid());
        $done = $this->submit_and_grade($fresh, 1, self::CORRECT_ALL);
        $this->assertTrue($done['cannext']);
        $this->assertTrue($done['firstsolve']);
        $profile = $DB->get_record('local_stackmathgame_profile', ['userid' => $this->student->id], '*', MUST_EXIST);
        $this->assertSame(40, (int)$profile->score, 'The scene paid more or less than its reward in total.');
        $this->assertSame(20, (int)$profile->xp);
    }
}
