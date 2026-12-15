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

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;
use local_stackmathgame\game\quiz_configurator;
use local_stackmathgame\local\service\profile_service;
use local_stackmathgame\privacy\provider;

/**
 * Full export, inventory and deletion of personal data (issue #23).
 *
 * Every assertion is about content, field by field - not a count or "not empty".
 *
 * @package    local_stackmathgame
 * @covers     \local_stackmathgame\privacy\provider
 * @covers     \local_stackmathgame\task\purge_eventlog
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class privacy_full_test extends provider_testcase {
    /** @var \stdClass The player whose data is exported and deleted. */
    private \stdClass $player;
    /** @var \stdClass Another player, whose data must survive. */
    private \stdClass $other;
    /** @var \stdClass A user with log rows only. */
    private \stdClass $eventonly;
    /** @var \stdClass A teacher who configured the game. */
    private \stdClass $author;
    /** @var int The quiz course-module. */
    private int $cmid;
    /** @var int The label. */
    private int $labelid;

    /**
     * A quiz with a configured game, two players with full profiles, a log-only user and an author.
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $quiz = $gen->create_module('quiz', ['course' => $course->id]);
        $this->cmid = (int)$quiz->cmid;
        $this->player = $gen->create_user();
        $this->other = $gen->create_user();
        $this->eventonly = $gen->create_user();
        $this->author = $gen->create_user();

        $this->setUser($this->author);
        $config = quiz_configurator::ensure_default($this->cmid);
        $this->labelid = (int)$config->labelid;
        $DB->set_field('local_stackmathgame_label', 'createdby', $this->author->id, ['id' => $this->labelid]);
        $this->setAdminUser();

        foreach ([$this->player, $this->other] as $user) {
            $profile = profile_service::get_or_create($user->id, $this->labelid, (int)$quiz->id);
            $DB->update_record('local_stackmathgame_profile', (object)[
                'id' => $profile->id, 'score' => 42, 'xp' => 17, 'softcurrency' => 3, 'hardcurrency' => 1,
                'avatarconfigjson' => '{"hat":"red"}', 'progressjson' => '{"client":{"lastslot":2}}',
                'statsjson' => '{"submits":4}', 'flagsjson' => '{"tutorial":1}',
            ]);
            $DB->insert_record('local_stackmathgame_inventory', (object)[
                'profileid' => $profile->id, 'itemkey' => 'gem', 'quantity' => 2, 'statejson' => '{"source":"stackmathgame"}',
                'timecreated' => time(), 'timemodified' => time(),
            ]);
            $DB->insert_record('local_stackmathgame_eventlog', (object)[
                'userid' => $user->id, 'labelid' => $this->labelid, 'quizid' => $quiz->id, 'profileid' => $profile->id,
                'eventtype' => 'answer_submitted', 'source' => 'external.submit_answer', 'valueint' => 10,
                'payloadjson' => '{"slot":1,"answers":{"answer":"frog"}}', 'timecreated' => time(),
            ]);
        }
        $DB->insert_record('local_stackmathgame_eventlog', (object)[
            'userid' => $this->eventonly->id, 'labelid' => $this->labelid, 'quizid' => $quiz->id, 'profileid' => 0,
            'eventtype' => 'progress_saved', 'source' => 'test', 'payloadjson' => '{}', 'timecreated' => time(),
        ]);
    }

    /**
     * The profile id of a user.
     *
     * @param \stdClass $user The user.
     * @return int The id, 0 when gone.
     */
    private function profileid(\stdClass $user): int {
        global $DB;
        return (int)$DB->get_field('local_stackmathgame_profile', 'id', ['userid' => $user->id]);
    }

    /**
     * Every stored field of the profile, its dependent rows and the log payload are exported.
     */
    public function test_export_is_complete(): void {
        $system = \context_system::instance();
        $this->export_context_data_for_user((int)$this->player->id, $system, 'local_stackmathgame');
        $writer = writer::with_context($system);

        $profile = $writer->get_data(['local_stackmathgame', 'profiles'])->profiles[0];
        $this->assertSame(42, $profile['score']);
        $this->assertSame(17, $profile['xp']);
        $this->assertSame(3, $profile['softcurrency']);
        $this->assertSame(1, $profile['hardcurrency']);
        $this->assertSame(['hat' => 'red'], $profile['avatar']);
        $this->assertSame(['client' => ['lastslot' => 2]], $profile['progress']);
        $this->assertSame(['submits' => 4], $profile['stats']);
        $this->assertSame(['tutorial' => 1], $profile['flags']);
        $this->assertSame('gem', $profile['inventory'][0]['itemkey']);
        $this->assertSame(2, (int)$profile['inventory'][0]['quantity']);
        $this->assertSame(['source' => 'stackmathgame'], $profile['inventory'][0]['statejson']);

        $event = $writer->get_data(['local_stackmathgame', 'eventlog', 'part-0001'])->events[0];
        $this->assertSame('answer_submitted', $event['eventtype']);
        $this->assertSame('external.submit_answer', $event['source']);
        $this->assertSame(10, $event['valueint']);
        $this->assertSame(['slot' => 1, 'answers' => ['answer' => 'frog']], $event['payload']);
    }

    /**
     * Log-only users and authors are found in the system context; authors also in the module.
     */
    public function test_userlists_include_log_only_users_and_authors(): void {
        $system = new userlist(\context_system::instance(), 'local_stackmathgame');
        provider::get_users_in_context($system);
        $this->assertEqualsCanonicalizing(
            [$this->player->id, $this->other->id, $this->eventonly->id, $this->author->id],
            $system->get_userids()
        );
        $this->assertContains(
            (int)\context_system::instance()->id,
            array_map('intval', provider::get_contexts_for_userid((int)$this->eventonly->id)->get_contextids())
        );

        $module = new userlist(\context_module::instance($this->cmid), 'local_stackmathgame');
        provider::get_users_in_context($module);
        $this->assertSame([(int)$this->author->id], array_map('intval', $module->get_userids()));
        $this->assertContains(
            (int)\context_module::instance($this->cmid)->id,
            array_map('intval', provider::get_contexts_for_userid((int)$this->author->id)->get_contextids())
        );
    }

    /**
     * Deleting one user removes their profile, its dependent rows and their log - and only theirs.
     */
    public function test_delete_for_user_is_complete_and_precise(): void {
        global $DB;

        $playerprofile = $this->profileid($this->player);
        $otherprofile = $this->profileid($this->other);
        provider::delete_data_for_user(new approved_contextlist(
            $this->player,
            'local_stackmathgame',
            [\context_system::instance()->id]
        ));

        $this->assertFalse($DB->record_exists('local_stackmathgame_profile', ['userid' => $this->player->id]));
        $this->assertFalse($DB->record_exists('local_stackmathgame_inventory', ['profileid' => $playerprofile]));
        $this->assertFalse($DB->record_exists('local_stackmathgame_eventlog', ['userid' => $this->player->id]));
        $this->assertFalse($DB->record_exists('local_stackmathgame_eventlog', ['profileid' => $playerprofile]));
        // The other player is untouched.
        $this->assertSame(42, (int)$DB->get_field('local_stackmathgame_profile', 'score', ['id' => $otherprofile]));
        $this->assertTrue($DB->record_exists('local_stackmathgame_inventory', ['profileid' => $otherprofile]));
        $this->assertTrue($DB->record_exists('local_stackmathgame_eventlog', ['userid' => $this->other->id]));
    }

    /**
     * Batch deletion behaves the same, for a log-only user too.
     */
    public function test_delete_for_users_in_batch(): void {
        global $DB;

        $playerprofile = $this->profileid($this->player);
        provider::delete_data_for_users(new approved_userlist(
            \context_system::instance(),
            'local_stackmathgame',
            [$this->player->id, $this->eventonly->id]
        ));

        $this->assertFalse($DB->record_exists('local_stackmathgame_inventory', ['profileid' => $playerprofile]));
        $this->assertFalse($DB->record_exists('local_stackmathgame_eventlog', ['userid' => $this->eventonly->id]));
        $this->assertTrue($DB->record_exists('local_stackmathgame_profile', ['userid' => $this->other->id]));
    }

    /**
     * Deleting an author keeps the label and the configuration, without their name on it.
     */
    public function test_delete_author_keeps_shared_material(): void {
        global $DB;

        provider::delete_data_for_user(new approved_contextlist(
            $this->author,
            'local_stackmathgame',
            [\context_system::instance()->id, \context_module::instance($this->cmid)->id]
        ));

        $this->assertTrue($DB->record_exists('local_stackmathgame_label', ['id' => $this->labelid]));
        $this->assertNull($DB->get_field('local_stackmathgame_label', 'createdby', ['id' => $this->labelid]));
        $config = $DB->get_record('local_stackmathgame', ['cmid' => $this->cmid]);
        $this->assertNull($config->createdby);
        $this->assertNull($config->modifiedby);
    }

    /**
     * Deleting the whole system context leaves no orphaned dependent rows.
     */
    public function test_delete_all_in_context_leaves_no_orphans(): void {
        global $DB;

        provider::delete_data_for_all_users_in_context(\context_system::instance());

        $this->assertSame(0, $DB->count_records('local_stackmathgame_profile'));
        $this->assertSame(0, $DB->count_records('local_stackmathgame_inventory'));
        $this->assertSame(0, $DB->count_records('local_stackmathgame_eventlog'));
    }

    /**
     * The retention task removes old log rows and keeps recent ones; 0 keeps everything.
     */
    public function test_retention_task(): void {
        global $DB;

        $DB->set_field('local_stackmathgame_eventlog', 'timecreated', time() - 40 * DAYSECS, ['userid' => $this->player->id]);
        $task = new \local_stackmathgame\task\purge_eventlog();

        set_config('eventlogretentiondays', 0, 'local_stackmathgame');
        $this->expectOutputRegex('/retention is off.*removed 1 event log rows older than 30 days/s');
        $this->assertSame(0, $task->execute());

        set_config('eventlogretentiondays', 30, 'local_stackmathgame');
        $this->assertSame(1, $task->execute());
        $this->assertFalse($DB->record_exists('local_stackmathgame_eventlog', ['userid' => $this->player->id]));
        $this->assertTrue($DB->record_exists('local_stackmathgame_eventlog', ['userid' => $this->other->id]));
    }
}
