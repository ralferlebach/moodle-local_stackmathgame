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
 * Real HTTP check: GET requests - even with a valid session key - change no game data (issue #27).
 *
 * A unit test can only call the page code; this script goes through the web server like a browser:
 * it logs a teacher in, reads the session key from a page, and then
 *  1. sends GET to the changing actions (flow.php?action=sync / action=bulk) WITH that key - a link
 *     in a mail or a browser history looks exactly like this - and expects the POST-only refusal;
 *  2. opens the teacher's read paths (flow list, game settings, quiz view);
 *  3. compares a fingerprint of every game table before and after: it must be identical;
 *  4. as a positive control sends the same bulk change as POST, and expects the fingerprint to
 *     change - proof that the fingerprint would have seen a write.
 *
 * Usage (from the Moodle root, web server running, fixture from tests/playwright/seed.php):
 *   SMG_GUARD_PASS=... php local/stackmathgame/tests/security/get_guard.php \
 *       --base=http://127.0.0.1:8000 --cmid=2 --user=smgteacher
 * Exit status 0 when every check holds, 1 otherwise. Credentials and session keys are never printed.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);
require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');

[$options] = cli_get_params(['base' => '', 'cmid' => 0, 'user' => '', 'pass' => ''], []);
// The password may come from the environment, so it never appears in a command line or a log.
$options['pass'] = $options['pass'] !== '' ? $options['pass'] : (string)getenv('SMG_GUARD_PASS');
$base = rtrim((string)$options['base'], '/');
$cmid = (int)$options['cmid'];
if ($base === '' || $cmid <= 0 || $options['user'] === '' || $options['pass'] === '') {
    cli_error('Usage: SMG_GUARD_PASS=P get_guard.php --base=URL --cmid=N --user=U');
}

/**
 * A fingerprint of every game table: row count and a hash over all rows, by table.
 *
 * @return array Table => "count:sha1".
 */
function smg_fingerprint(): array {
    global $DB;
    $tables = [];
    foreach ($DB->get_tables(false) as $table) {
        if (strpos($table, 'local_stackmathgame') !== 0) {
            continue;
        }
        $hash = hash_init('sha1');
        $count = 0;
        $rs = $DB->get_recordset($table, null, 'id');
        foreach ($rs as $row) {
            hash_update($hash, json_encode($row));
            $count++;
        }
        $rs->close();
        $tables[$table] = $count . ':' . hash_final($hash);
    }
    ksort($tables);
    return $tables;
}

/**
 * One HTTP request with the session's cookie jar.
 *
 * @param string $url The URL.
 * @param array|null $post POST fields, null for GET.
 * @return array [status, body, final URL]
 */
function smg_http(string $url, ?array $post = null): array {
    static $jar = null;
    $jar = $jar ?? tempnam(sys_get_temp_dir(), 'smgjar');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_COOKIEJAR => $jar,
        CURLOPT_COOKIEFILE => $jar,
        CURLOPT_TIMEOUT => 120,
    ]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        // Explicit separator: Moodle sets arg_separator.output to "&amp;", which breaks a POST body.
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post, '', '&'));
    }
    $body = (string)curl_exec($ch);
    $result = [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $body, (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL)];
    curl_close($ch);
    return $result;
}

$failures = 0;
$check = static function (bool $ok, string $what) use (&$failures): void {
    echo ($ok ? '  ok    ' : '  FAIL  ') . $what . "\n";
    $failures += $ok ? 0 : 1;
};

// Log in through the login form, as a browser does.
[, $login] = smg_http($base . '/login/index.php');
preg_match('/name="logintoken" value="([^"]+)"/', $login, $token);
[, $home, $where] = smg_http($base . '/login/index.php', [
    'username' => $options['user'],
    'password' => $options['pass'],
    'logintoken' => $token[1] ?? '',
]);
$check(strpos($where, '/login/index.php') === false, 'teacher logged in through the login form');

// The session key, read from a page like any script in that page could.
[, $flowpage] = smg_http($base . '/local/stackmathgame/flow.php?cmid=' . $cmid);
preg_match('/"sesskey":"([^"]+)"/', $flowpage, $match);
$sesskey = $match[1] ?? '';
$check($sesskey !== '', 'valid session key read from the flow page (not printed)');

$before = smg_fingerprint();

// 1. Changing actions as GET, with the valid key.
$slots = 'slots%5B%5D=1&bulkxp=77&bulkscenetype=';
$changing = [
    'sync' => '/local/stackmathgame/flow.php?cmid=' . $cmid . '&action=sync&sesskey=' . $sesskey,
    'bulk' => '/local/stackmathgame/flow.php?cmid=' . $cmid . '&action=bulk&' . $slots . '&sesskey=' . $sesskey,
];
foreach ($changing as $action => $path) {
    [$status, $body] = smg_http($base . $path);
    $refused = strpos($body, get_string('err_postonly', 'local_stackmathgame')) !== false;
    $check($refused, "GET action={$action} with valid sesskey refused as POST-only (HTTP {$status})");
}

// 2. Read paths.
$reading = [
    '/local/stackmathgame/flow.php?cmid=' . $cmid,
    '/local/stackmathgame/quiz_settings.php?cmid=' . $cmid,
    '/mod/quiz/view.php?id=' . $cmid,
];
foreach ($reading as $path) {
    [$status] = smg_http($base . $path);
    $check($status === 200, "GET {$path} answered (HTTP {$status})");
}

// 3. Nothing changed.
$after = smg_fingerprint();
foreach ($before as $table => $print) {
    $check(($after[$table] ?? '') === $print, "unchanged after the GET requests: {$table}");
}

// 4. Positive control: the same bulk change as POST is applied, and the fingerprint sees it.
smg_http($base . '/local/stackmathgame/flow.php?cmid=' . $cmid, [
    'action' => 'bulk',
    'slots' => [1],
    'bulkxp' => 77,
    'bulkscenetype' => '',
    'sesskey' => $sesskey,
]);
$control = smg_fingerprint();
$check($control !== $after, 'positive control: the same bulk change sent as POST changed the game data');

echo $failures ? "{$failures} check(s) failed\n" : "all checks passed\n";
exit($failures ? 1 : 0);
