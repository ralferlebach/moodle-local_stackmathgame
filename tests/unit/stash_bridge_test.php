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
use local_stackmathgame\local\integration\availability;
use local_stackmathgame\local\integration\stash_bridge;

/**
 * Tests for stash_bridge.
 *
 * Three scenarios:
 *   A) block_stash NOT installed: falls back to local inventory silently.
 *   B) block_stash installed, no mapping: falls back to local inventory.
 *   C) block_stash installed, mapping present: awards real stash item.
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\local\integration\stash_bridge
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class stash_bridge_test extends advanced_testcase {
    /**
     * Switch an integration block off, as an administrator does under Manage blocks: for the
     * plugin, an installed but disabled block is the same as an absent one (availability).
     *
     * @param string $name The block name (xp, stash).
     */
    private function switch_block_off(string $name): void {
        global $DB;
        $this->resetAfterTest();
        $DB->set_field('block', 'visible', 0, ['name' => $name]);
    }

    /**
     * Build a minimal profile object for testing.
     *
     * @param int $userid
     * @return \stdClass
     */
    private function make_profile(int $userid): \stdClass {
        // A stored profile: a grant is recorded in the profile it pays into (the once-only ledger),
        // so a profile that exists only in memory cannot receive one.
        $this->resetAfterTest();
        $labelid = \local_stackmathgame\game\quiz_configurator::ensure_default_label();
        return \local_stackmathgame\local\service\profile_service::get_or_create($userid, $labelid);
    }

    /**
     * Give a quiz real questions and record a solved scene for one of them in a profile.
     *
     * A grant follows a solve: grant_once() checks that the scene still exists, is still that
     * question and is solved (issue #24), so a fixture has to provide exactly that.
     *
     * @param \stdClass $profile The profile.
     * @param \stdClass $quiz The quiz (create_module() result).
     * @param int $slots How many questions the quiz gets.
     * @param int $slot The slot solved.
     * @return int The question bank entry of the solved slot.
     */
    private function solved_scene(\stdClass $profile, \stdClass $quiz, int $slots, int $slot): int {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $questiongenerator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $questiongenerator->create_question_category();
        for ($i = 0; $i < $slots; $i++) {
            quiz_add_quiz_question(
                $questiongenerator->create_question('shortanswer', null, ['category' => $category->id])->id,
                $quiz
            );
        }
        $qbe = (int)$DB->get_field_sql(
            "SELECT qr.questionbankentryid
               FROM {quiz_slots} qs
               JOIN {question_references} qr ON qr.itemid = qs.id AND qr.component = 'mod_quiz' AND qr.questionarea = 'slot'
              WHERE qs.quizid = :quizid AND qs.slot = :slot",
            ['quizid' => $quiz->id, 'slot' => $slot]
        );
        \local_stackmathgame\local\service\profile_service::apply_progress((int)$profile->id, [
            'progress' => \local_stackmathgame\local\service\profile_service::node_patch(
                (int)$quiz->cmid,
                $slot,
                ['state' => 'gradedright', 'solved' => 1, 'fraction' => 1.0, 'qbe' => $qbe]
            ),
        ]);
        return $qbe;
    }

    /**
     * Without block_stash, dispatch skips when not solved.
     */
    public function test_dispatch_skips_when_not_solved_no_stash(): void {
        $this->switch_block_off('stash');
        $profile = $this->make_profile(2);
        $result = stash_bridge::dispatch(
            $profile,
            10,
            1,
            3,
            [],
            ['solved' => false, 'score' => 0, 'xp' => 0]
        );
        $this->assertFalse($result['dispatched']);
        $this->assertFalse($result['stash']);
    }

    /**
     * Without block_stash, a solved slot writes to local inventory.
     *
     * @group local_stackmathgame_db
     */
    public function test_dispatch_writes_local_inventory_without_block_stash(): void {
        global $DB;
        $this->switch_block_off('stash');
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $profile = $this->make_profile((int)$user->id);

        $result = stash_bridge::dispatch(
            $profile,
            10,
            1,
            3,
            [],
            ['solved' => true, 'firstsolve' => true, 'score' => 10, 'xp' => 5]
        );

        $this->assertTrue($result['dispatched']);
        $this->assertFalse($result['stash']);
        $this->assertStringStartsWith('smg_q', $result['itemkey']);

        $record = $DB->get_record(
            'local_stackmathgame_inventory',
            ['profileid' => $profile->id, 'itemkey' => $result['itemkey']]
        );
        $this->assertNotFalse($record);
        $this->assertSame(1, (int)$record->quantity);
    }

    /**
     * Without block_stash, only the first solve grants: a repeat (solved, not firstsolve) does not.
     *
     * @group local_stackmathgame_db
     */
    public function test_dispatch_grants_local_inventory_once(): void {
        global $DB;
        $this->switch_block_off('stash');
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $profile = $this->make_profile((int)$user->id);
        stash_bridge::dispatch($profile, 10, 1, 3, [], ['solved' => true, 'firstsolve' => true, 'score' => 10, 'xp' => 5]);
        stash_bridge::dispatch($profile, 10, 1, 3, [], ['solved' => true, 'firstsolve' => false, 'score' => 0, 'xp' => 0]);

        $record = $DB->get_record(
            'local_stackmathgame_inventory',
            ['profileid' => $profile->id, 'itemkey' => 'smg_q10_slot_3']
        );
        $this->assertSame(1, (int)$record->quantity, 'A repeat of a solved scene paid the item again.');
    }

    /**
     * The stash_item_granted event fires even on local inventory fallback.
     *
     * @group local_stackmathgame_db
     */
    public function test_event_fires_on_local_inventory_dispatch(): void {
        $this->switch_block_off('stash');
        $this->resetAfterTest();
        $sink = $this->redirectEvents();
        $user = $this->getDataGenerator()->create_user();
        $profile = $this->make_profile((int)$user->id);

        stash_bridge::dispatch(
            $profile,
            0,
            1,
            5,
            [],
            ['solved' => true, 'firstsolve' => true, 'score' => 10, 'xp' => 5]
        );

        $events = $sink->get_events();
        $sink->close();
        $eventnames = array_map(fn($e) => $e->eventname, $events);
        $this->assertContains(
            '\\local_stackmathgame\\event\\stash_item_granted',
            $eventnames
        );
    }

    /**
     * With block_stash but no stashmap row, falls back to local inventory.
     *
     * @group local_stackmathgame_db
     */
    public function test_dispatch_fallback_when_no_mapping(): void {
        global $DB;
        if (!availability::has_block_stash()) {
            $this->markTestSkipped('block_stash not installed.');
        }
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $profile = $this->make_profile((int)$user->id);

        $result = stash_bridge::dispatch(
            $profile,
            99999,
            1,
            3,
            [],
            ['solved' => true, 'firstsolve' => true, 'score' => 10, 'xp' => 5]
        );

        $this->assertTrue($result['dispatched']);
        $this->assertFalse($result['stash']);
        $record = $DB->get_record(
            'local_stackmathgame_inventory',
            ['profileid' => $profile->id, 'itemkey' => 'smg_q99999_slot_3']
        );
        $this->assertNotFalse($record);
    }

    /**
     * With block_stash and a stashmap row, awards the real stash item.
     *
     * @group local_stackmathgame_db
     */
    public function test_dispatch_awards_real_stash_item_when_mapped(): void {
        global $DB;
        if (!availability::has_block_stash()) {
            $this->markTestSkipped('block_stash not installed.');
        }
        $this->resetAfterTest();
        // The grant refuses to run inside a caller's transaction (issue #24); PHPUnit opens one.
        $this->preventResetByRollback();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $course->id, 'student');

        // Enable stash by inserting a block_instances record.
        // Is_enabled() checks for this record; set_enabled() is not
        // Available in all block_stash versions.
        $coursecontext = \context_course::instance((int)$course->id);
        $DB->insert_record('block_instances', (object)[
            'blockname' => 'stash',
            'parentcontextid' => $coursecontext->id,
            'showinsubcontexts' => 0,
            'requiredbytheme' => 0,
            'subpagepattern' => null,
            'defaultregion' => 'side-pre',
            'defaultweight' => 0,
            'configdata' => '',
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        // Create stash and item directly in the DB to avoid generator version issues.
        $stashid = $DB->insert_record('block_stash', (object)[
            'courseid' => (int)$course->id,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        $itemid = $DB->insert_record('block_stash_items', (object)[
            'stashid' => $stashid,
            'name' => 'Test Gem',
            'detail' => '',
            'detailformat' => FORMAT_HTML,
            'amounttopickup' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $quizid = (int)$quiz->id;
        $DB->insert_record('local_stackmathgame_stashmap', (object)[
            'quizid' => $quizid,
            'slotnumber' => 3,
            'stashcourseid' => (int)$course->id,
            'stashitemid' => $itemid,
            'grantquantity' => 1,
            'mode' => 'firstsolve',
            'enabled' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $profile = $this->make_profile((int)$user->id);
        $qbe = $this->solved_scene($profile, $quiz, 3, 3);
        $result = stash_bridge::dispatch(
            $profile,
            $quizid,
            1,
            3,
            ['qbe' => $qbe],
            ['solved' => true, 'firstsolve' => true, 'score' => 10, 'xp' => 5]
        );

        $this->assertTrue($result['dispatched']);
        $this->assertTrue($result['stash']);
        $this->assertSame($itemid, $result['stashitemid']);

        // Verify via direct DB (get_user_item uses persistent which varies by version).
        $useritemrecord = $DB->get_record('block_stash_user_items', [
            'userid' => (int)$user->id,
            'itemid' => $itemid,
        ]);
        $this->assertNotFalse($useritemrecord, 'User must have a stash_user_items row');
        $this->assertGreaterThanOrEqual(1, (int)$useritemrecord->quantity);
    }

    /**
     * Verify stash_bridge uses cron_setup_user for the admin context switch.
     */
    public function test_stash_bridge_uses_direct_db_writes(): void {
        $file = __DIR__ . '/../../classes/local/integration/stash_bridge.php';
        $this->assertFileExists($file);
        $content = file_get_contents($file);
        $this->assertStringContainsString(
            'block_stash_user_items',
            $content,
            'stash_bridge must write directly to block_stash_user_items'
        );
        $this->assertStringContainsString(
            'award_user_item_direct',
            $content,
            'stash_bridge must use award_user_item_direct for direct DB writes'
        );
    }

    /**
     * Two requests that both believe they solved the scene first pay one item (issue #24).
     */
    public function test_a_grant_is_recorded_and_paid_once(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        $profile = $this->make_profile((int)$user->id);
        $deltas = ['solved' => true, 'firstsolve' => true, 'score' => 10, 'xp' => 5];

        $first = stash_bridge::dispatch($profile, 99999, 1, 4, [], $deltas);
        $second = stash_bridge::dispatch($profile, 99999, 1, 4, [], $deltas);

        $this->assertTrue($first['dispatched']);
        $this->assertFalse($second['dispatched']);
        $this->assertTrue($second['already']);
        $this->assertSame(1, (int)$DB->get_field(
            'local_stackmathgame_inventory',
            'quantity',
            ['profileid' => $profile->id, 'itemkey' => 'smg_q99999_slot_4']
        ));
    }

    /**
     * A grant that fails is owed, not lost: recorded, retried by the task, and paid exactly once.
     */
    public function test_a_failed_grant_is_owed_and_retried_once(): void {
        global $DB;

        $this->preventResetByRollback();
        $user = $this->getDataGenerator()->create_user();
        $profile = $this->make_profile((int)$user->id);
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $this->getDataGenerator()->create_course()->id]);
        $qbe = $this->solved_scene($profile, $quiz, 2, 2);
        $deltas = ['solved' => true, 'firstsolve' => true, 'score' => 10, 'xp' => 5];

        // A database fault on the first try only (a dropped connection, say), after the item was
        // written: the transaction rolls the item back with everything else.
        stash_bridge::$faultbeforeledger = static function (): void {
            stash_bridge::$faultbeforeledger = null;
            throw new \dml_write_exception('simulated fault on the first try');
        };
        $result = stash_bridge::dispatch($profile, (int)$quiz->id, 1, 2, ['qbe' => $qbe], $deltas);
        stash_bridge::$faultbeforeledger = null;
        $this->assertDebuggingCalled();

        $this->assertFalse($result['dispatched']);
        $this->assertTrue($result['pending']);
        $this->assertSame(0, $DB->count_records('local_stackmathgame_inventory', ['profileid' => $profile->id]));
        $node = \local_stackmathgame\local\service\profile_service::node_slots(
            json_decode($DB->get_field('local_stackmathgame_profile', 'progressjson', ['id' => $profile->id]), true),
            (int)$quiz->cmid
        )['2'];
        $this->assertSame('stash', $node['pendinggrant']['bridge']);
        $this->assertArrayNotHasKey('grants', $node);
        $this->assertSame(1, $DB->count_records('task_adhoc', ['classname' => '\\local_stackmathgame\\task\\retry_stash_grant']));

        // The task grants it (the key it was owed for), and a second copy of the task pays nothing.
        $DB->set_field('task_adhoc', 'nextruntime', 0, ['classname' => '\\local_stackmathgame\\task\\retry_stash_grant']);
        \local_stackmathgame\task\retry_stash_grant::queue((int)$profile->id, (int)$quiz->cmid, (int)$quiz->id, 2, 1, $qbe);
        $DB->set_field('task_adhoc', 'nextruntime', 0, ['classname' => '\\local_stackmathgame\\task\\retry_stash_grant']);
        ob_start();
        $this->runAdhocTasks(\local_stackmathgame\task\retry_stash_grant::class);
        ob_end_clean();

        $this->assertSame(1, (int)$DB->get_field(
            'local_stackmathgame_inventory',
            'quantity',
            ['profileid' => $profile->id, 'itemkey' => 'smg_q' . (int)$quiz->id . '_slot_2']
        ));
        $node = \local_stackmathgame\local\service\profile_service::node_slots(
            json_decode($DB->get_field('local_stackmathgame_profile', 'progressjson', ['id' => $profile->id]), true),
            (int)$quiz->cmid
        )['2'];
        $this->assertNotEmpty($node['grants']['stash']);
        $this->assertNull($node['pendinggrant']);
    }
}
