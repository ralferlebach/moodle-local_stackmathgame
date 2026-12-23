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

/**
 * The sequences, the hero's stage, the worlds and what is cleaned up (issue #30, AK02/04/08/09/10, D06).
 */
describe('sequences, worlds and stages', () => {
  const fs = require('fs');
  const path = require('path');
  const FIXTURE = path.join(__dirname, '../fixtures/designs/rpg_industry');
  const design = JSON.parse(fs.readFileSync(path.join(FIXTURE, 'mechanics.json'), 'utf8'));
  const slots = JSON.parse(fs.readFileSync(path.join(FIXTURE, 'manifest.json'), 'utf8')).assetslots;
  const files = (without = []) => Object.fromEntries(Object.keys(slots).filter((k) => !without.includes(k)).map((k) => [k, `/${slots[k]}`]));

  const open = (rpg, slot, prof, extra = {}) => {
    document.body.innerHTML = `<form id="responseform"><div id="question-9-${slot}" class="que">`
      + `<div class="formulation"><input type="text" name="q9:${slot}_ans1"></div></div></form>`;
    return rpg.init({
      config: { userid: 5, labelid: 2, quizid: 9, level: extra.level },
      profile: prof,
      design: { mechanicsjson: JSON.stringify(extra.design || design) },
      questionmap: [1, 2, 3, 4, 5, 6, 7, 8].map((s) => ({ slotnumber: s, configjson: '{}' })),
      currentslot: slot,
      assets: files(extra.without),
      assetlist: [],
    });
  };
  const stage = () => document.querySelector('.smg-rpg-stage');
  const hero = () => document.querySelector('.smg-rpg-player');
  const enemy = () => document.querySelector('.smg-rpg-enemy');
  const reduceMotion = (reduce) => {
    window.matchMedia = () => ({ matches: reduce });
  };

  beforeEach(() => {
    jest.useFakeTimers();
    reduceMotion(false);
  });
  afterEach(() => {
    window.dispatchEvent(new Event('pagehide'));
    jest.useRealTimers();
    delete window.matchMedia;
  });

  test('the solve plays windup, throw with one tool, reaction, recovery, celebration and ends idle', () => {
    const handle = open(loadRpg(), 1, profile([]));
    const seen = [];
    const machine = [];
    handle.onAnswer({ slot: 1, cannext: true, firstsolve: true, profile: profile([1]) });
    // Tamed at once: the state does not wait for the pictures, and neither do the controls.
    expect(enemy().dataset.smgSequence).toBe('tamed');
    expect(companions()).toEqual([1]);
    let tools = 0;
    for (let i = 0; i < 60; i++) {
      jest.advanceTimersByTime(50);
      const now = hero().dataset.smgSequence;
      if (seen[seen.length - 1] !== now) {
        seen.push(now);
      }
      if (machine[machine.length - 1] !== enemy().dataset.smgPlaying) {
        machine.push(enemy().dataset.smgPlaying);
      }
      const flying = document.querySelectorAll('.smg-rpg-projectile').length;
      tools = Math.max(tools, flying);
      expect(flying === 1).toBe(now === 'throw');
    }
    expect(seen).toEqual(['windup', 'throw', 'recovery', 'celebrate', 'idle']);
    expect(machine).toEqual(['idle', 'reaction', 'tamed']);
    expect(tools).toBe(1);
    expect(jest.getTimerCount()).toBe(0);
  });

  test('a wrong answer plays the machine\'s move and changes nothing else', () => {
    const handle = open(loadRpg(), 1, profile([]));
    handle.onAnswer({ slot: 1, cannext: false, firstsolve: false, profile: profile([]) });
    expect(enemy().dataset.smgPlaying).toBe('action');
    expect(enemy().dataset.smgSequence).toBe('idle');
    expect(companions()).toEqual([]);
    jest.advanceTimersByTime(1000);
    expect(enemy().dataset.smgPlaying).toBe('idle');
  });

  test('reduced motion shows the end state at once: no timer, no tool, no animation', () => {
    reduceMotion(true);
    const handle = open(loadRpg(), 1, profile([]));
    handle.onAnswer({ slot: 1, cannext: true, firstsolve: true, profile: profile([1]) });
    expect(jest.getTimerCount()).toBe(0);
    expect(document.querySelector('.smg-rpg-projectile')).toBeNull();
    expect(enemy().dataset.smgPlaying).toBe('tamed');
    document.querySelectorAll('.smg-rpg-machine .smg-rpg-strip, .smg-rpg-companion .smg-rpg-strip')
      .forEach((el) => expect(el.style.animation).toBe('none'));
  });

  test('a new answer and leaving the page end what is still playing', () => {
    const handle = open(loadRpg(), 1, profile([]));
    handle.onAnswer({ slot: 1, cannext: true, firstsolve: true, profile: profile([1]) });
    jest.advanceTimersByTime(500);
    expect(document.querySelectorAll('.smg-rpg-projectile')).toHaveLength(1);
    handle.onAnswer({ slot: 1, cannext: true, firstsolve: false, profile: profile([1]) });
    expect(document.querySelector('.smg-rpg-projectile')).toBeNull();
    expect(jest.getTimerCount()).toBe(0);
    expect(hero().dataset.smgSequence).toBe('idle');
    expect(enemy().dataset.smgPlaying).toBe('tamed');

    const again = open(loadRpg(), 2, profile([1]));
    again.onAnswer({ slot: 2, cannext: true, firstsolve: true, profile: profile([1, 2]) });
    expect(jest.getTimerCount()).toBeGreaterThan(0);
    window.dispatchEvent(new Event('pagehide'));
    expect(jest.getTimerCount()).toBe(0);
  });

  test('a one-shot ends on its last frame, a loop runs through', () => {
    const handle = open(loadRpg(), 1, profile([]));
    const strip = () => enemy().firstChild.style;
    expect(strip().animation).toMatch(/^smg-rpg-play \d+ms steps\(4\) infinite$/);
    handle.onAnswer({ slot: 1, cannext: false, firstsolve: false, profile: profile([]) });
    expect(strip().animation).toMatch(/^smg-rpg-play-once 500ms steps\(4, jump-none\) 1 forwards$/);
    // Three of four frames to the left: the fourth fills the window.
    expect(strip().getPropertyValue('--smg-last')).toBe('-75.0000%');
  });

  test('the ground anchor puts the feet, not the frame, on the ground', () => {
    const lifted = JSON.parse(JSON.stringify(design));
    lifted.encounters.machines[0].sequences.idle.anchorY = 0.9;
    open(loadRpg(), 1, profile([]), { design: lifted });
    expect(enemy().style.transform).toBe('translateY(10.00%) scaleX(-1)');
  });

  test('the machine says in words and with a mark whether it is tamed', () => {
    const handle = open(loadRpg(), 1, profile([]));
    expect(enemy().getAttribute('role')).toBe('img');
    expect(enemy().getAttribute('aria-label')).toBe('encounterwild');
    expect(enemy().querySelector('.smg-rpg-tag').textContent).toBe('?');
    handle.onAnswer({ slot: 1, cannext: true, firstsolve: true, profile: profile([1]) });
    expect(enemy().getAttribute('aria-label')).toBe('encountertamed');
    expect(enemy().querySelector('.smg-rpg-tag').textContent).toBe('\u2713');
  });

  test('a level opens with the section that leads into its world and each scene stands further along', () => {
    const at = [];
    [0, 1, 2, 5].forEach((position) => {
      open(loadRpg(), position + 1, profile([]), { level: { index: 1, position } });
      const sections = Array.from(document.querySelectorAll('.smg-rpg-world-track > div'));
      expect(sections.map((el) => el.dataset.smgSection)).toEqual(['enter_site', 'world_site']);
      const width = sections.reduce((sum, el) => sum + parseFloat(el.style.width), 0);
      at.push(Number(stage().dataset.smgWorldpos));
      // Never a bare edge: the strip covers the stage where it stands and where it starts from.
      expect(width).toBeGreaterThanOrEqual(at[at.length - 1] + 25 + 100);
      expect(at[at.length - 1] - 25).toBeGreaterThanOrEqual(0);
    });
    expect(at).toEqual([25, 75, 125, 275]);
  });

  test('going on scrolls on, going back scrolls back, a reload stands still', () => {
    const rpg = loadRpg();
    const from = () => [stage().style.getPropertyValue('--smg-from'), stage().style.getPropertyValue('--smg-to')].map(parseFloat);
    open(rpg, 2, profile([1]), { level: { index: 0, position: 1 } });
    expect(stage().classList.contains('is-walking')).toBe(false);
    open(rpg, 3, profile([1, 2]), { level: { index: 0, position: 2 } });
    expect(stage().classList.contains('is-walking')).toBe(true);
    expect(hero().dataset.smgSequence).toBe('run');
    expect(from()[0]).toBeGreaterThan(from()[1]);
    jest.advanceTimersByTime(1000);
    expect(stage().classList.contains('is-walking')).toBe(false);
    expect(hero().dataset.smgSequence).toBe('idle');
    open(rpg, 2, profile([1, 2]), { level: { index: 0, position: 1 } });
    expect(from()[0]).toBeLessThan(from()[1]);
    open(rpg, 2, profile([1, 2]), { level: { index: 0, position: 1 } });
    expect(stage().classList.contains('is-walking')).toBe(false);
  });

  test('a world without artwork keeps the classic background, a missing entry section is left out', () => {
    open(loadRpg(), 1, profile([]), { without: ['world_village'] });
    expect(document.querySelector('.smg-rpg-world')).toBeNull();
    open(loadRpg(), 1, profile([]), { without: ['enter_village'] });
    expect(Array.from(document.querySelectorAll('.smg-rpg-world-track > div')).map((el) => el.dataset.smgSection)).toEqual(['world_village']);
  });

  test('the hero wears the gear of the stage reached; own sequences replace it, missing ones fall back', () => {
    const gear = () => hero().querySelector('.smg-rpg-gear');
    open(loadRpg(), 8, profile([1, 2, 3, 4, 5, 6]));
    expect(hero().dataset.smgStage).toBe('expert');
    expect(gear().style.backgroundImage).toContain('gear_expert');
    const staged = JSON.parse(JSON.stringify(design));
    const own = (asset) => ({ ...design.hero.sequences.idle, asset });
    staged.stages[2].sequences = { idle: own('hero_run'), run: own('not_shipped') };
    open(loadRpg(), 8, profile([1, 2, 3, 4, 5, 6]), { design: staged });
    expect(hero().firstChild.style.backgroundImage).toContain('hero_run');
    expect(gear() === null || gear().hidden).toBe(true);
    // The walk's own strip is not shipped: the hero's common one, with the gear over it.
    open(loadRpg(), 7, profile([1, 2, 3, 4, 5, 6]), { design: staged });
    expect(hero().dataset.smgSequence).toBe('run');
    expect(hero().firstChild.style.backgroundImage).toContain('hero_run');
    expect(gear().hidden).toBe(false);
  });

  test('late profile data redraws the scene from the record', () => {
    const rpg = loadRpg();
    document.body.innerHTML = '<form id="responseform"><div id="question-9-3" class="que"><div class="formulation"></div></div></form>';
    const state = {
      config: { userid: 5, labelid: 2, quizid: 9 }, profile: null, navigation: null,
      design: { mechanicsjson: JSON.stringify(design) },
      questionmap: [1, 2, 3].map((s) => ({ slotnumber: s, configjson: '{}' })), currentslot: 3, assets: files(), assetlist: [],
    };
    const handle = rpg.init(state);
    expect(companions()).toEqual([]);
    state.profile = profile([1, 3]);
    state.navigation = { action: 'continue', url: '/next', nextslot: 4, label: 'Next' };
    handle.onLate();
    expect(companions()).toEqual([1, 3]);
    expect(enemy().dataset.smgSequence).toBe('tamed');
    expect(document.querySelector('.smg-rpg-next').getAttribute('href')).toBe('/next');
    expect(document.querySelector('[data-smg-hud="fairies"]').textContent).toBe('2');
  });
});
