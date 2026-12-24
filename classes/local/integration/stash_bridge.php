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
 * Soft bridge for block_stash integration.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_stackmathgame\local\integration;

/**
 * Grants stash items when a question slot is solved.
 *
 * Uses direct DB writes to block_stash_user_items rather than the block_stash
 * persistent-class API (which varies between plugin versions). No capability
 * switching via cron_setup_user() is required.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class stash_bridge {
    /**
     * @var callable|null Fault injection for unit tests only: called between the item write and the
     *     ledger entry, so a test can prove that a failure there pays nothing (issue #24). Always null
     *     in production; nothing but tests/unit/grant_ledger_test.php sets it.
     */
    public static $faultbeforeledger = null;

    /**
     * @var callable|null Fault injection for tests only: called before an owed grant's note is
     *     written, so a test can drive the fallback that queues the retry without a note (issue #24,
     *     re-audit 22.12.2026). Always null in production.
     */
    public static $faultbeforenote = null;

    /**
     * Dispatch a stash item grant after a scene is solved for the first time.
     *
     * Grants follow the first solve of a scene and nothing else (issue #24): $deltas['firstsolve']
     * is true on exactly one submission per scene - decided by submit_answer under the scene's
     * lock - whereas 'solved' stays true for every later correct answer and would pay the item
     * again each time. A grant that fails is owed: it is recorded in the profile and retried by
     * a task (retry_stash_grant) through the same once-only ledger, so it is neither lost nor
     * paid twice.
     *
     * @param \stdClass $profile  The user game profile.
     * @param int       $quizid   The quiz ID.
     * @param int       $designid The active design ID.
     * @param int       $slot     The question slot number.
     * @param array     $slotdata Slot state data.
     * @param array     $deltas   Score/XP deltas from the answer.
     * @return array Result with keys 'available', 'dispatched', 'stash'.
     */
    public static function dispatch(
        \stdClass $profile,
        int $quizid,
        int $designid,
        int $slot,
        array $slotdata,
        array $deltas
    ): array {
        global $DB;

        $stashavailable = availability::has_block_stash();

        if (empty($deltas['firstsolve'])) {
            return ['available' => $stashavailable, 'dispatched' => false, 'stash' => false];
        }

        $cm = get_coursemodule_from_instance('quiz', $quizid, 0, false, IGNORE_MISSING);
        $cmid = $cm ? (int)$cm->id : 0;
        $qbe = (int)($slotdata['qbe'] ?? 0);
        // The debt as the first solve created it, under the profile's lock (issue #24, re-audit
        // 22.12.2026): that solve's own identity and the reward planned for it then. The grant,
        // its owed note, the fallback task, the retry and the neutralisation all compare this one
        // binding - never a later read of the scene or of the reward configuration.
        $binding = self::binding_of($slotdata);
        if ($cmid > 0 && $DB->is_transaction_started()) {
            // Inside someone else's transaction the grant's locks would be released before that
            // transaction commits, and a rollback there would undo the item but not the reason it
            // was owed. The grant is owed instead and paid by the retry task, outside (issue #24).
            self::record_pending($profile, $cmid, $quizid, $slot, $qbe, $slotdata, 'deferred: caller transaction open', $binding);
            return ['available' => $stashavailable, 'dispatched' => false, 'stash' => false, 'pending' => true];
        }
        try {
            $result = self::grant_once(
                $profile,
                $cmid,
                $quizid,
                $slot,
                $slotdata,
                $qbe,
                $binding['stashitemid'],
                $binding['itemkey'],
                '',
                0,
                false,
                $binding['solveid']
            );
        } catch (\Throwable $e) {
            // Nothing was written: the grant and its ledger entry are one transaction. The scene
            // stays solved and the reward is owed - recorded, and retried by a task that checks
            // the ledger first, so it can never be paid twice (issue #24).
            self::record_pending($profile, $cmid, $quizid, $slot, $qbe, $slotdata, $e->getMessage(), $binding);
            debugging('local_stackmathgame stash_bridge grant failed, queued for retry: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return ['available' => $stashavailable, 'dispatched' => false, 'stash' => false, 'pending' => true];
        }
        if ($result === null) {
            return ['available' => $stashavailable, 'dispatched' => false, 'stash' => false, 'already' => true];
        }
        if (!empty($result['refused'])) {
            self::log_refusal($profile, $quizid, $designid, $slot, $result, 'bridge.stash');
            return ['available' => $stashavailable, 'dispatched' => false, 'stash' => false, 'refused' => $result['refused']];
        }
        self::fire_event($profile, $quizid, $designid, $slot, $result['itemkey']);
        return ['available' => $stashavailable, 'dispatched' => true] + $result;
    }

    /**
     * Report a grant decided by grant_once(): the event for a payment, the log line for a refusal.
     *
     * The one place both callers go through - the answer's dispatch and the retry task - so a grant
     * paid by a retry is announced exactly like one paid at once: one stash_item_granted event per
     * payment, none for a refusal or for a grant decided before (issue #24, AK04).
     *
     * @param \stdClass $profile The game profile.
     * @param int $quizid The quiz ID.
     * @param int $designid The design ID, 0 when unknown.
     * @param int $slot The slot.
     * @param array|null $result What grant_once() returned.
     * @param string $source Where it was decided, for the log.
     */
    public static function announce(
        \stdClass $profile,
        int $quizid,
        int $designid,
        int $slot,
        ?array $result,
        string $source
    ): void {
        if ($result === null) {
            return;
        }
        if (!empty($result['refused'])) {
            self::log_refusal($profile, $quizid, $designid, $slot, $result, $source);
            return;
        }
        if (!empty($result['unresolved'])) {
            $open = ['refused' => $result['unresolved']] + $result;
            self::log_refusal($profile, $quizid, $designid, $slot, $open, $source, 'grant_open');
            return;
        }
        self::fire_event($profile, $quizid, $designid, $slot, (string)$result['itemkey']);
    }

    /**
     * Grant a scene's item exactly once, recording it in the profile in the same transaction.
     *
     * The grant's identity is profile + activity + question (qbe), not the slot number: the
     * ledger is the "grants.stash" field of that question's scene entry in progressjson, wherever
     * the scene sits in the quiz today (issue #22/#24). Before anything is paid the scene is
     * checked - it must still exist, still be this question and still be solved - so a grant owed
     * from before a reset, a deletion, a replaced question or a changed reward is neutralised
     * instead of paid.
     *
     * Locks, always in this order and all held until after the commit: the grant (this scene of
     * this profile), the item (block_stash user item or local inventory key), the profile row.
     * Which item lock is needed follows from a first read; that read decides nothing. Everything is
     * decided again under the profile lock, from the row as it is then: existence, solve, question,
     * ledger, owed item and storage key (issue #24, L24a). If the item to pay has changed in
     * between, the locks are given up and taken again for the new plan; if it changes once more,
     * the grant fails and stays owed. The item and the ledger entry are written in one transaction;
     * on any error it is rolled back explicitly and nothing was paid. A retry - by the task, or by a
     * second request that raced - finds the ledger entry and grants nothing.
     *
     * @param \stdClass $profile The game profile.
     * @param int $cmid The quiz course-module ID (0 when unknown: no ledger, local fallback only).
     * @param int $quizid The quiz ID.
     * @param int $slot The slot (in the attempt's layout; the question decides the scene).
     * @param array $slotdata Slot state data.
     * @param int $qbe The question bank entry the scene was solved for, 0 when unknown.
     * @param int $expecteditem The block_stash item the grant was owed for (retry); 0 binds none.
     * @param string $expecteditemkey The local inventory key it was owed for (retry); '' binds none.
     * @param string $pendingid The owed note the retry was queued for; '' binds none. A retry pays
     *     only the very debt it was queued for: after a reset and a new solve the scene owes a new
     *     grant with its own note and its own task, and an older task refuses (issue #24).
     * @param int $generation For a retry whose note could not be written: the solve it was queued
     *     for (the scene's "solvedorder"). A new solve of the scene is another debt; it is refused.
     * @param bool $retry True for a retry (the task). A retry bound to neither a note nor a solve -
     *     a task queued before debts had an identity - pays only a note without identity of that
     *     same era; anything else it could pay would be a debt it was never queued for.
     * @param string $solveid The first solve that created the debt; '' for a solve from before solve
     *     identities. What is paid is the reward that solve planned - kind, item and quantity - read
     *     from its own scene entry under the profile lock (bound_plan()).
     * @return array|null The grant (stash, itemkey, stashitemid), a refusal (refused, ...) or an open debt
     *     (unresolved, ...: nothing paid, nothing given up), or null when the grant was already decided.
     */
    public static function grant_once(
        \stdClass $profile,
        int $cmid,
        int $quizid,
        int $slot,
        array $slotdata,
        int $qbe = 0,
        int $expecteditem = 0,
        string $expecteditemkey = '',
        string $pendingid = '',
        int $generation = 0,
        bool $retry = false,
        string $solveid = ''
    ): ?array {
        global $DB;

        $ps = \local_stackmathgame\local\service\profile_service::class;
        $expected = ['stashitemid' => $expecteditem, 'itemkey' => $expecteditemkey, 'pendingid' => $pendingid,
            'generation' => $generation, 'retry' => $retry, 'solveid' => $solveid];
        $grantlock = \core\lock\lock_config::get_lock_factory('local_stackmathgame_grant')
            ->get_lock('grant' . (int)$profile->id . '_' . $cmid . '_' . ($qbe ? 'q' . $qbe : 's' . $slot), 10);
        if (!$grantlock) {
            throw new \moodle_exception('err_profilebusy', 'local_stackmathgame');
        }
        $itemlock = null;
        $profilelocked = false;
        try {
            for ($round = 1; $round <= 3; $round++) {
                // A first read, for the item lock only: it decides nothing. Already paid needs no
                // write and is returned; every other final answer - a refusal, a debt to clear - is
                // decided again under the profile lock below (issue #24).
                $first = self::decide((int)$profile->id, $cmid, $quizid, $slot, $slotdata, $qbe, $expected);
                if ($first['final'] && $first['result'] === null) {
                    return null;
                }
                $itemlock = $first['final'] ? null : self::item_lock($first);
                \local_stackmathgame\local\testing\race_barrier::reach('grant_before_profile_lock');
                $ps::lock_profile((int)$profile->id);
                $profilelocked = true;

                // Decided again, under the profile lock, from the row and the quiz as they are now:
                // the layout this request read and cached before may have changed meanwhile too.
                if ($cmid > 0) {
                    \local_stackmathgame\local\service\question_map_service::reset_request_cache($cmid);
                }
                $now = self::decide((int)$profile->id, $cmid, $quizid, $slot, $slotdata, $qbe, $expected);
                if ($now['final']) {
                    if (!empty($now['neutralise'])) {
                        self::clear_pending_holding_lock((int)$profile->id, $now['progress'], $cmid, $qbe, $slot, $expected);
                    }
                    if (!empty($now['result']['unresolved'])) {
                        self::note_unresolved($now, $cmid, $qbe, $expected);
                    }
                    return $now['result'];
                }
                if ($first['final'] || self::item_lock_name($now) !== self::item_lock_name($first)) {
                    // The reward changed between the two reads: the lock held is the wrong one.
                    $ps::unlock_profile((int)$profile->id);
                    $profilelocked = false;
                    if ($itemlock) {
                        $itemlock->release();
                        $itemlock = null;
                    }
                    continue;
                }
                \local_stackmathgame\local\testing\race_barrier::reach('grant_before_item_write');
                return self::pay($now, $cmid);
            }
            // The plan kept changing under concurrent edits: not paid now, owed and retried.
            throw new \moodle_exception('err_profilebusy', 'local_stackmathgame');
        } finally {
            if ($profilelocked) {
                $ps::unlock_profile((int)$profile->id);
            }
            if ($itemlock) {
                $itemlock->release();
            }
            $grantlock->release();
        }
    }

    /**
     * Decide a grant from the profile row as it is now, without writing.
     *
     * @param int $profileid The profile.
     * @param int $cmid The activity, 0 when unknown.
     * @param int $quizid The quiz.
     * @param int $slot The slot in the attempt's layout.
     * @param array $slotdata Slot state data.
     * @param int $qbe The question the scene was solved for.
     * @param array $expected The owed item: stashitemid (0 = unbound), itemkey ('' = unbound).
     * @return array final (bool); when final: result (as grant_once() returns), neutralise, progress;
     *     otherwise: current (the row), progress, storagekey, sceneslot, plan.
     */
    private static function decide(
        int $profileid,
        int $cmid,
        int $quizid,
        int $slot,
        array $slotdata,
        int $qbe,
        array $expected
    ): array {
        global $DB;

        $ps = \local_stackmathgame\local\service\profile_service::class;
        $current = $DB->get_record('local_stackmathgame_profile', ['id' => $profileid]);
        if (!$current) {
            // Reset or deleted since: nothing is owed to a profile that no longer exists.
            return ['final' => true, 'result' => ['refused' => 'noprofile', 'stashitemid' => 0]];
        }
        $progress = $ps::decode_json_field($current->progressjson);
        $storagekey = (string)$slot;
        $sceneslot = $slot;
        if ($cmid <= 0) {
            // No activity known: no layout to check against, the ledger is kept by slot alone.
            $raw = $ps::node_slots($progress, 0)[$storagekey] ?? [];
            if (is_array($raw) && !empty($raw['grants']['stash'])) {
                return ['final' => true, 'result' => null];
            }
        } else {
            $sceneslot = $ps::current_scene_slot($cmid, $slot, $qbe);
            $scene = $sceneslot === null ? null : ($ps::scene_slots($progress, $cmid)[$sceneslot] ?? null);
            if (!is_array($scene) || $ps::entry_status($scene) !== 'solved' || ($qbe && (int)($scene['qbe'] ?? 0) !== $qbe)) {
                // The question is gone or replaced, or the progress was reset: neutralised.
                return [
                    'final' => true,
                    'neutralise' => true,
                    'progress' => $progress,
                    'result' => ['refused' => $sceneslot === null ? 'questiongone' : 'notsolved', 'stashitemid' => 0],
                ];
            }
            if (!empty($scene['grants']['stash'])) {
                return ['final' => true, 'result' => null];
            }
            if (!self::is_this_debt($scene, $expected)) {
                // Not the debt this retry was queued for: it was paid or cleared, and whatever the
                // scene owes now has its own note and its own task (issue #24).
                return ['final' => true, 'result' => ['refused' => 'notowed', 'stashitemid' => 0]];
            }
            // The scene's own entry: the ledger goes there, never to a key without it (issue #24).
            $storagekey = $ps::scene_entry_key($progress, $cmid, $sceneslot, $qbe);
            if ($storagekey === null) {
                return [
                    'final' => true,
                    'neutralise' => true,
                    'progress' => $progress,
                    'result' => ['refused' => 'notsolved', 'stashitemid' => 0],
                ];
            }
        }

        $plan = self::plan_grant($current, $quizid, $sceneslot, $slotdata);
        $bound = $expected['solveid'] !== '' && isset($scene) ? self::bound_plan($scene) : null;
        if ($bound !== null && $bound['kind'] === 'refused') {
            // Refused already when it was earned (an item of another course, say): corrected later, the
            // configuration counts for later solves, not for this one.
            $plan = ['kind' => 'refused', 'refused' => $bound['refused'], 'stashitemid' => $bound['stashitemid']];
        }
        $changed = ($expected['stashitemid'] && ($plan['stashitemid'] ?? 0) !== $expected['stashitemid'])
            || ($expected['itemkey'] !== '' && ($plan['itemkey'] ?? '') !== $expected['itemkey']);
        if ($changed) {
            // The reward was changed after the grant became owed: the item now configured was
            // never earned, the one earned is no longer the reward. Neither is paid; the refusal
            // goes into the ledger so the grant is decided for good.
            $plan = ['kind' => 'refused', 'refused' => 'itemchanged',
                'stashitemid' => (int)($expected['stashitemid'] ?: ($plan['stashitemid'] ?? 0))];
        } else if ($bound !== null && $plan['kind'] !== 'refused') {
            // The quantity earned, whatever the reward is configured to be worth by now.
            $plan['quantity'] = $bound['quantity'];
        } else if ($plan['kind'] === 'stash' && !empty($expected['retry']) && isset($scene)) {
            // A debt whose solve recorded no quantity (before 2026122300). What is configured today
            // is not what was earned unless that can be shown; otherwise the debt stays open.
            $earned = self::earned_quantity($scene, $quizid, $cmid, $sceneslot);
            if ($earned === null) {
                return [
                    'final' => true,
                    'progress' => $progress,
                    'storagekey' => $storagekey,
                    'current' => $current,
                    'result' => ['unresolved' => 'quantityunknown', 'stashitemid' => (int)$plan['stashitemid']],
                ];
            }
            $plan['quantity'] = $earned;
        }
        return [
            'final' => false,
            'current' => $current,
            'progress' => $progress,
            'storagekey' => $storagekey,
            'sceneslot' => $sceneslot,
            'plan' => $plan,
        ];
    }

    /**
     * The quantity an old debt was earned with, or null when nothing recorded shows it (issue #24).
     *
     * Three sources, in this order: the owed note (it carries the quantity since 2026122400, and the one
     * an administrator settled an open debt with); otherwise the configuration, but only when every row
     * it is read from was last written before the scene was solved - then it is what it was at the solve.
     * A row written in the same second or later proves nothing.
     *
     * @param array $scene The scene's entry.
     * @param int $quizid The quiz.
     * @param int $cmid The activity.
     * @param int $sceneslot The scene's slot in the quiz as it is now.
     * @return int|null The quantity, null when it is not known.
     */
    private static function earned_quantity(array $scene, int $quizid, int $cmid, int $sceneslot): ?int {
        global $DB;

        $noted = (int)($scene['pendinggrant']['quantity'] ?? 0);
        if ($noted > 0) {
            return $noted;
        }
        $solvedat = (int)($scene['solvedat'] ?? 0);
        $card = $DB->get_record('local_stackmathgame_questionmap', ['cmid' => $cmid, 'slotnumber' => $sceneslot]);
        if (!$solvedat || !$card || (int)$card->timemodified <= 0 || (int)$card->timemodified >= $solvedat) {
            return null;
        }
        $mapping = self::mapping_from_direction_card($quizid, $sceneslot);
        if ($mapping) {
            return (int)$mapping->grantquantity;
        }
        $row = $DB->get_record('local_stackmathgame_stashmap', ['quizid' => $quizid, 'slotnumber' => $sceneslot]);
        if (!$row || (int)$row->timemodified <= 0 || (int)$row->timemodified >= $solvedat) {
            return null;
        }
        return (int)$row->grantquantity;
    }

    /**
     * Keep a debt whose quantity is not known, visibly: on its note, for an administrator to settle.
     *
     * Runs with the profile lock held, on the row read under it. The note keeps what it holds; a debt
     * without one (its note could not be written at the time) gets it now.
     *
     * @param array $decision From decide(), unresolved.
     * @param int $cmid The activity.
     * @param int $qbe The question the scene was solved for.
     * @param array $expected The grant's binding (see grant_once()).
     */
    private static function note_unresolved(array $decision, int $cmid, int $qbe, array $expected): void {
        $ps = \local_stackmathgame\local\service\profile_service::class;
        $key = $decision['storagekey'];
        $stored = $ps::node_slots($decision['progress'], $cmid)[$key] ?? null;
        if (!is_array($stored)) {
            return;
        }
        $note = is_array($stored['pendinggrant'] ?? null) ? $stored['pendinggrant'] : [
            'id' => bin2hex(random_bytes(8)),
            'solveid' => $expected['solveid'] !== '' ? $expected['solveid'] : null,
            'bridge' => 'stash',
            'since' => time(),
            'qbe' => $qbe,
        ];
        if (!empty($note['unresolved'])) {
            return;
        }
        $note['stashitemid'] = (int)$decision['result']['stashitemid'];
        $note['itemkey'] = (string)($note['itemkey'] ?? '');
        $note['unresolved'] = (string)$decision['result']['unresolved'];
        $note['unresolvedsince'] = time();
        $stored['pendinggrant'] = $note;
        $ps::apply_progress_holding_lock((int)$decision['current']->id, [
            'scenes' => [(string)$cmid => [$key => $stored]],
        ]);
    }

    /**
     * The debts kept open because nothing recorded shows what was earned (issue #24).
     *
     * @return array[] One per debt: profileid, userid, cmid, key (storage key), note, solvedat.
     */
    public static function open_debts(): array {
        global $DB;

        $ps = \local_stackmathgame\local\service\profile_service::class;
        $debts = [];
        $rows = $DB->get_recordset_select(
            'local_stackmathgame_profile',
            $DB->sql_like('progressjson', ':needle'),
            ['needle' => '%"unresolved"%'],
            'id',
            'id, userid, progressjson'
        );
        foreach ($rows as $row) {
            $progress = $ps::decode_json_field($row->progressjson);
            foreach (array_keys((array)($progress[$ps::ACTIVITIES] ?? [])) as $cmid) {
                foreach ($ps::node_slots($progress, (int)$cmid) as $key => $entry) {
                    if (is_array($entry) && !empty($entry['pendinggrant']['unresolved']) && empty($entry['grants']['stash'])) {
                        $debts[] = [
                            'profileid' => (int)$row->id,
                            'userid' => (int)$row->userid,
                            'cmid' => (int)$cmid,
                            'key' => (string)$key,
                            'note' => $entry['pendinggrant'],
                            'solvedat' => (int)($entry['solvedat'] ?? 0),
                        ];
                    }
                }
            }
        }
        $rows->close();
        return $debts;
    }

    /**
     * Settle an open debt with the quantity an administrator decided on - or with nothing (issue #24).
     *
     * The quantity goes onto the debt's own note, and the grant takes the ordinary way: the same locks,
     * checks and ledger as every other (grant_once()), so a debt paid or reset meanwhile pays nothing.
     *
     * @param array $debt From open_debts().
     * @param int $quantity What to pay; 0 closes the debt unpaid.
     * @return array|null What grant_once() returned; null when the debt no longer exists.
     */
    public static function settle_open_debt(array $debt, int $quantity): ?array {
        global $DB;

        $ps = \local_stackmathgame\local\service\profile_service::class;
        $cmid = (int)$debt['cmid'];
        $key = (string)$debt['key'];
        $noteid = (string)($debt['note']['id'] ?? '');
        $changed = $ps::modify_progress(
            (int)$debt['profileid'],
            static function (array $progress) use ($ps, $cmid, $key, $noteid, $quantity): ?array {
                $entry = $ps::node_slots($progress, $cmid)[$key] ?? null;
                if (
                    !is_array($entry) || empty($entry['pendinggrant']['unresolved']) || !empty($entry['grants']['stash'])
                        || (string)($entry['pendinggrant']['id'] ?? '') !== $noteid
                ) {
                    return null;
                }
                if ($quantity > 0) {
                    unset($entry['pendinggrant']['unresolved']);
                    $entry['pendinggrant']['quantity'] = $quantity;
                    $entry['pendinggrant']['settledat'] = time();
                } else {
                    $entry['grants'] = array_merge((array)($entry['grants'] ?? []), ['stash' => [
                        'refused' => 'closed',
                        'stashitemid' => (int)($entry['pendinggrant']['stashitemid'] ?? 0),
                        'time' => time(),
                    ]]);
                    unset($entry['pendinggrant']);
                }
                $progress[$ps::ACTIVITIES][(string)$cmid][$ps::SLOTS][$key] = $entry;
                return $progress;
            }
        );
        $profile = $DB->get_record('local_stackmathgame_profile', ['id' => (int)$debt['profileid']]);
        $quizid = (int)$DB->get_field('course_modules', 'instance', ['id' => $cmid]);
        if (!$changed || !$profile || !$quizid) {
            return null;
        }
        $designid = (int)$DB->get_field('local_stackmathgame', 'designid', ['cmid' => $cmid]);
        $item = (int)($debt['note']['stashitemid'] ?? 0);
        if ($quantity <= 0) {
            $result = ['refused' => 'closed', 'stashitemid' => $item];
        } else {
            $qbe = (int)($debt['note']['qbe'] ?? 0);
            $solveid = (string)($debt['note']['solveid'] ?? '');
            try {
                $result = self::grant_once(
                    $profile,
                    $cmid,
                    $quizid,
                    (int)$key,
                    [],
                    $qbe,
                    $item,
                    '',
                    $noteid,
                    0,
                    true,
                    $solveid
                );
            } catch (\Throwable $e) {
                // Settled, but not payable right now: the ordinary retry pays the noted quantity.
                \local_stackmathgame\task\retry_stash_grant::queue(
                    (int)$profile->id,
                    $cmid,
                    $quizid,
                    (int)$key,
                    1,
                    $qbe,
                    $item,
                    '',
                    $noteid,
                    0,
                    $solveid
                );
                return ['queued' => true];
            }
        }
        self::announce($profile, $quizid, $designid, (int)$key, $result, 'cli.open_rewards');
        return $result;
    }

    /**
     * The name of the item lock a decided grant needs, '' for none.
     *
     * @param array $decision From decide().
     * @return string The lock name.
     */
    private static function item_lock_name(array $decision): string {
        $plan = $decision['plan'];
        if ($plan['kind'] === 'stash') {
            return 'stashitem' . (int)$decision['current']->userid . '_' . $plan['stashitemid'];
        }
        if ($plan['kind'] === 'local') {
            return 'inventory' . (int)$decision['current']->id . '_' . sha1($plan['itemkey']);
        }
        return '';
    }

    /**
     * Take the item lock a decided grant needs.
     *
     * @param array $decision From decide().
     * @return \core\lock\lock|null The lock, null when the grant pays no item.
     */
    private static function item_lock(array $decision): ?\core\lock\lock {
        $name = self::item_lock_name($decision);
        return $name === '' ? null : self::lock_or_fail($name);
    }

    /**
     * Pay a decided grant: the item and the ledger entry in one transaction.
     *
     * Runs with all three locks held and on the decision taken under them.
     *
     * @param array $decision From decide(), not final.
     * @param int $cmid The activity.
     * @return array The grant or refusal.
     */
    private static function pay(array $decision, int $cmid): array {
        global $DB;

        $ps = \local_stackmathgame\local\service\profile_service::class;
        $current = $decision['current'];
        $plan = $decision['plan'];
        $storagekey = $decision['storagekey'];
        $result = [];
        $transaction = $DB->start_delegated_transaction();
        try {
            if ($plan['kind'] === 'stash') {
                self::award_user_item_direct((int)$current->userid, $plan['stashitemid'], $plan['quantity']);
                $result = ['stash' => true, 'itemkey' => $plan['itemkey'], 'stashitemid' => $plan['stashitemid']];
            } else if ($plan['kind'] === 'local') {
                self::write_local_inventory($current, $plan['itemkey'], (int)$plan['quantity']);
                $result = ['stash' => false, 'itemkey' => $plan['itemkey']];
            } else {
                $result = ['stash' => false, 'refused' => $plan['refused'], 'stashitemid' => (int)$plan['stashitemid']];
            }
            if (self::$faultbeforeledger !== null) {
                (self::$faultbeforeledger)();
            }
            $entry = empty($result['refused'])
                ? ['itemkey' => $result['itemkey'], 'quantity' => (int)$plan['quantity'], 'time' => time()]
                : ['refused' => $result['refused'], 'stashitemid' => (int)$result['stashitemid'], 'time' => time()];
            // The entry as read under the profile lock: nobody can have written it since.
            $stored = $ps::node_slots($decision['progress'], $cmid)[$storagekey] ?? [];
            $stored = is_array($stored) ? $stored : [];
            $stored['grants'] = array_merge((array)($stored['grants'] ?? []), ['stash' => $entry]);
            $stored['pendinggrant'] = null;
            $ps::apply_progress_holding_lock((int)$current->id, [
                'scenes' => [(string)$cmid => [$storagekey => $stored]],
            ]);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            // Explicit: the item and the ledger go together or not at all.
            $transaction->rollback($e);
        }
        return $result;
    }

    /**
     * Decide what a grant would pay, without writing anything.
     *
     * @param \stdClass $profile The game profile.
     * @param int $quizid The quiz ID.
     * @param int $slot The scene's slot in the quiz as it is now.
     * @param array $slotdata Slot state data.
     * @return array kind "stash" (stashitemid, quantity, itemkey), "local" (itemkey, quantity) or "refused"
     *     (refused, stashitemid).
     */
    private static function plan_grant(\stdClass $profile, int $quizid, int $slot, array $slotdata): array {
        if (availability::has_block_stash()) {
            $mapping = self::stash_mapping($quizid, $slot);
            if ($mapping) {
                if (!empty($mapping['refused'])) {
                    return ['kind' => 'refused'] + $mapping;
                }
                return ['kind' => 'stash'] + $mapping;
            }
        }
        return ['kind' => 'local', 'itemkey' => self::local_item_key($quizid, $slot, $slotdata), 'stashitemid' => 0,
            'quantity' => 1];
    }

    /**
     * The reward a first solve of a scene is owed, planned at that solve (issue #24, re-audit 22.12.2026).
     *
     * Called by submit_answer under the profile's lock, together with the solve: the reward planned
     * then - kind, item and quantity - is written with the solve ("rewardplan") and is the contract
     * of this debt, for the grant at the answer and for every later one (re-audit 23.12.2026):
     *
     * - quantity changed since: the quantity planned at the solve is paid;
     * - another item, another kind of reward or none since: refused as "itemchanged", for good;
     * - the item deleted, or moved out of the course's stash, since: refused as "foreignitem";
     * - refused already when it was earned: stays refused, also when the configuration is corrected.
     *
     * A solve of 2026122200 recorded no quantity, an older one no plan at all. Such a debt is paid only
     * with a quantity something recorded shows (earned_quantity()): the reward's configuration last
     * written before the solve. Otherwise it is kept open - not paid with today's quantity, not
     * dropped - until an administrator settles it (cli/open_rewards.php; re-audit 2026122300).
     *
     * @param \stdClass $profile The game profile.
     * @param int $quizid The quiz.
     * @param int $sceneslot The scene's current slot.
     * @param array $slotdata Slot state data (config may name a local inventory key).
     * @return array kind, stashitemid (0 for the local inventory), itemkey ('' for block_stash),
     *     quantity and, for a refusal, its reason.
     */
    public static function planned_reward(\stdClass $profile, int $quizid, int $sceneslot, array $slotdata): array {
        $plan = self::plan_grant($profile, $quizid, $sceneslot, $slotdata);
        return [
            'kind' => $plan['kind'],
            'stashitemid' => (int)($plan['stashitemid'] ?? 0),
            'itemkey' => $plan['kind'] === 'local' ? (string)$plan['itemkey'] : '',
            'quantity' => (int)($plan['quantity'] ?? 0),
            'refused' => $plan['kind'] === 'refused' ? (string)$plan['refused'] : null,
        ];
    }

    /**
     * The reward contract a scene's first solve recorded, or null when it recorded none in full.
     *
     * @param array $scene The scene's entry.
     * @return array|null kind, stashitemid, quantity, refused.
     */
    private static function bound_plan(array $scene): ?array {
        $plan = $scene['rewardplan'] ?? null;
        if (!is_array($plan) || !isset($plan['kind'])) {
            return null;
        }
        return [
            'kind' => (string)$plan['kind'],
            'stashitemid' => (int)($plan['stashitemid'] ?? 0),
            'quantity' => (int)($plan['quantity'] ?? 0),
            'refused' => (string)($plan['refused'] ?? ''),
        ];
    }

    /**
     * The binding of a debt as its solve created it, from the answer's slot data.
     *
     * @param array $slotdata Slot state data from submit_answer (solveid, rewardplan).
     * @return array solveid ('' for a solve from before solve identities), stashitemid, itemkey.
     */
    private static function binding_of(array $slotdata): array {
        $plan = (array)($slotdata['rewardplan'] ?? []);
        $solveid = (string)($slotdata['solveid'] ?? '');
        return [
            'solveid' => $solveid,
            'stashitemid' => $solveid !== '' ? (int)($plan['stashitemid'] ?? 0) : 0,
            'itemkey' => $solveid !== '' ? (string)($plan['itemkey'] ?? '') : '',
        ];
    }

    /**
     * Whether the scene still owes the very debt a grant was asked for (issue #24).
     *
     * Since 2026122200 every debt carries the identity of the first solve that created it
     * ("solveid", written with the solve under the profile's lock): the grant at the answer, its
     * note, the fallback task and every retry are bound to it, and a scene solved anew after a
     * reset is another debt. Older bindings: a retry is bound to the note it was queued for (its
     * id); a retry whose note could not be written to the solve that owed it ("solvedorder"); a
     * retry bound to neither - queued before debts had an identity - pays only a note without
     * identity of that era; it never takes over a debt it was not queued for.
     *
     * @param array $scene The scene's entry, read under the profile lock or for the first read.
     * @param array $expected The grant's binding (see grant_once()).
     * @return bool True when this is the debt asked for.
     */
    public static function is_this_debt(array $scene, array $expected): bool {
        $note = is_array($scene['pendinggrant'] ?? null) ? $scene['pendinggrant'] : null;
        $noteid = $note !== null ? (string)($note['id'] ?? '') : null;
        if ((string)($expected['solveid'] ?? '') !== '') {
            // Bound to the solve that created it: the scene must still be that solve - a reset and a
            // new solve is another debt - and, for a retry bound to its note, still carry that note.
            if ((string)($scene['solveid'] ?? '') !== (string)$expected['solveid']) {
                return false;
            }
            return $expected['pendingid'] === '' || $noteid === $expected['pendingid'];
        }
        if ($expected['pendingid'] !== '') {
            return $noteid === $expected['pendingid'];
        }
        if (!empty($expected['generation'])) {
            return (int)($scene['solvedorder'] ?? 0) === (int)$expected['generation'];
        }
        if (!empty($expected['retry'])) {
            return $noteid === '';
        }
        return true;
    }

    /**
     * Take a grant lock or fail.
     *
     * @param string $key The lock key.
     * @return \core\lock\lock The lock.
     */
    private static function lock_or_fail(string $key): \core\lock\lock {
        $lock = \core\lock\lock_config::get_lock_factory('local_stackmathgame_grant')->get_lock($key, 10);
        if (!$lock) {
            throw new \moodle_exception('err_profilebusy', 'local_stackmathgame');
        }
        return $lock;
    }

    /**
     * Record an owed grant and queue its retry - together, or neither.
     *
     * The note binds the grant to what was earned (issue #24): the question, and the item - the
     * block_stash item, or the local inventory key when the reward is paid locally - and carries
     * its own identity, which the queued task carries too. A retry pays only that note; a changed
     * reward is refused.
     *
     * Everything is decided under the profile's lock, from the row as it is then (issue #24, L24c):
     * the profile must still exist, the scene must still be this question's, solved and without a
     * ledger entry, and its entry must exist where the note is written. A reset, a deletion or a
     * remap between the failed grant and this lock leaves nothing to owe - no note, no task.
     *
     * @param \stdClass $profile The game profile.
     * @param int $cmid The quiz course-module ID.
     * @param int $quizid The quiz ID.
     * @param int $slot The slot.
     * @param int $qbe The question bank entry the scene was solved for.
     * @param array $slotdata Slot state data.
     * @param string $error Why the grant failed.
     * @param array $binding The debt as its solve created it (binding_of()): solveid and the item
     *     planned then. With a solveid, the note and the task carry exactly that - a reset and a new
     *     solve in between, or a reward changed meanwhile, never become this debt (re-audit 22.12.2026).
     */
    private static function record_pending(
        \stdClass $profile,
        int $cmid,
        int $quizid,
        int $slot,
        int $qbe,
        array $slotdata,
        string $error,
        array $binding = ['solveid' => '', 'stashitemid' => 0, 'itemkey' => '']
    ): void {
        global $DB;
        if ($cmid <= 0) {
            return;
        }
        $ps = \local_stackmathgame\local\service\profile_service::class;
        $profileid = (int)$profile->id;
        $locked = false;
        try {
            \local_stackmathgame\local\testing\race_barrier::reach('pending_before_profile_lock');
            if (self::$faultbeforenote !== null) {
                (self::$faultbeforenote)();
            }
            // The note in the profile and the queued task commit together: a crash between the two
            // would otherwise leave a grant owed that nobody retries, or a task for nothing owed. The
            // profile stays locked until that commit, so no other writer reads the row without it.
            $ps::lock_profile($profileid);
            $locked = true;
            \local_stackmathgame\local\service\question_map_service::reset_request_cache($cmid);
            $transaction = $DB->start_delegated_transaction();
            try {
                $current = $DB->get_record('local_stackmathgame_profile', ['id' => $profileid]);
                $owed = $current ? self::owed_now($current, $cmid, $quizid, $slot, $qbe, $slotdata, $binding) : null;
                if ($owed !== null) {
                    $pendingid = bin2hex(random_bytes(8));
                    $ps::apply_progress_holding_lock($profileid, [
                        'progress' => [$ps::ACTIVITIES => [(string)$cmid => [
                            $ps::SLOTS => [$owed['key'] => [
                                'pendinggrant' => [
                                    'id' => $pendingid,
                                    'solveid' => $binding['solveid'] !== '' ? $binding['solveid'] : null,
                                    'bridge' => 'stash',
                                    'since' => time(),
                                    'qbe' => $qbe,
                                    'stashitemid' => $owed['stashitemid'],
                                    'itemkey' => $owed['itemkey'],
                                    'quantity' => $owed['quantity'] ?: null,
                                    'error' => \core_text::substr($error, 0, 200),
                                ],
                            ]],
                        ]]],
                    ]);
                    \local_stackmathgame\task\retry_stash_grant::queue(
                        $profileid,
                        $cmid,
                        $quizid,
                        $slot,
                        1,
                        $qbe,
                        $owed['stashitemid'],
                        $owed['itemkey'],
                        $pendingid,
                        0,
                        $binding['solveid']
                    );
                }
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
        } catch (\Throwable $e) {
            debugging('local_stackmathgame stash_bridge could not record the owed grant: ' . $e->getMessage(), DEBUG_DEVELOPER);
            // The note could not be written (a busy profile, say); the retry must not be lost with it.
            // It carries the binding its solve created - solve identity and the item planned then -
            // not anything read now: a reset and a new solve before this point, or a reward changed
            // meanwhile, are not this debt (re-audit 22.12.2026). Only a solve from before solve
            // identities existed is bound, as before, to its "solvedorder", read here (issue #24).
            try {
                \local_stackmathgame\local\testing\race_barrier::reach('fallback_before_queue');
                if ($binding['solveid'] !== '') {
                    \local_stackmathgame\task\retry_stash_grant::queue(
                        $profileid,
                        $cmid,
                        $quizid,
                        $slot,
                        1,
                        $qbe,
                        $binding['stashitemid'],
                        $binding['itemkey'],
                        '',
                        0,
                        $binding['solveid']
                    );
                } else {
                    $generation = self::solve_generation($profileid, $cmid, $slot, $qbe);
                    if ($generation > 0) {
                        \local_stackmathgame\task\retry_stash_grant::queue(
                            $profileid,
                            $cmid,
                            $quizid,
                            $slot,
                            1,
                            $qbe,
                            0,
                            '',
                            '',
                            $generation
                        );
                    }
                }
            } catch (\Throwable $queueerror) {
                debugging(
                    'local_stackmathgame stash_bridge could not queue the retry: ' . $queueerror->getMessage(),
                    DEBUG_DEVELOPER
                );
            }
        } finally {
            if ($locked) {
                $ps::unlock_profile($profileid);
            }
        }
    }

    /**
     * The solve a scene's debt comes from: its "solvedorder", or 0 when it has none (issue #24).
     *
     * @param int $profileid The profile.
     * @param int $cmid The activity.
     * @param int $slot The slot in the attempt's layout.
     * @param int $qbe The question the scene was solved for.
     * @return int The scene's solvedorder, 0 when the scene is not solved or unknown.
     */
    private static function solve_generation(int $profileid, int $cmid, int $slot, int $qbe): int {
        global $DB;
        $ps = \local_stackmathgame\local\service\profile_service::class;
        $json = $DB->get_field('local_stackmathgame_profile', 'progressjson', ['id' => $profileid]);
        if ($json === false) {
            return 0;
        }
        $progress = $ps::decode_json_field($json);
        $sceneslot = $ps::current_scene_slot($cmid, $slot, $qbe);
        $scene = $sceneslot === null ? null : ($ps::scene_slots($progress, $cmid)[$sceneslot] ?? null);
        if (!is_array($scene) || $ps::entry_status($scene) !== 'solved' || ($qbe && (int)($scene['qbe'] ?? 0) !== $qbe)) {
            return 0;
        }
        return (int)($scene['solvedorder'] ?? 0);
    }

    /**
     * What a scene owes now, decided from a row read under the profile's lock (issue #24).
     *
     * @param \stdClass $current The profile row, read under its lock.
     * @param int $cmid The activity.
     * @param int $quizid The quiz.
     * @param int $slot The slot in the attempt's layout.
     * @param int $qbe The question the scene was solved for.
     * @param array $slotdata Slot state data.
     * @param array $binding The debt as its solve created it (binding_of()).
     * @return array|null key (the scene's storage key), stashitemid, itemkey, quantity (0 when the solve
     *     recorded none); null when nothing is owed.
     */
    private static function owed_now(
        \stdClass $current,
        int $cmid,
        int $quizid,
        int $slot,
        int $qbe,
        array $slotdata,
        array $binding
    ): ?array {
        $ps = \local_stackmathgame\local\service\profile_service::class;
        $progress = $ps::decode_json_field($current->progressjson);
        $sceneslot = $ps::current_scene_slot($cmid, $slot, $qbe);
        $scene = $sceneslot === null ? null : ($ps::scene_slots($progress, $cmid)[$sceneslot] ?? null);
        if (
            !is_array($scene) || $ps::entry_status($scene) !== 'solved' || ($qbe && (int)($scene['qbe'] ?? 0) !== $qbe)
                || !empty($scene['grants']['stash'])
        ) {
            return null;
        }
        if ($binding['solveid'] !== '') {
            // Owed only by the solve that failed to pay: a reset and a new solve since is another
            // debt, paid by its own answer. What is owed is what was planned at that solve.
            if ((string)($scene['solveid'] ?? '') !== $binding['solveid']) {
                return null;
            }
            $key = $ps::scene_entry_key($progress, $cmid, $sceneslot, $qbe);
            return $key === null ? null
                : ['key' => $key, 'stashitemid' => $binding['stashitemid'], 'itemkey' => $binding['itemkey'],
                    'quantity' => (int)(self::bound_plan($scene)['quantity'] ?? 0)];
        }
        $key = $ps::scene_entry_key($progress, $cmid, $sceneslot, $qbe);
        if ($key === null) {
            return null;
        }
        $plan = self::plan_grant($current, $quizid, $sceneslot, $slotdata);
        return [
            'key' => $key,
            'stashitemid' => (int)($plan['stashitemid'] ?? 0),
            'itemkey' => $plan['kind'] === 'local' ? (string)$plan['itemkey'] : '',
            // Noted at the answer itself, so today's configuration is the one it was earned with.
            'quantity' => (int)($plan['quantity'] ?? 0),
        ];
    }

    /**
     * Clear this grant's owed note, for a caller that holds the profile lock and has just read the progress.
     *
     * @param int $profileid The profile.
     * @param array $progress The progress as read under the lock.
     * @param int $cmid The quiz course-module ID.
     * @param int $qbe The question bank entry the grant was owed for.
     * @param int $slot The slot it was owed at.
     * @param array $expected The grant's binding (see grant_once()).
     */
    private static function clear_pending_holding_lock(
        int $profileid,
        array $progress,
        int $cmid,
        int $qbe,
        int $slot,
        array $expected
    ): void {
        $ps = \local_stackmathgame\local\service\profile_service::class;
        $new = self::without_pending($progress, $cmid, $qbe, $slot, $expected);
        if ($new === null) {
            return;
        }
        $scenes = [];
        foreach ($ps::node_slots($new, $cmid) as $key => $entry) {
            $scenes[(string)$key] = $entry;
        }
        $ps::apply_progress_holding_lock($profileid, ['scenes' => [(string)$cmid => $scenes]]);
    }

    /**
     * The progress without this grant's owed note, or null when there is none (issue #24).
     *
     * Only the note of this debt, at this scene's entry: the entry the scene owns today, or - when
     * the question is gone - an entry of this question that no current scene owns. Another scene of
     * the same question (a second use, a random slot that drew it) keeps its own note, and a note
     * with another identity than the one this grant was bound to is left as it is.
     *
     * @param array $progress The progress.
     * @param int $cmid The quiz course-module ID.
     * @param int $qbe The question bank entry the grant was owed for.
     * @param int $slot The slot it was owed at (in the attempt's layout).
     * @param array $expected The grant's binding (see grant_once()).
     * @return array|null The changed progress, or null when nothing was owed.
     */
    private static function without_pending(array $progress, int $cmid, int $qbe, int $slot, array $expected): ?array {
        $ps = \local_stackmathgame\local\service\profile_service::class;
        if (!empty($expected['generation']) && (string)($expected['solveid'] ?? '') === '') {
            // Bound to a solve because no note could be written: there is no note of its own.
            return null;
        }
        $owners = $ps::scene_keys($progress, $cmid);
        $sceneslot = $ps::current_scene_slot($cmid, $slot, $qbe);
        $stored = $ps::node_slots($progress, $cmid);
        if ($sceneslot !== null && isset($owners[$sceneslot])) {
            $keys = [$owners[$sceneslot]];
        } else {
            $owned = array_flip(array_map('strval', $owners));
            $keys = [];
            foreach ($stored as $key => $entry) {
                $mine = $qbe ? is_array($entry) && (int)($entry['qbe'] ?? 0) === $qbe : (string)$key === (string)$slot;
                if ($mine && !isset($owned[(string)$key])) {
                    $keys[] = (string)$key;
                }
            }
        }
        $changed = false;
        foreach ($keys as $key) {
            $entry = $stored[$key] ?? null;
            if (!is_array($entry) || empty($entry['pendinggrant']) || !self::is_this_debt($entry, $expected)) {
                continue;
            }
            $progress[$ps::ACTIVITIES][(string)$cmid][$ps::SLOTS][$key]['pendinggrant'] = null;
            $changed = true;
        }
        return $changed ? $progress : null;
    }

    /**
     * Log a refused grant, with what was refused (issue #24).
     *
     * @param \stdClass $profile The game profile.
     * @param int $quizid The quiz ID.
     * @param int $designid The design ID.
     * @param int $slot The slot.
     * @param array $result The refusal.
     * @param string $source Where it was decided.
     * @param string $event The log's event type: refused for good, or kept open ("grant_open").
     */
    private static function log_refusal(
        \stdClass $profile,
        int $quizid,
        int $designid,
        int $slot,
        array $result,
        string $source,
        string $event = 'grant_refused'
    ): void {
        try {
            \local_stackmathgame\external\api::log_event($profile, $quizid, $designid, $event, $source, [
                'slot' => $slot,
                'reason' => (string)$result['refused'],
                'stashitemid' => (int)($result['stashitemid'] ?? 0),
                'itemkey' => !empty($result['stashitemid']) ? 'stash_item_' . (int)$result['stashitemid'] : '',
            ]);
        } catch (\Throwable $e) {
            debugging('local_stackmathgame could not log a refused grant: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Read the stash reward of a slot from its direction card.
     *
     * @param int $quizid The quiz instance ID.
     * @param int $slot The slot number.
     * @return \stdClass|null A mapping-shaped record, or null when the slot awards no item.
     */
    private static function mapping_from_direction_card(int $quizid, int $slot): ?\stdClass {
        global $DB;

        $cm = get_coursemodule_from_instance('quiz', $quizid, 0, false, IGNORE_MISSING);
        if (!$cm) {
            return null;
        }
        // The card as the flow editor shows it - the stored row may lag a quiz change (issue #27).
        $config = \local_stackmathgame\local\service\flow_service::get_slot_config((int)$cm->id, $slot);
        if (!$config) {
            return null;
        }
        $stash = (array)($config['rewards']['stash'] ?? []);
        $itemid = (int)($stash['itemid'] ?? 0);
        if ($itemid <= 0) {
            return null;
        }

        return (object)[
            'quizid' => $quizid,
            'slotnumber' => $slot,
            'stashitemid' => $itemid,
            'grantquantity' => max(1, (int)($stash['quantity'] ?? 1)),
            'stashcourseid' => (int)$cm->course,
            'enabled' => 1,
        ];
    }

    /**
     * The block_stash reward a scene is configured to pay, without writing anything.
     *
     * The direction card is the source of truth: a stash reward is per-slot game configuration,
     * and that lives in configjson like every other reward. The legacy local_stackmathgame_stashmap
     * table is still consulted afterwards so sites that already have rows in it keep working;
     * nothing writes new rows to it.
     *
     * @param int $quizid The quiz ID.
     * @param int $slot The scene's slot in the quiz as it is now.
     * @return array|null stashitemid, quantity, itemkey; or a refusal (refused, stashitemid) for an
     *     item that is not the course's; null when the slot awards no stash item here.
     */
    private static function stash_mapping(int $quizid, int $slot): ?array {
        global $DB;

        $mapping = self::mapping_from_direction_card($quizid, $slot);
        if (!$mapping) {
            $mapping = $DB->get_record('local_stackmathgame_stashmap', [
                'quizid' => $quizid,
                'slotnumber' => $slot,
                'enabled' => 1,
            ]);
        }
        if (!$mapping) {
            return null;
        }
        // The item must belong to the stash of the quiz's own course (issue #24, AK03): a mapping
        // naming another course's stash, or an item id from elsewhere, grants nothing.
        $quizcourse = (int)$DB->get_field('quiz', 'course', ['id' => $quizid]);
        if (
            (int)$mapping->stashcourseid !== $quizcourse
                || !self::item_belongs_to_course((int)$mapping->stashitemid, $quizcourse)
        ) {
            debugging('local_stackmathgame stash_bridge: item ' . (int)$mapping->stashitemid
                . ' is not an item of the stash of course ' . $quizcourse, DEBUG_DEVELOPER);
            // Refused, not replaced: a deleted or foreign item is a configuration fault, and the
            // local inventory would hand out something the teacher never chose.
            return ['refused' => 'foreignitem', 'stashitemid' => (int)$mapping->stashitemid];
        }

        $coursectx = \context_course::instance((int)$mapping->stashcourseid, IGNORE_MISSING);
        if (!$coursectx) {
            return null;
        }
        if (
            !$DB->record_exists('block_instances', [
                'blockname' => 'stash',
                'parentcontextid' => $coursectx->id,
            ])
        ) {
            return null;
        }
        return [
            'stashitemid' => (int)$mapping->stashitemid,
            'quantity' => (int)$mapping->grantquantity,
            'itemkey' => 'stash_item_' . (int)$mapping->stashitemid,
        ];
    }

    /**
     * Write or update a block_stash_user_items row directly.
     *
     * @param int $userid   The recipient user ID.
     * @param int $itemid   The block_stash item ID.
     * @param int $quantity The quantity to add.
     * @return void
     */
    private static function award_user_item_direct(int $userid, int $itemid, int $quantity): void {
        global $DB;

        // The caller (grant_once()) holds the item's lock until its transaction commits: two
        // scenes rewarding the same item at the same moment both read the row and wrote "read +
        // quantity" before, and one grant was lost (issue #24). A lock released before the commit
        // would only narrow that window.
        $now = time();
        $existing = $DB->get_record('block_stash_user_items', [
            'userid' => $userid,
            'itemid' => $itemid,
        ]);
        if ($existing) {
            $DB->update_record('block_stash_user_items', (object)[
                'id' => $existing->id,
                'quantity' => (int)$existing->quantity + $quantity,
                'timemodified' => $now,
            ]);
        } else {
            $DB->insert_record('block_stash_user_items', (object)[
                'itemid' => $itemid,
                'userid' => $userid,
                'quantity' => $quantity,
                'timecreated' => $now,
                'timemodified' => $now,
                'version' => '0',
            ]);
        }
    }

    /**
     * The local inventory key a scene's reward is kept under.
     *
     * @param int $quizid The quiz ID.
     * @param int $slot The scene's slot.
     * @param array $slotdata Slot state data.
     * @return string The item key.
     */
    private static function local_item_key(int $quizid, int $slot, array $slotdata): string {
        // The default key names the quiz as well as the slot (issue #22): a profile serves every
        // quiz of its label, and slot 3 of two quizzes are two different scenes.
        $default = 'smg_q' . $quizid . '_slot_' . $slot;
        $progresscfg = (array)($slotdata['config'] ?? []);
        $itemkey = (string)($progresscfg['stashitemkey'] ?? $default);
        return $itemkey === '' ? $default : $itemkey;
    }

    /**
     * Add one item to the game's own inventory - the fallback without (an enabled) block_stash.
     *
     * The caller (grant_once()) holds the key's lock until its transaction commits.
     *
     * @param \stdClass $profile The game profile.
     * @param string $itemkey The item key.
     * @param int $quantity How many.
     */
    private static function write_local_inventory(\stdClass $profile, string $itemkey, int $quantity): void {
        global $DB;

        $record = $DB->get_record(
            'local_stackmathgame_inventory',
            ['profileid' => $profile->id, 'itemkey' => $itemkey]
        );
        $now = time();
        if ($record) {
            $record->quantity = (int)$record->quantity + $quantity;
            $record->timemodified = $now;
            $DB->update_record('local_stackmathgame_inventory', $record);
        } else {
            $DB->insert_record('local_stackmathgame_inventory', (object)[
                'profileid' => (int)$profile->id,
                'itemkey' => $itemkey,
                'quantity' => $quantity,
                'statejson' => json_encode(['source' => 'stackmathgame'], JSON_UNESCAPED_UNICODE),
                'timecreated' => $now,
                'timemodified' => $now,
            ]);
        }
    }

    /**
     * Fire the stash_item_granted Moodle event.
     *
     * @param \stdClass $profile  The game profile.
     * @param int       $quizid   The quiz ID.
     * @param int       $designid The active design ID.
     * @param int       $slot     The question slot.
     * @param string    $itemkey  The item key that was granted.
     * @return void
     */
    private static function fire_event(
        \stdClass $profile,
        int $quizid,
        int $designid,
        int $slot,
        string $itemkey
    ): void {
        $context = null;
        if ($quizid > 0) {
            $cm = get_coursemodule_from_instance('quiz', $quizid, 0, false);
            if ($cm) {
                $context = \context_module::instance((int)$cm->id);
            }
        }
        if (!$context) {
            $context = \context_system::instance();
        }

        \local_stackmathgame\event\stash_item_granted::create([
            'context' => $context,
            'userid' => (int)$profile->userid,
            'relateduserid' => (int)$profile->userid,
            'objectid' => (int)$profile->id,
            'other' => [
                'labelid' => (int)$profile->labelid,
                'quizid' => $quizid,
                'designid' => $designid,
                'slot' => $slot,
                'itemkey' => $itemkey,
            ],
        ])->trigger();
    }

    /**
     * Whether a block_stash item belongs to the stash of a course.
     *
     * @param int $itemid The block_stash item ID.
     * @param int $courseid The course ID.
     * @return bool False as well when block_stash is not installed or the item is gone.
     */
    public static function item_belongs_to_course(int $itemid, int $courseid): bool {
        global $DB;

        if ($itemid <= 0 || $courseid <= 0 || !availability::has_block_stash()) {
            return false;
        }
        return $DB->record_exists_sql(
            'SELECT 1
               FROM {block_stash_items} i
               JOIN {block_stash} s ON s.id = i.stashid
              WHERE i.id = :itemid AND s.courseid = :courseid',
            ['itemid' => $itemid, 'courseid' => $courseid]
        );
    }
}
