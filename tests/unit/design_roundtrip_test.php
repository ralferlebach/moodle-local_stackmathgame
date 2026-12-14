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

use local_stackmathgame\local\packaging\design_assets;
use local_stackmathgame\studio\design_exporter;
use local_stackmathgame\studio\design_validator;
use local_stackmathgame\studio\theme_importer;

/**
 * Design packages: import → studio export → re-import keeps the artwork; failures change nothing;
 * limits hold before content is inflated (issue #25).
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\studio\design_exporter
 * @covers     \local_stackmathgame\studio\theme_importer
 * @covers     \local_stackmathgame\studio\design_validator
 * @covers     \local_stackmathgame\local\packaging\design_assets
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class design_roundtrip_test extends \advanced_testcase {
    /** @var string An SVG with nothing that runs. */
    const SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 2 2"><rect width="2" height="2" fill="#0a0"/></svg>';

    /**
     * Admin, clean state.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
    }

    /**
     * A small PNG whose bytes differ by seed.
     *
     * @param int $seed Varies the content.
     * @return string The bytes.
     */
    private static function png(int $seed): string {
        $image = imagecreatetruecolor(4, 4);
        imagefill($image, 0, 0, imagecolorallocate($image, $seed % 255, 40, 90));
        ob_start();
        imagepng($image);
        return (string)ob_get_clean();
    }

    /**
     * Write a ZIP.
     *
     * @param array $entries Path => content.
     * @param array $stored Paths to store uncompressed.
     * @return string The path.
     */
    private function zip(array $entries, array $stored = []): string {
        $path = make_request_directory() . '/p.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
            if (in_array($name, $stored, true)) {
                $zip->setCompressionName($name, \ZipArchive::CM_STORE);
            }
        }
        $zip->close();
        return $path;
    }

    /**
     * A package with PNG, SVG, a thumbnail and a sprite.
     *
     * @param string $name The design name.
     * @return array Path => content.
     */
    private function package(string $name = 'Forest'): array {
        return [
            'manifest.json' => json_encode([
                'name' => $name, 'slug' => 'forest_pack', 'modecomponent' => 'stackmathgamemode_rpg', 'version' => 1,
                'assetslots' => ['elf_idle' => 'art/elf.png', 'bg_forest' => 'art/bg.svg'],
                'thumbnail' => 'art/thumb.png',
                'sprites' => ['elf_idle' => ['frames' => 4, 'framewidth' => 1, 'frameheight' => 4, 'frameduration' => 80]],
            ]),
            'narrative.json' => json_encode(['world_enter' => ['Welcome']]),
            'art/elf.png' => self::png(1),
            'art/bg.svg' => self::SVG,
            'art/thumb.png' => self::png(2),
        ];
    }

    /**
     * The stored artwork of a design: key => sha1.
     *
     * @param int $designid The design.
     * @return array Hashes by key.
     */
    private function hashes(int $designid): array {
        global $DB;
        $design = $DB->get_record('local_stackmathgame_design', ['id' => $designid], '*', MUST_EXIST);
        $out = [];
        foreach (design_assets::stored_files($design) as $key => [, $content]) {
            $out[$key] = sha1($content);
        }
        ksort($out);
        return $out;
    }

    /**
     * Import → export → re-import, onto the same design and onto a fresh site, keeps every byte.
     */
    public function test_export_reimport_keeps_artwork_and_geometry(): void {
        global $DB;

        $first = theme_importer::import_file($this->zip($this->package()), 'forest.zip');
        $this->assertTrue($first['success'], (string)$first['error']);
        $id = (int)$first['designid'];
        $before = $this->hashes($id);
        $this->assertSame(['bg_forest', 'elf_idle', 'thumbnail'], array_keys($before));
        $sprites = json_decode($DB->get_field('local_stackmathgame_design', 'assetmanifestjson', ['id' => $id]), true)['sprites'];

        $exported = design_exporter::build_zip($id);
        $this->assertNotNull($exported);
        $path = make_request_directory() . '/export.zip';
        file_put_contents($path, $exported);
        $this->assertSame([], design_validator::validate_zip($path));

        // Replacing the same design.
        $again = theme_importer::import_file($path, 'export.zip');
        $this->assertTrue($again['success'], (string)$again['error']);
        $this->assertSame($id, (int)$again['designid']);
        $this->assertSame($before, $this->hashes($id));
        $this->assertSame(
            $sprites,
            json_decode($DB->get_field('local_stackmathgame_design', 'assetmanifestjson', ['id' => $id]), true)['sprites']
        );

        // A fresh target: the design is gone, the package alone brings it back.
        get_file_storage()->delete_area_files(\context_system::instance()->id, 'local_stackmathgame', design_assets::FILEAREA, $id);
        $DB->delete_records('local_stackmathgame_design', ['id' => $id]);
        $fresh = theme_importer::import_file($path, 'export.zip');
        $this->assertTrue($fresh['success'], (string)$fresh['error']);
        $this->assertSame($before, $this->hashes((int)$fresh['designid']));
        $this->assertSame(
            ['world_enter' => ['Welcome']],
            json_decode($DB->get_field('local_stackmathgame_design', 'narrativejson', ['id' => $fresh['designid']]), true)
        );
    }

    /**
     * A bundled design exports with its artwork too.
     */
    public function test_bundled_design_exports_its_artwork(): void {
        global $DB;

        \local_stackmathgame\game\theme_manager::ensure_default_design();
        $design = $DB->get_record_select('local_stackmathgame_design', 'isbundled = 1', null, '*', IGNORE_MULTIPLE);
        $this->assertNotFalse($design);
        $path = make_request_directory() . '/bundled.zip';
        file_put_contents($path, design_exporter::build_zip((int)$design->id));
        $this->assertSame([], design_validator::validate_zip($path));
        $zip = new \ZipArchive();
        $zip->open($path);
        $manifest = json_decode($zip->getFromName('manifest.json'), true);
        $this->assertNotEmpty($manifest['assetslots']);
        foreach ($manifest['assetslots'] as $relative) {
            $this->assertNotFalse($zip->statName($relative), "{$relative} is not in the export.");
        }
        $zip->close();
    }

    /**
     * A failure while storing leaves the previous design and artwork untouched.
     */
    public function test_failed_replacement_changes_nothing(): void {
        global $DB;

        // The test must not run inside PHPUnit's own reset transaction, or the importer's rollback
        // would only be recorded, not carried out, until that outer transaction ends.
        $this->preventResetByRollback();

        $first = theme_importer::import_file($this->zip($this->package('Original')), 'forest.zip');
        $id = (int)$first['designid'];
        $before = $this->hashes($id);

        // A package that passes every check - the files are there, declared and small - but one
        // of whose entries is damaged, so reading it while storing fails.
        $entries = $this->package('Replacement');
        $entries['art/elf.png'] = str_repeat('A', 4096);
        $path = $this->zip($entries, ['art/elf.png']);
        $raw = file_get_contents($path);
        $pos = strpos($raw, str_repeat('A', 4096));
        $raw[$pos + 2000] = 'B';
        file_put_contents($path, $raw);
        $this->assertSame([], design_validator::validate_zip($path), 'The damage must only show when reading.');

        $result = theme_importer::import_file($path, 'broken.zip');
        $this->resetDebugging();

        $this->assertFalse($result['success']);
        $this->assertSame(get_string('designimport_storefailed', 'local_stackmathgame'), $result['error']);
        $this->assertSame('Original', $DB->get_field('local_stackmathgame_design', 'name', ['id' => $id]));
        $this->assertSame($before, $this->hashes($id));
    }

    /**
     * Limits hold before content is inflated: size, depth, entry count, highly compressed JSON.
     */
    public function test_limits(): void {
        $base = $this->package();

        $deep = str_repeat('{"a":', design_assets::MAX_JSON_DEPTH + 5) . '1' . str_repeat('}', design_assets::MAX_JSON_DEPTH + 5);
        $cases = [
            'deep JSON' => ['ui.json' => $deep],
            'compressed oversized JSON' => ['mechanics.json' => '{"x":"' . str_repeat(' ', design_assets::MAX_JSON_BYTES) . '"}'],
            'a list instead of an object' => ['narrative.json' => '[1,2]'],
            'oversized SVG' => ['art/bg.svg' => '<svg>' . str_repeat(' ', design_assets::MAX_SVG_BYTES) . '</svg>'],
        ];
        foreach ($cases as $why => $override) {
            $errors = design_validator::validate_zip($this->zip(array_replace($base, $override)));
            $this->assertNotEmpty($errors, "Accepted: {$why}");
        }

        $many = $base;
        for ($i = 0; $i <= design_assets::MAX_ENTRIES; $i++) {
            $many["extra/{$i}.txt"] = 'x';
        }
        $this->assertSame(
            [get_string('designimport_toomanyentries', 'local_stackmathgame', design_assets::MAX_ENTRIES)],
            design_validator::validate_zip($this->zip($many))
        );
    }

    /**
     * Messages are language strings and name package entries, not server paths.
     */
    public function test_messages_are_localised_and_pathless(): void {
        global $CFG;

        $entries = $this->package();
        unset($entries['art/elf.png']);
        $result = theme_importer::import_file($this->zip($entries), 'x.zip');
        $this->assertFalse($result['success']);
        $this->assertStringContainsString("'art/elf.png' is not in the package", $result['error']);
        $this->assertStringNotContainsString($CFG->dataroot, $result['error']);
        $this->assertStringNotContainsString($CFG->tempdir, $result['error']);
    }
}
