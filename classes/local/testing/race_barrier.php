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

/**
 * A pause point for deterministic race tests between real processes.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_stackmathgame\local\testing;

/**
 * Lets a race test stop one process at a named point until it is told to go on (issues #22, #24).
 *
 * Two requests interleave in a particular order only by chance; a sleep makes that order likely,
 * not certain. tests/race/race_runner.php instead starts one CLI process with a pause point, waits
 * until that process has reached it, runs the competing process, and only then lets the first one
 * continue. Whether the competitor finished or had to wait for a lock is then a fact the test can
 * check, not a timing guess.
 *
 * Inert everywhere else: reach() returns at once unless the process is a CLI script that itself
 * defined LOCAL_STACKMATHGAME_RACE_DIR and LOCAL_STACKMATHGAME_RACE_PAUSE - which only the race
 * test's own child script does. No web request, cron run or unit test defines them.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class race_barrier {
    /** @var int Seconds a paused process waits for the go before it gives up. */
    const TIMEOUT = 60;

    /**
     * Pause here if this process was told to.
     *
     * @param string $point The pause point's name.
     */
    public static function reach(string $point): void {
        if (!defined('LOCAL_STACKMATHGAME_RACE_DIR') || !defined('LOCAL_STACKMATHGAME_RACE_PAUSE') || !CLI_SCRIPT) {
            return;
        }
        if (LOCAL_STACKMATHGAME_RACE_PAUSE !== $point) {
            return;
        }
        $dir = (string)LOCAL_STACKMATHGAME_RACE_DIR;
        file_put_contents($dir . '/' . $point . '.reached', (string)getmypid());
        $until = time() + self::TIMEOUT;
        while (!file_exists($dir . '/' . $point . '.go')) {
            if (time() > $until) {
                throw new \coding_exception('race_barrier: no go for ' . $point);
            }
            usleep(20000);
        }
    }
}
