/**
 * The quiz's More → Game settings entry on the site under test, recorded once per Moodle version
 * (issues #13 and #14, one-off check L13).
 *
 * For a manager, an editing teacher and a student, on a desktop and a 390 px screen: is the entry
 * where the quiz's other settings are, does it open the game settings, does the page lead back to
 * the quiz - and can a keyboard user do the same. Screenshots of the open menu and of the page are
 * the record; the assertions are what a person checking by hand would check. Signing in and opening
 * the course are system functions. Runs only with SMG_ONEOFF=1.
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

const VIEWS = [{ name: 'desktop', width: 1366, height: 900 }, { name: 'narrow', width: 390, height: 844 }];
let seed = null;

test.beforeAll(() => {
  seed = helper('seed-settings');
});

for (const view of VIEWS) {
  for (const role of ['manager', 'editingteacher', 'student']) {
    test(`${role}, ${view.name}: the game settings sit under the quiz's More menu`, async ({ page }) => {
      await page.setViewportSize({ width: view.width, height: view.height });
      await system.signIn(page, seed.users[role], seed.password);
      await system.openCourse(page, seed.courseid);
      await ui.openActivity(page, seed.quizname);
      await ui.settle(page);
      const nav = page.locator('.secondary-navigation').first();
      const shot = (name) => page.screenshot({ path: test.info().outputPath(`${view.name}-${role}-${name}.png`) });

      // Where the entry is: directly in the navigation, or under More.
      const more = nav.locator('a.dropdown-toggle').filter({ hasText: /^\s*More\s*$/ }).first();
      const entries = nav.locator('a').filter({ hasText: /^\s*Game settings\s*$/ });
      if (await more.isVisible().catch(() => false)) {
        await more.click();
      }
      await shot('menu');
      if (role === 'student') {
        await expect(entries.filter({ visible: true }), 'A student sees the game settings').toHaveCount(0);
        return;
      }
      const entry = entries.filter({ visible: true }).first();
      await expect(entry).toBeVisible();
      await entry.click();
      await ui.settle(page);
      await expect(page).toHaveURL(/local\/stackmathgame\/quiz_settings\.php/);
      await shot('page');
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1);
      test.info().annotations.push({ type: 'page scrolls sideways', description: String(overflow) });

      // Back to the quiz through the page's own navigation.
      const back = page.locator('.secondary-navigation a').filter({ hasText: /^\s*Quiz\s*$/ }).first();
      await back.click();
      await ui.settle(page);
      await expect(page).toHaveURL(/mod\/quiz\/view\.php/);

      // The same with the keyboard: the entry itself when the navigation shows it, otherwise
      // open More and go down it with the arrow keys, as a keyboard user does.
      const direct = nav.locator('a.nav-link').filter({ hasText: /^\s*Game settings\s*$/ }).filter({ visible: true }).first();
      if (await direct.count()) {
        await direct.focus();
        await shot('keyboard');
        await page.keyboard.press('Enter');
      } else {
        // The pointer is moved out of the way first: left over the menu from the mouse round, it
        // would take the highlight back from the keyboard.
        await page.mouse.move(0, 0);
        await more.focus();
        await page.keyboard.press('Enter');
        const focused = () => page.evaluate(() => (document.activeElement && document.activeElement.textContent || '').trim());
        const key = 'ArrowDown';
        for (let i = 0; i < 25 && await focused() !== 'Game settings'; i++) {
          await page.keyboard.press(key);
          // The menu moves the focus asynchronously; read it once it has.
          await page.waitForTimeout(100);
        }
        test.info().annotations.push({ type: 'keyboard', description: `reached with ${key}` });
        expect(await focused(), 'The entry cannot be reached with the keyboard').toBe('Game settings');
        await shot('keyboard');
        await page.keyboard.press('Enter');
      }
      await expect(page).toHaveURL(/local\/stackmathgame\/quiz_settings\.php/, { timeout: 30000 });
    });
  }
}
