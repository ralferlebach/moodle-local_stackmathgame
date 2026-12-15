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
 * Event observers of local_stackmathgame.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$observers = [
    [
        'eventname' => '\core\event\course_reset_ended',
        'callback' => '\local_stackmathgame\observer::course_reset_ended',
    ],
    [
        'eventname' => '\mod_quiz\event\slot_created',
        'callback' => '\local_stackmathgame\observer::quiz_structure_changed',
    ],
    [
        'eventname' => '\mod_quiz\event\slot_deleted',
        'callback' => '\local_stackmathgame\observer::quiz_structure_changed',
    ],
    [
        'eventname' => '\mod_quiz\event\slot_moved',
        'callback' => '\local_stackmathgame\observer::quiz_structure_changed',
    ],
    [
        'eventname' => '\mod_quiz\event\slot_version_updated',
        'callback' => '\local_stackmathgame\observer::quiz_structure_changed',
    ],
    [
        'eventname' => '\mod_quiz\event\page_break_created',
        'callback' => '\local_stackmathgame\observer::quiz_structure_changed',
    ],
    [
        'eventname' => '\mod_quiz\event\page_break_deleted',
        'callback' => '\local_stackmathgame\observer::quiz_structure_changed',
    ],
];
