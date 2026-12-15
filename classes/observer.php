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

    /**
     * After a teacher changed a quiz's structure, bring the stored map in step (issue #27).
     *
     * Read paths compute the map instead of writing it, so the stored rows would otherwise stay
     * as they were until the next save - and backups, the privacy export and the flow page's
     * stored ids read the stored rows. The teacher's change is the authorised mutation the write
     * belongs to. Quizzes without a game configuration are left alone: nothing is created for them.
     *
     * @param \core\event\base $event A mod_quiz slot or page event.
     */
    public static function quiz_structure_changed(\core\event\base $event): void {
        $cmid = (int)$event->contextinstanceid;
        if ($cmid <= 0 || !\local_stackmathgame\game\quiz_configurator::get_plugin_config($cmid)) {
            return;
        }
        try {
            \local_stackmathgame\local\service\question_map_service::ensure_for_cmid($cmid);
        } catch (\moodle_exception $e) {
            // The quiz is being deleted or is not a supported activity any more; the next read
            // computes the map anyway, so a failed write here loses nothing.
            debugging('local_stackmathgame: map not synchronised after a quiz change: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }
}
