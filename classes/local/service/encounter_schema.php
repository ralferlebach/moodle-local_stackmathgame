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

namespace local_stackmathgame\local\service;

/**
 * The declarative encounter mechanics of a design (issue #30): machines, companions, worlds, stages.
 *
 * A design describes its machines as data - an id, a role, and one sprite sequence per state -
 * so a new machine type needs no new code path in the renderer. This class checks that data
 * where it enters the site (design import, bundled packages): ids, roles, sequences with their
 * frame geometry and timing, the asset each one names, the companion limit, worlds and stage
 * thresholds. A design without "encounters" is a legacy design and is not touched.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class encounter_schema {
    /** @var string[] Roles a machine can have in an encounter. */
    public const ROLES = ['enemy', 'boss'];

    /** @var string[] The sequences every machine declares. */
    public const SEQUENCES = ['idle', 'action', 'reaction', 'tamed', 'companion'];

    /** @var string[] The hero's states; each needs a sequence when the design declares a hero. */
    public const HERO_STATES = ['idle', 'run', 'windup', 'throw', 'recovery', 'celebrate'];

    /** @var int[] Allowed companion limits. */
    public const LIMITS = [3, 5, 7];

    /** @var int Most machines one design may declare. */
    public const MAX_MACHINES = 32;

    /** @var int Largest frame edge, in pixels. */
    public const MAX_FRAME = 1024;

    /**
     * Check a design's mechanics; return what is wrong.
     *
     * @param array $mechanics The decoded mechanics.json.
     * @param string[] $assetkeys The asset slots the design provides.
     * @return string[] Problems, as stable keys with the offending part ("machine.excavator.idle: frames").
     */
    public static function validate(array $mechanics, array $assetkeys): array {
        $enc = $mechanics['encounters'] ?? null;
        if ($enc === null) {
            return [];
        }
        $errors = [];
        if (!is_array($enc) || !is_array($enc['machines'] ?? null) || !$enc['machines']) {
            return ['encounters: no machines'];
        }
        if (count($enc['machines']) > self::MAX_MACHINES) {
            $errors[] = 'encounters: too many machines';
        }
        $ids = [];
        foreach ($enc['machines'] as $i => $machine) {
            $id = is_array($machine) ? (string)($machine['id'] ?? '') : '';
            $where = 'machine.' . ($id !== '' ? $id : '#' . $i);
            if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/', $id)) {
                $errors[] = $where . ': id';
                continue;
            }
            if (isset($ids[$id])) {
                $errors[] = $where . ': duplicate id';
            }
            $ids[$id] = true;
            if (!in_array($machine['role'] ?? '', self::ROLES, true)) {
                $errors[] = $where . ': role';
            }
            foreach (self::SEQUENCES as $state) {
                $sequence = $machine['sequences'][$state] ?? null;
                $errors = array_merge($errors, self::check_sequence($sequence, $where . '.' . $state, $assetkeys));
            }
        }
        foreach ((array)($enc['order'] ?? []) as $id) {
            if (!isset($ids[(string)$id])) {
                $errors[] = 'encounters.order: unknown machine ' . s((string)$id);
            }
        }
        foreach ((array)($enc['slots'] ?? []) as $slot => $id) {
            if ((int)$slot <= 0 || !isset($ids[(string)$id])) {
                $errors[] = 'encounters.slots.' . (int)$slot;
            }
        }
        $limit = $mechanics['companions']['limit'] ?? null;
        if ($limit !== null && !in_array((int)$limit, self::LIMITS, true)) {
            $errors[] = 'companions.limit';
        }
        if (isset($mechanics['hero'])) {
            foreach (self::HERO_STATES as $state) {
                $sequence = $mechanics['hero']['sequences'][$state] ?? null;
                $errors = array_merge($errors, self::check_sequence($sequence, 'hero.' . $state, $assetkeys));
            }
        }
        $previous = -1;
        foreach ((array)($mechanics['stages'] ?? []) as $i => $stage) {
            $min = $stage['minsolved'] ?? null;
            $id = (string)($stage['id'] ?? '');
            if (!is_int($min) || $min < 0 || $min <= $previous || !preg_match('/^[a-z][a-z0-9_]{0,31}$/', $id)) {
                $errors[] = 'stages.' . $i;
                continue;
            }
            $previous = $min;
            if (isset($stage['asset']) && !in_array((string)$stage['asset'], $assetkeys, true)) {
                $errors[] = 'stages.' . $i . ': asset';
            }
        }
        foreach ((array)($mechanics['worlds'] ?? []) as $i => $world) {
            if (!in_array((string)($world['asset'] ?? ''), $assetkeys, true)) {
                $errors[] = 'worlds.' . $i . ': asset';
            }
            $w = $world['tileWidth'] ?? 0;
            $h = $world['tileHeight'] ?? 0;
            if (!is_int($w) || !is_int($h) || $w < 64 || $h < 64 || $w > 8192 || $h > 4096) {
                $errors[] = 'worlds.' . $i . ': tile size';
            }
        }
        return $errors;
    }

    /**
     * Check one sprite sequence.
     *
     * @param mixed $sequence The sequence.
     * @param string $where Where it is, for the message.
     * @param string[] $assetkeys The design's asset slots.
     * @return string[] Problems.
     */
    private static function check_sequence($sequence, string $where, array $assetkeys): array {
        if (!is_array($sequence)) {
            return [$where . ': missing'];
        }
        $errors = [];
        if (!in_array((string)($sequence['asset'] ?? ''), $assetkeys, true)) {
            $errors[] = $where . ': asset';
        }
        $frames = $sequence['frames'] ?? null;
        if (!is_int($frames) || $frames < 1 || $frames > 64) {
            $errors[] = $where . ': frames';
        }
        $fps = $sequence['fps'] ?? null;
        if (!is_int($fps) || $fps < 1 || $fps > 60) {
            $errors[] = $where . ': fps';
        }
        foreach (['frameWidth', 'frameHeight'] as $edge) {
            $value = $sequence[$edge] ?? null;
            if (!is_int($value) || $value < 8 || $value > self::MAX_FRAME) {
                $errors[] = $where . ': ' . $edge;
            }
        }
        $anchor = $sequence['anchorY'] ?? 1.0;
        if (!is_numeric($anchor) || $anchor < 0 || $anchor > 1) {
            $errors[] = $where . ': anchorY';
        }
        if (!in_array($sequence['facing'] ?? 'right', ['left', 'right'], true)) {
            $errors[] = $where . ': facing';
        }
        if (isset($sequence['loop']) && !is_bool($sequence['loop'])) {
            $errors[] = $where . ': loop';
        }
        return $errors;
    }
}
