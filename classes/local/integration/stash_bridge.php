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
        if ($cmid > 0 && $DB->is_transaction_started()) {
            // Inside someone else's transaction the grant's locks would be released before that
            // transaction commits, and a rollback there would undo the item but not the reason it
            // was owed. The grant is owed instead and paid by the retry task, outside (issue #24).
            self::record_pending($profile, $cmid, $quizid, $slot, $qbe, 'deferred: caller transaction open');
            return ['available' => $stashavailable, 'dispatched' => false, 'stash' => false, 'pending' => true];
        }
        try {
            $result = self::grant_once($profile, $cmid, $quizid, $slot, $slotdata, $qbe);
        } catch (\Throwable $e) {
            // Nothing was written: the grant and its ledger entry are one transaction. The scene
            // stays solved and the reward is owed - recorded, and retried by a task that checks
            // the ledger first, so it can never be paid twice (issue #24).
            self::record_pending($profile, $cmid, $quizid, $slot, $qbe, $e->getMessage());
            debugging('local_stackmathgame stash_bridge grant failed, queued for retry: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return ['available' => $stashavailable, 'dispatched' => false, 'stash' => false, 'pending' => true];
        }
        if ($result === null) {
            return ['available' => $stashavailable, 'dispatched' => false, 'stash' => false, 'already' => true];
        }
        if (!empty($result['refused'])) {
            self::log_refusal($profile, $quizid, $designid, $slot, $result);
            return ['available' => $stashavailable, 'dispatched' => false, 'stash' => false, 'refused' => $result['refused']];
        }
        self::fire_event($profile, $quizid, $designid, $slot, $result['itemkey']);
        return ['available' => $stashavailable, 'dispatched' => true] + $result;
    }

    /**
     * Grant a scene's item exactly once, recording it in the profile in the same transaction.
     *
     * The grant's identity is profile + activity + question (qbe), not the slot number: the
     * ledger is the "grants.stash" field of that question's scene entry in progressjson, wherever
     * the scene sits in the quiz today (issue #22/#24). Before anything is paid the scene is
     * checked again - it must still exist, still be this question and still be solved - so a grant
     * owed from before a reset, a deletion, a replaced question or a changed reward is neutralised
     * instead of paid.
     *
     * Locks, always in this order and all held until after the commit: the grant (this scene of
     * this profile), the item (block_stash user item or local inventory key), the profile row. The
     * item and the ledger entry are written in one transaction; on any error it is rolled back
     * explicitly and nothing was paid. A retry - by the task, or by a second request that raced -
     * finds the ledger entry and grants nothing.
     *
     * @param \stdClass $profile The game profile.
     * @param int $cmid The quiz course-module ID (0 when unknown: no ledger, local fallback only).
     * @param int $quizid The quiz ID.
     * @param int $slot The slot (in the attempt's layout; the question decides the scene).
     * @param array $slotdata Slot state data.
     * @param int $qbe The question bank entry the scene was solved for, 0 when unknown.
     * @param int $expecteditem The stash item the grant was owed for (retry), 0 for none.
     * @return array|null The grant (stash, itemkey, stashitemid) or a refusal (refused, ...), or null
     *     when the scene's grant was already decided.
     */
    public static function grant_once(
        \stdClass $profile,
        int $cmid,
        int $quizid,
        int $slot,
        array $slotdata,
        int $qbe = 0,
        int $expecteditem = 0
    ): ?array {
        global $DB;

        $ps = \local_stackmathgame\local\service\profile_service::class;
        $grantlock = \core\lock\lock_config::get_lock_factory('local_stackmathgame_grant')
            ->get_lock('grant' . (int)$profile->id . '_' . $cmid . '_' . ($qbe ? 'q' . $qbe : 's' . $slot), 10);
        if (!$grantlock) {
            throw new \moodle_exception('err_profilebusy', 'local_stackmathgame');
        }
        $itemlock = null;
        $profilelocked = false;
        try {
            $current = $DB->get_record('local_stackmathgame_profile', ['id' => $profile->id]);
            if (!$current) {
                // Reset or deleted since: nothing is owed to a profile that no longer exists.
                return ['refused' => 'noprofile', 'stashitemid' => 0];
            }
            $storagekey = (string)$slot;
            $sceneslot = $slot;
            if ($cmid <= 0) {
                // No activity known: no layout to check against, the ledger is kept by slot alone.
                $raw = $ps::node_slots($ps::decode_json_field($current->progressjson), 0)[$storagekey] ?? [];
                if (is_array($raw) && !empty($raw['grants']['stash'])) {
                    return null;
                }
            } else {
                $sceneslot = $ps::current_scene_slot($cmid, $slot, $qbe);
                $progress = $ps::decode_json_field($current->progressjson);
                $scene = $sceneslot === null ? null : ($ps::scene_slots($progress, $cmid)[$sceneslot] ?? null);
                if (!is_array($scene) || empty($scene['solved']) || ($qbe && (int)($scene['qbe'] ?? 0) !== $qbe)) {
                    // The question is gone or replaced, or the progress was reset: neutralised.
                    self::clear_pending($current, $cmid, $qbe, $slot);
                    return ['refused' => $sceneslot === null ? 'questiongone' : 'notsolved', 'stashitemid' => 0];
                }
                if (!empty($scene['grants']['stash'])) {
                    return null;
                }
                $storagekey = $ps::scene_storage_key($progress, $cmid, $sceneslot, $qbe);
            }

            // What would be paid - read only, so the item's lock can be taken before writing.
            $plan = self::plan_grant($current, $quizid, $sceneslot, $slotdata);
            if ($expecteditem && ($plan['stashitemid'] ?? 0) !== $expecteditem) {
                // The reward was changed after the grant became owed: the item now configured was
                // never earned, the one earned is no longer the reward. Neither is paid.
                $plan = ['kind' => 'refused', 'refused' => 'itemchanged', 'stashitemid' => $expecteditem];
            }
            if ($plan['kind'] === 'stash') {
                $itemlock = self::lock_or_fail('stashitem' . (int)$current->userid . '_' . $plan['stashitemid']);
            } else if ($plan['kind'] === 'local') {
                $itemlock = self::lock_or_fail('inventory' . (int)$current->id . '_' . sha1($plan['itemkey']));
            }
            $ps::lock_profile((int)$current->id);
            $profilelocked = true;

            $transaction = $DB->start_delegated_transaction();
            try {
                if ($plan['kind'] === 'stash') {
                    self::award_user_item_direct((int)$current->userid, $plan['stashitemid'], $plan['quantity']);
                    $result = ['stash' => true, 'itemkey' => $plan['itemkey'], 'stashitemid' => $plan['stashitemid']];
                } else if ($plan['kind'] === 'local') {
                    self::write_local_inventory($current, $plan['itemkey']);
                    $result = ['stash' => false, 'itemkey' => $plan['itemkey']];
                } else {
                    $result = ['stash' => false, 'refused' => $plan['refused'], 'stashitemid' => (int)$plan['stashitemid']];
                }
                if (self::$faultbeforeledger !== null) {
                    (self::$faultbeforeledger)();
                }
                $entry = empty($result['refused'])
                    ? ['itemkey' => $result['itemkey'], 'time' => time()]
                    : ['refused' => $result['refused'], 'stashitemid' => (int)$result['stashitemid'], 'time' => time()];
                $fresh = $ps::decode_json_field(
                    (string)$DB->get_field('local_stackmathgame_profile', 'progressjson', ['id' => $current->id])
                );
                $stored = $ps::node_slots($fresh, $cmid)[$storagekey] ?? [];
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
     * Decide what a grant would pay, without writing anything.
     *
     * @param \stdClass $profile The game profile.
     * @param int $quizid The quiz ID.
     * @param int $slot The scene's slot in the quiz as it is now.
     * @param array $slotdata Slot state data.
     * @return array kind "stash" (stashitemid, quantity, itemkey), "local" (itemkey) or "refused"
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
        return ['kind' => 'local', 'itemkey' => self::local_item_key($quizid, $slot, $slotdata), 'stashitemid' => 0];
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
     * @param \stdClass $profile The game profile.
     * @param int $cmid The quiz course-module ID.
     * @param int $quizid The quiz ID.
     * @param int $slot The slot.
     * @param int $qbe The question bank entry the scene was solved for.
     * @param string $error Why the grant failed.
     */
    private static function record_pending(\stdClass $profile, int $cmid, int $quizid, int $slot, int $qbe, string $error): void {
        global $DB;
        if ($cmid <= 0) {
            return;
        }
        $expecteditem = 0;
        $sceneslot = \local_stackmathgame\local\service\profile_service::current_scene_slot($cmid, $slot, $qbe);
        if ($sceneslot !== null && availability::has_block_stash()) {
            $mapping = self::stash_mapping($quizid, $sceneslot);
            $expecteditem = (int)($mapping['stashitemid'] ?? 0);
        }
        $ps = \local_stackmathgame\local\service\profile_service::class;
        $locked = false;
        try {
            // The note in the profile and the queued task commit together: a crash between the two
            // would otherwise leave a grant owed that nobody retries, or a task for nothing owed. The
            // profile stays locked until that commit, so no other writer reads the row without it.
            $ps::lock_profile((int)$profile->id);
            $locked = true;
            $transaction = $DB->start_delegated_transaction();
            try {
                $progress = \local_stackmathgame\local\service\profile_service::decode_json_field(
                    (string)$DB->get_field('local_stackmathgame_profile', 'progressjson', ['id' => $profile->id])
                );
                $key = \local_stackmathgame\local\service\profile_service::scene_storage_key(
                    $progress,
                    $cmid,
                    $sceneslot ?? $slot,
                    $qbe
                );
                $ps::apply_progress_holding_lock((int)$profile->id, [
                    'progress' => [\local_stackmathgame\local\service\profile_service::ACTIVITIES => [(string)$cmid => [
                        \local_stackmathgame\local\service\profile_service::SLOTS => [$key => [
                            'pendinggrant' => [
                                'bridge' => 'stash',
                                'since' => time(),
                                'qbe' => $qbe,
                                'stashitemid' => $expecteditem,
                                'error' => \core_text::substr($error, 0, 200),
                            ],
                        ]],
                    ]]],
                ]);
                \local_stackmathgame\task\retry_stash_grant::queue(
                    (int)$profile->id,
                    $cmid,
                    $quizid,
                    $slot,
                    1,
                    $qbe,
                    $expecteditem
                );
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
        } catch (\Throwable $e) {
            debugging('local_stackmathgame stash_bridge could not record the owed grant: ' . $e->getMessage(), DEBUG_DEVELOPER);
            // The note could not be written (a busy profile, say); the retry must not be lost with it.
            // The task carries the grant's identity and checks the ledger before paying.
            try {
                \local_stackmathgame\task\retry_stash_grant::queue(
                    (int)$profile->id,
                    $cmid,
                    $quizid,
                    $slot,
                    1,
                    $qbe,
                    $expecteditem
                );
            } catch (\Throwable $queueerror) {
                debugging(
                    'local_stackmathgame stash_bridge could not queue the retry: ' . $queueerror->getMessage(),
                    DEBUG_DEVELOPER
                );
            }
        } finally {
            if ($locked) {
                $ps::unlock_profile((int)$profile->id);
            }
        }
    }

    /**
     * Remove an owed grant that can no longer be paid (question gone or replaced, progress reset).
     *
     * @param \stdClass $profile The game profile.
     * @param int $cmid The quiz course-module ID.
     * @param int $qbe The question bank entry the grant was owed for.
     * @param int $slot The slot it was owed at.
     */
    private static function clear_pending(\stdClass $profile, int $cmid, int $qbe, int $slot): void {
        $ps = \local_stackmathgame\local\service\profile_service::class;
        $ps::modify_progress((int)$profile->id, static function (array $progress) use ($ps, $cmid, $qbe, $slot): ?array {
            $changed = false;
            foreach ($ps::node_slots($progress, $cmid) as $key => $entry) {
                $mine = $qbe ? (int)($entry['qbe'] ?? 0) === $qbe : (string)$key === (string)$slot;
                if (is_array($entry) && $mine && !empty($entry['pendinggrant'])) {
                    $progress[$ps::ACTIVITIES][(string)$cmid][$ps::SLOTS][(string)$key]['pendinggrant'] = null;
                    $changed = true;
                }
            }
            return $changed ? $progress : null;
        });
    }

    /**
     * Log a refused grant, with what was refused (issue #24).
     *
     * @param \stdClass $profile The game profile.
     * @param int $quizid The quiz ID.
     * @param int $designid The design ID.
     * @param int $slot The slot.
     * @param array $result The refusal.
     */
    private static function log_refusal(\stdClass $profile, int $quizid, int $designid, int $slot, array $result): void {
        try {
            \local_stackmathgame\external\api::log_event($profile, $quizid, $designid, 'grant_refused', 'bridge.stash', [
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
     */
    private static function write_local_inventory(\stdClass $profile, string $itemkey): void {
        global $DB;

        $record = $DB->get_record(
            'local_stackmathgame_inventory',
            ['profileid' => $profile->id, 'itemkey' => $itemkey]
        );
        $now = time();
        if ($record) {
            $record->quantity = (int)$record->quantity + 1;
            $record->timemodified = $now;
            $DB->update_record('local_stackmathgame_inventory', $record);
        } else {
            $DB->insert_record('local_stackmathgame_inventory', (object)[
                'profileid' => (int)$profile->id,
                'itemkey' => $itemkey,
                'quantity' => 1,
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
