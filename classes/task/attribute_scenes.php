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
 * Decide each scene's question from the player's attempts, then number old tamed encounters
 * (issues #22, #30; upgrade 2026122300).
 *
 * Not done inside the upgrade itself: the decision loads the attempts through the question
 * engine, and during an upgrade Moodle runs with all caches disabled, where loading more than a
 * couple of questions fails ("You can only set identifiers on initial definition creation") and
 * every question after that comes back as a missing type - each scene would have been kept apart
 * for want of evidence. Run as an adhoc task, with caches, the same decision reads every attempt.
 * Both helpers are idempotent; a second run changes nothing. Both write each profile under its
 * lock on a fresh read (profile_service::modify_progress()): the task runs on a live site, where
 * players solve, are paid and are reset while it works (issue #22, AK05).
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class attribute_scenes extends \core\task\adhoc_task {
    /**
     * Queue the decision once.
     *
     * @param int $version The plugin version whose migration line it writes.
     * @return void
     */
    public static function queue(int $version): void {
        $task = new self();
        $task->set_component('local_stackmathgame');
        $task->set_custom_data(['version' => $version]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Decide, then number.
     *
     * @return void
     */
    public function execute() {
        global $CFG;
        require_once($CFG->dirroot . '/local/stackmathgame/db/upgradelib.php');
        $version = (int)($this->get_custom_data()->version ?? 2026122300);
        $report = local_stackmathgame_upgrade_attribute_scene_qbe($version);
        mtrace(sprintf(
            'local_stackmathgame: scene identity from submission records - %d attributed, %d confirmed, %d corrected, '
                . '%d kept apart as unattributed, %d left as answered meanwhile, in %d profiles',
            $report['attributed'],
            $report['confirmed'],
            $report['corrected'],
            $report['unattributed'],
            $report['skipped'],
            $report['profiles']
        ));
        $numbers = local_stackmathgame_upgrade_number_tamed();
        mtrace(sprintf(
            'local_stackmathgame: acquisition numbers - %d scenes numbered (%d in recorded ties), in %d profiles',
            $numbers['numbered'],
            $numbers['ties'],
            $numbers['profiles']
        ));
    }
}
