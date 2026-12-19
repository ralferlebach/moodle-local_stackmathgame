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

namespace local_stackmathgame\tests;

use advanced_testcase;
use local_stackmathgame\game\quiz_configurator;
use local_stackmathgame\game\theme_manager;
use local_stackmathgame\local\service\question_map_service;

/**
 * Base class for tests that need a game-enabled quiz.
 *
 * It lives in classes/tests/ so the component autoloader finds it: Moodle's test class loader
 * only picks up files named *_test.php, and a trait in tests/fixtures/ would need an include -
 * which at the top of a test file counts as a change in global state, and inside setUp() runs too
 * late for PHP to resolve. classes/tests/ is where Moodle core puts shared test bases.
 *
 * The fixture is shared rather than copied into each test class, because copies drift: one copy
 * gains a field and the others keep passing for a slightly different setup than the one they
 * describe.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class game_quiz_testcase extends advanced_testcase {
    /** @var int The course-module ID of the seeded quiz. */
    protected int $fixturecmid = 0;

    /** @var int The instance ID of the seeded quiz. */
    protected int $fixturequizid = 0;

    /** @var \stdClass The course the quiz lives in. */
    protected \stdClass $fixturecourse;

    /** @var bool Whether create_game_quiz() appends the STACK question that makes the game playable. */
    protected bool $fixturestack = true;

    /** @var int The slot of that STACK question, or 0. */
    protected int $fixturestackslot = 0;

    /**
     * The fixtures' shortanswer questions stand in for STACK in page groups, too (issue #9): the
     * group logic under test does not depend on the type, and STACK answers would need the CAS.
     * Tests of the type rule itself clear it again.
     */
    protected function setUp(): void {
        parent::setUp();
        \local_stackmathgame\local\service\page_group_resolver::$testgroupqtypes = ['shortanswer'];
    }

    /**
     * Back to the production rule.
     */
    protected function tearDown(): void {
        \local_stackmathgame\local\service\page_group_resolver::$testgroupqtypes = [];
        parent::tearDown();
    }

    /**
     * Start an attempt of the fixture quiz as a user, with immediate feedback.
     *
     * @param \stdClass $user The user.
     * @param int $number The attempt number.
     * @return \mod_quiz\quiz_attempt The attempt.
     */
    protected function start_attempt_as(\stdClass $user, int $number = 1): \mod_quiz\quiz_attempt {
        $this->setUser($user);
        $quizobj = \mod_quiz\quiz_settings::create($this->fixturequizid, (int)$user->id);
        $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
        $quba->set_preferred_behaviour('immediatefeedback');
        $attempt = quiz_create_attempt($quizobj, $number, false, time(), false, (int)$user->id);
        quiz_start_new_attempt($quizobj, $quba, $attempt, $number, time());
        quiz_attempt_save_started($quizobj, $quba, $attempt);
        return \mod_quiz\quiz_attempt::create($attempt->id);
    }

    /**
     * Answer a shortanswer slot correctly ("frog", the generator's answer) through the production
     * submit endpoint, as a user.
     *
     * @param \stdClass $user The user.
     * @param \mod_quiz\quiz_attempt $attemptobj The attempt.
     * @param int $slot The slot, in the attempt's own layout.
     * @return array The submit result.
     */
    protected function solve_slot(\stdClass $user, \mod_quiz\quiz_attempt $attemptobj, int $slot): array {
        return $this->answer_slot($user, $attemptobj, $slot, 'frog');
    }

    /**
     * The quiz's slot => question bank entry.
     *
     * @return array Slot => qbe.
     */
    protected function layout(): array {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT qs.slot, qr.questionbankentryid
               FROM {quiz_slots} qs
               JOIN {question_references} qr ON qr.itemid = qs.id AND qr.component = 'mod_quiz' AND qr.questionarea = 'slot'
              WHERE qs.quizid = :quizid",
            ['quizid' => $this->fixturequizid]
        );
        $layout = [];
        foreach ($rows as $row) {
            $layout[(int)$row->slot] = (int)$row->questionbankentryid;
        }
        return $layout;
    }

    /**
     * Swap the questions of two slots, as a reorder leaves them.
     *
     * @param int $a A slot.
     * @param int $b Another slot.
     */
    protected function swap(int $a, int $b): void {
        global $DB;
        $ida = $DB->get_field('quiz_slots', 'id', ['quizid' => $this->fixturequizid, 'slot' => $a]);
        $idb = $DB->get_field('quiz_slots', 'id', ['quizid' => $this->fixturequizid, 'slot' => $b]);
        $DB->set_field('quiz_slots', 'slot', -1, ['id' => $ida]);
        $DB->set_field('quiz_slots', 'slot', $a, ['id' => $idb]);
        $DB->set_field('quiz_slots', 'slot', $b, ['id' => $ida]);
        $this->new_request();
    }

    /**
     * Forget the request-scoped map views and the quiz structure, as a new request would.
     */
    protected function new_request(): void {
        foreach (['mapview', 'mapentries', 'mapsync'] as $area) {
            \cache::make_from_params(\cache_store::MODE_REQUEST, 'local_stackmathgame', $area)->purge();
        }
        \cache_helper::purge_all();
    }

    /**
     * Answer a shortanswer slot through the production submit path.
     *
     * The generator's shortanswer question takes "frog" as right, "toad" for 80 % and anything
     * else as wrong.
     *
     * @param \stdClass $user The player.
     * @param \mod_quiz\quiz_attempt $attemptobj The attempt (re-read for the current sequence).
     * @param int $slot The slot.
     * @param string $answer The answer.
     * @return array submit_answer's result.
     */
    protected function answer_slot(\stdClass $user, \mod_quiz\quiz_attempt $attemptobj, int $slot, string $answer): array {
        $this->setUser($user);
        $_POST['sesskey'] = sesskey();
        $attemptobj = \mod_quiz\quiz_attempt::create((int)$attemptobj->get_attemptid());
        $qa = $attemptobj->get_question_attempt($slot);
        return \local_stackmathgame\external\submit_answer::execute((int)$attemptobj->get_attemptid(), $slot, [
            ['name' => $qa->get_qt_field_name('answer'), 'value' => $answer],
            ['name' => $qa->get_control_field_name('sequencecheck'), 'value' => (string)$qa->get_sequence_check_count()],
        ]);
    }

    /**
     * Add shortanswer questions to a quiz, one per page.
     *
     * Progress counts only for questions a quiz really has (issue #22: no ghost scenes), so a
     * fixture quiz that should carry progress needs questions.
     *
     * @param \stdClass $quiz The quiz record (as create_module() returns it).
     * @param int $count How many.
     * @return int[] The question IDs, in slot order.
     */
    protected function add_quiz_questions(\stdClass $quiz, int $count): array {
        /** @var \core_question_generator $questiongenerator */
        $questiongenerator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $questiongenerator->create_question_category();
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $id = (int)$questiongenerator->create_question('shortanswer', null, ['category' => $category->id])->id;
            quiz_add_quiz_question($id, $quiz);
            $ids[] = $id;
        }
        \mod_quiz\quiz_settings::create($quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
        return $ids;
    }

    /**
     * Create a course, a game-enabled quiz with $slots questions, and map it.
     *
     * @param int $slots How many questions to add.
     * @param bool $enable Whether to switch the game on.
     * @return void
     */
    protected function create_game_quiz(int $slots = 3, bool $enable = true): void {
        global $DB;

        $generator = $this->getDataGenerator();
        $this->fixturecourse = $generator->create_course();
        $quiz = $generator->create_module('quiz', [
            'course' => $this->fixturecourse->id,
            // Any other behaviour leaves the game inactive, so a fixture using one would exercise
            // the refusal path rather than the game.
            'preferredbehaviour' => 'stackmathgame',
            // One question per page: the branch resolver navigates between pages.
            'questionsperpage' => 1,
        ]);

        /** @var \core_question_generator $questiongenerator */
        $questiongenerator = $generator->get_plugin_generator('core_question');
        $category = $questiongenerator->create_question_category();
        for ($i = 0; $i < $slots; $i++) {
            quiz_add_quiz_question(
                $questiongenerator->create_question('shortanswer', null, ['category' => $category->id])->id,
                $quiz
            );
        }
        // One STACK question as well, on a page of its own after the others: a game quiz without
        // any is not playable (prerequisite_checker), and the server refuses to store or pay for
        // a game that cannot run (issue #21). The shortanswer questions keep these tests free of
        // the CAS - this question is only rendered or answered by the tests that ask for it.
        if ($this->fixturestack) {
            if (!self::configure_cas()) {
                $this->markTestSkipped('No working Maxima connection: the fixture\'s STACK question cannot be '
                    . 'instantiated. Run .github/stack-phpunit-init.php, or install maxima.');
            }
            $stack = $questiongenerator->create_question('stack', 'test3', ['category' => $category->id]);
            quiz_add_quiz_question($stack->id, $quiz, 0);
            $this->fixturestackslot = $slots + 1;
        }

        // Counted, so an attempt can start: a quiz graded out of 100 whose questions total zero
        // refuses to open one.
        \mod_quiz\quiz_settings::create($quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();

        $this->fixturequizid = (int)$quiz->id;
        $this->fixturecmid = (int)get_coursemodule_from_instance(
            'quiz',
            $quiz->id,
            $this->fixturecourse->id,
            false,
            MUST_EXIST
        )->id;

        theme_manager::seed_default_theme();
        $config = quiz_configurator::ensure_default($this->fixturecmid);
        if ($enable) {
            $config->enabled = 1;
            $DB->update_record('local_stackmathgame', $config);
        }
        question_map_service::ensure_for_cmid($this->fixturecmid);
    }

    /**
     * Start attempt 1 of a quiz for a user, with the quiz's own behaviour.
     *
     * @param int $quizid The quiz.
     * @param int $userid The user.
     * @return \mod_quiz\quiz_attempt The attempt.
     */
    public static function start_attempt_for(int $quizid, int $userid): \mod_quiz\quiz_attempt {
        $quizobj = \mod_quiz\quiz_settings::create($quizid, $userid);
        $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
        $quba->set_preferred_behaviour($quizobj->get_quiz()->preferredbehaviour);
        $attempt = quiz_create_attempt($quizobj, 1, false, time(), false, $userid);
        quiz_start_new_attempt($quizobj, $quba, $attempt, 1, time());
        quiz_attempt_save_started($quizobj, $quba, $attempt);
        return \mod_quiz\quiz_attempt::create($attempt->id);
    }

    /**
     * Point STACK at the local Maxima and confirm a genuine connection.
     *
     * The test dataroot never receives the maximalocal.mac STACK's installer writes, so it is
     * created here. STACK keeps its settings in a static copy from the first CAS use in the
     * process; that copy is dropped, or a test running after one that used other settings
     * would keep talking to the CAS with those.
     *
     * @return bool True when STACK can reach Maxima.
     */
    public static function configure_cas(): bool {
        global $CFG;

        if (!\core_component::get_component_directory('qtype_stack')) {
            return false;
        }
        $maxima = trim((string)shell_exec('command -v maxima'));
        if ($maxima === '') {
            return false;
        }
        require_once($CFG->dirroot . '/question/type/stack/stack/cas/installhelper.class.php');
        require_once($CFG->dirroot . '/question/type/stack/stack/cas/connectorhelper.class.php');

        set_config('platform', 'linux', 'qtype_stack');
        set_config('maximacommand', $maxima, 'qtype_stack');
        set_config('maximaversion', 'default', 'qtype_stack');
        set_config('casresultscache', 'db', 'qtype_stack');
        set_config('casdebugging', '0', 'qtype_stack');
        // The first call compiles STACK's library and is by far the slowest.
        set_config('castimeout', '300', 'qtype_stack');
        set_config('maximalibraries', '', 'qtype_stack');
        $cached = new \ReflectionProperty(\stack_connection_helper::class, 'config');
        $cached->setAccessible(true);
        $cached->setValue(null, null);

        try {
            \stack_cas_configuration::create_maximalocal();
            [, , $ok] = \stack_connection_helper::stackmaxima_genuine_connect();
            return (bool)$ok;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Create a student enrolled in the fixture course and log them in.
     *
     * @return \stdClass The student.
     */
    protected function create_enrolled_student(): \stdClass {
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $this->fixturecourse->id, 'student');
        $this->setUser($student);
        return $student;
    }
    /**
     * Turn a fixed slot of the fixture quiz into a random slot drawing from one category.
     *
     * @param int $slot The slot.
     * @param int $categoryid The pool's question category.
     * @return int The question set reference id.
     */
    protected function make_slot_random(int $slot, int $categoryid): int {
        global $DB;
        $slotid = $DB->get_field('quiz_slots', 'id', ['quizid' => $this->fixturequizid, 'slot' => $slot]);
        $reference = $DB->get_record(
            'question_references',
            ['itemid' => $slotid, 'component' => 'mod_quiz', 'questionarea' => 'slot']
        );
        $DB->delete_records('question_references', ['id' => $reference->id]);
        $setrefid = $DB->insert_record('question_set_references', (object)[
            'usingcontextid' => $reference->usingcontextid,
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
            'itemid' => $slotid,
            'questionscontextid' => \context_course::instance((int)$this->fixturecourse->id)->id,
            'filtercondition' => '{}',
        ]);
        $this->set_random_pool($setrefid, $categoryid);
        return $setrefid;
    }

    /**
     * Point a random slot's pool at another category.
     *
     * @param int $setrefid The question set reference id.
     * @param int $categoryid The pool's question category.
     * @return void
     */
    protected function set_random_pool(int $setrefid, int $categoryid): void {
        global $DB;
        $DB->set_field('question_set_references', 'filtercondition', json_encode(['filter' => ['category' => [
            'jointype' => 1, 'values' => [$categoryid], 'filteroptions' => ['includesubcategories' => false],
        ]]]), ['id' => $setrefid]);
        \local_stackmathgame\local\service\question_map_service::reset_request_cache($this->fixturecmid);
        $this->new_request();
    }
}
