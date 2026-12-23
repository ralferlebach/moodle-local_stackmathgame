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
use local_stackmathgame\game\quiz_configurator;
use local_stackmathgame\local\service\flow_service;
use local_stackmathgame\local\service\question_map_service;
use local_stackmathgame\local\service\slot_config_schema;

/**
 * Unit tests for the game flow authoring service (issue #1).
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\local\service\flow_service
 * @covers     \local_stackmathgame\local\service\slot_config_schema
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class flow_service_test extends advanced_testcase {
    /** @var \stdClass The course record. */
    private \stdClass $course;
    /** @var \stdClass The quiz record. */
    private \stdClass $quiz;
    /** @var int The course-module ID. */
    private int $cmid;

    /**
     * Build a three-slot quiz with the game enabled.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->quiz = $generator->create_module('quiz', [
            'course' => $this->course->id,
            'preferredbehaviour' => 'stackmathgame',
            'questionsperpage' => 1,
        ]);
        $this->cmid = (int)get_coursemodule_from_instance(
            'quiz',
            $this->quiz->id,
            $this->course->id,
            false,
            MUST_EXIST
        )->id;

        $this->add_questions(3);
        quiz_configurator::ensure_default($this->cmid);
        question_map_service::ensure_for_cmid($this->cmid);
    }

    /**
     * Add short-answer questions to the quiz.
     *
     * @param int $count How many to add.
     * @return void
     */
    private function add_questions(int $count): void {
        /** @var \core_question_generator $questiongenerator */
        $questiongenerator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $questiongenerator->create_question_category();
        for ($i = 0; $i < $count; $i++) {
            $question = $questiongenerator->create_question('shortanswer', null, [
                'category' => $category->id,
                'name' => 'Question ' . ($i + 1),
            ]);
            quiz_add_quiz_question($question->id, $this->quiz);
        }
    }

    /**
     * A freshly mapped quiz produces one usable direction card per slot.
     */
    public function test_slots_start_with_a_default_card(): void {
        $slots = flow_service::get_slots($this->cmid);

        $this->assertCount(3, $slots);
        foreach ($slots as $slotnumber => $slot) {
            $this->assertSame($slotnumber, $slot['slotnumber']);
            $this->assertNotEmpty($slot['questionname']);
            $this->assertSame('shortanswer', $slot['qtype']);
            $this->assertFalse($slot['isstack']);
            $this->assertSame(
                slot_config_schema::SCENE_TYPE_CHALLENGE,
                $slot['config']['scene']['type']
            );
            $this->assertSame(
                slot_config_schema::BRANCH_MODE_LINEAR,
                $slot['config']['branching']['gradedright']['mode']
            );
        }
    }

    /**
     * A valid card is stored and reads back unchanged.
     */
    public function test_saving_a_card_round_trips(): void {
        $config = slot_config_schema::defaults(slot_config_schema::SCENE_TYPE_BOSS);
        $config['narrative']['intro'] = 'The dragon stirs.';
        $config['rewards']['xp'] = 50;
        $config['branching']['gradedright'] = ['mode' => slot_config_schema::BRANCH_MODE_SLOT, 'target' => 3];

        $this->assertSame([], flow_service::save_slot_config($this->cmid, 1, $config));

        $stored = flow_service::get_slot_config($this->cmid, 1);
        $this->assertSame(slot_config_schema::SCENE_TYPE_BOSS, $stored['scene']['type']);
        $this->assertSame('The dragon stirs.', $stored['narrative']['intro']);
        $this->assertSame(50, $stored['rewards']['xp']);
        $this->assertSame(3, $stored['branching']['gradedright']['target']);
    }

    /**
     * A jump to a slot that does not exist is refused, and nothing is written.
     *
     * Refusing without writing matters more than refusing: a half-applied card would leave the
     * quiz in a state the teacher never chose.
     */
    public function test_invalid_branch_target_is_refused(): void {
        $config = slot_config_schema::defaults();
        $config['branching']['gradedright'] = ['mode' => slot_config_schema::BRANCH_MODE_SLOT, 'target' => 99];

        $errors = flow_service::save_slot_config($this->cmid, 1, $config);
        $this->assertNotEmpty($errors);

        $stored = flow_service::get_slot_config($this->cmid, 1);
        $this->assertSame(
            slot_config_schema::BRANCH_MODE_LINEAR,
            $stored['branching']['gradedright']['mode']
        );
    }

    /**
     * An invalid scene type is refused.
     */
    public function test_invalid_scene_type_is_refused(): void {
        $config = slot_config_schema::defaults();
        $config['scene']['type'] = 'dragonfight';

        $this->assertNotEmpty(flow_service::save_slot_config($this->cmid, 1, $config));
    }

    /**
     * Writing to a slot the quiz does not have is refused.
     */
    public function test_unknown_slot_is_refused(): void {
        $this->assertNotEmpty(
            flow_service::save_slot_config($this->cmid, 99, slot_config_schema::defaults())
        );
    }

    /**
     * Rebuilding the question map keeps existing cards.
     *
     * This is the criterion that protects a teacher's work: a rebuild runs whenever the flow
     * page is opened, so if it reset configuration, authoring would be impossible.
     */
    public function test_rebuild_preserves_existing_cards(): void {
        $config = slot_config_schema::defaults(slot_config_schema::SCENE_TYPE_MINIBOSS);
        $config['narrative']['success'] = 'Well fought.';
        $config['rewards']['score'] = 7;
        flow_service::save_slot_config($this->cmid, 2, $config);

        question_map_service::ensure_for_cmid($this->cmid);
        question_map_service::ensure_for_cmid($this->cmid);

        $stored = flow_service::get_slot_config($this->cmid, 2);
        $this->assertSame(slot_config_schema::SCENE_TYPE_MINIBOSS, $stored['scene']['type']);
        $this->assertSame('Well fought.', $stored['narrative']['success']);
        $this->assertSame(7, $stored['rewards']['score']);
    }

    /**
     * Bulk apply changes only the sections it was given.
     *
     * Setting a scene type across twenty slots must not wipe twenty narratives, which is what
     * a whole-config overwrite would do.
     */
    public function test_bulk_apply_is_partial(): void {
        $config = slot_config_schema::defaults();
        $config['narrative']['intro'] = 'Keep me.';
        flow_service::save_slot_config($this->cmid, 1, $config);

        $results = flow_service::apply_to_slots($this->cmid, [1, 2], [
            'scene' => ['type' => slot_config_schema::SCENE_TYPE_BOSS],
        ]);
        $this->assertSame([], $results[1]);
        $this->assertSame([], $results[2]);

        $stored = flow_service::get_slot_config($this->cmid, 1);
        $this->assertSame(slot_config_schema::SCENE_TYPE_BOSS, $stored['scene']['type']);
        $this->assertSame('Keep me.', $stored['narrative']['intro']);
    }

    /**
     * A default linear quiz has no unreachable slots and no dead ends.
     */
    public function test_default_flow_is_clean(): void {
        $analysis = flow_service::analyse_reachability($this->cmid);

        $this->assertSame([], $analysis['unreachable']);
        $this->assertSame([], $analysis['deadends']);
    }

    /**
     * A slot skipped by every branch is reported as unreachable.
     *
     * No single card is wrong here - each is valid on its own. Only the graph shows it, which is
     * exactly why the analysis exists.
     */
    public function test_skipped_slot_is_reported_unreachable(): void {
        foreach (
            [slot_config_schema::OUTCOME_GRADEDRIGHT, slot_config_schema::OUTCOME_COMPLETE,
            slot_config_schema::OUTCOME_DEFAULT] as $outcome
        ) {
            $config = flow_service::get_slot_config($this->cmid, 1);
            $config['branching'][$outcome] = ['mode' => slot_config_schema::BRANCH_MODE_SLOT, 'target' => 3];
            flow_service::save_slot_config($this->cmid, 1, $config);
        }

        $analysis = flow_service::analyse_reachability($this->cmid);
        $this->assertSame([2], $analysis['unreachable']);
    }

    /**
     * The last slot under linear branching is an ending, not a dead end.
     *
     * Reporting it would make the warning fire on every correctly configured quiz, and a warning
     * that always fires is one nobody reads.
     */
    public function test_last_slot_is_not_a_dead_end(): void {
        $this->assertNotContains(3, flow_service::analyse_reachability($this->cmid)['deadends']);
    }

    /**
     * Removing a question from the quiz removes its card.
     */
    public function test_removed_slot_leaves_no_orphan(): void {
        global $DB;

        question_map_service::ensure_for_cmid($this->cmid);
        $this->assertSame(3, $DB->count_records('local_stackmathgame_questionmap', ['cmid' => $this->cmid]));

        $slots = $DB->get_records('quiz_slots', ['quizid' => $this->quiz->id], 'slot DESC', '*', 0, 1);
        $last = reset($slots);
        $DB->delete_records('quiz_slots', ['id' => $last->id]);

        // The flow list shows the quiz as it is now, and reading it writes nothing (issue #27).
        $remaining = flow_service::get_slots($this->cmid);
        $this->assertCount(2, $remaining);
        $this->assertSame(3, $DB->count_records('local_stackmathgame_questionmap', ['cmid' => $this->cmid]));

        // The explicit synchronisation - or the quiz's own change event - removes the orphan.
        question_map_service::ensure_for_cmid($this->cmid);
        $this->assertSame(2, $DB->count_records('local_stackmathgame_questionmap', ['cmid' => $this->cmid]));
    }
    /**
     * A stash reward round-trips through the direction card.
     *
     * It used to live in a second per-slot list on the game settings form - which never rendered,
     * because the page did not supply the item list, and whose save method had no caller outside
     * its own tests. It is per-slot game configuration, so it belongs in configjson with the
     * other rewards.
     */
    public function test_stash_reward_round_trips(): void {
        global $DB;

        if (!\local_stackmathgame\local\integration\availability::has_block_stash()) {
            $this->markTestSkipped('block_stash is not installed: a stash reward cannot be configured.');
        }
        // A real item of the quiz's own course: the save refuses any other (issue #24).
        $courseid = (int)$DB->get_field('course_modules', 'course', ['id' => $this->cmid]);
        $stashid = $DB->insert_record('block_stash', (object)['courseid' => $courseid, 'timecreated' => time(),
            'timemodified' => time()]);
        $itemid = (int)$DB->insert_record('block_stash_items', (object)['stashid' => $stashid, 'name' => 'Gem',
            'detail' => '', 'detailformat' => FORMAT_HTML, 'amounttopickup' => 0, 'timecreated' => time(),
            'timemodified' => time()]);
        $config = flow_service::get_slot_config($this->cmid, 1);
        $config['rewards']['stash'] = ['itemid' => $itemid, 'quantity' => 3];

        $this->assertSame([], flow_service::save_slot_config($this->cmid, 1, $config));

        $stored = flow_service::get_slot_config($this->cmid, 1);
        $this->assertSame($itemid, $stored['rewards']['stash']['itemid']);
        $this->assertSame(3, $stored['rewards']['stash']['quantity']);
    }

    /**
     * A slot with no stash reward reads back as "no item" rather than as a missing key.
     *
     * The bridge treats itemid 0 as "award nothing", so the default has to be present and
     * numeric - an absent key would make every unconfigured slot a special case.
     */
    public function test_stash_defaults_are_present(): void {
        $stash = flow_service::get_slot_config($this->cmid, 2)['rewards']['stash'];

        $this->assertSame(0, $stash['itemid']);
        $this->assertSame(1, $stash['quantity']);
    }

    /**
     * A quantity below one is corrected rather than stored.
     *
     * Awarding zero of an item is not a thing block_stash can do, and a negative quantity would
     * take items away from a player who just solved a scene.
     */
    public function test_stash_quantity_is_clamped(): void {
        // Checked on the schema the save runs through: the save itself also checks the item
        // against the course's stash (issue #24), which is not what this test is about.
        $config = flow_service::get_slot_config($this->cmid, 1);
        $config['rewards']['stash'] = ['itemid' => 4, 'quantity' => -5];
        $normalised = \local_stackmathgame\local\service\slot_config_schema::parse(json_encode($config));

        $this->assertSame(1, $normalised['rewards']['stash']['quantity']);
    }
    /**
     * A quiz without section headings is one unnamed level.
     *
     * Moodle always creates a section starting at slot 1, usually with no heading. Treating that
     * as a level called "" would put an empty title above every flow list.
     */
    public function test_a_plain_quiz_is_one_level(): void {
        $structure = flow_service::get_structure($this->cmid);

        $this->assertCount(1, $structure);
        $this->assertSame('', $structure[0]['heading']);
        $this->assertCount(3, $structure[0]['pages']);
    }

    /**
     * A section heading starts a new level, and the following slots belong to it.
     */
    public function test_a_section_heading_starts_a_level(): void {
        global $DB;

        $DB->insert_record('quiz_sections', (object)[
            'quizid' => $this->quiz->id,
            'firstslot' => 2,
            'heading' => 'The forest',
            'shufflequestions' => 0,
        ]);

        $structure = flow_service::get_structure($this->cmid);

        $this->assertCount(2, $structure);
        $this->assertSame('The forest', $structure[1]['heading']);
        $this->assertSame(2, $structure[1]['firstslot']);
        // The first level must survive the second one being added (issue #9: a reference bug
        // overwrote it, so slot 1 disappeared from the structure).
        $this->assertSame('', $structure[0]['heading']);
        $this->assertSame(1, $structure[0]['firstslot']);
        $this->assertSame([[1]], array_values($structure[0]['pages']));
        $this->assertSame([[2], [3]], array_values($structure[1]['pages']));
    }

    /**
     * Three sections give three levels, each with exactly its own slots.
     */
    public function test_every_level_keeps_its_own_slots(): void {
        global $DB;

        foreach ([2 => 'The forest', 3 => 'The mountains'] as $firstslot => $heading) {
            $DB->insert_record('quiz_sections', (object)[
                'quizid' => $this->quiz->id,
                'firstslot' => $firstslot,
                'heading' => $heading,
                'shufflequestions' => 0,
            ]);
        }

        $structure = flow_service::get_structure($this->cmid);

        $this->assertSame(['', 'The forest', 'The mountains'], array_column($structure, 'heading'));
        $this->assertSame([1, 2, 3], array_column($structure, 'firstslot'));
        $level = flow_service::level_for_slot($this->cmid, 3);
        $this->assertSame('The mountains', $level['heading']);
        $this->assertTrue($level['isfirst']);
        $this->assertSame('', flow_service::level_for_slot($this->cmid, 1)['heading']);
    }

    /**
     * A page with one question each is not reported as crowded.
     */
    public function test_single_question_pages_are_not_crowded(): void {
        $this->assertSame([], flow_service::get_crowded_pages($this->cmid));
    }

    /**
     * A page holding several questions is reported.
     *
     * The branch resolver navigates between pages, so the questions after the first on a page are
     * never played. Naming them is the point: silently skipping a teacher's questions is worse
     * than saying the game cannot use them yet.
     */
    public function test_a_shared_page_is_reported(): void {
        global $DB;

        // Put slots 2 and 3 on the same page as each other.
        $DB->set_field('quiz_slots', 'page', 2, ['quizid' => $this->quiz->id, 'slot' => 3]);

        $crowded = flow_service::get_crowded_pages($this->cmid);

        $this->assertNotEmpty($crowded);
        $this->assertSame([2, 3], reset($crowded));
    }
}
