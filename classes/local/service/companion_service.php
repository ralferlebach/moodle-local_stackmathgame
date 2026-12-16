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
 * Tamed encounters and companions, decided on the server (issue #30, L30a).
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_stackmathgame\local\service;

/**
 * Which encounters a player has tamed, in which order, and which of them walk with the hero.
 *
 * An encounter is a scene - the question it was earned for (issue #22) - not a machine type: two
 * scenes showing the excavator are two encounters. It is tamed when the server's record says the
 * scene is solved; a wrong or partial answer, a repeat, a reload, going back or a new attempt
 * cannot add, double or reorder one. The machine an encounter showed is fixed when it is tamed and
 * stored with the scene ("machine"), so a later reorder of the quiz moves the encounter with its
 * question and keeps its machine. The order is the order of first solves ("solvedorder", ms,
 * falling back to "solvedat" and the slot for older entries).
 *
 * The browser receives the result (api::export_profile()) and only draws it.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class companion_service {
    /** @var int[] The companion limits a design may choose. */
    public const LIMITS = encounter_schema::LIMITS;

    /** @var int The limit when the design names none. */
    public const DEFAULT_LIMIT = 5;

    /**
     * The design mechanics of an activity, when they declare encounters.
     *
     * @param int $cmid The activity.
     * @return array|null The decoded mechanics, or null for a legacy design.
     */
    public static function mechanics_for(int $cmid): ?array {
        global $DB;
        $designid = (int)$DB->get_field('local_stackmathgame', 'designid', ['cmid' => $cmid]);
        if ($designid <= 0) {
            return null;
        }
        $mechanics = json_decode((string)$DB->get_field('local_stackmathgame_design', 'mechanicsjson', ['id' => $designid]), true);
        return is_array($mechanics) && !empty($mechanics['encounters']['machines']) ? $mechanics : null;
    }

    /**
     * The machine a scene shows before it is tamed: pinned to the slot, else the declared order.
     *
     * @param int $slot The scene's current slot.
     * @param array $mechanics The design's mechanics.
     * @return string|null The machine id.
     */
    public static function machine_for_slot(int $slot, array $mechanics): ?string {
        $machines = (array)($mechanics['encounters']['machines'] ?? []);
        if ($slot <= 0 || !$machines) {
            return null;
        }
        $ids = array_values(array_filter(array_map(static fn($m) => (string)($m['id'] ?? ''), $machines)));
        $pinned = (string)($mechanics['encounters']['slots'][(string)$slot] ?? '');
        if ($pinned !== '' && in_array($pinned, $ids, true)) {
            return $pinned;
        }
        $order = array_values(array_filter(array_map('strval', (array)($mechanics['encounters']['order'] ?? []))));
        $order = $order ?: $ids;
        $id = $order[($slot - 1) % count($order)];
        return in_array($id, $ids, true) ? $id : null;
    }

    /**
     * The companion limit of a design: 3, 5 or 7.
     *
     * @param array $mechanics The design's mechanics.
     * @return int The limit.
     */
    public static function limit_of(array $mechanics): int {
        $limit = (int)($mechanics['companions']['limit'] ?? 0);
        return in_array($limit, self::LIMITS, true) ? $limit : self::DEFAULT_LIMIT;
    }

    /**
     * The state the browser draws.
     *
     * @param array $scenes The activity's scenes on the quiz as it is now (profile_service::scene_slots()).
     * @param array $mechanics The design's mechanics.
     * @return array limit, count, tamed (all, oldest first), visible (the last `limit`), stage (id or '').
     */
    public static function state(array $scenes, array $mechanics): array {
        $tamed = [];
        foreach ($scenes as $slot => $entry) {
            if (!is_array($entry) || empty($entry['solved'])) {
                continue;
            }
            $machine = (string)($entry['machine'] ?? '') ?: (string)self::machine_for_slot((int)$slot, $mechanics);
            if ($machine === '') {
                continue;
            }
            $tamed[] = [
                // The encounter's identity is its question; a random slot's draw is its slot.
                'encounter' => !empty($entry['qbe']) ? 'q' . (int)$entry['qbe'] : 's' . (int)$slot,
                'slot' => (int)$slot,
                'machine' => $machine,
                'order' => (int)($entry['solvedorder'] ?? ((int)($entry['solvedat'] ?? $entry['lastsubmitted'] ?? 0) * 1000)),
            ];
        }
        usort($tamed, static fn(array $a, array $b): int => ($a['order'] <=> $b['order']) ?: ($a['slot'] <=> $b['slot']));
        // One companion per encounter, whatever the stored data says.
        $seen = [];
        $tamed = array_values(array_filter($tamed, static function (array $t) use (&$seen): bool {
            if (isset($seen[$t['encounter']])) {
                return false;
            }
            $seen[$t['encounter']] = true;
            return true;
        }));
        $limit = self::limit_of($mechanics);
        $stage = '';
        foreach ((array)($mechanics['stages'] ?? []) as $candidate) {
            if (count($tamed) >= (int)($candidate['minsolved'] ?? 0)) {
                $stage = (string)($candidate['id'] ?? '');
            }
        }
        return [
            'limit' => $limit,
            'count' => count($tamed),
            'tamed' => $tamed,
            'visible' => array_slice($tamed, max(0, count($tamed) - $limit)),
            'stage' => $stage,
        ];
    }
}
