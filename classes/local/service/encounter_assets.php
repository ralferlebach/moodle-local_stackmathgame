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

namespace local_stackmathgame\local\service;

/**
 * Checks the artwork of an encounter design against what its mechanics.json declares (issue #30, D06).
 *
 * encounter_schema checks the declaration; this looks into the files: a sprite strip is exactly as
 * wide as its frames, has a real alpha channel, and no frame's picture touches the frame's edge -
 * where it would be cut off or run into its neighbour; a figure stands on its declared ground anchor
 * in every frame; a world tile is opaque to the last pixel, and its edges, and those of the section
 * leading into it, meet. What the eye has to judge - halos, style, smooth movement - is not decided
 * here; this only finds what a machine can find for certain.
 *
 * PNG, GIF and WebP are examined pixel by pixel; for SVG only the geometry is known without
 * rendering it, and the result says so.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class encounter_assets {
    /** @var int Transparent pixels every frame keeps on the left, right and top. */
    public const MARGIN = 1;

    /** @var int GD's alpha from which a pixel counts as transparent (0 opaque, 127 transparent). */
    private const CLEAR = 120;

    /** @var float How far the feet may be from the declared anchor, as a share of the frame height. */
    private const ANCHOR_TOLERANCE = 0.03;

    /** @var int Largest mean difference per colour channel of two edges that are meant to meet. */
    private const SEAM_TOLERANCE = 24;

    /**
     * Inspect a design's files.
     *
     * @param array $mechanics The decoded mechanics.json.
     * @param string[] $files Asset key => absolute path.
     * @return array{problems: string[], notes: string[]} What is wrong; what could not be examined.
     */
    public static function inspect(array $mechanics, array $files): array {
        $problems = [];
        $notes = [];
        foreach (self::sequences($mechanics) as $where => [$sequence, $grounded]) {
            $image = self::open($files, $sequence, $where, (int)($sequence['frames'] ?? 0), $problems, $notes);
            if ($image) {
                $problems = array_merge($problems, self::check_strip($image, $sequence, $where, $grounded));
            }
        }
        $worlds = array_values((array)($mechanics['worlds'] ?? []));
        $edges = [];
        foreach ($worlds as $i => $world) {
            foreach (['enter', 'tile'] as $kind) {
                $piece = $kind === 'enter' ? ($world['enter'] ?? null) : $world;
                if (!$piece) {
                    continue;
                }
                $where = 'worlds.' . $i . ($kind === 'enter' ? '.enter' : '');
                $size = ['asset' => $piece['asset'] ?? '', 'frameWidth' => $piece['tileWidth'] ?? 0,
                    'frameHeight' => $piece['tileHeight'] ?? 0];
                $image = self::open($files, $size, $where, 1, $problems, $notes);
                if (!$image) {
                    continue;
                }
                if (!self::is_opaque($image)) {
                    $problems[] = $where . ': background has transparent pixels';
                }
                $edges[$i][$kind] = [self::column($image, 0), self::column($image, imagesx($image) - 1)];
            }
        }
        foreach ($edges as $i => $pieces) {
            if (isset($pieces['tile']) && !self::meets($pieces['tile'][1], $pieces['tile'][0])) {
                $problems[] = 'worlds.' . $i . ': the tile does not continue into itself';
            }
            if (!isset($pieces['enter'])) {
                continue;
            }
            if (isset($pieces['tile']) && !self::meets($pieces['enter'][1], $pieces['tile'][0])) {
                $problems[] = 'worlds.' . $i . '.enter: does not lead into its world';
            }
            $previous = $edges[($i + count($worlds) - 1) % count($worlds)]['tile'] ?? null;
            if ($previous && !self::meets($previous[1], $pieces['enter'][0])) {
                $problems[] = 'worlds.' . $i . '.enter: does not continue the previous world';
            }
        }
        return ['problems' => $problems, 'notes' => $notes];
    }

    /**
     * Every sprite sequence a design declares.
     *
     * @param array $mechanics The mechanics.
     * @return array[] Where => [sequence, whether the figure stands on the ground].
     */
    private static function sequences(array $mechanics): array {
        $all = [];
        foreach ((array)($mechanics['encounters']['machines'] ?? []) as $machine) {
            foreach ((array)($machine['sequences'] ?? []) as $state => $sequence) {
                $all['machine.' . ($machine['id'] ?? '?') . '.' . $state] = [(array)$sequence, true];
            }
        }
        foreach ((array)($mechanics['hero']['sequences'] ?? []) as $state => $sequence) {
            // A celebrating or running figure may leave the ground.
            $all['hero.' . $state] = [(array)$sequence, !in_array($state, ['celebrate', 'run'], true)];
        }
        if (isset($mechanics['hero']['projectile'])) {
            $all['hero.projectile'] = [(array)$mechanics['hero']['projectile'], false];
        }
        foreach ((array)($mechanics['stages'] ?? []) as $i => $stage) {
            foreach ((array)($stage['sequences'] ?? []) as $state => $sequence) {
                $all['stages.' . $i . '.' . $state] = [(array)$sequence, !in_array($state, ['celebrate', 'run'], true)];
            }
        }
        return $all;
    }

    /**
     * Open an asset and compare its size with the declaration.
     *
     * @param string[] $files Asset key => path.
     * @param array $piece asset, frameWidth, frameHeight.
     * @param string $where Where it is declared.
     * @param int $frames Frames side by side.
     * @param string[] $problems Collects problems.
     * @param string[] $notes Collects what could not be examined.
     * @return \GdImage|null The image when its pixels can be examined.
     */
    private static function open(
        array $files,
        array $piece,
        string $where,
        int $frames,
        array &$problems,
        array &$notes
    ): ?\GdImage {
        $path = $files[(string)($piece['asset'] ?? '')] ?? '';
        if ($path === '' || !is_readable($path)) {
            $problems[] = $where . ': file missing';
            return null;
        }
        $expected = [$frames * (int)$piece['frameWidth'], (int)$piece['frameHeight']];
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'svg') {
            $svg = @simplexml_load_string((string)file_get_contents($path), \SimpleXMLElement::class, LIBXML_NONET);
            $size = $svg ? [(int)$svg['width'], (int)$svg['height']] : [0, 0];
            $image = null;
            $notes[] = $where . ': SVG, only the geometry was checked';
        } else {
            $image = @imagecreatefromstring((string)file_get_contents($path)) ?: null;
            $size = $image ? [imagesx($image), imagesy($image)] : [0, 0];
        }
        if ($size !== $expected) {
            $problems[] = $where . ': file is ' . implode('x', $size) . ', declared are ' . implode('x', $expected);
            return null;
        }
        if ($image && !imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }
        return $image;
    }

    /**
     * Check a sprite strip frame by frame.
     *
     * @param \GdImage $image The strip.
     * @param array $sequence Its declaration.
     * @param string $where Where it is declared.
     * @param bool $grounded Whether the figure stands on the ground.
     * @return string[] Problems.
     */
    private static function check_strip(\GdImage $image, array $sequence, string $where, bool $grounded): array {
        $problems = [];
        $width = (int)$sequence['frameWidth'];
        $height = (int)$sequence['frameHeight'];
        $feet = (float)($sequence['anchorY'] ?? 1.0) * $height;
        for ($frame = 0; $frame < (int)$sequence['frames']; $frame++) {
            $box = self::bounds($image, $frame * $width, $width, $height);
            $name = $where . ' frame ' . ($frame + 1);
            if (!$box) {
                $problems[] = $name . ': empty';
                continue;
            }
            [$left, $top, $right, $bottom] = $box;
            if ($left === 0 && $top === 0 && $right === $width - 1 && $bottom === $height - 1) {
                $problems[] = $name . ': no transparent background';
                continue;
            }
            // The bottom may be touched: a figure with anchorY 1 stands on the frame's last line.
            if ($left < self::MARGIN || $top < self::MARGIN || $right >= $width - self::MARGIN) {
                $problems[] = $name . ': the picture touches the frame edge';
            }
            if ($grounded && abs($bottom + 1 - $feet) > max(1, self::ANCHOR_TOLERANCE * $height)) {
                $problems[] = $name . ': stands ' . round(abs($bottom + 1 - $feet)) . ' px off the declared ground';
            }
        }
        return $problems;
    }

    /**
     * The box of all visible pixels of a frame.
     *
     * @param \GdImage $image The strip.
     * @param int $x0 The frame's left edge.
     * @param int $width The frame's width.
     * @param int $height The frame's height.
     * @return int[]|null Left, top, right, bottom within the frame; null when nothing is visible.
     */
    private static function bounds(\GdImage $image, int $x0, int $width, int $height): ?array {
        $box = null;
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if (((imagecolorat($image, $x0 + $x, $y) >> 24) & 0x7F) >= self::CLEAR) {
                    continue;
                }
                $box = $box
                    ? [min($box[0], $x), $box[1], max($box[2], $x), $y]
                    : [$x, $y, $x, $y];
            }
        }
        return $box;
    }

    /**
     * Whether every pixel of a background is opaque.
     *
     * @param \GdImage $image The background.
     * @return bool True when so.
     */
    private static function is_opaque(\GdImage $image): bool {
        for ($y = 0, $h = imagesy($image); $y < $h; $y++) {
            for ($x = 0, $w = imagesx($image); $x < $w; $x++) {
                if ((imagecolorat($image, $x, $y) >> 24) & 0x7F) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * One pixel column of an image.
     *
     * @param \GdImage $image The image.
     * @param int $x The column.
     * @return array[] Red, green, blue per row.
     */
    private static function column(\GdImage $image, int $x): array {
        $column = [];
        for ($y = 0, $h = imagesy($image); $y < $h; $y++) {
            $c = imagecolorat($image, $x, $y);
            $column[] = [($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF];
        }
        return $column;
    }

    /**
     * Whether two edges continue each other.
     *
     * @param array[] $left The right edge of the left piece.
     * @param array[] $right The left edge of the right piece.
     * @return bool True when they do.
     */
    private static function meets(array $left, array $right): bool {
        if (count($left) !== count($right)) {
            return false;
        }
        $difference = 0;
        foreach ($left as $y => $pixel) {
            $difference += abs($pixel[0] - $right[$y][0]) + abs($pixel[1] - $right[$y][1]) + abs($pixel[2] - $right[$y][2]);
        }
        return $difference / (3 * max(1, count($left))) <= self::SEAM_TOLERANCE;
    }
}
