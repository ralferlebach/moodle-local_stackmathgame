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
 * Machine friends, companions, worlds and hero stages (issue #30, D01/D05/D06).
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { loadAmd } = require('./amd_loader');

const Companions = loadAmd('amd/src/companions.js', {});

const seq = (asset) => ({ asset, frames: 6, fps: 12, frameWidth: 256, frameHeight: 192, loop: true });
const machine = (id) => ({
  id,
  role: 'enemy',
  sequences: {
    idle: seq(id + '_idle'), action: seq(id + '_action'), reaction: seq(id + '_reaction'),
    tamed: seq(id + '_tamed'), companion: seq(id + '_companion'),
  },
});
const TYPES = ['excavator', 'plate', 'forklift', 'press', 'switchbox'];
const mechanics = (limit) => ({
  encounters: { machines: TYPES.map(machine), order: TYPES },
  companions: { limit },
  stages: [{ id: 'beginner', minsolved: 0 }, { id: 'advanced', minsolved: 3 }, { id: 'expert', minsolved: 6 }],
  worlds: ['village', 'site', 'city', 'steelworks', 'motorway'].map((id) => ({ id, asset: 'world_' + id })),
});

/**
 * The server's scene entries after solving the given slots in that order.
 *
 * @param {number[]} order Slots in the order they were solved.
 * @returns {Object} Slot => entry.
 */
function solved(order) {
  const slots = {};
  order.forEach((slot, i) => {
    slots[String(slot)] = { solved: 1, fraction: 1, solvedat: 1000 + i };
  });
  return slots;
}

describe('encounters', () => {
  test('a design without machines is a legacy design', () => {
    expect(Companions.encountersOf({ mode: 'rpg', version: 1 })).toBeNull();
    expect(Companions.machineForSlot(1, {})).toBeNull();
    expect(Companions.tamedEncounters(solved([1]), {})).toEqual([]);
  });
  test('all five types appear, and the order repeats past the list', () => {
    const m = mechanics(5);
    expect([1, 2, 3, 4, 5].map((s) => Companions.machineForSlot(s, m).id)).toEqual(TYPES);
    expect(Companions.machineForSlot(6, m).id).toBe('excavator');
    expect(Companions.machineForSlot(8, m).id).toBe('forklift');
  });
  test('a design can pin a machine to a slot', () => {
    const m = mechanics(5);
    m.encounters.slots = { 2: 'press' };
    expect(Companions.machineForSlot(2, m).id).toBe('press');
  });
});

describe('companions', () => {
  test('only solved scenes count - wrong and partial answers add none', () => {
    const slots = {
      1: { solved: 1, solvedat: 10 },
      2: { solved: 0, fraction: 0.5, state: 'complete' },
      3: { solved: 0, fraction: 0, state: 'gradedwrong' },
    };
    const tamed = Companions.tamedEncounters(slots, mechanics(5));
    expect(tamed.map((t) => t.slot)).toEqual([1]);
  });
  test('encounters, not types: eight solves with repeated types give eight companions', () => {
    const tamed = Companions.tamedEncounters(solved([1, 2, 3, 4, 5, 6, 7, 8]), mechanics(7));
    expect(tamed).toHaveLength(8);
    expect(tamed.filter((t) => t.machine.id === 'excavator').map((t) => t.slot)).toEqual([1, 6]);
  });
  test.each([3, 5, 7])('the last %i tamed encounters walk with the hero, oldest first', (limit) => {
    const tamed = Companions.tamedEncounters(solved([1, 2, 3, 4, 5, 6, 7, 8]), mechanics(limit));
    const visible = Companions.visibleCompanions(tamed, Companions.limitOf(mechanics(limit)));
    expect(visible).toHaveLength(limit);
    expect(visible.map((v) => v.slot)).toEqual([1, 2, 3, 4, 5, 6, 7, 8].slice(8 - limit));
  });
  test('a new companion replaces only the oldest visible one', () => {
    const before = Companions.visibleCompanions(Companions.tamedEncounters(solved([1, 2, 3]), mechanics(3)), 3);
    const after = Companions.visibleCompanions(Companions.tamedEncounters(solved([1, 2, 3, 4]), mechanics(3)), 3);
    expect(before.map((v) => v.slot)).toEqual([1, 2, 3]);
    expect(after.map((v) => v.slot)).toEqual([2, 3, 4]);
  });
  test('the order is the order of solving, not the slot order, and stable across reloads', () => {
    const order = [5, 2, 8, 1];
    const first = Companions.tamedEncounters(solved(order), mechanics(5)).map((t) => t.slot);
    const reload = Companions.tamedEncounters(JSON.parse(JSON.stringify(solved(order))), mechanics(5)).map((t) => t.slot);
    expect(first).toEqual(order);
    expect(reload).toEqual(first);
  });
  test('repeating a solved scene does not move or double its companion', () => {
    const slots = solved([1, 2, 3]);
    slots['1'].attempts = 4;
    slots['1'].lastsubmitted = 99999;
    const tamed = Companions.tamedEncounters(slots, mechanics(5));
    expect(tamed.map((t) => t.slot)).toEqual([1, 2, 3]);
  });
  test('an undeclared limit falls back to five, an invalid one too', () => {
    expect(Companions.limitOf({})).toBe(5);
    expect(Companions.limitOf({ companions: { limit: 4 } })).toBe(5);
    expect(Companions.limitOf({ companions: { limit: 7 } })).toBe(7);
  });
});

describe('hero stages and worlds', () => {
  test('the highest stage reached applies', () => {
    const m = mechanics(5);
    expect(Companions.stageFor(0, m).id).toBe('beginner');
    expect(Companions.stageFor(2, m).id).toBe('beginner');
    expect(Companions.stageFor(3, m).id).toBe('advanced');
    expect(Companions.stageFor(8, m).id).toBe('expert');
    expect(Companions.stageFor(3, {})).toBeNull();
  });
  test('one world per level, in the declared order', () => {
    const m = mechanics(5);
    expect([0, 1, 2, 3, 4, 5].map((i) => Companions.worldFor(i, m).id))
      .toEqual(['village', 'site', 'city', 'steelworks', 'motorway', 'village']);
  });
});

describe('sprite sequences', () => {
  test('a looping strip steps through every frame', () => {
    const style = Companions.sequenceStyle(seq('x'), false);
    expect(style.frames).toBe(6);
    expect(style.stripWidth).toBe(6 * 256);
    expect(style.animation).toBe('smg-sprite-strip 0.500s steps(6, jump-none) infinite');
  });
  test('a one-shot stops on its last frame', () => {
    expect(Companions.sequenceStyle({ ...seq('x'), loop: false }, false).animation).toMatch(/1 forwards$/);
  });
  test('reduced motion shows the first frame, unanimated', () => {
    expect(Companions.sequenceStyle(seq('x'), true).animation).toBe('');
  });
  test('nonsense geometry is clamped, never NaN', () => {
    const style = Companions.sequenceStyle({ frames: 'x', fps: -3 }, false);
    expect(style.frames).toBe(1);
    expect(style.animation).toBe('');
  });
});

describe('the server decides, the browser draws (L30a)', () => {
  const server = (count, limit) => {
    const tamed = Array.from({ length: count }, (_, i) => ({
      encounter: 'q' + (100 + i), slot: i + 1, machine: TYPES[i % TYPES.length], order: 1000 + i,
    }));
    return { limit, count, tamed, visible: tamed.slice(Math.max(0, count - limit)), stage: count >= 6 ? 'expert' : 'advanced' };
  };
  test.each([3, 5, 7])('limit %i: the server\'s last n are drawn, oldest first, with their machines', (limit) => {
    const decided = Companions.fromServer(server(9, limit), mechanics(limit));
    expect(decided.count).toBe(9);
    expect(decided.limit).toBe(limit);
    expect(decided.visible.map((t) => t.slot)).toEqual(Array.from({ length: limit }, (_, i) => 10 - limit + i));
    expect(decided.visible.every((t) => t.machine && t.machine.sequences.companion)).toBe(true);
    // Eight or more distinct encounters, machine types repeating.
    expect(new Set(decided.tamed.map((t) => t.encounter)).size).toBe(9);
    expect(decided.tamed.filter((t) => t.machine.id === 'excavator').length).toBe(2);
    expect(decided.stage.id).toBe('expert');
  });
  test('an encounter whose machine the design no longer has is not drawn', () => {
    const state = server(2, 3);
    state.tamed[0].machine = 'gone';
    state.visible[0].machine = 'gone';
    const decided = Companions.fromServer(state, mechanics(3));
    expect(decided.visible.map((t) => t.slot)).toEqual([2]);
    expect(decided.count).toBe(2);
  });
  test('nothing from the server, or a legacy design: no decision here', () => {
    expect(Companions.fromServer(null, mechanics(3))).toBeNull();
    expect(Companions.fromServer(server(2, 3), {})).toBeNull();
  });
});
