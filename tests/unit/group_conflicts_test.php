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
use local_stackmathgame\local\service\prerequisite_checker;
use local_stackmathgame\local\service\question_map_service;
use local_stackmathgame\local\service\slot_config_schema;
use local_stackmathgame\tests\game_quiz_testcase;

/**
 * Group settings that cannot work are shown, not silently normalised away (issue #9, L09b).
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\local\service\page_group_resolver
 * @covers     \local_stackmathgame\local\service\prerequisite_checker
 * @covers     \local_stackmathgame\output\flow_list
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class group_conflicts_test extends game_quiz_testcase {
    /**
     * Three shortanswer questions and the STACK question; slots 1-3 share page 1.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->create_game_quiz(3);
        $DB->set_field_select('quiz_slots', 'page', 1, 'quizid = ? AND slot <= 3', [$this->fixturequizid]);
        $this->new_request();
    }

    /**
     * Set a slot's group.
     *
     * @param int $slot The slot.
     * @param array $group The group setting.
     */
    private function group(int $slot, array $group): void {
        $card = flow_service::get_slot_config($this->fixturecmid, $slot);
        $card['group'] = $group + ['strategy' => 'random', 'pick' => 1];
        $this->assertSame([], flow_service::save_slot_config($this->fixturecmid, $slot, $card));
        $this->new_request();
    }

    /**
     * The conflict codes, by slot.
     *
     * @return array code:slot strings.
     */
    private function codes(): array {
        $codes = array_map(
            static fn(array $c): string => $c['code'] . ':' . $c['slot'],
            page_group_resolver::conflicts($this->fixturecmid)
        );
        sort($codes);
        return $codes;
    }

    /**
     * A valid STACK-free layout without groups has nothing to report but its question types.
     */
    public function test_a_page_of_scenes_reports_nothing(): void {
        $this->assertSame([], $this->codes());
        $check = array_values(array_filter(
            prerequisite_checker::check($this->fixturecmid),
            static fn($c) => $c['key'] === 'groups'
        ))[0];
        $this->assertSame(prerequisite_checker::STATUS_OK, $check['status']);
    }

    /**
     * Every rule: a pick beyond the page, members that are no STACK questions, a member's own group
     * setting, a group of one, a branch to a variant - and an unknown mode, stored directly.
     */
    public function test_each_conflict_is_reported(): void {
        global $DB;
        $this->group(1, ['mode' => slot_config_schema::GROUP_MODE_ALTERNATIVES, 'pick' => 5]);
        $this->group(2, ['mode' => slot_config_schema::GROUP_MODE_QUEST]);
        $this->group(4, ['mode' => slot_config_schema::GROUP_MODE_QUEST]);
        $card = flow_service::get_slot_config($this->fixturecmid, 4);
        $card['branching']['gradedright'] = ['mode' => slot_config_schema::BRANCH_MODE_SLOT, 'target' => 3];
        $this->assertSame([], flow_service::save_slot_config($this->fixturecmid, 4, $card));
        $this->new_request();

        $this->assertSame(
            ['ignored:2', 'pick:1', 'qtype:1', 'qtype:2', 'qtype:3', 'single:4', 'target:4'],
            $this->codes()
        );
        $check = array_values(array_filter(
            prerequisite_checker::check($this->fixturecmid),
            static fn($c) => $c['key'] === 'groups'
        ))[0];
        $this->assertSame(prerequisite_checker::STATUS_WARNING, $check['status']);
        $this->assertStringContainsString('slot 3', $check['message']);

        // An unknown mode is played as scenes - and said so.
        $row = $DB->get_record('local_stackmathgame_questionmap', ['cmid' => $this->fixturecmid, 'slotnumber' => 1]);
        $raw = json_decode($row->configjson, true);
        $raw['group']['mode'] = 'bogus';
        $DB->set_field('local_stackmathgame_questionmap', 'configjson', json_encode($raw), ['id' => $row->id]);
        $this->new_request();
        $this->assertSame(slot_config_schema::GROUP_MODE_SCENES, page_group_resolver::resolve($this->fixturecmid, 0, 1)['mode']);
        $this->assertContains('mode:1', $this->codes());
    }

    /**
     * After a regroup the conflict is visible in the flow list, and the members carry their
     * group's label.
     */
    public function test_the_flow_list_shows_groups_and_conflicts(): void {
        global $DB, $PAGE;
        $this->group(1, ['mode' => slot_config_schema::GROUP_MODE_ALTERNATIVES, 'pick' => 1]);
        $data = (new \local_stackmathgame\output\flow_list($this->fixturecmid))->export_for_template($PAGE->get_renderer('core'));
        $labels = array_column($data['rows'], 'grouplabel', 'slotnumber');
        $this->assertSame('Alternatives: 1 of 3', $labels[1]);
        $this->assertSame('Alternatives: 1 of 3', $labels[3]);
        $this->assertSame('', $labels[4]);

        // The teacher moves slot 1 onto a page of its own; the sync keeps its card.
        $DB->set_field('quiz_slots', 'page', 1, ['quizid' => $this->fixturequizid, 'slot' => 1]);
        $DB->set_field_select('quiz_slots', 'page', 2, 'quizid = ? AND slot IN (2, 3)', [$this->fixturequizid]);
        $DB->set_field('quiz_slots', 'page', 3, ['quizid' => $this->fixturequizid, 'slot' => 4]);
        question_map_service::ensure_for_cmid($this->fixturecmid);
        $this->new_request();
        $data = (new \local_stackmathgame\output\flow_list($this->fixturecmid))->export_for_template($PAGE->get_renderer('core'));
        $this->assertTrue($data['hasgroupconflicts']);
        $this->assertNotEmpty(array_filter($data['groupconflicts'], static fn($m) => strpos($m, 'Slot 1') === 0));
        $this->assertSame('Scene 1 of 2 on this page', array_column($data['rows'], 'grouplabel', 'slotnumber')[2]);
    }
}
