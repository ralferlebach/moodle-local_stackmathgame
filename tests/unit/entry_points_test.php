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

use local_stackmathgame\game\theme_manager;
use local_stackmathgame\local\packaging\design_assets;
use local_stackmathgame\tests\game_quiz_testcase;

/**
 * Every way into the plugin refuses who may not use it (issue #5; inventory in docs/ENTRYPOINTS.md).
 *
 * The web services are taken from db/services.php, so a new one is tested without being added here.
 *
 * @package    local_stackmathgame
 * @covers     ::local_stackmathgame_pluginfile
 * @covers     \local_stackmathgame\external\api
 * @covers     \local_stackmathgame\local\packaging\design_assets
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class entry_points_test extends game_quiz_testcase {
    /**
     * Every web service of the plugin.
     *
     * @return array[] Name => [name].
     */
    public static function services(): array {
        $functions = [];
        include(__DIR__ . '/../../db/services.php');
        $names = array_keys($functions);
        return array_combine($names, array_map(static fn($name) => [$name], $names));
    }

    /**
     * Call a service for the fixture quiz as the current user, the way AJAX does.
     *
     * @param string $name The function.
     * @param int $attemptid A running attempt of the fixture's student.
     * @return array The answer.
     */
    private function call(string $name, int $attemptid): array {
        $_POST['sesskey'] = sesskey();
        $info = \core_external\external_api::external_function_info($name);
        $values = ['cmid' => $this->fixturecmid, 'quizid' => $this->fixturequizid, 'instanceid' => $this->fixturequizid,
            'modname' => 'quiz', 'attemptid' => $attemptid, 'slot' => 1, 'currentslot' => 1,
            'query' => 'a', 'scene' => 'world_enter',
            'answers' => [], 'outcome' => 'gradedright'];
        $args = [];
        foreach ($info->parameters_desc->keys as $key => $description) {
            if (isset($values[$key])) {
                $args[$key] = $values[$key];
            } else if ($description->required === VALUE_REQUIRED) {
                $args[$key] = $description instanceof \core_external\external_value
                    ? ($description->type === PARAM_INT || $description->type === PARAM_BOOL ? 0 : '{}') : [];
            }
        }
        return \core_external\external_api::call_external_function($name, $args, true);
    }

    /**
     * Guests, people outside the course and - for a hidden quiz - its students are refused by the
     * check of the activity's context, before anything else of the call is looked at.
     *
     * @dataProvider services
     * @param string $name The web service.
     */
    public function test_a_service_refuses_who_may_not_open_the_activity(string $name): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->create_game_quiz();
        $student = $this->getDataGenerator()->create_and_enrol($this->fixturecourse, 'student');
        $attemptid = $this->start_attempt_as($student)->get_attemptid();
        $fingerprint = static fn(): array => array_map(
            static fn($table) => $DB->count_records($table),
            ['local_stackmathgame_profile', 'local_stackmathgame_eventlog', 'local_stackmathgame_inventory']
        );
        $before = $fingerprint();

        $this->setGuestUser();
        $refusal = $this->call($name, $attemptid)['exception']->errorcode ?? 'none';
        $this->assertContains($refusal, ['requireloginerror', 'nopermissions']);
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertContains($this->call($name, $attemptid)['exception']->errorcode ?? 'none', ['requireloginerror']);

        set_coursemodule_visible($this->fixturecmid, 0);
        $this->setUser($student);
        $this->assertContains($this->call($name, $attemptid)['exception']->errorcode ?? 'none', ['requireloginerror']);
        $this->assertSame($before, $fingerprint(), 'A refused call wrote something.');
    }

    /**
     * Artwork goes to logged-in accounts only, only from the design area of the site, and only for a
     * design that games can use - one that is switched off is shown in the Studio alone.
     */
    public function test_artwork_is_served_to_accounts_and_only_for_active_designs(): void {
        global $DB;
        $this->resetAfterTest();
        $now = time();
        $design = ['modecomponent' => 'stackmathgamemode_rpg', 'description' => '', 'isbundled' => 0, 'versioncode' => 1,
            'narrativejson' => '{}', 'uijson' => '{}', 'mechanicsjson' => '{}', 'assetmanifestjson' => '{}',
            'importmetajson' => '{}', 'timecreated' => $now, 'timemodified' => $now];
        $system = \context_system::instance();
        $ids = [];
        foreach ([1, 0] as $active) {
            $ids[$active] = (int)$DB->insert_record('local_stackmathgame_design', (object)($design + [
                'name' => "D$active", 'slug' => "d$active", 'isactive' => $active]));
            get_file_storage()->create_file_from_string(
                ['contextid' => $system->id, 'component' => 'local_stackmathgame', 'filearea' => design_assets::FILEAREA,
                    'itemid' => $ids[$active], 'filepath' => '/', 'filename' => 'elf.svg'],
                "artwork $active"
            );
        }
        theme_manager::purge_cache();
        $get = static function (
            int $id,
            string $name = 'elf.svg',
            ?\context $context = null,
            string $area = ''
        ) use ($system): string {
            $file = design_assets::served_file($context ?? $system, $area ?: design_assets::FILEAREA, [(string)$id, $name]);
            return $file ? $file->get_content() : 'refused';
        };

        $this->setGuestUser();
        $this->assertSame('refused', $get($ids[1]), 'A guest got artwork.');

        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertSame('artwork 1', $get($ids[1]));
        $this->assertSame('refused', $get($ids[0]), 'Artwork of a design that is switched off.');
        $this->assertSame('refused', $get($ids[1], 'other.svg'));
        $this->assertSame('refused', $get($ids[1], 'elf.svg', null, 'private'));
        $course = $this->getDataGenerator()->create_course();
        $this->assertSame('refused', $get($ids[1], 'elf.svg', \context_course::instance($course->id)));

        $this->setAdminUser();
        $this->assertSame('artwork 0', $get($ids[0]), 'The Studio cannot show a design that is switched off.');
    }

    /**
     * Nobody who is not logged in gets as far as the file.
     */
    public function test_artwork_requires_a_login(): void {
        $this->resetAfterTest();
        $this->setUser(null);
        $this->expectException(\moodle_exception::class);
        local_stackmathgame_pluginfile(null, null, \context_system::instance(), design_assets::FILEAREA, ['1', 'elf.svg'], false);
    }
}
