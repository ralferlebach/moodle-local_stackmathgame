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

use local_stackmathgame\external\get_activity_profile_state;
use local_stackmathgame\external\get_question_fragment;
use local_stackmathgame\external\save_activity_progress;
use local_stackmathgame\external\save_progress;
use local_stackmathgame\external\submit_answer;
use local_stackmathgame\local\service\client_state;
use local_stackmathgame\local\service\profile_service;
use local_stackmathgame\tests\game_quiz_testcase;

/**
 * A player cannot award themselves anything through the progress endpoints (issue #21).
 *
 * AK01 no client-sent rewards or solved/fraction records; AK02 the browser's state is kept apart
 * from the server's; AK03 rewards only through a marked answer; AK04 a game that is off neither
 * changes nor creates anything; AK05 the JSON the browser sends is checked strictly.
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\external\save_activity_progress
 * @covers     \local_stackmathgame\external\save_progress
 * @covers     \local_stackmathgame\local\service\client_state
 * @covers     \local_stackmathgame\local\service\attempt_guard
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class progress_endpoint_security_test extends game_quiz_testcase {
    /** @var \stdClass The student. */
    private \stdClass $student;

    /**
     * A running game quiz and a student who has played it once, so a profile exists.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->create_game_quiz(3);
        $this->student = $this->create_enrolled_student();
        $_POST['sesskey'] = sesskey();
    }

    /**
     * Clean up the request superglobals.
     */
    protected function tearDown(): void {
        unset($_POST['sesskey']);
        parent::tearDown();
    }

    /**
     * The stored profile, or null.
     *
     * @return \stdClass|null The profile row.
     */
    private function profile(): ?\stdClass {
        global $DB;
        return $DB->get_record('local_stackmathgame_profile', ['userid' => $this->student->id]) ?: null;
    }

    /**
     * Save through the activity endpoint with the given overrides.
     *
     * @param array $args Named arguments to change.
     * @return array The result.
     */
    private function save(array $args = []): array {
        $args += [
            'scoredelta' => 0, 'xpdelta' => 0, 'softcurrencydelta' => 0, 'hardcurrencydelta' => 0,
            'progressjson' => '{}', 'flagsjson' => '{}', 'statsjson' => '{}', 'eventtype' => 'frontend_progress_sync',
        ];
        return save_activity_progress::execute(
            $this->fixturecmid,
            'quiz',
            $this->fixturequizid,
            $args['scoredelta'],
            $args['xpdelta'],
            $args['softcurrencydelta'],
            $args['hardcurrencydelta'],
            $args['progressjson'],
            $args['flagsjson'],
            $args['statsjson'],
            $args['eventtype']
        );
    }

    /**
     * Assert that a save is refused and leaves the profile exactly as it was.
     *
     * @param array $args The arguments.
     * @param string $why What the case tries.
     */
    private function assert_refused(array $args, string $why): void {
        $before = $this->profile();
        try {
            $this->save($args);
            $this->fail("Accepted: {$why}");
        } catch (\invalid_parameter_exception | \moodle_exception $e) {
            $this->assertEquals($before, $this->profile(), "A refused save changed the profile: {$why}");
        }
    }

    /**
     * Scores, XP and both currencies cannot be sent (AK01).
     */
    public function test_client_rewards_are_refused(): void {
        $this->save();
        foreach (['scoredelta', 'xpdelta', 'softcurrencydelta', 'hardcurrencydelta'] as $field) {
            $this->assert_refused([$field => 100000], "{$field}=100000");
            $this->assert_refused([$field => -5], "{$field}=-5");
        }
        $profile = $this->profile();
        $this->assertSame(0, (int)$profile->score);
        $this->assertSame(0, (int)$profile->xp);
        $this->assertSame(0, (int)$profile->softcurrency);
        $this->assertSame(0, (int)$profile->hardcurrency);
    }

    /**
     * The solved and fraction record, and anything else the server decides by, cannot be sent.
     */
    public function test_authoritative_progress_is_refused(): void {
        $this->save();
        $cmid = $this->fixturecmid;
        foreach (
            [
            '{"slots":{"2":{"solved":1,"fraction":1}}}' => 'a solved scene, old shape',
            json_encode(profile_service::node_patch($cmid, 2, ['solved' => 1])) => 'a solved scene, new shape',
            '{"solved":true}' => 'a bare solved flag',
            '{"fraction":1}' => 'a mark',
            '{"score":10}' => 'a score',
            '{"client":{"x":1}}' => 'the namespace itself',
            ] as $json => $why
        ) {
            foreach (['progressjson', 'flagsjson', 'statsjson'] as $field) {
                $this->assert_refused([$field => $json], "{$why} in {$field}");
            }
        }
        $this->assertSame([], profile_service::solved_slots($this->profile(), $cmid));
    }

    /**
     * Malformed or oversized patches are refused whole (AK05).
     */
    public function test_malformed_json_is_refused(): void {
        $this->save();
        $toomany = [];
        for ($i = 0; $i <= client_state::MAX_KEYS; $i++) {
            $toomany['k' . $i] = $i;
        }
        foreach (
            [
            '{not json' => 'broken JSON',
            '[1,2,3]' => 'a list',
            '"text"' => 'a bare string',
            '{"nested":{"a":1}}' => 'a nested object',
            '{"list":[1,2]}' => 'a list value',
            '{"Upper":1}' => 'an upper-case key',
            '{"a-b":1}' => 'a key with a dash',
            '{"long":"' . str_repeat('x', client_state::MAX_STRING + 1) . '"}' => 'a long string',
            '{"big":"' . str_repeat('x', client_state::MAX_BYTES) . '"}' => 'a patch over the size limit',
            json_encode($toomany) => 'too many entries',
            ] as $json => $why
        ) {
            $this->assert_refused(['progressjson' => $json], $why);
        }
    }

    /**
     * Only the browser's own event types can be logged.
     */
    public function test_server_event_types_are_refused(): void {
        global $DB;

        $this->save();
        $before = $DB->count_records('local_stackmathgame_eventlog');
        foreach (['answer_submitted', 'question_solved', 'reward_granted'] as $eventtype) {
            $this->assert_refused(['eventtype' => $eventtype], "event type {$eventtype}");
        }
        $this->assertSame($before, $DB->count_records('local_stackmathgame_eventlog'));
    }

    /**
     * A permitted patch is stored in the browser's namespace only, and read back (AK02).
     */
    public function test_client_state_is_kept_apart(): void {
        $result = $this->save([
            'progressjson' => '{"lastslot":2,"lastsubmitstatus":"status_saved"}',
            'flagsjson' => '{"lastquestionid":17}',
            'statsjson' => '{"submissioncount":1}',
        ]);

        $stored = json_decode($this->profile()->progressjson, true);
        $this->assertSame(['lastslot' => 2, 'lastsubmitstatus' => 'status_saved'], $stored[client_state::CLIENT_KEY]);
        $this->assertArrayNotHasKey('lastslot', $stored, 'The client wrote outside its namespace.');
        $this->assertSame(['lastquestionid' => 17], json_decode($this->profile()->flagsjson, true)[client_state::CLIENT_KEY]);
        $exported = json_decode($result['profile']['progressjson'], true);
        $this->assertSame(2, $exported[client_state::CLIENT_KEY]['lastslot']);
        $this->assertSame(0, (int)$result['profile']['score']);
    }

    /**
     * The legacy quiz endpoint follows the same rules.
     */
    public function test_legacy_endpoint_refuses_alike(): void {
        $result = save_progress::execute($this->fixturequizid, 0, 0, 0, 0, '{"lastslot":1}');
        $this->assertSame(0, (int)$result['profile']['xp']);
        $this->expectException(\invalid_parameter_exception::class);
        save_progress::execute($this->fixturequizid, 0, 500);
    }

    /**
     * A game that is off is refused and nothing is created for the player (AK04).
     */
    public function test_game_switched_off_changes_and_creates_nothing(): void {
        global $DB;

        $DB->set_field('local_stackmathgame', 'enabled', 0, ['cmid' => $this->fixturecmid]);
        $this->assertNull($this->profile());

        try {
            $this->save(['progressjson' => '{"lastslot":1}']);
            $this->fail('A game that is off stored progress.');
        } catch (\moodle_exception $e) {
            $this->assertSame('err_gamedisabled', $e->errorcode);
        }
        // Reading the profile state does not create one either.
        $state = get_activity_profile_state::execute($this->fixturecmid, 'quiz', $this->fixturequizid);
        $this->assertSame(0, (int)$state['profile']['id']);
        $this->assertNull($this->profile(), 'A profile was created for a game that is off.');
        $this->assertSame(0, $DB->count_records('local_stackmathgame_eventlog', ['userid' => $this->student->id]));
    }

    /**
     * An activity nobody configured gets no configuration row from a player's visit (AK04).
     */
    public function test_unconfigured_activity_is_not_configured_by_reading(): void {
        global $DB;

        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $this->fixturecourse->id]);
        $state = get_activity_profile_state::execute((int)$quiz->cmid, 'quiz', (int)$quiz->id);

        $this->assertSame(0, (int)$state['profile']['id']);
        $this->assertFalse($DB->record_exists('local_stackmathgame', ['cmid' => $quiz->cmid]));
        $this->assertNull($this->profile());
    }

    /**
     * Answers to a game that is off are not processed by the game (AK04) - the quiz itself is.
     */
    public function test_runtime_endpoints_refuse_when_off(): void {
        global $DB;

        $quizobj = \mod_quiz\quiz_settings::create($this->fixturequizid, (int)$this->student->id);
        $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
        $quba->set_preferred_behaviour('immediatefeedback');
        $attempt = quiz_create_attempt($quizobj, 1, false, time(), false, (int)$this->student->id);
        quiz_start_new_attempt($quizobj, $quba, $attempt, 1, time());
        quiz_attempt_save_started($quizobj, $quba, $attempt);

        $DB->set_field('local_stackmathgame', 'enabled', 0, ['cmid' => $this->fixturecmid]);
        foreach (
            [
            'submit' => fn() => submit_answer::execute((int)$attempt->id, 1, []),
            'fragment' => fn() => get_question_fragment::execute((int)$attempt->id, 1),
            ] as $name => $call
        ) {
            try {
                $call();
                $this->fail("{$name} served a game that is off.");
            } catch (\moodle_exception $e) {
                $this->assertSame('err_gamedisabled', $e->errorcode, $name);
            }
        }
        $this->assertNull($this->profile());
    }
}
