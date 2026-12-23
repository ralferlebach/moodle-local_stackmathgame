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
 * External function: submit_answer.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_stackmathgame\external;

use local_stackmathgame\local\service\navigation_resolver;

/**
 * Process a game-side answer submission and return updated attempt metadata.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class submit_answer extends \core_external\external_api {
    /** @var \Closure|null Unit tests only: runs right after the question engine stored the answer. */
    public static ?\Closure $afterqesaved = null;

    /**
     * Describe input parameters.
     *
     * @return \core_external\external_function_parameters
     */
    public static function execute_parameters(): \core_external\external_function_parameters {
        return new \core_external\external_function_parameters([
            'attemptid' => new \core_external\external_value(PARAM_INT, 'Quiz attempt id'),
            'slot'      => new \core_external\external_value(PARAM_INT, 'Question slot'),
            'answers'   => new \core_external\external_multiple_structure(
                new \core_external\external_single_structure([
                    'name'  => new \core_external\external_value(PARAM_RAW_TRIMMED, 'Input name'),
                    'value' => new \core_external\external_value(PARAM_RAW, 'Input value'),
                ])
            ),
        ]);
    }

    /**
     * Execute the function.
     *
     * @param int   $attemptid The quiz attempt ID.
     * @param int   $slot      The question slot.
     * @param array $answers   Array of name/value pairs.
     * @return array The submission result.
     */
    public static function execute(int $attemptid, int $slot, array $answers): array {
        global $CFG, $DB, $USER;

        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        // The session key protects browser-originated POSTs against cross-site request forgery.
        // A web-service call authenticates with a token and carries no cookie session, so there
        // is nothing to forge against - and requiring it there makes the endpoint unusable over
        // REST.
        if (!defined('WS_SERVER') || !WS_SERVER) {
            require_sesskey();
        }

        $attemptobj = \mod_quiz\quiz_attempt::create($attemptid);
        $cm         = $attemptobj->get_cm();
        $context    = \context_module::instance((int)$cm->id);
        self::validate_context($context);
        // The user's own running attempt, and a slot on offer to them: an answer to a hidden
        // alternative or to a classmate's attempt is refused before anything is processed. The
        // same guard protects the read endpoint (issue #6).
        \local_stackmathgame\local\service\attempt_guard::require_playable_slot($attemptobj, (int)$slot);
        $quizid  = (int)$attemptobj->get_quizid();

        // Use cmid as source of truth for config lookup (patch 2026032827).
        $config  = \local_stackmathgame\game\quiz_configurator::ensure_default((int)$cm->id);
        $profile = \local_stackmathgame\local\service\profile_service::get_or_create_for_quiz(
            (int)$USER->id,
            $quizid
        );
        $design  = \local_stackmathgame\game\theme_manager::get_theme((int)$config->designid);

        $flatpayload = [];
        foreach ($answers as $answer) {
            $name = (string)($answer['name'] ?? '');
            // The session key is a credential, not an answer. The request itself is protected by
            // require_sesskey() above, which reads the key from the request parameters; a copy
            // inside the answers is never needed, and keeping one here would put it into the
            // event log.
            if ($name === '' || $name === 'sesskey') {
                continue;
            }
            $flatpayload[$name] = (string)($answer['value'] ?? '');
        }
        if (!isset($flatpayload['slots'])) {
            $flatpayload['slots'] = (string)$slot;
        }
        if (!isset($flatpayload['attempt'])) {
            $flatpayload['attempt'] = (string)$attemptid;
        }
        // A bare "-submit" is the quiz-wide button, not the per-question one. The question engine
        // looks for the behaviour field of THIS question attempt - q{usageid}:{slot}_-submit -
        // and without it the answer is saved but never graded: the attempt stays in "todo", no
        // mark is produced, and the game therefore never rewards anything or opens the next
        // scene. The response still said "processed", which is why it looked like a scoring bug
        // rather than a missing field.
        $qasubmit = $attemptobj->get_question_attempt($slot);
        $submitfield = $qasubmit->get_behaviour_field_name('submit');
        $flatpayload[$submitfield] = '1';
        $flatpayload['-submit'] = '1';

        $processed = false;
        // Whether the question engine stored this answer (issue #5, re-audit 21.12.): the game may
        // still refuse to count it afterwards (a busy or changed scene), and then the answer is in the
        // attempt all the same - a native resubmission would send it a second time.
        $qesaved = false;
        $failurereason = '';
        $firstsolve = false;
        $wassolved = false;
        $message   = get_string('submitansweraccepted', 'local_stackmathgame');

        try {
            // Processed directly rather than through mod_quiz_external::process_attempt().
            // That route rebuilds $_POST and hands the question engine a request it never
            // received: the answer is stored, but no behaviour action fires, so the attempt
            // stays in "todo" with no mark - nothing graded, nothing rewarded, no scene
            // unlocked, while the endpoint would still report "processed".
            //
            // process_submitted_actions() takes the data per slot with unprefixed field names,
            // which is also what makes the intent explicit: this call submits THIS slot.
            $prefix = $qasubmit->get_field_prefix();
            $slotdata = [];
            foreach ($flatpayload as $name => $value) {
                if (strpos((string)$name, $prefix) === 0) {
                    $slotdata[substr((string)$name, strlen($prefix))] = $value;
                }
            }
            $slotdata['-submit'] = '1';

            $attemptobj->process_submitted_actions(time(), false, [$slot => $slotdata]);
            $qesaved = true;
            \local_stackmathgame\local\testing\race_barrier::reach('submit_after_qe_saved');
            if (self::$afterqesaved !== null && defined('PHPUNIT_TEST') && PHPUNIT_TEST) {
                // A refusal right after the question engine stored the answer (unit tests only).
                (self::$afterqesaved)();
            }
            $processed = true;
            $message   = get_string('submitanswerprocessed', 'local_stackmathgame');
        } catch (\Throwable $e) {
            // The player gets a stable, translatable sentence; the detail goes to the event log
            // and the developer debug channel. Concatenating an exception message into a
            // user-facing string leaked internals and produced a different text every time,
            // which no test could assert against.
            $processed = false;
            $failurereason = $e->getMessage();
            $message   = get_string('submitanswerfallback', 'local_stackmathgame');
            debugging(
                'local_stackmathgame submit failed: ' . $failurereason,
                DEBUG_DEVELOPER
            );
        }

        $attemptobj    = \mod_quiz\quiz_attempt::create($attemptid);
        $qa            = $attemptobj->get_question_attempt($slot);
        // States including question_state_todo which has no get_name().
        $state = (string)$qa->get_state();
        // The mark, not the state name, says whether the scene was solved: under
        // adaptivemultipart a correct answer during an attempt sits in "complete", never in
        // "gradedright". And it must be the UNPENALISED mark - see raw_fraction().
        $fraction = self::raw_fraction($qa);
        $feedbackhtml  = '';
        // The game identity of this submission is the question the attempt holds in this slot,
        // placed where that question sits in the quiz today (issue #22). An attempt started before
        // the teacher reordered, replaced or removed questions keeps its own layout, so its slot
        // number alone could name another question's scene - and pay that scene's reward.
        $qbe = (int)($qa->get_question(false)->questionbankentryid ?? 0);
        $sceneslot = \local_stackmathgame\local\service\profile_service::current_scene_slot((int)$cm->id, $slot, $qbe);
        $previousstate = $sceneslot === null ? '' : \local_stackmathgame\local\service\profile_service::get_slot_state(
            $profile,
            $sceneslot,
            (int)$cm->id
        );
        $scoredelta = 0;
        $xpdelta    = 0;
        $cannext    = false;

        // The reward is granted at most once per solved scene, and that has to hold for
        // genuinely parallel requests. A read of the previous state followed by a write of the
        // new one is a read-modify-write: two simultaneous submissions of the same correct
        // answer both read "not yet solved" and both pay out. A single PHP process can never
        // show this - it reads and writes in one database session and always sees its own
        // earlier write - so the guard is a cross-process lock, and the proof lives in
        // tests/load/stackmathgame-capacity-race.js.
        $lockfactory = \core\lock\lock_config::get_lock_factory('local_stackmathgame_reward');
        // The scene's identity is the activity and the question (issue #22): slot 3 of one quiz and
        // slot 3 of another quiz of the same label are different scenes and must not wait for each
        // other. An alternatives page is one node (issue #9): its variants share one lock, named by
        // the node's members rather than by its page number, so a reorder of pages does not split it.
        $group = $sceneslot === null ? null
            : \local_stackmathgame\local\service\page_group_resolver::alternatives_group((int)$cm->id, $sceneslot);
        $lockkey = $group ? '_node' . sha1(implode(',', $group['identity']))
            : ($qbe ? '_q' . $qbe : '_slot' . ($sceneslot ?? $slot));
        $lock = $lockfactory->get_lock('profile' . (int)$profile->id . '_cm' . (int)$cm->id . $lockkey, 10);
        if (!$lock) {
            // Losing the race is a refusal, not an error: another request is already awarding
            // this scene, and awarding it twice is exactly what must not happen.
            $processed = false;
            $message = get_string('submitanswerbusy', 'local_stackmathgame');
        }

        // Read, decide and write under the profile's lock as well (issue #22, AK05). The scene lock
        // keeps two answers to the same scene apart; it does not keep this request's read apart
        // from another writer of the same profile - an answer to another scene, the stash ledger, a
        // retry or a reset. Scene writes computed from a read taken before that writer committed,
        // stored afterwards, put back what it had just changed. Lock order: scene/node lock, then
        // the profile lock. The bridges run after the profile lock is released, because they take
        // grant -> item -> profile themselves (issue #24).
        $ps = \local_stackmathgame\local\service\profile_service::class;
        $profilelocked = false;
        // The profile the locks were taken for. Its ID is fixed here and is the one released at the
        // end, whatever is read later: a reset, a deletion or a changed label can make the profile
        // of this quiz another row meanwhile, and the request must neither write that row under a
        // lock it does not hold nor release a lock it never took (issue #22, L22c).
        $lockedprofileid = (int)$profile->id;
        $profilegone = false;
        if ($processed && $sceneslot !== null) {
            try {
                \local_stackmathgame\local\testing\race_barrier::reach('submit_before_profile_lock');
                $ps::lock_profile($lockedprofileid);
                $profilelocked = true;
            } catch (\moodle_exception $busy) {
                $processed = false;
                $message = get_string('submitanswerbusy', 'local_stackmathgame');
            }
        }

        if ($processed && $sceneslot === null) {
            // The quiz no longer has this question: the answer counts for the attempt, but there is
            // no scene left to progress or to reward - nothing is written for a question that is
            // gone, so it cannot come back as ghost progress either.
            $cannext = (bool)\local_stackmathgame\local\service\profile_service::calculate_submit_deltas(
                '',
                $state,
                null,
                $fraction,
                null
            )['solved'];
        }
        if ($processed && $sceneslot !== null) {
            try {
                // Re-read inside the locks. The value fetched before them may already be stale,
                // and acting on it is the whole bug. Read by the locked ID, never created anew, and
                // checked to be still this player's profile for this quiz's label; the scene and its
                // node are resolved again from the quiz as it is now and must still be the ones the
                // scene lock was taken for. Otherwise nothing is written: the answer is saved in the
                // attempt either way, and the next submission starts from the new state.
                \local_stackmathgame\local\service\question_map_service::reset_request_cache((int)$cm->id);
                $locked = $DB->get_record('local_stackmathgame_profile', ['id' => $lockedprofileid]);
                $labelnow = (int)$DB->get_field('local_stackmathgame', 'labelid', ['cmid' => (int)$cm->id]);
                $scenenow = $ps::current_scene_slot((int)$cm->id, $slot, $qbe);
                $groupnow = $scenenow === null ? null
                    : \local_stackmathgame\local\service\page_group_resolver::alternatives_group((int)$cm->id, $scenenow);
                $keynow = $groupnow ? '_node' . sha1(implode(',', $groupnow['identity']))
                    : ($qbe ? '_q' . $qbe : '_slot' . ($scenenow ?? $slot));
                if (
                    !$locked || (int)$locked->userid !== (int)$USER->id || (int)$locked->labelid !== $labelnow
                        || $scenenow !== $sceneslot || $keynow !== $lockkey
                ) {
                    throw new \local_stackmathgame\local\service\stale_submit_exception();
                }
                $profile = $locked;
                $progress = $ps::decode_json_field($profile->progressjson ?? '{}');
                // Only the entry earned for the question now in this slot counts (issue #22).
                $slots = $ps::scene_slots($progress, (int)$cm->id);
                $rawslots = $ps::node_slots($progress, (int)$cm->id);
                $slotkey = (string)$sceneslot;
                // The scene's own entry, wherever it is stored: after a reorder it may still sit
                // under the slot number the question had before (issue #22).
                $scene = isset($slots[$slotkey]) && is_array($slots[$slotkey]) ? $slots[$slotkey] : [];
                $previousstate = $ps::get_slot_state($profile, $sceneslot, (int)$cm->id);
                $slotconfig = \local_stackmathgame\local\service\flow_service::get_slot_config(
                    (int)$cm->id,
                    $sceneslot
                );
                $previousfraction = $ps::get_slot_fraction($profile, $sceneslot, (int)$cm->id);
                // Read from the stored entry rather than from a local variable built later in this
                // function: the flag has to reflect the state before this submission.
                $wassolved = $ps::is_slot_solved($profile, $sceneslot, (int)$cm->id);
                $deltas = $ps::calculate_submit_deltas(
                    $previousstate,
                    $state,
                    $slotconfig,
                    $fraction,
                    $previousfraction
                );
                $scoredelta = (int)$deltas['score'];
                $xpdelta    = (int)$deltas['xp'];
                $cannext    = (bool)$deltas['solved'];
                // A separate, unambiguous event. cannext means "navigation is allowed" and stays
                // true for every later correct submission of an already solved scene - so a
                // client that treats it as a reward event grants the reward again each time.
                // firstsolve is true exactly once per scene: on the submission that solved it.
                $firstsolve = $cannext && !$wassolved;
                $paid = null;
                if ($group) {
                    // An alternatives page is one node (issue #9): it pays by its own card and its
                    // `pick` positions - partial credit, full solves and repeats on any of its
                    // variants together - never per variant, and never by switching variant.
                    $settled = \local_stackmathgame\local\service\group_policy::settle(
                        $slots,
                        $group,
                        $sceneslot,
                        $fraction,
                        \local_stackmathgame\local\service\flow_service::get_slot_config((int)$cm->id, $group['slots'][0])
                    );
                    $scoredelta = $settled['score'];
                    $xpdelta = $settled['xp'];
                    $firstsolve = $settled['firstsolve'];
                    $paid = $settled['paid'];
                }

                $slotpayload = array_merge($scene, [
                    'state'         => $state,
                    // The best mark reached so far, which is what get_slot_fraction() reads back
                    // on the next submission. Without it every repeat of a solved question looked
                    // like a first solve and paid out again - the exact reward farming the lock
                    // above is meant to prevent.
                    'fraction'      => max(
                        (float)($scene['fraction'] ?? 0.0),
                        $fraction === null ? 0.0 : (float)$fraction
                    ),
                    'attempts'      => (int)($scene['attempts'] ?? 0) + 1,
                    'solved'        => $cannext ? 1 : 0,
                    'lastsubmitted' => time(),
                    // The question this scene's progress belongs to; scene_slots() compares it.
                    'qbe'           => $qbe,
                ]);
                if ($paid !== null) {
                    // What this variant has been paid, for the node's later submissions (issue #9).
                    $slotpayload['paid'] = $paid;
                }
                $tameseq = null;
                if ($cannext && !$wassolved) {
                    // When the scene was solved, for the order companions join the hero in
                    // (issue #30): set once, on the scene's first solve, and never moved by repeats -
                    // in milliseconds, so two scenes solved within one second keep their order. The
                    // machine the encounter showed is fixed with it, so a reorder of the quiz moves
                    // the encounter with its question and does not change what it was.
                    $slotpayload['solvedat'] = time();
                    $slotpayload['solvedorder'] = (int)round(microtime(true) * 1000);
                    // The acquisition order itself, not a clock reading: one counter per profile,
                    // taken and written under the profile's lock, so no two first solves share a
                    // number and none is inferred later from a slot or a timestamp (issue #30).
                    $tameseq = (int)($progress['tameseq'] ?? 0) + 1;
                    $slotpayload['tameseq'] = $tameseq;
                    // The identity of this first solve and the reward planned for it now, written
                    // with it (issue #24, re-audit 22.12.2026): the grant, an owed note, the
                    // fallback task and every retry are bound to exactly this, so a reset and a new
                    // solve is another debt, and a reward changed later is not paid for this one.
                    $slotpayload['solveid'] = bin2hex(random_bytes(8));
                    $slotpayload['rewardplan'] = \local_stackmathgame\local\integration\stash_bridge::planned_reward(
                        $profile,
                        $quizid,
                        $sceneslot,
                        ['config' => []]
                    );
                    $mechanics = \local_stackmathgame\local\service\companion_service::mechanics_for((int)$cm->id);
                    if ($mechanics) {
                        $slotpayload['machine'] = (string)\local_stackmathgame\local\service\companion_service::machine_for_slot(
                            $sceneslot,
                            $mechanics
                        );
                    }
                }
                // Written as whole entries, not merged into what the key holds: the key may hold
                // another question's entry, and merging would hand that question's grant record
                // and owed grant to this one.
                // Every scene of the activity is put under its own slot in one plan from this one
                // snapshot (issue #22): a reorder that is a permutation moves as a whole, and no
                // entry is written over another scene's entry that has not moved yet.
                $owners = $ps::scene_keys($progress, (int)$cm->id);
                $scenewrites = $ps::scene_layout_plan($progress, (int)$cm->id);
                $stale = $rawslots[$slotkey] ?? null;
                if ($stale !== null && !in_array($slotkey, $owners, true)) {
                    // Nobody's entry: a question that is gone, a draw the pool no longer holds, or
                    // an old entry without its question. What it was is kept for tracing.
                    $slotpayload['replaced'] = $ps::replaced_trace($stale);
                }
                $scenewrites[$slotkey] = $slotpayload;
                \local_stackmathgame\local\testing\race_barrier::reach('submit_before_write');
                $profile = $ps::apply_progress_holding_lock(
                    $lockedprofileid,
                    [
                        'progress'   => $tameseq !== null ? ['tameseq' => $tameseq] : [],
                        'quizid'     => $quizid,
                        'designid'   => (int)$config->designid,
                        'scoredelta' => $scoredelta,
                        'xpdelta'    => $xpdelta,
                        'scenes'     => [(string)$cm->id => $scenewrites],
                        'stats'      => [
                            'lastsubmit' => time(),
                            'laststate'  => $state,
                            'lastslot'   => $sceneslot,
                        ],
                    ]
                );

                // The scene is written and committed; the bridges take their own locks.
                $ps::unlock_profile($lockedprofileid);
                $profilelocked = false;
                try {
                    \local_stackmathgame\local\integration\bridge_dispatcher::on_answer_result(
                        $profile,
                        $quizid,
                        (int)$config->designid,
                        $sceneslot,
                        [
                        'state' => $state,
                        'questionid' => (int)$qa->get_question()->id,
                        'qbe' => $qbe,
                        'config' => [],
                        // The first solve's own binding; empty on a repeat, which pays nothing.
                        'solveid' => $firstsolve ? (string)($slotpayload['solveid'] ?? '') : '',
                        'rewardplan' => $firstsolve ? (array)($slotpayload['rewardplan'] ?? []) : [],
                        ],
                        [
                        'score' => $scoredelta,
                        'xp' => $xpdelta,
                        'solved' => $cannext,
                        // The only flag a bridge may reward on: true on exactly one submission
                        // per scene (issue #24).
                        'firstsolve' => $firstsolve,
                        ]
                    );
                } catch (\Throwable $bridgeerr) {
                    debugging(
                        'local_stackmathgame bridge dispatch failed: ' . $bridgeerr->getMessage(),
                        DEBUG_DEVELOPER
                    );
                }
            } catch (\local_stackmathgame\local\service\stale_submit_exception $changed) {
                // Nothing written: the scene, the node or the profile changed under this request.
                $processed = false;
                $cannext = false;
                $scoredelta = 0;
                $xpdelta = 0;
                $message = get_string('submitanswerchanged', 'local_stackmathgame');
                $failurereason = 'changed while waiting for the locks';
                $current = $DB->get_record('local_stackmathgame_profile', ['id' => $lockedprofileid]);
                // A deleted profile gets no log line either: that would be new data about a player
                // whose data was just deleted.
                $profilegone = !$current;
                $profile = $current ?: $profile;
            } finally {
                // Released in a finally block: an exception between taking the lock and here
                // would otherwise hold it until it times out, and every further submission on
                // this scene would be refused for no visible reason. Always the ID it was taken for.
                if ($profilelocked) {
                    $ps::unlock_profile($lockedprofileid);
                }
                $lock->release();
            }
        } else if ($lock) {
            $lock->release();
        }

        if (!$profilegone) {
            api::log_event(
                $profile,
                $quizid,
                (int)$config->designid,
                'answer_submitted',
                'external.submit_answer',
                [
                    'attemptid'     => $attemptid,
                    'slot'          => $slot,
                    // The scene the answer was stored for, when it is not the quiz slot (a reorder
                    // during the attempt): the record the scene attribution reads (issue #22).
                    'sceneslot'     => $sceneslot,
                    // A positive list, not the request: only this question's own response fields
                    // and its sequence check, keyed by name. Everything else the browser sent - the
                    // session key above all, but also page bookkeeping - stays out of the log.
                    'answers'       => self::diagnostic_answers($qa, $flatpayload),
                    'questionid'    => (int)$qa->get_question()->id,
                    'processed'     => $processed,
                    'previousstate' => $previousstate,
                    'state'         => $state,
                    'failurereason' => $failurereason,
                    'scoredelta'    => $scoredelta,
                    'xpdelta'       => $xpdelta,
                ],
                count($answers),
                $state
            );
        }

        $outcome = navigation_resolver::outcome_for($state, $fraction, $cannext);

        return [
            // No catch-all "accepted": it would read like success for a failed submit too.
            // A submission that was not processed is a refusal, and the client has to be able to
            // tell the difference without parsing a message.
            'status'        => $processed ? 'processed' : 'notprocessed',
            'processed'     => $processed,
            // An explicit instruction rather than something for the client to infer: when the
            // pageless path could not store the answer, the browser falls back to the ordinary
            // quiz page instead of pretending the answer landed. Only then: an answer the question
            // engine stored and the game then refused to count (busy, changed meanwhile) is in the
            // attempt - sent natively it would be submitted twice; the client shows the stored state
            // instead (qesaved, issue #5).
            'requiresnativefallback' => !$processed && !$qesaved,
            'qesaved'       => $qesaved,
            'attemptid'     => $attemptid,
            'quizid'        => $quizid,
            'slot'          => $slot,
            'questionid'    => (int)$qa->get_question()->id,
            'state'         => $state,
            'sequencecheck' => (int)$qa->get_sequence_check_count(),
            'answers'       => array_values(array_map(
                static function (array $answer): array {
                    return [
                        'name'  => (string)$answer['name'],
                        'value' => (string)$answer['value'],
                    ];
                },
                array_filter($answers, static function (array $answer): bool {
                    return (string)($answer['name'] ?? '') !== 'sesskey';
                })
            )),
            'inputnames'    => api::answer_input_names($qa),
            'previousstate' => $previousstate,
            'message'       => $message,
            'profile'       => api::export_profile($profile, (int)$cm->id),
            'design'        => api::export_design($design),
            'feedbackhtml'  => $feedbackhtml,
            'scoredelta'    => $scoredelta,
            'xpdelta'       => $xpdelta,
            'canretry'      => true,
            'cannext'       => $cannext,
            'firstsolve'    => $firstsolve,
            // Resolved here, once, from the same branch_resolver the rest of the server uses.
            // A client re-reading configjson would reach its own conclusion, and could leave
            // `linear` - the default every auto-created slot gets - with no way forward.
            // The outcome the branching was resolved for. The client hands it to the prefetch,
            // so both decide the same way; an outcome rebuilt from cannext could never reach a
            // "complete" rule (issue #2).
            'outcome'       => $outcome,
            'navigation'    => navigation_resolver::resolve(
                (int)$cm->id,
                $quizid,
                $slot,
                $outcome,
                $profile,
                $attemptid
            ),
        ];
    }

    /**
     * Reduce a submitted payload to the fields worth keeping for diagnosis.
     *
     * The event log keeps what a teacher or developer needs to understand a submission: the
     * question's own response fields (with STACK's validation echoes) and the sequence check. It is
     * a positive list on purpose: logging the whole request would put the session key into the
     * database next to the answer, and a negative list would have to be extended every time a
     * client sends something new.
     *
     * @param \question_attempt $qa The question attempt that was submitted.
     * @param array $flatpayload The submitted fields, prefixed name => value.
     * @return array Unprefixed field name => value, only for allowed fields.
     */
    public static function diagnostic_answers(\question_attempt $qa, array $flatpayload): array {
        $prefix = $qa->get_field_prefix();
        $allowed = [];
        // What the question type itself declares as its response, plus the input names the game
        // reports elsewhere - for STACK the two agree; for other types the first is the one known
        // before an answer exists.
        $inputs = array_merge(
            array_map('strval', array_keys((array)$qa->get_question()->get_expected_data())),
            api::answer_input_names($qa)
        );
        foreach (array_unique($inputs) as $input) {
            $allowed[$input] = true;
            // STACK echoes the validated form of each input; it says what was actually graded.
            $allowed[$input . '_val'] = true;
        }
        $allowed[':sequencecheck'] = true;

        $result = [];
        foreach ($flatpayload as $name => $value) {
            $name = (string)$name;
            if (strpos($name, $prefix) !== 0) {
                continue;
            }
            $field = substr($name, strlen($prefix));
            if (isset($allowed[$field])) {
                $result[$field] = (string)$value;
            }
        }
        return $result;
    }

    /**
     * Return the unpenalised mark of a question attempt, 0..1 (see answer_mark).
     *
     * @param \question_attempt $qa The question attempt.
     * @return float|null The mark, or null when the question has not been graded.
     */
    private static function raw_fraction(\question_attempt $qa): ?float {
        return \local_stackmathgame\local\service\answer_mark::raw_fraction($qa);
    }

    /**
     * Describe return values.
     *
     * @return \core_external\external_single_structure
     */
    public static function execute_returns(): \core_external\external_single_structure {
        return new \core_external\external_single_structure([
            'status'        => new \core_external\external_value(PARAM_TEXT, 'Execution status'),
            'processed'     => new \core_external\external_value(PARAM_BOOL, 'Whether processing succeeded'),
            'requiresnativefallback' => new \core_external\external_value(
                PARAM_BOOL,
                'True when the client must reload the ordinary quiz page instead of continuing'
            ),
            'qesaved' => new \core_external\external_value(
                PARAM_BOOL,
                'Whether the question engine stored the answer, also when the game did not count it'
            ),
            'attemptid'     => new \core_external\external_value(PARAM_INT, 'Quiz attempt id'),
            'quizid'        => new \core_external\external_value(PARAM_INT, 'Quiz id'),
            'slot'          => new \core_external\external_value(PARAM_INT, 'Question slot'),
            'questionid'    => new \core_external\external_value(PARAM_INT, 'Question id'),
            'state'         => new \core_external\external_value(PARAM_TEXT, 'Current question state'),
            'sequencecheck' => new \core_external\external_value(PARAM_INT, 'Sequence check count'),
            'answers'       => new \core_external\external_multiple_structure(
                new \core_external\external_single_structure([
                    'name'  => new \core_external\external_value(PARAM_RAW_TRIMMED, 'Input name'),
                    'value' => new \core_external\external_value(PARAM_RAW, 'Input value'),
                ])
            ),
            'inputnames'    => new \core_external\external_multiple_structure(
                new \core_external\external_value(PARAM_RAW_TRIMMED, 'Known question input name')
            ),
            'previousstate' => new \core_external\external_value(PARAM_TEXT, 'Previous profile-tracked question state'),
            'message'       => new \core_external\external_value(PARAM_TEXT, 'Human-readable message'),
            'profile'       => get_quiz_config::profile_structure(),
            'design'        => get_quiz_config::design_structure(),
            'feedbackhtml'  => new \core_external\external_value(PARAM_RAW, 'Reserved feedback html channel'),
            'scoredelta'    => new \core_external\external_value(PARAM_INT, 'Score delta'),
            'xpdelta'       => new \core_external\external_value(PARAM_INT, 'XP delta'),
            'canretry'      => new \core_external\external_value(PARAM_BOOL, 'Whether retry remains possible'),
            'outcome'       => new \core_external\external_value(
                PARAM_ALPHA,
                'Branching outcome of this submission: gradedright, gradedwrong or complete',
                VALUE_DEFAULT,
                'gradedwrong'
            ),
            'cannext'       => new \core_external\external_value(PARAM_BOOL, 'Whether frontend may advance immediately'),
            'firstsolve'    => new \core_external\external_value(
                PARAM_BOOL,
                'True only on the submission that solved this scene for the first time. Use this '
                    . 'for one-off rewards; cannext stays true on every later correct answer.'
            ),
            'navigation'    => navigation_resolver::external_structure(),
        ]);
    }
}
