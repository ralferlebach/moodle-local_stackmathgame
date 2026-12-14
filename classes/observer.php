<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_stackmathgame;

/**
 * Event observers.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class observer {
    /**
     * After a course reset that deleted quiz attempts, clear the scene progress of its quizzes.
     *
     * @param \core\event\course_reset_ended $event The event.
     */
    public static function course_reset_ended(\core\event\course_reset_ended $event): void {
        $options = (array)($event->other['reset_options'] ?? []);
        if (empty($options['reset_quiz_attempts'])) {
            return;
        }
        \local_stackmathgame\local\service\lifecycle::reset_course((int)$event->courseid);
    }
}
