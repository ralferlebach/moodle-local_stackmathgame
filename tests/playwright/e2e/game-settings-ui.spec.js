/**
 * The game settings, through the interface, for every role (issue #14).
 *
 * Seeded by support/smg-e2e.php ("seed-settings"): a quiz without game settings, a manager, an
 * editing teacher and a student, and more active designs than the page lists at once. Signing in
 * and opening the course are system functions; the settings are reached the way a teacher reaches
 * them - the quiz, then "More", then "Game settings" - and nothing is typed into the address bar.
 * The stored result is read back through support/smg-e2e.php ("settings-state").
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { test, expect } = require('@playwright/test');
const { helper } = require('./support/play');
const system = require('./support/system');
const ui = require('./support/ui');

test.describe.configure({ mode: 'serial' });
test.setTimeout(10 * 60 * 1000);

let seed = null;

/**
 * Sign in as one of the seeded roles and open the quiz from its course page.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} role manager, editingteacher or student.
 */
async function openQuizAs(page, role) {
  await system.signIn(page, seed.users[role], seed.password);
  await system.openCourse(page, seed.courseid);
  await ui.openActivity(page, seed.quizname);
}

/**
 * Open "More" → "Game settings" from the quiz page.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function openSettings(page) {
  await ui.secondaryNav(page, 'Game settings');
  await expect(page.locator('#id_enabled'), 'The game settings did not open').toBeVisible({ timeout: 30000 });
}

/**
 * Save the form with its "Save changes" button and expect the confirmation.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function save(page) {
  await page.locator('#id_submitbutton').click();
  await ui.settle(page);
  await expect(page.getByText(/Changes saved/i).first(), 'Saving reported no success').toBeVisible({ timeout: 30000 });
}

/**
 * The stored settings, read back from the site.
 *
 * @param {string} [label] A label name to look up as well.
 * @returns {Object} configrows, labelid, designid, designname, enabled, labels.
 */
function stored(label = '') {
  return helper('settings-state', String(seed.cmid), label);
}

test.beforeAll(() => {
  seed = helper('seed-settings');
});

test('a manager creates a label through More → Game settings, and it is there on reopening', async ({ page }) => {
  await openQuizAs(page, 'manager');
  await openSettings(page);
  // Opening the page wrote nothing.
  expect(stored().configrows, 'Opening the settings created a configuration').toBe(0);

  const name = `Campaign ${Date.now()}`;
  await page.getByRole('textbox', { name: 'Or create a new label' }).fill(name);
  await save(page);

  const state = stored(name);
  expect(state.configrows).toBe(1);
  expect(state.labels.map((l) => l.name)).toEqual([name]);
  expect(state.labelid).toBe(state.labels[0].id);

  // Reopened the same way: back to the quiz, More, Game settings.
  await system.openCourse(page, seed.courseid);
  await ui.openActivity(page, seed.quizname);
  await openSettings(page);
  await expect(page.locator('#fitem_id_currentlabel, [data-name="currentlabel"]').first()).toContainText(name);
});

test('a design beyond the first page is found by name, saved, and a draft can drop it again', async ({ page }) => {
  await openQuizAs(page, 'manager');
  await openSettings(page);

  // The bounded list says there are more, and does not show the far design.
  await expect(page.getByText(/Only the first \d+ designs are listed/)).toBeVisible();
  await expect(page.getByText(seed.fardesign, { exact: false })).toHaveCount(0);

  await page.getByPlaceholder('Search designs by name').fill(seed.fardesign);
  await page.getByRole('button', { name: 'Search', exact: true }).click();
  await ui.settle(page);
  const farRadio = page.locator('label, .form-check').filter({ hasText: seed.fardesign })
    .locator('input[type="radio"][name="designid"]').first();
  await expect(farRadio, `${seed.fardesign} is not offered after searching`).toBeAttached();
  await farRadio.check({ force: true });
  await save(page);
  expect(stored().designname).toBe(seed.fardesign);

  // Reopened, the saved design is shown as chosen although it is beyond the first page.
  await openSettings(page);
  const chosen = page.locator('label, .form-check').filter({ hasText: seed.fardesign })
    .locator('input[type="radio"][name="designid"]').first();
  await expect(chosen).toBeChecked();

  // A draft drops its design explicitly.
  await page.locator('#id_enabled').uncheck();
  await page.locator('input[type="radio"][name="designid"][value="0"]').check({ force: true });
  await save(page);
  expect(stored().designid).toBe(0);
  await openSettings(page);
  await expect(page.locator('input[type="radio"][name="designid"][value="0"]')).toBeChecked();

  // Switching the game on without a design is refused at the field.
  await page.locator('#id_enabled').check();
  await page.locator('#id_submitbutton').click();
  await ui.settle(page);
  await expect(page.getByText(/A running game needs a design/i).first()).toBeVisible();
  expect(stored().enabled).toBe(0);
});

test('an editing teacher reaches the settings, may choose but not create labels', async ({ page }) => {
  await openQuizAs(page, 'editingteacher');
  await openSettings(page);
  await expect(page.getByText(/Only a site administrator or manager can create a new label/i)).toBeVisible();
  // Frozen: shown, but not an input the teacher can type into - whichever way the Moodle version
  // renders a frozen field.
  const field = page.locator('input[name="newlabel"]:not([type="hidden"])');
  if (await field.count()) {
    await expect(field.first()).not.toBeEditable();
  }
});

test('a student has no game settings in the quiz navigation', async ({ page }) => {
  await openQuizAs(page, 'student');
  const nav = page.locator('.secondary-navigation');
  await expect(nav.getByText('Game settings', { exact: true })).toHaveCount(0);
});

test('the settings can be saved from the keyboard alone', async ({ page }) => {
  await openQuizAs(page, 'manager');
  await openSettings(page);
  const name = `Keyboard ${Date.now()}`;
  await page.getByRole('textbox', { name: 'Or create a new label' }).focus();
  await page.keyboard.type(name);
  // Tab onwards until "Save changes" has the focus, then press it.
  for (let i = 0; i < 80; i++) {
    await page.keyboard.press('Tab');
    if (await page.evaluate(() => document.activeElement && document.activeElement.id === 'id_submitbutton')) {
      break;
    }
  }
  expect(await page.evaluate(() => document.activeElement && document.activeElement.id)).toBe('id_submitbutton');
  await page.keyboard.press('Enter');
  await ui.settle(page);
  await expect(page.getByText(/Changes saved/i).first()).toBeVisible({ timeout: 30000 });
  expect(stored(name).labels.map((l) => l.name)).toEqual([name]);
});

test('on a 390 px screen the settings are reached and saved', async ({ browser }) => {
  const context = await browser.newContext({ viewport: { width: 390, height: 844 } });
  const page = await context.newPage();
  await openQuizAs(page, 'manager');
  await openSettings(page);
  const button = page.locator('#id_submitbutton');
  await button.scrollIntoViewIfNeeded();
  const box = await button.boundingBox();
  expect(box.x + box.width, 'Save changes runs off the screen').toBeLessThanOrEqual(391);
  expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth),
    'The settings page scrolls sideways').toBeLessThanOrEqual(1);
  await save(page);
  await context.close();
});

test('two managers saving the same new label at the same moment leave one label and one configuration',
  async ({ browser }) => {
    // A fresh quiz with no configuration, so the first save races for the configuration row too.
    seed = helper('seed-settings');
    const name = `Race ${Date.now()}`;
    const pages = [];
    for (let i = 0; i < 2; i++) {
      const context = await browser.newContext();
      const page = await context.newPage();
      await openQuizAs(page, 'manager');
      await openSettings(page);
      await page.getByRole('textbox', { name: 'Or create a new label' }).fill(name);
      pages.push(page);
    }
    // Both requests leave together.
    await Promise.all(pages.map((page) => page.locator('#id_submitbutton').click()));
    for (const page of pages) {
      await ui.settle(page);
      // Each one ends on the settings page - saved, or with a message - never on an error page.
      await expect(page.locator('#id_enabled')).toBeVisible({ timeout: 30000 });
      await expect(page.locator('body')).not.toContainText(/Error writing to database|Debug info|Exception/);
    }
    const state = stored(name);
    expect(state.labels, 'The race created the label twice').toHaveLength(1);
    expect(state.configrows, 'The race created two configurations').toBe(1);
    expect(state.labelid).toBe(state.labels[0].id);
    for (const page of pages) {
      await page.context().close();
    }
  });
