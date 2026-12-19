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

use local_stackmathgame\local\integration\availability;
use local_stackmathgame\local\integration\stash_bridge;
use local_stackmathgame\local\service\flow_service;
use local_stackmathgame\local\service\profile_service;
use local_stackmathgame\local\service\question_map_service;
use local_stackmathgame\task\retry_stash_grant;
use local_stackmathgame\tests\game_quiz_testcase;

/**
 * One identity for solve, storage and reward (re-audit 16.12.2026, issues #22, #24, #9, #21).
 *
 * The counterexamples of the re-audit, through the production path (submit_answer -> dispatcher ->
 * bridge, the retry task): a scene moved to a slot without an entry of its own is paid exactly once
 * at its own entry - no phantom ledger, no second reward after a repeat or a retry; a retry pays only
 * the debt it was queued for; a solved fixed question does not become a random slot's solve; a
 * solved scene stays solved through a later wrong answer, and "complete" without full marks is not a
 * solve. block_stash and the local inventory alike.
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\local\service\profile_service
 * @covers     \local_stackmathgame\local\integration\stash_bridge
 * @covers     \local_stackmathgame\task\retry_stash_grant
 * @covers     \local_stackmathgame\external\submit_answer
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class reward_identity_test extends game_quiz_testcase {
    /** @var \stdClass The student. */
    private \stdClass $student;

    /**
     * A running game quiz, committed for real (the grant refuses to run inside a caller's
     * transaction).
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
     * The two payment paths.
     *
     * @return array[] Path names.
     */
    public static function payment_paths(): array {
        return ['block_stash' => ['stash'], 'local inventory' => ['local']];
    }

    /**
     * Set up the reward of slot 1 for a path.
     *
     * @param string $path stash or local.
     * @return int The block_stash item, 0 for the local inventory.
     */
    private function reward_path(string $path): int {
        global $DB;
        if ($path === 'local') {
            if (availability::has_block_stash()) {
                $DB->set_field('block', 'visible', 0, ['name' => 'stash']);
            }
            return 0;
        }
        if (!availability::has_block_stash()) {
            $this->markTestSkipped('block_stash is not installed: the block_stash path does not exist here.');
        }
        $context = \context_course::instance((int)$this->fixturecourse->id);
        $DB->insert_record('block_instances', (object)[
            'blockname' => 'stash', 'parentcontextid' => $context->id, 'showinsubcontexts' => 0, 'requiredbytheme' => 0,
            'pagetypepattern' => 'course-view-*', 'defaultregion' => 'side-pre', 'defaultweight' => 0, 'configdata' => '',
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $stashid = $DB->insert_record('block_stash', (object)[
            'courseid' => $this->fixturecourse->id, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $item = (int)$DB->insert_record('block_stash_items', (object)[
            'stashid' => $stashid, 'name' => 'Gem', 'detail' => '', 'detailformat' => FORMAT_HTML,
            'amounttopickup' => 0, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $config = flow_service::get_slot_config($this->fixturecmid, 1);
        $config['rewards']['stash'] = ['itemid' => $item, 'quantity' => 1];
        $this->assertSame([], flow_service::save_slot_config($this->fixturecmid, 1, $config));
        return $item;
    }

    /**
     * How much of the reward the student holds, on either path.
     *
     * @param string $path stash or local.
     * @param int $item The block_stash item.
     * @return int The quantity.
     */
    private function held(string $path, int $item): int {
        global $DB;
        if ($path === 'stash') {
            return (int)$DB->get_field('block_stash_user_items', 'quantity', ['userid' => $this->student->id, 'itemid' => $item]);
        }
        return (int)$DB->get_field_sql(
            'SELECT SUM(quantity) FROM {local_stackmathgame_inventory} WHERE profileid = ?',
            [$this->profile()->id]
        );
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
     * Change the stored progress directly.
     *
     * @param callable $change Gets and returns the progress.
     */
    private function edit(callable $change): void {
        global $DB;
        $profile = $this->profile();
        $DB->set_field(
            'local_stackmathgame_profile',
            'progressjson',
            json_encode($change(json_decode($profile->progressjson, true))),
            ['id' => $profile->id]
        );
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
     * Solve slot 1 with its first grant failing before the ledger: the grant is owed.
     *
     * @return array The owed note.
     */
    private function solve_with_owed_grant(): array {
        stash_bridge::$faultbeforeledger = static function (): void {
            throw new \moodle_exception('error', 'moodle', '', null, 'injected fault before the ledger entry');
        };
        $this->solve_slot($this->student, $this->start_attempt_as($this->student), 1);
        $this->assertDebuggingCalled();
        stash_bridge::$faultbeforeledger = null;
        $owed = $this->stored()['1']['pendinggrant'] ?? null;
        $this->assertNotEmpty($owed['id'] ?? '', 'The owed note has no identity.');
        return $owed;
    }

    /**
     * The target slot's stored states for the move.
     *
     * @return array[] Name => what key 2 holds after the move (null: nothing).
     */
    public static function target_states(): array {
        return [
            'empty, block_stash' => ['stash', null],
            'empty, local inventory' => ['local', null],
            'a bare state' => ['local', 'todo'],
            'an entry without question' => ['local', ['state' => 'todo', 'attempts' => 1]],
        ];
    }

    /**
     * A scene with an owed grant moves to a slot that has no entry of its own (re-audit #22/#24):
     * the retry pays exactly once and writes the ledger to the scene's own entry - no phantom
     * entry at the new slot - and a repeated right answer and a second retry pay nothing more.
     *
     * @dataProvider target_states
     * @param string $path stash or local.
     * @param mixed $target What the new slot's key holds.
     */
    public function test_a_moved_scene_is_paid_once_at_its_own_entry(string $path, $target): void {
        global $DB;
        $item = $this->reward_path($path);
        $sink = $this->redirectEvents();
        $this->solve_with_owed_grant();
        $xp = (int)$this->profile()->xp;
        $layout = $this->layout();

        // The question of slot 1 moves to slot 2 (the reward card goes with it); slot 2's key holds
        // nothing of its own - or a bare state, or an entry without question.
        $this->swap(1, 2);
        if ($target !== null) {
            $this->edit(static function (array $progress) use ($target): array {
                $progress['activities'][array_key_first($progress['activities'])]['slots']['2'] = $target;
                return $progress;
            });
        }
        $this->assertSame(2, profile_service::current_scene_slot($this->fixturecmid, 1, $layout[1]));
        $this->assertSame('1', profile_service::scene_entry_key(
            profile_service::decode_json_field($this->profile()->progressjson),
            $this->fixturecmid,
            2,
            $layout[1]
        ), 'The scene is not resolved to its own entry.');

        $this->run_retries();
        $stored = $this->stored();
        $this->assertSame(1, $this->held($path, $item), "$path: not paid exactly once");
        $this->assertNotEmpty($stored['1']['grants']['stash'] ?? null, 'The ledger is not at the scene\'s own entry.');
        $this->assertEmpty($stored['1']['pendinggrant'] ?? null, 'The grant is still owed.');
        $this->assertSame($target, $stored['2'] ?? null, 'A phantom entry at the new slot.');

        // The same answer again, in the new layout: no second reward, no change of XP.
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, 2), 2);
        $this->run_retries();
        retry_stash_grant::queue((int)$this->profile()->id, $this->fixturecmid, $this->fixturequizid, 1, 1, $layout[1], $item);
        $this->run_retries();
        $this->assertSame(1, $this->held($path, $item), "$path: paid again after a repeat or a retry");
        $this->assertSame($xp, (int)$this->profile()->xp, 'XP changed by a repeat.');
        $events = array_filter($sink->get_events(), static fn($e) => $e instanceof \local_stackmathgame\event\stash_item_granted);
        $this->assertCount(1, $events, "$path: not exactly one grant event");
        $sink->close();
        // After a reload the scene reads as solved, with its mark.
        $this->new_request();
        $this->assertTrue(profile_service::is_slot_solved($this->profile(), 2, $this->fixturecmid));
        $this->assertSame(1.0, profile_service::get_slot_fraction($this->profile(), 2, $this->fixturecmid));
        unset($DB);
    }

    /**
     * A retry pays only the debt it was queued for (re-audit #24): after a reset and a new solve the
     * scene owes a new grant with its own note; the old task refuses, the new one pays once, and the
     * old task, giving up, leaves the new note alone.
     */
    public function test_a_retry_pays_only_its_own_debt(): void {
        global $DB;
        $item = $this->reward_path('local');
        $first = $this->solve_with_owed_grant();
        $old = $DB->get_records('task_adhoc', ['classname' => '\\' . retry_stash_grant::class]);
        $this->assertCount(1, $old);
        $olddata = json_decode(reset($old)->customdata);
        $this->assertSame($first['id'], $olddata->pendingid);
        $DB->delete_records('task_adhoc', ['classname' => '\\' . retry_stash_grant::class]);

        // Reset, solved again with a failing grant: a new debt, a new note.
        \local_stackmathgame\local\service\lifecycle::clear_progress([$this->fixturecmid]);
        stash_bridge::$faultbeforeledger = static function (): void {
            throw new \moodle_exception('error', 'moodle', '', null, 'injected fault before the ledger entry');
        };
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, 2), 1);
        $this->assertDebuggingCalled();
        stash_bridge::$faultbeforeledger = null;
        $second = $this->stored()['1']['pendinggrant'];
        $this->assertNotSame($first['id'], $second['id']);

        // The old task: refuses, pays nothing.
        $task = new retry_stash_grant();
        $task->set_custom_data($olddata);
        ob_start();
        $task->execute();
        $log = ob_get_clean();
        $this->assertStringContainsString('refused (notowed)', $log);
        $this->assertSame(0, $this->held('local', $item));
        // Giving up is bound the same way: the old task's note does not overwrite the new debt;
        // the new task's would.
        $giveup = new \ReflectionMethod(retry_stash_grant::class, 'note_given_up');
        $giveup->setAccessible(true);
        $qbe = (int)$this->stored()['1']['qbe'];
        $this->assertFalse($giveup->invoke(null, $olddata, $qbe, 0, (string)$olddata->itemkey, $first['id'], 'permanent'));
        $this->assertSame($second, $this->stored()['1']['pendinggrant'], 'The old task wrote over the new debt.');
        $this->assertTrue($giveup->invoke(null, $olddata, $qbe, 0, (string)$olddata->itemkey, $second['id'], 'permanent'));
        $this->assertSame($second['id'], $this->stored()['1']['pendinggrant']['id']);
        $this->assertNotEmpty($this->stored()['1']['pendinggrant']['gaveup']);
        // Back to owed, for the new task.
        $this->edit(static function (array $progress) use ($second): array {
            $progress['activities'][array_key_first($progress['activities'])]['slots']['1']['pendinggrant'] = $second;
            return $progress;
        });

        // The new task pays, once.
        $this->run_retries();
        $this->assertSame(1, $this->held('local', $item));
        $this->assertEmpty($this->stored()['1']['pendinggrant'] ?? null);
    }

    /**
     * A fixed question, solved, then its slot made random with a pool that does not hold it: the
     * slot does not inherit the solve - submit, solve lookup, summary and grant agree (re-audit #22).
     * A pool that does hold it keeps it: any draw of a random slot counts.
     */
    public function test_a_slot_made_random_inherits_only_a_draw_of_its_pool(): void {
        global $DB;
        $this->solve_slot($this->student, $this->start_attempt_as($this->student), 1);
        $layout = $this->layout();
        $heldcategory = (int)$DB->get_field('question_bank_entries', 'questioncategoryid', ['id' => $layout[1]]);
        $this->assertSame([1 => true], profile_service::solved_slots($this->profile(), $this->fixturecmid));

        /** @var \core_question_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $other = $generator->create_question_category();
        $setrefid = $this->make_slot_random(1, (int)$other->id);

        $profile = $this->profile();
        $this->assertSame([], profile_service::solved_slots($profile, $this->fixturecmid), 'The random slot inherited the solve.');
        $this->assertSame(0, profile_service::build_summary($profile)['solvedcount']);
        $this->assertNull(profile_service::current_scene_slot($this->fixturecmid, 1, $layout[1]));

        // The pool holds the question's category: the slot can have drawn it, the solve counts.
        $this->set_random_pool($setrefid, $heldcategory);
        $this->assertSame([1 => true], profile_service::solved_slots($this->profile(), $this->fixturecmid));
    }

    /**
     * Right, then wrong: the scene stays solved, the HUD and the summary say so, nothing is paid
     * again; "complete" with half marks is partial, not solved (re-audit #9).
     */
    public function test_a_solved_scene_stays_solved_and_complete_is_not_solved(): void {
        $this->solve_slot($this->student, $this->start_attempt_as($this->student), 1);
        $xp = (int)$this->profile()->xp;
        $wrong = $this->answer_slot($this->student, $this->start_attempt_as($this->student, 2), 1, 'cat');
        $this->assertFalse($wrong['firstsolve']);
        $this->assertSame(0, (int)$wrong['xpdelta']);
        $profile = $this->profile();
        $this->assertSame($xp, (int)$profile->xp);
        $this->assertTrue(profile_service::is_slot_solved($profile, 1, $this->fixturecmid));
        $this->assertSame(1, profile_service::build_summary($profile)['solvedcount']);
        $this->assertSame(1, (int)$this->stored()['1']['solved'], 'The stored solve was taken back.');

        // Slot 2: "complete" at half marks, as adaptivemultipart stores an answered, half-right question.
        $this->edit(function (array $progress): array {
            $progress['activities'][(string)$this->fixturecmid]['slots']['2'] = [
                'state' => 'complete', 'fraction' => 0.5, 'solved' => 0, 'qbe' => $this->layout()[2], 'attempts' => 1,
            ];
            return $progress;
        });
        $profile = $this->profile();
        $this->assertFalse(profile_service::is_slot_solved($profile, 2, $this->fixturecmid));
        $summary = profile_service::build_summary($profile);
        $this->assertSame(1, $summary['solvedcount']);
        $this->assertSame(1, $summary['partialcount']);
        $this->assertSame([1 => true], profile_service::solved_slots($profile, $this->fixturecmid));
    }
}
