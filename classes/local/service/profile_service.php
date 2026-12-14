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
     * A progress patch that writes one scene's entry, for apply_progress().
     *
     * @param int $cmid The activity's course-module ID.
     * @param int $slot The slot number.
     * @param array $entry The entry.
     * @return array The patch.
     */
    public static function node_patch(int $cmid, int $slot, array $entry): array {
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
        $slots = self::node_slots(self::decode_json_field($profile->progressjson ?? '{}'), $cmid);
        return $slots[(string)$slot] ?? ($slots[$slot] ?? null);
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
        foreach (self::node_slots(self::decode_json_field($profile->progressjson ?? '{}'), $cmid) as $slot => $data) {
            if (is_array($data) && !empty($data['solved'])) {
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
        $entry = self::node_entry($profile, $cmid, $slot);
        return is_array($entry) && !empty($entry['solved']);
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
        // Label-wide: every activity's scenes count, each under its own identity.
        $progress = self::decode_json_field($profile->progressjson ?? '{}');
        $slots = [];
        foreach ((array)($progress[self::ACTIVITIES] ?? []) as $activity) {
            foreach ((array)($activity[self::SLOTS] ?? []) as $entry) {
                $slots[] = $entry;
            }
        }
        $solved   = 0;
        $partial  = 0;
        foreach ($slots as $slot) {
            $state = is_array($slot) ? (string)($slot['state'] ?? '') : (string)$slot;
            if (in_array($state, ['gradedright', 'complete'], true)) {
                $solved++;
            } else if ($state === 'gradedpartial') {
                $partial++;
            }
        }
        return [
            'solvedcount'   => $solved,
            'partialcount'  => $partial,
            'trackedslots'  => count($slots),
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
        $id  = $DB->insert_record('local_stackmathgame_profile', (object)[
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
        ]);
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
     *                         quizid, designid, progress, flags, stats.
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
     * Replace a profile's progress field, under the same lock as apply_progress().
     *
     * For removals, which a merge cannot express (lifecycle::clear_progress()).
     *
     * @param int $profileid The profile.
     * @param array $progress The complete new progress.
     */
    public static function replace_progress(int $profileid, array $progress): void {
        global $DB;

        $lock = \core\lock\lock_config::get_lock_factory('local_stackmathgame_profile')
            ->get_lock('profile' . $profileid, self::LOCK_TIMEOUT);
        if (!$lock) {
            throw new \moodle_exception('err_profilebusy', 'local_stackmathgame');
        }
        try {
            $DB->update_record('local_stackmathgame_profile', (object)[
                'id' => $profileid,
                'progressjson' => json_encode((object)$progress, JSON_UNESCAPED_UNICODE),
                'timemodified' => time(),
            ]);
        } finally {
            $lock->release();
        }
    }

    /**
     * The body of apply_progress(), run while holding the profile's lock.
     *
     * @param int $profileid Profile record ID.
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
            if (array_key_exists('flags', $changes)) {
                $flags = array_replace_recursive($flags, (array)$changes['flags']);
            }
            if (array_key_exists('stats', $changes)) {
                $stats = array_replace_recursive($stats, (array)$changes['stats']);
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
