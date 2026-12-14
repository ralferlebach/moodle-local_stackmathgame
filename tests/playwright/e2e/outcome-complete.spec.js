/**
 * The "complete" branching rule, carried out in the browser (issue #2).
 *
 * A hand-graded reflection is "complete" once answered and carries no mark. Its direction card
 * says: on complete, end the run; on gradedright, jump to slot 3. The player answers the
 * reflection through the interface, and the game must offer the end of the run - not the jump a
 * correct answer would have taken, and not the linear next scene.
 *
 * Seeded by support/smg-e2e.php ("seed complete"); signing in and opening the course are system
 * functions, everything else is clicked and typed.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { test, expect } = require('@playwright/test');
const { check, helper, waitForGame } = require('./support/play');
const system = require('./support/system');
const ui = require('./support/ui');

test.setTimeout(10 * 60 * 1000);

test('an answered, unmarked reflection takes its own "complete" rule', async ({ page }) => {
  const seed = helper('seed', 'complete');
  expect(seed.blockers).toEqual([]);

  await system.signIn(page, seed.username, seed.password);
  await system.openCourse(page, seed.courseid);
  await ui.openActivity(page, seed.quizname);
  await page.locator('form[action*="startattempt.php"]').first()
    .locator('button[type="submit"], input[type="submit"]').first().click();
  await page.waitForURL(/attempt\.php/, { waitUntil: 'domcontentloaded' });
  await waitForGame(page);

  // The reflection's own field, typed into as a participant does.
  const field = page.locator('.smg-rpg-panel textarea[name$="_answer"]').first();
  await expect(field, 'The reflection has no visible answer field').toBeVisible();
  await field.click();
  await page.keyboard.type('It satisfies f(-x) = -f(x) for every x.');

  expect(await check(page), 'The reflection was not saved').toBe('status_saved');

  // The way on is the end of the run: the "complete" rule. The gradedright rule would have led to
  // slot 3 (page 2 of the attempt), the linear default to slot 2 (page 1).
  const next = page.locator('a.smg-rpg-next[href]').first();
  await expect(next, 'An answered reflection offers no way on').toBeVisible({ timeout: 60000 });
  await expect(next, 'The way on is not the end of the run').toHaveAttribute('href', /summary\.php/);

  const state = helper('state', seed.username, String(seed.cmid));
  expect(state.slots[1].state, 'The reflection is not stored as answered and unmarked').toBe('complete');
  expect(state.slots[1].fraction, 'The reflection carries a mark').toBeNull();
});
