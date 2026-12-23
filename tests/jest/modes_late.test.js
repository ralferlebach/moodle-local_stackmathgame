/* eslint-env jest */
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

/**
 * Escape game and mentor: the stage stands without the optional answers of the start, and takes them
 * when they arrive (issue #20, AK04).
 *
 * @module     local_stackmathgame/tests/modes_late
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { loadAmd } = require('./amd_loader');

const M = { util: { get_string: (key) => key }, cfg: { wwwroot: '' } };
const NEXT = { action: 'continue', nextslot: 2, url: '/next', label: 'Next scene' };

/**
 * Start a mode on scene 1 with nothing but the configuration.
 *
 * @param {string} mode The mode's directory.
 * @returns {{state: Object, handle: Object}} What the engine holds and what the mode returned.
 */
function start(mode) {
  document.head.innerHTML = '';
  document.body.className = '';
  document.body.innerHTML = '<form id="responseform"><div class="smg-runtime-shell"></div>'
    + '<div id="question-9-1" class="que"><div class="content">'
    + '<div class="formulation"><p>Differentiate</p><input type="text" name="q9:1_ans1"></div></div></div></form>';
  const module = loadAmd(`mode/${mode}/amd/src/game.js`, {
    jquery: window.jQuery,
    'local_stackmathgame/game_core': loadAmd('amd/src/game_core.js', {}),
    'core_filters/events': { notifyFilterContentUpdated: () => null },
  }, { M, URL, Image: window.Image });
  const state = {
    config: { userid: 5, labelid: 2, quizid: 9 }, profile: null, narrative: [], navigation: null, design: {},
    questionmap: [1, 2].map((s) => ({ slotnumber: s, configjson: '{}' })), currentslot: 1, assets: {}, assetlist: [],
  };
  return { state, handle: module.init(state) };
}

describe.each(['exitgames', 'wisewizzard'])('%s with late data', (mode) => {
  const open = () => document.querySelectorAll('a[href="/next"]').length;

  test('the question is on the stage and answerable before the profile is there', () => {
    start(mode);
    const field = document.querySelector('[name="q9:1_ans1"]');
    expect(field).not.toBeNull();
    expect(field.disabled).toBe(false);
    expect(open()).toBe(0);
  });

  test('the way on opens when the record of an earlier solve arrives, not before', () => {
    const { state, handle } = start(mode);
    state.navigation = NEXT;
    handle.onLate();
    expect(open()).toBe(0);
    state.profile = { progressjson: JSON.stringify({ slots: { 1: { solved: 1, solvedat: 10 } } }) };
    handle.onLate();
    expect(open()).toBeGreaterThan(0);
  });

  test('what the player typed meanwhile stays', () => {
    const { state, handle } = start(mode);
    document.querySelector('[name="q9:1_ans1"]').value = 'x^3';
    state.profile = { progressjson: '{"slots":{"1":{"solved":1}}}' };
    state.navigation = NEXT;
    handle.onLate();
    expect(document.querySelector('[name="q9:1_ans1"]').value).toBe('x^3');
  });
});
