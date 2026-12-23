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
 * Label-bound profile state management.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_stackmathgame\local\service;

use local_stackmathgame\game\quiz_configurator;
use local_stackmathgame\game\theme_manager;

/**
 * Handles label-bound profile state and progress tracking.
 *
 * apply_progress() is the only writer of a profile row. It takes a profile-wide lock and runs
 * its read-modify-write inside a delegated transaction, so parallel writes - two scenes, two
 * quizzes of one label, two tabs - never drop each other's changes (issue #22). Scenes are kept
 * per activity: see node_slots().
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class profile_service {
    /** Reward granted when a slot has no configured score. */
    const DEFAULT_SCORE = 10;

    /** Reward granted when a slot has no configured XP. */
    const DEFAULT_XP = 5;

    /**
     * Mark at or above which a scene counts as solved.
     *
     * Deliberately below 1.0. Under adaptivemultipart - which the STACK Math Game behaviour
     * extends - STACK requires a validation step before it grades, and that step carries the
     * question's penalty. A student who answers correctly first time therefore scores below the
     * full mark, and a threshold of 1.0 would refuse to open the next scene for a correct answer.
     *
     * The product decision is that a penalised but correct answer advances: the mathematics was
     * right, and the penalty already expresses itself in the score. That is achieved by feeding
     * this comparison the *unpenalised* mark - see submit_answer::raw_fraction() - rather than
     * by lowering the threshold, which would also let a genuinely partial answer through.
     */
    const SOLVED_FRACTION = 1.0;

    /** Share of the full reward paid for partial credit. */
    const PARTIAL_FACTOR = 0.5;

    /** @var string Key in progressjson under which each activity keeps its scenes (issue #22). */
    const ACTIVITIES = 'activities';

    /** @var string Key inside an activity's entry for its scenes, by slot number. */
    const SLOTS = 'slots';

    /** @var int Seconds a write waits for another write to the same profile. */
    const LOCK_TIMEOUT = 10;

    /**
     * Calculate the level number for a given XP total.
     *
     * @param int $xp Total XP.
     * @return int Level number (minimum 1).
     */
    public static function calculate_level_from_xp(int $xp): int {
        return max(1, (int)floor($xp / 100) + 1);
    }

    /**
     * Decode a nullable JSON string field to an array.
     *
     * @param string|null $value The JSON string or null.
     * @return array The decoded array, or empty array on failure.
     */
    public static function decode_json_field(?string $value): array {
        return json_decode((string)$value, true) ?: [];
    }

    /**
     * The progress entries of one activity's scenes, keyed by slot number (issue #22).
     *
     * A profile belongs to a label, and a label is shared by every quiz that uses it. Keyed by the
     * bare slot number, slot 3 of one quiz and slot 3 of another would be one entry: solving it in
     * the first would count as solved in the second - opening a quest stage or an alternative not
     * earned there, and refusing the reward the second quiz should pay. So each activity keeps its
     * own entries under progress[ACTIVITIES][<cmid>][SLOTS]; slot numbers mean something only
     * inside one quiz.
     *
     * @param array $progress The decoded progressjson.
     * @param int $cmid The activity's course-module ID.
     * @return array Slot number => entry.
     */
    public static function node_slots(array $progress, int $cmid): array {
        $activity = $progress[self::ACTIVITIES][(string)$cmid] ?? ($progress[self::ACTIVITIES][$cmid] ?? []);
        return is_array($activity) ? (array)($activity[self::SLOTS] ?? []) : [];
    }

    /**
     * The scenes of one activity, laid out on the quiz as it is now (issue #22).
     *
     * A scene's identity is the question it was earned for - the question bank entry ("qbe")
     * stored with it - not the slot number it happened to be stored under. The slot only says
     * where that question sits today:
     *
     * - a reordered question keeps its progress: its entry is found by qbe and reported at the
     *   slot the question occupies now;
     * - a replaced question starts afresh: the slot's stored entry belongs to another qbe;
     * - a removed question or slot drops out: no slot of the current quiz claims its entry, so it
     *   no longer counts for solves, rewards, quest stages, the HUD or the summary;
     * - a question used twice in one quiz is told apart by slot: then only the entry stored at
     *   that very slot counts;
     * - a slot without a fixed question (a random slot) is identified by its slot number, for a
     *   question its pool can draw: a question that was fixed there and solved before the slot was
     *   made random is not inherited when the pool does not hold it - current_scene_slot() refuses
     *   its submit as well, so solve and submit agree (issue #22). Any draw of the pool counts: a
     *   random slot is solved once, whichever of its questions the player had;
     * - a new version of a question is the same question bank entry, so the same scene;
     * - an entry without qbe (written before qbe was recorded) is attributed to nobody: from the
     *   slot alone it cannot be told which question was solved there. The 2026121600 upgrade step
     *   gives such entries their question where the player's own attempts prove it, and keeps the
     *   others apart as "unattributed" (issue #22, AK04).
     *
     * @param array $progress The decoded progressjson.
     * @param int $cmid The activity's course-module ID.
     * @return array Current slot => entry.
     */
    public static function scene_slots(array $progress, int $cmid): array {
        $stored = self::node_slots($progress, $cmid);
        $scenes = [];
        foreach (self::scene_keys($progress, $cmid) as $slot => $key) {
            $scenes[$slot] = $stored[$key] ?? ($stored[(int)$key] ?? null);
        }
        return $scenes;
    }

    /**
     * Where each scene of an activity is stored: current slot => storage key (issue #22).
     *
     * The single resolver behind scene_slots() and scene_entry_key(), so that what is read for a
     * scene and what a writer updates for it are always the same entry. The rules are those of
     * scene_slots(). Two of them are strict on purpose:
     *
     * - a random slot counts its entry only for a question its pool can draw (issue #22): a
     *   question that was fixed there, solved, and is no longer in the pool after the slot was
     *   made random, is not inherited by the slot - current_scene_slot() refuses its submit too;
     * - an entry that is not an array (a bare state from very old data) or has no qbe belongs to
     *   nobody, at a fixed slot as at a random one;
     * - every entry has at most one owner: a scene holding its entry in place keeps it, a moved
     *   question only takes an entry no scene owns in place (random slot and fixed slot of the
     *   same question, issue #22 re-audit 21.12.2026).
     *
     * @param array $progress The decoded progressjson.
     * @param int $cmid The activity's course-module ID.
     * @return array Current slot (int) => storage key (string); scenes without an entry are absent.
     */
    public static function scene_keys(array $progress, int $cmid): array {
        $stored = self::node_slots($progress, $cmid);
        if (!$stored) {
            return [];
        }
        $current = question_map_service::entries_by_slot($cmid);
        $layout = question_map_service::slot_numbers($cmid);
        $uses = array_count_values($current);
        // Where each question's entry is stored. Several keys can carry the same qbe after a
        // reorder: the one stored at the question's current slot is the newest and wins.
        $byqbe = [];
        foreach ($stored as $key => $entry) {
            if (is_array($entry) && !empty($entry['qbe'])) {
                $byqbe[(int)$entry['qbe']][] = (string)$key;
            }
        }
        // One entry, one owner (issue #22): first every scene that holds its own entry where it
        // is - a fixed slot whose entry is of its question, a random slot whose entry is a draw
        // of its pool - then the moved questions, each to an entry nobody owns yet. A random slot
        // and a fixed slot of the same question never share one stored success, whichever comes
        // first in the quiz.
        $keys = [];
        $owned = [];
        foreach ($layout as $slot) {
            $qbe = $current[$slot] ?? 0;
            $here = $stored[(string)$slot] ?? ($stored[$slot] ?? null);
            if (!is_array($here) || empty($here['qbe'])) {
                continue;
            }
            $inplace = $qbe
                ? (int)$here['qbe'] === $qbe
                : question_map_service::random_slot_draws($cmid, $slot, (int)$here['qbe']);
            if ($inplace) {
                $keys[$slot] = (string)$slot;
                $owned[(string)$slot] = true;
            }
        }
        foreach ($layout as $slot) {
            $qbe = $current[$slot] ?? 0;
            if (isset($keys[$slot]) || !$qbe || ($uses[$qbe] ?? 0) !== 1) {
                continue;
            }
            // The question moved: its progress follows it, from an entry no scene owns in place.
            foreach ($byqbe[$qbe] ?? [] as $key) {
                if (!isset($owned[$key])) {
                    $keys[$slot] = $key;
                    $owned[$key] = true;
                    break;
                }
            }
        }
        ksort($keys);
        return $keys;
    }

    /**
     * The writes that put every scene's entry of an activity under its own current slot (issue #22).
     *
     * Computed in one go from one unchanged snapshot, so that a reorder that is a permutation -
     * A from key 1 to slot 3, B from key 2 to slot 1, C from key 3 to slot 2 - is moved as a
     * whole: every key that is the target of a scene gets that scene's entry, every key a scene
     * left and no scene arrives at is removed, and nothing else is touched. Moving the owners one
     * at a time instead wrote A over C before C had moved (re-audit 22.12.2026): C's solve, grant
     * ledger and companion number were gone.
     *
     * The owners are those of scene_keys(), so this never moves an entry that the readers do not
     * already attribute to that scene. An entry that belongs to nobody (a question that is gone, a
     * draw the pool no longer holds) and that a scene arrives at is kept as 'replaced' on the
     * arriving entry, for tracing - as a submit always did for its own slot.
     *
     * @param array $progress The decoded progressjson, as read under the profile's lock.
     * @param int $cmid The activity's course-module ID.
     * @return array Storage key (string) => entry to write, or null to remove the key.
     */
    public static function scene_layout_plan(array $progress, int $cmid): array {
        $stored = self::node_slots($progress, $cmid);
        $owners = self::scene_keys($progress, $cmid);
        $ownedkeys = array_flip(array_values($owners));
        $writes = [];
        foreach ($owners as $slot => $key) {
            $target = (string)$slot;
            if ($key === $target) {
                continue;
            }
            $entry = $stored[$key];
            $old = $stored[$target] ?? null;
            if ($old !== null && !isset($ownedkeys[$target])) {
                $entry['replaced'] = self::replaced_trace($old);
            }
            $writes[$target] = $entry;
        }
        foreach ($owners as $slot => $key) {
            if ($key !== (string)$slot && !isset($writes[$key]) && !isset($owners[(int)$key])) {
                $writes[$key] = null;
            }
        }
        return $writes;
    }

    /**
     * What an entry that nobody owns was, kept on the entry that takes its key (issue #22).
     *
     * @param mixed $old The stored entry, or a bare state from very old data.
     * @return array qbe, solved, fraction and state of the old entry.
     */
    public static function replaced_trace($old): array {
        return [
            'qbe' => is_array($old) ? (int)($old['qbe'] ?? 0) : 0,
            'solved' => (int)(is_array($old) && !empty($old['solved'])),
            'fraction' => is_array($old) ? (float)($old['fraction'] ?? 0.0) : 0.0,
            'state' => is_array($old) ? (string)($old['state'] ?? '') : (string)$old,
        ];
    }

    /**
     * The key an existing scene's entry is stored under, or null when the scene has none (issue #22).
     *
     * Usually the scene's current slot; after a reorder, until the scene is next written, the slot
     * the question had before. Writers that update one field of an existing entry - the grant
     * ledger, an owed grant - must write there and only there: the current slot may hold another
     * question's entry, or nothing at all. Writing to it anyway created a phantom entry without
     * question or solve, while the scene's own entry stayed owed (issue #24).
     *
     * @param array $progress The decoded progressjson.
     * @param int $cmid The activity's course-module ID.
     * @param int $slot The scene's current slot.
     * @param int $qbe The scene's question bank entry; 0 accepts whatever the scene holds.
     * @return string|null The storage key, or null when no entry of this question exists.
     */
    public static function scene_entry_key(array $progress, int $cmid, int $slot, int $qbe): ?string {
        $key = self::scene_keys($progress, $cmid)[$slot] ?? null;
        if ($key === null) {
            return null;
        }
        $entry = self::node_slots($progress, $cmid)[$key] ?? null;
        if (!is_array($entry) || ($qbe && (int)($entry['qbe'] ?? 0) !== $qbe)) {
            return null;
        }
        return $key;
    }

    /**
     * The current slot of the question an attempt answered in one of its slots (issue #22).
     *
     * An attempt keeps the layout it was started with. Submitted after the teacher reordered,
     * replaced or removed questions, its slot number may point at another question today, so
     * the game identity is taken from the question the attempt actually holds.
     *
     * @param int $cmid The activity's course-module ID.
     * @param int $attemptslot The slot in the attempt's own layout.
     * @param int $qbe The question bank entry the attempt holds in that slot, 0 when unknown.
     * @return int|null The slot that question occupies now, or null when the quiz no longer has it.
     */
    public static function current_scene_slot(int $cmid, int $attemptslot, int $qbe): ?int {
        $current = question_map_service::entries_by_slot($cmid);
        $layout = question_map_service::slot_numbers($cmid);
        if (!$qbe) {
            return in_array($attemptslot, $layout, true) ? $attemptslot : null;
        }
        if (($current[$attemptslot] ?? 0) === $qbe) {
            return $attemptslot;
        }
        if (!isset($current[$attemptslot]) && in_array($attemptslot, $layout, true)) {
            // A random slot today. The attempt's question counts for it only if the slot can have
            // drawn it: a question that was fixed here before the slot was made random, and is not
            // in its pool, is no draw of this slot (issue #22).
            return question_map_service::random_slot_draws($cmid, $attemptslot, $qbe) ? $attemptslot : null;
        }
        $found = array_keys($current, $qbe, true);
        return count($found) === 1 ? (int)$found[0] : null;
    }

    /**
     * A progress patch that writes one scene's entry, for apply_progress().
     *
     * The entry is for the question the slot holds now: unless the caller names another, the
     * question bank entry of that question is stored with it, as every scene entry carries its
     * question (issue #22).
     *
     * @param int $cmid The activity's course-module ID.
     * @param int $slot The slot number.
     * @param array $entry The entry.
     * @return array The patch.
     */
    public static function node_patch(int $cmid, int $slot, array $entry): array {
        if (!array_key_exists('qbe', $entry)) {
            $qbe = (int)(question_map_service::entries_by_slot($cmid)[$slot] ?? 0);
            if ($qbe) {
                $entry['qbe'] = $qbe;
            }
        }
        return [self::ACTIVITIES => [(string)$cmid => [self::SLOTS => [(string)$slot => $entry]]]];
    }

    /**
     * One scene's stored entry.
     *
     * @param \stdClass $profile The profile record.
     * @param int $cmid The activity's course-module ID.
     * @param int $slot The slot number.
     * @return array|string|null The entry (an array; a bare state string in very old data), or null.
     */
    private static function node_entry(\stdClass $profile, int $cmid, int $slot) {
        $slots = self::scene_slots(self::decode_json_field($profile->progressjson ?? '{}'), $cmid);
        return $slots[(string)$slot] ?? ($slots[$slot] ?? null);
    }

    /**
     * What a scene's entry counts as: "solved", "partial" or "none" (issue #9).
     *
     * One policy for every reader - the summary, the HUD, the node counts, navigation and the
     * reward guards: a scene is solved once it reached full credit (the stored solve, or the best
     * mark at the solve threshold), and stays solved when a later answer is wrong; it is partial
     * while its best mark is above 0 without being solved. The last question state is not
     * consulted where a mark or a solve is stored: under adaptivemultipart "complete" says the
     * question was answered, not that it was right, and a later wrong answer changes the state but
     * not what was earned. Entries from before marks were stored (a bare state, or an array with
     * only a state) keep the meaning of their final state names: gradedright is solved,
     * gradedpartial is partial - "complete" is neither.
     *
     * @param array|string|null $entry The scene's stored entry.
     * @return string solved, partial or none.
     */
    public static function entry_status($entry): string {
        if (is_array($entry) && (array_key_exists('solved', $entry) || array_key_exists('fraction', $entry))) {
            $best = (float)($entry['fraction'] ?? 0.0);
            if (!empty($entry['solved']) || $best >= self::SOLVED_FRACTION) {
                return 'solved';
            }
            return $best > 0.0 ? 'partial' : 'none';
        }
        $state = is_array($entry) ? (string)($entry['state'] ?? '') : (string)$entry;
        if ($state === 'gradedright') {
            return 'solved';
        }
        return $state === 'gradedpartial' ? 'partial' : 'none';
    }

    /**
     * Return the state string for one scene of one activity.
     *
     * @param \stdClass $profile The profile record.
     * @param int       $slot    The slot number.
     * @param int       $cmid    The activity's course-module ID.
     * @return string The state string, or empty string if not tracked.
     */
    public static function get_slot_state(\stdClass $profile, int $slot, int $cmid): string {
        $entry = self::node_entry($profile, $cmid, $slot);
        if (is_array($entry)) {
            return (string)($entry['state'] ?? '');
        }
        return is_scalar($entry) ? (string)$entry : '';
    }

    /**
     * Return the scenes of one activity this profile has already solved, as slot => true.
     *
     * @param \stdClass $profile The profile record.
     * @param int $cmid The activity's course-module ID.
     * @return array Map of slot number to true.
     */
    public static function solved_slots(\stdClass $profile, int $cmid): array {
        $solved = [];
        foreach (self::scene_slots(self::decode_json_field($profile->progressjson ?? '{}'), $cmid) as $slot => $data) {
            if (self::entry_status($data) === 'solved') {
                $solved[(int)$slot] = true;
            }
        }
        return $solved;
    }

    /**
     * Report whether one scene of one activity has already been solved.
     *
     * @param \stdClass $profile The profile record.
     * @param int $slot The slot number.
     * @param int $cmid The activity's course-module ID.
     * @return bool True when the stored progress marks it solved.
     */
    public static function is_slot_solved(\stdClass $profile, int $slot, int $cmid): bool {
        return self::entry_status(self::node_entry($profile, $cmid, $slot)) === 'solved';
    }

    /**
     * Return the best mark already recorded for one scene of one activity.
     *
     * @param \stdClass $profile The profile record.
     * @param int $slot The slot number.
     * @param int $cmid The activity's course-module ID.
     * @return float|null The stored fraction, or null when none was recorded.
     */
    public static function get_slot_fraction(\stdClass $profile, int $slot, int $cmid): ?float {
        $entry = self::node_entry($profile, $cmid, $slot);
        if (is_array($entry) && array_key_exists('fraction', $entry) && $entry['fraction'] !== null) {
            return (float)$entry['fraction'];
        }
        return null;
    }

    /**
     * Calculate score/XP deltas for a state transition.
     *
     * @param string $previousstate Previous question state string.
     * @param string $newstate      New question state string.
     * @param array|null $slotconfig The slot's direction card, for its configured rewards.
     * @param float|null $fraction The mark achieved now, 0..1, or null when unavailable.
     * @param float|null $previousfraction The mark already achieved before this submission.
     * @return array Array with keys 'score', 'xp', 'solved'.
     */
    public static function calculate_submit_deltas(
        string $previousstate,
        string $newstate,
        ?array $slotconfig = null,
        ?float $fraction = null,
        ?float $previousfraction = null
    ): array {
        // Correctness comes from the mark, not from the state name. Under adaptivemultipart -
        // which the STACK Math Game behaviour extends - a correct answer during an attempt lands
        // in "complete", not "gradedright"; "gradedright" only appears once the attempt is
        // finished. Keying the reward off state names therefore either paid nothing for a
        // correct answer, or paid full marks for merely having answered. The fraction says
        // which of the two actually happened.
        $score = max(0, (int)($slotconfig['rewards']['score'] ?? self::DEFAULT_SCORE));
        $xp    = max(0, (int)($slotconfig['rewards']['xp'] ?? self::DEFAULT_XP));

        if ($fraction === null) {
            // No mark available: fall back to the state names, which is all some callers have.
            // Partial credit is handled here too - dropping it would silently change the payout
            // for every caller that cannot supply a fraction.
            $isright = $newstate === 'gradedright';
            $wasright = $previousstate === 'gradedright';
            $ispartial = $newstate === 'gradedpartial';
            $waspartial = $previousstate === 'gradedpartial';
            if ($isright && !$wasright) {
                return ['score' => $score, 'xp' => $xp, 'solved' => true];
            }
            if ($ispartial && !$wasright && !$waspartial) {
                return [
                    'score' => (int)floor($score * self::PARTIAL_FACTOR),
                    'xp' => (int)floor($xp * self::PARTIAL_FACTOR),
                    'solved' => false,
                ];
            }
            return ['score' => 0, 'xp' => 0, 'solved' => $wasright || $isright];
        }

        $wasright = ($previousfraction ?? 0.0) >= self::SOLVED_FRACTION;
        $isright  = $fraction >= self::SOLVED_FRACTION;
        $waspartial = ($previousfraction ?? 0.0) > 0.0 && !$wasright;
        $ispartial  = $fraction > 0.0 && !$isright;

        if ($isright && !$wasright) {
            // A scene pays its configured reward once in total. Partial credit already paid for
            // it is part of that total, so solving it afterwards pays the remainder - otherwise
            // answering one part first and the rest later earned one and a half rewards.
            if ($waspartial) {
                return [
                    'score' => $score - (int)floor($score * self::PARTIAL_FACTOR),
                    'xp' => $xp - (int)floor($xp * self::PARTIAL_FACTOR),
                    'solved' => true,
                ];
            }
            return ['score' => $score, 'xp' => $xp, 'solved' => true];
        }
        if ($ispartial && !$wasright && !$waspartial) {
            // Partial credit pays a share of the same figure rather than a second one the
            // teacher never chose, so the payout stays explainable from one number per scene.
            return [
                'score' => (int)floor($score * self::PARTIAL_FACTOR),
                'xp' => (int)floor($xp * self::PARTIAL_FACTOR),
                'solved' => false,
            ];
        }
        return ['score' => 0, 'xp' => 0, 'solved' => $wasright || $isright];
    }

    /**
     * Build a summary statistics array from a profile record.
     *
     * @param \stdClass $profile The profile record.
     * @return array Summary with solvedcount, partialcount, trackedslots, levelprogress.
     */
    public static function build_summary(\stdClass $profile): array {
        // Label-wide: every activity's scenes count, each under its own identity and laid out on
        // the quiz as it is now - removed and replaced questions no longer count (issue #22).
        // An alternatives node counts as one node with `pick` positions, not once per variant played
        // (issue #9): three variants solved over three attempts of a pick-1 node are one solve.
        $progress = self::decode_json_field($profile->progressjson ?? '{}');
        $solved   = 0;
        $partial  = 0;
        $tracked  = 0;
        foreach (array_keys((array)($progress[self::ACTIVITIES] ?? [])) as $cmid) {
            $scenes = self::scene_slots($progress, (int)$cmid);
            if (!$scenes) {
                continue;
            }
            $nodes = [];
            try {
                $nodes = page_group_resolver::alternatives_groups((int)$cmid);
            } catch (\Throwable $e) {
                // The activity is gone: scene_slots() has already dropped its scenes.
                $nodes = [];
            }
            foreach ($nodes as $node) {
                $counts = group_policy::node_counts($scenes, $node);
                $solved += $counts['solved'];
                $partial += $counts['partial'];
                $tracked += $counts['tracked'];
                foreach ($node['slots'] as $member) {
                    unset($scenes[$member]);
                }
            }
            foreach ($scenes as $slot) {
                $tracked++;
                $status = self::entry_status($slot);
                if ($status === 'solved') {
                    $solved++;
                } else if ($status === 'partial') {
                    $partial++;
                }
            }
        }
        return [
            'solvedcount'   => $solved,
            'partialcount'  => $partial,
            'trackedslots'  => $tracked,
            'levelprogress' => (int)$profile->xp % 100,
        ];
    }

    /**
     * Get or create the profile for a user in the context of a specific quiz.
     *
     * @param int $userid  The user ID.
     * @param int $quizid  The quiz ID (used to look up labelid).
     * @return \stdClass The profile record.
     */
    public static function get_or_create_for_quiz(int $userid, int $quizid): \stdClass {
        $cmid = quiz_configurator::cmid_from_quizid($quizid);
        if ($cmid <= 0) {
            throw new \moodle_exception('quiznotfound', 'local_stackmathgame', '', $quizid);
        }
        return self::get_or_create_for_activity($userid, $cmid, 'quiz', $quizid);
    }

    /**
     * Get or create the profile for a user in the context of an activity.
     *
     * The course-module ID is the source of truth. Quiz activities continue to
     * populate lastquizid so existing analytics and exports remain compatible.
     * Other module types create or reuse the profile against the configured
     * label and design without forcing a quiz identifier.
     *
     * @param int $userid The user ID.
     * @param int $cmid The course-module ID.
     * @param string $modname The activity module name.
     * @param int $instanceid The activity instance ID.
     * @return \stdClass The profile record.
     */
    public static function get_or_create_for_activity(
        int $userid,
        int $cmid,
        string $modname = 'quiz',
        int $instanceid = 0
    ): \stdClass {
        $config = quiz_configurator::ensure_default($cmid, $modname);
        $quizid = $modname === 'quiz' ? $instanceid : 0;

        return self::get_or_create(
            (int)$userid,
            (int)$config->labelid,
            $quizid > 0 ? $quizid : null,
            (int)$config->designid
        );
    }

    /**
     * Get or create a profile record for a user and label combination.
     *
     * @param int      $userid   The user ID.
     * @param int      $labelid  The label ID.
     * @param int|null $quizid   Optional last-accessed quiz ID.
     * @param int|null $designid Optional last-used design ID.
     * @return \stdClass The profile record.
     */
    public static function get_or_create(
        int $userid,
        int $labelid,
        ?int $quizid = null,
        ?int $designid = null
    ): \stdClass {
        global $DB;

        $record = $DB->get_record(
            'local_stackmathgame_profile',
            ['userid' => $userid, 'labelid' => $labelid]
        );
        if ($record) {
            return $record;
        }

        $now = time();
        $row = (object)[
            'userid'           => $userid,
            'labelid'          => $labelid,
            'score'            => 0,
            'xp'               => 0,
            'levelno'          => 1,
            'softcurrency'     => 0,
            'hardcurrency'     => 0,
            'avatarconfigjson' => json_encode([], JSON_UNESCAPED_UNICODE),
            'progressjson'     => json_encode([], JSON_UNESCAPED_UNICODE),
            'statsjson'        => json_encode([], JSON_UNESCAPED_UNICODE),
            'flagsjson'        => json_encode([], JSON_UNESCAPED_UNICODE),
            'lastquizid'       => $quizid,
            'lastdesignid'     => $designid ?? theme_manager::ensure_default_design(),
            'lastaccess'       => $now,
            'timecreated'      => $now,
            'timemodified'     => $now,
        ];
        try {
            $id = $DB->insert_record('local_stackmathgame_profile', $row);
        } catch (\dml_write_exception $e) {
            // Two first requests of a player raced (two tabs, or a submit and a prefetch): the
            // unique index on (userid, labelid) let exactly one insert through. The other one
            // takes that row - there is one profile per player and label, never two, and never
            // an error for the player (issue #22).
            $record = $DB->get_record('local_stackmathgame_profile', ['userid' => $userid, 'labelid' => $labelid]);
            if ($record) {
                return $record;
            }
            throw $e;
        }
        return $DB->get_record('local_stackmathgame_profile', ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * The player's stored profile for a label, or an unsaved empty one - never creates a row.
     *
     * For read paths of an activity whose game is off (issue #21, AK04): the player sees what
     * they already have, and opening the page stores nothing. The blank profile has id 0.
     *
     * @param int $userid The user ID.
     * @param int $labelid The label ID.
     * @return \stdClass The profile record.
     */
    public static function find_or_blank(int $userid, int $labelid): \stdClass {
        global $DB;

        $record = $DB->get_record('local_stackmathgame_profile', ['userid' => $userid, 'labelid' => $labelid]);
        if ($record) {
            return $record;
        }
        return (object)[
            'id' => 0,
            'userid' => $userid,
            'labelid' => $labelid,
            'score' => 0,
            'xp' => 0,
            'levelno' => 1,
            'softcurrency' => 0,
            'hardcurrency' => 0,
            'avatarconfigjson' => '{}',
            'progressjson' => '{}',
            'statsjson' => '{}',
            'flagsjson' => '{}',
            'lastquizid' => 0,
            'lastdesignid' => 0,
            'lastaccess' => 0,
        ];
    }

    /**
     * Apply a set of delta changes to a profile record inside a DB transaction.
     *
     * The read-modify-write cycle runs inside a delegated Moodle database
     * transaction to prevent duplicate XP awards from concurrent submissions.
     *
     * @param int   $profileid Profile record ID.
     * @param array $changes   Changes with optional keys: scoredelta, xpdelta,
     *                         softcurrencydelta, hardcurrencydelta, levelno,
     *                         quizid, designid, progress, flags, stats, scenes.
     *                         "progress" is merged into the stored progress; "scenes" is
     *                         cmid => [slot => entry|null] and replaces whole scene entries (null
     *                         removes one), for writes that must not inherit another entry's
     *                         fields.
     * @return \stdClass Updated profile record (re-read after commit).
     * @throws \Throwable Re-thrown after transaction rollback.
     */
    public static function apply_progress(int $profileid, array $changes): \stdClass {
        global $DB;

        // One writer per profile at a time (issue #22). The transaction alone does not make the
        // read-modify-write atomic: under the default isolation two requests both read the row,
        // each adds its own change to the JSON, and the second write drops the first one's - a
        // scene solved in parallel with another would vanish, and so would its points. The lock is
        // profile-wide because the row is: two different scenes, two quizzes of the same label,
        // the browser's own state and the server's rewards all write the same record.
        if (isset(self::$heldlocks[$profileid])) {
            // This request holds the lock already (lock_profile()); waiting for it would only time out.
            return self::apply_progress_locked($profileid, $changes);
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_stackmathgame_profile')
            ->get_lock('profile' . $profileid, self::LOCK_TIMEOUT);
        if (!$lock) {
            throw new \moodle_exception('err_profilebusy', 'local_stackmathgame');
        }
        try {
            return self::apply_progress_locked($profileid, $changes);
        } finally {
            $lock->release();
        }
    }

    /**
     * Change a profile's progress field with a read-modify-write under the profile's lock.
     *
     * For removals, which a merge cannot express (lifecycle::clear_progress()). The progress is
     * read after the lock is taken: reading it first and writing it back under the lock would
     * overwrite whatever a submit on another quiz of the same label wrote in between (issue #22).
     *
     * @param int $profileid The profile.
     * @param callable $change Gets the current progress array and returns the new one, or null
     *     to leave it unchanged.
     * @return bool True when the progress was written.
     */
    public static function modify_progress(int $profileid, callable $change): bool {
        global $DB;

        $lock = \core\lock\lock_config::get_lock_factory('local_stackmathgame_profile')
            ->get_lock('profile' . $profileid, self::LOCK_TIMEOUT);
        if (!$lock) {
            throw new \moodle_exception('err_profilebusy', 'local_stackmathgame');
        }
        try {
            $current = $DB->get_field('local_stackmathgame_profile', 'progressjson', ['id' => $profileid]);
            if ($current === false) {
                return false;
            }
            $progress = json_decode((string)$current, true);
            $new = $change(is_array($progress) ? $progress : []);
            if ($new === null) {
                return false;
            }
            $DB->update_record('local_stackmathgame_profile', (object)[
                'id' => $profileid,
                'progressjson' => json_encode((object)$new, JSON_UNESCAPED_UNICODE),
                'timemodified' => time(),
            ]);
            return true;
        } finally {
            $lock->release();
        }
    }

    /** @var \core\lock\lock[] Profile locks taken by lock_profile(), by profile ID. */
    private static array $heldlocks = [];

    /**
     * Apply progress changes while the caller holds the profile's lock (see lock_profile()).
     *
     * @param int $profileid The profile.
     * @param array $changes See apply_progress().
     * @return \stdClass The updated profile record.
     */
    public static function apply_progress_holding_lock(int $profileid, array $changes): \stdClass {
        if (!isset(self::$heldlocks[$profileid])) {
            throw new \coding_exception('apply_progress_holding_lock() needs lock_profile(' . $profileid . ') first');
        }
        return self::apply_progress_locked($profileid, $changes);
    }

    /**
     * Take the profile's write lock, for a caller that must hold it until its own commit.
     *
     * apply_progress() releases the lock when it returns. A caller that writes the profile inside
     * its own transaction - the stash grant writes the item and the ledger together - would then
     * let the next writer read the row before that transaction commits; it takes the lock here,
     * writes with apply_progress_holding_lock() and calls unlock_profile() after the commit
     * (issue #24).
     *
     * @param int $profileid The profile.
     * @throws \moodle_exception When the profile is busy.
     */
    public static function lock_profile(int $profileid): void {
        if (isset(self::$heldlocks[$profileid])) {
            throw new \coding_exception('Profile ' . $profileid . ' is already locked by this request');
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_stackmathgame_profile')
            ->get_lock('profile' . $profileid, self::LOCK_TIMEOUT);
        if (!$lock) {
            throw new \moodle_exception('err_profilebusy', 'local_stackmathgame');
        }
        self::$heldlocks[$profileid] = $lock;
    }

    /**
     * Release the lock taken by lock_profile().
     *
     * @param int $profileid The profile.
     */
    public static function unlock_profile(int $profileid): void {
        if (isset(self::$heldlocks[$profileid])) {
            self::$heldlocks[$profileid]->release();
            unset(self::$heldlocks[$profileid]);
        }
    }

    /**
     * Apply progress changes inside the profile lock.
     *
     * @param int $profileid The profile.
     * @param array $changes See apply_progress().
     * @return \stdClass The updated profile record.
     */
    private static function apply_progress_locked(int $profileid, array $changes): \stdClass {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            $profile  = $DB->get_record(
                'local_stackmathgame_profile',
                ['id' => $profileid],
                '*',
                MUST_EXIST
            );
            $progress = json_decode((string)$profile->progressjson, true) ?: [];
            $flags    = json_decode((string)$profile->flagsjson, true) ?: [];
            $stats    = json_decode((string)$profile->statsjson, true) ?: [];

            $profile->score        += (int)($changes['scoredelta'] ?? 0);
            $profile->xp           += (int)($changes['xpdelta'] ?? 0);
            $profile->softcurrency  += (int)($changes['softcurrencydelta'] ?? 0);
            $profile->hardcurrency  += (int)($changes['hardcurrencydelta'] ?? 0);

            $profile->score        = max(0, (int)$profile->score);
            $profile->xp           = max(0, (int)$profile->xp);
            $profile->softcurrency = max(0, (int)$profile->softcurrency);
            $profile->hardcurrency = max(0, (int)$profile->hardcurrency);

            $profile->levelno = max(
                1,
                (int)($changes['levelno'] ?? self::calculate_level_from_xp((int)$profile->xp))
            );
            $profile->lastquizid = isset($changes['quizid'])
                ? (int)$changes['quizid']
                : $profile->lastquizid;
            $profile->lastdesignid = isset($changes['designid'])
                ? (int)$changes['designid']
                : $profile->lastdesignid;
            $profile->lastaccess  = time();
            $profile->timemodified = $profile->lastaccess;

            if (array_key_exists('progress', $changes)) {
                $progress = array_replace_recursive($progress, (array)$changes['progress']);
            }
            foreach ((array)($changes['scenes'] ?? []) as $cmid => $scenes) {
                foreach ((array)$scenes as $key => $entry) {
                    if ($entry === null) {
                        unset($progress[self::ACTIVITIES][(string)$cmid][self::SLOTS][(string)$key]);
                    } else {
                        $progress[self::ACTIVITIES][(string)$cmid][self::SLOTS][(string)$key] = $entry;
                    }
                }
            }
            if (array_key_exists('flags', $changes)) {
                $flags = array_replace_recursive($flags, (array)$changes['flags']);
            }
            if (array_key_exists('stats', $changes)) {
                $stats = array_replace_recursive($stats, (array)$changes['stats']);
            }
            // The browser's namespace is capped as stored, not only per patch (issue #21).
            foreach (['progress' => $progress, 'flags' => $flags, 'stats' => $stats] as $field => $merged) {
                if (isset($changes[$field][client_state::CLIENT_KEY])) {
                    client_state::require_stored_within_limits(
                        (array)($merged[client_state::CLIENT_KEY] ?? []),
                        $field . 'json'
                    );
                }
            }

            $profile->progressjson = json_encode($progress, JSON_UNESCAPED_UNICODE);
            $profile->flagsjson    = json_encode($flags, JSON_UNESCAPED_UNICODE);
            $profile->statsjson    = json_encode($stats, JSON_UNESCAPED_UNICODE);

            $DB->update_record('local_stackmathgame_profile', $profile);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
            throw $e;
        }

        return $DB->get_record(
            'local_stackmathgame_profile',
            ['id' => $profileid],
            '*',
            MUST_EXIST
        );
    }
}
