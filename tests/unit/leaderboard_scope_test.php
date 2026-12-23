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

namespace local_stackmathgame\unit;

use advanced_testcase;
use local_stackmathgame\game\quiz_configurator;
use local_stackmathgame\local\service\profile_service;
use local_stackmathgame\shortcodes;

/**
 * Who sees whom on a leaderboard (issue #26).
 *
 * One label, two courses. Course A has two groups; course B has its own player. Names carry a
 * marker so the rendered HTML can be searched for exactly who appears.
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\shortcodes::leaderboard
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class leaderboard_scope_test extends advanced_testcase {
    /** @var \stdClass Course A. */
    private \stdClass $coursea;
    /** @var array Users by key. */
    private array $u = [];
    /** @var string The label name. */
    private string $label;

    /** @var \stdClass The game quiz of course A. */
    private \stdClass $quiz;

    /** @var \stdClass[] The two groups of course A. */
    private array $groups;

    /**
     * Two courses, groups in A, profiles for three players on one label.
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->coursea = $gen->create_course();
        $courseb = $gen->create_course();
        foreach (['a1', 'a2', 'b1', 'outsider', 'teacher'] as $key) {
            $this->u[$key] = $gen->create_user(['firstname' => 'Name' . $key, 'lastname' => 'X']);
        }
        $gen->enrol_user($this->u['a1']->id, $this->coursea->id, 'student');
        $gen->enrol_user($this->u['a2']->id, $this->coursea->id, 'student');
        $gen->enrol_user($this->u['teacher']->id, $this->coursea->id, 'editingteacher');
        $gen->enrol_user($this->u['b1']->id, $courseb->id, 'student');
        $g1 = $gen->create_group(['courseid' => $this->coursea->id]);
        $g2 = $gen->create_group(['courseid' => $this->coursea->id]);
        $gen->create_group_member(['groupid' => $g1->id, 'userid' => $this->u['a1']->id]);
        $gen->create_group_member(['groupid' => $g2->id, 'userid' => $this->u['a2']->id]);

        $labelid = quiz_configurator::ensure_default_label();
        $this->label = (string)$DB->get_field('local_stackmathgame_label', 'name', ['id' => $labelid]);
        // Course A plays the label: a game quiz of the course uses it.
        $this->quiz = $gen->create_module('quiz', ['course' => $this->coursea->id]);
        $config = quiz_configurator::ensure_default((int)$this->quiz->cmid);
        $DB->set_field('local_stackmathgame', 'labelid', $labelid, ['id' => $config->id]);
        $this->groups = [$g1, $g2];
        foreach (['a1' => 30, 'a2' => 20, 'b1' => 10] as $key => $score) {
            $profile = profile_service::get_or_create((int)$this->u[$key]->id, $labelid);
            $DB->set_field('local_stackmathgame_profile', 'score', $score, ['id' => $profile->id]);
        }
    }

    /**
     * Render the leaderboard as a user, on a page in a context.
     *
     * @param string|null $as User key, 'guest', or null for nobody.
     * @param \context|null $context Where the shortcode is shown; course A by default.
     * @return string The HTML.
     */
    private function render(?string $as, ?\context $context = null): string {
        if ($as === 'guest') {
            $this->setGuestUser();
        } else if ($as === null) {
            $this->setUser(null);
        } else {
            $this->setUser($this->u[$as]);
        }
        $env = (object)['context' => $context ?? \context_course::instance($this->coursea->id)];
        return shortcodes::leaderboard('smgleaderboard', ['label' => $this->label], null, $env, fn($s) => $s);
    }

    /**
     * Who appears.
     *
     * @param string $html The HTML.
     * @return string[] Sorted user keys.
     */
    private function shown(string $html): array {
        preg_match_all('/Name(\w+) X/', $html, $m);
        sort($m[1]);
        return $m[1];
    }

    /**
     * Without groups, a participant sees the players of their course - not those of the other course.
     */
    public function test_course_scope_lists_course_players_only(): void {
        $this->assertSame(['a1', 'a2'], $this->shown($this->render('a1')));
    }

    /**
     * Under separate groups, a student sees their own group; a teacher sees all.
     */
    public function test_separate_groups(): void {
        global $DB;

        $DB->update_record('course', (object)['id' => $this->coursea->id, 'groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        \cache_helper::purge_by_event('changesincourse');
        $this->assertSame(['a1'], $this->shown($this->render('a1')));
        $this->assertSame(['a2'], $this->shown($this->render('a2')));
        $this->assertSame(['a1', 'a2'], $this->shown($this->render('teacher')));
    }

    /**
     * Nobody without a part in the course, no guest and no anonymous visitor sees anything.
     */
    public function test_refused_viewers_get_nothing(): void {
        foreach (['outsider', 'b1', 'guest', null] as $who) {
            $this->assertSame('', $this->render($who), 'Leaderboard shown to ' . var_export($who, true));
        }
    }

    /**
     * Outside a course - front page, dashboard - nothing is shown.
     */
    public function test_outside_a_course_nothing_is_shown(): void {
        $this->assertSame('', $this->render('a1', \context_system::instance()));
        $this->assertSame('', $this->render('a1', \context_course::instance(SITEID)));
        $this->assertSame('', $this->render('a1', \context_user::instance((int)$this->u['a1']->id)));
    }

    /**
     * The site home is a course by its context only: not even somebody who may see every leaderboard
     * gets a list there - SITEID is a string, and compared strictly with a number it never matched.
     */
    public function test_the_site_home_is_not_a_course(): void {
        global $DB;

        // A game quiz on the site home plays the label, so only the rule about the site home is left.
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => SITEID]);
        $config = quiz_configurator::ensure_default((int)$quiz->cmid);
        $labelid = $DB->get_field('local_stackmathgame_label', 'id', ['name' => $this->label], MUST_EXIST);
        $DB->set_field('local_stackmathgame', 'labelid', $labelid, ['id' => $config->id]);
        set_config('leaderboardscope', shortcodes::LEADERBOARD_CAMPAIGN, 'local_stackmathgame');
        $this->setAdminUser();
        $env = (object)['context' => \context_course::instance(SITEID)];
        $this->assertSame('', shortcodes::leaderboard('smgleaderboard', ['label' => $this->label], null, $env, fn($s) => $s));
        // The same viewer, setting and label on a course page: the list is there.
        $env = (object)['context' => \context_course::instance($this->coursea->id)];
        $this->assertStringContainsString(
            'Nameb1',
            shortcodes::leaderboard('smgleaderboard', ['label' => $this->label], null, $env, fn($s) => $s)
        );
    }

    /**
     * A course that withdraws the capability shows nothing.
     */
    public function test_prohibited_capability(): void {
        global $DB;

        $studentrole = (int)$DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability(
            'local/stackmathgame:viewleaderboard',
            CAP_PROHIBIT,
            $studentrole,
            \context_course::instance($this->coursea->id)->id,
            true
        );
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertSame('', $this->render('a1'));
    }

    /**
     * The campaign scope, chosen by the site, lists every player of the label.
     */
    public function test_campaign_scope_is_an_explicit_site_choice(): void {
        set_config('leaderboardscope', shortcodes::LEADERBOARD_CAMPAIGN, 'local_stackmathgame');
        $this->assertSame(['a1', 'a2', 'b1'], $this->shown($this->render('a1')));
        // A shortcode argument cannot widen it.
        set_config('leaderboardscope', shortcodes::LEADERBOARD_COURSE, 'local_stackmathgame');
        $this->setUser($this->u['a1']);
        $env = (object)['context' => \context_course::instance($this->coursea->id)];
        $args = ['label' => $this->label, 'scope' => 'campaign'];
        $html = shortcodes::leaderboard('smgleaderboard', $args, null, $env, fn($s) => $s);
        $this->assertSame(['a1', 'a2'], $this->shown($html));
    }

    /**
     * Names are escaped.
     */
    public function test_names_are_escaped(): void {
        global $DB;

        $DB->set_field('user', 'firstname', '<b>Namea2', ['id' => $this->u['a2']->id]);
        $html = $this->render('a1');
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringContainsString('&lt;b&gt;Namea2', $html);
    }

    /**
     * A label that course A does not play is not shown there, whatever the shortcode names (#26).
     */
    public function test_a_label_of_another_course_is_not_shown(): void {
        global $DB;

        $otherid = (int)$DB->insert_record('local_stackmathgame_label', (object)[
            'name' => 'Campaign elsewhere', 'status' => 1, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $profile = profile_service::get_or_create((int)$this->u['a1']->id, $otherid);
        $DB->set_field('local_stackmathgame_profile', 'score', 99, ['id' => $profile->id]);

        $this->setUser($this->u['a1']);
        $env = (object)['context' => \context_course::instance($this->coursea->id)];
        $html = shortcodes::leaderboard('smgleaderboard', ['label' => 'Campaign elsewhere'], null, $env, fn($s) => $s);
        $this->assertSame('', $html);
    }

    /**
     * Under separate groups in an activity with a grouping, only that grouping's groups count.
     */
    public function test_the_activity_grouping_limits_the_groups(): void {
        global $DB;

        $grouping = $this->getDataGenerator()->create_grouping(['courseid' => $this->coursea->id]);
        $this->getDataGenerator()->create_grouping_group(['groupingid' => $grouping->id, 'groupid' => $this->groups[0]->id]);
        // A1 joins the second group too, so a1 and a2 share a group - one outside the activity's
        // grouping. Counting that group would show them each other; inside the grouping a2 has no
        // group at all and sees themselves only.
        $this->getDataGenerator()->create_group_member(['groupid' => $this->groups[1]->id, 'userid' => $this->u['a1']->id]);
        $DB->update_record('course_modules', (object)[
            'id' => $this->quiz->cmid, 'groupmode' => SEPARATEGROUPS, 'groupingid' => $grouping->id,
        ]);
        rebuild_course_cache($this->coursea->id, true);
        $context = \context_module::instance((int)$this->quiz->cmid);

        $this->assertSame(['a1'], $this->shown($this->render('a1', $context)));
        $this->assertSame(['a2'], $this->shown($this->render('a2', $context)));
        $this->assertSame(['a1', 'a2'], $this->shown($this->render('teacher', $context)));
    }

    /**
     * A player in two groups sees the members of both, under separate groups; the other member of
     * the shared group sees them too.
     */
    public function test_a_player_in_two_groups_sees_both(): void {
        global $DB;

        $this->getDataGenerator()->create_group_member(['groupid' => $this->groups[1]->id, 'userid' => $this->u['a1']->id]);
        $DB->update_record('course', (object)['id' => $this->coursea->id, 'groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        \cache_helper::purge_by_event('changesincourse');
        $this->assertSame(['a1', 'a2'], $this->shown($this->render('a1')));
        $this->assertSame(['a1', 'a2'], $this->shown($this->render('a2')));
        $this->assertSame([], $this->shown($this->render('b1')));
    }

    /**
     * The deliberate role exception: a manager - capability, all groups, no enrolment - sees the
     * course's list as on the participants page; the list itself still holds enrolled players only.
     */
    public function test_a_manager_without_enrolment_sees_the_enrolled_players(): void {
        global $DB;

        $manager = $this->getDataGenerator()->create_user(['firstname' => 'Namemanager', 'lastname' => 'X']);
        $managerrole = (int)$DB->get_field('role', 'id', ['shortname' => 'manager']);
        role_assign($managerrole, $manager->id, \context_system::instance()->id);
        // The outsider has a profile on the label too, but is not enrolled in course A.
        $labelid = (int)$DB->get_field('local_stackmathgame_label', 'id', ['name' => $this->label]);
        $profile = profile_service::get_or_create((int)$this->u['outsider']->id, $labelid);
        $DB->set_field('local_stackmathgame_profile', 'score', 50, ['id' => $profile->id]);
        $DB->update_record('course', (object)['id' => $this->coursea->id, 'groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        \cache_helper::purge_by_event('changesincourse');
        $this->setUser($manager);
        $env = (object)['context' => \context_course::instance($this->coursea->id)];
        $html = shortcodes::leaderboard('smgleaderboard', ['label' => $this->label], null, $env, fn($s) => $s);
        $this->assertSame(['a1', 'a2'], $this->shown($html));
    }

    /**
     * Through the real filter (filter_shortcodes): each viewer gets their own list, also when the
     * same text is rendered for one viewer after another.
     */
    public function test_through_the_shortcodes_filter_each_viewer_gets_their_own_list(): void {
        global $DB;

        if (!\core_component::get_component_directory('filter_shortcodes')) {
            $this->markTestSkipped('filter_shortcodes is not installed.');
        }
        filter_set_global_state('shortcodes', TEXTFILTER_ON);
        $DB->update_record('course', (object)['id' => $this->coursea->id, 'groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        \cache_helper::purge_by_event('changesincourse');
        $context = \context_course::instance($this->coursea->id);
        $text = '<p>[smgleaderboard label="' . $this->label . '"]</p>';
        $render = function (?string $who) use ($context, $text): string {
            if ($who === 'guest') {
                $this->setGuestUser();
            } else {
                $this->setUser($this->u[$who]);
            }
            return format_text($text, FORMAT_HTML, ['context' => $context, 'noclean' => false]);
        };
        $first = $render('a1');
        $this->assertStringContainsString('smg-shortcode-leaderboard', $first);
        $this->assertSame(['a1'], $this->shown($first));
        $second = $render('a2');
        $this->assertSame(['a2'], $this->shown($second));
        $this->assertStringNotContainsString('Namea1', $second);
        $this->assertSame(['a1', 'a2'], $this->shown($render('teacher')));
        foreach (['b1', 'guest'] as $who) {
            $html = $render($who);
            $this->assertSame([], $this->shown($html), $who);
            $this->assertStringNotContainsString('smg-shortcode-leaderboard', $html, $who);
        }
    }
}
