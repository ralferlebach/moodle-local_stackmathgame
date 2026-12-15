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
 * Restore of the game configuration of an activity.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Restore of an activity's game configuration (issue #29).
 *
 * Mapping rules:
 *  - the configuration is attached to the restored course-module and its course;
 *  - the label is found on the target site by idnumber, then by name, and created only when
 *    neither exists - a restore never duplicates a campaign that is already there;
 *  - the design is found by slug; when the target site does not have it, the site's default
 *    design is used, the game is restored switched off, and the restore log says so;
 *  - direction cards are attached to the restored slots; question ids go through the restore
 *    mapping; after the restore the map is reconciled with the restored quiz (rows for slots
 *    that are not there are removed, missing ones created);
 *  - stash item ids go through block_stash's restore mapping; an item that cannot be mapped to the
 *    target course's stash is dropped from the card, with a log line - never left pointing into
 *    the source course;
 *  - createdby/modifiedby map to restored users, or stay empty without user data.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_local_stackmathgame_plugin extends restore_local_plugin {
    /** @var bool Whether the backup carried a configuration for this activity. */
    protected $restored = false;

    /** @var array Legacy stash mappings, kept until the restore's block mappings exist. */
    protected $stashmaps = [];

    /**
     * Paths below the module element.
     *
     * @return restore_path_element[]
     */
    protected function define_module_plugin_structure() {
        return [
            new restore_path_element('stackmathgame', $this->get_pathfor('/stackmathgame')),
            new restore_path_element('stackmathgame_node', $this->get_pathfor('/stackmathgame/nodes/node')),
            new restore_path_element('stackmathgame_stashmap', $this->get_pathfor('/stackmathgame/stashmaps/stashmap')),
        ];
    }

    /**
     * The activity's game configuration.
     *
     * @param array $data Row data.
     */
    public function process_stackmathgame($data) {
        global $DB;

        $data = (object)$data;
        $cmid = (int)$this->task->get_moduleid();
        $courseid = (int)$this->task->get_courseid();

        $labelid = $this->find_or_create_label($data);
        $designid = 0;
        if (!empty($data->designslug)) {
            $designid = (int)$DB->get_field('local_stackmathgame_design', 'id', ['slug' => $data->designslug]);
        }
        $enabled = (int)!empty($data->enabled);
        if (!$designid) {
            $designid = \local_stackmathgame\game\theme_manager::ensure_default_design();
            if ($enabled) {
                $enabled = 0;
                $this->task->log('local_stackmathgame: design "' . s((string)$data->designslug)
                    . '" is not on this site; the game was restored switched off with the default design', backup::LOG_WARNING);
            }
        }

        $record = (object)[
            'courseid' => $courseid,
            'cmid' => $cmid,
            'labelid' => $labelid,
            'designid' => $designid,
            'enabled' => $enabled,
            'requiresbehaviour' => (int)$data->requiresbehaviour,
            'configjson' => $data->configjson,
            'teacherdisplayname' => $data->teacherdisplayname,
            'timecreated' => (int)$data->timecreated,
            'timemodified' => (int)$data->timemodified,
            'createdby' => empty($data->createdby) ? null : ($this->get_mappingid('user', (int)$data->createdby) ?: null),
            'modifiedby' => empty($data->modifiedby) ? null : ($this->get_mappingid('user', (int)$data->modifiedby) ?: null),
        ];
        $existing = $DB->get_record('local_stackmathgame', ['cmid' => $cmid]);
        if ($existing) {
            $record->id = $existing->id;
            $DB->update_record('local_stackmathgame', $record);
        } else {
            $DB->insert_record('local_stackmathgame', $record);
        }
        $this->restored = true;
    }

    /**
     * Find the backup's label on this site, or create it.
     *
     * @param \stdClass $data The backed-up configuration.
     * @return int The label id.
     */
    protected function find_or_create_label(\stdClass $data): int {
        global $DB, $USER;

        if (!empty($data->labelidnumber)) {
            $id = (int)$DB->get_field('local_stackmathgame_label', 'id', ['idnumber' => $data->labelidnumber]);
            if ($id) {
                return $id;
            }
        }
        if (!empty($data->labelname)) {
            $id = (int)$DB->get_field('local_stackmathgame_label', 'id', ['name' => $data->labelname], IGNORE_MULTIPLE);
            if ($id) {
                return $id;
            }
            $now = time();
            $id = (int)$DB->insert_record('local_stackmathgame_label', (object)[
                'name' => $data->labelname,
                'idnumber' => $data->labelidnumber ?: null,
                'description' => $data->labeldescription,
                'status' => 1,
                'timecreated' => $now,
                'timemodified' => $now,
                'createdby' => (int)$USER->id,
            ]);
            $this->task->log(
                'local_stackmathgame: label "' . s((string)$data->labelname) . '" created on this site',
                backup::LOG_INFO
            );
            return $id;
        }
        return \local_stackmathgame\game\quiz_configurator::ensure_default_label();
    }

    /**
     * One direction card.
     *
     * @param array $data Row data.
     */
    public function process_stackmathgame_node($data) {
        global $DB;

        $data = (object)$data;
        $cmid = (int)$this->task->get_moduleid();
        $questionid = (int)$this->get_mappingid('question', (int)$data->questionid, (int)$data->questionid);
        $record = (object)[
            'cmid' => $cmid,
            'questionid' => $questionid,
            'slotnumber' => (int)$data->slotnumber,
            'designid' => null,
            'nodekey' => $data->nodekey,
            'nodetype' => $data->nodetype,
            'sortorder' => (int)$data->sortorder,
            'configjson' => $data->configjson,
            'timecreated' => (int)$data->timecreated,
            'timemodified' => (int)$data->timemodified,
        ];
        $existing = $DB->get_record('local_stackmathgame_questionmap', ['cmid' => $cmid, 'slotnumber' => $record->slotnumber]);
        if ($existing) {
            $record->id = $existing->id;
            $DB->update_record('local_stackmathgame_questionmap', $record);
        } else {
            $DB->insert_record('local_stackmathgame_questionmap', $record);
        }
    }

    /**
     * One legacy stash mapping; written once block mappings are known.
     *
     * @param array $data Row data.
     */
    public function process_stackmathgame_stashmap($data) {
        $this->stashmaps[] = (object)$data;
    }

    /**
     * Map a backed-up stash item to the target course's stash, or 0.
     *
     * @param int $olditemid The item id in the backup.
     * @param int $courseid The target course.
     * @return int The item id on this site, 0 when it cannot be mapped.
     */
    protected function map_stash_item(int $olditemid, int $courseid): int {
        $newid = (int)$this->get_mappingid('block_stash_item', $olditemid, 0);
        if (!$newid && \local_stackmathgame\local\integration\stash_bridge::item_belongs_to_course($olditemid, $courseid)) {
            // Restored into the course the item already belongs to.
            $newid = $olditemid;
        }
        if ($newid && \local_stackmathgame\local\integration\stash_bridge::item_belongs_to_course($newid, $courseid)) {
            return $newid;
        }
        return 0;
    }

    /**
     * After the whole restore: reconcile the map with the restored quiz and map stash items.
     *
     * Runs here because only now are the quiz slots and the block mappings of the restore in place.
     */
    public function after_restore_module() {
        global $DB;

        if (!$this->restored) {
            return;
        }
        $cmid = (int)$this->task->get_moduleid();
        $courseid = (int)$this->task->get_courseid();
        $cm = get_coursemodule_from_id('quiz', $cmid, 0, false, IGNORE_MISSING);
        if (!$cm) {
            return;
        }
        // A restore reproduces the quiz's layout, so the card of backed-up slot N belongs to restored
        // slot N. The question each card was saved with cannot be trusted to say so: from Moodle 5.0
        // the question mapping of a restore may point at copies the restored slots do not use
        // (question banks are activities of their own there), and the map sync - which matches
        // cards to questions - then gave every slot the default card. Binding the cards to the
        // restored slots' questions first lets the sync keep them.
        $slots = \local_stackmathgame\local\service\question_map_service::get_quiz_slot_records((int)$cm->instance);
        foreach ($DB->get_records('local_stackmathgame_questionmap', ['cmid' => $cmid], '', 'id, slotnumber, questionid') as $row) {
            $slot = $slots[(int)$row->slotnumber] ?? null;
            if ($slot && (int)$slot->questionid > 0 && (int)$slot->questionid !== (int)$row->questionid) {
                $DB->set_field('local_stackmathgame_questionmap', 'questionid', (int)$slot->questionid, ['id' => $row->id]);
            }
        }
        \local_stackmathgame\local\service\question_map_service::ensure_for_cmid($cmid);

        foreach ($DB->get_records('local_stackmathgame_questionmap', ['cmid' => $cmid]) as $row) {
            $config = json_decode((string)$row->configjson, true);
            $itemid = (int)($config['rewards']['stash']['itemid'] ?? 0);
            if ($itemid <= 0) {
                continue;
            }
            $newid = $this->map_stash_item($itemid, $courseid);
            if ($newid !== $itemid) {
                $config['rewards']['stash']['itemid'] = $newid;
                $DB->set_field('local_stackmathgame_questionmap', 'configjson', json_encode($config), ['id' => $row->id]);
                if (!$newid) {
                    $this->task->log('local_stackmathgame: stash reward of slot ' . (int)$row->slotnumber
                        . ' removed, its item is not in this course\'s stash', backup::LOG_INFO);
                }
            }
        }
        foreach ($this->stashmaps as $map) {
            $newid = $this->map_stash_item((int)$map->stashitemid, $courseid);
            if (!$newid) {
                continue;
            }
            $DB->insert_record('local_stackmathgame_stashmap', (object)[
                'quizid' => (int)$cm->instance,
                'slotnumber' => (int)$map->slotnumber,
                'stashcourseid' => $courseid,
                'stashitemid' => $newid,
                'grantquantity' => (int)$map->grantquantity,
                'mode' => $map->mode,
                'enabled' => (int)$map->enabled,
                'timecreated' => (int)$map->timecreated,
                'timemodified' => (int)$map->timemodified,
            ]);
        }
        $this->stashmaps = [];
        $this->restored = false;
    }
}
