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
use local_stackmathgame\local\service\profile_service;

/**
 * Unit tests for profile_service (no DB needed).
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\local\service\profile_service
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class profile_service_test extends advanced_testcase {
    /**
     * A quiz with real questions: progress counts only for questions a quiz has (issue #22).
     *
     * @param int $questions How many questions, one per slot.
     * @return array [cmid, quiz record, slot => qbe]
     */
    private function quiz_with_questions(int $questions): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $quiz = $generator->create_module('quiz', ['course' => $generator->create_course()->id, 'questionsperpage' => 1]);
        $questiongenerator = $generator->get_plugin_generator('core_question');
        $category = $questiongenerator->create_question_category();
        for ($i = 0; $i < $questions; $i++) {
            quiz_add_quiz_question(
                $questiongenerator->create_question('shortanswer', null, ['category' => $category->id])->id,
                $quiz
            );
        }
        return [(int)$quiz->cmid, $quiz, $this->layout((int)$quiz->id)];
    }

    /**
     * The quiz's slot => question bank entry, read from the database.
     *
     * @param int $quizid The quiz.
     * @return array Slot => qbe.
     */
    private function layout(int $quizid): array {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT qs.slot, qr.questionbankentryid
               FROM {quiz_slots} qs
               JOIN {question_references} qr ON qr.itemid = qs.id AND qr.component = 'mod_quiz' AND qr.questionarea = 'slot'
              WHERE qs.quizid = :quizid",
            ['quizid' => $quizid]
        );
        $layout = [];
        foreach ($rows as $row) {
            $layout[(int)$row->slot] = (int)$row->questionbankentryid;
        }
        return $layout;
    }

    /**
     * Forget the request-scoped map views, as a new request would.
     */
    private function new_request(): void {
        foreach (['mapview', 'mapentries', 'mapsync'] as $area) {
            \cache::make_from_params(\cache_store::MODE_REQUEST, 'local_stackmathgame', $area)->purge();
        }
    }

    /**
     * Level calculation: boundary and typical values.
     *
     * @dataProvider xp_level_provider
     * @param int $xp Input XP.
     * @param int $expected Expected level.
     */
    public function test_calculate_level_from_xp(int $xp, int $expected): void {
        $this->assertSame($expected, profile_service::calculate_level_from_xp($xp));
    }

    /**
     * Data provider for test_calculate_level_from_xp.
     *
     * @return array<string, array{int, int}>
     */
    public static function xp_level_provider(): array {
        return [
            'zero xp is level 1' => [0, 1],
            '50 xp is level 1' => [50, 1],
            '99 xp is level 1' => [99, 1],
            '100 xp is level 2' => [100, 2],
            '199 xp is level 2' => [199, 2],
            '200 xp is level 3' => [200, 3],
            '500 xp is level 6' => [500, 6],
            'negative xp clamped to 1' => [-10, 1],
        ];
    }

    /**
     * Null returns empty array.
     */
    public function test_decode_json_field_null(): void {
        $this->assertSame([], profile_service::decode_json_field(null));
    }

    /**
     * Empty string returns empty array.
     */
    public function test_decode_json_field_empty_string(): void {
        $this->assertSame([], profile_service::decode_json_field(''));
    }

    /**
     * Valid JSON is decoded to the correct array.
     */
    public function test_decode_json_field_valid(): void {
        $result = profile_service::decode_json_field('{"key":"value","num":42}');
        $this->assertSame('value', $result['key']);
        $this->assertSame(42, $result['num']);
    }

    /**
     * Invalid JSON returns empty array.
     */
    public function test_decode_json_field_broken(): void {
        $this->assertSame([], profile_service::decode_json_field('{not valid json'));
    }

    /**
     * Missing slot returns empty string.
     */
    public function test_get_slot_state_missing(): void {
        $profile = (object)['progressjson' => json_encode(profile_service::node_patch(7, 2, ['state' => 'gradedright']))];
        $this->assertSame('', profile_service::get_slot_state($profile, 1, 7));
    }

    /**
     * Slot stored as scalar string is returned as-is.
     */
    public function test_get_slot_state_scalar(): void {
        [$cmid] = $this->quiz_with_questions(3);
        $profile = (object)[
            'progressjson' => json_encode(profile_service::node_patch($cmid, 3, ['state' => 'gradedright'])),
        ];
        $this->assertSame('gradedright', profile_service::get_slot_state($profile, 3, $cmid));
    }

    /**
     * Slot stored as array reads the 'state' key.
     */
    public function test_get_slot_state_array(): void {
        [$cmid] = $this->quiz_with_questions(2);
        $profile = (object)[
            'progressjson' => json_encode(profile_service::node_patch($cmid, 2, ['state' => 'gradedpartial', 'attempts' => 2])),
        ];
        $this->assertSame('gradedpartial', profile_service::get_slot_state($profile, 2, $cmid));
    }

    /**
     * First correct answer yields score+10, xp+5, solved=true.
     */
    public function test_deltas_first_correct(): void {
        $d = profile_service::calculate_submit_deltas('', 'gradedright');
        $this->assertSame(10, $d['score']);
        $this->assertSame(5, $d['xp']);
        $this->assertTrue($d['solved']);
    }

    /**
     * Already correct answer yields zeros (idempotent).
     */
    public function test_deltas_already_correct(): void {
        $d = profile_service::calculate_submit_deltas('gradedright', 'gradedright');
        $this->assertSame(0, $d['score']);
        $this->assertSame(0, $d['xp']);
        $this->assertTrue($d['solved']);
    }

    /**
     * First partial answer yields score+5, xp+2, solved=false.
     */
    public function test_deltas_first_partial(): void {
        $d = profile_service::calculate_submit_deltas('', 'gradedpartial');
        $this->assertSame(5, $d['score']);
        $this->assertSame(2, $d['xp']);
        $this->assertFalse($d['solved']);
    }

    /**
     * Wrong answer yields zeros and solved=false.
     */
    public function test_deltas_wrong(): void {
        $d = profile_service::calculate_submit_deltas('', 'gradedwrong');
        $this->assertSame(0, $d['score']);
        $this->assertSame(0, $d['xp']);
        $this->assertFalse($d['solved']);
    }

    /**
     * Upgrade from partial to correct yields score+10, xp+5.
     */
    public function test_deltas_upgrade_partial_to_correct(): void {
        $d = profile_service::calculate_submit_deltas('gradedpartial', 'gradedright');
        $this->assertSame(10, $d['score']);
        $this->assertSame(5, $d['xp']);
        $this->assertTrue($d['solved']);
    }

    /**
     * Empty progress gives all-zero summary.
     */
    public function test_build_summary_empty(): void {
        $profile = (object)['progressjson' => '[]', 'xp' => 0];
        $summary = profile_service::build_summary($profile);
        $this->assertSame(0, $summary['solvedcount']);
        $this->assertSame(0, $summary['partialcount']);
        $this->assertSame(0, $summary['trackedslots']);
        $this->assertSame(0, $summary['levelprogress']);
    }

    /**
     * Mixed slots are counted by the one solve policy (issue #9): the stored solve and best mark,
     * not the last question state.
     */
    public function test_build_summary_mixed_slots(): void {
        // Two activities of the label: the summary counts both, each scene once.
        [$a] = $this->quiz_with_questions(3);
        [$b] = $this->quiz_with_questions(2);
        // Each entry carries its question (node_patch() adds the qbe of the slot's question).
        $progress = array_replace_recursive(
            // From before marks were stored: the final state names keep their meaning.
            profile_service::node_patch($a, 1, ['state' => 'gradedright']),
            profile_service::node_patch($a, 2, ['state' => 'gradedwrong']),
            profile_service::node_patch($a, 3, ['state' => 'gradedpartial']),
            // Solved, then answered wrong: stays solved.
            profile_service::node_patch($b, 1, ['state' => 'gradedwrong', 'solved' => 1, 'fraction' => 1.0]),
            // Answered without full marks ("complete") is not solved.
            profile_service::node_patch($b, 2, ['state' => 'complete', 'solved' => 0, 'fraction' => 0.5])
        );
        $profile = (object)[
            'progressjson' => json_encode($progress),
            'xp' => 150,
        ];
        $summary = profile_service::build_summary($profile);
        $this->assertSame(2, $summary['solvedcount'], 'gradedright, and solved-then-wrong');
        $this->assertSame(2, $summary['partialcount'], 'gradedpartial, and complete at half marks');
        $this->assertSame(5, $summary['trackedslots'], '5 total slots');
        $this->assertSame(50, $summary['levelprogress'], '150 xp -> progress 50');
    }

    /**
     * The policy itself, for every shape a stored entry can have (issue #9).
     */
    public function test_entry_status_follows_the_stored_solve_and_best_mark(): void {
        $this->assertSame('solved', profile_service::entry_status(['state' => 'todo', 'solved' => 1, 'fraction' => 1.0]));
        $this->assertSame('solved', profile_service::entry_status(['state' => 'complete', 'fraction' => 1.0]));
        $this->assertSame('partial', profile_service::entry_status(['state' => 'complete', 'solved' => 0, 'fraction' => 0.4]));
        $this->assertSame('none', profile_service::entry_status(['state' => 'complete', 'solved' => 0, 'fraction' => 0.0]));
        $this->assertSame('none', profile_service::entry_status(['state' => 'complete']));
        $this->assertSame('solved', profile_service::entry_status('gradedright'));
        $this->assertSame('partial', profile_service::entry_status('gradedpartial'));
        $this->assertSame('none', profile_service::entry_status('complete'));
        $this->assertSame('none', profile_service::entry_status(null));
    }

    /**
     * The same slot number in two activities is two scenes (issue #22).
     */
    public function test_slots_are_scoped_by_activity(): void {
        [$a] = $this->quiz_with_questions(3);
        [$b] = $this->quiz_with_questions(3);
        $progress = array_replace_recursive(
            profile_service::node_patch($a, 3, ['state' => 'complete', 'solved' => 1, 'fraction' => 1.0]),
            profile_service::node_patch($b, 1, ['state' => 'gradedwrong', 'solved' => 0, 'fraction' => 0.0])
        );
        $profile = (object)['progressjson' => json_encode($progress)];

        $this->assertTrue(profile_service::is_slot_solved($profile, 3, $a));
        $this->assertFalse(profile_service::is_slot_solved($profile, 3, $b), 'Quiz b inherited quiz a\'s scene.');
        $this->assertSame([3 => true], profile_service::solved_slots($profile, $a));
        $this->assertSame([], profile_service::solved_slots($profile, $b));
        $this->assertSame(1.0, profile_service::get_slot_fraction($profile, 3, $a));
        $this->assertNull(profile_service::get_slot_fraction($profile, 3, $b));
    }

    /**
     * An entry without its question is attributed to nobody (issue #22, AK04): from the slot alone
     * it cannot be told which question was solved there.
     */
    public function test_an_entry_without_its_question_is_not_counted(): void {
        [$a] = $this->quiz_with_questions(2);
        $progress = [profile_service::ACTIVITIES => [(string)$a => [profile_service::SLOTS => [
            '1' => ['state' => 'complete', 'solved' => 1, 'fraction' => 1.0],
        ]]]];
        $profile = (object)['progressjson' => json_encode($progress), 'xp' => 0];
        $this->assertFalse(profile_service::is_slot_solved($profile, 1, $a));
        $this->assertSame(0, profile_service::build_summary($profile)['solvedcount']);
    }

    /**
     * Entries in the old shape (bare slot numbers) are not read as any activity's (issue #22).
     */
    public function test_legacy_slots_are_not_read(): void {
        $profile = (object)['progressjson' => json_encode(['slots' => ['3' => ['solved' => 1, 'state' => 'complete']]])];
        $this->assertFalse(profile_service::is_slot_solved($profile, 3, 11));
        $this->assertSame([], profile_service::solved_slots($profile, 11));
    }
}
