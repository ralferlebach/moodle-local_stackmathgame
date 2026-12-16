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

namespace local_stackmathgame\local\service;

/**
 * What happens to game data when an activity or course is deleted or reset (issue #29).
 *
 * Owned by an activity, removed with it: its game configuration, its direction cards (question
 * map) and its legacy stash mappings - and, in every profile, the progress entries of its scenes.
 * Not removed: labels, designs and profiles. They are campaign- or site-wide and shared with
 * other activities; a player's score and XP are what they earned in the campaign.
 *
 * A course reset that deletes quiz attempts also clears the scene progress of the course's
 * quizzes, so a reset course does not show scenes as solved that its new attempts have not
 * solved. Configuration stays: a reset course runs the same game again.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class lifecycle {
    /**
     * Remove everything an activity owns.
     *
     * @param int $cmid The course-module.
     * @param int $quizid The quiz instance, 0 when not a quiz.
     */
    public static function delete_activity(int $cmid, int $quizid): void {
        global $DB;

        $DB->delete_records('local_stackmathgame_questionmap', ['cmid' => $cmid]);
        $DB->delete_records('local_stackmathgame', ['cmid' => $cmid]);
        if ($quizid > 0) {
            $DB->delete_records('local_stackmathgame_stashmap', ['quizid' => $quizid]);
        }
        self::clear_progress([$cmid]);
    }

    /**
     * Remove everything the activities of a course own.
     *
     * @param int $courseid The course.
     */
    public static function delete_course(int $courseid): void {
        global $DB;

        foreach ($DB->get_records('local_stackmathgame', ['courseid' => $courseid], '', 'id, cmid') as $config) {
            $quizid = (int)$DB->get_field_sql(
                'SELECT cm.instance FROM {course_modules} cm JOIN {modules} m ON m.id = cm.module AND m.name = :quiz
                  WHERE cm.id = :cmid',
                ['quiz' => 'quiz', 'cmid' => $config->cmid]
            );
            self::delete_activity((int)$config->cmid, $quizid);
        }
    }

    /**
     * Clear the scene progress of the course's quizzes, after a reset that deleted attempts.
     *
     * @param int $courseid The course.
     * @return int How many profiles changed.
     */
    public static function reset_course(int $courseid): int {
        global $DB;

        $cmids = $DB->get_fieldset_select('local_stackmathgame', 'cmid', 'courseid = :c', ['c' => $courseid]);
        return self::clear_progress(array_map('intval', $cmids));
    }

    /**
     * Remove the progress entries of some activities from every profile.
     *
     * @param int[] $cmids The activities.
     * @return int How many profiles changed.
     */
    public static function clear_progress(array $cmids): int {
        global $DB;

        if (!$cmids) {
            return 0;
        }
        $changed = 0;
        $like = $DB->sql_like('progressjson', ':needle');
        $rs = $DB->get_recordset_select(
            'local_stackmathgame_profile',
            $like,
            ['needle' => '%"' . profile_service::ACTIVITIES . '"%'],
            '',
            'id'
        );
        $ids = [];
        foreach ($rs as $row) {
            $ids[] = (int)$row->id;
        }
        $rs->close();
        foreach ($ids as $profileid) {
            // Read, change and write under one lock, so a submit on another quiz of the same label
            // that lands meanwhile is not overwritten (issue #22).
            $wrote = profile_service::modify_progress($profileid, static function (array $progress) use ($cmids): ?array {
                $before = count((array)($progress[profile_service::ACTIVITIES] ?? []))
                    + count((array)($progress['unattributed'] ?? []));
                foreach ($cmids as $cmid) {
                    unset($progress[profile_service::ACTIVITIES][(string)$cmid], $progress[profile_service::ACTIVITIES][$cmid]);
                    // Entries the 2026121600 upgrade could not attribute belong to the activity as well.
                    unset($progress['unattributed'][(string)$cmid], $progress['unattributed'][$cmid]);
                }
                $after = count((array)($progress[profile_service::ACTIVITIES] ?? []))
                    + count((array)($progress['unattributed'] ?? []));
                return $after !== $before ? $progress : null;
            });
            if ($wrote) {
                $changed++;
            }
        }
        return $changed;
    }
}
