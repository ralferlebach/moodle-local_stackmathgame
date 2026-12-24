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
 * Version information for local_stackmathgame.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$plugin->component  = 'local_stackmathgame';
$plugin->version    = 2026122400;
$plugin->requires   = 2024100700; // Moodle 4.5.
$plugin->supported  = [405, 503]; // Tested on 4.5, 5.0, 5.2 and 5.3; 5.1 lies in between (see README.md).
$plugin->maturity   = MATURITY_ALPHA;
$plugin->release    = '0.9.0';
// The oldest versions the test matrix runs with; older ones may work, but nobody has checked.
$plugin->dependencies = [
    'qtype_stack'              => 2026111800,
    'qbehaviour_stackmathgame' => 2026090229,
    'filter_shortcodes'        => 2026102000,
];
