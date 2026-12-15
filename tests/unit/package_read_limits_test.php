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

use advanced_testcase;
use local_stackmathgame\local\packaging\design_assets;

/**
 * Bounded reads of design package entries (issue #25, AK04/AK05).
 *
 * The packages are built here byte for byte, including ones whose ZIP directory lies about an
 * entry, because that is the case a size check on the directory alone does not catch.
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\local\packaging\design_assets
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class package_read_limits_test extends advanced_testcase {
    /**
     * Write a one-entry package, compressed, into a request directory Moodle removes afterwards.
     *
     * @param string $content The entry's content.
     * @return string The path.
     */
    private function package(string $content): string {
        $path = make_request_directory() . '/p.zip';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE));
        $zip->addFromString('design.json', $content);
        $zip->setCompressionName('design.json', \ZipArchive::CM_DEFLATE);
        $zip->close();
        return $path;
    }

    /**
     * Rewrite fields of the entry's local header and central directory record.
     *
     * @param string $path The package.
     * @param int|null $size New uncompressed size, or null to keep it.
     * @param int|null $crc New checksum, or null to keep it.
     */
    private function tamper(string $path, ?int $size, ?int $crc): void {
        $bytes = file_get_contents($path);
        $local = strpos($bytes, "PK\x03\x04");
        $central = strpos($bytes, "PK\x01\x02");
        $this->assertNotFalse($local);
        $this->assertNotFalse($central);
        if ($size !== null) {
            $bytes = substr_replace($bytes, pack('V', $size), $local + 22, 4);
            $bytes = substr_replace($bytes, pack('V', $size), $central + 24, 4);
        }
        if ($crc !== null) {
            $bytes = substr_replace($bytes, pack('V', $crc), $local + 14, 4);
            $bytes = substr_replace($bytes, pack('V', $crc), $central + 16, 4);
        }
        file_put_contents($path, $bytes);
    }

    /**
     * Open a package for reading.
     *
     * @param string $path The package.
     * @return \ZipArchive The open archive.
     */
    private function open(string $path): \ZipArchive {
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        return $zip;
    }

    /**
     * An intact entry within its limit is returned whole.
     */
    public function test_an_intact_entry_is_read(): void {
        $content = str_repeat('{"a":1}', 100);
        $zip = $this->open($this->package($content));
        $this->assertSame($content, design_assets::read_limited($zip, 'design.json', 1000));
        $this->assertNull(design_assets::read_limited($zip, 'missing.json', 1000));
    }

    /**
     * An entry one byte over the limit is refused on its declared size.
     */
    public function test_one_byte_over_the_limit_is_refused(): void {
        $zip = $this->open($this->package(str_repeat('x', 101)));
        $this->assertNull(design_assets::read_limited($zip, 'design.json', 100));
        $this->assertNotNull(design_assets::read_limited($zip, 'design.json', 101));
    }

    /**
     * A directory that understates the size does not make the read inflate the whole entry.
     *
     * 1 MB of zeros compresses to about a kilobyte; the directory claims 10 bytes. The read must
     * stop past those 10 bytes and refuse, and must not return anything.
     */
    public function test_an_understated_entry_is_refused_after_a_bounded_read(): void {
        $path = $this->package(str_repeat("\0", 1024 * 1024));
        $this->tamper($path, 10, null);
        $zip = $this->open($path);
        $this->assertSame(10, (int)$zip->statName('design.json')['size']);

        $before = memory_get_peak_usage();
        $this->assertNull(design_assets::read_limited($zip, 'design.json', 100));
        // Had the whole megabyte been inflated, the peak would have grown by at least that.
        $this->assertLessThan(512 * 1024, memory_get_peak_usage() - $before);
    }

    /**
     * A damaged entry is refused, quietly: no PHP warning reaches the caller.
     */
    public function test_a_damaged_entry_is_refused_without_a_warning(): void {
        $path = $this->package('{"name":"Gem"}');
        $this->tamper($path, null, 12345);
        $zip = $this->open($path);

        $warnings = 0;
        set_error_handler(static function () use (&$warnings): bool {
            $warnings++;
            return true;
        });
        try {
            $result = design_assets::read_limited($zip, 'design.json', 1000);
        } finally {
            restore_error_handler();
        }
        $this->assertNull($result);
        $this->assertSame(0, $warnings);
    }
}
