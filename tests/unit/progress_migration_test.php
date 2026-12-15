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

use local_stackmathgame\local\service\profile_service;
use local_stackmathgame\tests\game_quiz_testcase;

/**
 * The upgrade that moves stored scenes from bare slot numbers to their activity (issue #22).
 *
 * @package    local_stackmathgame
 * @covers     ::local_stackmathgame_upgrade_scope_progress_by_activity
 * @covers     ::local_stackmathgame_upgrade_withdraw_guessed_progress
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class progress_migration_test extends game_quiz_testcase {
    /** @var array Quiz A ids. */
    private array $a;
    /** @var array Quiz B ids. */
    private array $b;

    /**
     * Two game quizzes of the default label.
     */
    protected function setUp(): void {
        global $CFG;

        parent::setUp();
        require_once($CFG->dirroot . '/local/stackmathgame/db/upgradelib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->create_game_quiz(2);
        $this->a = ['quizid' => $this->fixturequizid, 'cmid' => $this->fixturecmid];
        $this->create_game_quiz(2);
        $this->b = ['quizid' => $this->fixturequizid, 'cmid' => $this->fixturecmid];
    }

    /**
     * A student with an old-shape profile and attempts on the given quizzes.
     *
     * @param array $quizzes Quizzes the student attempted.
     * @param int $lastquizid The quiz last played.
     * @return int The profile id.
     */
    private function legacy_profile(array $quizzes, int $lastquizid): int {
        global $DB;

        $user = $this->getDataGenerator()->create_user();
        foreach ($quizzes as $quiz) {
            $DB->insert_record('quiz_attempts', (object)[
                'quiz' => $quiz['quizid'], 'userid' => $user->id, 'attempt' => 1, 'uniqueid' => random_int(100000, 999999999),
                'layout' => '1,0', 'currentpage' => 0, 'preview' => 0, 'state' => 'inprogress',
                'timestart' => time(), 'timefinish' => 0, 'timemodified' => time(), 'timemodifiedoffline' => 0,
            ]);
        }
        $profile = profile_service::get_or_create_for_quiz((int)$user->id, $this->a['quizid']);
        $DB->update_record('local_stackmathgame_profile', (object)[
            'id' => $profile->id,
            'lastquizid' => $lastquizid,
            'progressjson' => json_encode([
                'slots' => ['1' => ['state' => 'gradedright', 'solved' => 1, 'fraction' => 1.0]],
                'lastslot' => 1,
            ]),
        ]);
        return (int)$profile->id;
    }

    /**
     * The stored progress.
     *
     * @param int $profileid The profile.
     * @return array Decoded progressjson.
     */
    private function progress(int $profileid): array {
        global $DB;
        return json_decode($DB->get_field('local_stackmathgame_profile', 'progressjson', ['id' => $profileid]), true);
    }

    /**
     * With attempts on one quiz only, the entries are that quiz's.
     */
    public function test_one_quiz_moves_with_certainty(): void {
        $id = $this->legacy_profile([$this->a], $this->a['quizid']);

        $report = local_stackmathgame_upgrade_scope_progress_by_activity();

        $this->assertSame(1, $report['moved']);
        $progress = $this->progress($id);
        $this->assertArrayNotHasKey('slots', $progress);
        $this->assertArrayNotHasKey('legacyslots', $progress);
        $this->assertSame(1, profile_service::node_slots($progress, $this->a['cmid'])[1]['solved']);
        $this->assertSame([], profile_service::node_slots($progress, $this->b['cmid']));
        $this->assertSame('moved', end($progress['migrations'])['result']);
        $this->assertSame($this->a['cmid'], end($progress['migrations'])['target']);
        $this->assertSame(1, $progress['lastslot'], 'Unrelated progress was lost.');
    }

    /**
     * With attempts on two quizzes, the entries cannot be told apart: nothing becomes active.
     *
     * The quiz last played is not evidence (issue #22, AK04): giving it the entries would hand out
     * solves for questions the player may never have answered there.
     */
    public function test_two_quizzes_attribute_nothing_and_keep_a_trace(): void {
        $id = $this->legacy_profile([$this->a, $this->b], $this->b['quizid']);

        $report = local_stackmathgame_upgrade_scope_progress_by_activity();

        $this->assertSame(['moved' => 0, 'guessed' => 0, 'kept' => 1], $report);
        $progress = $this->progress($id);
        $this->assertSame([], profile_service::node_slots($progress, $this->a['cmid']));
        $this->assertSame([], profile_service::node_slots($progress, $this->b['cmid']));
        $this->assertSame(1, $progress['legacyslots'][1]['solved']);
        $migration = end($progress['migrations']);
        $this->assertSame('kept', $migration['result']);
        $this->assertSame(0, $migration['target']);
        $this->assertEqualsCanonicalizing([$this->a['cmid'], $this->b['cmid']], $migration['candidates']);
    }

    /**
     * Without attempts, the quiz last played gets nothing either.
     */
    public function test_last_quiz_without_attempts_is_not_evidence(): void {
        $id = $this->legacy_profile([], $this->a['quizid']);

        $report = local_stackmathgame_upgrade_scope_progress_by_activity();

        $this->assertSame(1, $report['kept']);
        $progress = $this->progress($id);
        $this->assertSame([], profile_service::node_slots($progress, $this->a['cmid']));
        $this->assertSame(1, $progress['legacyslots'][1]['solved']);
    }

    /**
     * Write a profile as the 2026090254 step left it.
     *
     * @param string $result The recorded result: guessed or moved.
     * @param array $candidates The recorded candidates.
     * @param array $active The entries active on quiz B.
     * @param array $legacy The entries kept under legacyslots.
     * @param bool $attempted Whether the player has an attempt on quiz B.
     * @return int The profile id.
     */
    private function migrated_profile(string $result, array $candidates, array $active, array $legacy, bool $attempted): int {
        global $DB;

        $id = $this->legacy_profile($attempted ? [$this->b] : [], $this->b['quizid']);
        $progress = [
            'activities' => [(string)$this->b['cmid'] => ['slots' => $active]],
            'migrations' => [[
                'step' => 'scope_progress_by_activity', 'version' => 2026090254, 'time' => 1,
                'entries' => count($legacy) ?: count($active), 'result' => $result,
                'target' => $this->b['cmid'], 'candidates' => $candidates,
            ]],
        ];
        if ($legacy) {
            $progress['legacyslots'] = $legacy;
        }
        $DB->set_field('local_stackmathgame_profile', 'progressjson', json_encode($progress), ['id' => $id]);
        return $id;
    }

    /**
     * A guess is withdrawn where the entry is still the guessed copy; later play is kept.
     */
    public function test_guessed_entries_are_withdrawn_but_later_play_stays(): void {
        $guess = ['state' => 'gradedright', 'solved' => 1, 'fraction' => 1.0];
        $played = ['state' => 'gradedright', 'solved' => 1, 'fraction' => 0.5, 'time' => 99];
        $id = $this->migrated_profile(
            'guessed',
            [$this->a['cmid'], $this->b['cmid']],
            ['1' => $guess, '2' => $played],
            ['1' => $guess, '2' => $guess],
            true
        );

        $report = local_stackmathgame_upgrade_withdraw_guessed_progress();

        $this->assertSame(['withdrawn' => 1, 'profiles' => 1, 'unverifiable' => 0], $report);
        $progress = $this->progress($id);
        $slots = profile_service::node_slots($progress, $this->b['cmid']);
        $this->assertArrayNotHasKey(1, $slots, 'The guessed solve is still active.');
        $this->assertSame(0.5, $slots[2]['fraction'], 'Genuine later play was withdrawn.');
        $this->assertSame(1, $progress['legacyslots'][1]['solved'], 'The original entry was lost.');
        $line = end($progress['migrations']);
        $this->assertSame('withdraw_guessed_progress', $line['step']);
        $this->assertSame(['1'], $line['withdrawn']);
    }

    /**
     * Attributed without any candidate and never played since: withdrawn into legacyslots.
     */
    public function test_unproven_move_without_play_is_withdrawn(): void {
        $entry = ['state' => 'gradedright', 'solved' => 1, 'fraction' => 1.0];
        $id = $this->migrated_profile('moved', [], ['1' => $entry], [], false);

        $report = local_stackmathgame_upgrade_withdraw_guessed_progress();

        $this->assertSame(['withdrawn' => 1, 'profiles' => 1, 'unverifiable' => 0], $report);
        $progress = $this->progress($id);
        $this->assertSame([], profile_service::node_slots($progress, $this->b['cmid']));
        $this->assertSame(1, $progress['legacyslots'][1]['solved']);
    }

    /**
     * Played since: the entries cannot be told apart and are left, with a trace.
     */
    public function test_unproven_move_with_later_play_is_left_and_marked(): void {
        $entry = ['state' => 'gradedright', 'solved' => 1, 'fraction' => 1.0];
        $id = $this->migrated_profile('moved', [], ['1' => $entry], [], true);

        $report = local_stackmathgame_upgrade_withdraw_guessed_progress();

        $this->assertSame(['withdrawn' => 0, 'profiles' => 1, 'unverifiable' => 1], $report);
        $progress = $this->progress($id);
        $this->assertSame(1, profile_service::node_slots($progress, $this->b['cmid'])[1]['solved']);
        $this->assertSame('unverifiable', end($progress['migrations'])['result']);

        // And a second run leaves everything as it is.
        $once = $this->progress($id);
        $this->assertSame(
            ['withdrawn' => 0, 'profiles' => 0, 'unverifiable' => 0],
            local_stackmathgame_upgrade_withdraw_guessed_progress()
        );
        $this->assertSame($once, $this->progress($id));
    }

    /**
     * A certain move is not touched by the withdrawal.
     */
    public function test_a_certain_move_is_not_withdrawn(): void {
        $id = $this->legacy_profile([$this->a], $this->a['quizid']);
        local_stackmathgame_upgrade_scope_progress_by_activity();
        $once = $this->progress($id);

        $this->assertSame(0, local_stackmathgame_upgrade_withdraw_guessed_progress()['profiles']);
        $this->assertSame($once, $this->progress($id));
    }

    /**
     * Without any evidence, nothing is attributed and the entries stay traceable.
     */
    public function test_no_evidence_attributes_nothing(): void {
        $id = $this->legacy_profile([], 0);

        $report = local_stackmathgame_upgrade_scope_progress_by_activity();

        $this->assertSame(1, $report['kept']);
        $progress = $this->progress($id);
        $this->assertSame([], profile_service::node_slots($progress, $this->a['cmid']));
        $this->assertSame(1, $progress['legacyslots'][1]['solved']);
        $this->assertSame(0, end($progress['migrations'])['target']);
    }

    /**
     * Running it again changes nothing.
     */
    public function test_is_idempotent(): void {
        $id = $this->legacy_profile([$this->a], $this->a['quizid']);
        local_stackmathgame_upgrade_scope_progress_by_activity();
        $once = $this->progress($id);

        $report = local_stackmathgame_upgrade_scope_progress_by_activity();

        $this->assertSame(['moved' => 0, 'guessed' => 0, 'kept' => 0], $report);
        $this->assertSame($once, $this->progress($id));
    }
}
