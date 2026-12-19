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
 * Resolves which questions of a shared quiz page a player actually gets.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_stackmathgame\local\service;

/**
 * The three ways several questions on one quiz page can relate to each other.
 *
 * Resolution happens here and only here, on the server. The client is told which slot is active;
 * it never works it out. That is not tidiness: a client that decides which alternative counts can
 * be told to decide differently, and answering a question the player was never given is exactly
 * the kind of thing a scoring system must not permit.
 *
 * Each STACK question stays its own question-engine slot throughout. Nothing here bypasses the
 * engine or invents a second attempt model - a hidden alternative is a slot the game declines to
 * present, not a slot that does not exist.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class page_group_resolver {
    /** @var string[] Conflicts that cannot be played as stored: they stop the game (issue #9). */
    public const BLOCKING = ['qtype', 'target', 'level'];

    /** @var string[] The question types a group (alternatives, quest) may hold: STACK (issue #9). */
    public const GROUP_QTYPES = ['stack'];

    /**
     * @var string[] PHPUnit and the race harness only: further types accepted in groups. Their
     *     fixtures use shortanswer questions in place of STACK, whose answers need the CAS; the
     *     group logic under test does not depend on the type. Empty in production.
     */
    public static array $testgroupqtypes = [];

    /**
     * Resolve one quiz page into the slots the player may answer, in play order.
     *
     * @param int $cmid The course-module ID.
     * @param int $page The zero-based attempt page.
     * @param int $attemptid The attempt, used to keep a random pick stable.
     * @param array $solved Slot numbers already solved, as slot => true.
     * @return array {
     *     mode: string, the group mode in force;
     *     slots: int[], the slots of the page in quiz order;
     *     playable: int[], the slots this player may answer;
     *     active: int, the slot to present now, or 0 when the group is finished;
     *     total: int, how many stages the player must complete;
     *     done: int, how many they have completed.
     * }
     */
    public static function resolve(int $cmid, int $page, int $attemptid, array $solved = []): array {
        $slots = self::slots_on_page($cmid, $page);
        $empty = [
            'mode' => slot_config_schema::GROUP_MODE_SCENES,
            'slots' => $slots,
            'playable' => $slots,
            'active' => (int)(reset($slots) ?: 0),
            'total' => count($slots),
            'done' => 0,
        ];
        if (count($slots) < 2) {
            // A page with one question is the ordinary case and needs no group at all. Returning
            // early keeps that path exactly as it was before groups existed.
            $first = (int)(reset($slots) ?: 0);
            $empty['done'] = ($first && !empty($solved[$first])) ? 1 : 0;
            $empty['active'] = ($empty['done'] === 0) ? $first : 0;
            return $empty;
        }

        // The group is a property of the page, so it is read from the page's first slot. Reading
        // it from every member would let the members disagree about what they collectively are.
        $config = flow_service::get_slot_config($cmid, (int)reset($slots)) ?? slot_config_schema::defaults();
        $group = (array)($config['group'] ?? []);
        $mode = (string)($group['mode'] ?? slot_config_schema::GROUP_MODE_SCENES);

        if ($mode === slot_config_schema::GROUP_MODE_ALTERNATIVES) {
            return self::resolve_alternatives($slots, $group, $attemptid, $solved);
        }
        if ($mode === slot_config_schema::GROUP_MODE_QUEST) {
            return self::resolve_quest($slots, $solved);
        }

        $done = count(array_filter($slots, static fn(int $s): bool => !empty($solved[$s])));
        $unsolved = array_values(array_filter($slots, static fn(int $s): bool => empty($solved[$s])));
        $empty['done'] = $done;
        $empty['active'] = (int)($unsolved[0] ?? 0);
        return $empty;
    }

    /**
     * Report whether a player may answer a given slot right now.
     *
     * The security half of this feature. Without it, a hidden alternative could be answered by
     * posting its slot number directly - the question engine would happily accept it, because as
     * far as the engine is concerned every slot of the attempt is legitimate.
     *
     * @param int $cmid The course-module ID.
     * @param int $page The zero-based attempt page.
     * @param int $slot The slot the player is trying to answer.
     * @param int $attemptid The attempt.
     * @param array $solved Slot numbers already solved, as slot => true.
     * @return bool True when the slot is one this player was given.
     */
    public static function is_slot_playable(
        int $cmid,
        int $page,
        int $slot,
        int $attemptid,
        array $solved = []
    ): bool {
        $resolved = self::resolve($cmid, $page, $attemptid, $solved);
        return in_array($slot, $resolved['playable'], true);
    }

    /**
     * Decide which question of a page the runtime presents.
     *
     * The server's answer to "which slot now", used at first render, on reload and after a stage
     * change alike: the runtime follows the group resolution, not simply the first question of the
     * page. A slot asked for explicitly - the navigation puts it in the
     * URL - is honoured only when the player may play it; anything else falls back to the slot
     * the resolution makes active, and on a finished group to the last slot the player played.
     *
     * @param int $cmid The course-module ID.
     * @param int $page The zero-based attempt page.
     * @param int $attemptid The attempt.
     * @param array $solved Slot numbers already solved, as slot => true.
     * @param int $requested The slot asked for, 0 for none.
     * @return int The slot to present, 0 when the page has none.
     */
    public static function presented_slot(
        int $cmid,
        int $page,
        int $attemptid,
        array $solved = [],
        int $requested = 0
    ): int {
        $resolved = self::resolve($cmid, $page, $attemptid, $solved);
        if ($requested > 0 && in_array($requested, $resolved['playable'], true)) {
            return $requested;
        }
        if ((int)$resolved['active'] > 0) {
            return (int)$resolved['active'];
        }
        $playable = $resolved['playable'];
        if ($playable) {
            return (int)end($playable);
        }
        return (int)(reset($resolved['slots']) ?: 0);
    }

    /**
     * Choose the alternatives for this attempt.
     *
     * The choice has to be stable: a reload that produced a different question would lose the
     * work already done on the first one, and would also let a player reshuffle until they liked
     * the question. Seeding from the attempt and the page gives the same answer every time
     * without storing anything.
     *
     * @param int[] $slots The page's slots in quiz order.
     * @param array $group The group configuration.
     * @param int $attemptid The attempt.
     * @param array $solved Slot numbers already solved.
     * @return array The resolution.
     */
    private static function resolve_alternatives(
        array $slots,
        array $group,
        int $attemptid,
        array $solved
    ): array {
        $pick = max(1, min(count($slots), (int)($group['pick'] ?? 1)));
        $strategy = (string)($group['strategy'] ?? slot_config_schema::PICK_RANDOM);

        $ordered = $slots;
        if ($strategy === slot_config_schema::PICK_RANDOM) {
            // Ordered by a hash of attempt and slot rather than by a seeded shuffle: the result
            // is stable across reloads, differs between players, and needs no random generator -
            // Random\Randomizer would tie this to PHP 8.2, and shuffle() with a global seed
            // would disturb whatever else in the request relies on it.
            //
            // Stability is the point. A reload that produced a different question would discard
            // the work already done on the first, and would let a player reshuffle until they
            // liked what they got. Which alternative you receive is not a secret, so a hash is
            // ample.
            usort($ordered, static function (int $a, int $b) use ($attemptid): int {
                return strcmp(
                    md5($attemptid . ':' . $a),
                    md5($attemptid . ':' . $b)
                );
            });
        }

        $playable = array_slice($ordered, 0, $pick);
        sort($playable);
        $unsolved = array_values(array_filter($playable, static fn(int $s): bool => empty($solved[$s])));

        return [
            'mode' => slot_config_schema::GROUP_MODE_ALTERNATIVES,
            'slots' => $slots,
            'playable' => $playable,
            'active' => (int)($unsolved[0] ?? 0),
            'total' => count($playable),
            'done' => count($playable) - count($unsolved),
        ];
    }

    /**
     * The alternatives group a slot belongs to, as one game node (issue #9).
     *
     * An alternatives page is ONE node of the level: a player is given `pick` of its questions,
     * chosen per attempt. A retry draws others, so the group's identity is the page, not the
     * slot - otherwise each new attempt would open fresh, rewardable slots of the same node.
     *
     * @param int $cmid The quiz course-module ID.
     * @param int $slot A slot in the quiz's current layout.
     * The node's identity is the set of its members' questions ("identity": sorted question bank
     * entries, a slot number for a member without one). It names the node's lock; a regrouped page
     * is another node. What a node has paid is recorded with its members (group_policy), so a
     * regrouped page neither inherits nor repeats a reward.
     *
     * @return array|null ['slots' => int[], 'pick' => int, 'page' => int, 'identity' => string[]], or
     *     null when the slot is not part of an alternatives group.
     */
    public static function alternatives_group(int $cmid, int $slot): ?array {
        foreach (flow_service::get_structure($cmid) as $level) {
            foreach ($level['pages'] as $page => $slots) {
                if (!in_array($slot, array_map('intval', $slots), true)) {
                    continue;
                }
                $slots = self::slots_on_page($cmid, (int)$page);
                if (count($slots) < 2) {
                    return null;
                }
                $config = flow_service::get_slot_config($cmid, (int)reset($slots)) ?? slot_config_schema::defaults();
                $group = (array)($config['group'] ?? []);
                if ((string)($group['mode'] ?? '') !== slot_config_schema::GROUP_MODE_ALTERNATIVES) {
                    return null;
                }
                $entries = question_map_service::entries_by_slot($cmid);
                $identity = array_map(
                    static fn(int $s): string => !empty($entries[$s]) ? 'q' . (int)$entries[$s] : 's' . $s,
                    array_map('intval', $slots)
                );
                sort($identity);
                return [
                    'slots' => array_map('intval', $slots),
                    'pick' => max(1, min(count($slots), (int)($group['pick'] ?? 1))),
                    'page' => (int)$page,
                    'identity' => $identity,
                ];
            }
        }
        return null;
    }

    /**
     * What the page groups of an activity are, for the editor (issue #9).
     *
     * @param int $cmid The quiz course-module ID.
     * @return array Slot => ['mode' => string, 'position' => int (1-based in the page), 'size' => int,
     *     'pick' => int], for slots on pages with more than one question.
     */
    public static function group_labels(int $cmid): array {
        $labels = [];
        foreach (flow_service::get_structure($cmid) as $level) {
            foreach ($level['pages'] as $slots) {
                $slots = array_map('intval', $slots);
                sort($slots);
                if (count($slots) < 2) {
                    continue;
                }
                $config = flow_service::get_slot_config($cmid, $slots[0]) ?? slot_config_schema::defaults();
                $group = (array)($config['group'] ?? []);
                $mode = (string)($group['mode'] ?? slot_config_schema::GROUP_MODE_SCENES);
                foreach ($slots as $index => $slot) {
                    $labels[$slot] = [
                        'mode' => $mode,
                        'position' => $index + 1,
                        'size' => count($slots),
                        'pick' => max(1, min(count($slots), (int)($group['pick'] ?? 1))),
                    ];
                }
            }
        }
        return $labels;
    }

    /**
     * Group settings that cannot work as stored (issue #9: validation and rebuild conflicts).
     *
     * Reading a card normalises it: an unknown group mode is read as "scenes", a pick larger than
     * the page as the page, a group setting on a page's later question is ignored. That keeps the
     * game running, but it must not make the author's setting disappear unnoticed - so what the
     * normalisation would hide is reported here, for the flow page and the prerequisite panel:
     *
     * - mode: the stored group mode is unknown;
     * - single: an alternatives or quest group on a page with one question;
     * - ignored: a later question of a page carries a group setting of its own (after a regroup,
     *   say) - only the first question's card decides;
     * - pick: an alternatives pick larger than the page;
     * - qtype: a group member that is not a STACK question;
     * - target: a branch target that is a variant of an alternatives node other than its first
     *   question - the variant may not be the one a player gets;
     * - level: a group whose questions belong to different levels.
     *
     * qtype, target and level cannot be played as stored (BLOCKING): a group whose member is no
     * STACK question, a branch to a variant the player may not get, a node split across levels.
     * They are not normalised into something playable - that would be a silent rebuild - but stop
     * the game for the activity (prerequisite_checker reports them as errors, so the attempt page
     * stays the plain quiz and the game's web services refuse), and a card that would create one is
     * not saved (flow_service::save_slot_config()). The others are read in one defined way and
     * stay warnings.
     *
     * @param int $cmid The quiz course-module ID.
     * @param array $override Slot => card, to check cards as they would be after a save.
     * @return array[] Each: code, slot, a (the message's parameters), message, blocking, and for the
     *     blocking ones owner (the slot whose card makes the conflict: the group's first, the branch's).
     */
    public static function conflicts(int $cmid, array $override = []): array {
        $conflicts = [];
        $view = question_map_service::view($cmid);
        $slotinfo = flow_service::get_slots($cmid);
        foreach ($override as $slot => $card) {
            if (isset($slotinfo[$slot])) {
                $slotinfo[$slot]['config'] = $card;
            }
        }
        $raw = static function (int $slot) use ($view, $override): array {
            if (isset($override[$slot])) {
                return (array)($override[$slot]['group'] ?? []);
            }
            $json = isset($view[$slot]) ? (string)($view[$slot]->configjson ?? '') : '';
            $decoded = $json !== '' ? json_decode($json, true) : null;
            return is_array($decoded) ? (array)($decoded['group'] ?? []) : [];
        };
        $levelof = [];
        $pages = [];
        foreach (flow_service::get_structure($cmid) as $index => $level) {
            foreach ($level['pages'] as $page => $slots) {
                foreach ($slots as $slot) {
                    $levelof[(int)$slot] = $index;
                    $pages[(int)$page][] = (int)$slot;
                }
            }
        }
        $variants = [];
        foreach ($pages as $slots) {
            sort($slots);
            $first = $slots[0];
            $group = $raw($first);
            $mode = (string)($group['mode'] ?? slot_config_schema::GROUP_MODE_SCENES);
            if (!in_array($mode, slot_config_schema::GROUP_MODES, true)) {
                $conflicts[] = ['code' => 'mode', 'slot' => $first, 'a' => (object)['slot' => $first, 'mode' => s($mode)]];
                $mode = slot_config_schema::GROUP_MODE_SCENES;
            }
            $grouped = $mode !== slot_config_schema::GROUP_MODE_SCENES;
            if ($grouped && count($slots) < 2) {
                $conflicts[] = ['code' => 'single', 'slot' => $first, 'a' => (object)['slot' => $first]];
            }
            foreach (array_slice($slots, 1) as $member) {
                $own = (string)($raw($member)['mode'] ?? slot_config_schema::GROUP_MODE_SCENES);
                if ($own !== slot_config_schema::GROUP_MODE_SCENES && $own !== $mode) {
                    $conflicts[] = ['code' => 'ignored', 'slot' => $member, 'a' => (object)['slot' => $member]];
                }
            }
            if (count($slots) < 2 || !$grouped) {
                continue;
            }
            if ($mode === slot_config_schema::GROUP_MODE_ALTERNATIVES && (int)($group['pick'] ?? 1) > count($slots)) {
                $conflicts[] = ['code' => 'pick', 'slot' => $first, 'a' => (object)['slot' => $first,
                    'pick' => (int)$group['pick'], 'size' => count($slots)]];
            }
            $allowed = array_merge(self::GROUP_QTYPES, self::$testgroupqtypes);
            foreach ($slots as $member) {
                if (isset($slotinfo[$member]) && !in_array((string)$slotinfo[$member]['qtype'], $allowed, true)) {
                    $conflicts[] = ['code' => 'qtype', 'slot' => $member, 'owner' => $first, 'a' => (object)['slot' => $member]];
                }
            }
            if (count(array_unique(array_map(static fn($s) => $levelof[$s] ?? -1, $slots))) > 1) {
                $conflicts[] = ['code' => 'level', 'slot' => $first, 'owner' => $first,
                    'a' => (object)['slot' => $first, 'slots' => implode(', ', $slots)]];
            }
            if ($mode === slot_config_schema::GROUP_MODE_ALTERNATIVES) {
                foreach (array_slice($slots, 1) as $member) {
                    $variants[$member] = $first;
                }
            }
        }
        foreach ($slotinfo as $slot => $info) {
            foreach ((array)($info['config']['branching'] ?? []) as $rule) {
                $target = (int)($rule['target'] ?? 0);
                if (($rule['mode'] ?? '') === slot_config_schema::BRANCH_MODE_SLOT && isset($variants[$target])) {
                    $conflicts[] = ['code' => 'target', 'slot' => (int)$slot, 'owner' => (int)$slot,
                        'a' => (object)['slot' => (int)$slot, 'target' => $target, 'node' => $variants[$target]]];
                }
            }
        }
        $unique = [];
        foreach ($conflicts as $conflict) {
            $conflict['blocking'] = in_array($conflict['code'], self::BLOCKING, true);
            $conflict['message'] = get_string('group_conflict_' . $conflict['code'], 'local_stackmathgame', $conflict['a']);
            $unique[$conflict['code'] . ':' . $conflict['slot'] . ':' . $conflict['message']] = $conflict;
        }
        return array_values($unique);
    }

    /**
     * Every alternatives node of an activity.
     *
     * @param int $cmid The quiz course-module ID.
     * @return array[] The nodes, as alternatives_group() returns them.
     */
    public static function alternatives_groups(int $cmid): array {
        // One pass over the structure: a node per alternatives page, without resolving each page
        // through alternatives_group(), which reads the structure again (issue #27: the summary in
        // every submit response must not cost queries per page).
        $nodes = [];
        $entries = null;
        foreach (flow_service::get_structure($cmid) as $level) {
            foreach ($level['pages'] as $page => $slots) {
                $slots = array_values(array_unique(array_map('intval', $slots)));
                sort($slots);
                if (count($slots) < 2) {
                    continue;
                }
                $config = flow_service::get_slot_config($cmid, $slots[0]) ?? slot_config_schema::defaults();
                $group = (array)($config['group'] ?? []);
                if ((string)($group['mode'] ?? '') !== slot_config_schema::GROUP_MODE_ALTERNATIVES) {
                    continue;
                }
                $entries = $entries ?? question_map_service::entries_by_slot($cmid);
                $identity = array_map(
                    static fn(int $s): string => !empty($entries[$s]) ? 'q' . (int)$entries[$s] : 's' . $s,
                    $slots
                );
                sort($identity);
                $nodes[] = [
                    'slots' => $slots,
                    'pick' => max(1, min(count($slots), (int)($group['pick'] ?? 1))),
                    'page' => (int)$page,
                    'identity' => $identity,
                ];
            }
        }
        return $nodes;
    }

    /**
     * Resolve a staged quest: every stage in order, the first unsolved one is active.
     *
     * Playable are the stages already solved - a player who has solved stage two can still look
     * back at stage one - and the active stage. Stages after it are not: otherwise a stage two
     * steps ahead could be answered, and rewarded, by posting its slot number, which would skip
     * the quest's order entirely.
     *
     * @param int[] $slots The page's slots in quiz order.
     * @param array $solved Slot numbers already solved.
     * @return array The resolution.
     */
    private static function resolve_quest(array $slots, array $solved): array {
        $unsolved = array_values(array_filter($slots, static fn(int $s): bool => empty($solved[$s])));
        $active = (int)($unsolved[0] ?? 0);
        $playable = array_values(array_filter(
            $slots,
            static fn(int $s): bool => !empty($solved[$s]) || $s === $active
        ));

        return [
            'mode' => slot_config_schema::GROUP_MODE_QUEST,
            'slots' => $slots,
            'playable' => $playable,
            'active' => (int)($unsolved[0] ?? 0),
            'total' => count($slots),
            'done' => count($slots) - count($unsolved),
        ];
    }

    /**
     * Return the slot numbers on one attempt page, in quiz order.
     *
     * @param int $cmid The course-module ID.
     * @param int $page The zero-based attempt page.
     * @return int[] The slot numbers.
     */
    private static function slots_on_page(int $cmid, int $page): array {
        $found = [];
        foreach (flow_service::get_structure($cmid) as $level) {
            foreach ($level['pages'] as $pagenumber => $slots) {
                if ((int)$pagenumber === $page) {
                    $found = array_merge($found, $slots);
                }
            }
        }
        sort($found);
        return array_values(array_unique($found));
    }
}
