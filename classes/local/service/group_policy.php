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
 * What an alternatives node pays, and how often it counts (issue #9).
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_stackmathgame\local\service;

/**
 * The reward contract of an alternatives node.
 *
 * An alternatives page is ONE node of the level. The player is given `pick` of its questions per
 * attempt, a retry draws others; the questions are variants of the same task. So the node, not
 * the variant, is what earns:
 *
 * - The node's direction card is the card of the page's first slot - the same card the branch is
 *   taken from (navigation_resolver::node_slot()). Its rewards (score, xp) are the node's, whichever
 *   variant was answered; the cards of the other members do not pay.
 * - The node has `pick` positions. Each position is worth what one scene is worth: the full reward
 *   when solved, the partial share (profile_service::PARTIAL_FACTOR) for partial credit, nothing
 *   otherwise. The node's entitlement is the sum over its `pick` best variants, ranked by their best
 *   mark. With pick = 1 that is "the best variant counts"; with pick = 2 the two best.
 * - What has been paid is recorded per variant ("paid" in its scene entry). A submission pays the
 *   entitlement minus everything already paid for the node's current members, never less than 0.
 *
 * Consequences, by construction: a second variant pays nothing for being a different variant; a
 * partial answer on another variant pays nothing while a better one counts already; solving after
 * partial credit pays the remainder; repeats pay nothing; and when the teacher regroups the page,
 * the new node's members bring what they were paid along, so nothing is paid twice and nothing
 * moves to a node that did not earn it.
 *
 * firstsolve - the flag the item and badge bridges reward on - is true when a variant is solved
 * for the first time while fewer than `pick` of the node's variants were solved before.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class group_policy {
    /**
     * Settle one submission on an alternatives node.
     *
     * @param array $scenes The activity's scenes laid out on the quiz as it is now (scene_slots()).
     * @param array $group The node (page_group_resolver::alternatives_group()).
     * @param int $sceneslot The variant answered now, in the current layout.
     * @param float|null $fraction The unpenalised mark of this submission.
     * @param array|null $nodecard The node's direction card (the page's first slot).
     * @return array score, xp (to pay now), firstsolve, solved (this variant), paid (this variant's
     *     record after paying: ['score' => int, 'xp' => int]).
     */
    public static function settle(
        array $scenes,
        array $group,
        int $sceneslot,
        ?float $fraction,
        ?array $nodecard
    ): array {
        [$score, $xp] = self::node_rewards($nodecard);
        $before = self::fractions($scenes, $group['slots']);
        $after = $before;
        $after[$sceneslot] = max($before[$sceneslot] ?? 0.0, (float)($fraction ?? 0.0));

        $entitled = self::entitlement($after, (int)$group['pick'], $score, $xp);
        $paidscore = 0;
        $paidxp = 0;
        foreach ($group['slots'] as $slot) {
            $paid = self::paid($scenes[$slot] ?? null, $score, $xp);
            $paidscore += $paid['score'];
            $paidxp += $paid['xp'];
        }
        $pay = [
            'score' => max(0, $entitled['score'] - $paidscore),
            'xp' => max(0, $entitled['xp'] - $paidxp),
        ];

        $wassolved = ($before[$sceneslot] ?? 0.0) >= profile_service::SOLVED_FRACTION;
        $issolved = $after[$sceneslot] >= profile_service::SOLVED_FRACTION;
        $solvedbefore = 0;
        foreach ($before as $slot => $value) {
            if ($value >= profile_service::SOLVED_FRACTION) {
                $solvedbefore++;
            }
        }
        $own = self::paid($scenes[$sceneslot] ?? null, $score, $xp);
        return [
            'score' => $pay['score'],
            'xp' => $pay['xp'],
            'solved' => $issolved,
            'firstsolve' => $issolved && !$wassolved && $solvedbefore < (int)$group['pick'],
            'paid' => ['score' => $own['score'] + $pay['score'], 'xp' => $own['xp'] + $pay['xp']],
        ];
    }

    /**
     * How many of a node's variants count as solved and as tracked, for summaries and the HUD.
     *
     * @param array $scenes The activity's scenes (current slot => entry).
     * @param array $group The node.
     * @return array solved, partial, tracked - each at most `pick`.
     */
    public static function node_counts(array $scenes, array $group): array {
        $pick = (int)$group['pick'];
        $solved = 0;
        $partial = 0;
        $tracked = 0;
        foreach ($group['slots'] as $slot) {
            if (!array_key_exists($slot, $scenes)) {
                continue;
            }
            $tracked++;
            $entry = $scenes[$slot];
            $state = is_array($entry) ? (string)($entry['state'] ?? '') : (string)$entry;
            if (in_array($state, ['gradedright', 'complete'], true)) {
                $solved++;
            } else if ($state === 'gradedpartial') {
                $partial++;
            }
        }
        $solved = min($solved, $pick);
        return [
            'solved' => $solved,
            'partial' => min($partial, max(0, $pick - $solved)),
            'tracked' => min($tracked, $pick),
        ];
    }

    /**
     * The node's rewards, from its card.
     *
     * @param array|null $nodecard The node's direction card.
     * @return int[] [score, xp]
     */
    private static function node_rewards(?array $nodecard): array {
        return [
            max(0, (int)($nodecard['rewards']['score'] ?? profile_service::DEFAULT_SCORE)),
            max(0, (int)($nodecard['rewards']['xp'] ?? profile_service::DEFAULT_XP)),
        ];
    }

    /**
     * The best mark recorded for each member.
     *
     * @param array $scenes Current slot => entry.
     * @param int[] $slots The node's members.
     * @return array Slot => fraction.
     */
    private static function fractions(array $scenes, array $slots): array {
        $result = [];
        foreach ($slots as $slot) {
            $entry = $scenes[$slot] ?? null;
            $result[$slot] = is_array($entry) ? (float)($entry['fraction'] ?? 0.0) : 0.0;
        }
        return $result;
    }

    /**
     * What one position is worth at a given mark.
     *
     * @param float $fraction The mark.
     * @param int $score The node's score.
     * @param int $xp The node's XP.
     * @return int[] ['score' => int, 'xp' => int]
     */
    private static function worth(float $fraction, int $score, int $xp): array {
        if ($fraction >= profile_service::SOLVED_FRACTION) {
            return ['score' => $score, 'xp' => $xp];
        }
        if ($fraction > 0.0) {
            return [
                'score' => (int)floor($score * profile_service::PARTIAL_FACTOR),
                'xp' => (int)floor($xp * profile_service::PARTIAL_FACTOR),
            ];
        }
        return ['score' => 0, 'xp' => 0];
    }

    /**
     * The node's entitlement: the worth of its `pick` best variants.
     *
     * @param array $fractions Slot => best mark.
     * @param int $pick The node's positions.
     * @param int $score The node's score.
     * @param int $xp The node's XP.
     * @return int[] ['score' => int, 'xp' => int]
     */
    private static function entitlement(array $fractions, int $pick, int $score, int $xp): array {
        $values = array_values($fractions);
        rsort($values);
        $result = ['score' => 0, 'xp' => 0];
        foreach (array_slice($values, 0, max(1, $pick)) as $fraction) {
            $worth = self::worth((float)$fraction, $score, $xp);
            $result['score'] += $worth['score'];
            $result['xp'] += $worth['xp'];
        }
        return $result;
    }

    /**
     * What a variant has been paid.
     *
     * Entries written before the node contract recorded "paid" were paid by the per-scene rule:
     * the worth of their best mark. That is what they are taken to hold.
     *
     * @param mixed $entry The variant's scene entry, or null.
     * @param int $score The node's score.
     * @param int $xp The node's XP.
     * @return int[] ['score' => int, 'xp' => int]
     */
    private static function paid($entry, int $score, int $xp): array {
        if (!is_array($entry)) {
            return ['score' => 0, 'xp' => 0];
        }
        if (isset($entry['paid']) && is_array($entry['paid'])) {
            return ['score' => max(0, (int)($entry['paid']['score'] ?? 0)), 'xp' => max(0, (int)($entry['paid']['xp'] ?? 0))];
        }
        return self::worth((float)($entry['fraction'] ?? 0.0), $score, $xp);
    }
}
