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
 * Read a profile value the way the oracle trusts it: a non-negative whole number, or NaN.
 *
 * Number() turns null, "" and " " into 0 - a missing or emptied profile would read as "zero XP"
 * and could pass as a real baseline. Anything that is not already a finite whole number of XP is
 * unreadable here.
 *
 * @param {*} value The raw value from the profile.
 * @returns {number} The value, or NaN when it is not a readable XP amount.
 */
function readable(value) {
  if (typeof value === 'number') {
    return Number.isInteger(value) && value >= 0 ? value : NaN;
  }
  if (typeof value === 'string' && /^\d+$/.test(value.trim())) {
    return Number(value.trim());
  }
  return NaN;
}

/**
 * Judge a race from the XP before and after it.
 *
 * Every input must be a finite whole number: NaN, Infinity, fractions and negatives fail, so no
 * arithmetic on a broken value can slip through both comparisons.
 *
 * @param {number} baseline XP before the race.
 * @param {number} finalxp XP after the race.
 * @param {number} expected The reward of exactly one solve, times the number of scenes.
 * @returns {string} "ok", or the reason the run fails: invalid-expected, unreadable,
 *     over-award, no-award.
 */
function verdict(baseline, finalxp, expected) {
  if (!Number.isInteger(expected) || expected <= 0) {
    return 'invalid-expected';
  }
  if (!Number.isInteger(baseline) || baseline < 0 || !Number.isInteger(finalxp) || finalxp < 0) {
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

/** @type {string[]} Question states an answered question can be in during an attempt. */
const ANSWERED = ['gradedright', 'complete'];

/** @type {string[]} How the quiz reports a question nobody has answered yet. */
const UNANSWERED = ['todo', 'notyetanswered'];

/**
 * Judge the question engine's record of the race: every scene answered with the full mark.
 *
 * XP alone cannot tell a graded answer from a reward written some other way; the attempt's own
 * record can. Under the game's behaviour a right answer during an attempt is in state
 * "complete" (adaptivemultipart), so the state says "answered and graded" and the mark says
 * "fully right": both are needed.
 *
 * @param {Object<number, {state: string, mark: number, maxmark: number}>} questions By slot.
 * @param {number[]} slots The slots the race answered.
 * @returns {string} "ok", or the reason for the first failing scene: missing, not-graded, not-full.
 */
function gradedVerdict(questions, slots) {
  if (!Array.isArray(slots) || slots.length === 0) {
    return 'invalid-slots';
  }
  for (const slot of slots) {
    const q = questions ? questions[slot] : undefined;
    if (!q) {
      return `missing:${slot}`;
    }
    if (!ANSWERED.includes(q.state)) {
      return `not-graded:${slot}`;
    }
    const mark = Number(q.mark);
    const maxmark = Number(q.maxmark);
    if (!Number.isFinite(mark) || !Number.isFinite(maxmark) || maxmark <= 0 || mark < maxmark) {
      return `not-full:${slot}`;
    }
  }
  return 'ok';
}

/**
 * Whether a scene is unanswered, as a fresh fixture must be.
 *
 * @param {string} state Question state or state class.
 * @returns {boolean} True when nothing has been answered yet.
 */
function unanswered(state) {
  return UNANSWERED.includes(state);
}

module.exports = { verdict, readable, gradedVerdict, unanswered };
