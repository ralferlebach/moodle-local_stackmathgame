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
 * External function: save_progress.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_stackmathgame\external;

/**
 * Legacy quiz form of save_activity_progress: stores the browser's presentation state only.
 *
 * Earns nothing - see save_activity_progress (issue #21).
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class save_progress extends \core_external\external_api {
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
        return new \core_external\external_function_parameters([
            'quizid'            => new \core_external\external_value(PARAM_INT, 'Quiz id'),
            'scoredelta'        => new \core_external\external_value(PARAM_INT, self::NOREWARD, VALUE_DEFAULT, 0),
            'xpdelta'           => new \core_external\external_value(PARAM_INT, self::NOREWARD, VALUE_DEFAULT, 0),
            'softcurrencydelta' => new \core_external\external_value(PARAM_INT, self::NOREWARD, VALUE_DEFAULT, 0),
            'hardcurrencydelta' => new \core_external\external_value(PARAM_INT, self::NOREWARD, VALUE_DEFAULT, 0),
            'progressjson'      => new \core_external\external_value(PARAM_RAW, self::CLIENTJSON, VALUE_DEFAULT, '{}'),
            'flagsjson'         => new \core_external\external_value(PARAM_RAW, self::CLIENTJSON, VALUE_DEFAULT, '{}'),
            'statsjson'         => new \core_external\external_value(PARAM_RAW, self::CLIENTJSON, VALUE_DEFAULT, '{}'),
            'eventtype'         => new \core_external\external_value(
                PARAM_ALPHANUMEXT,
                'Logged event type',
                VALUE_DEFAULT,
                'progress_saved'
            ),
        ]);
    }

    /**
     * Execute the function.
     *
     * @param int    $quizid            The quiz instance ID.
     * @param int    $scoredelta        Score delta.
     * @param int    $xpdelta           XP delta.
     * @param int    $softcurrencydelta Soft currency delta.
     * @param int    $hardcurrencydelta Hard currency delta.
     * @param string $progressjson      Progress patch JSON.
     * @param string $flagsjson         Flags patch JSON.
     * @param string $statsjson         Stats patch JSON.
     * @param string $eventtype         Event type string.
     * @return array The updated profile state.
     */
    public static function execute(
        int $quizid,
        int $scoredelta = 0,
        int $xpdelta = 0,
        int $softcurrencydelta = 0,
        int $hardcurrencydelta = 0,
        string $progressjson = '{}',
        string $flagsjson = '{}',
        string $statsjson = '{}',
        string $eventtype = 'progress_saved'
    ): array {
        $activity = api::resolve_activity_identity(0, 'quiz', $quizid, $quizid);
        $result = save_activity_progress::execute(
            (int)$activity['cmid'],
            (string)$activity['modname'],
            (int)$activity['instanceid'],
            $scoredelta,
            $xpdelta,
            $softcurrencydelta,
            $hardcurrencydelta,
            $progressjson,
            $flagsjson,
            $statsjson,
            $eventtype
        );

        return [
            'quizid' => (int)$result['quizid'],
            'labelid' => (int)$result['labelid'],
            'designid' => (int)$result['designid'],
            'profile' => (array)$result['profile'],
            'design' => (array)$result['design'],
            'eventtype' => (string)$result['eventtype'],
        ];
    }

    /**
     * Describe return values.
     *
     * @return \core_external\external_single_structure
     */
    public static function execute_returns(): \core_external\external_single_structure {
        return new \core_external\external_single_structure([
            'quizid'    => new \core_external\external_value(PARAM_INT, 'Quiz id'),
            'labelid'   => new \core_external\external_value(PARAM_INT, 'Label id'),
            'designid'  => new \core_external\external_value(PARAM_INT, 'Design id'),
            'profile'   => get_quiz_config::profile_structure(),
            'design'    => get_quiz_config::design_structure(),
            'eventtype' => new \core_external\external_value(PARAM_ALPHANUMEXT, 'Logged event type'),
        ]);
    }
}
