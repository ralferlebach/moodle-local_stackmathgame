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
 * Evaluate a Clover coverage report for this plugin only and enforce a floor.
 *
 * PHPUnit's text summary covers the whole Moodle tree, so its percentage says nothing about this
 * plugin. The Clover XML carries per-file counters, so the figure can be restricted to the plugin's
 * own code. The report is not taken at its word (issue #32): the plugin's own directory says which
 * files have to be in it.
 *
 * - A productive file the report does not know is named, counted with 0 covered statements, and
 *   makes the report incomplete: the gate fails, whatever the percentage.
 * - A file in the report that the plugin does not have, or that has fewer lines than the report
 *   claims, means the report belongs to another state of the code: the gate fails.
 * - An empty, unreadable or inconsistent report fails: a file without figures or named twice, figures
 *   that are no numbers or do not match the lines listed for the file, a measured line that holds no
 *   code, a report without a single measured statement, or one without any executed one.
 * - Where the report comes from is checked against the "stamp" next to it (REPORT.source.json),
 *   written right after the run from the code that was measured: the report's own checksum, the
 *   checksum of every productive file, the commit and the run. A missing stamp, another report or one
 *   file that differs from the code judged here fails - also when it has the same lines.
 *
 * The metric is Clover's statement coverage. Lines are derived from the same report and shown next
 * to it; branches are not measured by the driver (pcov) and are reported as such.
 *
 * Usage: php tools/coverage_gate.php <clover.xml> --stamp=<plugin folder that was measured>
 *        php tools/coverage_gate.php <clover.xml> <floor-percent> [--baseline=FILE] [--json=FILE]
 * Exit codes: 0 fine, 1 below the floor, 2 the report cannot be judged.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Standalone CI helper, not a file included by Moodle, so a MOODLE_INTERNAL check would be wrong.
// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die('This developer tool can only be run from the command line.');
}

/**
 * Productive PHP that does not count, with the reason: pattern (relative path) => reason.
 */
const SMG_COVERAGE_EXCLUDED = [
    '~^(mode/[^/]+/)?lang/~' => 'Sprachdatei: reine Zuweisungen, vollstaendig im EN/DE-Paritaetstest geprueft',
    '~^(mode/[^/]+/)?version\.php$~' => 'Metadaten, die nur der Moodle-Installer liest',
    '~^tests/~' => 'Testcode: das Messinstrument, nicht der Gegenstand',
    '~^classes/tests/~' => 'Testbasis fuer eigene und fremde Tests',
    '~^(tools|\.github|docs)/~' => 'Entwicklerwerkzeug, nicht im Release-Paket',
];

/** Reporting groups: pattern => name; the first match counts. The critical ones come first. */
const SMG_COVERAGE_GROUPS = [
    '~^classes/external/~' => 'Webservices (Zugriff, Schreibpfade)',
    '~^classes/local/(service|integration)/~' => 'Fortschritt, Belohnung, Navigation',
    '~^classes/(privacy|task)/|^classes/observer\.php~' => 'Datenschutz, Tasks, Lebenszyklus',
    '~^db/~' => 'Datenbankdefinition und Upgrade',
    '~^backup/~' => 'Backup und Restore',
    '~^[^/]+\.php$|^cli/~' => 'Einstiegsseiten, lib.php, CLI',
    '~^mode/~' => 'Spielmodi (PHP)',
    '~~' => 'Uebrige Klassen',
];

/**
 * End the gate because the report cannot be judged.
 *
 * @param string $message Why.
 * @return never
 */
function smg_coverage_unusable(string $message): void {
    fwrite(STDERR, "NICHT BEWERTBAR: $message\n");
    exit(2);
}

/**
 * Estimate the statements of a file no report knows, for the denominator.
 *
 * @param string $file The file.
 * @return int Lines carrying a statement's end or a block's head.
 */
function smg_coverage_estimate(string $file): int {
    $lines = [];
    $line = 1;
    foreach (token_get_all((string)file_get_contents($file)) as $token) {
        if (is_array($token)) {
            $line = $token[2] + substr_count($token[1], "\n");
        } else if ($token === ';' || $token === '{') {
            $lines[$line] = true;
        }
    }
    return max(1, count($lines));
}

/**
 * The productive PHP files of a plugin folder, and how many were left out for which reason.
 *
 * @param string $root The folder.
 * @return array [path => true, reason => count].
 */
function smg_coverage_expected(string $root): array {
    $expected = [];
    $excluded = [];
    $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        fn($file) => !in_array($file->getFilename(), ['.git', 'node_modules', 'vendor'], true)
    ));
    foreach ($files as $file) {
        $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        if (substr($path, -4) !== '.php') {
            continue;
        }
        foreach (SMG_COVERAGE_EXCLUDED as $pattern => $reason) {
            if (preg_match($pattern, $path)) {
                $excluded[$reason] = ($excluded[$reason] ?? 0) + 1;
                continue 2;
            }
        }
        $expected[$path] = true;
    }
    ksort($expected);
    return [$expected, $excluded];
}

/**
 * The checksums of a plugin folder's productive files.
 *
 * @param string $root The folder.
 * @return array path => SHA-256.
 */
function smg_coverage_hashes(string $root): array {
    $hashes = smg_coverage_expected($root)[0];
    foreach (array_keys($hashes) as $path) {
        $hashes[$path] = hash_file('sha256', "$root/$path");
    }
    return $hashes;
}

/**
 * The lines of a PHP file that hold more than white space and comments.
 *
 * @param string $file The file.
 * @return array line => true.
 */
function smg_coverage_code_lines(string $file): array {
    $lines = [];
    $line = 1;
    foreach (token_get_all((string)file_get_contents($file)) as $token) {
        $text = is_array($token) ? $token[1] : $token;
        $line = is_array($token) ? $token[2] : $line;
        $end = $line + substr_count($text, "\n");
        if (!is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            for ($i = $line; $i <= $end; $i++) {
                $lines[$i] = true;
            }
        }
        $line = $end;
    }
    return $lines;
}

/**
 * A count from the report; anything but plain digits is refused.
 *
 * @param SimpleXMLElement|null $value The attribute.
 * @return int|null The number, null when it is none.
 */
function smg_coverage_number($value): ?int {
    return $value !== null && preg_match('/^\d{1,9}$/', (string)$value) ? (int)$value : null;
}

$args = array_slice($argv, 1);
$options = [];
foreach ($args as $i => $arg) {
    if (preg_match('/^--(baseline|json|stamp)=(.+)$/', $arg, $m)) {
        $options[$m[1]] = $m[2];
        unset($args[$i]);
    }
}
$args = array_values($args);
if (isset($options['stamp']) && count($args) === 1) {
    $measured = realpath($options['stamp']);
    $xml = is_file($args[0]) ? @simplexml_load_file($args[0]) : false;
    $generated = $xml ? (int)$xml['generated'] : 0;
    if (!$measured || !$generated) {
        smg_coverage_unusable('Kein Stempel: Report oder gemessener Ordner fehlt.');
    }
    $hashes = smg_coverage_hashes($measured);
    foreach (array_keys($hashes) as $path) {
        clearstatcache();
        if (filemtime("$measured/$path") > $generated) {
            smg_coverage_unusable("Kein Stempel: $path wurde nach dem Lauf geaendert.");
        }
    }
    // Only the plugin's own repository can say: an installed copy lies inside Moodle's.
    $head = is_dir("$measured/.git") ? 'git -C ' . escapeshellarg($measured) . ' rev-parse HEAD 2>/dev/null' : 'true';
    file_put_contents($args[0] . '.source.json', json_encode([
        'report' => hash_file('sha256', $args[0]),
        'commit' => getenv('GITHUB_SHA') ?: trim((string)@shell_exec($head)),
        'run' => getenv('GITHUB_RUN_ID') ?: 'local',
        'generated' => gmdate('Y-m-d\TH:i:s\Z', $generated),
        'files' => $hashes,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    echo 'Stempel: ' . count($hashes) . " Quelldateien, Report und Lauf festgehalten.\n";
    exit(0);
}
if (count($args) !== 2 || !is_numeric($args[1])) {
    smg_coverage_unusable('Aufruf: coverage_gate.php <clover.xml> <floor-percent> [--baseline=FILE] [--json=FILE]');
}
[$reportfile, $floor] = [$args[0], (float)$args[1]];

$root = dirname(__DIR__);
$version = (string)@file_get_contents($root . '/version.php');
// Read as text: a version.php ends the script outside Moodle.
if (!preg_match('/\$plugin->component\s*=\s*\'local_stackmathgame\'/', $version)) {
    smg_coverage_unusable('version.php nennt nicht local_stackmathgame.');
}
if (!is_readable($reportfile) || !filesize($reportfile)) {
    smg_coverage_unusable("Clover-Report fehlt oder ist leer: $reportfile");
}
libxml_use_internal_errors(true);
$xml = simplexml_load_file($reportfile);
if ($xml === false || $xml->getName() !== 'coverage') {
    smg_coverage_unusable('Der Report ist kein vollstaendiges Clover-XML.');
}

// What has to be in the report.
[$expected, $excluded] = smg_coverage_expected($root);

// Which code was measured.
$stamp = json_decode((string)@file_get_contents($reportfile . '.source.json'), true);
if (!is_array($stamp) || !is_array($stamp['files'] ?? null)) {
    smg_coverage_unusable('Zu diesem Report fehlt der Stempel des gemessenen Stands (--stamp).');
}
if (($stamp['report'] ?? '') !== hash_file('sha256', $reportfile)) {
    smg_coverage_unusable('Der Stempel gehoert zu einem anderen Report.');
}
$here = smg_coverage_hashes($root);
$other = array_keys(array_diff_assoc($here, $stamp['files']) + array_diff_assoc($stamp['files'], $here));
if ($other) {
    smg_coverage_unusable('Gemessen wurde ein anderer Stand von: ' . implode(', ', array_slice($other, 0, 10)));
}

// What is in it. The sibling plugins are installed alongside; only this plugin's files count.
$needle = '/local/stackmathgame/';
$found = [];
$foreign = [];
foreach ($xml->xpath('//file') as $file) {
    $name = str_replace('\\', '/', (string)$file['name']);
    $at = strpos($name, $needle);
    if ($at === false) {
        continue;
    }
    $path = substr($name, $at + strlen($needle));
    if (!isset($expected[$path])) {
        if (!is_file("$root/$path")) {
            $foreign[] = "$path (gibt es im Plugin nicht)";
        }
        continue;
    }
    if (isset($found[$path])) {
        $foreign[] = "$path (doppelt)";
        continue;
    }
    $metrics = count($file->metrics) === 1 ? $file->metrics : null;
    $statements = $metrics ? smg_coverage_number($metrics['statements']) : null;
    $covered = $metrics ? smg_coverage_number($metrics['coveredstatements']) : null;
    if ($statements === null || $covered === null || $covered > $statements) {
        $foreign[] = "$path (ohne gueltige Zahlen)";
        continue;
    }
    $lines = [];
    $methods = 0;
    $code = smg_coverage_code_lines("$root/$path");
    foreach ($file->line as $line) {
        $num = smg_coverage_number($line['num']);
        $count = smg_coverage_number($line['count']);
        if ($num === null || $count === null || !isset($code[$num])) {
            $foreign[] = "$path (gemessene Zeile ohne Code)";
            continue 2;
        }
        if ((string)$line['type'] === 'stmt') {
            $lines[$num] = !empty($lines[$num]) || $count > 0;
        } else {
            $methods++;
        }
    }
    // A statement on the line of a method's head is listed as the method: that much may differ, no more.
    $hit = count(array_filter($lines));
    if (
        $statements < count($lines) || $statements > count($lines) + $methods
            || $covered < $hit || $covered > $hit + $methods
    ) {
        $foreign[] = "$path (Zahlen passen nicht zu den gemessenen Zeilen)";
        continue;
    }
    $found[$path] = [$statements, $covered, count($lines), count(array_filter($lines))];
}
if (!$found) {
    smg_coverage_unusable('Der Report enthaelt keine Datei dieses Plugins.');
}

$missing = array_keys(array_diff_key($expected, $found));
$sums = ['gesamt' => [0, 0, 0, 0]];
foreach (array_keys($expected) as $path) {
    $row = $found[$path] ?? null;
    if ($row === null) {
        $estimate = smg_coverage_estimate("$root/$path");
        $row = [$estimate, 0, $estimate, 0];
    }
    foreach (SMG_COVERAGE_GROUPS as $pattern => $group) {
        if (preg_match($pattern, $path)) {
            break;
        }
    }
    foreach ([0, 1, 2, 3] as $i) {
        $sums[$group][$i] = ($sums[$group][$i] ?? 0) + $row[$i];
        $sums['gesamt'][$i] += $row[$i];
    }
}
$percent = fn(int $part, int $all): float => $all ? round($part / $all * 100, 2) : 100.0;

echo 'Komponente: local_stackmathgame, ' . count($expected) . " produktive PHP-Dateien erwartet, "
    . count($found) . " im Report\n";
foreach ($excluded as $reason => $count) {
    echo "  ausgenommen: $count x $reason\n";
}
$result = [];
foreach ($sums as $group => [$statements, $covered, $lines, $coveredlines]) {
    $result[$group] = ['statements' => $statements, 'covered' => $covered, 'percent' => $percent($covered, $statements)];
    printf(
        "%-40s Statements %6.2f%% (%d/%d), Zeilen %6.2f%% (%d/%d)\n",
        $group,
        $percent($covered, $statements),
        $covered,
        $statements,
        $percent($coveredlines, $lines),
        $coveredlines,
        $lines
    );
}
echo "Branches: nicht gemessen (der Treiber pcov liefert keine)\n";
$zero = array_keys(array_filter($found, fn($row) => $row[0] > 0 && $row[1] === 0));
echo 'Ohne jede Abdeckung durch PHPUnit (' . count($zero) . '): ' . implode(', ', $zero) . "\n";

if (isset($options['baseline'])) {
    $baseline = json_decode((string)@file_get_contents($options['baseline']), true);
    if (!is_array($baseline) || !isset($baseline['gesamt']['percent'])) {
        smg_coverage_unusable('Die Baseline ist nicht lesbar: ' . $options['baseline']);
    }
    // Shown, not enforced: what the figures should be is the owner's decision (issue #32).
    foreach ($result as $group => $row) {
        $before = $baseline[$group]['percent'] ?? null;
        if ($before !== null && $row['percent'] < $before - 0.5) {
            printf("RUECKGANG gegen die Baseline: %s %.2f%% statt %.2f%%\n", $group, $row['percent'], $before);
        }
    }
}
if (isset($options['json'])) {
    file_put_contents($options['json'], json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
}
if ($foreign) {
    smg_coverage_unusable('Der Report gehoert zu einem anderen Stand: ' . implode(', ', array_slice($foreign, 0, 10)));
}
if ($missing) {
    smg_coverage_unusable(
        count($missing) . ' produktive Dateien fehlen im Report (oben mit 0 gezaehlt): ' . implode(', ', $missing)
    );
}
if ($result['gesamt']['statements'] <= 0 || $result['gesamt']['covered'] <= 0) {
    smg_coverage_unusable('Der Report enthaelt keine einzige Messung.');
}
echo "Gemessener Stand: Commit " . ($stamp['commit'] ?: 'unbekannt') . ', Lauf ' . ($stamp['run'] ?? '?') . ', '
    . ($stamp['generated'] ?? '?') . "; alle Quelldateien identisch.\n";
$pct = $result['gesamt']['percent'];
printf("Statement-Abdeckung dieses Plugins: %.2f%%, Mindestwert %s%%\n", $pct, $floor);
exit($pct < $floor ? 1 : 0);
