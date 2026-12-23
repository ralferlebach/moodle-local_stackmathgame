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
 * Output hook callbacks for local_stackmathgame.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_stackmathgame\hook;

use local_stackmathgame\game\quiz_configurator;
use local_stackmathgame\game\theme_manager;
use local_stackmathgame\local\service\prerequisite_checker;

/**
 * Output hook callbacks.
 *
 * Tertiary nav injection:
 *   Uses before_http_headers with optional_param('cmid') from the URL.
 *   On quiz management pages (edit.php, view.php etc.) $PAGE->cm is NOT yet
 *   populated when before_http_headers fires. The same technique is used by
 *   local_stackmatheditor: read cmid from the URL, verify the CM via a DB
 *   lookup, then call js_call_amd. This outputs the AMD require() call into
 *   the page HTML so tertiary_nav.js runs and injects the dropdown option.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class output_hooks {
    /** @var bool Whether this request renders the early game frame (set by inject_game_assets). */
    private static bool $earlyframe = false;

    /**
     * Announce the loading game on pages with the early frame (issue #20).
     *
     * A status line for assistive technology: the frame itself is decoration. The engine replaces
     * the text once the game is ready, or says that the standard view is shown.
     *
     * @param \core\hook\output\before_standard_top_of_body_html_generation $hook The hook.
     * @return void
     */
    public static function early_frame_status(
        \core\hook\output\before_standard_top_of_body_html_generation $hook
    ): void {
        if (!self::$earlyframe) {
            return;
        }
        $hook->add_html(\html_writer::div(
            get_string('gameloading', 'local_stackmathgame'),
            'sr-only smg-early-status',
            [
                'role' => 'status',
                'aria-live' => 'polite',
                'id' => 'smg-early-status',
                'data-failed' => get_string('gamefailed', 'local_stackmathgame'),
            ]
        ) . \html_writer::script(self::boot_guard_script()));
    }

    /**
     * The inline guard of the early frame, run as the body is parsed (issue #20, re-audit 23.12.2026).
     *
     * The engine arrives with Moodle's bundled JavaScript. On a cold cache or a slow machine that is
     * later than the stylesheet's 8 seconds, and the native question flashed up before the stage. So
     * the page itself, not the engine, stops the timed reveal: from the first paint on, with
     * JavaScript running, there is the frame until the page is settled once - by the engine
     * ("ready" or "failed"), or by this guard when the engine's own script cannot be loaded (at
     * once) or has not taken over within 30 seconds. After that the standard view stays; a late
     * engine does not replace it. Without JavaScript none of this applies and the quiz is shown
     * at once.
     *
     * @return string The script.
     */
    public static function boot_guard_script(): string {
        return <<<'JS'
(function(w, d) {
    var body = d.body;
    if (!body || !body.classList || !body.classList.contains('smg-game-pending')) {
        return;
    }
    var now = w.performance && w.performance.now ? w.performance.now() : 0;
    var guard = w.smgBootGuard = {timer: null};
    guard.stop = function() {
        w.clearTimeout(guard.timer);
        w.removeEventListener('error', guard.error, true);
    };
    guard.giveWay = function() {
        guard.stop();
        if (!body.classList.contains('smg-game-pending')) {
            return;
        }
        body.classList.remove('smg-game-pending', 'smg-game-booting');
        body.classList.add('smg-game-failed');
        var status = d.getElementById('smg-early-status');
        if (status) {
            status.textContent = status.getAttribute('data-failed');
        }
    };
    guard.error = function(e) {
        var src = e.target && e.target.tagName === 'SCRIPT' ? String(e.target.src) : '';
        if (/\/(require(\.min)?|core\/first|local_stackmathgame\/game_(engine|core))(\.min)?\.js/.test(src)) {
            guard.giveWay();
        }
    };
    body.classList.add('smg-game-booting');
    w.addEventListener('error', guard.error, true);
    guard.timer = w.setTimeout(guard.giveWay, Math.max(0, 30000 - now));
})(window, document);
JS;
    }

    /**
     * Inject Game Settings option into the quiz tertiary navigation dropdown.
     *
     * Reads cmid from the URL (not from $PAGE->cm which is null at this point).
     * Performs a lightweight DB lookup to confirm the CM is a quiz and check
     * the configurequiz capability before emitting the js_call_amd call.
     *
     * @param \core\hook\output\before_http_headers $hook The hook instance.
     * @return void
     */
    public static function inject_tertiary_nav(
        \core\hook\output\before_http_headers $hook
    ): void {
        global $PAGE;

        if (during_initial_install()) {
            return;
        }

        // Get cmid from the request URL (not from $PAGE->cm – it is not set yet).
        $cmid = optional_param('cmid', 0, PARAM_INT);
        if ($cmid <= 0) {
            return;
        }

        // Exclude attempt pages – they use inject_game_assets instead.
        if ((string)($PAGE->pagetype ?? '') === 'mod-quiz-attempt') {
            return;
        }

        // Verify this cmid belongs to a quiz (fast single-row DB lookup).
        $cm = get_coursemodule_from_id('quiz', $cmid, 0, false, IGNORE_MISSING);
        if (!$cm) {
            return;
        }

        // Capability check.
        $context = \context_module::instance($cmid);
        if (!has_capability('local/stackmathgame:configurequiz', $context)) {
            return;
        }

        $url = new \moodle_url('/local/stackmathgame/quiz_settings.php', [
            'cmid' => $cmid,
        ]);

        $PAGE->requires->js_call_amd('local_stackmathgame/tertiary_nav', 'init', [[
            'cmid' => $cmid,
            'label' => get_string('gamesettings', 'local_stackmathgame'),
            'url' => $url->out(false),
        ]]);
    }

    /**
     * Inject game assets into quiz attempt pages.
     *
     * Fires via before_http_headers. The pagetype 'mod-quiz-attempt' is set
     * reliably on attempt pages.
     *
     * @param \core\hook\output\before_http_headers $hook The hook instance.
     * @return void
     */
    public static function inject_game_assets(
        \core\hook\output\before_http_headers $hook
    ): void {
        global $PAGE, $CFG, $USER;

        if (during_initial_install()) {
            return;
        }

        // Detect quiz attempt pages via SCRIPT_FILENAME rather than $PAGE->pagetype,
        // because pagetype may not be set yet when before_http_headers fires.
        $script = basename((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
        if ($script !== 'attempt.php') {
            return;
        }

        // Resolve the activity via cmid from the request first. On attempt pages
        // $PAGE->cm is not reliable yet at before_http_headers time.
        $cmid = optional_param('cmid', 0, PARAM_INT);
        if ($cmid <= 0 && !empty($PAGE->cm)) {
            $cmid = (int)$PAGE->cm->id;
        }
        if ($cmid <= 0) {
            $cmid = self::cmid_from_attempt(optional_param('attempt', 0, PARAM_INT));
        }
        if ($cmid <= 0) {
            return;
        }

        $cm = get_coursemodule_from_id('quiz', $cmid, 0, false, IGNORE_MISSING);
        if (!$cm) {
            return;
        }

        // Also accept 'mod-quiz-attempt' when pagetype IS set (belt and braces).
        if (
            !empty($PAGE->pagetype)
            && $PAGE->pagetype !== 'mod-quiz-attempt'
            && $PAGE->pagetype !== 'mod-quiz-startattempt'
        ) {
            return;
        }

        $context = \context_module::instance($cmid);
        if (!has_capability('local/stackmathgame:play', $context)) {
            return;
        }

        $quizid = (int)$cm->instance;

        // Cmid is the source of truth for config lookups; quizid is still passed
        // to the frontend because the current web-service contract is quiz-based. Read, never
        // created: opening an attempt must not configure the quiz (issue #21).
        $config = quiz_configurator::get_plugin_config($cmid);
        if (!$config || empty($config->enabled)) {
            return;
        }

        // A game that cannot work must not start. Without this the engine boots, the four web
        // services answer, and the attempt then behaves like an ordinary quiz - which reads as a
        // broken plugin rather than a misconfigured activity. Bailing out here leaves the student
        // with the plain quiz, and the teacher is told why on the game settings page.
        if (!prerequisite_checker::is_playable($cmid)) {
            return;
        }

        $design = theme_manager::get_theme((int)$config->designid);
        $themeurl = theme_manager::asset_base_url($design ? (string)$design->slug : 'shared');

        // The game frame from the first paint (issue #20). The page is rendered with the quiz's
        // native question area hidden behind the mode's frame (styles.css), so the player never
        // sees the plain quiz flash up and then be rearranged. The engine lifts the state when
        // the mode has built its stage, or on failure; boot_guard_script() gives way when the engine
        // never arrives, and styles.css reveals the native page by itself where not even that ran.
        // Without JavaScript the rules do not apply at all (they require body.jsenabled).
        $modekey = preg_replace('/^stackmathgamemode_/', '', (string)($design->modecomponent ?? ''));
        $PAGE->add_body_class('smg-game-pending');
        if ($modekey !== '') {
            $PAGE->add_body_class('smg-mode-' . clean_param($modekey, PARAM_ALPHANUMEXT));
        }
        self::$earlyframe = true;

        $PAGE->requires->strings_for_js(
            // The stage counter string is used by all three mode modules; M.util.get_string()
            // only finds a string declared here, and a missing one renders as the raw
            // key rather than failing, so an omission is easy to ship unnoticed.
            [
                'nextquestion', 'finishpractice', 'checkanswerhidden', 'gamestatusready', 'gamefailed', 'stageprogress',
                'nextlevel', 'levelentered',
                'checkanswer', 'standardview', 'nextscene', 'previousscene', 'fairies', 'mana', 'tutorname',
                'navstart', 'navfinish', 'navboss', 'navlocked', 'assetmissing',
                'encounterwild', 'encountertamed',
                'status_saving', 'status_saved', 'status_notsaved', 'status_refreshfailed',
                'status_nofallback', 'status_editorlost', 'status_changedduringcheck', 'status_savednotcounted',
            ],
            'local_stackmathgame'
        );
        $attemptid = optional_param('attempt', 0, PARAM_INT);
        $activeslot = self::presented_slot($cmid, $quizid, $attemptid, (int)$USER->id);
        // The level the scene belongs to, from the quiz's section headings (issue #9). The engine
        // announces it when the scene opens the level; a mode does not read quiz sections.
        $level = $activeslot > 0
            ? \local_stackmathgame\local\service\flow_service::level_for_slot($cmid, $activeslot)
            : null;
        $PAGE->requires->js_call_amd('local_stackmathgame/game_engine', 'init', [[
            // The question the server says this page presents (re-audit N06). Without it the
            // runtime took the first question of the page, which on a quest or a page of
            // alternatives is not the stage or the alternative the player is on.
            'activeslot' => $activeslot,
            'level' => $level ? [
                'heading' => format_string($level['heading']),
                'isfirst' => $level['isfirst'],
                // Which level, from 0: a design with several worlds shows one per level (issue #30).
                'index' => (int)$level['index'],
                'position' => (int)$level['position'],
            ] : null,
            // Where the player stands in a quest or set of alternatives as the page opens
            // (issue #9): "Stage 2 of 3" is shown before any answer, not only after one.
            'group' => self::presented_group($cmid, $attemptid, (int)$USER->id),
            'cmid' => $cmid,
            'quizid' => $quizid,
            'instanceid' => $quizid,
            'modname' => 'quiz',
            'userid' => (int)$USER->id,
            'labelid' => (int)($config->labelid ?? 0),
            'designid' => (int)($config->designid ?? 0),
            'sesskey' => sesskey(),
            'wwwroot' => $CFG->wwwroot,
            'themeAssetUrl' => $themeurl,
            'config' => json_decode((string)($config->configjson ?? '{}'), true) ?: [],
        ]]);
    }

    /**
     * Resolve the slot an attempt page presents to its player.
     *
     * The page is the one attempt.php shows: the requested page, or the attempt's current page
     * when none is requested. A slot named in the URL (smgslot, set by the game's own navigation)
     * is honoured only when the player may play it.
     *
     * @param int $cmid The course-module ID.
     * @param int $quizid The quiz instance ID.
     * @param int $attemptid The attempt ID, 0 when unknown.
     * @param int $userid The player.
     * @return int The slot to present, 0 when it cannot be resolved.
     */
    public static function presented_slot(int $cmid, int $quizid, int $attemptid, int $userid): int {
        global $DB;

        if ($attemptid <= 0) {
            return 0;
        }
        $attempt = $DB->get_record('quiz_attempts', ['id' => $attemptid], 'id, quiz, userid, currentpage');
        if (!$attempt || (int)$attempt->quiz !== $quizid || (int)$attempt->userid !== $userid) {
            return 0;
        }
        $page = optional_param('page', -1, PARAM_INT);
        if ($page < 0) {
            $page = (int)$attempt->currentpage;
        }
        $profile = \local_stackmathgame\local\service\profile_service::get_or_create_for_quiz($userid, $quizid);
        return \local_stackmathgame\local\service\page_group_resolver::presented_slot(
            $cmid,
            $page,
            $attemptid,
            \local_stackmathgame\local\service\profile_service::solved_slots($profile, $cmid),
            optional_param('smgslot', 0, PARAM_INT)
        );
    }

    /**
     * The group of the page an attempt presents, as mode, total and done - or null.
     *
     * Counted from the player's solved scenes only: the scene on screen is not done yet.
     *
     * @param int $cmid The course-module ID.
     * @param int $attemptid The attempt ID, 0 when unknown.
     * @param int $userid The player.
     * @return array|null ['mode' => ..., 'total' => int, 'done' => int], null without a group.
     */
    public static function presented_group(int $cmid, int $attemptid, int $userid): ?array {
        global $DB;

        if ($attemptid <= 0) {
            return null;
        }
        $attempt = $DB->get_record('quiz_attempts', ['id' => $attemptid], 'id, quiz, userid, currentpage');
        if (!$attempt || (int)$attempt->userid !== $userid) {
            return null;
        }
        $page = optional_param('page', -1, PARAM_INT);
        if ($page < 0) {
            $page = (int)$attempt->currentpage;
        }
        $profile = \local_stackmathgame\local\service\profile_service::find_or_blank(
            $userid,
            (int)(\local_stackmathgame\game\quiz_configurator::get_plugin_config($cmid)->labelid ?? 0)
        );
        $group = \local_stackmathgame\local\service\page_group_resolver::resolve(
            $cmid,
            $page,
            $attemptid,
            \local_stackmathgame\local\service\profile_service::solved_slots($profile, $cmid)
        );
        $scenes = \local_stackmathgame\local\service\slot_config_schema::GROUP_MODE_SCENES;
        if ($group['mode'] === $scenes) {
            return null;
        }
        return ['mode' => (string)$group['mode'], 'total' => (int)$group['total'], 'done' => (int)$group['done']];
    }

    /**
     * Resolve the course module of a quiz attempt from the attempt id alone.
     *
     * attempt.php does not need a cmid in its URL - Moodle derives the quiz from the attempt - and
     * most of the ways a player reaches the page do not carry one: Moodle's own page navigation,
     * the "return to attempt" link on the summary page, a bookmark, and the game's own
     * "next scene" link. Reading the cmid only from the request therefore meant the game ran on
     * the first page of an attempt and silently vanished on every page after it, leaving the plain
     * quiz behind with its native Check button. The end-to-end journey found this; no unit test
     * could have, because each page works when opened with a cmid.
     *
     * @param int $attemptid The attempt id from the request, or 0.
     * @return int The course-module id, or 0 when it cannot be resolved.
     */
    public static function cmid_from_attempt(int $attemptid): int {
        global $DB;

        if ($attemptid <= 0) {
            return 0;
        }
        $quizid = (int)$DB->get_field('quiz_attempts', 'quiz', ['id' => $attemptid]);
        if ($quizid <= 0) {
            return 0;
        }
        $cm = get_coursemodule_from_instance('quiz', $quizid, 0, false, IGNORE_MISSING);
        return $cm ? (int)$cm->id : 0;
    }
}
