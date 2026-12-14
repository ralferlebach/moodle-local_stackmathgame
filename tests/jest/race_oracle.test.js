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
 * The reward race oracle must be able to fail (issue #19).
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { verdict } = require('../load/race_oracle.js');

describe('the reward race oracle', () => {
  test('passes exactly one grant', () => {
    expect(verdict(100, 110, 10)).toBe('ok');
  });
  test('fails a race that granted nothing', () => {
    expect(verdict(100, 100, 10)).toBe('no-award');
  });
  test('fails an over-award', () => {
    expect(verdict(100, 130, 10)).toBe('over-award');
  });
  test('fails an unreadable profile, before or after', () => {
    expect(verdict(-1, 110, 10)).toBe('unreadable');
    expect(verdict(100, -1, 10)).toBe('unreadable');
  });
  test('fails an expected reward of zero, a negative one or none', () => {
    expect(verdict(100, 100, 0)).toBe('invalid-expected');
    expect(verdict(100, 90, -10)).toBe('invalid-expected');
    expect(verdict(100, 110, NaN)).toBe('invalid-expected');
  });
});
