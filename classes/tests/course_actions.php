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

namespace local_stackmathgame\tests;

/**
 * Deleting and duplicating activities in tests, on every supported Moodle release.
 *
 * Moodle 5.2 deprecated course_delete_module() and duplicate_module() in favour of the course
 * format actions (MDL-86856); there they emit a debugging() notice, which PHPUnit 11 reports on the
 * MOODLE_502_STABLE cell of the CI. The format actions only gained delete() and duplicate() in 5.2,
 * so older releases keep the global functions.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class course_actions {
    /**
     * Whether this Moodle has the format actions for course modules (5.2 and later).
     *
     * @param string $action delete or duplicate
     * @return bool
     */
    private static function has(string $action): bool {
        return method_exists(\core_courseformat\local\cmactions::class, $action);
    }

    /**
     * Delete an activity at once (not in the background).
     *
     * @param int $cmid The course module id.
     */
    public static function delete_module(int $cmid): void {
        global $CFG;
        if (self::has('delete')) {
            $courseid = (int)get_coursemodule_from_id('', $cmid, 0, false, MUST_EXIST)->course;
            \core_courseformat\formatactions::cm($courseid)->delete($cmid);
            return;
        }
        require_once($CFG->dirroot . '/course/lib.php');
        course_delete_module($cmid);
    }

    /**
     * Duplicate an activity in its own section, as the course page does.
     *
     * @param \stdClass $course The course.
     * @param \stdClass $cm The course module to copy.
     * @return \cm_info|null The copy.
     */
    public static function duplicate_module(\stdClass $course, \stdClass $cm): ?\cm_info {
        global $CFG;
        if (self::has('duplicate')) {
            return \core_courseformat\formatactions::cm($course->id)->duplicate($cm->id);
        }
        require_once($CFG->dirroot . '/course/lib.php');
        return duplicate_module($course, $cm);
    }
}
