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
 * Coverage scope for this plugin.
 *
 * Everything the plugin runs in production counts (issue #32): the classes, the library, the page
 * scripts, settings, database definitions and upgrade steps, backup/restore and the CLI scripts.
 * PHPUnit does not reach the page scripts - Behat and Playwright do - and that is visible here as
 * uncovered code, not hidden by leaving them out. What is left out, and why, is listed in
 * tools/coverage_gate.php, which also fails when a file of this scope is missing from a report.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

// Deliberately the global class name: on Moodle 4.5 that IS the class, and on 5.x it is a
// maintained alias for \core\test\phpunit\coverage_info. The namespaced name does not exist on
// 4.5, so using it breaks PHPUnit initialisation on a supported version.

/**
 * Coverage scope definition for this plugin.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
return new class extends \phpunit_coverage_info {
    /** @var array Directories whose files are included in coverage. */
    protected $includelistfolders = [
        'backup',
        'classes',
        'cli',
        'db',
    ];

    /** @var array Individual files included in coverage. */
    protected $includelistfiles = [
        'flow.php',
        'lib.php',
        'quiz_settings.php',
        'settings.php',
        'studio.php',
    ];

    /** @var array Test support that lives below classes/ so that other plugins' tests can load it. */
    protected $excludelistfolders = [
        'classes/tests',
    ];
};
