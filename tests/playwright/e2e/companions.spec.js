/**
 * Machine friends follow the hero (issue #30, D02/D05).
 *
 * Seeded with "seed industry": eight STACK scenes in the synthetic industry design (imported as a
 * Studio package), companion limit 3, scene 3 leading on to scene 5. The player first answers
 * wrong (no companion), then tames five machines - scene 6 meets the excavator of scene 1 again
 * - and sees the companions follow the server's record: one per tamed encounter, the oldest one
 * replaced once the limit is reached, the same after a reload, never one for a repeat. The hero's
 * gear stage moves up at three tamed machines. No console error and no failed artwork request.
 * Signing in and opening the course are system functions; answers are typed and controls clicked.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { test, expect } = require('@playwright/test');
const { check, helper, next, typeAnswer, waitForGame, waitForValidation } = require('./support/play');
const system = require('./support/system');
const ui = require('./support/ui');

test.setTimeout(15 * 60 * 1000);

/** The scenes the journey solves, with the machine each shows and the companions after it. */
const SCENES = [
  { slot: 1, machine: 'excavator', answer: ['5'], mustverify: true, after: [1] },
  { slot: 2, machine: 'plate', answer: ['x^2+2*x+1'], mustverify: false, after: [1, 2] },
  { slot: 3, machine: 'forklift', answer: ['27'], mustverify: false, after: [1, 2, 3] },
  { slot: 5, machine: 'switchbox', answer: ['5'], mustverify: true, after: [2, 3, 5] },
  { slot: 6, machine: 'excavator', answer: ['x^2+2*x+1'], mustverify: false, after: [3, 5, 6] },
];

/**
 * The companions on the stage, by the slot of their encounter.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<number[]>} Slots.
 */
async function companions(page) {
  return page.locator('.smg-rpg-companion').evaluateAll((els) => els.map((el) => Number(el.dataset.slot)));
}

test('machines are tamed only by right answers and follow the hero, at most three', async ({ page }) => {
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
    await expect(page.locator('.smg-rpg-enemy')).toHaveAttribute('data-smg-machine', scene.machine);
    const field = page.locator('.formulation input[type="text"]').first();
    await field.fill('');
    await typeAnswer(page, false, scene.answer);
    await waitForValidation(page, scene.mustverify);
    expect(await check(page)).toBe('status_saved');
    await expect(page.locator('.smg-rpg-enemy')).toHaveAttribute('data-smg-sequence', 'tamed');
    await expect.poll(() => companions(page), { message: `companions after scene ${scene.slot}` }).toEqual(scene.after);
    await expect(page.locator('.smg-rpg-stage')).toHaveAttribute('data-smg-tamed', String(index + 1));
    await expect(page.locator('.smg-rpg-player'))
      .toHaveAttribute('data-smg-stage', index + 1 >= 3 ? 'advanced' : 'beginner');

    if (scene.slot === 5) {
      // A reload shows the same companions: they come from the server, not from the page.
      await page.reload({ waitUntil: 'domcontentloaded' });
      await waitForGame(page);
      expect(await companions(page)).toEqual(scene.after);
      // Checking the solved scene again tames nothing more.
      expect(await check(page)).toBe('status_saved');
      expect(await companions(page)).toEqual(scene.after);
    }
    if (index < SCENES.length - 1) {
      await next(page);
    }
  }

  await page.locator('.smg-rpg-stage').scrollIntoViewIfNeeded();
  await page.waitForTimeout(2000);
  await page.locator('.smg-rpg-stage').screenshot({ path: test.info().outputPath('stage-after-five-tamed.png') });
  await expect(page.locator('.smg-rpg-player')).toHaveAttribute('data-smg-hero', '1');

  const state = helper('state', seed.username, String(seed.cmid));
  for (const scene of SCENES) {
    expect(state.profile.nodes[String(scene.slot)].solved).toBe(1);
  }
  expect(problems, problems.join('\n')).toEqual([]);
});
