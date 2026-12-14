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

namespace local_stackmathgame\task;

/**
 * Remove game log rows older than the configured retention (issue #23, AK05).
 *
 * The game log is diagnostic: what was submitted, prefetched and narrated. It is not needed for
 * the game to work - profiles hold the state - so it is kept only as long as the site decides
 * (local_stackmathgame/eventlogretentiondays; 0 keeps it).
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class purge_eventlog extends \core\task\scheduled_task {
    /** @var int Default retention in days. */
    const DEFAULT_DAYS = 365;

    /**
     * Task name.
     *
     * @return string The name.
     */
    public function get_name(): string {
        return get_string('task_purgeeventlog', 'local_stackmathgame');
    }

    /**
     * Delete the rows past retention.
     *
     * @return int How many rows were removed.
     */
    public function execute(): int {
        global $DB;

        $days = get_config('local_stackmathgame', 'eventlogretentiondays');
        $days = $days === false ? self::DEFAULT_DAYS : (int)$days;
        if ($days <= 0) {
            mtrace('local_stackmathgame: event log retention is off; nothing removed.');
            return 0;
        }
        $cutoff = time() - $days * DAYSECS;
        $count = $DB->count_records_select('local_stackmathgame_eventlog', 'timecreated < :cutoff', ['cutoff' => $cutoff]);
        $DB->delete_records_select('local_stackmathgame_eventlog', 'timecreated < :cutoff', ['cutoff' => $cutoff]);
        mtrace("local_stackmathgame: removed {$count} event log rows older than {$days} days.");
        return $count;
    }
}
