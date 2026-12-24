/**
 * Machine friends follow the hero (issue #30, D02/D05).
 *
 * Each of the five machine types is first answered wrong (graded, feedback, nothing tamed).
 * Seeded with "seed industry": eight STACK scenes in the synthetic industry design (imported as a
 * Studio package), companion limit 3, scene 3 leading on to scene 5. The player first answers
 * wrong (no companion), then tames all eight encounters - five machine types, so the excavator,
 * the plate and the forklift come twice - and sees the companions follow the server's record (issue
 * #30, L30a): one per tamed encounter, the oldest one replaced once the limit is reached, the same
 * after a reload, after going back and forward, never one for a repeat. The hero's gear stage moves
 * up at three and six tamed machines. At the design limits 5 and 7 the last five or seven tamed
 * encounters are drawn - wide and on a phone, with reduced motion still - inside the stage, two
 * elements each, without timers piling up. No console error and no failed artwork request.
 * Signing in and opening the course are system functions; answers are typed and controls clicked.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { test, expect } = require('@playwright/test');
const {
  check, goToQuestion, helper, next, typeAnswer, typeChain, waitForGame, waitForValidation,
} = require('./support/play');
const { coreConsoleReports } = require('./support/artifact-summary');
const system = require('./support/system');
const ui = require('./support/ui');

test.setTimeout(15 * 60 * 1000);

/** The equivalence chain of the fixture's chain questions (slots 4 and 8). */
const CHAIN = ['1+2*3^3', '1+2*27', '1+54', '55'];

/**
 * The scenes the journey solves, in this order, with the machine each shows and the companions
 * after it (limit 3). Eight encounters (D05: at least eight), machine types repeating. Scene 4 is
 * stepped over by the branch from 3 to 5 and reached last through the quiz navigation.
 */
const SCENES = [
  { slot: 1, machine: 'excavator', answer: ['5'], mustverify: true, after: [1] },
  { slot: 2, machine: 'plate', answer: ['x^2+2*x+1'], wrong: ['x^2+1'], mustverify: false, after: [1, 2] },
  { slot: 3, machine: 'forklift', answer: ['27'], wrong: ['26'], mustverify: false, after: [1, 2, 3] },
  { slot: 5, machine: 'switchbox', answer: ['5'], wrong: ['4'], mustverify: true, after: [2, 3, 5] },
  { slot: 6, machine: 'excavator', answer: ['x^2+2*x+1'], mustverify: false, after: [3, 5, 6] },
  { slot: 7, machine: 'plate', answer: ['27'], mustverify: false, after: [5, 6, 7] },
  { slot: 8, machine: 'forklift', chain: CHAIN, mustverify: true, after: [6, 7, 8] },
  { slot: 4, machine: 'press', chain: CHAIN, wrongchain: ['1+2*3^3', '1+54', '56'], mustverify: true, after: [7, 8, 4], goto: true },
];

/**
 * The hero's stage after n tamed encounters (the fixture's thresholds 3 and 6).
 *
 * @param {number} n Tamed encounters.
 * @returns {string} The stage.
 */
function stageAfter(n) {
  return n >= 6 ? 'expert' : (n >= 3 ? 'advanced' : 'beginner');
}

/**
 * The companions on the stage, by the slot of their encounter.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<number[]>} Slots.
 */
async function companions(page) {
  return page.locator('.smg-rpg-companion').evaluateAll((els) => els.map((el) => Number(el.dataset.slot)));
}

test('eight encounters: tamed only by right answers, the last three follow the hero', async ({ page }) => {
  helper('editor', 'off');
  const seed = helper('seed', 'industry');
  // Live timers of the page, counted from its first script on: the stage must not pile them up.
  await page.addInitScript(() => {
    const live = { intervals: new Set(), timeouts: new Set() };
    window.smgTimers = live;
    const si = window.setInterval.bind(window);
    const ci = window.clearInterval.bind(window);
    const st = window.setTimeout.bind(window);
    const ct = window.clearTimeout.bind(window);
    window.setInterval = (...args) => { const id = si(...args); live.intervals.add(id); return id; };
    window.clearInterval = (id) => { live.intervals.delete(id); ci(id); };
    window.setTimeout = (fn, ...rest) => {
      const id = st((...a) => { live.timeouts.delete(id); if (typeof fn === 'function') { fn(...a); } }, ...rest);
      live.timeouts.add(id);
      return id;
    };
    window.clearTimeout = (id) => { live.timeouts.delete(id); ct(id); };
  });
  expect(seed.blockers).toEqual([]);

  const problems = [];
  const corereport = coreConsoleReports();
  page.on('console', (msg) => {
    // A font download that the page's own reload cancels is reported by Firefox as an error with
    // NS_BINDING_ABORTED (2152398850); it is the navigation, not a missing file - a missing file is
    // caught by the response check below.
    if (msg.type() === 'error' && !corereport(msg.text())
      && !/downloadable font: download failed .*status=2152398850/.test(msg.text())) {
      problems.push(`console: ${msg.text()}`);
    }
  });
  page.on('response', (response) => {
    if (/pluginfile\.php|\/local\/stackmathgame\//.test(response.url()) && response.status() >= 400) {
      problems.push(`${response.status()} ${response.url()}`);
    }
  });

  // The design speaks German and English; the student's English site gets English (issue #30).
  const narrative = [];
  page.on('response', async (response) => {
    if (response.url().includes('local_stackmathgame_get_narrative')) {
      const body = await response.json().catch(() => null);
      ((body && body[0] && body[0].data && body[0].data.lines) || []).forEach((line) => narrative.push(line));
    }
  });

  await system.signIn(page, seed.username, seed.password);
  await system.openCourse(page, seed.courseid);
  await ui.openActivity(page, seed.quizname);
  await page.locator('form[action*="startattempt.php"]').first()
    .locator('button[type="submit"], input[type="submit"]').first().click();
  await page.waitForURL(/attempt\.php/, { waitUntil: 'domcontentloaded' });
  await waitForGame(page);

  // A wrong answer first: graded, but no machine is tamed.
  await expect(page.locator('.smg-rpg-enemy')).toHaveAttribute('data-smg-machine', 'excavator');
  await typeAnswer(page, false, ['4']);
  await waitForValidation(page, true);
  expect(await check(page)).toBe('status_saved');
  expect(await companions(page)).toEqual([]);
  await expect(page.locator('.smg-rpg-enemy')).toHaveAttribute('data-smg-sequence', 'idle');

  for (const [index, scene] of SCENES.entries()) {
    if (scene.goto) {
      await goToQuestion(page, scene.slot);
    }
    await expect(page.locator('.smg-rpg-enemy')).toHaveAttribute('data-smg-machine', scene.machine);
    if (scene.wrong || scene.wrongchain) {
      // Each machine type is first met with a wrong answer (D02): graded, with feedback, nothing
      // tamed, no companion more.
      const before = await companions(page);
      if (scene.wrongchain) {
        await typeChain(page, false, scene.wrongchain);
      } else {
        await typeAnswer(page, false, scene.wrong);
      }
      await waitForValidation(page, scene.mustverify);
      expect(await check(page)).toBe('status_saved');
      await expect(page.locator('.smg-rpg-feedback, .que[data-smg-controlled="1"] .stackprtfeedback').first()).toBeVisible();
      await expect(page.locator('.smg-rpg-enemy')).not.toHaveAttribute('data-smg-sequence', 'tamed');
      expect(await companions(page), `a wrong answer in scene ${scene.slot} added a companion`).toEqual(before);
    }
    if (scene.chain) {
      await typeChain(page, false, scene.chain);
    } else {
      const field = page.locator('.formulation input[type="text"]').first();
      await field.fill('');
      await typeAnswer(page, false, scene.answer);
    }
    await waitForValidation(page, scene.mustverify);
    expect(await check(page)).toBe('status_saved');
    await expect(page.locator('.smg-rpg-enemy')).toHaveAttribute('data-smg-sequence', 'tamed');
    await expect.poll(() => companions(page), { message: `companions after scene ${scene.slot}` }).toEqual(scene.after);
    await expect(page.locator('.smg-rpg-stage')).toHaveAttribute('data-smg-tamed', String(index + 1));
    await expect(page.locator('.smg-rpg-player')).toHaveAttribute('data-smg-stage', stageAfter(index + 1));
    // Every companion is a distinct encounter, named by its question (server identity, L30a).
    const encounters = await page.locator('.smg-rpg-companion').evaluateAll((els) => els.map((el) => el.dataset.smgEncounter));
    expect(new Set(encounters).size, 'Two companions for one encounter').toBe(encounters.length);

    if (scene.slot === 5) {
      // A reload shows the same companions: they come from the server, not from the page.
      await page.reload({ waitUntil: 'domcontentloaded' });
      await waitForGame(page);
      expect(await companions(page)).toEqual(scene.after);
      // Checking the solved scene again tames nothing more.
      expect(await check(page)).toBe('status_saved');
      expect(await companions(page)).toEqual(scene.after);
    }
    if (scene.slot === 7) {
      // Back to a solved scene and forward again: the same companions, the machine stays tamed.
      await page.goBack({ waitUntil: 'domcontentloaded' });
      await waitForGame(page);
      expect(await companions(page)).toEqual(scene.after);
      await page.goForward({ waitUntil: 'domcontentloaded' });
      await waitForGame(page);
      expect(await companions(page)).toEqual(scene.after);
    }
    const following = SCENES[index + 1];
    if (following && !following.goto) {
      await next(page);
    }
  }

  await page.locator('.smg-rpg-stage').scrollIntoViewIfNeeded();
  await page.waitForTimeout(2000);
  await page.locator('.smg-rpg-stage').screenshot({ path: test.info().outputPath('stage-after-eight-tamed.png') });
  await expect(page.locator('.smg-rpg-player')).toHaveAttribute('data-smg-hero', '1');

  // Limits 5 and 7, really drawn (issue #30): the last five or seven encounters in the order they
  // were tamed - not by slot (scene 4 came last), not by clock. At full width and on a phone, with
  // and without reduced motion, inside the stage, two elements per companion, no timer pile-up.
  const ORDER = SCENES.map((scene) => scene.slot);
  const drawn = [];
  for (const limit of [5, 7]) {
    helper('companion-limit', String(seed.cmid), String(limit));
    for (const view of [
      { name: 'wide', width: 1280, height: 900, motion: 'no-preference' },
      { name: 'narrow', width: 360, height: 740, motion: 'reduce' },
    ]) {
      await page.setViewportSize({ width: view.width, height: view.height });
      await page.emulateMedia({ reducedMotion: view.motion });
      await page.reload({ waitUntil: 'domcontentloaded' });
      await waitForGame(page);
      const expected = ORDER.slice(-limit);
      await expect.poll(() => companions(page), { message: `limit ${limit}, ${view.name}` }).toEqual(expected);
      await expect(page.locator('.smg-rpg-companions')).toHaveAttribute('data-smg-limit', String(limit));
      const before = await page.evaluate(() => ({ intervals: window.smgTimers.intervals.size }));
      await page.waitForTimeout(4000);
      const measured = await page.evaluate(() => {
        const stage = document.querySelector('.smg-rpg-stage').getBoundingClientRect();
        const row = document.querySelector('.smg-rpg-companions');
        const friends = Array.from(row.querySelectorAll('.smg-rpg-companion'));
        return {
          stage: { left: stage.left, right: stage.right, top: stage.top, bottom: stage.bottom },
          // What a companion may never cover: the machine, the ways on and back, the question.
          others: ['.smg-rpg-enemy', '.smg-rpg-arrow.is-back', '.smg-rpg-arrow.is-next', '.smg-rpg-panel', '.smg-action-check']
            .map((name) => [name, document.querySelector(name)]).filter(([, el]) => el)
            .map(([name, el]) => {
              const box = el.getBoundingClientRect();
              return { name, left: box.left, right: box.right, top: box.top, bottom: box.bottom };
            }),
          world: (() => {
            const track = document.querySelector('.smg-rpg-world-track');
            const box = track && track.getBoundingClientRect();
            return box ? { left: box.left, right: box.right, height: box.height } : null;
          })(),
          boxes: friends.map((el) => {
            const box = el.getBoundingClientRect();
            return { left: box.left, right: box.right, top: box.top, bottom: box.bottom, width: box.width, height: box.height };
          }),
          elements: row.querySelectorAll('*').length,
          elsewhere: document.querySelectorAll('.smg-rpg-companion').length - friends.length,
          animations: friends.map((el) => getComputedStyle(el.firstChild).animationName),
          missingart: friends.filter((el) => el.classList.contains('is-missing-art')).length,
          intervals: window.smgTimers.intervals.size,
          timeouts: window.smgTimers.timeouts.size,
        };
      });
      drawn.push({ limit, view: view.name, before, ...measured });
      for (const [i, box] of measured.boxes.entries()) {
        expect(box.width, `companion ${i + 1} has no size`).toBeGreaterThan(4);
        expect(box.left, `companion ${i + 1} leaves the stage`).toBeGreaterThanOrEqual(measured.stage.left - 1);
        expect(box.right, `companion ${i + 1} leaves the stage`).toBeLessThanOrEqual(measured.stage.right + 1);
        expect(box.bottom).toBeLessThanOrEqual(measured.stage.bottom + 1);
        expect(box.top).toBeGreaterThanOrEqual(measured.stage.top - 1);
        // In the left half, behind the hero, side by side without overlapping.
        const half = measured.stage.left + (measured.stage.right - measured.stage.left) * 0.52;
        expect(box.right, `companion ${i + 1} reaches into the hero's half`).toBeLessThanOrEqual(half);
        if (i > 0) {
          expect(box.left, `companion ${i + 1} overlaps its neighbour`).toBeGreaterThanOrEqual(measured.boxes[i - 1].right - 1);
        }
      }
      expect(measured.others.map((other) => other.name)).toContain('.smg-rpg-enemy');
      for (const other of measured.others) {
        for (const [i, box] of measured.boxes.entries()) {
          const apart = box.right <= other.left + 1 || box.left >= other.right - 1
            || box.bottom <= other.top + 1 || box.top >= other.bottom - 1;
          expect(apart, `companion ${i + 1} covers ${other.name} (${view.name}, limit ${limit})`).toBe(true);
        }
      }
      // The world reaches past both edges of the stage: no bare strip on either side.
      expect(measured.world, 'the design\'s world is not drawn').not.toBeNull();
      expect(measured.world.left).toBeLessThanOrEqual(measured.stage.left + 1);
      expect(measured.world.right).toBeGreaterThanOrEqual(measured.stage.right - 1);
      expect(measured.elements, 'more than a window and a strip per companion').toBe(2 * limit);
      expect(measured.elsewhere).toBe(0);
      expect(measured.missingart).toBe(0);
      if (view.motion === 'reduce') {
        expect(measured.animations.every((name) => name === 'none'), measured.animations.join(',')).toBe(true);
      }
      expect(measured.intervals, 'intervals piled up while the stage stood still').toBeLessThanOrEqual(before.intervals);
      expect(measured.intervals).toBeLessThanOrEqual(5);
      expect(measured.timeouts, 'timeouts piled up while the stage stood still').toBeLessThanOrEqual(10);
      await page.locator('.smg-rpg-stage').screenshot({ path: test.info().outputPath(`companions-limit${limit}-${view.name}.png`) });
    }
  }
  await test.info().attach('companion-geometry.json', { body: JSON.stringify(drawn, null, 2), contentType: 'application/json' });
  helper('companion-limit', String(seed.cmid), '3');

  const state = helper('state', seed.username, String(seed.cmid));
  for (const scene of SCENES) {
    expect(state.profile.nodes[String(scene.slot)].solved).toBe(1);
  }
  expect(narrative).toContain('Wild machines block the way. Solve the tasks to tame them.');
  expect(narrative.filter((line) => /Maschine|zähmen|Gezähmt/.test(line))).toEqual([]);
  expect(problems, problems.join('\n')).toEqual([]);
});
