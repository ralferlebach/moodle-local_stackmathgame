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

use local_stackmathgame\local\service\flow_service;
use local_stackmathgame\local\service\page_group_resolver;
use local_stackmathgame\local\service\profile_service;
use local_stackmathgame\local\service\slot_config_schema;
use local_stackmathgame\tests\game_quiz_testcase;

/**
 * An alternatives node pays by its own card and its positions, never per variant (issue #9, L09a).
 *
 * Real attempts through the production submit path. The node card (slot 1) pays 10 score and 6 XP;
 * the other variants' cards pay 100/100, which must never be seen. Partial credit is 80 % ("toad"),
 * which pays half: 5 and 3.
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\local\service\group_policy
 * @covers     \local_stackmathgame\external\submit_answer
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class node_budget_test extends game_quiz_testcase {
    /** @var \stdClass The student. */
    private \stdClass $student;

    /** @var int The attempt number used last. */
    private int $number = 0;

    /**
     * Three shortanswer questions on one page as an alternatives node, the STACK question apart.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->create_game_quiz(3);
        $DB->set_field_select('quiz_slots', 'page', 1, 'quizid = ? AND slot <= 3', [$this->fixturequizid]);
        $this->new_request();
        foreach ([1 => [10, 6], 2 => [100, 100], 3 => [100, 100]] as $slot => [$score, $xp]) {
            $config = flow_service::get_slot_config($this->fixturecmid, $slot);
            $config['rewards']['score'] = $score;
            $config['rewards']['xp'] = $xp;
            $this->assertSame([], flow_service::save_slot_config($this->fixturecmid, $slot, $config));
        }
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
     * Make the page an alternatives node.
     *
     * @param int $pick The node's positions.
     */
    private function node(int $pick): void {
        $this->setAdminUser();
        $config = flow_service::get_slot_config($this->fixturecmid, 1);
        $config['group'] = ['mode' => slot_config_schema::GROUP_MODE_ALTERNATIVES, 'pick' => $pick, 'strategy' => 'random'];
        $this->assertSame([], flow_service::save_slot_config($this->fixturecmid, 1, $config));
        $this->new_request();
    }

    /**
     * A new attempt that offers the given variants (earlier attempts are finished off the record).
     *
     * @param int[] $slots Variants that must be playable.
     * @return \mod_quiz\quiz_attempt The attempt.
     */
    private function attempt_offering(array $slots): \mod_quiz\quiz_attempt {
        global $DB;
        for ($tries = 0; $tries < 60; $tries++) {
            $DB->delete_records('quiz_attempts', ['quiz' => $this->fixturequizid, 'userid' => $this->student->id]);
            $attempt = $this->start_attempt_as($this->student, ++$this->number);
            $playable = page_group_resolver::resolve($this->fixturecmid, 0, (int)$attempt->get_attemptid())['playable'];
            if (!array_diff($slots, $playable)) {
                return $attempt;
            }
        }
        $this->fail('No attempt offered ' . implode(',', $slots));
    }

    /**
     * The student's score and XP.
     *
     * @return int[] [score, xp]
     */
    private function totals(): array {
        $profile = profile_service::get_or_create_for_quiz((int)$this->student->id, $this->fixturequizid);
        return [(int)$profile->score, (int)$profile->xp];
    }

    /**
     * Pick 1: partial credit, a switch of variant, the solve, another variant and a repeat.
     */
    public function test_pick_one_pays_the_node_once_whatever_the_variant(): void {
        $this->node(1);
        $a = $this->attempt_offering([1]);
        $partial = $this->answer_slot($this->student, $a, 1, 'toad');
        $this->assertFalse($partial['firstsolve']);
        $this->assertSame([5, 3], $this->totals(), 'Partial credit pays half of the node card.');

        // Another variant, also partial: the best variant already counts, nothing more.
        $b = $this->attempt_offering([2]);
        $this->answer_slot($this->student, $b, 2, 'toad');
        $this->assertSame([5, 3], $this->totals(), 'A second variant paid partial credit again.');

        // Solving it pays the remainder - by the node card, not by the variant's 100/100. In a new
        // attempt: within one attempt the question engine penalises a second try, and only the
        // STACK behaviour keeps the unpenalised mark this shortanswer fixture does not have.
        $solved = $this->answer_slot($this->student, $this->attempt_offering([2]), 2, 'frog');
        $this->assertTrue($solved['firstsolve']);
        $this->assertTrue($solved['cannext']);
        $this->assertSame([10, 6], $this->totals());

        // A third variant, after the budget: progress for the attempt, no reward, no first solve.
        $c = $this->attempt_offering([3]);
        $partialafter = $this->answer_slot($this->student, $c, 3, 'toad');
        $this->assertSame([10, 6], $this->totals(), 'Partial credit after the budget was paid.');
        $after = $this->answer_slot($this->student, $this->attempt_offering([3]), 3, 'frog');
        $this->assertTrue($after['cannext'], 'A spent budget must not block the way on.');
        $this->assertFalse($after['firstsolve']);
        $this->assertFalse($partialafter['firstsolve']);
        $this->assertSame([10, 6], $this->totals());

        // A repeat of the solved variant.
        $again = $this->attempt_offering([2]);
        $repeat = $this->answer_slot($this->student, $again, 2, 'frog');
        $this->assertFalse($repeat['firstsolve']);
        $this->assertSame([10, 6], $this->totals());

        // The summary counts the node once, not three variants.
        $summary = profile_service::build_summary(
            profile_service::get_or_create_for_quiz((int)$this->student->id, $this->fixturequizid)
        );
        $this->assertSame(1, $summary['solvedcount']);
        $this->assertSame(1, $summary['trackedslots']);
    }

    /**
     * Pick 2: two positions, partial then full on one, full on the other, a third variant after.
     */
    public function test_pick_two_pays_two_positions(): void {
        $this->node(2);
        $attempt = $this->attempt_offering([1, 2]);
        $this->answer_slot($this->student, $attempt, 1, 'toad');
        $this->assertSame([5, 3], $this->totals());
        $first = $this->answer_slot($this->student, $attempt, 2, 'frog');
        $this->assertTrue($first['firstsolve']);
        $this->assertSame([15, 9], $this->totals());
        $second = $this->answer_slot($this->student, $this->attempt_offering([1]), 1, 'frog');
        $this->assertTrue($second['firstsolve'], 'The second position is a first solve as well.');
        $this->assertSame([20, 12], $this->totals());

        $later = $this->attempt_offering([3]);
        $third = $this->answer_slot($this->student, $later, 3, 'frog');
        $this->assertFalse($third['firstsolve'], 'A third solve on a pick-2 node.');
        $this->assertTrue($third['cannext']);
        $this->assertSame([20, 12], $this->totals());
        $summary = profile_service::build_summary(
            profile_service::get_or_create_for_quiz((int)$this->student->id, $this->fixturequizid)
        );
        $this->assertSame(2, $summary['solvedcount']);
    }

    /**
     * A regrouped page neither inherits nor repeats a reward (L09b).
     */
    public function test_regrouping_moves_no_reward(): void {
        global $DB;
        $this->node(1);
        $a = $this->attempt_offering([1]);
        $this->answer_slot($this->student, $a, 1, 'frog');
        $this->assertSame([10, 6], $this->totals());

        // Variant 1 moves to a page of its own; 2 and 3 stay a node.
        $this->setAdminUser();
        $DB->set_field('quiz_slots', 'page', 1, ['quizid' => $this->fixturequizid, 'slot' => 1]);
        $DB->set_field_select('quiz_slots', 'page', 2, 'quizid = ? AND slot IN (2, 3)', [$this->fixturequizid]);
        $DB->set_field_select('quiz_slots', 'page', 3, 'quizid = ? AND slot = 4', [$this->fixturequizid]);
        $this->new_request();
        $config = flow_service::get_slot_config($this->fixturecmid, 2);
        $config['group'] = ['mode' => slot_config_schema::GROUP_MODE_ALTERNATIVES, 'pick' => 1, 'strategy' => 'random'];
        $config['rewards']['score'] = 7;
        $config['rewards']['xp'] = 2;
        $this->assertSame([], flow_service::save_slot_config($this->fixturecmid, 2, $config));
        $this->new_request();
        $this->assertNull(page_group_resolver::alternatives_group($this->fixturecmid, 1));
        $this->assertNotSame(
            page_group_resolver::alternatives_group($this->fixturecmid, 2)['identity'],
            [],
            'The new node has an identity of its own.'
        );

        // The scene that left the node keeps what it was paid.
        $alone = $this->start_attempt_as($this->student, ++$this->number);
        $this->answer_slot($this->student, $alone, 1, 'frog');
        $this->assertSame([10, 6], $this->totals(), 'The scene that left the node paid again.');

        // The new node is a node of its own and pays once, by its own card.
        $variant = (int)page_group_resolver::resolve($this->fixturecmid, 1, (int)$alone->get_attemptid())['active'];
        $this->assertContains($variant, [2, 3]);
        $this->answer_slot($this->student, $alone, $variant, 'frog');
        $this->assertSame([17, 8], $this->totals());
    }
}
