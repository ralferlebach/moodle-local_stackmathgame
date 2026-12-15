/**
 * A quest played through all three stages, then on to the scene that follows it (issue #9).
 *
 * Seeded with "seed quest": slots 1-3 are one quest page, slot 4 opens level 2. The player
 * solves stage 1, 2 and 3 in order - each opening only after the one before - and the way on
 * after stage 3 leads to slot 4. A reload in the middle keeps the stage. Every answer is typed
 * into the visible field; signing in and opening the course are system functions.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { test, expect } = require('@playwright/test');
const { check, helper, typeAnswer, waitForGame, waitForValidation } = require('./support/play');
const system = require('./support/system');
const ui = require('./support/ui');

test.setTimeout(15 * 60 * 1000);

/** The stages and their answers, from tests/fixtures/e2e_verified_questions.xml. */
const STAGES = [
  { slot: 1, answer: ['5'], mustverify: true },
  { slot: 2, answer: ['x^2+2*x+1'], mustverify: false },
  { slot: 3, answer: ['27'], mustverify: false },
];

/**
 * The slot the game presents.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<number>} The slot.
 */
async function presented(page) {
  const que = page.locator('.que[data-smg-controlled="1"]').first();
  await expect(que).toBeAttached({ timeout: 60000 });
  const id = await que.getAttribute('id');
  return Number((id || '').split('-').pop());
}

test('three quest stages in order, then the follow-up scene', async ({ page }) => {
  helper('editor', 'off');
  const seed = helper('seed', 'quest');
  expect(seed.blockers).toEqual([]);
  await system.signIn(page, seed.username, seed.password);
  await system.openCourse(page, seed.courseid);
  await ui.openActivity(page, seed.quizname);
  await page.locator('form[action*="startattempt.php"]').first()
    .locator('button[type="submit"], input[type="submit"]').first().click();
  await page.waitForURL(/attempt\.php/, { waitUntil: 'domcontentloaded' });
  await waitForGame(page);

  for (const [index, stage] of STAGES.entries()) {
    expect(await presented(page), `Stage ${stage.slot} is not the one presented`).toBe(stage.slot);
    // Where the player stands is shown as the stage opens, before any answer.
    await expect(page.locator('.smg-rpg-stagecount'), 'The stage counter is not shown on opening')
      .toHaveText(`Stage ${index + 1} of 3`);
    if (stage.slot === 2) {
      // A reload in the middle of the quest keeps the stage the player is on.
      await page.reload({ waitUntil: 'domcontentloaded' });
      await waitForGame(page);
      expect(await presented(page)).toBe(2);
    }
    await typeAnswer(page, false, stage.answer);
    await waitForValidation(page, stage.mustverify);
    expect(await check(page), `Stage ${stage.slot} was not saved`).toBe('status_saved');
    const next = page.locator('a.smg-rpg-next[href]').first();
    await expect(next, `Stage ${stage.slot} solved, but no way on`).toBeVisible({ timeout: 60000 });
    if (stage.slot === 3) {
      // The way out of the quest enters the next level, and says so.
      await expect(next).toHaveAttribute('data-smg-level', 'Level 2: The Mountains');
      await expect(next).toContainText('Level 2: The Mountains');
    }
    await next.click();
    await page.waitForLoadState('domcontentloaded');
    await waitForGame(page);
  }

  // After the third stage: the scene behind the quest, on the next page.
  expect(await presented(page), 'The quest did not lead on to its follow-up scene').toBe(4);
  await expect(page.locator('.smg-level-banner'), 'The new level is not announced')
    .toContainText('Level 2: The Mountains');
  await expect(page.locator('.smg-rpg-stagecount:not(.d-none)')).toHaveCount(0);
  expect(new URL(page.url()).searchParams.get('page')).toBe('1');
  const state = helper('state', seed.username, String(seed.cmid));
  for (const stage of STAGES) {
    expect(state.profile.nodes[String(stage.slot)].solved, `Stage ${stage.slot} is not stored as solved`).toBe(1);
  }
  // Each stage paid its reward once: three stages of 10 points.
  expect(Number(state.profile.score)).toBe(30);
  expect(state.profile.nodes['4'], 'The follow-up scene counts as solved before it was played').toBeUndefined();
});
