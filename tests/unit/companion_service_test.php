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
use local_stackmathgame\local\service\companion_service;
use local_stackmathgame\local\service\profile_service;
use local_stackmathgame\tests\game_quiz_testcase;

/**
 * Tamed encounters and companions come from the server's record of solved scenes (issue #30, L30a).
 *
 * Nine scenes, five machine types (so types repeat), through the production submit path: wrong
 * and partial answers tame nothing, the order is the order of first solves, the last n (3, 5, 7)
 * walk with the hero, a repeat or a new attempt adds nothing, another course's quiz has its own,
 * and a reorder keeps each encounter with its question and its machine.
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\local\service\companion_service
 * @covers     \local_stackmathgame\external\api
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class companion_service_test extends game_quiz_testcase {
    /** @var string[] The machine types. */
    private const TYPES = ['excavator', 'plate', 'forklift', 'press', 'switchbox'];

    /** @var \stdClass The student. */
    private \stdClass $student;

    /**
     * Nine shortanswer scenes and the STACK question, a design with encounters, a student.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->create_game_quiz(9);
        $designid = (int)$DB->get_field('local_stackmathgame', 'designid', ['cmid' => $this->fixturecmid]);
        $this->set_mechanics($designid, 5);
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
     * Give a design encounter mechanics with a companion limit.
     *
     * @param int $designid The design.
     * @param int $limit The limit.
     */
    private function set_mechanics(int $designid, int $limit): void {
        global $DB;
        $seq = ['asset' => 'x', 'frames' => 2, 'fps' => 8, 'frameWidth' => 64, 'frameHeight' => 64];
        $machines = array_map(static fn(string $id) => ['id' => $id, 'role' => 'enemy', 'sequences' => [
            'idle' => $seq, 'action' => $seq, 'reaction' => $seq, 'tamed' => $seq, 'companion' => $seq,
        ]], self::TYPES);
        $DB->set_field('local_stackmathgame_design', 'mechanicsjson', json_encode([
            'encounters' => ['machines' => $machines, 'order' => self::TYPES],
            'companions' => ['limit' => $limit],
            'stages' => [['id' => 'beginner', 'minsolved' => 0], ['id' => 'advanced', 'minsolved' => 3],
                ['id' => 'expert', 'minsolved' => 6]],
        ]), ['id' => $designid]);
    }

    /**
     * The companion state as the browser receives it.
     *
     * @param int $cmid The activity.
     * @param \stdClass|null $user The player (default: the student).
     * @return array The state.
     */
    private function companions(int $cmid, ?\stdClass $user = null): array {
        $user = $user ?? $this->student;
        $quizid = (int)get_coursemodule_from_id('quiz', $cmid)->instance;
        $profile = profile_service::get_or_create_for_quiz((int)$user->id, $quizid);
        $view = json_decode(api::export_profile($profile, $cmid)['progressjson'], true);
        return $view['companions'] ?? [];
    }

    /**
     * Nine encounters in a chosen order, with wrong and partial answers between; limits 3, 5 and 7.
     */
    public function test_nine_encounters_wrong_and_partial_answers_and_the_last_n(): void {
        global $DB;
        $attempt = $this->start_attempt_as($this->student);
        $order = [5, 2, 9, 1, 7, 3, 8, 4, 6];
        $this->answer_slot($this->student, $attempt, 5, 'cat');
        $this->answer_slot($this->student, $attempt, 2, 'toad');
        $this->assertSame(0, $this->companions($this->fixturecmid)['count'], 'A wrong or partial answer tamed a machine.');

        // Slots 5 and 2 were answered in this attempt already; they are solved in the next one.
        $next = $this->start_attempt_as($this->student, 2);
        foreach ($order as $slot) {
            $this->assertTrue($this->solve_slot($this->student, $next, $slot)['cannext']);
            usleep(2000);
        }
        $state = $this->companions($this->fixturecmid);
        $this->assertSame(9, $state['count']);
        $this->assertSame($order, array_column($state['tamed'], 'slot'), 'Not in the order of first solves.');
        $this->assertCount(9, array_unique(array_column($state['tamed'], 'encounter')));
        // Machine types repeat: slot n shows TYPES[(n - 1) % 5].
        foreach ($state['tamed'] as $tamed) {
            $this->assertSame(self::TYPES[($tamed['slot'] - 1) % 5], $tamed['machine']);
        }
        $this->assertSame([9, 4], array_values(array_column(
            array_filter($state['tamed'], static fn($t) => $t['machine'] === 'press'),
            'slot'
        )));
        $this->assertSame([7, 3, 8, 4, 6], array_column($state['visible'], 'slot'), 'Limit 5: not the last five.');
        $this->assertSame('expert', $state['stage']);

        $designid = (int)$DB->get_field('local_stackmathgame', 'designid', ['cmid' => $this->fixturecmid]);
        foreach ([3 => [4, 6], 7 => [1, 7, 3, 8, 4, 6]] as $limit => $tail) {
            $this->set_mechanics($designid, $limit);
            $state = $this->companions($this->fixturecmid);
            $this->assertSame($limit, $state['limit']);
            $this->assertSame(array_slice($order, -$limit), array_column($state['visible'], 'slot'));
            $this->assertSame($tail, array_slice(array_column($state['visible'], 'slot'), -count($tail)));
        }
    }

    /**
     * A repeat, a new attempt and a reorder add nothing and move nothing.
     */
    public function test_repeats_new_attempts_and_a_reorder_keep_the_encounters(): void {
        $attempt = $this->start_attempt_as($this->student);
        foreach ([1, 2, 3] as $slot) {
            $this->solve_slot($this->student, $attempt, $slot);
            usleep(2000);
        }
        $before = $this->companions($this->fixturecmid);
        $this->assertSame([1, 2, 3], array_column($before['tamed'], 'slot'));

        // A new attempt solves the same scenes again, in another order.
        $again = $this->start_attempt_as($this->student, 2);
        foreach ([3, 1] as $slot) {
            $this->assertFalse($this->solve_slot($this->student, $again, $slot)['firstsolve']);
        }
        $after = $this->companions($this->fixturecmid);
        $this->assertSame($before['tamed'], $after['tamed'], 'A repeat changed the encounters.');

        // The teacher swaps slots 1 and 2: each encounter goes with its question and keeps its machine.
        $this->setAdminUser();
        $this->swap(1, 2);
        $moved = $this->companions($this->fixturecmid);
        $this->assertSame(array_column($before['tamed'], 'encounter'), array_column($moved['tamed'], 'encounter'));
        $this->assertSame(array_column($before['tamed'], 'machine'), array_column($moved['tamed'], 'machine'));
        $this->assertSame([2, 1, 3], array_column($moved['tamed'], 'slot'));
    }

    /**
     * Another course's quiz of the same campaign has its own encounters.
     */
    public function test_another_course_has_its_own_encounters(): void {
        global $DB;
        $this->solve_slot($this->student, $this->start_attempt_as($this->student), 1);
        $first = $this->fixturecmid;
        $firstquiz = $this->fixturequizid;
        $labelid = (int)$DB->get_field('local_stackmathgame', 'labelid', ['cmid' => $first]);

        $this->setAdminUser();
        $this->create_game_quiz(3);
        $DB->set_field('local_stackmathgame', 'labelid', $labelid, ['cmid' => $this->fixturecmid]);
        $this->getDataGenerator()->enrol_user($this->student->id, $this->fixturecourse->id, 'student');
        $this->assertNotSame($first, $this->fixturecmid);
        $this->assertSame(0, $this->companions($this->fixturecmid)['count'], 'The other course shows this quiz\'s companions.');
        $this->assertSame(1, $this->companions($first)['count']);
        $this->assertNotSame($firstquiz, $this->fixturequizid);
    }

    /**
     * A legacy design (no encounters) sends no companion state.
     */
    public function test_a_legacy_design_sends_nothing(): void {
        global $DB;
        $designid = (int)$DB->get_field('local_stackmathgame', 'designid', ['cmid' => $this->fixturecmid]);
        $DB->set_field('local_stackmathgame_design', 'mechanicsjson', '{"mode":"rpg","version":1}', ['id' => $designid]);
        $this->solve_slot($this->student, $this->start_attempt_as($this->student), 1);
        $this->assertSame([], $this->companions($this->fixturecmid));
        $this->assertNull(companion_service::mechanics_for($this->fixturecmid));
    }
}
