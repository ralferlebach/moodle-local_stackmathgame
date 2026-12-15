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
 * Measure the peak memory of the privacy export of a long game log (issue #27, L27a).
 *
 * Creates a throwaway user with --events log rows (each with a realistic answer payload), runs the
 * plugin's privacy export for that user through Moodle's real content writer, prints the peak
 * memory the export added and the number of exported parts, then deletes the user's data again.
 *
 * Usage, from the Moodle root of a development site:
 *   php local/stackmathgame/tests/load/measure_privacy_export.php --events=20000
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);
require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/user/lib.php');

[$options] = cli_get_params(['events' => 20000], []);
$count = max(1, (int)$options['events']);

\core\session\manager::set_user(get_admin());
$user = \core_user::get_user(user_create_user((object)[
    'username' => 'smgmeasure' . time() . random_int(100, 999),
    'password' => 'Measure-' . random_int(100000, 999999) . '!',
    'firstname' => 'Measure', 'lastname' => 'Export', 'email' => 'measure@example.invalid',
    'confirmed' => 1, 'mnethostid' => $CFG->mnet_localhost_id,
], false, false));

$answer = str_repeat('x^3+2*x^2-5*x+7', 8);
$payload = json_encode([
    'attemptid' => 123456, 'slot' => 3,
    'answers' => ['ans1' => $answer, 'ans1_val' => $answer, ':sequencecheck' => '4'],
    'processed' => true, 'state' => 'gradedright', 'scoredelta' => 10, 'xpdelta' => 5,
]);
$rows = [];
for ($i = 0; $i < $count; $i++) {
    $rows[] = (object)[
        'userid' => $user->id, 'labelid' => 1, 'quizid' => 1, 'profileid' => 0, 'eventtype' => 'answer_submitted',
        'source' => 'external.submit_answer', 'payloadjson' => $payload, 'timecreated' => time() - $count + $i,
    ];
    if (count($rows) === 1000) {
        $DB->insert_records('local_stackmathgame_eventlog', $rows);
        $rows = [];
    }
}
if ($rows) {
    $DB->insert_records('local_stackmathgame_eventlog', $rows);
}

$system = \context_system::instance();
$list = new \core_privacy\local\request\approved_contextlist($user, 'local_stackmathgame', [$system->id]);
gc_collect_cycles();
memory_reset_peak_usage();
$base = memory_get_usage();
$start = microtime(true);
\local_stackmathgame\privacy\provider::export_user_data($list);
$peak = memory_get_peak_usage() - $base;
$seconds = microtime(true) - $start;

// The files the export wrote, counted where the real writer put them.
$writer = \core_privacy\local\request\writer::with_context($system);
$property = new ReflectionProperty($writer, 'path');
$dir = (string)$property->getValue($writer);
$parts = 0;
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if (strpos((string)$file, 'eventlog') !== false && substr((string)$file, -5) === '.json') {
        $parts++;
    }
}

\local_stackmathgame\privacy\provider::delete_data_for_user($list);
delete_user($user);
remove_dir($dir);

printf("events:            %d\n", $count);
printf("export peak added: %.1f MiB\n", $peak / 1048576);
printf("export time:       %.1f s\n", $seconds);
printf("eventlog files:    %d\n", $parts);
