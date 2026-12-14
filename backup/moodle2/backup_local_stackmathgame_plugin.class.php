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
 * Backup of the game configuration of an activity.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Backup of an activity's game configuration (issue #29).
 *
 * What travels with an activity: its game settings (on/off, display name, behaviour
 * requirement), the label and design it uses - by name and slug, never by id, because ids differ
 * between sites - and its direction cards (one per slot, with branching, rewards and narrative).
 * Legacy stash mappings travel too. Stash item ids are written as they are and mapped on restore.
 *
 * What does not: player profiles. They belong to a label (a campaign that can span courses), not
 * to an activity, and a restored or duplicated activity is a new set of scenes whose progress
 * starts empty. createdby/modifiedby travel only with user data.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_local_stackmathgame_plugin extends backup_local_plugin {
    /**
     * Structure attached to the module element.
     *
     * @return backup_plugin_element
     */
    protected function define_module_plugin_structure() {
        $plugin = $this->get_plugin_element();
        $wrapper = new backup_nested_element($this->get_recommended_name());
        $game = new backup_nested_element('stackmathgame', ['id'], [
            'enabled', 'requiresbehaviour', 'configjson', 'teacherdisplayname',
            'labelname', 'labelidnumber', 'labeldescription', 'designslug',
            'timecreated', 'timemodified', 'createdby', 'modifiedby',
        ]);
        $nodes = new backup_nested_element('nodes');
        $node = new backup_nested_element('node', ['id'], [
            'questionid', 'slotnumber', 'nodekey', 'nodetype', 'sortorder', 'configjson', 'timecreated', 'timemodified',
        ]);
        $stashmaps = new backup_nested_element('stashmaps');
        $stashmap = new backup_nested_element('stashmap', ['id'], [
            'slotnumber', 'stashitemid', 'grantquantity', 'mode', 'enabled', 'timecreated', 'timemodified',
        ]);

        $plugin->add_child($wrapper);
        $wrapper->add_child($game);
        $game->add_child($nodes);
        $nodes->add_child($node);
        $game->add_child($stashmaps);
        $stashmaps->add_child($stashmap);

        $userinfo = (bool)$this->get_setting_value('userinfo');
        $authors = $userinfo ? 'g.createdby, g.modifiedby' : 'NULL AS createdby, NULL AS modifiedby';
        $game->set_source_sql(
            "SELECT g.id, g.enabled, g.requiresbehaviour, g.configjson, g.teacherdisplayname,
                    l.name AS labelname, l.idnumber AS labelidnumber, l.description AS labeldescription,
                    d.slug AS designslug, g.timecreated, g.timemodified, {$authors}
               FROM {local_stackmathgame} g
          LEFT JOIN {local_stackmathgame_label} l ON l.id = g.labelid
          LEFT JOIN {local_stackmathgame_design} d ON d.id = g.designid
              WHERE g.cmid = ?",
            [backup::VAR_MODID]
        );
        $node->set_source_sql(
            'SELECT id, questionid, slotnumber, nodekey, nodetype, sortorder, configjson, timecreated, timemodified
               FROM {local_stackmathgame_questionmap}
              WHERE cmid = ?
           ORDER BY slotnumber, id',
            [backup::VAR_MODID]
        );
        $stashmap->set_source_sql(
            'SELECT s.id, s.slotnumber, s.stashitemid, s.grantquantity, s.mode, s.enabled, s.timecreated, s.timemodified
               FROM {local_stackmathgame_stashmap} s
               JOIN {course_modules} cm ON cm.instance = s.quizid
               JOIN {modules} m ON m.id = cm.module AND m.name = ?
              WHERE cm.id = ?',
            [backup_helper::is_sqlparam('quiz'), backup::VAR_MODID]
        );
        if ($userinfo) {
            $game->annotate_ids('user', 'createdby');
            $game->annotate_ids('user', 'modifiedby');
        }
        return $plugin;
    }
}
