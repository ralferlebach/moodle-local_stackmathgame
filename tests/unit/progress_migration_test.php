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
     * With attempts on two quizzes, the last one played gets them, and the original is kept.
     */
    public function test_two_quizzes_use_the_last_played_and_keep_a_trace(): void {
        $id = $this->legacy_profile([$this->a, $this->b], $this->b['quizid']);

        $report = local_stackmathgame_upgrade_scope_progress_by_activity();

        $this->assertSame(1, $report['guessed']);
        $progress = $this->progress($id);
        $this->assertSame([], profile_service::node_slots($progress, $this->a['cmid']));
        $this->assertSame(1, profile_service::node_slots($progress, $this->b['cmid'])[1]['solved']);
        $this->assertSame(1, $progress['legacyslots'][1]['solved']);
        $migration = end($progress['migrations']);
        $this->assertSame('guessed', $migration['result']);
        $this->assertEqualsCanonicalizing([$this->a['cmid'], $this->b['cmid']], $migration['candidates']);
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
