<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Behat step definitions for local_stackmathgame.
 *
 * @package    local_stackmathgame
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_local_stackmathgame extends behat_base {
    /**
     * Visit the Moodle site homepage.
     *
     * @Given I am on the Moodle homepage
     */
    public function i_am_on_the_moodle_homepage(): void {
        $this->getSession()->visit($this->locate_path('/'));
        // No wait(): BrowserKit loads synchronously and does not implement it, so waiting here
        // made every non-@javascript scenario using this step fail with
        // "JS is not supported by BrowserKitDriver" - a driver complaint, not a defect.
        $this->wait_for_pending_js();
    }

    /**
     * Navigate to a relative Moodle path.
     *
     * Supports simple placeholder replacement for [cmid] using the current page
     * URL or a hidden input named cmid when present.
     *
     * @When I navigate to :path
     * @param string $path Relative path starting with '/'.
     */
    public function i_navigate_to(string $path): void {
        $resolvedpath = $path;
        if (strpos($resolvedpath, '[cmid]') !== false) {
            $resolvedpath = str_replace('[cmid]', (string)$this->resolve_current_cmid(), $resolvedpath);
        }

        $this->getSession()->visit($this->locate_path($resolvedpath));
        $this->getSession()->wait(2000, "document.readyState === 'complete'");
    }

    /**
     * Resolve the current page course-module id.
     *
     * @return int The resolved course-module id.
     */
    protected function resolve_current_cmid(): int {
        $currenturl = $this->getSession()->getCurrentUrl();
        $parsed = parse_url($currenturl);
        if (!empty($parsed['query'])) {
            parse_str($parsed['query'], $params);
            if (!empty($params['cmid'])) {
                return (int)$params['cmid'];
            }
        }

        $cmid = $this->get_session()->evaluateScript(
            "return (function(){ var input = document.querySelector('[name=cmid]'); return input ? input.value : null; })()"
        );
        if (!empty($cmid)) {
            return (int)$cmid;
        }

        throw new \Behat\Mink\Exception\ExpectationException(
            'Could not resolve cmid from the current page',
            $this->getSession()
        );
    }

    /**
     * Wait until the game's navigation control has been written by the mode module.
     *
     * The control appears only after the submit round-trip finishes and the mode module renders
     * the navigation the server resolved. Asserting on it immediately is a race the scenario
     * loses on a slow runner - and it looked like a missing button rather than a timing problem.
     *
     * @Then I should eventually see the game navigation :label
     * @param string $label The expected control label.
     */
    public function i_should_eventually_see_the_game_navigation(string $label): void {
        $this->execute('behat_general::wait_until_the_page_is_ready');
        $this->execute('behat_general::should_exist', [
            '//*[contains(@class,"smg-nav") or self::a][contains(normalize-space(.), "'
                . $label . '")]',
            'xpath_element',
        ]);
    }

    /**
     * Configure STACK and confirm it can reach Maxima, from inside the Behat run.
     *
     * The CI step that does this before Behat starts is not enough on its own: starting the
     * Behat servers resets parts of the Behat dataroot, and maximalocal.mac goes with it. STACK
     * then renders "CAS failed to return any data due to timeout" and the scenario reports a
     * missing input field - four layers from the cause. local_stackmatheditor solves the same
     * problem with a preflight; doing it as a step keeps it attached to the scenarios that need
     * it rather than to the pipeline.
     *
     * @Given the STACK CAS is ready
     */
    public function the_stack_cas_is_ready(): void {
        global $CFG;

        if (!\core_component::get_component_directory('qtype_stack')) {
            throw new \Moodle\BehatExtension\Exception\SkippedException(
                'qtype_stack is not installed.'
            );
        }

        $maxima = trim((string)shell_exec('command -v maxima'));
        if ($maxima === '') {
            throw new \Moodle\BehatExtension\Exception\SkippedException(
                'No maxima binary - STACK cannot grade, so these scenarios would test nothing.'
            );
        }

        require_once($CFG->dirroot . '/question/type/stack/stack/cas/installhelper.class.php');
        require_once($CFG->dirroot . '/question/type/stack/stack/cas/connectorhelper.class.php');

        set_config('platform', 'linux', 'qtype_stack');
        set_config('maximacommand', $maxima, 'qtype_stack');
        set_config('maximaversion', 'default', 'qtype_stack');
        set_config('casresultscache', 'db', 'qtype_stack');
        set_config('casdebugging', '0', 'qtype_stack');
        // The first call compiles STACK's library, which on a cold runner takes minutes.
        set_config('castimeout', '300', 'qtype_stack');
        set_config('maximalibraries', '', 'qtype_stack');

        \stack_cas_configuration::create_maximalocal();

        [$message, $debug, $ok] = \stack_connection_helper::stackmaxima_genuine_connect();
        if (!$ok) {
            throw new \Exception("STACK CAS is not usable: $message\n$debug");
        }
    }

    /**
     * Enable the game on a quiz, with a default design and a built question map.
     *
     * @Given the STACK Math Game is enabled for quiz :quizname
     * @param string $quizname The quiz name.
     */
    public function the_game_is_enabled_for_quiz(string $quizname): void {
        global $DB;

        $cmid = self::cmid_for_quiz_name($quizname);
        \local_stackmathgame\game\theme_manager::seed_default_theme();
        $config = \local_stackmathgame\game\quiz_configurator::ensure_default($cmid);
        $config->enabled = 1;
        $DB->update_record('local_stackmathgame', $config);
        \local_stackmathgame\local\service\question_map_service::ensure_for_cmid($cmid);
    }

    /**
     * Set a branching rule on one slot.
     *
     * Writes through slot_config_schema rather than hand-building JSON, so a feature file cannot
     * quietly introduce a config shape the resolver does not accept.
     *
     * @Given slot :slot of quiz :quizname branches to slot :target on :outcome
     * @param int $slot The slot number.
     * @param string $quizname The quiz name.
     * @param int $target The target slot number.
     * @param string $outcome The outcome key.
     */
    public function slot_branches_to_slot(int $slot, string $quizname, int $target, string $outcome): void {
        self::write_branch_rule($quizname, $slot, $outcome, ['mode' => 'slot', 'target' => $target]);
    }

    /**
     * Set a non-slot branching rule on one slot.
     *
     * @Given slot :slot of quiz :quizname branches to :mode on :outcome
     * @param int $slot The slot number.
     * @param string $quizname The quiz name.
     * @param string $mode The branch mode, "linear" or "end".
     * @param string $outcome The outcome key.
     */
    public function slot_branches_to_mode(int $slot, string $quizname, string $mode, string $outcome): void {
        self::write_branch_rule($quizname, $slot, $outcome, ['mode' => $mode]);
    }

    /**
     * Persist one branching rule into a slot's configjson.
     *
     * @param string $quizname The quiz name.
     * @param int $slot The slot number.
     * @param string $outcome The outcome key.
     * @param array $rule The rule.
     */
    protected static function write_branch_rule(string $quizname, int $slot, string $outcome, array $rule): void {
        global $DB;

        $cmid = self::cmid_for_quiz_name($quizname);
        \local_stackmathgame\local\service\question_map_service::ensure_for_cmid($cmid);
        $row = $DB->get_record(
            'local_stackmathgame_questionmap',
            ['cmid' => $cmid, 'slotnumber' => $slot],
            '*',
            MUST_EXIST
        );
        $config = \local_stackmathgame\local\service\slot_config_schema::parse((string)$row->configjson)
            ?? \local_stackmathgame\local\service\slot_config_schema::defaults();
        $config['branching'][$outcome] = $rule;
        $DB->set_field(
            'local_stackmathgame_questionmap',
            'configjson',
            json_encode($config, JSON_UNESCAPED_UNICODE),
            ['id' => $row->id]
        );
    }

    /**
     * Navigate the attempt to the page holding a given slot.
     *
     * @When I follow the game navigation to slot :slot
     * @param int $slot The slot number.
     */
    public function i_follow_the_game_navigation_to_slot(int $slot): void {
        $node = $this->find('css', '#quiznavbutton' . $slot);
        $node->click();
        $this->wait_for_pending_js();
    }

    /**
     * Resolve a page instance URL for the "I am on the ... page" step.
     *
     * @param string $type The page type, e.g. "Game settings".
     * @param string $identifier The activity name.
     * @return moodle_url The resolved URL.
     */
    protected function resolve_page_instance_url(string $type, string $identifier): moodle_url {
        switch (strtolower($type)) {
            case 'game settings':
                return new moodle_url('/local/stackmathgame/quiz_settings.php', [
                    'cmid' => self::cmid_for_quiz_name($identifier),
                ]);
            case 'game flow':
                return new moodle_url('/local/stackmathgame/flow.php', [
                    'cmid' => self::cmid_for_quiz_name($identifier),
                ]);
            default:
                throw new Exception('Unrecognised local_stackmathgame page type "' . $type . '".');
        }
    }

    /**
     * Resolve a page URL for the "I am on the ... page" step.
     *
     * @param string $page The page name.
     * @return moodle_url The resolved URL.
     */
    protected function resolve_page_url(string $page): moodle_url {
        switch (strtolower($page)) {
            case 'game design studio':
                return new moodle_url('/local/stackmathgame/studio.php');
            default:
                throw new Exception('Unrecognised local_stackmathgame page "' . $page . '".');
        }
    }

    /**
     * Look up the course-module ID of a quiz by its name.
     *
     * @param string $quizname The quiz name.
     * @return int The cmid.
     */
    protected static function cmid_for_quiz_name(string $quizname): int {
        global $DB;

        $sql = "SELECT cm.id
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module
                  JOIN {quiz} q ON q.id = cm.instance
                 WHERE q.name = :name AND m.name = 'quiz'";
        $cmid = $DB->get_field_sql($sql, ['name' => $quizname]);
        if (!$cmid) {
            throw new Exception('There is no quiz named "' . $quizname . '".');
        }
        return (int)$cmid;
    }

    /**
     * Navigate to the STACK Math Game quiz settings page for a quiz by name.
     *
     * Resolves the quiz by name against the database. The previous implementation read the cmid
     * out of the current page's DOM and ignored its own argument, so it silently opened the
     * settings of whatever quiz happened to be on screen - or failed on any page without a cmid
     * field, which included the page the step was usually called from.
     *
     * @Given I navigate to the STACK Math Game settings for quiz :quizname
     * @param string $quizname The quiz name.
     */
    public function i_navigate_to_smg_settings_for_quiz(string $quizname): void {
        $url = new moodle_url('/local/stackmathgame/quiz_settings.php', [
            'cmid' => self::cmid_for_quiz_name($quizname),
        ]);
        $this->getSession()->visit($this->locate_path($url->out(false)));
    }

    /**
     * Check that the STACK Math Game option is visible in the quiz tertiary nav select.
     *
     * @Then the quiz navigation select should contain :label
     * @param string $label
     */
    public function the_quiz_navigation_select_should_contain(string $label): void {
        $page = $this->getSession()->getPage();

        // Two renderings, because Moodle changed one. Up to 5.0 the tertiary navigation is a real
        // <select> inside .urlselect; from 5.1 it is a div-based combobox with a listbox of
        // anchors and no select anywhere. Checking only the first reported "the container is
        // missing" on 5.2, when what had actually happened was that the plugin's entry was never
        // added - the injection appended an <option> to an element that does not exist.
        $select = $page->find('css', '.tertiary-navigation .urlselect select');
        if ($select) {
            foreach ($select->findAll('css', 'option') as $option) {
                if (strpos($option->getText(), $label) !== false) {
                    return;
                }
            }
            throw new \Behat\Mink\Exception\ExpectationException(
                'The quiz navigation select does not offer "' . $label . '"',
                $this->getSession()->getDriver()
            );
        }

        $menu = $page->find('css', '.tertiary-navigation .select-menu');
        if (!$menu) {
            throw new \Behat\Mink\Exception\ExpectationException(
                'No quiz tertiary navigation found in either rendering',
                $this->getSession()->getDriver()
            );
        }
        if (strpos($menu->getText(), $label) !== false) {
            return;
        }
        // The listbox is collapsed until opened, so its items may not be in the rendered text.
        foreach ($menu->findAll('css', 'a, [role="option"]') as $item) {
            if (strpos($item->getText(), $label) !== false) {
                return;
            }
        }

        throw new \Behat\Mink\Exception\ExpectationException(
            'The quiz navigation dropdown does not offer "' . $label . '"',
            $this->getSession()->getDriver()
        );
    }
    /**
     * Verify the game settings option exists in the quiz tertiary nav select.
     *
     * @Then I should see :label in the quiz tertiary nav
     * @param string $label
     */
    public function i_should_see_in_the_quiz_tertiary_nav(string $label): void {
        $page = $this->getSession()->getPage();
        $select = $page->find('css', '.tertiary-navigation .urlselect select');
        if (!$select) {
            throw new \Behat\Mink\Exception\ExpectationException(
                'Tertiary navigation select not found',
                $this->getSession()
            );
        }
        $found = false;
        foreach ($select->findAll('css', 'option') as $option) {
            if (strpos(trim($option->getText()), $label) !== false) {
                $found = true;
                break;
            }
        }
        if (!$found) {
            throw new \Behat\Mink\Exception\ExpectationException(
                "Option containing '$label' not found in quiz tertiary nav",
                $this->getSession()
            );
        }
    }

    /**
     * Wait until STACK has validated what the answer field holds now.
     *
     * STACK validates an input while it is typed, and only a check that carries the validated
     * value is graded; a check sent while the validation is still running is a validation only.
     * The scenarios used to press "Check answer" straight after setting the field, so on a fast
     * runner the check graded and on a slow one it merely validated - and "Next scene" appeared or
     * did not (re-audit N06, the @smg_navtiming scenarios). Waiting for STACK makes one check grade,
     * exactly as it does for a student who waits for the validation box.
     *
     * @When I wait until STACK has validated the answer
     */
    public function i_wait_until_stack_has_validated_the_answer(): void {
        $this->spin(function () {
            $state = $this->getSession()->evaluateScript(
                "return (function() {
                    var field = document.querySelector('.smg-rpg-panel [name\$=\"_ans1\"]')
                        || document.querySelector('.que [name\$=\"_ans1\"]');
                    var box = field ? document.getElementById(field.name + '_val') : null;
                    if (!box) { return 'nobox'; }
                    if (box.classList.contains('waiting') || box.classList.contains('loading')) { return 'busy'; }
                    return box.textContent.trim() === '' ? 'empty' : 'done';
                })();"
            );
            if ($state !== 'done') {
                throw new \Exception('STACK has not validated the answer yet (' . $state . ').');
            }
            return true;
        }, [], self::get_extended_timeout() * 2);
    }

    /**
     * Answer all four parts of STACK's "test3" question in the presented question, and wait for
     * STACK's validation of each.
     *
     * Since 2026090258 a scene is solved only when the whole question is: the weighted mark of
     * every part, not the last graded part. One right part of four is a partial answer, which is
     * what the scenarios that typed only the first part were really sending.
     *
     * @When I answer every part of the presented question correctly
     */
    public function i_answer_every_part_correctly(): void {
        $answers = ['ans1' => 'x^3', 'ans2' => 'x^4', 'ans3' => '0', 'ans4' => 'true'];
        $page = $this->getSession()->getPage();
        // The game builds its stage after the page has loaded (and again after a reload): wait for
        // it, and for the presented question's fields, as a player does.
        $scope = $this->spin(function () use ($page) {
            if (!$page->find('css', 'body.smg-game-ready, body.smg-game-failed')) {
                throw new \Exception('The game has not settled yet.');
            }
            foreach (['.smg-rpg-panel', '[data-smg-question-part]', '.que'] as $selector) {
                foreach ($page->findAll('css', $selector) as $candidate) {
                    if ($candidate->isVisible() && $candidate->find('css', "[name\$='_ans1']")) {
                        return $candidate;
                    }
                }
            }
            throw new \Exception('No presented question.');
        }, [], self::get_extended_timeout() * 2);
        foreach ($answers as $input => $value) {
            $field = $scope->find('css', "[name\$='_{$input}']");
            if (!$field) {
                throw new \Behat\Mink\Exception\ExpectationException("No field {$input}.", $this->getSession());
            }
            if ($field->getTagName() === 'select') {
                $field->selectOption($value);
            } else {
                $field->setValue($value);
            }
            if ($input !== 'ans4') {
                $this->wait_for_validation_of($input);
            }
        }
    }

    /**
     * Wait until STACK has validated one input of the presented question.
     *
     * @param string $input The input name (ans1 ...).
     */
    protected function wait_for_validation_of(string $input): void {
        $this->spin(function () use ($input) {
            $state = $this->getSession()->evaluateScript(
                "return (function() {
                    var field = document.querySelector('.smg-rpg-panel [name\$=\"_{$input}\"]')
                        || document.querySelector('[data-smg-question-part] [name\$=\"_{$input}\"]')
                        || document.querySelector('.que [name\$=\"_{$input}\"]');
                    var box = field ? document.getElementById(field.name + '_val') : null;
                    if (!box) { return 'nobox'; }
                    if (box.classList.contains('waiting') || box.classList.contains('loading')) { return 'busy'; }
                    return box.textContent.trim() === '' ? 'empty' : 'done';
                })();"
            );
            if ($state !== 'done') {
                throw new \Exception('STACK has not validated ' . $input . ' yet (' . $state . ').');
            }
            return true;
        }, [], self::get_extended_timeout() * 2);
    }

    /**
     * Check which question of the page the game presents.
     *
     * @Then the game presents slot :slot
     * @param int $slot The slot number.
     */
    public function the_game_presents_slot(int $slot): void {
        $this->spin(function () use ($slot) {
            $id = (string)$this->getSession()->evaluateScript(
                "return (document.querySelector('.que[data-smg-controlled=\"1\"]') || {id: ''}).id;"
            );
            if (!preg_match('/-' . $slot . '$/', $id)) {
                throw new \Exception('The game presents "' . $id . '", not slot ' . $slot . '.');
            }
            return true;
        });
        // Only the presented question is on show; the other questions of the page are not.
        $visible = (int)$this->getSession()->evaluateScript(
            "return Array.from(document.querySelectorAll('.que')).filter(function(q) {
                return !q.hidden && q.offsetParent !== null;
            }).length;"
        );
        if ($visible > 1) {
            throw new \Exception($visible . ' questions are on show; the game should present one.');
        }
    }

    /**
     * Make the questions on one quiz page a group.
     *
     * @Given the questions on page :page of quiz :quizname form a :mode
     * @param int $page The one-based quiz page.
     * @param string $quizname The quiz name.
     * @param string $mode "quest" or "alternatives" (alternatives offer the first question only).
     */
    public function the_questions_on_page_form_a(int $page, string $quizname, string $mode): void {
        global $DB;

        $cmid = self::cmid_for_quiz_name($quizname);
        $quizid = (int)$DB->get_field('course_modules', 'instance', ['id' => $cmid]);
        $first = (int)$DB->get_field_sql(
            'SELECT MIN(slot) FROM {quiz_slots} WHERE quizid = ? AND page = ?',
            [$quizid, $page]
        );
        \local_stackmathgame\local\service\question_map_service::ensure_for_cmid($cmid);
        $config = \local_stackmathgame\local\service\flow_service::get_slot_config($cmid, $first)
            ?? \local_stackmathgame\local\service\slot_config_schema::defaults();
        $config['group'] = ['mode' => $mode, 'pick' => 1, 'strategy' => 'first'];
        $errors = \local_stackmathgame\local\service\flow_service::save_slot_config($cmid, $first, $config);
        if ($errors) {
            throw new \Exception(implode(' ', $errors));
        }
    }

    /**
     * Open the current attempt page again, asking for a given slot in the URL.
     *
     * What a player who edits the address bar does: the server decides whether that slot may be
     * presented.
     *
     * @When I reopen the attempt page asking for slot :slot
     * @param int $slot The slot asked for.
     */
    public function i_reopen_the_attempt_page_asking_for_slot(int $slot): void {
        $url = new moodle_url($this->getSession()->getCurrentUrl());
        $url->param('smgslot', $slot);
        $this->getSession()->visit($url->out(false));
        $this->wait_for_pending_js();
    }
}
