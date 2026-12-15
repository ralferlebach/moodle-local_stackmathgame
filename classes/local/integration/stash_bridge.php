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
        $stashavailable = availability::has_block_stash();

        if (empty($deltas['firstsolve'])) {
            return ['available' => $stashavailable, 'dispatched' => false, 'stash' => false];
        }

        $cm = get_coursemodule_from_instance('quiz', $quizid, 0, false, IGNORE_MISSING);
        $cmid = $cm ? (int)$cm->id : 0;
        try {
            $result = self::grant_once($profile, $cmid, $quizid, $slot, $slotdata);
        } catch (\Throwable $e) {
            // Nothing was written: the grant and its ledger entry are one transaction. The scene
            // stays solved and the reward is owed - recorded, and retried by a task that checks
            // the ledger first, so it can never be paid twice (issue #24).
            self::record_pending($profile, $cmid, $quizid, $slot, $e->getMessage());
            debugging('local_stackmathgame stash_bridge grant failed, queued for retry: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return ['available' => $stashavailable, 'dispatched' => false, 'stash' => false, 'pending' => true];
        }
        if ($result === null) {
            return ['available' => $stashavailable, 'dispatched' => false, 'stash' => false, 'already' => true];
        }
        if (!empty($result['refused'])) {
            return ['available' => $stashavailable, 'dispatched' => false, 'stash' => false, 'refused' => $result['refused']];
        }
        self::fire_event($profile, $quizid, $designid, $slot, $result['itemkey']);
        return ['available' => $stashavailable, 'dispatched' => true] + $result;
    }

    /**
     * Grant a scene's item exactly once, recording it in the profile in the same transaction.
     *
     * The ledger is progressjson.activities.<cmid>.slots.<slot>.grants.stash. It is checked and
     * written while holding a lock for this one scene of this one profile, and the write to the
     * stash (block_stash or the local inventory) and the ledger entry commit together: either the
     * item was given and the ledger says so, or neither happened. A retry - by the task, or by a
     * second request that raced - finds the ledger entry and grants nothing.
     *
     * @param \stdClass $profile The game profile.
     * @param int $cmid The quiz course-module ID (0 when unknown: no ledger, local fallback only).
     * @param int $quizid The quiz ID.
     * @param int $slot The slot.
     * @param array $slotdata Slot state data.
     * @return array|null The grant (stash, itemkey, stashitemid) or a refusal (refused, stashitemid),
     *     or null when the scene's grant was already decided.
     */
    public static function grant_once(\stdClass $profile, int $cmid, int $quizid, int $slot, array $slotdata): ?array {
        global $DB;

        $lock = \core\lock\lock_config::get_lock_factory('local_stackmathgame_grant')
            ->get_lock('grant' . (int)$profile->id . '_' . $cmid . '_' . $slot, 10);
        if (!$lock) {
            throw new \moodle_exception('err_profilebusy', 'local_stackmathgame');
        }
        try {
            $current = $DB->get_record('local_stackmathgame_profile', ['id' => $profile->id], '*', MUST_EXIST);
            $node = \local_stackmathgame\local\service\profile_service::scene_slots(
                \local_stackmathgame\local\service\profile_service::decode_json_field($current->progressjson),
                $cmid
            )[(string)$slot] ?? [];
            if (is_array($node) && !empty($node['grants']['stash'])) {
                return null;
            }

            $transaction = $DB->start_delegated_transaction();
            $result = null;
            if (availability::has_block_stash()) {
                $stashresult = self::dispatch_to_block_stash($current, $quizid, $slot);
                if ($stashresult !== null) {
                    $result = ['stash' => empty($stashresult['refused'])] + $stashresult;
                }
            }
            if ($result === null) {
                $result = ['stash' => false, 'itemkey' => self::dispatch_to_local_inventory($current, $quizid, $slot, $slotdata)];
            }
            $entry = empty($result['refused'])
                ? ['itemkey' => $result['itemkey'], 'time' => time()]
                : ['refused' => $result['refused'], 'stashitemid' => (int)$result['stashitemid'], 'time' => time()];
            $ledger = ['grants' => ['stash' => $entry], 'pendinggrant' => null];
            \local_stackmathgame\local\service\profile_service::apply_progress((int)$current->id, [
                'progress' => \local_stackmathgame\local\service\profile_service::node_patch($cmid, $slot, $ledger),
            ]);
            $transaction->allow_commit();
            return $result;
        } finally {
            $lock->release();
        }
    }

    /**
     * Record an owed grant and queue its retry.
     *
     * @param \stdClass $profile The game profile.
     * @param int $cmid The quiz course-module ID.
     * @param int $quizid The quiz ID.
     * @param int $slot The slot.
     * @param string $error Why the grant failed.
     */
    private static function record_pending(\stdClass $profile, int $cmid, int $quizid, int $slot, string $error): void {
        if ($cmid <= 0) {
            return;
        }
        try {
            \local_stackmathgame\local\service\profile_service::apply_progress((int)$profile->id, [
                'progress' => \local_stackmathgame\local\service\profile_service::node_patch($cmid, $slot, [
                    'pendinggrant' => ['bridge' => 'stash', 'since' => time(), 'error' => \core_text::substr($error, 0, 200)],
                ]),
            ]);
        } catch (\Throwable $e) {
            // The retry task is queued anyway; it reads the ledger, not this note.
            debugging('local_stackmathgame stash_bridge could not note the owed grant: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
        \local_stackmathgame\task\retry_stash_grant::queue((int)$profile->id, $cmid, $quizid, $slot);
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
     * Award a block_stash item via direct DB writes.
     *
     * Looks up the stashmap for this quiz/slot. Increments block_stash_user_items
     * directly, bypassing the persistent-class API to avoid version incompatibilities.
     *
     * @param \stdClass $profile The game profile.
     * @param int       $quizid  The quiz ID.
     * @param int       $slot    The question slot number.
     * @return array|null Mapping info on success, a refusal (refused, stashitemid) for an item
     *     that is not the course's, null when the slot awards no stash item here.
     */
    private static function dispatch_to_block_stash(
        \stdClass $profile,
        int $quizid,
        int $slot
    ): ?array {
        global $DB;

        // The direction card is the source of truth: a stash reward is per-slot game
        // configuration, and that lives in configjson like every other reward. The legacy
        // local_stackmathgame_stashmap table is still consulted afterwards so sites that already
        // have rows in it keep working; nothing writes new rows to it.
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

        // A failure here is not swallowed: grant_once() rolls the grant back with its ledger
        // entry and the reward is owed and retried, rather than silently replaced by the local
        // inventory fallback - which would give the player a different reward than configured.
        self::award_user_item_direct(
            (int)$profile->userid,
            (int)$mapping->stashitemid,
            (int)$mapping->grantquantity
        );
        return [
            'itemkey' => 'stash_item_' . (int)$mapping->stashitemid,
            'stashitemid' => (int)$mapping->stashitemid,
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

        // Two scenes rewarding the same item, solved at the same moment, both read the row and
        // both wrote "read + quantity": one grant was lost (issue #24). One writer per item and
        // user at a time.
        $lock = \core\lock\lock_config::get_lock_factory('local_stackmathgame_grant')
            ->get_lock('stashitem' . $userid . '_' . $itemid, 10);
        if (!$lock) {
            throw new \moodle_exception('err_profilebusy', 'local_stackmathgame');
        }
        try {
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
        } finally {
            $lock->release();
        }
    }

    /**
     * Write a local inventory record as fallback.
     *
     * @param \stdClass $profile  The game profile.
     * @param int       $quizid   The quiz ID.
     * @param int       $slot     The question slot.
     * @param array     $slotdata Slot state data.
     * @return string The itemkey used.
     */
    private static function dispatch_to_local_inventory(
        \stdClass $profile,
        int $quizid,
        int $slot,
        array $slotdata
    ): string {
        global $DB;

        // The default key names the quiz as well as the slot (issue #22): a profile serves every
        // quiz of its label, and slot 3 of two quizzes are two different scenes.
        $default = 'smg_q' . $quizid . '_slot_' . $slot;
        $progresscfg = (array)($slotdata['config'] ?? []);
        $itemkey = (string)($progresscfg['stashitemkey'] ?? $default);
        if ($itemkey === '') {
            $itemkey = $default;
        }

        // Several scenes may share an item key: one writer per key and profile at a time.
        $lock = \core\lock\lock_config::get_lock_factory('local_stackmathgame_grant')
            ->get_lock('inventory' . (int)$profile->id . '_' . sha1($itemkey), 10);
        if (!$lock) {
            throw new \moodle_exception('err_profilebusy', 'local_stackmathgame');
        }
        try {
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
        } finally {
            $lock->release();
        }

        return $itemkey;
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
