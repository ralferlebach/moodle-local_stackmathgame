/**
 * Every mode's assets, a design switch through the interface, and a design with missing optional
 * artwork (issue #4).
 *
 * An administrator switches the quiz's design in its game settings - RPG, then Exit Game, then
 * Digital Mentor, then an uploaded RPG design that brings only its background - and after each
 * switch a participant continues the attempt. Each time the mode's own stage must appear, no
 * request of the page may fail (4xx/5xx) and no image of the game may be broken.
 *
 * Signing in and opening the course are system functions; everything else is clicked.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { test, expect } = require('@playwright/test');
const { helper } = require('./support/play');
const system = require('./support/system');
const ui = require('./support/ui');

test.setTimeout(15 * 60 * 1000);

const ADMIN_USER = process.env.SMG_ADMIN_USER || 'admin';
const ADMIN_PASS = process.env.SMG_ADMIN_PASS || 'Admin!23';

/**
 * The designs in the order they are switched to, with the stage each mode draws.
 */
const DESIGNS = [
  // The guide's bubble stays empty without narrative for the scene; the controlled question is the stage.
  // pkg: the design's own package - after the switch every package asset must come from it, and at
  // least one must (issue #4): the guide, the mentor's avatar, the RPG's scenery.
  { name: 'ExitGame Default', mode: 'exitgames', stage: '.que[data-smg-controlled="1"]',
    pkg: '/mode/exitgames/packages/exitgames_default/', asset: 'assets/ui/guide_' },
  { name: 'WiseWizzard Default', mode: 'wisewizzard', stage: '.smg-ww-chat',
    pkg: '/mode/wisewizzard/packages/wisewizzard_default/', asset: 'assets/ui/mentor_' },
  { name: 'RPG Default', mode: 'rpg', stage: '.smg-rpg-stage',
    pkg: '/mode/rpg/packages/rpg_default/', asset: 'assets/ui/bg_forest' },
];

/**
 * Choose a design in the game settings of the quiz and save, as the administrator.
 *
 * @param {import('@playwright/test').Page} page The administrator's page.
 * @param {Object} seed The seed.
 * @param {string} design The design's name.
 */
async function chooseDesign(page, seed, design) {
  await system.openCourse(page, seed.courseid);
  await ui.openActivity(page, seed.quizname);
  await ui.secondaryNav(page, 'Game settings');
  await expect(page.locator('#id_enabled')).toBeVisible({ timeout: 30000 });
  const radio = page.locator('label, .form-check').filter({ hasText: design })
    .locator('input[type="radio"][name="designid"]').first();
  if (!(await radio.count())) {
    // Beyond the first page of designs: found by searching, as a teacher would.
    await page.getByPlaceholder('Search designs by name').fill(design);
    await page.getByRole('button', { name: 'Search', exact: true }).click();
    await ui.settle(page);
  }
  await radio.check({ force: true });
  await page.locator('#id_submitbutton').click();
  await ui.settle(page);
  await expect(page.getByText(/Changes saved/i).first()).toBeVisible({ timeout: 30000 });
}

/**
 * Open the running attempt as the participant and check the stage, requests and images.
 *
 * @param {import('@playwright/test').Page} page The participant's page.
 * @param {Object} seed The seed.
 * @param {Object} expected mode and stage selector.
 */
async function playAndCheck(page, seed, expected) {
  const failures = [];
  const packages = [];
  const onResponse = (response) => {
    const url = response.url();
    if (response.status() >= 400 && url.startsWith(system.BASE_URL) && !url.includes('/lib/ajax/service.php')) {
      failures.push(`${response.status()} ${url}`);
    }
    if (url.includes('/local/stackmathgame/mode/') && url.includes('/packages/')) {
      packages.push(`${response.status()} ${url}`);
    }
  };
  page.on('response', onResponse);
  await system.openCourse(page, seed.courseid);
  await ui.openActivity(page, seed.quizname);
  await page.locator('form[action*="startattempt.php"]').first()
    .locator('button[type="submit"], input[type="submit"]').first().click();
  await page.waitForURL(/attempt\.php/, { waitUntil: 'domcontentloaded' });
  // Every mode lifts the early frame once its stage is built (issue #20).
  await expect(page.locator('body'), 'The game did not become ready').toHaveClass(/smg-game-ready/, { timeout: 60000 });
  await expect(page.locator('body')).toHaveClass(new RegExp(`smg-mode-${expected.mode}`));
  await expect(page.locator(expected.stage).first(), `The ${expected.mode} stage did not appear`)
    .toBeVisible({ timeout: 30000 });
  // Let lazy artwork arrive, then look for broken images in the game.
  await page.waitForLoadState('networkidle').catch(() => null);
  const broken = await page.evaluate(() => Array.from(document.querySelectorAll(
    '.smg-runtime-shell img, [class*="smg-"] img'
  )).filter((img) => img.complete && img.naturalWidth === 0 && img.getAttribute('src'))
    .map((img) => img.getAttribute('src')));
  // Also after a reload (warm cache): the page names its assets through the resource timing,
  // whether or not the browser asked the server again.
  let timed = [];
  if (expected.pkg) {
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(page.locator('body')).toHaveClass(/smg-game-ready/, { timeout: 60000 });
    await expect.poll(async () => {
      timed = await page.evaluate(() => performance.getEntriesByType('resource').map((e) => e.name)
        .filter((name) => name.includes('/packages/')));
      return timed.some((name) => name.includes(expected.pkg + expected.asset));
    }, { message: `Warm: no ${expected.asset} from ${expected.pkg}` }).toBe(true);
  }
  page.off('response', onResponse);
  expect(failures, `Requests failed with ${expected.mode}`).toEqual([]);
  expect(broken, `Broken images with ${expected.mode}`).toEqual([]);
  if (expected.pkg) {
    expect(packages.some((line) => line.startsWith('200 ') && line.includes(expected.pkg + expected.asset)),
      `Cold: no ${expected.asset} from ${expected.pkg}. Seen: ${packages.join(', ')}`).toBe(true);
    expect(packages.concat(timed).filter((line) => !line.includes(expected.pkg)),
      `Assets of another design after switching to ${expected.mode}`).toEqual([]);
  }
}

test('the design is switched through the settings and every mode renders its assets', async ({ browser }) => {
  const seed = helper('seed');
  const sparse = helper('import-sparse-design');
  const admin = await (await browser.newContext()).newPage();
  const player = await (await browser.newContext()).newPage();
  await system.signIn(admin, ADMIN_USER, ADMIN_PASS);
  await system.signIn(player, seed.username, seed.password);

  for (const design of DESIGNS) {
    await chooseDesign(admin, seed, design.name);
    await playAndCheck(player, seed, design);
  }

  // An uploaded design that lacks every optional asset but its background.
  await chooseDesign(admin, seed, sparse.name);
  await playAndCheck(player, seed, { mode: 'rpg', stage: '.smg-rpg-stage' });
});
