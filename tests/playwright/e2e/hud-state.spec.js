/**
 * The RPG counters in the browser follow the server, never a cache (issues #7, #19).
 *
 * A higher cached value from an earlier visit, a reload, a repeat of a solved scene (no new
 * reward) and a second player in the same browser tab: each time the counters must be the ones
 * the server's profile gives. The counters are read by their data attributes.
 *
 * Signing in and opening the course are system functions; answers are typed, controls clicked.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { test, expect } = require('@playwright/test');
const { check, helper, typeAnswer, waitForGame, waitForValidation } = require('./support/play');
const system = require('./support/system');
const ui = require('./support/ui');
const rpg = require('./support/games/rpg');

test.setTimeout(10 * 60 * 1000);

/**
 * Open the quiz and enter the attempt through the interface.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {Object} seed The seed.
 */
async function enter(page, seed) {
  await system.openCourse(page, seed.courseid);
  await ui.openActivity(page, seed.quizname);
  await page.locator('form[action*="startattempt.php"]').first()
    .locator('button[type="submit"], input[type="submit"]').first().click();
  await page.waitForURL(/attempt\.php/, { waitUntil: 'domcontentloaded' });
  await waitForGame(page);
}

test('the counters come from the server, also against a higher cache, a repeat and a second player',
  async ({ page }) => {
    helper('editor', 'off');
    const first = helper('seed');
    const second = helper('seed');

    await system.signIn(page, first.username, first.password);
    await enter(page, first);
    const key = await page.evaluate(() => Object.keys(sessionStorage).find((k) => k.indexOf('smg_rpg_score:') === 0));
    expect(key, 'The RPG keeps no counter cache at all').toBeTruthy();
    // A stale cache from an earlier visit claims nine fairies for this very player and quiz.
    await page.evaluate((k) => sessionStorage.setItem(k, JSON.stringify({ mana: 99, fairies: 9 })), key);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await waitForGame(page);
    expect((await rpg.readHud(page)).fairies, 'A higher cached value won over the server').toBe(0);

    // A solve counts once, and a reload shows the same.
    await typeAnswer(page, false, ['5']);
    await waitForValidation(page, true);
    expect(await check(page)).toBe('status_saved');
    await expect.poll(async () => (await rpg.readHud(page)).fairies).toBe(1);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await waitForGame(page);
    expect((await rpg.readHud(page)).fairies).toBe(1);

    // The same correct answer again: no new reward, the counters stay.
    await typeAnswer(page, false, ['5']);
    await waitForValidation(page, true);
    await check(page);
    expect((await rpg.readHud(page)).fairies, 'A repeat of a solved scene counted again').toBe(1);

    // A second player in the same tab sees their own counters, not the first player's.
    await system.signIn(page, second.username, second.password);
    await enter(page, second);
    expect((await rpg.readHud(page)).fairies, 'The second player saw the first player\'s counters').toBe(0);
  });
