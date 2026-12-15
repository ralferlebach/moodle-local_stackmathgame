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
 * A scene is the question it was earned for, wherever that question sits (issue #22, #9, #21 AK03).
 *
 * Real quizzes, real attempts and the production submit path: a reorder moves progress with its
 * question, a replaced or removed question starts afresh or drops out, an attempt keeps the layout
 * it was started with without paying another question's scene, and an alternatives page pays its
 * budget once across attempts.
 *
 * Moodle's quiz editor refuses to reorder or remove slots while attempts exist; the tests change the
 * layout in the database where they need an attempt from before the change, which is the state a
 * restore, a version change or a direct edit leaves behind - the plugin must be right in it anyway.
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\local\service\profile_service
 * @covers     \local_stackmathgame\external\submit_answer
 * @covers     \local_stackmathgame\local\service\page_group_resolver
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class scene_identity_test extends game_quiz_testcase {
    /** @var \stdClass The student. */
    private \stdClass $student;

    /**
     * A running game quiz with three shortanswer questions (and the fixture's STACK question in
     * slot 4) and an enrolled student.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->create_game_quiz(3);
        // Every scene pays something, so a second payment is visible in the profile.
        for ($slot = 1; $slot <= 3; $slot++) {
            $config = flow_service::get_slot_config($this->fixturecmid, $slot);
            $config['rewards']['score'] = 10;
            $config['rewards']['xp'] = 5;
            $this->assertSame([], flow_service::save_slot_config($this->fixturecmid, $slot, $config));
        }
        $this->student = $this->create_enrolled_student();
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
     * The quiz's slot => question bank entry.
     *
     * @return array Slot => qbe.
     */
    private function layout(): array {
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
    private function swap(int $a, int $b): void {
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
    private function new_request(): void {
        foreach (['mapview', 'mapentries', 'mapsync'] as $area) {
            \cache::make_from_params(\cache_store::MODE_REQUEST, 'local_stackmathgame', $area)->purge();
        }
        \cache_helper::purge_all();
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
     * A reordered question keeps its progress; the slot it left starts afresh.
     */
    public function test_progress_follows_its_question_through_a_reorder(): void {
        $layout = $this->layout();
        $first = $this->solve_slot($this->student, $this->start_attempt_as($this->student, 1), 1);
        $this->assertTrue($first['firstsolve']);
        $this->assertSame([1 => true], profile_service::solved_slots($this->profile(), $this->fixturecmid));

        $this->swap(1, 2);
        $this->assertSame($layout[1], $this->layout()[2]);

        $profile = $this->profile();
        $this->assertSame(
            [2 => true],
            profile_service::solved_slots($profile, $this->fixturecmid),
            'Progress stayed with the slot.'
        );
        $this->assertFalse(profile_service::is_slot_solved($profile, 1, $this->fixturecmid));
        $this->assertSame(1, profile_service::build_summary($profile)['solvedcount']);
    }

    /**
     * A new attempt after the reorder does not pay the moved question again; the question now in
     * the old slot pays its own first solve.
     */
    public function test_a_new_attempt_after_a_reorder_pays_each_question_once(): void {
        global $DB;
        $first = $this->solve_slot($this->student, $this->start_attempt_as($this->student, 1), 1);
        $xp = (int)$this->profile()->xp;
        $this->assertGreaterThan(0, $xp);
        $this->assertTrue($first['firstsolve']);

        // The teacher deletes the attempts and reorders - the way the quiz editor allows it.
        $DB->delete_records('quiz_attempts', ['quiz' => $this->fixturequizid]);
        $this->swap(1, 2);

        $again = $this->start_attempt_as($this->student, 1);
        $moved = $this->solve_slot($this->student, $again, 2);
        $this->assertFalse($moved['firstsolve'], 'The moved question was paid a second time.');
        $this->assertSame($xp, (int)$this->profile()->xp);

        $other = $this->solve_slot($this->student, $again, 1);
        $this->assertTrue($other['firstsolve'], 'The question now in slot 1 inherited the solve of the old one.');
        $this->assertGreaterThan($xp, (int)$this->profile()->xp);
    }

    /**
     * An attempt started before a reorder answers in its own layout: its slot 2 is the question
     * that is in slot 1 today, and that question's scene is the one progressed - not slot 2's.
     */
    public function test_an_old_attempt_progresses_the_scene_of_its_own_question(): void {
        $old = $this->start_attempt_as($this->student, 1);
        $layout = $this->layout();
        $this->swap(1, 2);

        $result = $this->solve_slot($this->student, $old, 2);
        $this->assertTrue($result['firstsolve']);
        $profile = $this->profile();
        $this->assertSame([1 => true], profile_service::solved_slots($profile, $this->fixturecmid));
        $scenes = profile_service::scene_slots(profile_service::decode_json_field($profile->progressjson), $this->fixturecmid);
        $this->assertSame($layout[2], (int)$scenes[1]['qbe']);

        // Solving the same question in a new attempt, where it sits in slot 1, pays nothing.
        $xp = (int)$profile->xp;
        $new = $this->solve_slot($this->student, $this->start_attempt_as($this->student, 2), 1);
        $this->assertFalse($new['firstsolve']);
        $this->assertSame($xp, (int)$this->profile()->xp);
    }

    /**
     * A replaced question starts afresh; a removed slot no longer counts anywhere.
     */
    public function test_replaced_and_removed_questions(): void {
        global $DB;
        $attempt = $this->start_attempt_as($this->student, 1);
        $this->solve_slot($this->student, $attempt, 1);
        $this->solve_slot($this->student, $attempt, 3);
        $this->assertSame([1 => true, 3 => true], profile_service::solved_slots($this->profile(), $this->fixturecmid));

        // Slot 1 gets another question.
        $questiongenerator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $questiongenerator->create_question_category();
        $replacement = $questiongenerator->create_question('shortanswer', null, ['category' => $category->id]);
        $slotid = $DB->get_field('quiz_slots', 'id', ['quizid' => $this->fixturequizid, 'slot' => 1]);
        $DB->set_field(
            'question_references',
            'questionbankentryid',
            (int)$DB->get_field('question_versions', 'questionbankentryid', ['questionid' => $replacement->id]),
            ['itemid' => $slotid, 'component' => 'mod_quiz', 'questionarea' => 'slot']
        );
        // Slot 3 is removed.
        $DB->delete_records('quiz_slots', ['quizid' => $this->fixturequizid, 'slot' => 3]);
        $this->new_request();

        $profile = $this->profile();
        $this->assertSame([], profile_service::solved_slots($profile, $this->fixturecmid));
        $summary = profile_service::build_summary($profile);
        $this->assertSame(0, $summary['solvedcount'], 'A removed or replaced question still counted.');
        $this->assertSame(0, $summary['trackedslots']);
    }

    /**
     * Progress of a deleted activity is not counted, and a neighbour's is untouched.
     */
    public function test_progress_of_a_deleted_activity_does_not_count(): void {
        global $DB;
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, 1), 1);
        $profile = $this->profile();
        $this->assertSame(1, profile_service::build_summary($profile)['solvedcount']);

        $this->setAdminUser();
        course_delete_module($this->fixturecmid);
        $this->new_request();
        $after = $DB->get_record('local_stackmathgame_profile', ['id' => $profile->id], '*', MUST_EXIST);
        $this->assertSame(0, profile_service::build_summary($after)['solvedcount']);
        $this->assertSame((int)$profile->xp, (int)$after->xp, 'Earned XP was taken away.');
    }

    /**
     * An entry from before the qbe was stored counts for the question now in its slot, and the
     * upgrade step writes exactly that attribution into the data.
     */
    public function test_legacy_entries_are_attributed_to_the_current_question(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/local/stackmathgame/db/upgradelib.php');

        $profile = $this->profile();
        profile_service::apply_progress((int)$profile->id, [
            'progress' => profile_service::node_patch($this->fixturecmid, 2, ['state' => 'gradedright', 'solved' => 1]),
        ]);
        $this->assertSame([2 => true], profile_service::solved_slots($this->profile(), $this->fixturecmid));

        $report = local_stackmathgame_upgrade_backfill_scene_qbe();
        $this->assertSame(['entries' => 1, 'profiles' => 1], $report);
        $this->assertSame(['entries' => 0, 'profiles' => 0], local_stackmathgame_upgrade_backfill_scene_qbe(), 'Not idempotent.');
        $stored = profile_service::node_slots(
            profile_service::decode_json_field(
                $DB->get_field('local_stackmathgame_profile', 'progressjson', ['id' => $profile->id])
            ),
            $this->fixturecmid
        );
        $this->assertSame($this->layout()[2], (int)$stored[2]['qbe']);

        // From now on the entry follows its question.
        $this->swap(2, 3);
        $this->assertSame([3 => true], profile_service::solved_slots($this->profile(), $this->fixturecmid));
    }

    /**
     * An alternatives page leads where the node's card says, whichever alternative was drawn
     * (issue #9): the alternatives' own cards do not decide the way on.
     */
    public function test_an_alternatives_page_branches_from_the_node_card(): void {
        global $DB;
        $this->setAdminUser();
        $DB->set_field_select('quiz_slots', 'page', 1, 'quizid = ? AND slot <= 3', [$this->fixturequizid]);
        $this->new_request();
        $node = flow_service::get_slot_config($this->fixturecmid, 1);
        $node['group'] = ['mode' => slot_config_schema::GROUP_MODE_ALTERNATIVES, 'pick' => 1, 'strategy' => 'random'];
        $node['branching']['gradedright'] = ['mode' => slot_config_schema::BRANCH_MODE_SLOT, 'target' => 4];
        $this->assertSame([], flow_service::save_slot_config($this->fixturecmid, 1, $node));
        foreach ([2, 3] as $slot) {
            $card = flow_service::get_slot_config($this->fixturecmid, $slot);
            $card['branching']['gradedright'] = ['mode' => slot_config_schema::BRANCH_MODE_END];
            $this->assertSame([], flow_service::save_slot_config($this->fixturecmid, $slot, $card));
        }

        // An attempt that draws an alternative other than the node's first slot.
        $attempt = null;
        $offered = 0;
        for ($number = 1; $number < 40 && $offered < 2; $number++) {
            $DB->delete_records('quiz_attempts', ['quiz' => $this->fixturequizid, 'userid' => $this->student->id]);
            $attempt = $this->start_attempt_as($this->student, $number);
            $offered = (int)page_group_resolver::resolve($this->fixturecmid, 0, (int)$attempt->get_attemptid())['active'];
        }
        $this->assertGreaterThan(1, $offered, 'No attempt drew alternative 2 or 3.');

        $result = $this->solve_slot($this->student, $attempt, $offered);
        $this->assertTrue($result['cannext']);
        $this->assertSame('continue', $result['navigation']['action'], json_encode($result['navigation']));
        $this->assertSame(4, (int)$result['navigation']['nextslot']);
    }

    /**
     * An alternatives page is one node: a retry that hands out another alternative pays nothing
     * once the page's budget (pick) has been paid (issue #9).
     */
    public function test_an_alternatives_page_pays_its_budget_once_across_attempts(): void {
        global $DB;
        $this->setAdminUser();
        // The three shortanswer questions share a page; the fixture's STACK question (which makes
        // the game playable at all) stays on a page of its own.
        $DB->set_field_select('quiz_slots', 'page', 1, 'quizid = ? AND slot <= 3', [$this->fixturequizid]);
        $this->new_request();
        $config = flow_service::get_slot_config($this->fixturecmid, 1);
        $config['group'] = ['mode' => slot_config_schema::GROUP_MODE_ALTERNATIVES, 'pick' => 1, 'strategy' => 'random'];
        $this->assertSame([], flow_service::save_slot_config($this->fixturecmid, 1, $config));

        $first = $this->start_attempt_as($this->student, 1);
        $offered = page_group_resolver::resolve($this->fixturecmid, 0, (int)$first->get_attemptid())['active'];
        $paid = $this->solve_slot($this->student, $first, $offered);
        $this->assertTrue($paid['firstsolve']);
        $xp = (int)$this->profile()->xp;
        $score = (int)$this->profile()->score;

        // Further attempts until one hands out a different alternative.
        $other = 0;
        $attempt = null;
        for ($number = 2; $number < 40 && !$other; $number++) {
            $DB->delete_records('quiz_attempts', ['quiz' => $this->fixturequizid, 'userid' => $this->student->id]);
            $attempt = $this->start_attempt_as($this->student, $number);
            $resolved = page_group_resolver::resolve(
                $this->fixturecmid,
                0,
                (int)$attempt->get_attemptid(),
                profile_service::solved_slots($this->profile(), $this->fixturecmid)
            );
            if ($resolved['active'] && $resolved['active'] !== $offered) {
                $other = $resolved['active'];
            }
        }
        $this->assertNotSame(0, $other, 'No attempt handed out another alternative.');

        $retry = $this->solve_slot($this->student, $attempt, $other);
        $this->assertTrue($retry['cannext'], 'The retry must still let the player on.');
        $this->assertFalse($retry['firstsolve'], 'The node paid a second time.');
        $this->assertSame($xp, (int)$this->profile()->xp);
        $this->assertSame($score, (int)$this->profile()->score);
    }
}
