// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Browser journeys for the local_stackmathgame runtime.
 *
 * These cover what Behat structurally cannot: the game only exists after game_engine.js has
 * loaded a mode subplugin over AMD and replaced parts of the quiz DOM, so the assertions have
 * to run in a real browser with real network traffic.
 *
 * Run against a live site seeded by tests/playwright/seed.php.
 *
 * @module     local_stackmathgame/game.spec
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { test, expect } = require('@playwright/test');
const { loginAs, open, startGameAttempt, studentAccount, collectAssetRequests } = require('./helpers');

const CMID = process.env.SMG_CMID;
const STUDENT = process.env.SMG_STUDENT_USER;
const TEACHER = process.env.SMG_TEACHER_USER;
const TEACHER_PASS = process.env.SMG_TEACHER_PASS;
const MANAGER = process.env.SMG_MANAGER_USER;
const MANAGER_PASS = process.env.SMG_MANAGER_PASS;

// Skipping loudly rather than failing: an unseeded site is a missing prerequisite, not a defect
// in the plugin, and a red run for that reason trains people to ignore red runs.
test.skip(!CMID || !STUDENT, 'Nicht geseedet - tests/playwright/seed.php ausfuehren.');

test.describe('Game runtime', () => {
  test('the game shell replaces the plain quiz view for a student', async ({ page }) => {
    await loginAs(page, studentAccount().username, studentAccount().password);
    await startGameAttempt(page, CMID);

    // The engine injects this shell only after get_quiz_config has confirmed the game is
    // enabled for this activity, so its presence proves the whole bootstrap chain ran.
    await expect(page.locator('.smg-runtime-shell')).toBeAttached();
    await expect(page.locator('.smg-action-check')).toBeVisible();
  });

  // Issue #4 (L04): every mode must take its assets from its own design package - not from the
  // shared directory, and not from another mode's package. A wrong path is invisible in the DOM,
  // the element simply renders empty, so each case asserts the expected request positively: on the
  // first visit through the network, after a reload (warm cache, where no request needs to reach
  // the server) through the element that shows the asset and the resource timing of the page.
  const MODES = [
    {
      name: 'RPG',
      cmid: CMID,
      pkg: '/mode/rpg/packages/rpg_default/',
      // The stage background is the design's own scenery.
      shows: { selector: '.smg-rpg-stage', asset: 'assets/ui/bg_forest.svg', css: true },
    },
    {
      name: 'Exit game',
      cmid: process.env.SMG_CMID_EXIT,
      pkg: '/mode/exitgames/packages/exitgames_default/',
      shows: { selector: 'img.smg-eg-guide', asset: 'assets/ui/guide_', css: false },
    },
    {
      name: 'Mentor',
      cmid: process.env.SMG_CMID_MENTOR,
      pkg: '/mode/wisewizzard/packages/wisewizzard_default/',
      // The mentor's avatar.
      shows: { selector: '.smg-ww-avatar', asset: 'assets/ui/mentor_', css: true },
    },
  ];

  for (const mode of MODES) {
    test(`${mode.name}: the design loads its own package assets, cold and warm`, async ({ page }) => {
      test.skip(!mode.cmid, `Kein ${mode.name}-Quiz geseedet.`);
      const assets = collectAssetRequests(page);
      await loginAs(page, studentAccount().username, studentAccount().password);
      await startGameAttempt(page, mode.cmid);

      const shown = page.locator(mode.shows.selector).first();
      await expect(shown).toBeVisible();
      const expected = `${mode.pkg}${mode.shows.asset}`;
      const shownUrl = () => shown.evaluate(
        (el, css) => (css ? getComputedStyle(el).backgroundImage : el.currentSrc),
        mode.shows.css
      );
      await expect.poll(shownUrl, { message: `${mode.shows.selector} zeigt kein Asset aus ${mode.pkg}` })
        .toContain(expected);

      // Cold: the asset was really fetched from this mode's package, nothing failed, and no
      // other package was touched.
      const packageUrls = assets.urls.filter((url) => url.includes('/packages/'));
      expect(assets.failed, `Fehlende Assets: ${assets.failed.join(', ')}`).toEqual([]);
      expect(packageUrls.some((url) => url.includes(expected)),
        `Kein Request auf ${expected}. Gesehen: ${packageUrls.join(', ')}`).toBe(true);
      expect(packageUrls.filter((url) => !url.includes(mode.pkg)), 'Assets aus fremdem Designpfad').toEqual([]);

      // Warm: after a reload the page uses the same package - whether the browser asks the
      // server again or not, the element and the page's resource timing name the asset.
      await page.reload();
      await page.locator('.smg-runtime-shell').waitFor({ state: 'attached' });
      await expect(shown).toBeVisible();
      await expect.poll(shownUrl).toContain(expected);
      // A CSS background is fetched once it is painted, so its timing entry may land a moment
      // after the element became visible.
      const timedUrls = () => page.evaluate(() => performance.getEntriesByType('resource')
        .map((entry) => entry.name).filter((name) => name.includes('/packages/')));
      await expect.poll(async () => (await timedUrls()).some((name) => name.includes(expected)),
        { message: `Resource Timing ohne ${expected}` }).toBe(true);
      const timed = await timedUrls();
      expect(timed.filter((name) => !name.includes(mode.pkg)), 'Assets aus fremdem Designpfad (warm)').toEqual([]);
      expect(assets.failed, `Fehlende Assets nach Reload: ${assets.failed.join(', ')}`).toEqual([]);
    });
  }

  // Issue #14 (L14) with #4: every design card shows its own preview - a bundled design the one
  // in its mode package, an imported design the one stored with its package - and a design whose
  // package has none shows the placeholder, never another design's image or a broken one.
  test('the Design Studio shows each design\'s own preview, or the placeholder', async ({ page }) => {
    test.skip(!MANAGER || !process.env.SMG_DESIGN_WITH_PREVIEW, 'Kein Manager oder keine Designs geseedet.');
    const assets = collectAssetRequests(page);
    const previews = [];
    page.on('response', (response) => {
      if (/thumbnail\.svg/.test(response.url())) {
        previews.push(`${response.status()} ${response.url()}`);
      }
    });
    await loginAs(page, MANAGER, MANAGER_PASS);
    await open(page, '/local/stackmathgame/studio.php');

    const card = (name) => page.locator('.card').filter({ has: page.locator('h4', { hasText: name }) }).first();
    const expectPreview = async (name, urlpart) => {
      const image = card(name).locator('img');
      await expect(image, `${name}: kein Vorschaubild`).toHaveCount(1);
      await expect(image).toHaveAttribute('src', new RegExp(urlpart.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')));
      await expect.poll(() => image.evaluate((img) => img.complete && img.naturalWidth > 0),
        { message: `${name}: Vorschaubild nicht geladen` }).toBe(true);
      expect(previews.some((line) => line.startsWith('200 ') && line.includes(urlpart)),
        `${name}: kein erfolgreicher Request auf ${urlpart}. Gesehen: ${previews.join(', ')}`).toBe(true);
    };

    await expectPreview('RPG Default', '/mode/rpg/packages/rpg_default/preview/thumbnail.svg');
    await expectPreview('ExitGame Default', '/mode/exitgames/packages/exitgames_default/preview/thumbnail.svg');
    await expectPreview('WiseWizzard Default', '/mode/wisewizzard/packages/wisewizzard_default/preview/thumbnail.svg');
    // The imported package's own file, served from the design's file area.
    await expectPreview(process.env.SMG_DESIGN_WITH_PREVIEW, '/local_stackmathgame/designasset/');

    const plain = card(process.env.SMG_DESIGN_WITHOUT_PREVIEW);
    await expect(plain.locator('img')).toHaveCount(0);
    await expect(plain).toContainText('No thumbnail');
    expect(assets.failed, `Fehlende Assets: ${assets.failed.join(', ')}`).toEqual([]);
  });

  test('a teacher reaches the game settings for the quiz', async ({ page }) => {
    test.skip(!TEACHER, 'Kein Lehrenden-Account geseedet.');
    await loginAs(page, TEACHER, TEACHER_PASS);
    await open(page, `/local/stackmathgame/quiz_settings.php?cmid=${CMID}`);

    await expect(page.locator('#id_submitbutton')).toBeVisible();
    // The design picker is the one control a teacher is expected to use; if it is missing the
    // page rendered but the form did not build.
    await expect(page.locator('input[name="designid"]').first()).toBeAttached();
  });
});
