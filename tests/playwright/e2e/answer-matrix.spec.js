/**
 * The answer chain under adverse conditions (issues #5, #15, #16).
 *
 * Complements rpg-verified-play.spec.js (editor on/off, wrong then right, back/forward, reload,
 * equivalence chain, finish): an invalid input, a failed save that must leave the typed answer
 * in place and recover, a double click on the check control, and a 200 % zoom. Every case is
 * compared with the question engine's own record through support/smg-e2e.php ("state").
 *
 * Signing in and opening the course are system functions; answers are typed, controls clicked.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { test, expect } = require('@playwright/test');
const { check, helper, stackField, typeAnswer, waitForGame, waitForValidation } = require('./support/play');
const system = require('./support/system');
const ui = require('./support/ui');

test.describe.configure({ mode: 'serial' });
test.setTimeout(10 * 60 * 1000);

/**
 * A fresh participant on slot 1 ("two plus three", answer 5).
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<Object>} The seed.
 */
async function start(page) {
  helper('editor', 'off');
  const seed = helper('seed');
  await system.signIn(page, seed.username, seed.password);
  await system.openCourse(page, seed.courseid);
  await ui.openActivity(page, seed.quizname);
  await page.locator('form[action*="startattempt.php"]').first()
    .locator('button[type="submit"], input[type="submit"]').first().click();
  await page.waitForURL(/attempt\.php/, { waitUntil: 'domcontentloaded' });
  await waitForGame(page);
  return seed;
}

/**
 * The engine's record of slot 1.
 *
 * @param {Object} seed The seed.
 * @returns {Object} slot state and profile node.
 */
function slot1(seed) {
  const state = helper('state', seed.username, String(seed.cmid));
  return { slot: state.slots[1], node: (state.profile && state.profile.nodes || {})['1'] };
}

test('an invalid input is not graded, earns nothing and keeps the way closed', async ({ page }) => {
  const seed = await start(page);
  await typeAnswer(page, false, ['5+*']);
  await page.waitForTimeout(1500);
  await check(page);
  await expect(page.locator('a.smg-rpg-next[href]')).toHaveCount(0);
  const { slot, node } = slot1(seed);
  expect(slot.fraction === null || slot.fraction === 0, 'An invalid input was graded').toBe(true);
  expect(node && node.solved ? 1 : 0).toBe(0);
  // The input is still there to be corrected.
  await expect(stackField(page)).toHaveValue('5+*');
});

test('a failed save keeps the typed answer and recovers on the next check', async ({ page }) => {
  const seed = await start(page);
  await typeAnswer(page, false, ['5']);
  await waitForValidation(page, true);
  await page.route('**/lib/ajax/service.php**', async (route) => {
    if ((route.request().postData() || '').includes('local_stackmathgame_submit_answer')) {
      await route.fulfill({ status: 500, body: 'down' });
      return;
    }
    await route.continue();
  });
  const failed = await check(page);
  expect(failed, 'A failed save was reported as saved').not.toBe('status_saved');
  await expect(stackField(page), 'The typed answer was lost').toHaveValue('5');
  await expect(page.locator('a.smg-rpg-next[href]')).toHaveCount(0);
  // Close any error dialogue Moodle shows for the failed call.
  const dialogue = page.locator('.modal.show button[data-action="cancel"], .modal.show .btn-close').first();
  if (await dialogue.isVisible().catch(() => false)) {
    await dialogue.click();
  }

  await page.unroute('**/lib/ajax/service.php**');
  expect(await check(page)).toBe('status_saved');
  await expect(page.locator('a.smg-rpg-next[href]')).toHaveCount(1);
  expect(slot1(seed).node.solved).toBe(1);
});

test('a double click on the check grades the answer once', async ({ page }) => {
  const seed = await start(page);
  await typeAnswer(page, false, ['5']);
  await waitForValidation(page, true);
  await page.locator('.smg-action-check').first().dblclick();
  await expect.poll(async () => page.locator('.smg-runtime-status').getAttribute('data-smg-status'), {
    timeout: 90000,
  }).toBe('status_saved');
  await page.waitForTimeout(2000);
  const { slot } = slot1(seed);
  const graded = slot.steps.filter((s) => s.data.ans1 === '5' && s.data['-submit'] !== undefined);
  expect(graded.length, 'The double click graded the answer twice').toBeLessThanOrEqual(1);
  expect(slot1(seed).node.solved).toBe(1);
});

test('at 200 % zoom the question, the check and the way on are usable', async ({ browser }) => {
  // 200 % of a 1280 px window: a 640 px layout viewport drawn at twice the pixel density.
  const context = await browser.newContext({ viewport: { width: 640, height: 450 }, deviceScaleFactor: 2 });
  const page = await context.newPage();
  const seed = await start(page);
  const button = page.locator('.smg-action-check').first();
  await button.scrollIntoViewIfNeeded();
  const box = await button.boundingBox();
  expect(box.x + box.width, 'The check control runs off the screen').toBeLessThanOrEqual(641);
  expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth),
    'The attempt page scrolls sideways at 200 %').toBeLessThanOrEqual(1);
  await typeAnswer(page, false, ['5']);
  await waitForValidation(page, true);
  expect(await check(page)).toBe('status_saved');
  await expect(page.locator('a.smg-rpg-next[href]').first()).toBeVisible();
  expect(slot1(seed).node.solved).toBe(1);
  await context.close();
});
