/**
 * A page of two alternatives, of which the player is given one (issue #9).
 *
 * Seeded with "seed alternatives": slots 1 and 2 are alternatives on the first page, picked at
 * random per attempt; slot 3 is the next scene. Exactly one alternative is presented and stays
 * the same after a reload; only it is graded and paid; the other is never shown and never
 * counts; solving the one leads on to slot 3. Signing in and opening the course are system
 * functions; answers are typed and controls clicked.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { test, expect } = require('@playwright/test');
const { check, helper, typeAnswer, waitForGame, waitForValidation } = require('./support/play');
const system = require('./support/system');
const ui = require('./support/ui');

test.setTimeout(10 * 60 * 1000);

/** Answers of the first two fixture questions (tests/fixtures/e2e_verified_questions.xml). */
const ANSWERS = {
  1: { answer: ['5'], mustverify: true },
  2: { answer: ['x^2+2*x+1'], mustverify: false },
};

/**
 * The slot the game presents, and how many questions of the form are visible.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<{slot: number, visible: number}>} The presented slot and visible count.
 */
async function presented(page) {
  const que = page.locator('.que[data-smg-controlled="1"]').first();
  await expect(que).toBeAttached({ timeout: 60000 });
  const id = await que.getAttribute('id');
  // The mode moves the presented question's formulation into its scene panel and hides the
  // .que shells, so what the player sees is counted by formulations, not by .que elements.
  const visible = await page.locator('#responseform .formulation:visible').count();
  return { slot: Number((id || '').split('-').pop()), visible };
}

test('one alternative is given, kept on reload, graded and paid once, then the run goes on', async ({ page }) => {
  helper('editor', 'off');
  const seed = helper('seed', 'alternatives');
  expect(seed.blockers).toEqual([]);
  await system.signIn(page, seed.username, seed.password);
  await system.openCourse(page, seed.courseid);
  await ui.openActivity(page, seed.quizname);
  await page.locator('form[action*="startattempt.php"]').first()
    .locator('button[type="submit"], input[type="submit"]').first().click();
  await page.waitForURL(/attempt\.php/, { waitUntil: 'domcontentloaded' });
  await waitForGame(page);

  const first = await presented(page);
  expect([1, 2], 'Neither alternative is presented').toContain(first.slot);
  expect(first.visible, 'More than one alternative is visible').toBe(1);
  // A single pick is not a sequence: no "1 of 1" counter.
  await expect(page.locator('.smg-rpg-stagecount:not(.d-none)')).toHaveCount(0);

  // The pick is stable: a reload presents the same alternative.
  await page.reload({ waitUntil: 'domcontentloaded' });
  await waitForGame(page);
  expect((await presented(page)).slot, 'A reload swapped the alternative').toBe(first.slot);

  const { answer, mustverify } = ANSWERS[first.slot];
  await typeAnswer(page, false, answer);
  await waitForValidation(page, mustverify);
  expect(await check(page)).toBe('status_saved');
  const next = page.locator('a.smg-rpg-next[href]').first();
  await expect(next, 'The solved alternative offers no way on').toBeVisible({ timeout: 60000 });
  await next.click();
  await page.waitForLoadState('domcontentloaded');
  await waitForGame(page);
  expect((await presented(page)).slot, 'The run did not leave the page of alternatives').toBe(3);

  const other = first.slot === 1 ? 2 : 1;
  const state = helper('state', seed.username, String(seed.cmid));
  expect(state.profile.nodes[String(first.slot)].solved).toBe(1);
  expect(state.profile.nodes[String(other)], 'The alternative not given counts as played').toBeUndefined();
  expect(Number(state.profile.score), 'The page of alternatives paid more than one reward').toBe(10);
  // The question engine graded only the alternative that was given.
  expect(state.slots[other].steps.filter((s) => s.data['-submit'] !== undefined)).toHaveLength(0);
});
