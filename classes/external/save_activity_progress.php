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
 * External function: save_activity_progress.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_stackmathgame\external;

use local_stackmathgame\local\service\client_state;
use local_stackmathgame\local\service\profile_service;

/**
 * Store the browser's own presentation state in the current activity profile.
 *
 * Not a way to earn anything: score, XP, currency and the solved record are written only by
 * submit_answer after the question engine has marked an answer (issue #21). Non-zero deltas,
 * event types other than client_state::EVENTTYPES and patches that break client_state's rules
 * are refused; an activity whose game is off is refused too.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class save_activity_progress extends \core_external\external_api {
    /** @var string Description of the delta parameters, which must be 0. */
    const NOREWARD = 'Must be 0: rewards are paid by the server';

    /** @var string Description of the client state parameters. */
    const CLIENTJSON = 'Client state: a flat JSON object of plain values, stored under "client"';

    /**
     * Describe input parameters.
     *
     * @return \core_external\external_function_parameters
     */
    public static function execute_parameters(): \core_external\external_function_parameters {
        return new \core_external\external_function_parameters(array_merge([
            'cmid' => new \core_external\external_value(PARAM_INT, 'Course-module id'),
            'modname' => new \core_external\external_value(PARAM_PLUGIN, 'Activity module name', VALUE_DEFAULT, 'quiz'),
            'instanceid' => new \core_external\external_value(PARAM_INT, 'Activity instance id', VALUE_DEFAULT, 0),
        ], self::client_state_parameters()));
    }

    /**
     * The parameters both save functions share: the reward deltas, the client state and the event.
     *
     * Defined once so the quiz-keyed wrapper (save_progress) cannot drift from this function - it
     * passes every one of them straight through.
     *
     * @return \core_external\external_value[] The parameter definitions by name.
     */
    public static function client_state_parameters(): array {
        $delta = fn(): \core_external\external_value =>
            new \core_external\external_value(PARAM_INT, self::NOREWARD, VALUE_DEFAULT, 0);
        $json = fn(): \core_external\external_value =>
            new \core_external\external_value(PARAM_RAW, self::CLIENTJSON, VALUE_DEFAULT, '{}');
        return [
            'scoredelta' => $delta(),
            'xpdelta' => $delta(),
            'softcurrencydelta' => $delta(),
            'hardcurrencydelta' => $delta(),
            'progressjson' => $json(),
            'flagsjson' => $json(),
            'statsjson' => $json(),
            'eventtype' => new \core_external\external_value(
                PARAM_ALPHANUMEXT,
                'Logged event type',
                VALUE_DEFAULT,
                'progress_saved'
            ),
        ];
    }

    /**
     * Execute the function.
     *
     * @param int $cmid The course-module ID.
     * @param string $modname The activity module name.
     * @param int $instanceid The activity instance ID.
     * @param int $scoredelta Score delta.
     * @param int $xpdelta XP delta.
     * @param int $softcurrencydelta Soft currency delta.
     * @param int $hardcurrencydelta Hard currency delta.
     * @param string $progressjson Progress patch JSON.
     * @param string $flagsjson Flags patch JSON.
     * @param string $statsjson Stats patch JSON.
     * @param string $eventtype Event type string.
     * @return array The updated profile state.
     */
    public static function execute(
        int $cmid,
        string $modname = 'quiz',
        int $instanceid = 0,
        int $scoredelta = 0,
        int $xpdelta = 0,
        int $softcurrencydelta = 0,
        int $hardcurrencydelta = 0,
        string $progressjson = '{}',
        string $flagsjson = '{}',
        string $statsjson = '{}',
        string $eventtype = 'progress_saved'
    ): array {
        // The session key protects browser-originated POSTs against cross-site request forgery.
        // A web-service call authenticates with a token and carries no cookie session, so there
        // is nothing to forge against - and requiring it there makes the endpoint unusable over
        // REST.
        if (!defined('WS_SERVER') || !WS_SERVER) {
            require_sesskey();
        }

        // Checked before anything is looked up or created: a refused call leaves no trace.
        // Rewards are the server's alone (issue #21, AK01) - submit_answer pays them after the
        // question engine has marked an answer. The delta parameters stay in the signature so
        // that existing clients get a clear refusal instead of an unknown-parameter error, and
        // they must be zero.
        client_state::require_no_rewards([
            'scoredelta' => $scoredelta,
            'xpdelta' => $xpdelta,
            'softcurrencydelta' => $softcurrencydelta,
            'hardcurrencydelta' => $hardcurrencydelta,
        ]);
        client_state::require_client_eventtype($eventtype);
        $patch = [
            'progress' => client_state::parse($progressjson, 'progressjson'),
            'flags' => client_state::parse($flagsjson, 'flagsjson'),
            'stats' => client_state::parse($statsjson, 'statsjson'),
        ];

        [, , $config, $profile, $design, $activity] = api::validate_running_activity($cmid, $modname, $instanceid);

        // The client's state goes to its own namespace and nowhere else (AK02): the solved and
        // fraction record under "slots", which navigation and rewards read, is out of its reach.
        $changes = ['designid' => (int)$config->designid];
        foreach ($patch as $field => $values) {
            if ($values) {
                $changes[$field] = [client_state::CLIENT_KEY => $values];
            }
        }
        if (!empty($activity['quizid'])) {
            $changes['quizid'] = (int)$activity['quizid'];
        }

        $updated = profile_service::apply_progress((int)$profile->id, $changes);
        api::log_event(
            $updated,
            (int)$activity['quizid'],
            (int)$config->designid,
            $eventtype,
            'external.save_activity_progress',
            [
                'cmid' => (int)$activity['cmid'],
                'modname' => (string)$activity['modname'],
                'instanceid' => (int)$activity['instanceid'],
                'client' => $patch,
            ]
        );

        return array_merge(api::export_activity($activity), [
            'labelid' => (int)$config->labelid,
            'designid' => (int)$config->designid,
            'profile' => api::export_profile($updated, (int)$activity['cmid']),
            'design' => api::export_design($design),
            'eventtype' => $eventtype,
        ]);
    }

    /**
     * Describe return values.
     *
     * @return \core_external\external_single_structure
     */
    public static function execute_returns(): \core_external\external_single_structure {
        return new \core_external\external_single_structure([
            'cmid' => new \core_external\external_value(PARAM_INT, 'Course-module id'),
            'modname' => new \core_external\external_value(PARAM_PLUGIN, 'Activity module name'),
            'instanceid' => new \core_external\external_value(PARAM_INT, 'Activity instance id'),
            'quizid' => new \core_external\external_value(PARAM_INT, 'Legacy quiz id when applicable'),
            'labelid' => new \core_external\external_value(PARAM_INT, 'Label id'),
            'designid' => new \core_external\external_value(PARAM_INT, 'Design id'),
            'profile' => get_quiz_config::profile_structure(),
            'design' => get_quiz_config::design_structure(),
            'eventtype' => new \core_external\external_value(PARAM_ALPHANUMEXT, 'Logged event type'),
        ]);
    }
}
