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
 * Library functions for local_stackmathgame.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Inject the Game Design Studio link into Moodle's standard navbar area.
 *
 * Called automatically by themes that include {{{ output.navbar_plugin_output }}}.
 *
 * @param \renderer_base $renderer The page renderer.
 * @return string HTML to inject, or empty string if the user lacks capability.
 */
function local_stackmathgame_render_navbar_output(\renderer_base $renderer): string {
    if (during_initial_install() || !isloggedin() || isguestuser()) {
        return '';
    }
    $syscontext = \context_system::instance();
    if (
        !has_capability('local/stackmathgame:viewstudio', $syscontext)
        && !has_capability('local/stackmathgame:managethemes', $syscontext)
    ) {
        return '';
    }
    $url = new moodle_url('/local/stackmathgame/studio.php');
    $title = get_string('studio_title', 'local_stackmathgame');
    $iconhtml = \html_writer::tag('i', '', [
        'class' => 'fa fa-gamepad fa-fw icon',
        'aria-hidden' => 'true',
        'title' => $title,
    ]);
    $linkhtml = \html_writer::link($url, $iconhtml . \html_writer::span($title, 'sr-only'), [
        'class' => 'nav-link smg-studio-nav-link',
        'title' => $title,
        'aria-label' => $title,
    ]);
    return \html_writer::div($linkhtml, 'd-flex align-items-center smg-studio-nav-wrapper');
}

/**
 * Add quiz-level game settings link to the gear navigation menu.
 *
 * Navigation architecture for local_stackmathgame:
 *
 *   render_navbar_output()          → Studio icon in the global navbar (top-right).
 *                                     Single source: always called by the theme.
 *
 *   extend_settings_navigation()   → "Game settings" link in the quiz gear menu.
 *                                     Adds only the menu link, NOT the dropdown inject.
 *
 *   output_hooks::inject_tertiary_nav() → Tertiary nav dropdown entry on quiz pages.
 *     Uses before_http_headers + optional_param('cmid') because $PAGE->cm is NOT
 *     populated when that hook fires on quiz management pages. This is the sole
 *     source of the AMD call; duplicating it here would add the entry twice.
 *
 * @param settings_navigation $settingsnav The settings navigation tree.
 * @param context $context The current context.
 * @return void
 */
function local_stackmathgame_extend_settings_navigation(
    settings_navigation $settingsnav,
    context $context
): void {
    // The activity comes from the context Moodle hands over, not from $PAGE->cm. When the
    // secondary navigation of a quiz page is built, $PAGE->cm is not populated yet, so a check on
    // it returned early on every quiz page and the entry never appeared under "More" (issue #13).
    if ($context->contextlevel !== CONTEXT_MODULE) {
        return;
    }
    $cm = get_coursemodule_from_id('quiz', (int)$context->instanceid, 0, false, IGNORE_MISSING);
    if (!$cm) {
        return;
    }
    // Shown whether or not the game is enabled and whatever question behaviour the quiz uses:
    // the settings page is where a teacher learns what is still missing.
    if (!has_capability('local/stackmathgame:configurequiz', $context)) {
        return;
    }
    $modulesettings = $settingsnav->find('modulesettings', settings_navigation::TYPE_SETTING);
    if (!$modulesettings || $modulesettings->get('local_stackmathgame_settings')) {
        return;
    }

    $url = new moodle_url('/local/stackmathgame/quiz_settings.php', ['cmid' => (int)$cm->id]);
    $modulesettings->add(
        get_string('gamesettings', 'local_stackmathgame'),
        $url,
        settings_navigation::TYPE_SETTING,
        null,
        'local_stackmathgame_settings',
        new pix_icon('i/settings', '')
    );
}

/**
 * Serve the artwork of designs uploaded through the Game Design Studio.
 *
 * Only the design asset area is served, only in the system context, and only to someone logged
 * in: the artwork is used on quiz attempt pages, which require a login anyway, and a design may
 * carry artwork licensed for use on this site but not for publication beyond it.
 *
 * @param stdClass $course The course (unused; the area lives in the system context).
 * @param stdClass|null $cm The course module (unused).
 * @param context $context The context of the file.
 * @param string $filearea The file area.
 * @param array $args Item id, then the file path and name.
 * @param bool $forcedownload Whether to force a download.
 * @param array $options Additional options for send_stored_file().
 * @return bool False when the file is not served.
 */
function local_stackmathgame_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    $served = $filearea === \local_stackmathgame\local\packaging\design_assets::FILEAREA;
    if (!$served || $context->contextlevel !== CONTEXT_SYSTEM) {
        return false;
    }
    require_login(null, false);

    $itemid = (int)array_shift($args);
    $filename = array_pop($args);
    $filepath = $args ? '/' . implode('/', $args) . '/' : '/';

    $file = get_file_storage()->get_file(
        $context->id,
        'local_stackmathgame',
        $filearea,
        $itemid,
        $filepath,
        $filename
    );
    if (!$file || $file->is_directory()) {
        return false;
    }
    // Artwork changes only by re-import, which replaces the file; a long cache lifetime is safe.
    send_stored_file($file, DAYSECS, 0, $forcedownload, $options);
}

/**
 * Remove an activity's game data before the activity is deleted (issue #29).
 *
 * @param stdClass $cm The course-module being deleted.
 * @return void
 */
function local_stackmathgame_pre_course_module_delete($cm) {
    $quizid = (($cm->modname ?? '') === 'quiz') ? (int)$cm->instance : 0;
    if (!$quizid && empty($cm->modname)) {
        global $DB;
        $quizid = (int)$DB->get_field_sql(
            'SELECT cm.instance FROM {course_modules} cm JOIN {modules} m ON m.id = cm.module AND m.name = :quiz
              WHERE cm.id = :cmid',
            ['quiz' => 'quiz', 'cmid' => $cm->id]
        );
    }
    \local_stackmathgame\local\service\lifecycle::delete_activity((int)$cm->id, $quizid);
}

/**
 * Remove the game data of a course's activities before the course is deleted (issue #29).
 *
 * Course deletion removes activities without calling the per-activity callback.
 *
 * @param stdClass $course The course being deleted.
 * @return void
 */
function local_stackmathgame_pre_course_delete($course) {
    \local_stackmathgame\local\service\lifecycle::delete_course((int)$course->id);
}
