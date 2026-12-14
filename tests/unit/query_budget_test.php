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

use local_stackmathgame\external\submit_answer;
use local_stackmathgame\local\service\flow_service;
use local_stackmathgame\local\service\question_map_service;
use local_stackmathgame\tests\game_quiz_testcase;

/**
 * Query and write budgets of the runtime paths (issue #27).
 *
 * Hard budgets: a direction-card lookup reads a constant number of rows, however long the quiz;
 * a read of an unchanged map writes nothing; a submit does not grow with the number of slots
 * beyond the one synchronisation of the request. The measured figures are printed so the
 * session protocol can quote them; they are informative, the assertions are the budget.
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\local\service\flow_service::get_slot_config
 * @covers     \local_stackmathgame\local\service\question_map_service::ensure_once
 * @covers     \local_stackmathgame\external\submit_answer
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class query_budget_test extends game_quiz_testcase {
    /**
     * Reads and writes made by a callable.
     *
     * @param callable $call The work.
     * @return array [reads, writes].
     */
    private function measure(callable $call): array {
        global $DB;
        $reads = $DB->perf_get_reads();
        $writes = $DB->perf_get_writes();
        $call();
        return [$DB->perf_get_reads() - $reads, $DB->perf_get_writes() - $writes];
    }

    /**
     * Repeated card lookups: constant reads, no writes, independent of the quiz length.
     */
    public function test_card_lookup_is_constant(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $figures = [];
        foreach ([10, 30] as $slots) {
            $this->create_game_quiz($slots);
            question_map_service::reset_request_cache();
            flow_service::get_slot_config($this->fixturecmid, 1);
            [$reads, $writes] = $this->measure(function () use ($slots): void {
                for ($i = 1; $i <= 5; $i++) {
                    flow_service::get_slot_config($this->fixturecmid, min($slots, $i * 2));
                }
            });
            $figures[$slots] = [$reads, $writes];
            $this->assertSame(0, $writes, "Card lookups wrote to the database ({$slots} slots).");
        }
        $this->assertSame($figures[10][0], $figures[30][0], 'Card lookups grow with the number of slots.');
        $this->assertLessThanOrEqual(10, $figures[30][0], 'Five card lookups need more than ten reads.');
    }

    /**
     * An unchanged quiz is synchronised without writes.
     */
    public function test_unchanged_map_writes_nothing(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->create_game_quiz(30);
        [, $writes] = $this->measure(fn() => question_map_service::ensure_for_cmid($this->fixturecmid));
        $this->assertSame(0, $writes);
    }

    /**
     * A wrong answer's submit costs about the same with 10 and with 30 slots.
     */
    public function test_submit_does_not_scale_with_slots(): void {
        $this->resetAfterTest();
        $figures = [];
        foreach ([10, 30] as $slots) {
            $this->setAdminUser();
            $this->create_game_quiz($slots);
            $student = $this->create_enrolled_student();
            $_POST['sesskey'] = sesskey();
            $quizobj = \mod_quiz\quiz_settings::create($this->fixturequizid, (int)$student->id);
            $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
            $quba->set_preferred_behaviour('immediatefeedback');
            $attempt = quiz_create_attempt($quizobj, 1, false, time(), false, (int)$student->id);
            quiz_start_new_attempt($quizobj, $quba, $attempt, 1, time());
            quiz_attempt_save_started($quizobj, $quba, $attempt);
            $attemptobj = \mod_quiz\quiz_attempt::create($attempt->id);
            $qa = $attemptobj->get_question_attempt(1);
            $answers = [
                ['name' => $qa->get_qt_field_name('answer'), 'value' => 'cat'],
                ['name' => $qa->get_control_field_name('sequencecheck'), 'value' => (string)$qa->get_sequence_check_count()],
            ];
            question_map_service::reset_request_cache();
            // What Moodle itself spends loading an attempt of this length (the submit loads it
            // twice: to process the answer and to read the result) is not this plugin's to save.
            $core = $this->measure(function () use ($attempt): void {
                \mod_quiz\quiz_attempt::create((int)$attempt->id)->get_question_attempt(1);
                \mod_quiz\quiz_attempt::create((int)$attempt->id)->get_question_attempt(1);
            });
            [$reads, $writes] = $this->measure(fn() => submit_answer::execute((int)$attempt->id, 1, $answers));
            $figures[$slots] = [$reads, $writes, $core[0]];
        }
        unset($_POST['sesskey']);
        // Informative figures for the session protocol.
        fwrite(STDERR, sprintf(
            "\n[query budget] submit, 10 slots: %d reads / %d writes (core attempt loading %d); "
                . "30 slots: %d reads / %d writes (core attempt loading %d)\n",
            $figures[10][0],
            $figures[10][1],
            $figures[10][2],
            $figures[30][0],
            $figures[30][1],
            $figures[30][2]
        ));
        // The plugin's own share - the submit minus Moodle's attempt loading - does not grow.
        $own10 = $figures[10][0] - $figures[10][2];
        $own30 = $figures[30][0] - $figures[30][2];
        $this->assertLessThanOrEqual($own10 + 3, $own30, 'The submit reads grow with the quiz length.');
        $this->assertLessThanOrEqual($figures[10][1] + 2, $figures[30][1], 'The submit writes grow with the quiz length.');
    }

    /**
     * The studio gallery is paginated and counts all active designs.
     */
    public function test_gallery_is_paginated(): void {
        global $DB;

        $this->resetAfterTest();
        $before = $DB->count_records('local_stackmathgame_design', ['isactive' => 1]);
        for ($i = 0; $i < 30; $i++) {
            $DB->insert_record('local_stackmathgame_design', (object)[
                'name' => sprintf('Gallery %02d', $i), 'slug' => 'gallery_' . $i, 'modecomponent' => 'stackmathgamemode_rpg',
                'isbundled' => 0, 'isactive' => 1, 'versioncode' => 1, 'narrativejson' => '{}', 'uijson' => '{}',
                'mechanicsjson' => '{}', 'assetmanifestjson' => '{}', 'importmetajson' => '{}',
                'timecreated' => time(), 'timemodified' => time(),
            ]);
        }
        $perpage = \local_stackmathgame\studio\theme_manager_studio::GALLERY_PERPAGE;
        [$first, $total] = \local_stackmathgame\studio\theme_manager_studio::export_page(0);
        [$second] = \local_stackmathgame\studio\theme_manager_studio::export_page(1);
        $this->assertSame($before + 30, $total);
        $this->assertCount($perpage, $first);
        $this->assertCount(min($perpage, $total - $perpage), $second);
        $this->assertSame([], array_intersect(array_column($first, 'id'), array_column($second, 'id')));
    }
}
