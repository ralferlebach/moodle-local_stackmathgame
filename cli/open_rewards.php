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
 * List and settle rewards that are owed but whose quantity nothing recorded shows (issue #24).
 *
 * Solves from before 2026122300 did not record how many items they earned. When such a reward is still
 * owed and its configuration was changed since, the plugin neither pays today's quantity nor drops the
 * debt: it stays open until it is settled here. Each settlement goes through the ordinary grant - same
 * checks, same ledger - so nothing is paid twice.
 *
 * @package    local_stackmathgame
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_stackmathgame\local\integration\stash_bridge;

$help = "List and settle owed rewards of unknown quantity.\n\n"
    . "Without options: lists the open rewards.\n\n"
    . "Options:\n"
    . "--profile=ID     The game profile, as listed.\n"
    . "--cmid=ID        The activity, as listed.\n"
    . "--scene=KEY      The scene, as listed.\n"
    . "--pay=N          Pay N items for it.\n"
    . "--close          Close it unpaid.\n"
    . "-h, --help       Print out this help.\n";

[$options, $unrecognised] = cli_get_params(
    ['help' => false, 'profile' => null, 'cmid' => null, 'scene' => null, 'pay' => null, 'close' => false],
    ['h' => 'help']
);
if ($unrecognised) {
    cli_error('Unknown option(s): ' . implode(', ', $unrecognised));
}
if (!empty($options['help'])) {
    cli_writeln($help);
    exit(0);
}

$debts = stash_bridge::open_debts();
$settle = $options['pay'] !== null || !empty($options['close']);
if (!$settle) {
    foreach ($debts as $debt) {
        cli_writeln(sprintf(
            '--profile=%d --cmid=%d --scene=%s  user %d, block_stash item %d, solved %s: %s',
            $debt['profileid'],
            $debt['cmid'],
            $debt['key'],
            $debt['userid'],
            (int)($debt['note']['stashitemid'] ?? 0),
            $debt['solvedat'] ? userdate($debt['solvedat'], '%Y-%m-%d %H:%M') : '?',
            (string)$debt['note']['unresolved']
        ));
    }
    cli_writeln(count($debts) . ' open.');
    exit(0);
}

if ($options['pay'] !== null && (!empty($options['close']) || !preg_match('/^[1-9][0-9]{0,5}$/', (string)$options['pay']))) {
    cli_error('Give either --pay with a positive number or --close.');
}
$chosen = array_values(array_filter($debts, static fn(array $debt): bool =>
    (string)$debt['profileid'] === (string)$options['profile']
        && (string)$debt['cmid'] === (string)$options['cmid']
        && $debt['key'] === (string)$options['scene']));
if (count($chosen) !== 1) {
    cli_error('No such open reward. Run without options for the list.');
}
$result = stash_bridge::settle_open_debt($chosen[0], (int)($options['pay'] ?? 0));
if ($result === null) {
    cli_error('Not owed any more: paid, reset or settled meanwhile.');
}
if (!empty($result['queued'])) {
    cli_writeln('Settled; it could not be paid right now and is retried by cron.');
} else if (!empty($result['refused'])) {
    cli_writeln('Closed unpaid (' . $result['refused'] . ').');
} else {
    cli_writeln('Paid ' . (int)$options['pay'] . ' x ' . $result['itemkey'] . '.');
}
