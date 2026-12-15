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

namespace local_stackmathgame\local\service;

/**
 * The one check every runtime endpoint makes before it touches a question attempt (issue #6).
 *
 * The write endpoint (submit_answer) and the read endpoint (get_question_fragment) both call
 * this rather than carrying their own copies: two copies of a security check drift apart and are
 * two places to forget the next condition.
 *
 * What it guarantees, in this order:
 *  1. the user may play in the activity (local/stackmathgame:play in the module context), and
 *     the game is switched on there;
 *  2. the attempt is the user's own, and an ordinary one, not a preview made for someone else;
 *  3. the attempt is still running - a finished one is reviewed through Moodle's review page,
 *     which applies the quiz's review options;
 *  4. the slot belongs to the attempt;
 *  5. the slot is on offer to this player: a hidden alternative or a quest stage not yet reached
 *     is refused, or its question could be read or answered ahead by asking for its number.
 *
 * Validating the context (external_api::validate_context()) stays with the endpoint, which is
 * where Moodle's external API expects it; this class assumes it has been done.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class attempt_guard {
    /**
     * Refuse anything but the current user's running attempt and a slot on offer to them.
     *
     * @param \mod_quiz\quiz_attempt $attemptobj The attempt.
     * @param int $slot The slot asked for.
     * @return \stdClass The player's profile for the quiz, read while checking.
     * @throws \moodle_exception When any of the guarantees does not hold.
     */
    public static function require_playable_slot(\mod_quiz\quiz_attempt $attemptobj, int $slot): \stdClass {
        global $USER;

        $cm = $attemptobj->get_cm();
        $context = \context_module::instance((int)$cm->id);
        require_capability('local/stackmathgame:play', $context);
        // A game that is off pays nothing and stores nothing (issue #21, AK04); the quiz itself
        // still runs through Moodle's own pages.
        $config = \local_stackmathgame\game\quiz_configurator::get_plugin_config((int)$cm->id);
        if (!$config || empty($config->enabled)) {
            throw new \moodle_exception('err_gamedisabled', 'local_stackmathgame');
        }
        // Switched on is not enough: a game whose prerequisites fail is not shown to anyone, so
        // it must not take answers or pay for them either.
        if (!\local_stackmathgame\game\quiz_configurator::is_running((int)$cm->id, $config)) {
            throw new \moodle_exception('err_gamenotplayable', 'local_stackmathgame');
        }

        // The capability says the user may play here; it does not say this attempt is theirs.
        // Without the owner check any player could post answers into - or read - a classmate's
        // attempt by guessing its id, and ids are sequential.
        if ((int)$attemptobj->get_userid() !== (int)$USER->id || !$attemptobj->is_own_attempt()) {
            throw new \moodle_exception('notyourattempt', 'quiz');
        }
        if ($attemptobj->is_finished()) {
            throw new \moodle_exception('attemptalreadyclosed', 'quiz');
        }
        // The numbers from get_slots() can be strings depending on the driver, so compare
        // on value rather than identity - a strict comparison rejected every valid slot.
        if (!in_array($slot, array_map('intval', $attemptobj->get_slots()), true)) {
            throw new \moodle_exception('err_unknownslot', 'local_stackmathgame', '', $slot);
        }

        // Belonging to the attempt is not the same as being on offer. Where a quiz page holds
        // alternatives, the player is given a subset - and the question engine would accept an
        // answer to any of them.
        $profile = profile_service::get_or_create_for_quiz((int)$USER->id, (int)$attemptobj->get_quizid());
        $playable = page_group_resolver::is_slot_playable(
            (int)$cm->id,
            navigation_resolver::page_for_slot((int)$cm->instance, $slot),
            $slot,
            (int)$attemptobj->get_attemptid(),
            profile_service::solved_slots($profile, (int)$cm->id)
        );
        if (!$playable) {
            throw new \moodle_exception('err_slotnotoffered', 'local_stackmathgame', '', $slot);
        }
        return $profile;
    }
}
