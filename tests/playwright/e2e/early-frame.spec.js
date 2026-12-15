/**
 * The game frame from the first paint (issue #20).
 *
 * The native question area must never show up before the game has built its stage: on the first
 * load, on a reload, on the next scene, and when the mode's script arrives slowly. When the game
 * cannot start, the standard view must appear instead of a frame that never goes away; without
 * JavaScript the plain quiz is shown at once.
 *
 * A script installed before any page script watches every animation frame from the start of the
 * document and records each moment a question of the attempt form is visible while the game is
 * neither ready nor failed.
 *
 * Signing in and opening the course are system functions; everything else is clicked.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { test, expect } = require('@playwright/test');
const { helper, waitForGame } = require('./support/play');
const system = require('./support/system');
const ui = require('./support/ui');

test.setTimeout(10 * 60 * 1000);

/**
 * Record native flashes: visible questions while the game is neither ready nor failed.
 */
function watchFirstPaint() {
  window.__smgFlashes = [];
  window.__smgSawPending = false;
  const tick = () => {
    const body = document.body;
    if (body) {
      const pending = body.classList.contains('smg-game-pending');
      const settled = body.classList.contains('smg-game-ready') || body.classList.contains('smg-game-failed');
      window.__smgSawPending = window.__smgSawPending || pending;
      if (!settled) {
        document.querySelectorAll('#responseform .que').forEach((que) => {
          const style = getComputedStyle(que);
          const rect = que.getBoundingClientRect();
          if (style.visibility === 'visible' && style.display !== 'none' && rect.width * rect.height > 0) {
            window.__smgFlashes.push({ at: Math.round(performance.now()), id: que.id, pending });
          }
        });
      }
    }
    requestAnimationFrame(tick);
  };
  requestAnimationFrame(tick);
}

/**
 * Sign in, open the quiz and start the attempt through the interface.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {Object} seed The seed.
 */
async function startAttempt(page, seed) {
  await system.signIn(page, seed.username, seed.password);
  await system.openCourse(page, seed.courseid);
  await ui.openActivity(page, seed.quizname);
  await page.locator('form[action*="startattempt.php"]').first()
    .locator('button[type="submit"], input[type="submit"]').first().click();
  await page.waitForURL(/attempt\.php/, { waitUntil: 'domcontentloaded' });
}

/**
 * What the watcher saw.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<Object>} flashes, sawPending, body classes.
 */
async function observed(page) {
  return page.evaluate(() => ({
    flashes: window.__smgFlashes || [],
    sawPending: !!window.__smgSawPending,
    classes: document.body.className,
  }));
}

test('first load and reload show no native question before the stage', async ({ page }) => {
  const seed = helper('seed');
  await page.addInitScript(watchFirstPaint);
  await startAttempt(page, seed);
  await waitForGame(page);
  await expect(page.locator('body')).toHaveClass(/smg-game-ready/);
  let seen = await observed(page);
  expect(seen.sawPending, 'The page did not start in the early frame').toBe(true);
  expect(seen.flashes, 'Native questions were visible before the game was ready').toEqual([]);

  await page.reload({ waitUntil: 'domcontentloaded' });
  await waitForGame(page);
  await expect(page.locator('body')).toHaveClass(/smg-game-ready/);
  seen = await observed(page);
  expect(seen.flashes, 'A reload showed native questions first').toEqual([]);
});

test('a slow mode script keeps the frame up, without a native flash', async ({ page }) => {
  const seed = helper('seed');
  await page.addInitScript(watchFirstPaint);
  let delayed = 0;
  await page.route(/stackmathgamemode_[a-z]+\/game/, async (route) => {
    delayed++;
    await new Promise((resolve) => setTimeout(resolve, 3000));
    await route.continue();
  });
  await startAttempt(page, seed);
  // With Moodle's JavaScript cache on, the mode's module comes in the same bundle as the engine,
  // so it cannot arrive late; the case exists only where modules are fetched one by one.
  await expect.poll(async () => delayed > 0
    || /smg-game-(ready|failed)/.test(await page.locator('body').getAttribute('class')), { timeout: 30000 }).toBe(true);
  test.skip(delayed === 0, 'The mode script is bundled with the engine on this site (cachejs): it cannot arrive late.');
  // While the mode is still on its way, the frame is up and the status says so.
  await expect(page.locator('body')).toHaveClass(/smg-game-pending/);
  await expect(page.locator('#smg-early-status')).toHaveText(/./);
  await waitForGame(page);
  await expect(page.locator('body')).toHaveClass(/smg-game-ready/);
  expect((await observed(page)).flashes).toEqual([]);
});

test('a start slower than the CSS fallback still shows no native flash', async ({ page }) => {
  // 10 s: past the stylesheet's 8 s reveal, within the running engine's own limit (issue #20,
  // "a slower regular start must not show the native view uncontrolled"). The slow part is the
  // server's answer to the engine's first request - a busy server, the usual cause - so the case is
  // the same whether the site bundles its JavaScript or not.
  const seed = helper('seed');
  await page.addInitScript(watchFirstPaint);
  await page.route('**/lib/ajax/service.php**', async (route) => {
    if ((route.request().postData() || '').includes('local_stackmathgame_get_quiz_config')) {
      await new Promise((resolve) => setTimeout(resolve, 10000));
    }
    await route.continue();
  });
  await startAttempt(page, seed);
  await expect(page.locator('body')).toHaveClass(/smg-game-booting/);
  await page.waitForTimeout(9000);
  await expect(page.locator('body')).toHaveClass(/smg-game-pending/);
  await waitForGame(page);
  await expect(page.locator('body')).toHaveClass(/smg-game-ready/);
  expect((await observed(page)).flashes).toEqual([]);
});

test('a game that cannot start gives way to the standard view', async ({ page }) => {
  const seed = helper('seed');
  await page.route('**/lib/ajax/service.php**', async (route) => {
    const body = route.request().postData() || '';
    if (body.includes('local_stackmathgame_get_quiz_config')) {
      await route.fulfill({ status: 500, body: 'down' });
      return;
    }
    await route.continue();
  });
  await startAttempt(page, seed);
  await expect(page.locator('body')).toHaveClass(/smg-game-failed/, { timeout: 30000 });
  await expect(page.locator('body')).not.toHaveClass(/smg-game-pending/);
  await expect(page.locator('#responseform .que').first(), 'The standard view is not shown').toBeVisible();
  // Moodle reports the failed call in a dialogue; the page behind it is the usable quiz.
  await expect(page.locator('#smg-early-status')).not.toHaveText('');
});

test('without JavaScript the plain quiz is shown at once', async ({ browser }) => {
  const seed = helper('seed');
  const context = await browser.newContext({ javaScriptEnabled: false });
  const page = await context.newPage();
  await system.signIn(page, seed.username, seed.password);
  await system.openCourse(page, seed.courseid);
  await page.getByRole('link', { name: seed.quizname }).first().click();
  await page.locator('form[action*="startattempt.php"]').first()
    .locator('button[type="submit"], input[type="submit"]').first().click();
  await page.waitForURL(/attempt\.php/);
  await expect(page.locator('#responseform .que').first()).toBeVisible();
  await context.close();
});
