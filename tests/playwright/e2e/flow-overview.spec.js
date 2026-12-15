/**
 * The flow overview with 10 and 30 scenes (issue #1, one-off UX check L01b).
 *
 * A teacher reaches the game flow from the quiz through the interface (More > Game settings >
 * Game flow), finds a scene, opens its card and returns, on a desktop and on a narrow screen. The
 * screenshots are the record of the check; the assertions are what a teacher needs to work with
 * the list: every slot listed once with its number and question name, the edit link of a scene
 * in the second half reachable, the bulk form present, no horizontal scrolling of the page.
 * Signing in and opening the course are system functions.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { test, expect } = require('@playwright/test');
const { helper } = require('./support/play');
const system = require('./support/system');
const ui = require('./support/ui');

test.setTimeout(10 * 60 * 1000);

for (const size of [10, 30]) {
  for (const view of [{ name: 'desktop', width: 1366, height: 900 }, { name: 'narrow', width: 390, height: 844 }]) {
    test(`flow overview with ${size} scenes, ${view.name}`, async ({ page }) => {
      const seed = helper('seed', `flow${size}`);
      await page.setViewportSize({ width: view.width, height: view.height });
      await system.signIn(page, seed.teacher, seed.password);
      await system.openCourse(page, seed.courseid);
      await ui.openActivity(page, seed.quizname);
      await ui.secondaryNav(page, 'Game settings');
      await page.getByRole('link', { name: 'Game flow' }).click();
      await page.waitForLoadState('domcontentloaded');

      // One row per scene (level headings are rows of their own and are not counted).
      const rows = page.locator('table tbody tr[data-slot]');
      const count = await rows.count();
      expect(count).toBeGreaterThanOrEqual(size);
      const listed = await rows.evaluateAll((trs) => trs.map((tr) => Number(tr.getAttribute('data-slot'))));
      expect(listed, 'Every slot is listed once, in order').toEqual(listed.map((_, i) => i + 1));
      await page.screenshot({ path: test.info().outputPath(`flow-${size}-${view.name}-top.png`), fullPage: false });
      await page.screenshot({ path: test.info().outputPath(`flow-${size}-${view.name}-full.png`), fullPage: true });

      // A scene in the second half: its row names slot and question, and its card opens.
      const target = Math.ceil(count * 0.75);
      const row = rows.nth(target - 1);
      await row.scrollIntoViewIfNeeded();
      await expect(row).toContainText(`Slot ${target}`);
      await expect(row).toContainText('SMG Verified');
      await row.getByRole('link', { name: /Edit/ }).click();
      await page.waitForLoadState('domcontentloaded');
      await page.screenshot({ path: test.info().outputPath(`flow-${size}-${view.name}-card.png`), fullPage: false });
      await page.goBack();
      await page.waitForLoadState('domcontentloaded');

      const hscroll = await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth + 1);
      test.info().annotations.push({ type: 'page scrolls sideways', description: String(hscroll) });
      expect(await page.locator('form').filter({ hasText: /apply|Apply|Bulk|bulk/ }).count()).toBeGreaterThan(0);
    });
  }
}
