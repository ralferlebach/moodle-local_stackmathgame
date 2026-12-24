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
 * @covers     ::local_stackmathgame_upgrade_attribute_scene_qbe
 * @covers     ::local_stackmathgame_upgrade_scene_candidates
 * @covers     ::local_stackmathgame_upgrade_backfill_scene_qbe
 * @covers     \local_stackmathgame\task\attribute_scenes
 * @covers     \local_stackmathgame\local\service\answer_mark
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
     * Start an attempt that has been open for ten minutes, as one is by the time somebody answers.
     *
     * @param \stdClass $user The user.
     * @param int $number The attempt number.
     * @return \mod_quiz\quiz_attempt The attempt.
     */
    protected function start_attempt_as(\stdClass $user, int $number = 1): \mod_quiz\quiz_attempt {
        global $DB;
        $attempt = parent::start_attempt_as($user, $number);
        $DB->set_field('quiz_attempts', 'timestart', time() - 600, ['id' => $attempt->get_attemptid()]);
        return \mod_quiz\quiz_attempt::create($attempt->get_attemptid());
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
     * Remove the game's own submission records of the student, as the log retention does.
     *
     * @param int|null $slot Only the records of this slot; null for all.
     */
    private function forget_records(?int $slot = null): void {
        global $DB;
        foreach ($DB->get_records('local_stackmathgame_eventlog', ['userid' => $this->student->id]) as $row) {
            $payload = json_decode((string)$row->payloadjson, true);
            if ($slot === null || (int)($payload['slot'] ?? 0) === $slot) {
                $DB->delete_records('local_stackmathgame_eventlog', ['id' => $row->id]);
            }
        }
    }

    /**
     * Run both identity steps as an upgrade from 2026090258 would.
     *
     * @return array The attribution step's report.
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
            ['attributed' => 0, 'confirmed' => 0, 'corrected' => 0, 'unattributed' => 0, 'skipped' => 0, 'profiles' => 0],
            local_stackmathgame_upgrade_attribute_scene_qbe(),
            'A second run changed something.'
        );
    }

    /**
     * The upgrade leaves the decision to an adhoc task (caches are off during an upgrade, and the
     * question engine cannot load the attempts then); the task decides and numbers, once.
     *
     * @covers \local_stackmathgame\task\attribute_scenes
     */
    public function test_the_decision_runs_as_a_task_after_the_upgrade(): void {
        $layout = $this->layout();
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 2);
        $this->make_legacy([2]);
        // Solved before acquisition numbers existed.
        global $DB;
        $profile = $this->profile();
        $progress = json_decode((string)$profile->progressjson, true);
        unset($progress['tameseq'], $progress['activities'][(string)$this->fixturecmid]['slots']['2']['tameseq']);
        $DB->set_field('local_stackmathgame_profile', 'progressjson', json_encode($progress), ['id' => $profile->id]);
        local_stackmathgame_upgrade_backfill_scene_qbe();

        \local_stackmathgame\task\attribute_scenes::queue(2026122400);
        \local_stackmathgame\task\attribute_scenes::queue(2026122400);
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(\local_stackmathgame\task\attribute_scenes::class));
        ob_start();
        $this->runAdhocTasks(\local_stackmathgame\task\attribute_scenes::class);
        $output = ob_get_clean();
        $this->assertStringContainsString('1 confirmed', $output);
        $this->assertStringContainsString('1 scenes numbered', $output);
        [$slots] = $this->stored();
        $this->assertSame($layout[2], (int)$slots[2]['qbe']);
        $this->assertSame(1, (int)$slots[2]['tameseq']);
        $this->assertSame([2 => true], profile_service::solved_slots($this->profile(), $this->fixturecmid));

        // Once more: nothing changes.
        \local_stackmathgame\task\attribute_scenes::queue(2026122400);
        ob_start();
        $this->runAdhocTasks(\local_stackmathgame\task\attribute_scenes::class);
        $output = ob_get_clean();
        $this->assertStringContainsString('0 attributed, 0 confirmed, 0 corrected, 0 kept apart', $output);
        $this->assertStringContainsString('0 scenes numbered', $output);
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
     * Two submissions in the slot, to two different questions, both logged at the entry's time: the
     * entry cannot be told apart. It is kept apart, uncounted, with all its data; nothing is lost.
     */
    public function test_an_ambiguous_entry_is_kept_apart(): void {
        global $DB;
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 2);
        $this->replace(2);
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 2);
        $score = (int)$this->profile()->score;
        $this->make_legacy([2]);
        // Both submissions logged at the entry's time: their records name two questions.
        $t = (int)$DB->get_field('local_stackmathgame_eventlog', 'MAX(timecreated)', ['userid' => $this->student->id]);
        $DB->set_field('local_stackmathgame_eventlog', 'timecreated', $t, ['userid' => $this->student->id]);
        $this->set_entry(2, ['solvedat' => $t]);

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
     * Without any attempt and without the submission's record there is no evidence: the entry is
     * kept apart.
     */
    public function test_an_entry_without_attempts_is_kept_apart(): void {
        global $DB;
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 1);
        $this->make_legacy([1]);
        $DB->delete_records('quiz_attempts', ['quiz' => $this->fixturequizid, 'userid' => $this->student->id]);
        $this->forget_records();

        $report = $this->upgrade();
        $this->assertSame(1, $report['unattributed'], json_encode($report));
        [$slots, $apart] = $this->stored();
        $this->assertArrayNotHasKey(1, $slots);
        $this->assertSame('norecord', $apart[1]['reason']);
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
        $this->forget_records();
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
     * Set fields of a stored entry directly (times, solve), as older data carries them.
     *
     * @param int $key Storage key.
     * @param array $fields Fields to set; null removes one.
     */
    private function set_entry(int $key, array $fields): void {
        global $DB;
        $profile = $this->profile();
        $progress = json_decode((string)$profile->progressjson, true);
        foreach ($fields as $name => $value) {
            if ($value === null) {
                unset($progress['activities'][(string)$this->fixturecmid]['slots'][(string)$key][$name]);
            } else {
                $progress['activities'][(string)$this->fixturecmid]['slots'][(string)$key][$name] = $value;
            }
        }
        $DB->set_field('local_stackmathgame_profile', 'progressjson', json_encode($progress), ['id' => $profile->id]);
    }

    /**
     * A later attempt is no evidence for an earlier entry (re-audit #22): the attempt that earned
     * the entry is gone, a later one with another question solved the slot - the later question is
     * not credited, the entry is kept apart as "later".
     */
    public function test_a_later_attempt_with_another_question_is_no_evidence(): void {
        global $DB;
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 2);
        $DB->delete_records('quiz_attempts', ['quiz' => $this->fixturequizid, 'userid' => $this->student->id]);
        $b = $this->replace(2);
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 2);
        // The entry as it was earned before the second attempt, without question.
        $this->set_entry(2, ['qbe' => null, 'solvedat' => time() - 3600, 'lastsubmitted' => time() - 3600]);

        $report = local_stackmathgame_upgrade_attribute_scene_qbe();
        $this->assertSame(1, $report['unattributed'], json_encode($report));
        [$slots, $apart] = $this->stored();
        $this->assertArrayNotHasKey(2, $slots);
        $this->assertSame('later', $apart[2]['reason']);
        $this->assertSame([], profile_service::solved_slots($this->profile(), $this->fixturecmid), "B ($b) was credited.");
    }

    /**
     * Sixty seconds are no evidence either (re-audit 21.12., #22 AK04): the attempt that earned the
     * entry at T is gone, another question was answered right in that slot at T + 60. Within the
     * old two-minute tolerance it was the only candidate and would have been credited; it is
     * another event, and the entry stays apart. An old answer far before T is no evidence either.
     */
    public function test_an_answer_one_minute_after_the_entry_is_no_evidence(): void {
        global $DB;
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 2);
        $DB->delete_records('quiz_attempts', ['quiz' => $this->fixturequizid, 'userid' => $this->student->id]);
        $b = $this->replace(2);
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 2);
        $this->set_entry(2, ['qbe' => null, 'solvedat' => time() - 60, 'lastsubmitted' => time() - 60]);

        $report = local_stackmathgame_upgrade_attribute_scene_qbe();
        $this->assertSame(0, $report['attributed'], json_encode($report));
        [$slots, $apart] = $this->stored();
        $this->assertArrayNotHasKey(2, $slots);
        $this->assertSame('later', $apart[2]['reason']);
        $this->assertSame([], profile_service::solved_slots($this->profile(), $this->fixturecmid), "B ($b) was credited.");
    }

    /**
     * An answer long before the entry's time did not earn it (re-audit 21.12., #22 AK04): only the
     * submission's own window counts, not every answer up to then.
     */
    public function test_an_old_answer_is_not_the_one_that_earned_the_entry(): void {
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 1);
        $this->set_entry(1, ['qbe' => null, 'solvedat' => time() + 3600, 'lastsubmitted' => time() + 3600]);
        $report = local_stackmathgame_upgrade_attribute_scene_qbe();
        $this->assertSame(1, $report['unattributed'], json_encode($report));
        $this->assertSame('noevent', $this->stored()[1][1]['reason']);
    }

    /**
     * A solved entry needs a right answer by its time: attempts that only answered wrong prove no
     * solve (re-audit #22).
     */
    public function test_only_wrong_answers_prove_no_solve(): void {
        global $DB;
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 1);
        $DB->delete_records('quiz_attempts', ['quiz' => $this->fixturequizid, 'userid' => $this->student->id]);
        $this->forget_records();
        $this->answer_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 1, 'cat');
        // The entry claims a solve at the time of the wrong answer's own submission.
        $at = (int)$DB->get_field('local_stackmathgame_eventlog', 'MAX(timecreated)', ['userid' => $this->student->id]);
        $this->set_entry(1, ['qbe' => null, 'solved' => 1, 'fraction' => 1.0, 'solvedat' => $at]);

        $report = local_stackmathgame_upgrade_attribute_scene_qbe();
        $this->assertSame(1, $report['unattributed'], json_encode($report));
        $this->assertSame('nosolve', $this->stored()[1][1]['reason']);
        $this->assertSame([], profile_service::solved_slots($this->profile(), $this->fixturecmid));
    }

    /**
     * An entry without any time cannot be tied to an attempt: kept apart, not guessed.
     */
    public function test_an_entry_without_a_time_is_kept_apart(): void {
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 3);
        $this->set_entry(3, ['qbe' => null, 'solvedat' => null, 'solvedorder' => null, 'lastsubmitted' => null]);
        $report = local_stackmathgame_upgrade_attribute_scene_qbe();
        $this->assertSame(1, $report['unattributed'], json_encode($report));
        $this->assertSame('notime', $this->stored()[1][3]['reason']);
    }

    /**
     * A decision of the 2026121600 form (any attempt, no time) is checked again: proven by the
     * submission that earned it, it is confirmed; without attempt and record it is kept apart; a
     * second run changes nothing.
     */
    public function test_the_earlier_decisions_are_checked_again_once(): void {
        global $DB;
        $layout = $this->layout();
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 1);
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 2);
        $profile = $this->profile();
        $progress = json_decode((string)$profile->progressjson, true);
        $cmid = (string)$this->fixturecmid;
        // The 2026121600 form decided both; slot 2's attempt is gone since.
        $progress['migrations'][] = ['step' => 'attribute_scene_qbe', 'version' => 2026121600, 'time' => time() + 10,
            'confirmed' => [$cmid . ':1' => $layout[1], $cmid . ':2' => $layout[2]]];
        $DB->set_field('local_stackmathgame_profile', 'progressjson', json_encode($progress), ['id' => $profile->id]);
        $DB->delete_records_select('quiz_attempts', 'quiz = ? AND userid = ? AND attempt = ?', [
            $this->fixturequizid, $this->student->id, $this->number,
        ]);
        $this->forget_records(2);

        $report = local_stackmathgame_upgrade_attribute_scene_qbe(2026121700);
        $this->assertSame(1, $report['confirmed'], json_encode($report));
        $this->assertSame(1, $report['unattributed'], json_encode($report));
        [$slots, $apart] = $this->stored();
        $this->assertSame($layout[1], (int)$slots[1]['qbe']);
        $this->assertSame('norecord', $apart[2]['reason']);
        $this->assertSame(0, local_stackmathgame_upgrade_attribute_scene_qbe(2026121700)['profiles'], 'Not idempotent.');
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
        $setrefid = $this->make_slot_random(1, (int)$other->id);

        // The old attempt's fixed question is not in the pool: nothing is written for it.
        $outside = $this->solve_slot($this->student, $attempt, 1);
        $this->assertTrue($outside['cannext'], 'The answer itself still counts for the attempt.');
        $this->assertFalse($outside['firstsolve']);
        $this->assertSame([], profile_service::solved_slots($this->profile(), $this->fixturecmid));

        // The pool now holds the question's category: it is a draw of this slot.
        $this->set_random_pool($setrefid, $heldcategory);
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

    /**
     * The re-audit's counterexamples for the evidence (22.12.2026, #22 AK04).
     *
     * @return array[] Name => [A's own record kept, B's answer near T is graded, expected reason].
     */
    public static function nearby_answers(): array {
        return [
            'A\'s attempt gone, its record kept, B saved (not graded) shortly before' => [true, false, 'noattempt'],
            'A\'s attempt and record gone, B saved (not graded) shortly before' => [false, false, 'noevent'],
            'A\'s attempt and record gone, B answered right on its own a minute before' => [false, true, 'noevent'],
        ];
    }

    /**
     * Nearness is no evidence (re-audit 22.12.2026, #22 AK04): A earned the entry at T; A's attempt is
     * gone. B, now in the slot, was answered right long before, and either saved without grading
     * at T - 30 or answered right on its own at T - 60. The entry is kept apart and B is never
     * credited - also when A's record is still there: without its attempt a record is one more
     * thing near T, and nothing ties it to the entry (re-audit 23.12.2026).
     *
     * @dataProvider nearby_answers
     * @param bool $keeprecord Whether A's own submission record is still there.
     * @param bool $graded Whether B's answer near T is a graded one (else a save).
     * @param string $reason Expected reason for keeping the entry apart.
     */
    public function test_a_nearby_answer_to_another_question_is_no_evidence(bool $keeprecord, bool $graded, string $reason): void {
        global $DB;
        $layout = $this->layout();
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 2);
        $profile = $this->profile();
        $aentry = json_decode((string)$profile->progressjson, true)['activities'][(string)$this->fixturecmid]['slots']['2'];
        $arecord = (int)$DB->get_field('local_stackmathgame_eventlog', 'MAX(id)', ['userid' => $this->student->id]);
        $DB->delete_records('quiz_attempts', ['quiz' => $this->fixturequizid, 'userid' => $this->student->id]);
        if (!$keeprecord) {
            $this->forget_records();
        }
        $b = $this->replace(2);
        $battempt = $this->start_attempt_as($this->student, ++$this->number);
        $this->solve_slot($this->student, $battempt, 2);
        $t = time() + 1000;
        $quba = \question_engine::load_questions_usage_by_activity(
            (int)$DB->get_field('quiz_attempts', 'uniqueid', ['id' => $battempt->get_attemptid()])
        );
        $qaid = (int)$DB->get_field('question_attempts', 'id', ['questionusageid' => $quba->get_id(), 'slot' => 2]);
        // B's right answer, and its record, long before T - or a minute before T.
        $DB->set_field_select(
            'question_attempt_steps',
            'timecreated',
            $graded ? $t - 60 : $t - 3000,
            'questionattemptid = ?',
            [$qaid]
        );
        foreach ($DB->get_records('local_stackmathgame_eventlog', ['userid' => $this->student->id]) as $row) {
            if ((int)$row->id > $arecord) {
                $DB->set_field('local_stackmathgame_eventlog', 'timecreated', $graded ? $t - 60 : $t - 3000, ['id' => $row->id]);
            } else {
                // A's own record: written by the request that wrote A's entry at T.
                $DB->set_field('local_stackmathgame_eventlog', 'timecreated', $t, ['id' => $row->id]);
            }
        }
        if (!$graded) {
            // B saved again, not graded, half a minute before T.
            $quba = \question_engine::load_questions_usage_by_activity($quba->get_id());
            $quba->process_action(2, ['answer' => 'frog'], $t - 30);
            \question_engine::save_questions_usage_by_activity($quba);
            $last = $DB->get_record_sql(
                'SELECT * FROM {question_attempt_steps} WHERE questionattemptid = ? ORDER BY sequencenumber DESC',
                [$qaid],
                IGNORE_MULTIPLE
            );
            // What a save or a validation leaves: a step without a grade (this behaviour grades
            // every action of a shortanswer question, so the grade is taken off the step).
            $DB->set_field('question_attempt_steps', 'fraction', null, ['id' => $last->id]);
            $DB->set_field('question_attempt_steps', 'state', 'complete', ['id' => $last->id]);
            $DB->delete_records_select(
                'question_attempt_step_data',
                "attemptstepid = ? AND name LIKE '-%'",
                [$last->id]
            );
            $DB->set_field('question_attempt_steps', 'timecreated', $t - 30, ['id' => $last->id]);
        }
        // A's entry as it was earned at T, without its question (old data).
        unset($aentry['qbe']);
        $aentry['solvedat'] = $t;
        $aentry['lastsubmitted'] = $t;
        $progress = json_decode((string)$this->profile()->progressjson, true);
        $progress['activities'][(string)$this->fixturecmid]['slots']['2'] = $aentry;
        $DB->set_field('local_stackmathgame_profile', 'progressjson', json_encode($progress), ['id' => $profile->id]);
        $xp = (int)$this->profile()->xp;

        $report = local_stackmathgame_upgrade_attribute_scene_qbe();
        [$slots, $apart, $migrations] = $this->stored();
        $line = end($migrations);
        $this->assertSame('onlyrequest', $line['evidence']);
        $this->assertSame(1, $report['unattributed'], json_encode($report));
        $this->assertArrayNotHasKey(2, $slots);
        $this->assertSame($reason, $apart[2]['reason']);
        $this->assertSame([], profile_service::solved_slots($this->profile(), $this->fixturecmid), "B ($b) was credited.");
        $this->assertSame($xp, (int)$this->profile()->xp, 'XP changed.');
        $this->assertSame(0, local_stackmathgame_upgrade_attribute_scene_qbe()['profiles'], 'Not idempotent.');
    }

    /**
     * A decision of the 2026122100 run ("requestwindow", time alone) is checked again against the
     * record: a scene it credited to a nearby answer of another question is kept apart now.
     */
    public function test_a_decision_by_time_alone_is_checked_against_the_record(): void {
        global $DB;
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 2);
        $DB->delete_records('quiz_attempts', ['quiz' => $this->fixturequizid, 'userid' => $this->student->id]);
        $this->forget_records();
        $b = $this->replace(2);
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 2);
        $t = time() + 60;
        // The earlier run credited B to the entry (B answered within its two minutes); B's record is
        // a minute before T, the entry's own record is gone.
        $DB->set_field('local_stackmathgame_eventlog', 'timecreated', $t - 60, ['userid' => $this->student->id]);
        $this->set_entry(2, ['qbe' => $b, 'solvedat' => $t, 'lastsubmitted' => $t - 3600]);
        $profile = $this->profile();
        $progress = json_decode((string)$profile->progressjson, true);
        $progress['migrations'][] = ['step' => 'attribute_scene_qbe', 'version' => 2026122100, 'evidence' => 'requestwindow',
            'time' => $t - 1800, 'attributed' => [$this->fixturecmid . ':2' => $b]];
        $DB->set_field('local_stackmathgame_profile', 'progressjson', json_encode($progress), ['id' => $profile->id]);

        $report = local_stackmathgame_upgrade_attribute_scene_qbe();
        $this->assertSame(1, $report['unattributed'], json_encode($report));
        [$slots, $apart] = $this->stored();
        $this->assertArrayNotHasKey(2, $slots);
        $this->assertSame('noevent', $apart[2]['reason']);
        $this->assertSame($b, (int)$apart[2]['guessedqbe'], 'The earlier decision is not kept for tracing.');
        $this->assertSame([], profile_service::solved_slots($this->profile(), $this->fixturecmid));
    }

    /**
     * Slot 2 solved with a paid reward; then the attempt and the game's record of it are gone.
     *
     * @return array [the profile, the entry as it was stored, with its ledger].
     */
    private function solved_and_lost(): array {
        global $DB;
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 2);
        $profile = $this->profile();
        $entry = json_decode((string)$profile->progressjson, true)['activities'][(string)$this->fixturecmid]['slots']['2'];
        // A reward was paid for that solve: its ledger has to survive whatever is decided.
        $entry['grants'] = ['stash' => ['kind' => 'local', 'itemkey' => 'brass_key', 'quantity' => 2, 'time' => time()]];
        $DB->delete_records('quiz_attempts', ['quiz' => $this->fixturequizid, 'userid' => $this->student->id]);
        $this->forget_records();
        return [$profile, $entry];
    }

    /**
     * The only record left near the entry's time is another question's (re-audit 23.12.2026, B).
     *
     * @return array[] Name => [seconds after T, B's answer, B's attempt kept, expected reason].
     */
    public static function lone_records(): array {
        return [
            'B right at T + 1, attempt kept' => [1, 'frog', true, 'notthisrequest'],
            'B right at T + 30, attempt kept' => [30, 'frog', true, 'notthisrequest'],
            'B wrong at T + 1, attempt kept' => [1, 'cat', true, 'notthisrequest'],
            'B wrong at T + 30, attempt kept' => [30, 'cat', true, 'notthisrequest'],
            'B right at T + 1, attempt deleted' => [1, 'frog', false, 'noattempt'],
            'B right at T + 30, attempt deleted' => [30, 'frog', false, 'noattempt'],
            'B wrong at T + 1, attempt deleted' => [1, 'cat', false, 'noattempt'],
            'B wrong at T, attempt kept' => [0, 'cat', true, 'nosolve'],
        ];
    }

    /**
     * A earned the entry at T; A's attempt and record are gone. The one record in the window is an
     * independent answer to B, now in the slot. It proves nothing: the entry is kept apart with its
     * ledger and number, B is not solved - and the player's own solve of B then counts, once.
     *
     * @dataProvider lone_records
     * @param int $after Seconds between T and B's request.
     * @param string $answer B's answer.
     * @param bool $keepattempt Whether B's attempt still exists.
     * @param string $reason Expected reason.
     */
    public function test_the_only_record_near_the_entry_is_no_proof(
        int $after,
        string $answer,
        bool $keepattempt,
        string $reason
    ): void {
        global $DB;
        [$profile, $aentry] = $this->solved_and_lost();
        $this->replace(2);
        $battempt = $this->start_attempt_as($this->student, ++$this->number);
        $this->answer_slot($this->student, $battempt, 2, $answer);
        // B's step and record: one request, $after seconds after A's entry was written.
        $t = time() - 7200;
        $DB->set_field_select('question_attempt_steps', 'timecreated', $t + $after, 'sequencenumber > 0');
        $DB->set_field('local_stackmathgame_eventlog', 'timecreated', $t + $after, ['userid' => $this->student->id]);
        if (!$keepattempt) {
            $DB->delete_records('quiz_attempts', ['id' => $battempt->get_attemptid()]);
        }
        unset($aentry['qbe']);
        $aentry['solvedat'] = $t;
        $aentry['lastsubmitted'] = $t;
        $progress = json_decode((string)$this->profile()->progressjson, true);
        $progress['activities'][(string)$this->fixturecmid]['slots']['2'] = $aentry;
        $DB->set_field('local_stackmathgame_profile', 'progressjson', json_encode($progress), ['id' => $profile->id]);
        $before = $this->profile();
        $held = (int)$DB->get_field_sql('SELECT SUM(quantity) FROM {local_stackmathgame_inventory}');
        $sink = $this->redirectEvents();

        $report = local_stackmathgame_upgrade_attribute_scene_qbe();
        $this->assertSame(1, $report['unattributed'], json_encode($report));
        [$slots, $apart] = $this->stored();
        $this->assertArrayNotHasKey(2, $slots);
        $this->assertSame($reason, $apart[2]['reason']);
        $this->assertSame($aentry['grants'], $apart[2]['grants'], 'The ledger was lost.');
        $this->assertSame($aentry['tameseq'], $apart[2]['tameseq'], 'The acquisition number was lost.');
        $this->assertSame([], profile_service::solved_slots($this->profile(), $this->fixturecmid), 'B was credited.');
        $this->assertSame((int)$before->xp, (int)$this->profile()->xp);
        $this->assertSame((int)$before->score, (int)$this->profile()->score);
        $this->assertSame($held, (int)$DB->get_field_sql('SELECT SUM(quantity) FROM {local_stackmathgame_inventory}'));
        $this->assertSame([], array_filter(
            $sink->get_events(),
            static fn($e) => strpos($e->eventname, '\\local_stackmathgame\\') === 0
        ), 'The migration announced something.');
        $sink->close();
        $this->assertSame(0, local_stackmathgame_upgrade_attribute_scene_qbe()['profiles'], 'Not idempotent.');

        // B solved for real afterwards: one first solve, with a number of its own.
        $result = $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 2);
        $this->assertTrue($result['firstsolve']);
        $this->assertGreaterThan((int)$aentry['tameseq'], (int)$this->stored()[0][2]['tameseq']);
    }

    /**
     * B answered right in the very second A's entry was written, or in a request that overlaps it
     * (re-audit 2026122300, B).
     *
     * @return array[] Name => [B's attempt started at T + n, B's step at T + n, B's record at T + n, submissions
     *     the entry counts, B's attempt finished at T + n (null: open), expected reason].
     */
    public static function same_second_answers(): array {
        return [
            'same second, B started in it' => [0, 0, 0, 1, null, 'notopen'],
            'same second, B open before, both wrote the entry' => [-300, 0, 0, 2, null, 'incomplete'],
            'step before T, record after it, both wrote the entry' => [-300, -2, 3, 2, null, 'incomplete'],
            'step before T, record after it, B started after T' => [1, -2, 3, 1, null, 'notopen'],
            'B finished before T, its record logged late' => [-300, -20, 3, 1, -10, 'notopen'],
            'entry that never counted its submissions' => [-300, 0, 0, 0, null, 'incomplete'],
        ];
    }

    /**
     * A earned the entry at T; A's attempt and record are gone. B, now in the slot, has a right answer
     * of its own whose step and record match T in every respect. It still is not proven to have written
     * the entry: the entry is kept apart with its ledger, B is not credited, nothing is taken back.
     *
     * @dataProvider same_second_answers
     * @param int $start When B's attempt started, relative to T.
     * @param int $step When B's answer was graded, relative to T.
     * @param int $logged When B's submission was logged, relative to T.
     * @param int $submissions How many submissions the entry counts.
     * @param int|null $finish When B's attempt was finished, relative to T; null while open.
     * @param string $reason Expected reason.
     */
    public function test_a_right_answer_in_the_same_second_is_no_proof(
        int $start,
        int $step,
        int $logged,
        int $submissions,
        ?int $finish,
        string $reason
    ): void {
        global $DB;
        [$t, $b, $ledger] = $this->answer_b_at_the_time_of_a($start, $step, $logged, $submissions, $finish);
        $before = $this->profile();

        $report = local_stackmathgame_upgrade_attribute_scene_qbe();
        $this->assertSame(1, $report['unattributed'], json_encode($report));
        [$slots, $apart] = $this->stored();
        $this->assertArrayNotHasKey(2, $slots);
        $this->assertSame($reason, $apart[2]['reason']);
        $this->assertSame($t, (int)$apart[2]['solvedat']);
        $this->assertSame($ledger, $apart[2]['grants'], 'The ledger was lost.');
        $this->assertSame([], profile_service::solved_slots($this->profile(), $this->fixturecmid), "B ($b) was credited.");
        $this->assertSame((int)$before->xp, (int)$this->profile()->xp);
        $this->assertSame((int)$before->score, (int)$this->profile()->score);
        $this->assertSame(0, local_stackmathgame_upgrade_attribute_scene_qbe()['profiles'], 'Not idempotent.');
    }

    /**
     * What a 2026122300 run credited to such an answer is taken apart again, with the question it
     * assumed kept for tracing; the same shape with the one possible request is confirmed.
     */
    public function test_a_profile_migrated_by_2026122300_is_repaired_once(): void {
        global $DB;
        [$t, $b, $ledger] = $this->answer_b_at_the_time_of_a(0, 0, 0, 1, null);
        $layout = $this->layout();
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 1);
        $cmid = (string)$this->fixturecmid;
        $profile = $this->profile();
        $progress = json_decode((string)$profile->progressjson, true);
        $progress['activities'][$cmid]['slots']['2']['qbe'] = $b;
        $progress['migrations'][] = ['step' => 'attribute_scene_qbe', 'version' => 2026122300, 'evidence' => 'requestbracket',
            'time' => time() + 10, 'attributed' => [$cmid . ':1' => $layout[1], $cmid . ':2' => $b],
            'basis' => [$cmid . ':1' => 'request', $cmid . ':2' => 'request']];
        $DB->set_field('local_stackmathgame_profile', 'progressjson', json_encode($progress), ['id' => $profile->id]);

        $report = local_stackmathgame_upgrade_attribute_scene_qbe();
        $this->assertSame(1, $report['confirmed'], json_encode($report));
        $this->assertSame(1, $report['unattributed'], json_encode($report));
        [$slots, $apart, $migrations] = $this->stored();
        $this->assertSame($layout[1], (int)$slots[1]['qbe']);
        $this->assertSame([$cmid . ':1' => 'onlyrequest'], end($migrations)['basis']);
        $this->assertSame($b, (int)$apart[2]['guessedqbe']);
        $this->assertSame($ledger, $apart[2]['grants']);
        $this->assertSame([1 => true], profile_service::solved_slots($this->profile(), $this->fixturecmid));
        $this->assertSame((int)$profile->xp, (int)$this->profile()->xp);
        $this->assertSame(0, local_stackmathgame_upgrade_attribute_scene_qbe()['profiles'], 'Not idempotent.');
    }

    /**
     * A earned slot 2's entry at T and is gone, with attempt and record; B sits in the slot and has one
     * right answer of its own around T.
     *
     * @param int $start When B's attempt started, relative to T.
     * @param int $step When B's answer was graded, relative to T.
     * @param int $logged When B's submission was logged, relative to T.
     * @param int $submissions How many submissions the entry counts; 0 for none counted.
     * @param int|null $finish When B's attempt was finished, relative to T; null while open.
     * @return array [T, B's question bank entry, A's ledger].
     */
    private function answer_b_at_the_time_of_a(int $start, int $step, int $logged, int $submissions, ?int $finish): array {
        global $DB;
        [$profile, $aentry] = $this->solved_and_lost();
        $b = $this->replace(2);
        $attempt = $this->start_attempt_as($this->student, ++$this->number);
        $this->solve_slot($this->student, $attempt, 2);
        $t = time() - 7200;
        $DB->set_field('quiz_attempts', 'timestart', $t + $start, ['id' => $attempt->get_attemptid()]);
        $DB->set_field('quiz_attempts', 'timefinish', $finish === null ? 0 : $t + $finish, ['id' => $attempt->get_attemptid()]);
        $DB->set_field_select('question_attempt_steps', 'timecreated', $t + $step, 'sequencenumber > 0');
        $DB->set_field('local_stackmathgame_eventlog', 'timecreated', $t + $logged, ['userid' => $this->student->id]);
        unset($aentry['qbe'], $aentry['attempts']);
        $aentry = array_merge($aentry, ['solvedat' => $t, 'lastsubmitted' => $t], $submissions ? ['attempts' => $submissions] : []);
        $progress = json_decode((string)$this->profile()->progressjson, true);
        $progress['activities'][(string)$this->fixturecmid]['slots']['2'] = $aentry;
        $DB->set_field('local_stackmathgame_profile', 'progressjson', json_encode($progress), ['id' => $profile->id]);
        return [$t, $b, $aentry['grants']];
    }

    /**
     * An answer that changed nothing is no evidence either: B was graded long before in its own
     * request; a later request of the same attempt logged a record around T without a graded step.
     */
    public function test_a_record_whose_step_belongs_to_an_earlier_request_is_no_proof(): void {
        global $DB;
        $attempt = $this->start_attempt_as($this->student, ++$this->number);
        $this->solve_slot($this->student, $attempt, 2);
        $t = time() - 7200;
        $DB->set_field_select('question_attempt_steps', 'timecreated', $t - 60, 'sequencenumber > 0');
        $row = $DB->get_record('local_stackmathgame_eventlog', ['userid' => $this->student->id, 'eventtype' => 'answer_submitted']);
        $DB->set_field('local_stackmathgame_eventlog', 'timecreated', $t - 60, ['id' => $row->id]);
        unset($row->id);
        $row->timecreated = $t + 5;
        $DB->insert_record('local_stackmathgame_eventlog', $row);
        $this->set_entry(2, ['qbe' => null, 'solvedat' => $t, 'lastsubmitted' => $t]);
        $this->assertSame(1, local_stackmathgame_upgrade_attribute_scene_qbe()['unattributed']);
        $this->assertSame('notthisrequest', $this->stored()[1][2]['reason']);
    }

    /**
     * A profile the 2026122200 run has already decided (re-audit 23.12.2026, B): its proven entry is
     * confirmed, the one it credited from a record without an attempt is taken apart again - ledger,
     * number and the question assumed kept, nothing taken back - by the adhoc task, once.
     */
    public function test_a_profile_migrated_by_2026122200_is_repaired_once(): void {
        global $DB;
        $layout = $this->layout();
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 1);
        $gone = $this->start_attempt_as($this->student, ++$this->number);
        $this->solve_slot($this->student, $gone, 2);
        // Three requests, each with its step, entry and record within a second or two.
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, ++$this->number), 3);
        $DB->delete_records('quiz_attempts', ['id' => $gone->get_attemptid()]);
        $profile = $this->profile();
        $progress = json_decode((string)$profile->progressjson, true);
        $slots = $progress['activities'][(string)$this->fixturecmid]['slots'];
        // The third was answered again since that run: a live entry the repair must not touch.
        $cut = time() + 30;
        $progress['activities'][(string)$this->fixturecmid]['slots']['3']['lastsubmitted'] = $cut + 60;
        // Paid for the second scene's solve: the ledger has to survive the repair.
        $ledger = ['stash' => ['kind' => 'local', 'itemkey' => 'brass_key', 'quantity' => 2, 'time' => time()]];
        $progress['activities'][(string)$this->fixturecmid]['slots']['2']['grants'] = $ledger;
        $progress['migrations'][] = ['step' => 'attribute_scene_qbe', 'version' => 2026122200, 'evidence' => 'submitrecord',
            'time' => $cut,
            'attributed' => [$this->fixturecmid . ':1' => $layout[1], $this->fixturecmid . ':2' => $layout[2],
                $this->fixturecmid . ':3' => $layout[3]],
            'basis' => [$this->fixturecmid . ':1' => 'record+attempt', $this->fixturecmid . ':2' => 'record']];
        $DB->set_field('local_stackmathgame_profile', 'progressjson', json_encode($progress), ['id' => $profile->id]);
        $before = $this->profile();
        $held = (int)$DB->get_field_sql('SELECT SUM(quantity) FROM {local_stackmathgame_inventory}');

        \local_stackmathgame\task\attribute_scenes::queue(2026122400);
        ob_start();
        $this->runAdhocTasks(\local_stackmathgame\task\attribute_scenes::class);
        $output = ob_get_clean();
        $this->assertStringContainsString('0 attributed, 1 confirmed, 0 corrected, 1 kept apart', $output);
        [$now, $apart] = $this->stored();
        $this->assertSame($layout[1], (int)$now[1]['qbe']);
        $this->assertSame($slots['1']['tameseq'], $now[1]['tameseq']);
        $this->assertSame($layout[3], (int)$now[3]['qbe'], 'A live entry was touched.');
        $this->assertSame('noattempt', $apart[2]['reason']);
        $this->assertSame($layout[2], (int)$apart[2]['guessedqbe']);
        $this->assertSame($ledger, $apart[2]['grants']);
        $this->assertSame($slots['2']['tameseq'], $apart[2]['tameseq']);
        $this->assertSame([1 => true, 3 => true], profile_service::solved_slots($this->profile(), $this->fixturecmid));
        $this->assertSame((int)$before->xp, (int)$this->profile()->xp);
        $this->assertSame((int)$before->score, (int)$this->profile()->score);
        $this->assertSame($held, (int)$DB->get_field_sql('SELECT SUM(quantity) FROM {local_stackmathgame_inventory}'));

        $json = $this->profile()->progressjson;
        \local_stackmathgame\task\attribute_scenes::queue(2026122400);
        ob_start();
        $this->runAdhocTasks(\local_stackmathgame\task\attribute_scenes::class);
        ob_end_clean();
        $this->assertSame($json, $this->profile()->progressjson, 'A second run changed the profile.');
    }

    /**
     * The evidence is read once per profile and quiz, not once per entry: many entries cost no more
     * reads of the event log than one.
     */
    public function test_the_event_log_is_read_once_per_profile_and_quiz(): void {
        global $DB;
        $attempt = $this->start_attempt_as($this->student, ++$this->number);
        foreach ([1, 2, 3] as $slot) {
            $this->solve_slot($this->student, $attempt, $slot);
        }
        $reads = function (array $slots) use ($DB): int {
            foreach ($slots as $slot) {
                $this->set_entry($slot, ['qbe' => null]);
            }
            $this->profile();
            $before = $DB->perf_get_reads();
            $report = local_stackmathgame_upgrade_attribute_scene_qbe();
            $this->assertSame(count($slots), $report['attributed'], json_encode($report));
            $spent = $DB->perf_get_reads() - $before;
            // Undo the mark, so the next measurement starts from the same profile.
            $profile = $this->profile();
            $progress = json_decode((string)$profile->progressjson, true);
            unset($progress['migrations']);
            $DB->set_field('local_stackmathgame_profile', 'progressjson', json_encode($progress), ['id' => $profile->id]);
            return $spent;
        };
        $reads([1]);
        $one = $reads([1]);
        // Two more entries: at most their questions' bank entries, no further log or attempt reads.
        $this->assertLessThanOrEqual($one + 2, $reads([1, 2, 3]));
    }
}
