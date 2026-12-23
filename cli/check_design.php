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
 * Check the artwork of an unpacked design package before it is imported (issue #30, D06).
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

[$options, $unrecognised] = cli_get_params(['help' => false, 'dir' => ''], ['h' => 'help']);
if ($unrecognised) {
    cli_error('Unknown option(s): ' . implode(', ', $unrecognised));
}
if ($options['help'] || $options['dir'] === '') {
    cli_writeln("Check the sprite strips and backgrounds of a design package against its mechanics.json.\n\n"
        . "Reads only. Exit code 1 when something is wrong.\n\n"
        . "--dir=PATH   The unpacked package (with manifest.json and mechanics.json)\n"
        . "-h, --help   Print out this help");
    exit($options['help'] ? 0 : 2);
}

$dir = realpath($options['dir']);
$manifest = $dir ? json_decode((string)@file_get_contents($dir . '/manifest.json'), true) : null;
$mechanics = $dir ? json_decode((string)@file_get_contents($dir . '/mechanics.json'), true) : null;
if (!is_array($manifest) || !is_array($mechanics)) {
    cli_error('No readable manifest.json and mechanics.json in this directory.');
}
$files = [];
foreach ((array)($manifest['assetslots'] ?? []) as $key => $path) {
    $file = realpath($dir . '/' . $path);
    // Nothing outside the package is opened, whatever its manifest names.
    if ($file && strpos($file, $dir . DIRECTORY_SEPARATOR) === 0) {
        $files[$key] = $file;
    }
}
$problems = \local_stackmathgame\local\service\encounter_schema::validate($mechanics, array_keys($manifest['assetslots'] ?? []));
$result = \local_stackmathgame\local\service\encounter_assets::inspect($mechanics, $files);
foreach ($result['notes'] as $note) {
    cli_writeln('note: ' . $note);
}
foreach (array_merge($problems, $result['problems']) as $problem) {
    cli_writeln('PROBLEM: ' . $problem);
}
$count = count($problems) + count($result['problems']);
cli_writeln($count ? $count . ' problem(s).' : 'Nothing found by machine. Edges, halos and movement still need a look.');
exit($count ? 1 : 0);
