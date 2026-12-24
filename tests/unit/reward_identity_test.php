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
        stash_bridge::$faultbeforenote = null;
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
        $this->assertFalse($giveup->invoke(null, $olddata, $qbe, 0, (string)$olddata->itemkey, $first['id'], 0, 'permanent'));
        $this->assertSame($second, $this->stored()['1']['pendinggrant'], 'The old task wrote over the new debt.');
        // The new task's data: the new note and the new solve it was queued for.
        $newdata = clone $olddata;
        $newdata->pendingid = $second['id'];
        $newdata->solveid = $second['solveid'];
        $this->assertNotSame($olddata->solveid, $newdata->solveid, 'The new solve has no identity of its own.');
        $this->assertTrue($giveup->invoke(null, $newdata, $qbe, 0, (string)$olddata->itemkey, $second['id'], 0, 'permanent'));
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
    /**
     * Point a fixed slot at another question, as replacing it in the quiz editor leaves it.
     *
     * @param int $slot The slot.
     * @param int $qbe The question bank entry it holds from now on.
     */
    private function set_fixed(int $slot, int $qbe): void {
        global $DB;
        $slotid = $DB->get_field('quiz_slots', 'id', ['quizid' => $this->fixturequizid, 'slot' => $slot]);
        $DB->set_field(
            'question_references',
            'questionbankentryid',
            $qbe,
            ['itemid' => $slotid, 'component' => 'mod_quiz', 'questionarea' => 'slot']
        );
        \local_stackmathgame\local\service\question_map_service::reset_request_cache($this->fixturecmid);
        $this->new_request();
    }

    /**
     * The scenes that own entries, and which keys: one owner per entry.
     *
     * @return array Current slot => storage key.
     */
    private function owners(): array {
        return profile_service::scene_keys(profile_service::decode_json_field($this->profile()->progressjson), $this->fixturecmid);
    }

    /**
     * A random slot and a fixed slot of the same question never share one stored success, in either
     * slot order (re-audit 21.12., #22/#9/#21): the scene that holds the entry in place owns it, the
     * other one starts afresh; answering that other one writes its own entry and leaves the first
     * where it is. One first solve, one XP award and one entry per scene; after a reload the same.
     *
     * @dataProvider slot_orders
     * @param int $randomslot The slot made random (its entry stays in place).
     * @param int $fixedslot The slot that gets the same question, fixed.
     */
    public function test_a_random_and_a_fixed_slot_of_one_question_own_one_entry_each(int $randomslot, int $fixedslot): void {
        global $DB;
        if ($randomslot === 2) {
            // Question A to slot 2 first, so the stored success sits at slot 2.
            $this->swap(1, 2);
        }
        $layout = $this->layout();
        $a = $layout[$randomslot];
        $this->solve_slot($this->student, $this->start_attempt_as($this->student), $randomslot);
        $xp = (int)$this->profile()->xp;
        $category = (int)$DB->get_field('question_bank_entries', 'questioncategoryid', ['id' => $a]);
        $this->make_slot_random($randomslot, $category);
        $this->set_fixed($fixedslot, $a);

        $this->assertSame([$randomslot => (string)$randomslot], $this->owners(), 'One entry, two owners.');
        $profile = $this->profile();
        $this->assertSame([$randomslot => true], profile_service::solved_slots($profile, $this->fixturecmid));
        $this->assertFalse(profile_service::is_slot_solved($profile, $fixedslot, $this->fixturecmid));
        $this->assertSame(1, profile_service::build_summary($profile)['solvedcount']);
        $first = $this->stored()[(string)$randomslot];

        // The fixed scene is answered: its own first solve, its own entry; the random one's stays.
        $attempt = $this->start_attempt_as($this->student, 2);
        $this->assertSame($a, (int)$attempt->get_question_attempt($fixedslot)->get_question(false)->questionbankentryid);
        $result = $this->solve_slot($this->student, $attempt, $fixedslot);
        $this->assertTrue($result['firstsolve'], json_encode($result));
        $xp += (int)$result['xpdelta'];
        $this->assertSame($xp, (int)$this->profile()->xp);
        $stored = $this->stored();
        $this->assertSame($first, $stored[(string)$randomslot], 'The other scene\'s entry was changed or removed.');
        $this->assertSame($a, (int)$stored[(string)$fixedslot]['qbe']);
        $this->new_request();
        $this->assertSame([1 => '1', 2 => '2'], $this->owners());
        $this->assertSame(
            [1 => true, 2 => true],
            profile_service::solved_slots($this->profile(), $this->fixturecmid) + [],
            'After a reload both scenes are solved, once each.'
        );

        // Answered again: no first solve, nothing paid, nothing moved.
        $again = $this->solve_slot($this->student, $this->start_attempt_as($this->student, 3), $fixedslot);
        $this->assertFalse($again['firstsolve']);
        $this->assertSame(0, (int)$again['xpdelta']);
        $this->assertSame($xp, (int)$this->profile()->xp);
        $this->assertSame($first, $this->stored()[(string)$randomslot]);
    }

    /**
     * Both slot orders: the random slot before and after the fixed one.
     *
     * @return array Name => [random slot, fixed slot].
     */
    public static function slot_orders(): array {
        return ['random first' => [1, 2], 'fixed first' => [2, 1]];
    }

    /**
     * With both entries stored, whichever order they were written in, each scene reads its own
     * (re-audit 21.12., #22): ownership does not depend on the order of the stored keys.
     */
    public function test_ownership_does_not_depend_on_the_order_entries_were_written(): void {
        global $DB;
        $layout = $this->layout();
        $a = $layout[1];
        $category = (int)$DB->get_field('question_bank_entries', 'questioncategoryid', ['id' => $a]);
        $this->solve_slot($this->student, $this->start_attempt_as($this->student), 1);
        $this->make_slot_random(1, $category);
        $this->set_fixed(2, $a);
        foreach ([['2', '1'], ['1', '2']] as $order) {
            $this->edit(function (array $progress) use ($order, $a): array {
                $slots = [];
                foreach ($order as $key) {
                    $slots[$key] = ['qbe' => $a, 'solved' => 1, 'fraction' => 1.0, 'state' => 'gradedright',
                        'solvedat' => time(), 'attempts' => 1, 'mark' => $key];
                }
                $progress['activities'][(string)$this->fixturecmid]['slots'] = $slots;
                return $progress;
            });
            $this->assertSame([1 => '1', 2 => '2'], $this->owners(), 'Order ' . implode(',', $order));
            $progress = profile_service::decode_json_field($this->profile()->progressjson);
            $scenes = profile_service::scene_slots($progress, $this->fixturecmid);
            $this->assertSame('1', $scenes[1]['mark']);
            $this->assertSame('2', $scenes[2]['mark']);
        }
    }
    /**
     * A retry whose note could not be written is bound to the solve that owed it (re-audit
     * 21.12., #24): after a reset and a new solve - a new debt with its own note - it refuses and
     * leaves that note alone; the new debt is paid once by its own task. A task from before debts had
     * an identity (neither note nor solve) pays only a note of its own era, never a new debt.
     */
    public function test_a_retry_without_a_note_is_bound_to_its_solve(): void {
        global $DB;
        $item = $this->reward_path('local');
        $this->solve_slot($this->student, $this->start_attempt_as($this->student), 1);
        $layout = $this->layout();
        $profileid = (int)$this->profile()->id;
        $generation = (int)$this->stored()['1']['solvedorder'];
        $this->assertGreaterThan(0, $generation);
        // Paid at the answer already: take the payment and the ledger back, so it is owed.
        $DB->delete_records('local_stackmathgame_inventory', ['profileid' => $profileid]);
        $this->edit(static function (array $progress): array {
            unset($progress['activities'][array_key_first($progress['activities'])]['slots']['1']['grants']);
            return $progress;
        });
        $bound = (object)['profileid' => $profileid, 'cmid' => $this->fixturecmid, 'quizid' => $this->fixturequizid, 'slot' => 1,
            'qbe' => $layout[1], 'stashitemid' => 0, 'itemkey' => '', 'pendingid' => '', 'generation' => $generation,
            'attempt' => 1];
        $legacy = (object)(['generation' => 0] + (array)$bound);

        // Reset, solved again with a failing grant: a new debt with a note.
        \local_stackmathgame\local\service\lifecycle::clear_progress([$this->fixturecmid]);
        $DB->delete_records('task_adhoc', ['classname' => '\\' . retry_stash_grant::class]);
        stash_bridge::$faultbeforeledger = static function (): void {
            throw new \moodle_exception('error', 'moodle', '', null, 'injected fault before the ledger entry');
        };
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, 2), 1);
        $this->assertDebuggingCalled();
        stash_bridge::$faultbeforeledger = null;
        $note = $this->stored()['1']['pendinggrant'];

        foreach (['bound to the old solve' => $bound, 'from before identities' => $legacy] as $what => $data) {
            $task = new retry_stash_grant();
            $task->set_custom_data($data);
            ob_start();
            $task->execute();
            $log = ob_get_clean();
            $this->assertStringContainsString('refused (notowed)', $log, $what);
            $this->assertSame(0, $this->held('local', $item), "$what: paid a debt it was not queued for");
            $this->assertSame($note, $this->stored()['1']['pendinggrant'], "$what: changed the new debt's note");
        }
        $this->run_retries();
        $this->assertSame(1, $this->held('local', $item), 'The new debt was not paid once.');

        // A note of the old era (no identity) is what an old task stands for: that one it pays.
        \local_stackmathgame\local\service\lifecycle::clear_progress([$this->fixturecmid]);
        $DB->delete_records('local_stackmathgame_inventory', ['profileid' => $profileid]);
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, 3), 1);
        $DB->delete_records('local_stackmathgame_inventory', ['profileid' => $profileid]);
        $this->edit(static function (array $progress) use ($layout): array {
            $key = array_key_first($progress['activities']);
            unset($progress['activities'][$key]['slots']['1']['grants']);
            $progress['activities'][$key]['slots']['1']['pendinggrant'] = ['bridge' => 'stash', 'since' => time(),
                'qbe' => $layout[1], 'stashitemid' => 0, 'itemkey' => ''];
            return $progress;
        });
        $task = new retry_stash_grant();
        $task->set_custom_data($legacy);
        ob_start();
        $task->execute();
        ob_end_clean();
        $this->assertSame(1, $this->held('local', $item), 'The old-era debt was lost.');
    }

    /**
     * Clearing a debt that can no longer be paid clears only that scene's own note (re-audit
     * 21.12., #24): a random slot that drew the same question keeps its owed grant.
     */
    public function test_clearing_one_scenes_debt_leaves_another_scene_of_the_question(): void {
        global $DB;
        $this->reward_path('local');
        $layout = $this->layout();
        $a = $layout[1];
        $category = (int)$DB->get_field('question_bank_entries', 'questioncategoryid', ['id' => $a]);
        $this->solve_slot($this->student, $this->start_attempt_as($this->student), 1);
        $this->make_slot_random(1, $category);
        $this->set_fixed(2, $a);
        $note = static fn(string $id): array => ['id' => $id, 'bridge' => 'stash', 'since' => time(), 'qbe' => $a,
            'stashitemid' => 0, 'itemkey' => ''];
        $this->edit(static function (array $progress) use ($a, $note): array {
            $key = array_key_first($progress['activities']);
            unset($progress['activities'][$key]['slots']['1']['grants']);
            $progress['activities'][$key]['slots']['1']['pendinggrant'] = $note('random');
            // The fixed scene: answered, not solved, with a note left over.
            $progress['activities'][$key]['slots']['2'] = ['qbe' => $a, 'state' => 'gradedwrong', 'fraction' => 0.0,
                'solved' => 0, 'attempts' => 1, 'pendinggrant' => $note('fixed')];
            return $progress;
        });
        $result = stash_bridge::grant_once($this->profile(), $this->fixturecmid, $this->fixturequizid, 2, ['qbe' => $a], $a);
        $this->assertSame('notsolved', $result['refused'] ?? null, json_encode($result));
        $stored = $this->stored();
        $this->assertEmpty($stored['2']['pendinggrant'] ?? null, 'The unpayable note was not cleared.');
        $this->assertSame('random', $stored['1']['pendinggrant']['id'] ?? null, 'The other scene\'s debt was cleared.');
    }
    /**
     * An answer the question engine stored and the game refused to count right after (a busy or
     * changed scene) asks for no native resubmission (re-audit 21.12., #5): qesaved, no fallback,
     * one stored step, nothing counted. Checked again, it is counted once. The browser test does the
     * same with a real concurrent holder of the scene's lock (runtime-rest.spec.js).
     */
    public function test_a_stored_answer_the_game_did_not_count_asks_for_no_native_resubmission(): void {
        $attempt = $this->start_attempt_as($this->student);
        // Refused right after the question engine stored the answer, before anything of the game
        // was decided or written - as a busy scene or a changed one refuses it.
        \local_stackmathgame\external\submit_answer::$afterqesaved = static function (): void {
            throw new \moodle_exception('submitanswerbusy', 'local_stackmathgame');
        };
        try {
            $refused = $this->solve_slot($this->student, $attempt, 1);
        } finally {
            \local_stackmathgame\external\submit_answer::$afterqesaved = null;
        }
        $this->assertDebuggingCalled();
        $this->assertFalse($refused['processed']);
        $this->assertTrue($refused['qesaved']);
        $this->assertFalse($refused['requiresnativefallback'], 'A stored answer would be sent natively a second time.');
        $this->assertSame(0, (int)$refused['xpdelta']);
        $this->assertFalse($refused['firstsolve']);
        $this->assertFalse(profile_service::is_slot_solved($this->profile(), 1, $this->fixturecmid), 'Counted although refused.');
        $qa = \mod_quiz\quiz_attempt::create((int)$attempt->get_attemptid())->get_question_attempt(1);
        $this->assertSame(2, $qa->get_num_steps(), 'Not exactly one stored step.');

        $counted = $this->solve_slot($this->student, $attempt, 1);
        $this->assertTrue($counted['processed']);
        $this->assertTrue($counted['firstsolve']);
        $xp = (int)$this->profile()->xp;
        $again = $this->solve_slot($this->student, $attempt, 1);
        $this->assertFalse($again['firstsolve']);
        $this->assertSame(0, (int)$again['xpdelta']);
        $this->assertSame($xp, (int)$this->profile()->xp);
    }

    /**
     * An owed grant carries its solve's identity and the item planned at that solve, from the start
     * (re-audit 22.12.2026, #21/#24): the note, the queued task and the solve agree; a reward changed
     * afterwards is not paid for this solve, and the item earned is refused as "itemchanged" - once,
     * for good. The local inventory path carries the planned key the same way.
     *
     * @dataProvider payment_paths
     * @param string $path stash or local.
     */
    public function test_an_owed_grant_is_bound_to_its_solve_and_the_item_planned_then(string $path): void {
        global $DB;
        $item = $this->reward_path($path);
        $owed = $this->solve_with_owed_grant();
        $entry = $this->stored()['1'];
        $this->assertNotEmpty($entry['solveid'] ?? '', 'The solve has no identity.');
        $this->assertSame($entry['solveid'], $owed['solveid'] ?? null, 'The note is not bound to its solve.');
        $tasks = $DB->get_records('task_adhoc', ['classname' => '\\' . retry_stash_grant::class]);
        $this->assertCount(1, $tasks);
        $data = json_decode((string)reset($tasks)->customdata, true);
        $this->assertSame($entry['solveid'], $data['solveid'], 'The task is not bound to its solve.');
        $this->assertSame($owed['id'], $data['pendingid']);
        $this->assertSame((int)($entry['rewardplan']['stashitemid'] ?? -1), (int)$data['stashitemid']);
        $this->assertSame((string)($entry['rewardplan']['itemkey'] ?? '-'), (string)$data['itemkey']);
        if ($path === 'local') {
            $this->assertNotSame('', (string)$data['itemkey'], 'No planned local key.');
            $this->run_retries();
            $this->assertSame(1, $this->held($path, $item), 'The planned local reward was not paid once.');
            return;
        }
        $this->assertSame($item, (int)$data['stashitemid']);
        // The teacher gives the scene another reward before the retry runs.
        $other = (int)$DB->insert_record('block_stash_items', (object)[
            'stashid' => (int)$DB->get_field('block_stash_items', 'stashid', ['id' => $item]), 'name' => 'Other',
            'detail' => '', 'detailformat' => FORMAT_HTML, 'amounttopickup' => 0, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $config = flow_service::get_slot_config($this->fixturecmid, 1);
        $config['rewards']['stash'] = ['itemid' => $other, 'quantity' => 1];
        $this->assertSame([], flow_service::save_slot_config($this->fixturecmid, 1, $config));
        $this->run_retries();
        $this->run_retries();
        $this->assertSame(0, $this->held('stash', $other), 'The new reward was paid for a solve that did not earn it.');
        $this->assertSame(0, $this->held('stash', $item), 'The earned item is no longer the reward.');
        $stored = $this->stored()['1'];
        $this->assertSame('itemchanged', $stored['grants']['stash']['refused'] ?? null);
        $this->assertEmpty($stored['pendinggrant'] ?? null);
    }

    /**
     * The quantity belongs to the debt (re-audit 23.12.2026, C): changed after the solve - for the
     * same item - the quantity planned at the solve is paid, at the retry and at the answer itself;
     * the next solve after a reset is another debt and gets the quantity configured then.
     *
     * @dataProvider payment_paths
     * @param string $path stash or local.
     */
    public function test_an_owed_grant_pays_the_quantity_planned_at_its_solve(string $path): void {
        $item = $this->reward_path($path);
        $quantity = function (int $n) use ($path, $item): void {
            if ($path === 'stash') {
                $config = flow_service::get_slot_config($this->fixturecmid, 1);
                $config['rewards']['stash'] = ['itemid' => $item, 'quantity' => $n];
                $this->assertSame([], flow_service::save_slot_config($this->fixturecmid, 1, $config));
            }
        };
        $planned = $path === 'stash' ? 3 : 1;
        $quantity(3);
        $this->solve_with_owed_grant();
        $this->assertSame($planned, (int)$this->stored()['1']['rewardplan']['quantity']);
        if ($path === 'local') {
            // The local inventory has no setting for a quantity: the plan alone decides it.
            $planned = 2;
            $this->edit(static function (array $progress): array {
                $progress['activities'][array_key_first($progress['activities'])]['slots']['1']['rewardplan']['quantity'] = 2;
                return $progress;
            });
        }
        $quantity(7);
        $sink = $this->redirectEvents();
        $this->run_retries();
        $this->run_retries();
        $this->assertSame($planned, $this->held($path, $item), 'Not the quantity earned.');
        $stored = $this->stored()['1'];
        $this->assertSame($planned, (int)$stored['grants']['stash']['quantity'], 'The ledger names another quantity.');
        $this->assertEmpty($stored['pendinggrant'] ?? null);
        $this->assertCount(1, array_filter(
            $sink->get_events(),
            static fn($e) => $e instanceof \local_stackmathgame\event\stash_item_granted
        ));
        $sink->close();

        // Reset and solved again: another solve, another contract - today's.
        $this->edit(static function (array $progress): array {
            unset($progress['activities'][array_key_first($progress['activities'])]['slots']['1']);
            return $progress;
        });
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, 2), 1);
        $this->assertSame($planned + ($path === 'stash' ? 7 : 1), $this->held($path, $item));
    }

    /**
     * The ledger alone stops a second payment: the grant of a solve that has been paid, asked for again
     * with exactly that solve's binding - a fallback task queued by a request whose answer was lost, say
     * - decides nothing and pays nothing. (Found missing by the mutation check: the note of an owed grant
     * had always caught it first.)
     *
     * @dataProvider payment_paths
     * @param string $path stash or local.
     */
    public function test_a_paid_solve_is_not_paid_again_on_the_same_binding(string $path): void {
        $item = $this->reward_path($path);
        $this->solve_slot($this->student, $this->start_attempt_as($this->student, 1), 1);
        $this->assertSame(1, $this->held($path, $item));
        $entry = $this->stored()['1'];
        $again = stash_bridge::grant_once(
            $this->profile(),
            $this->fixturecmid,
            $this->fixturequizid,
            1,
            $entry,
            (int)$entry['qbe'],
            (int)($entry['rewardplan']['stashitemid'] ?? 0),
            (string)($entry['rewardplan']['itemkey'] ?? ''),
            '',
            0,
            true,
            (string)$entry['solveid']
        );
        $this->assertNull($again);
        $this->assertSame(1, $this->held($path, $item), 'Paid twice for one solve.');
    }

    /**
     * What a debt turns into when its reward is gone by the time it is paid (C): the item deleted -
     * refused; a reward refused when it was earned stays refused after the configuration is
     * corrected.
     */
    public function test_a_deleted_and_a_corrected_reward_plan(): void {
        global $DB;
        $item = $this->reward_path('stash');
        $plan = function (array $change): void {
            $this->edit(static function (array $progress) use ($change): array {
                $key = array_key_first($progress['activities']);
                $entry = &$progress['activities'][$key]['slots']['1'];
                $entry['rewardplan'] = array_filter(
                    array_merge($entry['rewardplan'], $change),
                    static fn($v) => $v !== false
                );
                return $progress;
            });
        };
        $this->solve_with_owed_grant();
        $plan(['kind' => 'refused', 'refused' => 'foreignitem', 'quantity' => 0]);
        $this->run_retries();
        $this->assertSame(0, $this->held('stash', $item), 'A reward refused at the solve was paid later.');
        $this->assertSame('foreignitem', $this->stored()['1']['grants']['stash']['refused'] ?? null);

        $this->student = $this->create_enrolled_student();
        $this->solve_with_owed_grant();
        $DB->delete_records('block_stash_items', ['id' => $item]);
        $this->run_retries();
        $this->resetDebugging();
        $this->assertSame(0, $this->held('stash', $item));
        $this->assertSame('foreignitem', $this->stored()['1']['grants']['stash']['refused'] ?? null);
    }

    /**
     * Debts from before the quantity was recorded (re-audit 2026122300, C).
     *
     * @return array[] Name => [the solve has an identity (2026122200) or not (older)].
     */
    public static function old_debts(): array {
        return ['of 2026122200' => [true], 'from before solve identities' => [false]];
    }

    /**
     * An owed grant of slot 1 as an older version left it: reward 3 x the item, no quantity recorded.
     *
     * @param bool $solveid Whether the solve has an identity.
     * @return int The block_stash item.
     */
    private function old_debt(bool $solveid): int {
        global $DB;
        $item = $this->reward_path('stash');
        $this->set_quantity($item, 3);
        $this->solve_with_owed_grant();
        $this->edit(static function (array $progress) use ($solveid): array {
            $entry = &$progress['activities'][array_key_first($progress['activities'])]['slots']['1'];
            unset($entry['pendinggrant']['quantity'], $entry['rewardplan']['kind'], $entry['rewardplan']['quantity']);
            unset($entry['rewardplan']['refused']);
            if (!$solveid) {
                unset($entry['solveid'], $entry['rewardplan'], $entry['pendinggrant']['solveid']);
            }
            return $progress;
        });
        if (!$solveid) {
            foreach ($DB->get_records('task_adhoc', ['classname' => '\\' . retry_stash_grant::class]) as $task) {
                $data = json_decode($task->customdata);
                $data->solveid = '';
                $DB->set_field('task_adhoc', 'customdata', json_encode($data), ['id' => $task->id]);
            }
        }
        return $item;
    }

    /**
     * Configure how many of the item slot 1 pays.
     *
     * @param int $item The block_stash item.
     * @param int $quantity The quantity.
     */
    private function set_quantity(int $item, int $quantity): void {
        $config = flow_service::get_slot_config($this->fixturecmid, 1);
        $config['rewards']['stash'] = ['itemid' => $item, 'quantity' => $quantity];
        $this->assertSame([], flow_service::save_slot_config($this->fixturecmid, 1, $config));
    }

    /**
     * Not touched since before the solve, the configuration is what was earned: paid, once.
     *
     * @dataProvider old_debts
     * @param bool $solveid Whether the solve has an identity.
     */
    public function test_an_old_debt_is_paid_when_its_quantity_is_shown(bool $solveid): void {
        global $DB;
        $item = $this->old_debt($solveid);
        $solvedat = (int)$this->stored()['1']['solvedat'];
        $DB->set_field('local_stackmathgame_questionmap', 'timemodified', $solvedat - 1, ['cmid' => $this->fixturecmid]);
        $sink = $this->redirectEvents();
        $this->run_retries();
        $this->run_retries();
        $this->assertSame(3, $this->held('stash', $item));
        $this->assertSame(3, (int)$this->stored()['1']['grants']['stash']['quantity']);
        $this->assertCount(1, $this->granted($sink));
        $this->assertSame([], stash_bridge::open_debts());
    }

    /**
     * Same item, another amount since: neither today's amount is paid nor the debt dropped. It stays
     * open, named once in the log, until an administrator settles it - once.
     *
     * @dataProvider old_debts
     * @param bool $solveid Whether the solve has an identity.
     */
    public function test_an_old_debt_of_unknown_quantity_stays_open_until_settled(bool $solveid): void {
        global $DB;
        $item = $this->old_debt($solveid);
        $this->set_quantity($item, 7);
        $sink = $this->redirectEvents();
        $this->run_retries();
        $this->run_retries();
        $this->assertSame(0, $this->held('stash', $item), 'An amount nobody recorded was paid.');
        $entry = $this->stored()['1'];
        $this->assertSame('quantityunknown', $entry['pendinggrant']['unresolved']);
        $this->assertArrayNotHasKey('stash', (array)($entry['grants'] ?? []), 'Decided for good without evidence.');
        $this->assertSame(0, $DB->count_records('task_adhoc', ['classname' => '\\' . retry_stash_grant::class]));
        $this->assertSame(1, $DB->count_records('local_stackmathgame_eventlog', ['eventtype' => 'grant_open']));
        $this->assertCount(0, $this->granted($sink));

        $debts = stash_bridge::open_debts();
        $this->assertCount(1, $debts);
        $paid = stash_bridge::settle_open_debt($debts[0], 3);
        $this->assertTrue($paid['stash']);
        $this->assertSame(3, $this->held('stash', $item));
        $this->assertSame(3, (int)$this->stored()['1']['grants']['stash']['quantity']);
        $this->assertCount(1, $this->granted($sink));
        $this->assertSame([], stash_bridge::open_debts());
        $this->assertNull(stash_bridge::settle_open_debt($debts[0], 3), 'Settled twice.');
        $this->run_retries();
        $this->assertSame(3, $this->held('stash', $item));
    }

    /**
     * No solve time recorded, the debt closed unpaid by an administrator, and a debt that was paid
     * already: nothing is paid in any of them.
     */
    public function test_an_old_debt_closed_or_paid_already_pays_nothing(): void {
        $item = $this->old_debt(true);
        $this->edit(static function (array $progress): array {
            unset($progress['activities'][array_key_first($progress['activities'])]['slots']['1']['solvedat']);
            return $progress;
        });
        $this->run_retries();
        $debts = stash_bridge::open_debts();
        $this->assertCount(1, $debts);
        $this->assertSame('closed', stash_bridge::settle_open_debt($debts[0], 0)['refused']);
        $this->assertSame('closed', $this->stored()['1']['grants']['stash']['refused']);
        $this->assertSame([], stash_bridge::open_debts());

        $this->student = $this->create_enrolled_student();
        $this->set_quantity($item, 3);
        $this->solve_with_owed_grant();
        $this->edit(static function (array $progress): array {
            $entry = &$progress['activities'][array_key_first($progress['activities'])]['slots']['1'];
            unset($entry['pendinggrant']['quantity'], $entry['rewardplan']['kind'], $entry['rewardplan']['quantity']);
            $entry['grants'] = ['stash' => ['itemkey' => 'x', 'quantity' => 3, 'time' => time()]];
            return $progress;
        });
        $this->run_retries();
        $this->assertSame(0, $this->held('stash', $item), 'Paid beside its ledger.');
        $this->assertSame([], stash_bridge::open_debts());
    }

    /**
     * The grant events a sink caught.
     *
     * @param \phpunit_event_sink $sink The sink.
     * @return array The stash_item_granted events.
     */
    private function granted(\phpunit_event_sink $sink): array {
        return array_filter($sink->get_events(), static fn($e) => $e instanceof \local_stackmathgame\event\stash_item_granted);
    }
}
