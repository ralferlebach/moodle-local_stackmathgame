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

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\writer;
use local_stackmathgame\local\integration\availability;
use local_stackmathgame\local\integration\stash_bridge;
use local_stackmathgame\local\service\flow_service;
use local_stackmathgame\local\service\profile_service;
use local_stackmathgame\privacy\provider;
use local_stackmathgame\task\retry_stash_grant;
use local_stackmathgame\tests\game_quiz_testcase;

/**
 * Item rewards are paid exactly once, through the production submit path (issue #24, #23).
 *
 * The block_stash cases need the block (installed in both CI suites); the local inventory - the
 * production path whenever block_stash is absent or disabled - runs everywhere, because disabling
 * the block is what an administrator does, and the tests do exactly that instead of skipping.
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\local\integration\stash_bridge
 * @covers     \local_stackmathgame\task\retry_stash_grant
 * @covers     \local_stackmathgame\privacy\provider
 * @covers     \local_stackmathgame\event\stash_item_granted
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class grant_ledger_test extends game_quiz_testcase {
    /** @var \stdClass The student. */
    private \stdClass $student;

    /**
     * A running game quiz, committed for real: the grant refuses to run inside a caller's
     * transaction, and PHPUnit would otherwise wrap the test in one.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        $this->create_game_quiz(3);
        $this->student = $this->create_enrolled_student();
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
     * Switch the stash block off, as an administrator does under Manage blocks.
     */
    private function disable_stash_block(): void {
        global $DB;
        $DB->set_field('block', 'visible', 0, ['name' => 'stash']);
        $this->assertFalse(availability::has_block_stash());
    }

    /**
     * Require block_stash, with a stash block in the fixture course.
     *
     * @return int A stash item of the course.
     */
    private function stash_item(): int {
        global $DB;
        if (!availability::has_block_stash()) {
            $this->markTestSkipped('block_stash is not installed: the block_stash path does not exist here.');
        }
        $context = \context_course::instance((int)$this->fixturecourse->id);
        if (!$DB->record_exists('block_instances', ['blockname' => 'stash', 'parentcontextid' => $context->id])) {
            $DB->insert_record('block_instances', (object)[
                'blockname' => 'stash', 'parentcontextid' => $context->id, 'showinsubcontexts' => 0, 'requiredbytheme' => 0,
                'pagetypepattern' => 'course-view-*', 'defaultregion' => 'side-pre', 'defaultweight' => 0, 'configdata' => '',
                'timecreated' => time(), 'timemodified' => time(),
            ]);
        }
        $stashid = $DB->get_field('block_stash', 'id', ['courseid' => $this->fixturecourse->id])
            ?: $DB->insert_record('block_stash', (object)[
                'courseid' => $this->fixturecourse->id, 'timecreated' => time(), 'timemodified' => time(),
            ]);
        return (int)$DB->insert_record('block_stash_items', (object)[
            'stashid' => $stashid, 'name' => 'Gem ' . random_int(1, 99999), 'detail' => '', 'detailformat' => FORMAT_HTML,
            'amounttopickup' => 0, 'timecreated' => time(), 'timemodified' => time(),
        ]);
    }

    /**
     * Configure a slot's stash reward.
     *
     * @param int $slot The slot.
     * @param int $itemid The item.
     * @param int $quantity How many.
     */
    private function reward(int $slot, int $itemid, int $quantity): void {
        $this->setAdminUser();
        $config = flow_service::get_slot_config($this->fixturecmid, $slot);
        $config['rewards']['stash'] = ['itemid' => $itemid, 'quantity' => $quantity];
        $this->assertSame([], flow_service::save_slot_config($this->fixturecmid, $slot, $config));
    }

    /**
     * How many of an item the student holds.
     *
     * @param int $itemid The item.
     * @return int The quantity.
     */
    private function held(int $itemid): int {
        global $DB;
        return (int)$DB->get_field('block_stash_user_items', 'quantity', ['userid' => $this->student->id, 'itemid' => $itemid]);
    }

    /**
     * The student's scene entries as stored.
     *
     * @return array Slot => entry.
     */
    private function stored(): array {
        global $DB;
        $json = $DB->get_field('local_stackmathgame_profile', 'progressjson', ['userid' => $this->student->id]);
        return profile_service::node_slots(profile_service::decode_json_field((string)$json), $this->fixturecmid);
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
     * Without an enabled stash block the real submit keeps the reward in the game's own inventory;
     * the privacy export shows it field by field and the deletion removes it - and only it.
     */
    public function test_without_an_enabled_stash_block_the_inventory_is_filled_exported_and_deleted(): void {
        global $DB;
        if (availability::has_block_stash()) {
            $this->disable_stash_block();
        }
        $result = $this->solve_slot($this->student, $this->start_attempt_as($this->student), 1);
        $this->assertTrue($result['firstsolve']);
        $profileid = (int)$DB->get_field('local_stackmathgame_profile', 'id', ['userid' => $this->student->id]);
        $row = $DB->get_record('local_stackmathgame_inventory', ['profileid' => $profileid], '*', MUST_EXIST);
        $this->assertSame('smg_q' . $this->fixturequizid . '_slot_1', $row->itemkey);
        $this->assertSame(1, (int)$row->quantity);
        $this->assertSame('smg_q' . $this->fixturequizid . '_slot_1', $this->stored()[1]['grants']['stash']['itemkey']);

        // A repeat pays nothing.
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, 2), 1);
        $this->assertSame(1, (int)$DB->get_field('local_stackmathgame_inventory', 'quantity', ['id' => $row->id]));

        // A second player, who must keep everything.
        $other = $this->create_enrolled_student();
        $this->student = $other;
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, 1), 2);
        $otherprofile = (int)$DB->get_field('local_stackmathgame_profile', 'id', ['userid' => $other->id]);
        $this->assertTrue($DB->record_exists('local_stackmathgame_inventory', ['profileid' => $otherprofile]));
        $this->student = \core_user::get_user($DB->get_field('local_stackmathgame_profile', 'userid', ['id' => $profileid]));

        // Export, field by field.
        $system = \context_system::instance();
        writer::reset();
        provider::export_user_data(new approved_contextlist($this->student, 'local_stackmathgame', [$system->id]));
        $profile = writer::with_context($system)->get_data(['local_stackmathgame', 'profiles'])->profiles[0];
        $this->assertSame([[
            'itemkey' => 'smg_q' . $this->fixturequizid . '_slot_1',
            'quantity' => '1',
            'statejson' => ['source' => 'stackmathgame'],
            'timecreated' => $row->timecreated,
            'timemodified' => $row->timemodified,
        ]], array_map(static function (array $item): array {
            ksort($item);
            return $item;
        }, $profile['inventory']));
        $scene = $profile['progress'][profile_service::ACTIVITIES][$this->fixturecmid][profile_service::SLOTS][1];
        $this->assertSame('smg_q' . $this->fixturequizid . '_slot_1', $scene['grants']['stash']['itemkey']);

        // Deletion removes this player's inventory and nothing of the other player's.
        provider::delete_data_for_user(new approved_contextlist($this->student, 'local_stackmathgame', [$system->id]));
        $this->assertFalse($DB->record_exists('local_stackmathgame_inventory', ['profileid' => $profileid]));
        $this->assertTrue($DB->record_exists('local_stackmathgame_inventory', ['profileid' => $otherprofile]));
    }

    /**
     * Two scenes paying the same item add up; each scene pays once.
     */
    public function test_two_scenes_paying_the_same_item_add_up(): void {
        $item = $this->stash_item();
        $this->reward(1, $item, 2);
        $this->reward(2, $item, 3);
        $attempt = $this->start_attempt_as($this->student);
        $this->solve_slot($this->student, $attempt, 1);
        $this->solve_slot($this->student, $attempt, 2);
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, 2), 1);
        $this->assertSame(5, $this->held($item));
        $this->assertNotEmpty($this->stored()[1]['grants']['stash']);
        $this->assertNotEmpty($this->stored()[2]['grants']['stash']);
    }

    /**
     * A failure after the item was written and before the ledger entry pays nothing: both roll
     * back, the grant is owed, and the retry pays it exactly once.
     */
    public function test_a_failure_between_item_and_ledger_pays_nothing_and_is_retried_once(): void {
        global $DB;
        $item = $this->stash_item();
        $this->reward(1, $item, 2);
        stash_bridge::$faultbeforeledger = static function (): void {
            throw new \moodle_exception('error', 'moodle', '', null, 'injected fault before the ledger entry');
        };
        $result = $this->solve_slot($this->student, $this->start_attempt_as($this->student), 1);
        $this->assertDebuggingCalled();
        $this->assertTrue($result['firstsolve']);
        $this->assertSame(0, $this->held($item), 'The item was paid although its ledger entry was rolled back.');
        $scene = $this->stored()[1];
        $this->assertArrayNotHasKey('grants', $scene);
        $this->assertSame($item, (int)$scene['pendinggrant']['stashitemid']);
        $this->assertSame(1, $DB->count_records('task_adhoc', ['classname' => '\\' . retry_stash_grant::class]));

        stash_bridge::$faultbeforeledger = null;
        $this->run_retries();
        $this->assertSame(2, $this->held($item));
        $this->assertNull($this->stored()[1]['pendinggrant']);

        // A second copy of the task finds the ledger and pays nothing.
        $qbe = (int)$this->stored()[1]['qbe'];
        retry_stash_grant::queue(
            (int)$DB->get_field('local_stackmathgame_profile', 'id', ['userid' => $this->student->id]),
            $this->fixturecmid,
            $this->fixturequizid,
            1,
            1,
            $qbe,
            $item
        );
        $this->run_retries();
        $this->assertSame(2, $this->held($item));
    }

    /**
     * An owed grant is not paid when its scene was reset, its question replaced or its reward
     * changed in the meantime.
     */
    public function test_an_owed_grant_is_neutralised_after_reset_replacement_or_reward_change(): void {
        global $DB;
        $item = $this->stash_item();
        $other = $this->stash_item();
        foreach ([1, 2, 3] as $slot) {
            $this->reward($slot, $item, 1);
        }
        stash_bridge::$faultbeforeledger = static function (): void {
            throw new \moodle_exception('error', 'moodle', '', null, 'injected fault before the ledger entry');
        };
        $attempt = $this->start_attempt_as($this->student);
        foreach ([1, 2, 3] as $slot) {
            $this->solve_slot($this->student, $attempt, $slot);
            $this->assertDebuggingCalled();
        }
        stash_bridge::$faultbeforeledger = null;
        $this->assertSame(3, $DB->count_records('task_adhoc', ['classname' => '\\' . retry_stash_grant::class]));

        // Slot 1: progress reset. Slot 2: another question. Slot 3: another item.
        $profileid = (int)$DB->get_field('local_stackmathgame_profile', 'id', ['userid' => $this->student->id]);
        profile_service::modify_progress($profileid, static function (array $progress): array {
            $cmid = array_key_first($progress[profile_service::ACTIVITIES]);
            unset($progress[profile_service::ACTIVITIES][$cmid][profile_service::SLOTS][1]);
            return $progress;
        });
        $questiongenerator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $replacement = $questiongenerator->create_question('shortanswer', null, [
            'category' => $questiongenerator->create_question_category()->id,
        ]);
        $DB->set_field(
            'question_references',
            'questionbankentryid',
            (int)$DB->get_field('question_versions', 'questionbankentryid', ['questionid' => $replacement->id]),
            [
                'itemid' => $DB->get_field('quiz_slots', 'id', ['quizid' => $this->fixturequizid, 'slot' => 2]),
                'component' => 'mod_quiz',
                'questionarea' => 'slot',
            ]
        );
        \cache_helper::purge_all();
        foreach (['mapview', 'mapentries', 'mapsync'] as $area) {
            \cache::make_from_params(\cache_store::MODE_REQUEST, 'local_stackmathgame', $area)->purge();
        }
        $this->reward(3, $other, 1);

        $this->run_retries();
        $this->assertSame(0, $this->held($item), 'An owed grant was paid for a scene that no longer earns it.');
        $this->assertSame(0, $this->held($other), 'A reward nobody earned was paid.');
        $reasons = $DB->get_fieldset_select(
            'local_stackmathgame_eventlog',
            'payloadjson',
            "eventtype = 'grant_refused' AND profileid = :p",
            ['p' => $profileid]
        );
        $reasons = array_map(static fn(string $json): string => json_decode($json, true)['reason'], $reasons);
        sort($reasons);
        $this->assertSame(['itemchanged', 'notsolved', 'questiongone'], $reasons);
        $this->assertSame(0, $DB->count_records('task_adhoc', ['classname' => '\\' . retry_stash_grant::class]));
    }

    /**
     * Deleting a player's data also removes the grants still owed to them.
     */
    public function test_privacy_deletion_removes_owed_grants(): void {
        global $DB;
        $item = $this->stash_item();
        $this->reward(1, $item, 1);
        stash_bridge::$faultbeforeledger = static function (): void {
            throw new \moodle_exception('error', 'moodle', '', null, 'injected fault before the ledger entry');
        };
        $this->solve_slot($this->student, $this->start_attempt_as($this->student), 1);
        $this->assertDebuggingCalled();
        stash_bridge::$faultbeforeledger = null;
        $this->assertSame(1, $DB->count_records('task_adhoc', ['classname' => '\\' . retry_stash_grant::class]));

        $system = \context_system::instance();
        provider::delete_data_for_user(new approved_contextlist($this->student, 'local_stackmathgame', [$system->id]));
        $this->assertSame(0, $DB->count_records('task_adhoc', ['classname' => '\\' . retry_stash_grant::class]));
    }
    /**
     * A failing first try, injected before the ledger entry.
     */
    private function fail_first_try(): void {
        stash_bridge::$faultbeforeledger = static function (): void {
            throw new \moodle_exception('error', 'moodle', '', null, 'injected fault before the ledger entry');
        };
    }

    /**
     * The stash_item_granted events in a sink.
     *
     * @param \phpunit_event_sink $sink The sink.
     * @return \core\event\base[] The events.
     */
    private function granted(\phpunit_event_sink $sink): array {
        return array_values(array_filter(
            $sink->get_events(),
            static fn($event) => $event instanceof \local_stackmathgame\event\stash_item_granted
        ));
    }

    /**
     * The two payment paths.
     *
     * @return array[] Path names.
     */
    public static function payment_paths(): array {
        return ['block_stash' => ['stash'], 'local inventory' => ['local']];
    }

    /**
     * A grant paid by the retry is announced like one paid at once: one event, no XP, no second
     * event or item from a second copy of the task (issue #24, AK04 / L24b) - block_stash and the
     * local inventory alike.
     *
     * @dataProvider payment_paths
     * @param string $path stash or local.
     */
    public function test_a_retried_grant_is_announced_exactly_once(string $path): void {
        global $DB;
        if ($path === 'stash') {
            $item = $this->stash_item();
            $this->reward(1, $item, 1);
        } else {
            if (availability::has_block_stash()) {
                $this->disable_stash_block();
            }
            $item = 0;
        }
        $this->fail_first_try();
        $sink = $this->redirectEvents();
        $this->solve_slot($this->student, $this->start_attempt_as($this->student), 1);
        $this->assertDebuggingCalled();
        stash_bridge::$faultbeforeledger = null;
        $this->assertCount(0, $this->granted($sink), "$path: an event for a grant that was rolled back");
        $xp = (int)$DB->get_field('local_stackmathgame_profile', 'xp', ['userid' => $this->student->id]);
        $owed = $this->stored()[1]['pendinggrant'];
        $this->assertSame($path === 'local' ? 'smg_q' . $this->fixturequizid . '_slot_1' : '', (string)$owed['itemkey']);

        $this->run_retries();
        $events = $this->granted($sink);
        $this->assertCount(1, $events, "$path: the retry's grant is not announced once");
        $this->assertSame($this->fixturequizid, (int)$events[0]->other['quizid']);
        $this->assertSame(1, (int)$events[0]->other['slot']);

        // A second copy of the task.
        retry_stash_grant::queue(
            (int)$DB->get_field('local_stackmathgame_profile', 'id', ['userid' => $this->student->id]),
            $this->fixturecmid,
            $this->fixturequizid,
            1,
            1,
            (int)$this->stored()[1]['qbe'],
            $item,
            (string)$owed['itemkey']
        );
        $this->run_retries();
        $this->assertCount(1, $this->granted($sink), "$path: a second task copy announced again");
        $sink->close();
        if ($path === 'stash') {
            $this->assertSame(1, $this->held($item));
        } else {
            $this->assertSame(1, (int)$DB->get_field('local_stackmathgame_inventory', 'quantity', ['itemkey' => $owed['itemkey']]));
        }
        $this->assertSame(
            $xp,
            (int)$DB->get_field('local_stackmathgame_profile', 'xp', ['userid' => $this->student->id]),
            "$path: the retry changed XP"
        );
        $this->assertSame(1, $DB->count_records_select(
            'local_stackmathgame_eventlog',
            'eventtype = ? AND userid = ?',
            ['answer_submitted', $this->student->id]
        ), "$path: the retry logged a second answer");
    }

    /**
     * An owed local reward is bound to its key: when the scene's reward changes to a block_stash
     * item meanwhile, the retry pays neither (L24a).
     */
    public function test_an_owed_local_reward_is_bound_to_its_key(): void {
        global $DB;
        if (!availability::has_block_stash()) {
            $this->markTestSkipped('block_stash is not installed: no other reward to change to.');
        }
        $this->disable_stash_block();
        $this->fail_first_try();
        $this->solve_slot($this->student, $this->start_attempt_as($this->student), 1);
        $this->assertDebuggingCalled();
        stash_bridge::$faultbeforeledger = null;
        $owed = $this->stored()[1]['pendinggrant'];
        $this->assertNotSame('', (string)$owed['itemkey']);

        $DB->set_field('block', 'visible', 1, ['name' => 'stash']);
        $item = $this->stash_item();
        $this->reward(1, $item, 1);
        $this->run_retries();
        $this->assertSame(0, $this->held($item), 'A reward that was never earned was paid.');
        $this->assertSame(0, $DB->count_records('local_stackmathgame_inventory', ['itemkey' => $owed['itemkey']]));
        $this->assertSame('itemchanged', $this->stored()[1]['grants']['stash']['refused']);
    }

    /**
     * A grant given up after the last try is noted only while it is still owed: after a reset the
     * task writes no ghost record (L24a).
     */
    public function test_a_given_up_grant_is_noted_only_while_owed(): void {
        global $DB;
        stash_bridge::$faultbeforeledger = static function (): void {
            throw new \moodle_exception('error', 'moodle', '', null, 'permanent fault');
        };
        $this->solve_slot($this->student, $this->start_attempt_as($this->student), 1);
        $this->assertDebuggingCalled();
        $profileid = (int)$DB->get_field('local_stackmathgame_profile', 'id', ['userid' => $this->student->id]);
        $qbe = (int)$this->stored()[1]['qbe'];
        // The task the failed grant queued: bound to its note (re-audit 21.12., #24).
        $pendingid = (string)$this->stored()[1]['pendinggrant']['id'];
        $itemkey = (string)$this->stored()[1]['pendinggrant']['itemkey'];
        $DB->delete_records('task_adhoc', ['classname' => '\\' . retry_stash_grant::class]);

        $task = new retry_stash_grant();
        $task->set_custom_data((object)['profileid' => $profileid, 'cmid' => $this->fixturecmid, 'quizid' => $this->fixturequizid,
            'slot' => 1, 'qbe' => $qbe, 'stashitemid' => 0, 'itemkey' => $itemkey, 'pendingid' => $pendingid,
            'attempt' => retry_stash_grant::MAX_ATTEMPTS]);
        ob_start();
        $task->execute();
        ob_end_clean();
        $this->assertNotEmpty($this->stored()[1]['pendinggrant']['gaveup'], 'The given-up grant is not noted.');

        // Reset, then the last try of another copy: nothing is written.
        profile_service::modify_progress($profileid, static function (array $progress): array {
            unset($progress[profile_service::ACTIVITIES]);
            return $progress;
        });
        ob_start();
        $task->execute();
        ob_end_clean();
        $this->assertSame([], $this->stored(), 'A ghost record of a grant nobody owes.');
    }
}
