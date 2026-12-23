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

namespace local_stackmathgame\unit;

/**
 * Deterministic checks of the source tree itself (issue #28, AK06).
 *
 * Boilerplate on every own source file, language parity between the shipped languages, AMD
 * sources and builds in step, and files declared removed actually gone. These fail on the tree,
 * not on behaviour, and need no database.
 *
 * @package    local_stackmathgame
 * @coversNothing
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class static_checks_test extends \basic_testcase {
    /** @var string[] Directories that hold no own source. */
    const SKIP = ['/node_modules/', '/amd/build/', '/tests/playwright/', '/tests/jest/', '/tests/load/', '/vendor/', '/.git/'];

    /**
     * The plugin root.
     *
     * @return string The path.
     */
    private static function root(): string {
        return dirname(__DIR__, 2);
    }

    /**
     * Own source files of the given extensions.
     *
     * @param string[] $extensions Extensions without the dot.
     * @return string[] Paths relative to the plugin root.
     */
    private static function sources(array $extensions): array {
        $root = self::root();
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            $relative = substr($path, strlen($root));
            foreach (self::SKIP as $skip) {
                if (strpos($relative, $skip) !== false) {
                    continue 2;
                }
            }
            if (in_array(strtolower($file->getExtension()), $extensions, true)) {
                $files[] = ltrim($relative, '/');
            }
        }
        sort($files);
        return $files;
    }

    /**
     * Every own PHP, JavaScript and Mustache file carries the GPL boilerplate.
     */
    public function test_boilerplate(): void {
        $missing = [];
        foreach (self::sources(['php', 'js', 'mustache']) as $relative) {
            $head = (string)file_get_contents(self::root() . '/' . $relative, false, null, 0, 1500);
            if (strpos($head, 'GNU General Public License') === false) {
                $missing[] = $relative;
            }
        }
        $this->assertSame([], $missing, 'Files without the GPL boilerplate.');
    }

    /**
     * English and German define the same strings, in every component the plugin ships.
     */
    public function test_language_parity(): void {
        $root = self::root();
        $pairs = glob($root . '/{lang,mode/*/lang}/en/*.php', GLOB_BRACE);
        $this->assertNotEmpty($pairs);
        foreach ($pairs as $en) {
            $de = str_replace('/lang/en/', '/lang/de/', $en);
            $this->assertFileExists($de);
            $this->assertSame(self::keys($en), self::keys($de), 'Language keys differ: ' . substr($en, strlen($root)));
        }
    }

    /**
     * Both languages use the same placeholders in every string, and no string is empty: a lost {$a}
     * drops a number or a name from the German site without any error.
     */
    public function test_language_placeholders_match(): void {
        $root = self::root();
        foreach (glob($root . '/{lang,mode/*/lang}/en/*.php', GLOB_BRACE) as $en) {
            $english = self::strings($en);
            $german = self::strings(str_replace('/lang/en/', '/lang/de/', $en));
            $different = [];
            foreach ($english as $key => $text) {
                $placeholders = array_map(static function (string $value): array {
                    preg_match_all('/\{\$a(?:->\w+)?\}/', $value, $m);
                    $found = array_unique($m[0]);
                    sort($found);
                    return $found;
                }, [$text, $german[$key] ?? '']);
                if ($placeholders[0] !== $placeholders[1] || trim($text) === '' || trim($german[$key] ?? '') === '') {
                    $different[] = $key;
                }
            }
            $this->assertSame([], $different, 'Strings that differ: ' . substr($en, strlen($root)));
        }
    }

    /**
     * The strings of a language file.
     *
     * @param string $file The file.
     * @return string[] Key => text.
     */
    private static function strings(string $file): array {
        $string = [];
        include($file);
        return $string;
    }

    /**
     * The string keys of a language file.
     *
     * @param string $file The file.
     * @return string[] Sorted keys.
     */
    private static function keys(string $file): array {
        preg_match_all('/^\$string\[\'([^\']+)\'\]/m', (string)file_get_contents($file), $m);
        $keys = array_unique($m[1]);
        sort($keys);
        return $keys;
    }

    /**
     * Every AMD source has a build and every build a source.
     */
    public function test_amd_sources_and_builds_match(): void {
        foreach (array_merge([self::root()], glob(self::root() . '/mode/*', GLOB_ONLYDIR)) as $dir) {
            if (!is_dir($dir . '/amd/src')) {
                continue;
            }
            $sources = array_map(fn($f) => basename($f, '.js'), glob($dir . '/amd/src/*.js'));
            $builds = array_map(fn($f) => basename($f, '.min.js'), glob($dir . '/amd/build/*.min.js'));
            sort($sources);
            sort($builds);
            $this->assertSame($sources, $builds, 'AMD sources and builds differ in ' . basename($dir));
        }
    }

    /**
     * Files declared removed are gone.
     */
    public function test_removed_files_are_gone(): void {
        $present = [];
        if (!is_file(self::root() . '/db/removed_files.txt')) {
            // The release package leaves the list out: it was built from a tree checked against it.
            $this->assertDirectoryDoesNotExist(self::root() . '/tools');
            return;
        }
        foreach (file(self::root() . '/db/removed_files.txt', FILE_IGNORE_NEW_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (file_exists(self::root() . '/' . $line)) {
                $present[] = $line;
            }
        }
        $this->assertSame([], $present, 'Declared removed in db/removed_files.txt, but still in the tree.');
    }
}
