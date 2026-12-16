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

use local_stackmathgame\local\service\profile_service;
use local_stackmathgame\tests\game_quiz_testcase;

/**
 * Which question a scene belongs to is proven, not guessed (issue #22, AK01-AK04; L22a, L22c).
 *
 * Old entries carry no question identity. The 2026121600 upgrade step decides it from the player's
 * own attempts; where they prove nothing the entry is kept apart, not counted. The policy for the
 * remaining identity cases - a new version of a question, a slot made random, a question used twice -
 * is tested on real attempts and the production submit path.
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\local\service\profile_service
 * @covers     \local_stackmathgame\local\service\question_map_service
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class scene_attribution_test extends game_quiz_testcase {
    /** @var \stdClass The student. */
    private \stdClass $student;

    /** @var int The attempt number used last. */
    private int $number = 0;

    /**
     * A game quiz with three shortanswer questions (and the fixture's STACK question in slot 4).
     */
    protected function setUp(): void {
        global $CFG;
        require_once($CFG->dirroot . '/local/stackmathgame/db/upgradelib.php');
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->create_game_quiz(3);
        $this->student = $this->create_enrolled_student();
    }

    /**
     * Clean up the request superglobals.
     */
    protected function tearDown(): void {
        unset($_POST['sesskey']);
        parent::tearDown();
    }

    /**
     * The student's profile, fresh from the database.
     *
     * @return \stdClass The profile.
     */
    private function profile(): \stdClass {
        return profile_service::get_or_create_for_quiz((int)$this->student->id, $this->fixturequizid);
    }

    /**
     * The stored entries of the fixture quiz and the unattributed ones.
     *
     * @return array [slots, unattributed, migrations]
     */
    private function stored(): array {
        global $DB;
        $progress = json_decode((string)$DB->get_field(
            'local_stackmathgame_profile',
            'progressjson',
            ['id' => $this->profile()->id]
        ), true);
        return [
            profile_service::node_slots($progress, $this->fixturecmid),
            (array)($progress['unattributed'][(string)$this->fixturecmid] ?? []),
            (array)($progress['migrations'] ?? []),
        ];
    }

    /**
     * Turn stored entries into the shape written before the question was recorded.
     *
     * @param int[] $keys Storage keys.
     */
    private function make_legacy(array $keys): void {
        global $DB;
        $profile = $this->profile();
        $progress = json_decode((string)$profile->progressjson, true);
        foreach ($keys as $key) {
            unset($progress['activities'][(string)$this->fixturecmid]['slots'][(string)$key]['qbe']);
            $progress['activities'][(string)$this->fixturecmid]['slots'][(string)$key]['lastsubmitted'] = time() - 3600;
        }
        $DB->set_field('local_stackmathgame_profile', 'progressjson', json_encode($progress), ['id' => $profile->id]);
    }

    /**
     * Put another question into a slot, as replacing it in the quiz editor does.
     *
     * @param int $slot The slot.
     * @return int The new question's bank entry.
     */
    private function replace(int $slot): int {
        global $DB;
        /** @var \core_question_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $question = $generator->create_question('shortanswer', null, ['category' => $generator->create_question_category()->id]);
        $qbe = (int)$DB->get_field('question_versions', 'questionbankentryid', ['questionid' => $question->id]);
        $slotid = $DB->get_field('quiz_slots', 'id', ['quizid' => $this->fixturequizid, 'slot' => $slot]);
        $DB->set_field('question_references', 'questionbankentryid', $qbe, [
            'component' => 'mod_quiz', 'questionarea' => 'slot', 'itemid' => $slotid,
        ]);
        $this->new_request();
        return $qbe;
    }

    /**
     * Run both identity steps as an upgrade from 2026090258 would.
     *
     * @return array The 2026121600 step's report.
     */
    private function upgrade(): array {
        local_stackmathgame_upgrade_backfill_scene_qbe();
        return local_stackmathgame_upgrade_attribute_scene_qbe();
    }

    /**
     * One attempt held one question in the slot: that question is proven.
     */
    public function test_an_entry_proven_by_the_attempt_gets_its_question(): void {
        $layout = $this->layout();
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 2);
        $this->make_legacy([2]);
        $this->assertSame([], profile_service::solved_slots($this->profile(), $this->fixturecmid), 'Counted without identity.');

        $report = $this->upgrade();
        $this->assertSame(1, $report['confirmed'], json_encode($report));
        [$slots] = $this->stored();
        $this->assertSame($layout[2], (int)$slots[2]['qbe']);
        $this->assertSame([2 => true], profile_service::solved_slots($this->profile(), $this->fixturecmid));
        $this->assertSame(
            ['attributed' => 0, 'confirmed' => 0, 'corrected' => 0, 'unattributed' => 0, 'profiles' => 0],
            local_stackmathgame_upgrade_attribute_scene_qbe(),
            'A second run changed something.'
        );
    }

    /**
     * Question A was solved, then replaced by B before the upgrade: the guess (B) is corrected to A,
     * and A, no longer in the quiz, does not count. B is not solved.
     */
    public function test_a_replaced_question_is_not_credited_to_its_successor(): void {
        $layout = $this->layout();
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 2);
        $xp = (int)$this->profile()->xp;
        $this->make_legacy([2]);
        $b = $this->replace(2);

        $report = $this->upgrade();
        $this->assertSame(1, $report['corrected'], json_encode($report));
        [$slots, , $migrations] = $this->stored();
        $this->assertSame($layout[2], (int)$slots[2]['qbe'], 'The entry is not the question that was solved.');
        $line = end($migrations);
        $this->assertSame(['from' => $b, 'to' => $layout[2]], $line['corrected'][$this->fixturecmid . ':2']);
        $this->assertSame([], profile_service::solved_slots($this->profile(), $this->fixturecmid), 'B counts as solved.');
        $this->assertSame($xp, (int)$this->profile()->xp, 'XP changed.');
    }

    /**
     * A was solved in slot 2 and moved to slot 3 before the upgrade: its progress follows it.
     */
    public function test_a_reordered_question_keeps_its_progress_through_the_upgrade(): void {
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 2);
        $this->make_legacy([2]);
        $this->swap(2, 3);

        $report = $this->upgrade();
        $this->assertSame(1, $report['corrected'], json_encode($report));
        $this->assertSame([3 => true], profile_service::solved_slots($this->profile(), $this->fixturecmid));
    }

    /**
     * Two attempts held two different questions in the slot and both were answered right: the entry
     * cannot be told apart. It is kept apart, uncounted, with all its data; nothing is lost.
     */
    public function test_an_ambiguous_entry_is_kept_apart(): void {
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 2);
        $this->replace(2);
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 2);
        $score = (int)$this->profile()->score;
        $this->make_legacy([2]);

        $report = $this->upgrade();
        $this->assertSame(1, $report['unattributed'], json_encode($report));
        [$slots, $apart] = $this->stored();
        $this->assertArrayNotHasKey(2, $slots);
        $this->assertSame('ambiguous', $apart[2]['reason']);
        $this->assertSame(1, (int)$apart[2]['solved'], 'The kept entry lost its data.');
        $this->assertArrayHasKey('guessedqbe', $apart[2], 'The guess is not kept for tracing.');
        $this->assertSame([], profile_service::solved_slots($this->profile(), $this->fixturecmid));
        $this->assertSame($score, (int)$this->profile()->score);
        $this->assertSame(0, local_stackmathgame_upgrade_attribute_scene_qbe()['profiles'], 'Not idempotent.');
    }

    /**
     * Without any attempt there is no evidence: the entry is kept apart.
     */
    public function test_an_entry_without_attempts_is_kept_apart(): void {
        global $DB;
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 1);
        $this->make_legacy([1]);
        $DB->delete_records('quiz_attempts', ['quiz' => $this->fixturequizid, 'userid' => $this->student->id]);

        $report = $this->upgrade();
        $this->assertSame(1, $report['unattributed'], json_encode($report));
        [$slots, $apart] = $this->stored();
        $this->assertArrayNotHasKey(1, $slots);
        $this->assertSame('noattempt', $apart[1]['reason']);
        $this->assertSame([], profile_service::solved_slots($this->profile(), $this->fixturecmid));
    }

    /**
     * A course reset clears the activity's unattributed entries along with its scenes.
     */
    public function test_a_reset_clears_unattributed_entries_too(): void {
        global $DB;
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 1);
        $this->make_legacy([1]);
        $DB->delete_records('quiz_attempts', ['quiz' => $this->fixturequizid, 'userid' => $this->student->id]);
        $this->upgrade();
        $this->assertNotEmpty($this->stored()[1]);
        \local_stackmathgame\local\service\lifecycle::reset_course((int)$this->fixturecourse->id);
        [$slots, $apart] = $this->stored();
        $this->assertSame([], $slots);
        $this->assertSame([], $apart);
    }

    /**
     * An entry written by a submission after the 2026121500 step carries a proven question and is
     * left alone.
     */
    public function test_an_entry_written_since_the_guess_is_left_alone(): void {
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 1);
        local_stackmathgame_upgrade_backfill_scene_qbe();
        $report = local_stackmathgame_upgrade_attribute_scene_qbe();
        $this->assertSame(0, $report['profiles'], json_encode($report));
        $this->assertSame([1 => true], profile_service::solved_slots($this->profile(), $this->fixturecmid));
    }

    /**
     * A new version of a question is the same scene: solved stays solved and pays nothing again.
     */
    public function test_a_new_version_of_the_question_is_the_same_scene(): void {
        global $DB;
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 1);
        $xp = (int)$this->profile()->xp;

        /** @var \core_question_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $slotid = $DB->get_field('quiz_slots', 'id', ['quizid' => $this->fixturequizid, 'slot' => 1]);
        $qbe = (int)$DB->get_field('question_references', 'questionbankentryid', ['itemid' => $slotid, 'component' => 'mod_quiz']);
        $old = $DB->get_field_sql(
            'SELECT questionid FROM {question_versions} WHERE questionbankentryid = ? ORDER BY version DESC',
            [$qbe],
            IGNORE_MULTIPLE
        );
        $generator->update_question(\question_bank::load_question_data((int)$old), null, ['name' => 'Version 2']);
        $this->new_request();

        $attempt = $this->start_attempt_as($this->student, ++$this->number);
        $this->assertNotEquals((int)$old, (int)$attempt->get_question_attempt(1)->get_question_id(), 'No new version drawn.');
        $this->assertSame([1 => true], profile_service::solved_slots($this->profile(), $this->fixturecmid));
        $again = $this->solve_slot($this->student, $attempt, 1);
        $this->assertFalse($again['firstsolve']);
        $this->assertSame($xp, (int)$this->profile()->xp);
    }

    /**
     * A slot made random counts an attempt's answer only for a question from its pool.
     */
    public function test_a_slot_made_random_counts_only_draws_from_its_pool(): void {
        global $DB;
        $attempt = $this->start_attempt_as($this->student, ++$this->number);
        $held = (int)$DB->get_field('question_versions', 'questionbankentryid', [
            'questionid' => $attempt->get_question_attempt(1)->get_question_id(),
        ]);
        $heldcategory = (int)$DB->get_field('question_bank_entries', 'questioncategoryid', ['id' => $held]);

        /** @var \core_question_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $other = $generator->create_question_category();
        $slotid = $DB->get_field('quiz_slots', 'id', ['quizid' => $this->fixturequizid, 'slot' => 1]);
        $reference = $DB->get_record(
            'question_references',
            ['itemid' => $slotid, 'component' => 'mod_quiz', 'questionarea' => 'slot']
        );
        $DB->delete_records('question_references', ['id' => $reference->id]);
        $setref = (object)[
            'usingcontextid' => $reference->usingcontextid,
            'component' => 'mod_quiz',
            'questionarea' => 'slot',
            'itemid' => $slotid,
            'questionscontextid' => \context_course::instance((int)$this->fixturecourse->id)->id,
            'filtercondition' => json_encode(['filter' => ['category' => [
                'jointype' => 1, 'values' => [(int)$other->id], 'filteroptions' => ['includesubcategories' => false],
            ]]]),
        ];
        $setref->id = $DB->insert_record('question_set_references', $setref);
        $this->new_request();

        // The old attempt's fixed question is not in the pool: nothing is written for it.
        $outside = $this->solve_slot($this->student, $attempt, 1);
        $this->assertTrue($outside['cannext'], 'The answer itself still counts for the attempt.');
        $this->assertFalse($outside['firstsolve']);
        $this->assertSame([], profile_service::solved_slots($this->profile(), $this->fixturecmid));

        // The pool now holds the question's category: it is a draw of this slot.
        $DB->set_field('question_set_references', 'filtercondition', json_encode(['filter' => ['category' => [
            'jointype' => 1, 'values' => [$heldcategory], 'filteroptions' => ['includesubcategories' => false],
        ]]]), ['id' => $setref->id]);
        $this->new_request();
        $this->assertTrue(\local_stackmathgame\local\service\question_map_service::random_slot_draws(
            $this->fixturecmid,
            1,
            $held
        ));
        $this->assertFalse(\local_stackmathgame\local\service\question_map_service::random_slot_draws(
            $this->fixturecmid,
            2,
            $held
        ), 'A fixed slot is no random draw.');
    }

    /**
     * One question in two slots: each slot is its own scene, and an attempt whose slot no longer
     * holds the question cannot tell which of the two it means - nothing is written.
     */
    public function test_a_question_used_twice_is_told_apart_by_slot(): void {
        global $DB;
        $layout = $this->layout();
        $stale = $this->start_attempt_as($this->student, ++$this->number);
        // Slots 2 and 3 both get the question of slot 1; slot 1 gets a new one.
        foreach ([2, 3] as $slot) {
            $slotid = $DB->get_field('quiz_slots', 'id', ['quizid' => $this->fixturequizid, 'slot' => $slot]);
            $DB->set_field('question_references', 'questionbankentryid', $layout[1], [
                'component' => 'mod_quiz', 'questionarea' => 'slot', 'itemid' => $slotid,
            ]);
        }
        $this->replace(1);
        $this->assertSame(2, profile_service::current_scene_slot($this->fixturecmid, 2, $layout[1]));
        $this->assertSame(3, profile_service::current_scene_slot($this->fixturecmid, 3, $layout[1]));
        $this->assertNull(profile_service::current_scene_slot($this->fixturecmid, 1, $layout[1]), 'A guess between 2 and 3.');

        // A fresh attempt solves slot 2: only slot 2 is solved, not its twin.
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 2);
        $this->assertSame([2 => true], profile_service::solved_slots($this->profile(), $this->fixturecmid));

        // The stale attempt answers its slot 1 (the twins' question): nothing is written.
        $result = $this->solve_slot($this->student, $stale, 1);
        $this->assertFalse($result['firstsolve']);
        $this->assertSame([2 => true], profile_service::solved_slots($this->profile(), $this->fixturecmid));
    }
}
