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
use local_stackmathgame\local\service\narrative_resolver;

/**
 * Tests for narrative_resolver.
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\local\service\narrative_resolver
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class narrative_resolver_test extends advanced_testcase {
    /**
     * Build a minimal design stdClass with the given narrative map.
     *
     * @param array $narrative Map of scene key to string|string[].
     * @return \stdClass
     */
    private function make_design(array $narrative): \stdClass {
        return (object)['narrativejson' => json_encode($narrative)];
    }

    /**
     * Null design returns empty array.
     */
    public function test_resolve_null_design(): void {
        $this->assertSame([], narrative_resolver::resolve(null, 'world_enter'));
    }

    /**
     * Missing scene returns empty array.
     */
    public function test_resolve_missing_scene(): void {
        $design = $this->make_design(['victory' => 'Well done!']);
        $this->assertSame([], narrative_resolver::resolve($design, 'world_enter'));
    }

    /**
     * String value is returned as single-element array.
     */
    public function test_resolve_string_value(): void {
        $design = $this->make_design(['world_enter' => 'The quest begins.']);
        $this->assertSame(['The quest begins.'], narrative_resolver::resolve($design, 'world_enter'));
    }

    /**
     * Array value is returned with empty strings filtered out.
     */
    public function test_resolve_array_filters_empty(): void {
        $design = $this->make_design(['victory' => ['Great!', '', 'You win!', '  ']]);
        $this->assertSame(['Great!', 'You win!'], narrative_resolver::resolve($design, 'victory'));
    }

    /**
     * resolve_as_string joins lines with separator.
     */
    public function test_resolve_as_string_default_separator(): void {
        $design = $this->make_design(['defeat' => ['Try again.', 'Keep going!']]);
        $this->assertSame(
            'Try again. Keep going!',
            narrative_resolver::resolve_as_string($design, 'defeat')
        );
    }

    /**
     * resolve_as_string uses custom separator.
     */
    public function test_resolve_as_string_custom_separator(): void {
        $design = $this->make_design(['reward' => ['Gold key!', 'Bronze key!']]);
        $this->assertSame(
            'Gold key! | Bronze key!',
            narrative_resolver::resolve_as_string($design, 'reward', ' | ')
        );
    }

    /**
     * resolve_as_string returns empty string for missing scene.
     */
    public function test_resolve_as_string_missing_scene(): void {
        $design = $this->make_design([]);
        $this->assertSame('', narrative_resolver::resolve_as_string($design, 'boss_intro'));
    }

    /**
     * resolve_all returns all canonical scenes.
     */
    public function test_resolve_all_covers_all_canonical_scenes(): void {
        $design = $this->make_design(['victory' => 'You won!']);
        $all = narrative_resolver::resolve_all($design);
        foreach (narrative_resolver::canonical_scenes() as $scene) {
            $this->assertArrayHasKey($scene, $all, "resolve_all must include '$scene'");
        }
        $this->assertSame(['You won!'], $all['victory']);
        $this->assertSame([], $all['defeat']);
    }

    /**
     * All canonical constants are non-empty strings.
     */
    public function test_canonical_scenes_are_strings(): void {
        foreach (narrative_resolver::canonical_scenes() as $scene) {
            $this->assertIsString($scene);
            $this->assertNotEmpty($scene);
        }
    }

    /**
     * is_canonical returns true for known keys and false for unknown.
     */
    public function test_is_canonical(): void {
        $this->assertTrue(narrative_resolver::is_canonical('world_enter'));
        $this->assertTrue(narrative_resolver::is_canonical('victory'));
        $this->assertTrue(narrative_resolver::is_canonical('outro'));
        $this->assertFalse(narrative_resolver::is_canonical('unknown_scene'));
        $this->assertFalse(narrative_resolver::is_canonical(''));
    }

    /**
     * Broken JSON in narrativejson returns empty array.
     */
    public function test_resolve_broken_json(): void {
        $design = (object)['narrativejson' => '{not valid json'];
        $this->assertSame([], narrative_resolver::resolve($design, 'world_enter'));
    }
    /**
     * A scene given per language is shown in the user's language, its parent, English, or the first.
     */
    public function test_a_scene_given_per_language_speaks_the_users_language(): void {
        $design = $this->make_design([
            'world_enter' => ['de' => ['Willkommen.', ''], 'en' => ['Welcome.']],
            'victory' => ['fr' => 'Bravo.'],
            'defeat' => ['Legacy line.'],
            'outro' => 'One line.',
        ]);
        $this->assertSame(['Welcome.'], narrative_resolver::lines_of(['de' => ['Willkommen.'], 'en' => ['Welcome.']], 'en'));
        $raw = json_decode($design->narrativejson, true);
        $this->assertSame(['Willkommen.'], narrative_resolver::lines_of($raw['world_enter'], 'de'));
        $this->assertSame('de', narrative_resolver::language_of($raw['world_enter'], 'de_du'));
        $this->assertSame('en', narrative_resolver::language_of($raw['world_enter'], 'es'));
        $this->assertSame('fr', narrative_resolver::language_of($raw['victory'], 'de'));
        $this->assertSame(['Bravo.'], narrative_resolver::lines_of($raw['victory'], 'de'));
        // Not per language: a list or a line, unchanged.
        $this->assertFalse(narrative_resolver::is_localised($raw['defeat']));
        $this->assertFalse(narrative_resolver::is_localised($raw['outro']));
        $this->assertFalse(narrative_resolver::is_localised(['World' => ['x']]));
        $this->assertSame(['Legacy line.'], narrative_resolver::resolve($design, 'defeat'));
        $this->assertSame(['One line.'], narrative_resolver::resolve($design, 'outro'));
        // The resolver follows the current language (English on the test site).
        $this->assertSame(['Welcome.'], narrative_resolver::resolve($design, 'world_enter'));
        // Nothing that is not a line comes out.
        $this->assertSame([], narrative_resolver::lines_of(['en' => ['nested' => ['x']]], 'en'));
        $this->assertSame(['a'], narrative_resolver::lines_of(['a', ['b']], 'en'));
    }

    /**
     * Editing a design in one language keeps the others; an unchanged fallback is not copied.
     *
     * @covers \local_stackmathgame\form\studio\design_edit_form
     */
    public function test_editing_one_language_keeps_the_others(): void {
        $stored = json_encode([
            'world_enter' => ['de' => ['Willkommen.'], 'en' => ['Welcome.']],
            'victory' => ['en' => ['Well done.']],
            'defeat' => ['Not yet.'],
        ]);
        $design = (object)['narrativejson' => $stored, 'uijson' => '{}', 'mechanicsjson' => '{}', 'slug' => 'x'];
        $values = \local_stackmathgame\form\studio\design_edit_form::design_to_form($design, 'de');
        $this->assertSame('Willkommen.', $values['narrative_world_enter']);
        // The German editor sees the English fallback of "victory".
        $this->assertSame('Well done.', $values['narrative_victory']);
        $values['narrative_world_enter'] = "Willkommen, Held.\nLos geht's.";
        $result = \local_stackmathgame\form\studio\design_edit_form::form_to_design((object)$values, 'de');
        $narrative = json_decode($result['narrativejson'], true);
        $this->assertSame(['Willkommen, Held.', "Los geht's."], $narrative['world_enter']['de']);
        $this->assertSame(['Welcome.'], $narrative['world_enter']['en']);
        // Unchanged fallback: not copied into German.
        $this->assertSame(['en' => ['Well done.']], $narrative['victory']);
        $this->assertSame(['Not yet.'], $narrative['defeat']);
    }
}
