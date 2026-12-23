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
 * Admin settings page for local_stackmathgame.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage(
        'local_stackmathgame',
        get_string('pluginname', 'local_stackmathgame')
    );

    $settings->add(new admin_setting_heading(
        'local_stackmathgame/overview',
        get_string('settingsheading', 'local_stackmathgame'),
        get_string('settingsdesc', 'local_stackmathgame')
    ));

    // How long the game's own diagnostic log is kept (issue #23, AK05). Profiles - the game
    // state - are not affected.
    $settings->add(new admin_setting_configtext(
        'local_stackmathgame/eventlogretentiondays',
        get_string('eventlogretentiondays', 'local_stackmathgame'),
        get_string('eventlogretentiondays_desc', 'local_stackmathgame'),
        (string)\local_stackmathgame\task\purge_eventlog::DEFAULT_DAYS,
        PARAM_INT
    ));

    // Whose names a leaderboard may show (issue #26). Course scope is the protective default; the
    // campaign scope lists every player of a label across courses and must be chosen here.
    $settings->add(new admin_setting_configselect(
        'local_stackmathgame/leaderboardscope',
        get_string('leaderboardscope', 'local_stackmathgame'),
        get_string('leaderboardscope_desc', 'local_stackmathgame'),
        \local_stackmathgame\shortcodes::LEADERBOARD_COURSE,
        [
            \local_stackmathgame\shortcodes::LEADERBOARD_COURSE => get_string('leaderboardscope_course', 'local_stackmathgame'),
            \local_stackmathgame\shortcodes::LEADERBOARD_CAMPAIGN => get_string('leaderboardscope_campaign', 'local_stackmathgame'),
        ]
    ));

    // Label-creation rights an upgrade withdrew from editing-teacher roles (issue #8): the
    // upgrade cannot tell the old default from a deliberate grant, so the decision is shown here.
    $withdrawn = json_decode((string)get_config('local_stackmathgame', 'managelabelswithdrawn'), true);
    if (!empty($withdrawn['roles'])) {
        $settings->add(new admin_setting_heading(
            'local_stackmathgame/managelabelswithdrawn',
            get_string('managelabelswithdrawn', 'local_stackmathgame'),
            get_string('managelabelswithdrawn_desc', 'local_stackmathgame', (object)[
                'roles' => s(implode(', ', $withdrawn['roles'])),
                'date' => userdate((int)($withdrawn['time'] ?? 0)),
            ])
        ));
    }

    $ADMIN->add('localplugins', $settings);
}
