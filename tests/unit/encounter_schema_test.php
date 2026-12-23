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
use local_stackmathgame\local\service\encounter_schema;
use local_stackmathgame\local\packaging\design_assets;
use local_stackmathgame\studio\design_exporter;
use local_stackmathgame\studio\design_validator;
use local_stackmathgame\studio\theme_importer;

/**
 * Declarative machine encounters of a design (issue #30, AK01/AK02/AK05/AK07/AK09/AK10, D01/D06).
 *
 * Built on the synthetic industry design in tests/fixtures/designs/rpg_industry, which has the
 * structure of the commissioned artwork: five machine types, five worlds, three gear stages.
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\local\service\encounter_schema
 * @covers     \local_stackmathgame\studio\design_validator
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class encounter_schema_test extends advanced_testcase {
    /** @var string The fixture package directory. */
    private const FIXTURE = __DIR__ . '/../fixtures/designs/rpg_industry';

    /**
     * The fixture's manifest and mechanics.
     *
     * @return array{0: array, 1: array} Manifest and mechanics.
     */
    private function fixture(): array {
        return [
            json_decode(file_get_contents(self::FIXTURE . '/manifest.json'), true),
            json_decode(file_get_contents(self::FIXTURE . '/mechanics.json'), true),
        ];
    }

    /**
     * Zip the fixture, with changes, the way an author uploads it.
     *
     * @param callable|null $change Gets [manifest, mechanics] by reference before zipping.
     * @return string The ZIP path.
     */
    private function package(?callable $change = null): string {
        [$manifest, $mechanics] = $this->fixture();
        if ($change) {
            $change($manifest, $mechanics);
        }
        $path = make_request_directory() . '/rpg_industry.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::FIXTURE, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $relative = substr($file->getPathname(), strlen(self::FIXTURE) + 1);
            if (!in_array($relative, ['manifest.json', 'mechanics.json'], true)) {
                $zip->addFile($file->getPathname(), $relative);
            }
        }
        $zip->addFromString('manifest.json', json_encode($manifest));
        $zip->addFromString('mechanics.json', json_encode($mechanics));
        $zip->close();
        return $path;
    }

    /**
     * The fixture is valid: five machine types with every sequence, worlds, stages, a limit.
     */
    public function test_the_industry_design_is_valid(): void {
        [$manifest, $mechanics] = $this->fixture();
        $this->assertSame([], encounter_schema::validate($mechanics, array_keys($manifest['assetslots'])));
        $this->assertCount(5, $mechanics['encounters']['machines']);
        $this->assertCount(5, $mechanics['worlds']);
        $this->assertSame([], design_validator::validate_zip($this->package()));
    }

    /**
     * A legacy design without encounters is not touched.
     */
    public function test_a_legacy_design_is_left_alone(): void {
        $this->assertSame([], encounter_schema::validate(['mode' => 'rpg', 'version' => 1], []));
    }

    /**
     * Every assumption the renderer makes is checked where the design enters the site.
     *
     * @dataProvider broken_designs
     * @param string $expected A fragment of the expected problem.
     * @param callable $break What to change.
     */
    public function test_a_broken_design_is_refused(string $expected, callable $break): void {
        $this->resetAfterTest();
        [$manifest, $mechanics] = $this->fixture();
        $break($manifest, $mechanics);
        $problems = encounter_schema::validate($mechanics, array_keys($manifest['assetslots']));
        $this->assertNotEmpty($problems);
        $this->assertStringContainsString($expected, implode(' | ', $problems));

        // And the import refuses the package as a whole, with a localised message.
        $errors = design_validator::validate_zip($this->package($break));
        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('mechanics.json', implode(' ', $errors));
    }

    /**
     * Broken variants of the industry design.
     *
     * @return array[] Expected problem fragment and the change that causes it.
     */
    public static function broken_designs(): array {
        return [
            'asset not shipped' => ['excavator.idle: asset', function (&$manifest, &$mechanics) {
                unset($manifest['assetslots']['excavator_idle']);
            }],
            'sequence missing' => ['plate.companion: missing', function (&$manifest, &$mechanics) {
                unset($mechanics['encounters']['machines'][1]['sequences']['companion']);
            }],
            'frames out of range' => ['forklift.action: frames', function (&$manifest, &$mechanics) {
                $mechanics['encounters']['machines'][2]['sequences']['action']['frames'] = 0;
            }],
            'frame too large' => ['frameWidth', function (&$manifest, &$mechanics) {
                $mechanics['encounters']['machines'][0]['sequences']['idle']['frameWidth'] = 5000;
            }],
            'anchor outside the frame' => ['anchorY', function (&$manifest, &$mechanics) {
                $mechanics['encounters']['machines'][0]['sequences']['idle']['anchorY'] = 1.5;
            }],
            'duplicate machine id' => ['duplicate id', function (&$manifest, &$mechanics) {
                $mechanics['encounters']['machines'][1]['id'] = 'excavator';
            }],
            'unsafe machine id' => ['id', function (&$manifest, &$mechanics) {
                $mechanics['encounters']['machines'][0]['id'] = '../x';
            }],
            'unknown role' => ['role', function (&$manifest, &$mechanics) {
                $mechanics['encounters']['machines'][0]['role'] = 'villain';
            }],
            'order names an unknown machine' => ['unknown machine', function (&$manifest, &$mechanics) {
                $mechanics['encounters']['order'][] = 'crane';
            }],
            'companion limit not 3, 5 or 7' => ['companions.limit', function (&$manifest, &$mechanics) {
                $mechanics['companions']['limit'] = 4;
            }],
            'stages not ascending' => ['stages.1', function (&$manifest, &$mechanics) {
                $mechanics['stages'][1]['minsolved'] = 0;
            }],
            'hero state missing' => ['hero.throw', function (&$manifest, &$mechanics) {
                unset($mechanics['hero']['sequences']['throw']);
            }],
            'world tile size impossible' => ['tile size', function (&$manifest, &$mechanics) {
                $mechanics['worlds'][0]['tileWidth'] = 10;
            }],
            'world section not shipped' => ['worlds.1.enter: asset', function (&$manifest, &$mechanics) {
                unset($manifest['assetslots']['enter_site']);
            }],
            'section drawn to another scale' => ['worlds.2.enter: tileHeight differs', function (&$manifest, &$mechanics) {
                $mechanics['worlds'][2]['enter']['tileHeight'] = 512;
            }],
            'ground line jumps between worlds' => ['worlds.3: ground differs', function (&$manifest, &$mechanics) {
                $mechanics['worlds'][3]['ground'] = 0.7;
            }],
            'horizon outside the picture' => ['worlds.0: horizon', function (&$manifest, &$mechanics) {
                $mechanics['worlds'][0]['horizon'] = 1.2;
            }],
            'tool not shipped' => ['hero.projectile: asset', function (&$manifest, &$mechanics) {
                unset($manifest['assetslots']['hero_tool']);
            }],
            'stage with an unknown movement' => ['stages.1: unknown state', function (&$manifest, &$mechanics) {
                $mechanics['stages'][1]['sequences'] = ['dance' => $mechanics['hero']['sequences']['idle']];
            }],
            'stage movement without frames' => ['stages.2.run: frames', function (&$manifest, &$mechanics) {
                $mechanics['stages'][2]['sequences'] = ['run' => ['frames' => 0] + $mechanics['hero']['sequences']['run']];
            }],
        ];
    }

    /**
     * The world tiles are horizontally seamless: both edge columns show the same scene.
     *
     * Checked on the vector source, which is what the placeholder ships: no shape of the tile
     * crosses either edge, so the last column continues into the first.
     */
    public function test_the_worlds_tile_without_a_seam(): void {
        [, $mechanics] = $this->fixture();
        foreach ($mechanics['worlds'] as $world) {
            $svg = simplexml_load_file(self::FIXTURE . '/assets/' . $world['asset'] . '.svg');
            $this->assertSame((string)$world['tileWidth'], (string)$svg['width']);
            $this->assertSame((string)$world['tileHeight'], (string)$svg['height']);
            foreach ($svg->rect as $rect) {
                $x = (float)($rect['x'] ?? 0);
                $width = (float)$rect['width'];
                $this->assertTrue(
                    ($x === 0.0 && $width === (float)$world['tileWidth']) || ($x > 0 && $x + $width < $world['tileWidth']),
                    $world['id'] . ': a shape crosses the tile edge at x=' . $x
                );
            }
        }
    }

    /**
     * Studio export and re-import keep the encounters and every strip byte for byte (#25/#30).
     */
    public function test_the_industry_design_survives_export_and_reimport(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $first = theme_importer::import_file($this->package(), 'rpg_industry.zip');
        $this->assertTrue($first['success'], (string)$first['error']);
        $id = (int)$first['designid'];
        $before = $this->stored($id);
        $mechanics = $DB->get_field('local_stackmathgame_design', 'mechanicsjson', ['id' => $id]);
        $this->assertSame([], encounter_schema::validate(json_decode($mechanics, true), array_keys($before)));

        $path = make_request_directory() . '/export.zip';
        file_put_contents($path, design_exporter::build_zip($id));
        $this->assertSame([], design_validator::validate_zip($path));

        // Onto a site without the design: the package alone brings encounters and strips back.
        get_file_storage()->delete_area_files(\context_system::instance()->id, 'local_stackmathgame', design_assets::FILEAREA, $id);
        $DB->delete_records('local_stackmathgame_design', ['id' => $id]);
        $again = theme_importer::import_file($path, 'export.zip');
        $this->assertTrue($again['success'], (string)$again['error']);
        $this->assertSame($before, $this->stored((int)$again['designid']));
        $this->assertSame(
            json_decode($mechanics, true),
            json_decode($DB->get_field('local_stackmathgame_design', 'mechanicsjson', ['id' => $again['designid']]), true)
        );
    }

    /**
     * The stored artwork of a design: key => sha1.
     *
     * @param int $designid The design.
     * @return array Hashes by key.
     */
    private function stored(int $designid): array {
        global $DB;
        $design = $DB->get_record('local_stackmathgame_design', ['id' => $designid], '*', MUST_EXIST);
        $out = [];
        foreach (design_assets::stored_files($design) as $key => [, $content]) {
            $out[$key] = sha1($content);
        }
        ksort($out);
        return $out;
    }
}
