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

/**
 * Load Moodle for PHPStan, so that core classes and functions are known (issue #32).
 *
 * Developer tool, not part of the release. MOODLE_ROOT names the site's code directory.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState
if (PHP_SAPI !== 'cli' || !getenv('MOODLE_ROOT')) {
    die('CLI only, with MOODLE_ROOT set.');
}
define('CLI_SCRIPT', true);
define('CACHE_DISABLE_ALL', true);
require(getenv('MOODLE_ROOT') . '/config.php');
global $CFG;
// PHPStan looks up class names core has renamed; the notices about them are not about this plugin.
$CFG->debug = 0;
$CFG->debugdeveloper = false;
foreach (
    ['lib/adminlib.php', 'lib/formslib.php', 'lib/upgradelib.php', 'lib/clilib.php', 'lib/filelib.php',
        'lib/externallib.php', 'lib/questionlib.php', 'mod/quiz/lib.php', 'mod/quiz/locallib.php', 'course/lib.php',
        'backup/util/includes/backup_includes.php', 'backup/util/includes/restore_includes.php',
        'backup/moodle2/backup_custom_fields.php', 'backup/moodle2/restore_custom_fields.php',
        'backup/moodle2/backup_plugin.class.php', 'backup/moodle2/restore_plugin.class.php',
        'backup/moodle2/backup_local_plugin.class.php', 'backup/moodle2/restore_local_plugin.class.php'] as $file
) {
    if (is_file($CFG->dirroot . '/' . $file)) {
        require_once($CFG->dirroot . '/' . $file);
    }
}
