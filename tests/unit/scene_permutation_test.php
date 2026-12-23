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

use local_stackmathgame\external\api;
use local_stackmathgame\local\integration\availability;
use local_stackmathgame\local\integration\stash_bridge;
use local_stackmathgame\local\service\profile_service;
use local_stackmathgame\task\retry_stash_grant;
use local_stackmathgame\tests\game_quiz_testcase;

/**
 * A reorder that is a permutation keeps every scene's entry (re-audit 22.12.2026, issues #22, #9, #21, #24, #30).
 *
 * The counterexample of the re-audit: A, B, C solved under keys 1, 2, 3; the quiz is reordered so
 * that A is at slot 3, B at slot 1, C at slot 2. A repeat of B used to move one entry at a time and
 * wrote A over C before C had moved - C's solve, grant ledger and companion number were gone, and
 * its next right answer was a first solve again. Now every scene is moved in one plan from one
 * snapshot. Checked for cycles of three, four and five scenes, with an owed grant on one of them:
 * every entry persists with its own solve, ledger and acquisition number, the owed grant is paid
 * once at its own scene, and score, XP, inventory and grant events do not change by the repeat.
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\local\service\profile_service
 * @covers     \local_stackmathgame\external\submit_answer
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class scene_permutation_test extends game_quiz_testcase {
    /** @var \stdClass The student. */
    private \stdClass $student;

    /**
     * Committed for real: the grant refuses to run inside a caller's transaction.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
    }

    /**
     * Reset the fault hook and the request superglobals.
     */
    protected function tearDown(): void {
        stash_bridge::$faultbeforeledger = null;
        unset($_POST['sesskey']);
        parent::tearDown();
    }

    /**
     * Cycle lengths.
     *
     * @return array[] Name => number of scenes in the cycle.
     */
    public static function cycles(): array {
        return ['three scenes (the re-audit case)' => [3], 'four scenes' => [4], 'five scenes' => [5]];
    }

    /**
     * The student's profile.
     *
     * @return \stdClass The profile.
     */
    private function profile(): \stdClass {
        global $DB;
        return $DB->get_record('local_stackmathgame_profile', ['userid' => $this->student->id], '*', MUST_EXIST);
    }

    /**
     * The stored entries of the fixture quiz.
     *
     * @return array Storage key => entry.
     */
    private function stored(): array {
        return profile_service::node_slots(profile_service::decode_json_field($this->profile()->progressjson), $this->fixturecmid);
    }

    /**
     * Put question n of the cycle one slot earlier, the first one last: A 1->n, B 2->1, C 3->2, ...
     *
     * @param int $n Cycle length.
     */
    private function rotate(int $n): void {
        global $DB;
        $ids = [];
        for ($slot = 1; $slot <= $n; $slot++) {
            $ids[$slot] = $DB->get_field('quiz_slots', 'id', ['quizid' => $this->fixturequizid, 'slot' => $slot]);
            $DB->set_field('quiz_slots', 'slot', -$slot, ['id' => $ids[$slot]]);
        }
        foreach ($ids as $slot => $id) {
            $DB->set_field('quiz_slots', 'slot', $slot === 1 ? $n : $slot - 1, ['id' => $id]);
        }
        $this->new_request();
    }

    /**
     * The cycle's slots and their questions.
     *
     * @param int $n Cycle length.
     * @return array Slot => qbe, slots 1..n.
     */
    private function cycle(int $n): array {
        return array_filter($this->layout(), static fn(int $slot) => $slot <= $n, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Give the design encounter mechanics, so that every first solve gets a machine and a number.
     */
    private function set_mechanics(): void {
        global $DB;
        $designid = (int)$DB->get_field('local_stackmathgame', 'designid', ['cmid' => $this->fixturecmid]);
        $seq = ['asset' => 'x', 'frames' => 2, 'fps' => 8, 'frameWidth' => 64, 'frameHeight' => 64];
        $types = ['excavator', 'plate', 'forklift', 'press', 'switchbox'];
        $machines = array_map(static fn(string $id) => ['id' => $id, 'role' => 'enemy', 'sequences' => [
            'idle' => $seq, 'action' => $seq, 'reaction' => $seq, 'tamed' => $seq, 'companion' => $seq,
        ]], $types);
        $DB->set_field('local_stackmathgame_design', 'mechanicsjson', json_encode([
            'encounters' => ['machines' => $machines, 'order' => $types],
            'companions' => ['limit' => 7],
        ]), ['id' => $designid]);
    }

    /**
     * Inventory held by the student (local path).
     *
     * @return int Total quantity.
     */
    private function held(): int {
        global $DB;
        return (int)$DB->get_field_sql(
            'SELECT SUM(quantity) FROM {local_stackmathgame_inventory} WHERE profileid = ?',
            [$this->profile()->id]
        );
    }

    /**
     * What identifies a solved scene: its question, solve, ledger, number and machine.
     *
     * @param array $entry A stored entry.
     * @return array The identifying fields.
     */
    private static function identity(array $entry): array {
        return [
            'qbe' => (int)$entry['qbe'],
            'solved' => (int)($entry['solved'] ?? 0),
            'fraction' => (float)($entry['fraction'] ?? 0),
            'solvedorder' => (int)($entry['solvedorder'] ?? 0),
            'tameseq' => (int)($entry['tameseq'] ?? 0),
            'machine' => (string)($entry['machine'] ?? ''),
            'grants' => $entry['grants'] ?? null,
        ];
    }

    /**
     * Run the queued grant retries now.
     */
    private function run_retries(): void {
        global $DB;
        $DB->set_field('task_adhoc', 'nextruntime', 0, ['classname' => '\\' . retry_stash_grant::class]);
        ob_start();
        $this->runAdhocTasks(retry_stash_grant::class);
        ob_end_clean();
    }

    /**
     * A repeat after a cyclic reorder keeps every entry, its ledger and its number (re-audit A).
     *
     * @dataProvider cycles
     * @param int $n Number of scenes in the cycle.
     */
    public function test_a_repeat_after_a_cyclic_reorder_keeps_every_scene(int $n): void {
        global $DB;
        $this->create_game_quiz($n);
        $this->set_mechanics();
        $this->student = $this->create_enrolled_student();
        if (availability::has_block_stash()) {
            $DB->set_field('block', 'visible', 0, ['name' => 'stash']);
        }
        // The cycle's scenes; the fixture's STACK question after them stays where it is.
        $before = $this->cycle($n);
        $attempt = $this->start_attempt_as($this->student);
        for ($slot = 1; $slot <= $n; $slot++) {
            if ($slot === $n) {
                // The last scene's grant fails before its ledger entry: it is owed when the quiz
                // is reordered, and the debt has to move with its scene.
                stash_bridge::$faultbeforeledger = static function (): void {
                    throw new \moodle_exception('error', 'moodle', '', null, 'injected fault before the ledger entry');
                };
            }
            $this->solve_slot($this->student, $attempt, $slot);
        }
        $this->assertDebuggingCalled();
        stash_bridge::$faultbeforeledger = null;
        $stored = $this->stored();
        $this->assertCount($n, $stored);
        $this->assertNotEmpty($stored[(string)$n]['pendinggrant']['id'] ?? '', 'The last scene owes no grant.');
        $expected = [];
        foreach ($stored as $key => $entry) {
            $this->assertNotEmpty($entry['tameseq'] ?? 0, "Scene $key has no acquisition number.");
            $expected[(int)$entry['qbe']] = self::identity($entry);
        }
        $profile = $this->profile();
        $score = (int)$profile->score;
        $xp = (int)$profile->xp;
        $held = $this->held();
        $tameseq = (int)(profile_service::decode_json_field($profile->progressjson)['tameseq'] ?? 0);
        $sink = $this->redirectEvents();

        // A from 1 to n, B from 2 to 1, C from 3 to 2, ...: B is answered again at its slot 1.
        $this->rotate($n);
        $after = $this->cycle($n);
        $this->assertSame($before[2], $after[1]);
        $this->assertSame($before[1], $after[$n]);
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, 2), 1);

        $stored = $this->stored();
        $this->assertCount($n, $stored, 'An entry was lost or duplicated.');
        foreach ($after as $slot => $qbe) {
            $entry = $stored[(string)$slot] ?? null;
            $this->assertIsArray($entry, "No entry at slot $slot after the repeat.");
            $this->assertSame($qbe, (int)$entry['qbe'], "Slot $slot holds another question's entry.");
            $want = $expected[$qbe];
            $got = self::identity($entry);
            if ($qbe === $before[$n]) {
                // The owed grant has not been retried yet: its note travelled with its scene.
                $this->assertNotEmpty($entry['pendinggrant']['id'] ?? '', 'The owed note did not move with its scene.');
            }
            $this->assertSame($want, $got, "Scene of question $qbe changed by another scene's repeat.");
        }
        $this->assertSame($score, (int)$this->profile()->score, 'Score changed by a repeat.');
        $this->assertSame($xp, (int)$this->profile()->xp, 'XP changed by a repeat.');
        $this->assertSame($held, $this->held(), 'Inventory changed by a repeat.');
        $this->assertSame($tameseq, (int)(profile_service::decode_json_field($this->profile()->progressjson)['tameseq'] ?? 0));
        $grants = array_filter($sink->get_events(), static fn($e) => $e instanceof \local_stackmathgame\event\stash_item_granted);
        $solves = array_filter($sink->get_events(), static fn($e) => $e instanceof \local_stackmathgame\event\question_solved);
        $this->assertCount(0, $grants, 'A repeat granted something.');
        $this->assertCount(0, $solves, 'A repeat counted as a first solve.');

        // The owed grant is paid once, to its own scene, at its new slot.
        $this->run_retries();
        $this->run_retries();
        $stored = $this->stored();
        $owner = (string)array_search($before[$n], $after, true);
        $this->assertNotEmpty($stored[$owner]['grants']['stash'] ?? null, 'The owed grant was not written to its own scene.');
        $this->assertEmpty($stored[$owner]['pendinggrant'] ?? null, 'The grant is still owed.');
        $this->assertSame($held + 1, $this->held(), 'The owed grant was not paid exactly once.');
        $this->assertCount(1, array_filter(
            $sink->get_events(),
            static fn($e) => $e instanceof \local_stackmathgame\event\stash_item_granted
        ));
        $sink->close();

        // Every other scene, answered again in the new layout, is still a repeat, not a first solve.
        $sink = $this->redirectEvents();
        $attempt = $this->start_attempt_as($this->student, 3);
        foreach (array_keys($after) as $slot) {
            $this->solve_slot($this->student, $attempt, $slot);
        }
        $this->assertCount(0, array_filter(
            $sink->get_events(),
            static fn($e) => $e instanceof \local_stackmathgame\event\question_solved
        ), 'A scene lost its solve and was paid again.');
        $this->assertSame($held + 1, $this->held());
        $this->assertSame($xp, (int)$this->profile()->xp);
        $sink->close();

        // After a reload: every scene solved with its mark, companions in acquisition order.
        $this->new_request();
        $profile = $this->profile();
        foreach (array_keys($after) as $slot) {
            $this->assertTrue(profile_service::is_slot_solved($profile, $slot, $this->fixturecmid), "Slot $slot not solved.");
            $this->assertSame(1.0, profile_service::get_slot_fraction($profile, $slot, $this->fixturecmid));
        }
        $view = json_decode(api::export_profile($profile, $this->fixturecmid)['progressjson'], true);
        $companions = $view['companions'] ?? [];
        $this->assertSame($n, $companions['count'] ?? 0, 'Not every tamed encounter is a companion.');
        $bynumber = [];
        foreach ($expected as $qbe => $identity) {
            $bynumber[$identity['tameseq']] = 'e' . $identity['tameseq'];
        }
        ksort($bynumber);
        $this->assertSame(array_values($bynumber), array_column($companions['tamed'], 'encounter'));
    }
}
