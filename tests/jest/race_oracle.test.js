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

const { verdict, readable, gradedVerdict, unanswered } = require('../load/race_oracle.js');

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
  test('fails NaN, Infinity, fractions and negatives everywhere', () => {
    for (const bad of [NaN, Infinity, -Infinity, 10.5, -1, undefined, null]) {
      expect(verdict(bad, 110, 10)).toBe('unreadable');
      expect(verdict(100, bad, 10)).toBe('unreadable');
    }
    expect(verdict(100, 110, Infinity)).toBe('invalid-expected');
    expect(verdict(100, 110, 10.5)).toBe('invalid-expected');
  });
  test('a wrong expected value fails a correct race', () => {
    expect(verdict(100, 110, 20)).toBe('no-award');
    expect(verdict(100, 110, 5)).toBe('over-award');
  });
});

describe('reading a profile value', () => {
  test('accepts whole non-negative numbers, also as digits', () => {
    expect(readable(0)).toBe(0);
    expect(readable(110)).toBe(110);
    expect(readable('110')).toBe(110);
  });
  test('turns null, empty and anything else into NaN, never into 0', () => {
    for (const bad of [null, undefined, '', ' ', 'abc', '1e3', -5, 1.5, NaN, Infinity, {}, [], true]) {
      expect(readable(bad)).toBeNaN();
    }
  });
  test('an unreadable final profile fails the race', () => {
    expect(verdict(readable('100'), readable(null), 10)).toBe('unreadable');
    expect(verdict(readable(''), readable('110'), 10)).toBe('unreadable');
  });
});

describe('the question engine record of the race', () => {
  const full = { state: 'complete', mark: '1.00', maxmark: '1.00' };
  test('passes when every scene is answered with the full mark', () => {
    expect(gradedVerdict({1: full, 2: full}, [1, 2])).toBe('ok');
    expect(gradedVerdict({1: { state: 'gradedright', mark: 2, maxmark: 2 }}, [1])).toBe('ok');
  });
  test('a fresh fixture is one nobody answered', () => {
    expect(unanswered('notyetanswered')).toBe(true);
    expect(unanswered('todo')).toBe(true);
    for (const state of ['complete', 'answersaved', 'gradedright', 'invalid', undefined]) {
      expect(unanswered(state)).toBe(false);
    }
  });
  test('fails a scene not graded, graded partly or wrong, or missing', () => {
    expect(gradedVerdict({1: { state: 'todo', mark: null, maxmark: 1 }}, [1])).toBe('not-graded:1');
    expect(gradedVerdict({1: { state: 'invalid', mark: 0, maxmark: 1 }}, [1])).toBe('not-graded:1');
    expect(gradedVerdict({1: { state: 'complete', mark: '0.25', maxmark: '1.00' }}, [1])).toBe('not-full:1');
    expect(gradedVerdict({1: { state: 'complete', mark: '0.00', maxmark: '1.00' }}, [1])).toBe('not-full:1');
    expect(gradedVerdict({1: { state: 'complete', mark: null, maxmark: null }}, [1])).toBe('not-full:1');
    expect(gradedVerdict({1: full}, [1, 2])).toBe('missing:2');
    expect(gradedVerdict(null, [1])).toBe('missing:1');
    expect(gradedVerdict({1: full}, [])).toBe('invalid-slots');
  });
});
