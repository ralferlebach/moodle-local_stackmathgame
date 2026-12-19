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

namespace local_stackmathgame\local\service;

/**
 * The unpenalised mark of a question attempt, now or as it stood at a given time.
 *
 * get_fraction() is the mark after penalties. adaptivemultipart records the unpenalised result of
 * each potential response tree as -_rawfraction_<prtname>, and that is the honest answer to "was
 * this correct": STACK makes a student validate their input before it grades, that validation
 * carries the question's penalty, and a first-time correct answer therefore never reaches the full
 * mark. Judging correctness by the penalised figure would keep the next scene shut for a right
 * answer.
 *
 * Each tree's raw fraction is its own 0..1 and is recorded only in the step that graded it. The
 * question's mark is therefore the weighted sum, over all of its trees, of each tree's latest raw
 * fraction - a tree not graded yet counts 0. Adding up only the trees of the last step, unweighted,
 * made one right part of a four-part question read as fully solved (issue #19).
 *
 * The same rule, cut off at a point in time, is the evidence the scene attribution of the upgrade
 * uses (issue #22): what the player had reached when the scene entry was written, not what a later
 * attempt reached.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class answer_mark {
    /**
     * The unpenalised mark, 0..1.
     *
     * @param \question_attempt $qa The question attempt.
     * @param int|null $until Only steps created at or before this time count; null for all.
     * @return float|null The mark, or null when the question had not been graded (by then).
     */
    public static function raw_fraction(\question_attempt $qa, ?int $until = null): ?float {
        $steps = [];
        foreach ($qa->get_step_iterator() as $step) {
            if ($until === null || (int)$step->get_timecreated() <= $until) {
                $steps[] = $step;
            }
        }
        if (!$steps) {
            return null;
        }
        $question = $qa->get_question(false);
        $weights = method_exists($question, 'get_parts_and_weights')
            ? array_filter(array_map('floatval', (array)$question->get_parts_and_weights()), static fn($w) => $w > 0)
            : [];
        if ($weights) {
            $latest = [];
            foreach (array_reverse($steps) as $step) {
                foreach (array_keys($weights) as $part) {
                    if (array_key_exists($part, $latest)) {
                        continue;
                    }
                    $value = $step->get_behaviour_var('_rawfraction_' . $part);
                    if ($value !== null && $value !== '') {
                        $latest[$part] = (float)$value;
                    }
                }
                if (count($latest) === count($weights)) {
                    break;
                }
            }
            if ($latest) {
                $mark = 0.0;
                foreach ($weights as $part => $weight) {
                    $mark += $weight * min(1.0, max(0.0, $latest[$part] ?? 0.0));
                }
                return min(1.0, max(0.0, $mark / array_sum($weights)));
            }
        }
        if ($until === null) {
            $fraction = $qa->get_fraction();
            return $fraction === null ? null : (float)$fraction;
        }
        // As it stood then: the latest graded step up to that time, unpenalised where the
        // behaviour recorded it (adaptive: -_rawfraction).
        foreach (array_reverse($steps) as $step) {
            $raw = $step->get_behaviour_var('_rawfraction');
            if ($raw !== null && $raw !== '') {
                return min(1.0, max(0.0, (float)$raw));
            }
            if ($step->get_fraction() !== null) {
                return (float)$step->get_fraction();
            }
        }
        return null;
    }
}
