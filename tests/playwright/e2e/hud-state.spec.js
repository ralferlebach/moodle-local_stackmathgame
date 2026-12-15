/**
 * The RPG counters in the browser follow the server, never a cache (issues #7, #19).
 *
 * A higher cached value from an earlier visit, a reload, a repeat of a solved scene (no new
 * reward) and a second player in the same browser tab: each time the counters must be the ones
 * the server's profile gives. The counters are read by their data attributes.
 *
 * A second case runs one player through three quizzes: two of one campaign (label) and one of
 * another. The campaign's points are shared, the scenes - and so the fairies - stay per quiz, and
 * the other campaign starts from nothing (issue #7 with #22).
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
 * @param {string} [quizname] Another quiz of the seeded course.
 */
async function enter(page, seed, quizname) {
  await system.openCourse(page, seed.courseid);
  await ui.openActivity(page, quizname || seed.quizname);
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

/**
 * Solve the first scene with a double click on the check, and wait for the saved state.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function solveFirstScene(page) {
  await typeAnswer(page, false, ['5']);
  await waitForValidation(page, true);
  await page.locator('.smg-action-check').first().dblclick();
  await expect.poll(async () => page.locator('.smg-runtime-status').getAttribute('data-smg-status'), {
    timeout: 90000,
  }).toBe('status_saved');
}

test('one player, two quizzes of a campaign and one of another: shared points, scenes per quiz',
  async ({ page }) => {
    helper('editor', 'off');
    const seed = helper('seed', 'campaign');
    const same = seed.campaign.same;
    const other = seed.campaign.other;
    const scores = () => helper('state', seed.username, String(seed.cmid)).scores || {};
    const hud = async () => rpg.readHud(page);

    await system.signIn(page, seed.username, seed.password);
    await enter(page, seed);
    const start = await hud();
    expect(start.fairies).toBe(0);
    await solveFirstScene(page);
    await expect.poll(async () => (await hud()).fairies).toBe(1);
    const afterOne = await hud();
    expect(afterOne.mana, 'A solve gave no mana').toBeGreaterThan(start.mana);
    const campaign = scores()[String(seed.labelid)];
    expect(campaign, 'The solve earned no campaign points').toBeGreaterThan(0);

    // Second quiz of the same campaign: its own scenes, so no fairy yet - the points are shared.
    await enter(page, seed, same.quizname);
    expect(await hud(), 'The second quiz showed the first quiz\'s scenes').toEqual(start);
    await solveFirstScene(page);
    await expect.poll(async () => (await hud()).fairies).toBe(1);
    expect(await hud(), 'Mana differs between two quizzes with the same solves').toEqual(afterOne);
    expect(scores()[String(seed.labelid)], 'The double click or the second quiz paid twice or not at all')
      .toBe(2 * campaign);

    // A quiz of another campaign: nothing carried over, its own points.
    await enter(page, seed, other.quizname);
    expect(await hud(), 'Another campaign showed this campaign\'s counters').toEqual(start);
    expect(scores()[String(other.labelid)] || 0).toBe(0);
    await solveFirstScene(page);
    await expect.poll(async () => (await hud()).fairies).toBe(1);
    expect(scores()[String(other.labelid)]).toBe(campaign);
    expect(scores()[String(seed.labelid)], 'The other campaign changed this one').toBe(2 * campaign);

    // Back in the first quiz by navigation, and a repeat of its solved scene: nothing changes.
    await enter(page, seed);
    expect(await hud()).toEqual(afterOne);
    await typeAnswer(page, false, ['5']);
    await waitForValidation(page, true);
    await check(page);
    expect(await hud(), 'A repeat of a solved scene changed the counters').toEqual(afterOne);
    expect(scores()[String(seed.labelid)], 'A repeat of a solved scene paid again').toBe(2 * campaign);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await waitForGame(page);
    expect(await hud()).toEqual(afterOne);
  });
