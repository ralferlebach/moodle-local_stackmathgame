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
 * The RPG mode draws machines, companions, stage and world from the server's record (issue #30).
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { loadAmd } = require('./amd_loader');

const M = { util: { get_string: (key) => key } };

/**
 * Load the RPG mode from source.
 *
 * @returns {Object} The module.
 */
function loadRpg() {
  return loadAmd('mode/rpg/amd/src/game.js', {
    'local_stackmathgame/game_core': loadAmd('amd/src/game_core.js', {}),
    'core_filters/events': { notifyFilterContentUpdated: () => null },
    'local_stackmathgame/companions': loadAmd('amd/src/companions.js', {}),
  }, { M, URL, Image: window.Image });
}

const seq = (asset, frames = 4) => ({ asset, frames, fps: 8, frameWidth: 200, frameHeight: 150, loop: true });
const TYPES = ['excavator', 'plate', 'forklift', 'press', 'switchbox'];
const MECHANICS = {
  mode: 'rpg',
  version: 2,
  encounters: {
    machines: TYPES.map((id) => ({
      id,
      role: 'enemy',
      sequences: {
        idle: seq(id + '_idle'), action: seq(id + '_action'), reaction: seq(id + '_reaction'),
        tamed: seq(id + '_tamed'), companion: seq(id + '_companion'),
      },
    })),
    order: TYPES,
  },
  companions: { limit: 3 },
  stages: [{ id: 'beginner', minsolved: 0 }, { id: 'advanced', minsolved: 3 }],
  worlds: [{ id: 'site', asset: 'world_site', tileWidth: 2172, tileHeight: 724 }],
};

/**
 * Every asset key the mechanics name, as the runtime receives them.
 *
 * @returns {Object} Key => URL.
 */
function assets() {
  const map = { world_site: '/w.svg' };
  TYPES.forEach((id) => ['idle', 'action', 'reaction', 'tamed', 'companion'].forEach((s) => {
    map[`${id}_${s}`] = `/${id}_${s}.svg`;
  }));
  return map;
}

/**
 * A profile export with the given slots solved, in that order.
 *
 * @param {number[]} order Solved slots.
 * @param {Object} extra More entries by slot.
 * @returns {Object} The export.
 */
function profile(order, extra = {}) {
  const slots = {};
  order.forEach((slot, i) => {
    slots[String(slot)] = { solved: 1, solvedat: 100 + i };
  });
  return { progressjson: JSON.stringify({ slots: Object.assign(slots, extra) }) };
}

/**
 * Start the mode on scene `slot` of an eight-scene quiz.
 *
 * @param {Object} rpg The module.
 * @param {number} slot The scene.
 * @param {Object} prof The profile export.
 * @returns {Object} The handle.
 */
function start(rpg, slot, prof) {
  document.body.innerHTML = `<form id="responseform"><div id="question-9-${slot}" class="que">`
    + `<div class="formulation"><input type="text" name="q9:${slot}_ans1"></div></div></form>`;
  return rpg.init({
    config: { userid: 5, labelid: 2, quizid: 9 },
    profile: prof,
    design: { mechanicsjson: JSON.stringify(MECHANICS) },
    questionmap: [1, 2, 3, 4, 5, 6, 7, 8].map((s) => ({ slotnumber: s, configjson: '{}' })),
    currentslot: slot,
    assets: assets(),
    assetlist: [],
  });
}

const companions = () => Array.from(document.querySelectorAll('.smg-rpg-companion')).map((c) => Number(c.dataset.slot));

beforeEach(() => sessionStorage.clear());

describe('machine encounters in the RPG scene', () => {
  test('the scene shows its own machine, idle until solved', () => {
    start(loadRpg(), 4, profile([]));
    const enemy = document.querySelector('.smg-rpg-enemy');
    expect(enemy.dataset.smgMachine).toBe('press');
    expect(enemy.dataset.smgSequence).toBe('idle');
    expect(enemy.querySelector('.smg-rpg-strip').style.backgroundImage).toContain('press_idle');
    expect(document.querySelector('.smg-rpg-stage').dataset.smgWorld).toBe('site');
  });

  test('companions are the last n tamed encounters, in the order of taming', () => {
    start(loadRpg(), 8, profile([6, 1, 2, 7, 3]));
    expect(companions()).toEqual([2, 7, 3]);
    expect(document.querySelector('.smg-rpg-companions').dataset.smgLimit).toBe('3');
    expect(document.querySelector('.smg-rpg-stage').dataset.smgTamed).toBe('5');
    expect(document.querySelector('.smg-rpg-player').dataset.smgStage).toBe('advanced');
  });

  test('a wrong or partial answer adds no companion; a first solve tames the machine', () => {
    const rpg = loadRpg();
    const handle = start(rpg, 3, profile([1, 2]));
    expect(companions()).toEqual([1, 2]);

    handle.onAnswer({ slot: 3, cannext: false, firstsolve: false, profile: profile([1, 2], { 3: { solved: 0, fraction: 0.5 } }) });
    expect(companions()).toEqual([1, 2]);
    expect(document.querySelector('.smg-rpg-enemy').dataset.smgSequence).toBe('idle');

    handle.onAnswer({ slot: 3, cannext: true, firstsolve: true, profile: profile([1, 2, 3]) });
    expect(companions()).toEqual([1, 2, 3]);
    expect(document.querySelector('.smg-rpg-enemy').dataset.smgSequence).toBe('tamed');

    // Solving it again changes nothing.
    handle.onAnswer({ slot: 3, cannext: true, firstsolve: false, profile: profile([1, 2, 3]) });
    expect(companions()).toEqual([1, 2, 3]);
  });

  test('a reload or going back shows the same companions', () => {
    const rpg = loadRpg();
    start(rpg, 5, profile([1, 2, 3, 4]));
    const first = companions();
    start(rpg, 2, profile([1, 2, 3, 4]));
    expect(companions()).toEqual(first);
    expect(document.querySelector('.smg-rpg-enemy').dataset.smgSequence).toBe('tamed');
  });

  test('missing artwork is marked, never a broken image', () => {
    const rpg = loadRpg();
    document.body.innerHTML = '<form id="responseform"><div id="question-9-1" class="que">'
      + '<div class="formulation"></div></div></form>';
    rpg.init({
      config: {}, profile: profile([]), design: { mechanicsjson: JSON.stringify(MECHANICS) },
      questionmap: [{ slotnumber: 1, configjson: '{}' }], currentslot: 1, assets: {}, assetlist: [],
    });
    expect(document.querySelector('.smg-rpg-enemy').classList.contains('is-missing-art')).toBe(true);
  });

  test('a legacy design without machines keeps its troll', () => {
    const rpg = loadRpg();
    document.body.innerHTML = '<form id="responseform"><div id="question-9-1" class="que">'
      + '<div class="formulation"></div></div></form>';
    rpg.init({
      config: {}, profile: profile([]), design: { mechanicsjson: '{"mode":"rpg","version":1}' },
      questionmap: [{ slotnumber: 1, configjson: '{}' }], currentslot: 1, assets: {}, assetlist: [],
    });
    expect(document.querySelector('.smg-rpg-enemy').classList.contains('is-troll')).toBe(true);
    expect(document.querySelector('.smg-rpg-companions')).toBeNull();
  });
});
