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
     * the item that was owed, not only where it was. grant_once() checks both again before paying.
     *
     * @param int $profileid The profile.
     * @param int $cmid The quiz course-module ID.
     * @param int $quizid The quiz ID.
     * @param int $slot The slot.
     * @param int $attempt Which try this will be, from 1.
     * @param int $qbe The question bank entry the scene was solved for.
     * @param int $stashitemid The block_stash item owed, 0 for the local inventory.
     */
    public static function queue(
        int $profileid,
        int $cmid,
        int $quizid,
        int $slot,
        int $attempt = 1,
        int $qbe = 0,
        int $stashitemid = 0
    ): void {
        $task = new self();
        $task->set_custom_data((object)[
            'profileid' => $profileid,
            'cmid' => $cmid,
            'quizid' => $quizid,
            'slot' => $slot,
            'qbe' => $qbe,
            'stashitemid' => $stashitemid,
            'attempt' => $attempt,
        ]);
        $task->set_next_run_time(time() + self::DELAY);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Try the grant once more.
     */
    public function execute() {
        global $DB;

        $data = $this->get_custom_data();
        $profile = $DB->get_record('local_stackmathgame_profile', ['id' => (int)$data->profileid]);
        if (!$profile) {
            return;
        }
        $qbe = (int)($data->qbe ?? 0);
        $item = (int)($data->stashitemid ?? 0);
        try {
            $result = stash_bridge::grant_once(
                $profile,
                (int)$data->cmid,
                (int)$data->quizid,
                (int)$data->slot,
                ['qbe' => $qbe],
                $qbe,
                $item
            );
            if ($result === null) {
                mtrace('stash grant: already granted');
            } else if (!empty($result['refused'])) {
                // Not paid, and not retried: the scene or its reward is no longer what was owed.
                \local_stackmathgame\external\api::log_event(
                    $profile,
                    (int)$data->quizid,
                    0,
                    'grant_refused',
                    'task.retry_stash_grant',
                    ['cmid' => (int)$data->cmid, 'slot' => (int)$data->slot, 'qbe' => $qbe,
                        'stashitemid' => (int)($result['stashitemid'] ?? 0), 'reason' => (string)$result['refused']]
                );
                mtrace('stash grant: refused (' . $result['refused'] . ')');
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
                    $item
                );
                mtrace('stash grant: failed again (' . $e->getMessage() . '), try ' . ($attempt + 1) . ' queued');
                return;
            }
            $key = profile_service::scene_storage_key(
                profile_service::decode_json_field($profile->progressjson),
                (int)$data->cmid,
                (int)$data->slot,
                $qbe
            );
            profile_service::apply_progress((int)$profile->id, [
                'progress' => profile_service::node_patch((int)$data->cmid, (int)$key, [
                    'pendinggrant' => [
                        'qbe' => $qbe,
                        'stashitemid' => $item,
                        'bridge' => 'stash',
                        'gaveup' => time(),
                        'error' => \core_text::substr($e->getMessage(), 0, 200),
                    ],
                ]),
            ]);
            \local_stackmathgame\external\api::log_event(
                $profile,
                (int)$data->quizid,
                0,
                'grant_failed',
                'task.retry_stash_grant',
                ['cmid' => (int)$data->cmid, 'slot' => (int)$data->slot, 'attempts' => $attempt]
            );
            mtrace('stash grant: given up after ' . $attempt . ' tries; owed grant left recorded');
        }
    }
}
