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
use local_stackmathgame\local\service\question_map_service;
use local_stackmathgame\tests\game_quiz_testcase;

/**
 * A direction card stays with its question when the quiz is reorganised (issue #1, #22 AK03).
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\local\service\question_map_service
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class cards_follow_questions_test extends game_quiz_testcase {
    /**
     * Three scenes with distinguishable cards; scene 2 jumps to scene 3 on a correct answer.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->create_game_quiz(3);
        foreach ([1 => 11, 2 => 22, 3 => 33] as $slot => $score) {
            $card = flow_service::get_slot_config($this->fixturecmid, $slot);
            $card['rewards']['score'] = $score;
            if ($slot === 2) {
                $card['branching']['gradedright'] = ['mode' => 'slot', 'target' => 3];
            }
            $this->assertSame([], flow_service::save_slot_config($this->fixturecmid, $slot, $card));
        }
    }

    /**
     * The score of the card on a slot.
     *
     * @param int $slot The slot.
     * @return int The configured score.
     */
    private function score(int $slot): int {
        return (int)flow_service::get_slot_config($this->fixturecmid, $slot)['rewards']['score'];
    }

    /**
     * Removing the first question moves the others' cards - and the jump target - up with them.
     */
    public function test_removing_a_question(): void {
        $structure = \mod_quiz\structure::create_for_quiz(\mod_quiz\quiz_settings::create($this->fixturequizid));
        $structure->remove_slot(1);
        question_map_service::ensure_for_cmid($this->fixturecmid);
        question_map_service::reset_request_cache();

        $this->assertSame(22, $this->score(1));
        $this->assertSame(33, $this->score(2));
        $this->assertSame(
            2,
            (int)flow_service::get_slot_config($this->fixturecmid, 1)['branching']['gradedright']['target'],
            'The jump still points at the old slot number.'
        );
    }

    /**
     * A question new to the quiz gets the default card, not the card of whatever sat there.
     */
    public function test_a_new_question_gets_a_new_card(): void {
        $structure = \mod_quiz\structure::create_for_quiz(\mod_quiz\quiz_settings::create($this->fixturequizid));
        $structure->remove_slot(3);
        $question = $this->getDataGenerator()->get_plugin_generator('core_question')->create_question(
            'shortanswer',
            null,
            ['category' => $this->getDataGenerator()->get_plugin_generator('core_question')->create_question_category()->id]
        );
        quiz_add_quiz_question($question->id, \mod_quiz\quiz_settings::create($this->fixturequizid)->get_quiz());
        question_map_service::ensure_for_cmid($this->fixturecmid);

        $this->assertSame(11, $this->score(1));
        $this->assertSame(22, $this->score(2));
        $this->assertSame(0, $this->score(3), 'The new question inherited the removed question\'s card.');
    }
}
