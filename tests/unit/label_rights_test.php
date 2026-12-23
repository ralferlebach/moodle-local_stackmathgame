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
use local_stackmathgame\external\search_labels;
use local_stackmathgame\game\quiz_configurator;
use local_stackmathgame\game\quiz_settings_service;
use local_stackmathgame\game\theme_manager;

/**
 * The label rights matrix, on a fresh site and on a site upgraded from the old default (issue #8).
 *
 * | Right                         | Manager | Editing teacher | Student |
 * |-------------------------------|---------|-----------------|---------|
 * | see/search active labels      | yes     | yes             | no      |
 * | assign an existing label      | yes     | yes             | no      |
 * | create a new label            | yes     | no              | no      |
 * | rename/deactivate/delete      | no write path in the plugin - site administration only |
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\game\quiz_settings_service
 * @covers     \local_stackmathgame\external\search_labels
 * @covers     ::local_stackmathgame_upgrade_withdraw_teacher_managelabels
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class label_rights_test extends advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;
    /** @var \context_module The quiz context. */
    private \context_module $context;
    /** @var int The quiz course-module id. */
    private int $cmid;

    /**
     * A course with a quiz.
     */
    protected function setUp(): void {
        global $CFG;

        parent::setUp();
        require_once($CFG->dirroot . '/local/stackmathgame/db/upgradelib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $this->course->id]);
        $this->cmid = (int)$quiz->cmid;
        $this->context = \context_module::instance($this->cmid);
        theme_manager::ensure_default_design();
        quiz_configurator::ensure_default_label();
    }

    /**
     * Create a user enrolled with a role and act as them.
     *
     * @param string $role The role shortname.
     * @return \stdClass The user.
     */
    private function as(string $role): \stdClass {
        $user = $this->getDataGenerator()->create_and_enrol($this->course, $role);
        $this->setUser($user);
        return $user;
    }

    /**
     * Settings as the form submits them, creating a label.
     *
     * @param string $name The new label's name.
     * @return array The data.
     */
    private function creating(string $name): array {
        $current = quiz_settings_service::current_values($this->cmid);
        return [
            'enabled' => 0,
            'teacherdisplayname' => '',
            'labelid' => (int)$current->labelid,
            'newlabel' => $name,
            'designid' => (int)$current->designid,
        ];
    }

    /**
     * On a fresh site the matrix holds for the three standard roles.
     */
    public function test_fresh_site_matrix(): void {
        $this->as('editingteacher');
        $this->assertTrue(has_capability('local/stackmathgame:configurequiz', $this->context));
        $this->assertFalse(has_capability('local/stackmathgame:managelabels', $this->context));
        $this->assertNotEmpty(search_labels::execute($this->cmid, '')['labels'], 'A teacher must see the labels.');
        $this->assertArrayHasKey(
            'newlabel',
            quiz_settings_service::validate($this->cmid, $this->creating('Teacher label'), $this->context)
        );

        $this->as('manager');
        $this->assertTrue(has_capability('local/stackmathgame:managelabels', $this->context));
        $this->assertSame(
            [],
            quiz_settings_service::validate($this->cmid, $this->creating('Manager label'), $this->context)
        );

        $this->as('student');
        $this->assertFalse(has_capability('local/stackmathgame:configurequiz', $this->context));
        $this->expectException(\required_capability_exception::class);
        search_labels::execute($this->cmid, '');
    }

    /**
     * The upgrade withdraws the old default from editing teachers, and only the default.
     */
    public function test_upgrade_withdraws_the_old_teacher_default(): void {
        global $DB;

        $systemid = \context_system::instance()->id;
        $teacherrole = (int)$DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        $nonteacherrole = (int)$DB->get_field('role', 'id', ['shortname' => 'teacher']);
        // The state of a site installed before 2026090224: the default granted it to teachers.
        assign_capability('local/stackmathgame:managelabels', CAP_ALLOW, $teacherrole, $systemid, true);
        // A deliberate decision elsewhere: one course lets its editing teachers create labels,
        // and the site gave the non-editing teacher role the right on purpose.
        $coursecontext = \context_course::instance($this->course->id);
        assign_capability('local/stackmathgame:managelabels', CAP_ALLOW, $teacherrole, $coursecontext->id, true);
        assign_capability('local/stackmathgame:managelabels', CAP_ALLOW, $nonteacherrole, $systemid, true);
        accesslib_clear_all_caches_for_unit_testing();

        $report = local_stackmathgame_upgrade_withdraw_teacher_managelabels();
        accesslib_clear_all_caches_for_unit_testing();

        $this->assertSame(['editingteacher'], $report['withdrawn']);
        $this->assertFalse($DB->record_exists('role_capabilities', [
            'roleid' => $teacherrole, 'capability' => 'local/stackmathgame:managelabels', 'contextid' => $systemid,
        ]));
        // The course override and the other role's grant are kept, and reported.
        $this->assertTrue($DB->record_exists('role_capabilities', [
            'roleid' => $teacherrole, 'capability' => 'local/stackmathgame:managelabels',
            'contextid' => $coursecontext->id,
        ]));
        $this->assertContains('editingteacher@context' . $coursecontext->id, $report['kept']);
        $this->assertContains('teacher@context' . $systemid, $report['kept']);

        // In the course that decided so, an editing teacher still creates labels.
        $this->as('editingteacher');
        $this->assertTrue(has_capability('local/stackmathgame:managelabels', $this->context));

        // What was withdrawn is recorded for the settings page, where a deliberate grant can be
        // recognised and given again.
        $recorded = json_decode((string)get_config('local_stackmathgame', 'managelabelswithdrawn'), true);
        $this->assertSame(['editingteacher'], $recorded['roles']);
    }

    /**
     * A grant given again after the upgrade is a decision and is kept by later runs.
     */
    public function test_a_grant_given_again_is_kept(): void {
        global $DB;

        $systemid = \context_system::instance()->id;
        $teacherrole = (int)$DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('local/stackmathgame:managelabels', CAP_ALLOW, $teacherrole, $systemid, true);
        local_stackmathgame_upgrade_withdraw_teacher_managelabels();
        // The administrator reads the settings page and grants it again, deliberately.
        assign_capability('local/stackmathgame:managelabels', CAP_ALLOW, $teacherrole, $systemid, true);
        accesslib_clear_all_caches_for_unit_testing();

        // The upgrade step is not run again on this site (savepoint), so the grant stands.
        $this->as('editingteacher');
        $this->assertTrue(has_capability('local/stackmathgame:managelabels', $this->context));
    }

    /**
     * Without an override, an upgraded site's editing teacher can no longer create labels -
     * not through the form, and not by posting the field to the service directly.
     */
    public function test_upgraded_teacher_cannot_create_by_tampering(): void {
        global $DB;

        $systemid = \context_system::instance()->id;
        $teacherrole = (int)$DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('local/stackmathgame:managelabels', CAP_ALLOW, $teacherrole, $systemid, true);
        local_stackmathgame_upgrade_withdraw_teacher_managelabels();
        accesslib_clear_all_caches_for_unit_testing();

        $this->as('editingteacher');
        $before = $DB->count_records('local_stackmathgame_label');
        try {
            quiz_settings_service::save($this->cmid, $this->creating('Smuggled'), $this->context);
            $this->fail('A teacher created a site-wide label after the upgrade.');
        } catch (\moodle_exception $e) {
            $this->assertSame($before, $DB->count_records('local_stackmathgame_label'));
        }
    }

    /**
     * Running the upgrade again changes nothing.
     */
    public function test_upgrade_is_idempotent(): void {
        local_stackmathgame_upgrade_withdraw_teacher_managelabels();
        $again = local_stackmathgame_upgrade_withdraw_teacher_managelabels();
        $this->assertSame([], $again['withdrawn']);
    }
}
