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

namespace local_stackmathgame\task;

use local_stackmathgame\local\integration\stash_bridge;
use local_stackmathgame\local\service\profile_service;

/**
 * Retry a stash grant that failed after its scene was solved (issue #24).
 *
 * The solve itself is never undone; the item it earned is owed. This task grants it through the
 * same once-only ledger as the submission did (stash_bridge::grant_once()), so a grant that
 * succeeded in the meantime - or a second copy of this task - pays nothing. It tries
 * MAX_ATTEMPTS times, a few minutes apart, and then leaves the owed grant recorded in the
 * profile (pendinggrant.gaveup) and in the event log, for an administrator to see.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class retry_stash_grant extends \core\task\adhoc_task {
    /** @var int How often a grant is tried by this task before it is left to an administrator. */
    public const MAX_ATTEMPTS = 5;

    /** @var int Seconds between tries. */
    public const DELAY = 300;

    /**
     * Queue a retry for one scene, unless one is queued already.
     *
     * The task carries the grant's identity (issue #24): the question the scene was solved for and
     * the item that was owed - the block_stash item, or the local inventory key - not only where
     * it was. grant_once() checks all of it again, under the profile's lock, before paying.
     *
     * @param int $profileid The profile.
     * @param int $cmid The quiz course-module ID.
     * @param int $quizid The quiz ID.
     * @param int $slot The slot.
     * @param int $attempt Which try this will be, from 1.
     * @param int $qbe The question bank entry the scene was solved for.
     * @param int $stashitemid The block_stash item owed, 0 for the local inventory.
     * @param string $itemkey The local inventory key owed, '' when a block_stash item is owed.
     * @param string $pendingid The owed note this task is for; '' when no note could be written.
     * @param int $generation When no note could be written: the solve the debt comes from (the
     *     scene's "solvedorder"); a later solve of the scene is another debt (issue #24). Only for
     *     solves from before solve identities.
     * @param string $solveid The identity of the first solve that created the debt (since
     *     2026122200), with the item planned at that solve: the task pays exactly that debt.
     */
    public static function queue(
        int $profileid,
        int $cmid,
        int $quizid,
        int $slot,
        int $attempt = 1,
        int $qbe = 0,
        int $stashitemid = 0,
        string $itemkey = '',
        string $pendingid = '',
        int $generation = 0,
        string $solveid = ''
    ): void {
        $task = new self();
        $task->set_custom_data((object)[
            'profileid' => $profileid,
            'cmid' => $cmid,
            'quizid' => $quizid,
            'slot' => $slot,
            'qbe' => $qbe,
            'stashitemid' => $stashitemid,
            'itemkey' => $itemkey,
            'pendingid' => $pendingid,
            'generation' => $generation,
            'solveid' => $solveid,
            'attempt' => $attempt,
        ]);
        $task->set_next_run_time(time() + self::DELAY);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Try the grant once more.
     *
     * A grant this task pays is announced exactly like one paid at the answer: one
     * stash_item_granted event (stash_bridge::announce()). It changes no score or XP and fires no
     * question event - those belong to the answer, which happened once. A second copy of the task
     * finds the ledger entry and does nothing.
     */
    public function execute() {
        global $DB;

        $data = $this->get_custom_data();
        $profile = $DB->get_record('local_stackmathgame_profile', ['id' => (int)$data->profileid]);
        if (!$profile) {
            // Deleted or reset since: nothing is owed, and nothing is written.
            mtrace('stash grant: profile gone, nothing owed');
            return;
        }
        $qbe = (int)($data->qbe ?? 0);
        $item = (int)($data->stashitemid ?? 0);
        $itemkey = (string)($data->itemkey ?? '');
        // Bound to its note, or - when no note could be written - to the solve that owed it. A task
        // queued before debts had an identity carries neither: it pays only a note of that era
        // (stash_bridge::is_this_debt()).
        $pendingid = (string)($data->pendingid ?? '');
        $generation = (int)($data->generation ?? 0);
        $solveid = (string)($data->solveid ?? '');
        $designid = (int)($DB->get_field('local_stackmathgame', 'designid', ['cmid' => (int)$data->cmid]) ?: 0);
        try {
            $result = stash_bridge::grant_once(
                $profile,
                (int)$data->cmid,
                (int)$data->quizid,
                (int)$data->slot,
                // The local key owed is the one planned again: a changed key is refused, not paid.
                ['qbe' => $qbe] + ($itemkey !== '' ? ['config' => ['stashitemkey' => $itemkey]] : []),
                $qbe,
                $item,
                $itemkey,
                $pendingid,
                $generation,
                true,
                $solveid
            );
            stash_bridge::announce($profile, (int)$data->quizid, $designid, (int)$data->slot, $result, 'task.retry_stash_grant');
            if ($result === null) {
                mtrace('stash grant: already decided');
            } else if (!empty($result['refused'])) {
                // Not paid, and not retried: the scene or its reward is no longer what was owed.
                mtrace('stash grant: refused (' . $result['refused'] . ')');
            } else if (!empty($result['unresolved'])) {
                // Not paid and not dropped: trying again would know no more. See cli/open_rewards.php.
                mtrace('stash grant: kept open (' . $result['unresolved'] . ')');
            } else {
                mtrace('stash grant: granted ' . $result['itemkey']);
            }
        } catch (\Throwable $e) {
            $attempt = (int)$data->attempt;
            if ($attempt < self::MAX_ATTEMPTS) {
                self::queue(
                    (int)$data->profileid,
                    (int)$data->cmid,
                    (int)$data->quizid,
                    (int)$data->slot,
                    $attempt + 1,
                    $qbe,
                    $item,
                    $itemkey,
                    $pendingid,
                    $generation,
                    $solveid
                );
                mtrace('stash grant: failed again (' . $e->getMessage() . '), try ' . ($attempt + 1) . ' queued');
                return;
            }
            $noted = self::note_given_up($data, $qbe, $item, $itemkey, $pendingid, $generation, $e->getMessage());
            \local_stackmathgame\external\api::log_event(
                $profile,
                (int)$data->quizid,
                $designid,
                'grant_failed',
                'task.retry_stash_grant',
                ['cmid' => (int)$data->cmid, 'slot' => (int)$data->slot, 'attempts' => $attempt, 'noted' => $noted]
            );
            mtrace('stash grant: given up after ' . $attempt . ' tries; '
                . ($noted ? 'owed grant left recorded' : 'nothing owed any more'));
        }
    }

    /**
     * Mark an owed grant as given up - only if it is still owed (issue #24, L24a).
     *
     * Decided under the profile's lock on the row as it is then: the scene must still exist with
     * this question, be solved, carry no ledger entry and still owe this very grant: the note's
     * identity must be the one this task was queued for. After a reset, a deletion, a remap, a
     * grant paid by another copy of this task, or a new debt with a note of its own, nothing is
     * written - a note there would be a ghost record of a grant this task does not stand for.
     *
     * @param \stdClass $data The task's data.
     * @param int $qbe The question.
     * @param int $item The block_stash item owed.
     * @param string $itemkey The local inventory key owed.
     * @param string $pendingid The owed note this task was queued for; '' when none could be written.
     * @param int $generation The solve this task was queued for when no note could be written.
     * @param string $error The last error.
     * @return bool True when the note was written.
     */
    private static function note_given_up(
        \stdClass $data,
        int $qbe,
        int $item,
        string $itemkey,
        string $pendingid,
        int $generation,
        string $error
    ): bool {
        $cmid = (int)$data->cmid;
        $slot = (int)$data->slot;
        $solveid = (string)($data->solveid ?? '');
        $written = false;
        // The layout is read inside the lock, not from what this request cached before it.
        \local_stackmathgame\local\service\question_map_service::reset_request_cache($cmid);
        try {
            profile_service::modify_progress(
                (int)$data->profileid,
                static function (array $progress) use (
                    $cmid,
                    $slot,
                    $qbe,
                    $item,
                    $itemkey,
                    $pendingid,
                    $generation,
                    $solveid,
                    $error,
                    &$written
                ): ?array {
                    $sceneslot = profile_service::current_scene_slot($cmid, $slot, $qbe);
                    $scene = $sceneslot === null ? null : (profile_service::scene_slots($progress, $cmid)[$sceneslot] ?? null);
                    if (
                        !is_array($scene) || profile_service::entry_status($scene) !== 'solved'
                            || ($qbe && (int)($scene['qbe'] ?? 0) !== $qbe)
                            || !empty($scene['grants']['stash'])
                            || !stash_bridge::is_this_debt(
                                $scene,
                                ['pendingid' => $pendingid, 'generation' => $generation, 'retry' => true, 'solveid' => $solveid]
                            )
                            // A debt bound to its note needs the note; one bound to its solve has none.
                            || ($generation === 0 && $pendingid !== '' && empty($scene['pendinggrant']))
                            || ($generation === 0 && $solveid === '' && empty($scene['pendinggrant']))
                    ) {
                        return null;
                    }
                    $key = profile_service::scene_entry_key($progress, $cmid, $sceneslot, $qbe);
                    if ($key === null) {
                        return null;
                    }
                    $progress[profile_service::ACTIVITIES][(string)$cmid][profile_service::SLOTS][$key]['pendinggrant'] = [
                        'id' => (string)($scene['pendinggrant']['id'] ?? ''),
                        'generation' => $generation ?: null,
                        'solveid' => $solveid !== '' ? $solveid : null,
                        'qbe' => $qbe,
                        'stashitemid' => $item,
                        'itemkey' => $itemkey,
                        'quantity' => $scene['pendinggrant']['quantity'] ?? null,
                        'bridge' => 'stash',
                        'gaveup' => time(),
                        'error' => \core_text::substr($error, 0, 200),
                    ];
                    $written = true;
                    return $progress;
                }
            );
        } catch (\Throwable $e) {
            mtrace('stash grant: could not note the given-up grant: ' . $e->getMessage());
        }
        return $written;
    }
}
