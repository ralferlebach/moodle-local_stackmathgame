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

use local_stackmathgame\local\service\encounter_assets;

/**
 * The machine checks of an encounter design's artwork (issue #30, AK09/AK11, D06).
 *
 * Small PNGs drawn here stand in for the commissioned artwork: a clean set, and the same set with one
 * fault each.
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\local\service\encounter_assets
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class encounter_assets_test extends \advanced_testcase {
    /** @var int[] Frame width and height of the test strips. */
    private const FRAME = [32, 24];

    /**
     * Draw a strip: per frame a filled box on a transparent ground.
     *
     * @param array[] $boxes Per frame [left, top, right, bottom] within the frame, [] for an empty frame.
     * @param bool $opaque Fill the background, as a flattened export would.
     * @return string The path.
     */
    private function strip(array $boxes, bool $opaque = false): string {
        [$w, $h] = self::FRAME;
        $image = imagecreatetruecolor($w * count($boxes), $h);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 255, 255, 255, $opaque ? 0 : 127));
        foreach ($boxes as $i => $box) {
            if ($box) {
                imagefilledrectangle(
                    $image,
                    $i * $w + $box[0],
                    $box[1],
                    $i * $w + $box[2],
                    $box[3],
                    imagecolorallocatealpha($image, 200, 90, 20, 0)
                );
            }
        }
        return $this->save($image);
    }

    /**
     * Draw a background whose colour runs from one edge to the other.
     *
     * @param int[] $left Grey values of the left edge (upper, lower half).
     * @param int[] $right Grey values of the right edge.
     * @param int $alpha GD alpha of one pixel in the middle.
     * @return string The path.
     */
    private function background(array $left, array $right, int $alpha = 0): string {
        $image = imagecreatetruecolor(64, 64);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        for ($x = 0; $x < 64; $x++) {
            foreach ([0, 1] as $half) {
                $grey = (int)round($left[$half] + ($right[$half] - $left[$half]) * $x / 63);
                imageline($image, $x, $half * 32, $x, $half * 32 + 31, imagecolorallocatealpha($image, $grey, $grey, $grey, 0));
            }
        }
        if ($alpha) {
            imagesetpixel($image, 30, 30, imagecolorallocatealpha($image, 0, 0, 0, $alpha));
        }
        return $this->save($image);
    }

    /**
     * Save an image as PNG.
     *
     * @param \GdImage $image The image.
     * @return string The path.
     */
    private function save(\GdImage $image): string {
        $path = make_request_directory() . '/' . random_string(8) . '.png';
        imagepng($image, $path);
        return $path;
    }

    /**
     * A small design with one machine, a hero's throw, a tool and two joined worlds.
     *
     * @return array{0: array, 1: string[]} Mechanics and files.
     */
    private function design(): array {
        $sequence = fn(string $asset) => ['asset' => $asset, 'frames' => 2, 'fps' => 8, 'frameWidth' => self::FRAME[0],
            'frameHeight' => self::FRAME[1], 'anchorY' => 1.0];
        $piece = fn(string $asset) => ['asset' => $asset, 'tileWidth' => 64, 'tileHeight' => 64];
        $mechanics = [
            'encounters' => ['machines' => [['id' => 'press', 'sequences' => ['idle' => $sequence('press')]]]],
            'hero' => ['sequences' => ['throw' => $sequence('hero')], 'projectile' => $sequence('tool')],
            'worlds' => [
                ['id' => 'a'] + $piece('a') + ['enter' => $piece('ba')],
                ['id' => 'b'] + $piece('b') + ['enter' => $piece('ab')],
            ],
        ];
        $good = [[4, 4, 27, 23], [5, 3, 26, 23]];
        return [$mechanics, [
            'press' => $this->strip($good),
            'hero' => $this->strip($good),
            'tool' => $this->strip([[10, 8, 20, 14], [12, 6, 18, 16]]),
            'a' => $this->background([200, 60], [200, 60]),
            'b' => $this->background([90, 130], [90, 130]),
            'ab' => $this->background([200, 60], [90, 130]),
            'ba' => $this->background([90, 130], [200, 60]),
        ]];
    }

    /**
     * Clean artwork passes, and nothing is left unexamined.
     */
    public function test_clean_artwork_passes(): void {
        [$mechanics, $files] = $this->design();
        $this->assertSame(['problems' => [], 'notes' => []], encounter_assets::inspect($mechanics, $files));
    }

    /**
     * Each fault is found and named.
     *
     * @dataProvider faults
     * @param string $key The asset replaced.
     * @param string $how The method drawing the replacement.
     * @param array $args Its arguments.
     * @param string $expected A fragment of the problem.
     */
    public function test_a_fault_is_found(string $key, string $how, array $args, string $expected): void {
        [$mechanics, $files] = $this->design();
        $files[$key] = $how === '' ? '/nowhere.png' : $this->$how(...$args);
        $problems = implode(' | ', encounter_assets::inspect($mechanics, $files)['problems']);
        $this->assertStringContainsString($expected, $problems);
    }

    /**
     * Faulty replacements.
     *
     * @return array[] Asset, method, arguments, expected fragment.
     */
    public static function faults(): array {
        $good = [4, 4, 27, 23];
        return [
            'file missing' => ['press', '', [], 'machine.press.idle: file missing'],
            'one frame too few' => ['press', 'strip', [[$good]], 'file is 32x24, declared are 64x24'],
            'cut off on the right' => ['press', 'strip', [[$good, [4, 4, 31, 23]]], 'frame 2: the picture touches the frame edge'],
            'cut off at the top' => ['hero', 'strip', [[$good, [4, 0, 27, 23]]], 'hero.throw frame 2: the picture touches'],
            'runs in from the neighbour' => ['press', 'strip', [[$good, [0, 4, 20, 23]]], 'frame 2: the picture touches'],
            'flattened background' => ['press', 'strip', [[$good, $good], true], 'frame 1: no transparent background'],
            'empty frame' => ['press', 'strip', [[$good, []]], 'frame 2: empty'],
            'floats above the ground' => ['press', 'strip', [[$good, [4, 4, 27, 18]]], 'frame 2: stands 5 px off'],
            'background with a hole' => ['a', 'background', [[200, 60], [200, 60], 60], 'worlds.0: background has transparent'],
            'tile with a seam' => ['b', 'background', [[90, 130], [200, 60]], 'worlds.1: the tile does not continue'],
            'entry leads elsewhere' => ['ab', 'background', [[200, 60], [10, 10]], 'worlds.1.enter: does not lead into its world'],
            'entry starts elsewhere' => ['ab', 'background', [[10, 10], [90, 130]], 'worlds.1.enter: does not continue'],
        ];
    }

    /**
     * The tool in flight stands on nothing, so its height is not measured against a ground.
     */
    public function test_the_thrown_tool_has_no_ground(): void {
        [$mechanics, $files] = $this->design();
        $files['tool'] = $this->strip([[10, 2, 20, 6], [12, 10, 18, 16]]);
        $this->assertSame([], encounter_assets::inspect($mechanics, $files)['problems']);
    }

    /**
     * The placeholder design has the declared geometry throughout; that its pixels were not looked at
     * is said for every file.
     */
    public function test_the_placeholder_design_has_the_declared_geometry(): void {
        $dir = __DIR__ . '/../fixtures/designs/rpg_industry';
        $manifest = json_decode(file_get_contents($dir . '/manifest.json'), true);
        $mechanics = json_decode(file_get_contents($dir . '/mechanics.json'), true);
        $files = array_map(fn($path) => $dir . '/' . $path, $manifest['assetslots']);
        $result = encounter_assets::inspect($mechanics, $files);
        $this->assertSame([], $result['problems']);
        // 25 machine strips, 6 of the hero, the tool, 5 worlds and the 5 sections between them.
        $this->assertCount(42, $result['notes']);
    }
}
