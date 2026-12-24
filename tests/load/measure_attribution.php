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
 * One-off measurement (issue #22): the scene attribution over old profiles with long histories.
 *
 * Builds profiles without scene identity and their log rows for a quiz that exists on the site, runs the
 * migration on each group and prints time, database reads and additional memory; everything built is
 * removed again. The groups differ in one thing each, so growth can be read off directly: entries per
 * profile, log rows per profile, number of profiles. Disposable copies of a site only.
 *
 *   php tests/load/measure_attribution.php --cmid=QUIZ_CMID
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);
require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once(__DIR__ . '/../../db/upgradelib.php');

[$options] = cli_get_params(['cmid' => 0]);
$cm = get_coursemodule_from_id('quiz', (int)$options['cmid'], 0, false, MUST_EXIST);
$CFG->debug = 0;
$base = 900000000;
$now = time();

/**
 * Build one group, run the migration on it, clean up.
 *
 * @param stdClass $cm The quiz.
 * @param int $profiles Profiles.
 * @param int $entries Scene entries per profile.
 * @param int $rows Log rows per profile.
 * @return array The figures.
 */
function smg_measure_group(stdClass $cm, int $profiles, int $entries, int $rows): array {
    global $DB, $base, $now;
    $labelid = (int)$DB->get_field_sql('SELECT MIN(id) FROM {local_stackmathgame_label}');
    $ids = [];
    for ($p = 1; $p <= $profiles; $p++) {
        $slots = [];
        for ($s = 1; $s <= $entries; $s++) {
            $slots[$s] = ['solved' => 1, 'state' => 'gradedright', 'fraction' => 1, 'solvedat' => $now - 86400 + $s * 60,
                'lastsubmitted' => $now - 86400 + $s * 60, 'grants' => ['stash' => ['itemkey' => 'k', 'quantity' => 1]]];
        }
        $profile = \local_stackmathgame\local\service\profile_service::get_or_create($base + $p, $labelid);
        $progress = json_encode(['activities' => [$cm->id => ['slots' => $slots]]]);
        $DB->set_field('local_stackmathgame_profile', 'progressjson', $progress, ['id' => $profile->id]);
        $ids[] = $profile->id;
        $batch = [];
        for ($r = 0; $r < $rows; $r++) {
            $batch[] = (object)['userid' => $base + $p, 'labelid' => $labelid, 'quizid' => $cm->instance, 'questionid' => 1,
                'profileid' => $profile->id, 'eventtype' => 'answer_submitted', 'source' => 'submit_answer',
                'payloadjson' => '{"attemptid":' . ($base + $r) . ',"slot":' . (1 + $r % $entries)
                    . ',"processed":true,"state":"gradedright"}',
                'timecreated' => $now - 86400 + (int)($r / max(1, $rows) * $entries * 60)];
            if (count($batch) === 5000) {
                $DB->insert_records('local_stackmathgame_eventlog', $batch);
                $batch = [];
            }
        }
        $DB->insert_records('local_stackmathgame_eventlog', $batch);
    }
    gc_collect_cycles();
    $reads = $DB->perf_get_reads();
    $memory = memory_get_usage();
    memory_reset_peak_usage();
    $start = microtime(true);
    $report = ['unattributed' => 0];
    foreach ($ids as $id) {
        $report['unattributed'] += local_stackmathgame_upgrade_attribute_scene_qbe(2026122400, (int)$id)['unattributed'];
    }
    $figures = ['profiles' => $profiles, 'entries' => $entries, 'logrows' => $rows,
        'seconds' => round(microtime(true) - $start, 2), 'reads' => $DB->perf_get_reads() - $reads,
        'extra_mb' => round((memory_get_peak_usage() - $memory) / 1048576, 1), 'set_apart' => $report['unattributed']];
    $DB->delete_records_select('local_stackmathgame_eventlog', 'userid > ?', [$base]);
    $DB->delete_records_select('local_stackmathgame_profile', 'userid > ?', [$base]);
    return $figures;
}

$groups = [[1, 10, 100], [1, 10, 10000], [1, 10, 200000], [1, 300, 10000], [200, 10, 500]];
$out = array_map(static fn($group) => smg_measure_group($cm, ...$group), $groups);
echo json_encode(['database' => $DB->get_dbfamily(), 'moodle' => $CFG->release, 'groups' => $out], JSON_PRETTY_PRINT), "\n";
