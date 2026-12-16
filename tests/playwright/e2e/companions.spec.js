/**
 * Machine friends follow the hero (issue #30, D02/D05).
 *
 * Seeded with "seed industry": eight STACK scenes in the synthetic industry design (imported as a
 * Studio package), companion limit 3, scene 3 leading on to scene 5. The player first answers
 * wrong (no companion), then tames all eight encounters - five machine types, so the excavator,
 * the plate and the forklift come twice - and sees the companions follow the server's record (issue
 * #30, L30a): one per tamed encounter, the oldest one replaced once the limit is reached, the same
 * after a reload, after going back and forward, never one for a repeat. The hero's gear stage moves
 * up at three and six tamed machines. No console error and no failed artwork request.
 * Signing in and opening the course are system functions; answers are typed and controls clicked.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { test, expect } = require('@playwright/test');
const {
  check, goToQuestion, helper, next, typeAnswer, typeChain, waitForGame, waitForValidation,
} = require('./support/play');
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
  { slot: 2, machine: 'plate', answer: ['x^2+2*x+1'], mustverify: false, after: [1, 2] },
  { slot: 3, machine: 'forklift', answer: ['27'], mustverify: false, after: [1, 2, 3] },
  { slot: 5, machine: 'switchbox', answer: ['5'], mustverify: true, after: [2, 3, 5] },
  { slot: 6, machine: 'excavator', answer: ['x^2+2*x+1'], mustverify: false, after: [3, 5, 6] },
  { slot: 7, machine: 'plate', answer: ['27'], mustverify: false, after: [5, 6, 7] },
  { slot: 8, machine: 'forklift', chain: CHAIN, mustverify: true, after: [6, 7, 8] },
  { slot: 4, machine: 'press', chain: CHAIN, mustverify: true, after: [7, 8, 4], goto: true },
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
  expect(seed.blockers).toEqual([]);

  const problems = [];
  page.on('console', (msg) => {
    if (msg.type() === 'error') {
      problems.push(`console: ${msg.text()}`);
    }
  });
  page.on('response', (response) => {
    if (/pluginfile\.php|\/local\/stackmathgame\//.test(response.url()) && response.status() >= 400) {
      problems.push(`${response.status()} ${response.url()}`);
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

  const state = helper('state', seed.username, String(seed.cmid));
  for (const scene of SCENES) {
    expect(state.profile.nodes[String(scene.slot)].solved).toBe(1);
  }
  expect(problems, problems.join('\n')).toEqual([]);
});
