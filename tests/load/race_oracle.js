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
 * The decision of the reward race (issue #19): exactly one grant, or the run fails.
 *
 * CommonJS so that k6 (require) and Jest can both load it.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Judge a race from the XP before and after it.
 *
 * @param {number} baseline XP before the race, -1 when unreadable.
 * @param {number} finalxp XP after the race, -1 when unreadable.
 * @param {number} expected The reward of exactly one solve.
 * @returns {string} "ok", or the reason the run fails: invalid-expected, unreadable,
 *     over-award, no-award.
 */
function verdict(baseline, finalxp, expected) {
  if (!(Number(expected) > 0)) {
    return 'invalid-expected';
  }
  if (!(baseline >= 0) || !(finalxp >= 0)) {
    return 'unreadable';
  }
  const gained = finalxp - baseline;
  if (gained > expected) {
    return 'over-award';
  }
  if (gained < expected) {
    return 'no-award';
  }
  return 'ok';
}

module.exports = { verdict };
