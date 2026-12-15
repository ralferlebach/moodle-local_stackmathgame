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
 * Real concurrent writers on one profile (issue #22): separate processes, separate sessions.
 *
 * PHPUnit runs in one process and one database session, so it cannot show what happens when two
 * requests interleave between reading a profile and writing it back. This harness starts several
 * PHP processes that hit the same profile at the same moment and then checks the result.
 *
 *   php tests/load/profile_race.php create      Many first requests of one player at once:
 *                                                exactly one profile, no error in any process.
 *   php tests/load/profile_race.php reset       One process writes scenes of quiz B while another
 *                                                keeps clearing quiz A (reset/delete of A): every
 *                                                scene of B must survive, A must be cleared.
 *   php tests/load/profile_race.php nodes       Several processes write different scenes of the
 *                                                same profile: every scene must be there.
 *
 * Exit code 0 only when the invariant holds. Disposable development sites only: it creates a
 * user, a label and a profile, and removes them again.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);
require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/user/lib.php');

use local_stackmathgame\local\service\lifecycle;
use local_stackmathgame\local\service\profile_service;

$mode = $argv[1] ?? '';
$CFG->debug = 0;
$CFG->debugdisplay = 0;

if ($mode === 'worker') {
    // Child: wait for the common start time, then do one kind of work.
    [, , $kind, $start, $profileid, $userid, $labelid, $from, $to, $cmida, $cmidb] = array_pad($argv, 11, 0);
    while (microtime(true) < (float)$start) {
        usleep(200);
    }
    $errors = 0;
    try {
        if ($kind === 'create') {
            profile_service::get_or_create((int)$userid, (int)$labelid);
        } else if ($kind === 'write') {
            for ($slot = (int)$from; $slot <= (int)$to; $slot++) {
                profile_service::apply_progress((int)$profileid, [
                    'progress' => profile_service::node_patch((int)$cmidb, $slot, ['solved' => 1, 'state' => 'complete']),
                ]);
            }
        } else if ($kind === 'clear') {
            for ($i = (int)$from; $i <= (int)$to; $i++) {
                // Something of A to clear each time, written and cleared under the same rules.
                profile_service::apply_progress((int)$profileid, [
                    'progress' => profile_service::node_patch((int)$cmida, $i, ['solved' => 1]),
                ]);
                lifecycle::clear_progress([(int)$cmida]);
            }
        }
    } catch (\Throwable $e) {
        fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
        $errors++;
    }
    exit($errors ? 1 : 0);
}

if (!in_array($mode, ['create', 'reset', 'nodes'], true)) {
    cli_error("usage: php profile_race.php create|reset|nodes");
}

/**
 * Start workers together and wait for all of them.
 *
 * @param array $jobs One argument list per worker (after "worker").
 * @return int[] Exit codes.
 */
function smg_race_run(array $jobs): array {
    $start = microtime(true) + 1.5;
    $procs = [];
    foreach ($jobs as $args) {
        $cmd = array_merge([PHP_BINARY, __FILE__, 'worker', $args[0], (string)$start], array_map('strval', array_slice($args, 1)));
        $procs[] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $allpipes[] = $pipes;
    }
    $codes = [];
    foreach ($procs as $i => $proc) {
        $err = stream_get_contents($allpipes[$i][2]);
        if ($err !== '') {
            echo "  worker {$i}: " . trim($err) . "\n";
        }
        $codes[] = proc_close($proc);
    }
    return $codes;
}

\core\session\manager::set_user(get_admin());
$now = time();
$user = \core_user::get_user(user_create_user((object)[
    'username' => 'smgrace' . $now . strtolower(random_string(4)), 'password' => 'Smg-Race-Pass!1',
    'firstname' => 'Race', 'lastname' => 'Profile', 'email' => 'race' . $now . '@example.invalid',
    'confirmed' => 1, 'mnethostid' => $CFG->mnet_localhost_id,
], true, false));
$labelid = (int)$DB->insert_record('local_stackmathgame_label', (object)[
    'name' => 'Race label ' . $now . random_string(4), 'status' => 1, 'timecreated' => $now, 'timemodified' => $now,
]);
// Two activity ids of the label. The profile stores scenes under them; the harness needs no quiz.
$cmida = 900000 + random_int(0, 99999);
$cmidb = $cmida + 1;
$ok = true;

if ($mode === 'create') {
    $n = (int)(getenv('WORKERS') ?: 12);
    $codes = smg_race_run(array_fill(0, $n, ['create', 0, $user->id, $labelid]));
    $rows = $DB->count_records('local_stackmathgame_profile', ['userid' => $user->id, 'labelid' => $labelid]);
    $failed = count(array_filter($codes));
    echo "create: {$n} workers, {$failed} failed, {$rows} profile row(s)\n";
    $ok = $failed === 0 && $rows === 1;
} else {
    $profile = profile_service::get_or_create((int)$user->id, $labelid);
    $scenes = (int)(getenv('SCENES') ?: 60);
    if ($mode === 'reset') {
        $codes = smg_race_run([
            ['write', $profile->id, 0, 0, 1, $scenes, $cmida, $cmidb],
            ['clear', $profile->id, 0, 0, 1, $scenes, $cmida, $cmidb],
        ]);
    } else {
        $n = (int)(getenv('WORKERS') ?: 6);
        $per = intdiv($scenes, $n);
        $jobs = [];
        for ($w = 0; $w < $n; $w++) {
            $jobs[] = ['write', $profile->id, 0, 0, $w * $per + 1, ($w + 1) * $per, $cmida, $cmidb];
        }
        $scenes = $n * $per;
        $codes = smg_race_run($jobs);
    }
    $progress = json_decode($DB->get_field('local_stackmathgame_profile', 'progressjson', ['id' => $profile->id]), true);
    $b = count(profile_service::node_slots($progress, $cmidb));
    $a = count(profile_service::node_slots($progress, $cmida));
    $failed = count(array_filter($codes));
    echo "{$mode}: {$failed} worker(s) failed, scenes of B {$b}/{$scenes}, scenes of A left {$a}\n";
    $ok = $failed === 0 && $b === $scenes && $a === 0;
}

// Leave nothing behind.
$DB->delete_records('local_stackmathgame_profile', ['userid' => $user->id]);
$DB->delete_records('local_stackmathgame_label', ['id' => $labelid]);
delete_user($user);

echo $ok ? "OK\n" : "FAILED\n";
exit($ok ? 0 : 1);
