/**
 * The one-off visual record of issue #20: a filmstrip over several scenes and a real level
 * boundary, for the code before the fix and after it.
 *
 * The walk: scene 1, scene 2, scene 3 (opens "Level 2", a quiz section heading), scene 4, a reload
 * and the browser's back button. For every document a sampler installed before any page script
 * records each animation frame in which a question of the attempt form is visible while the game
 * has not settled ("native flash"), plus the time the game settled; and the first second of every
 * document is captured as a filmstrip of screenshots about 100 ms apart. A video of the whole walk
 * is recorded by the configuration.
 *
 * SMG_SEED_FILE names a seed made beforehand ("seed levels"), so the same walk can run against
 * older plugin code, whose own seed helper does not know the scene layout. SMG_FILM_LABEL names
 * the run ("before", "after"). With SMG_FILM_EXPECT=clean (the default) the run fails on any native
 * flash; with SMG_FILM_EXPECT=record it only records - for the "before" run, whose flashes are the
 * point of the comparison.
 *
 * The sampling interval is one animation frame (flash check) and about 100 ms (filmstrip); a
 * flash shorter than one frame is seen by neither.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const fs = require('fs');
const { test, expect } = require('@playwright/test');
const { helper } = require('./support/play');
const system = require('./support/system');
const ui = require('./support/ui');

test.setTimeout(15 * 60 * 1000);

const LABEL = process.env.SMG_FILM_LABEL || 'after';
const EXPECT_CLEAN = (process.env.SMG_FILM_EXPECT || 'clean') === 'clean';

/**
 * Installed before any page script: the frame sampler.
 */
function sampler() {
  window.__smgFilm = { flashes: 0, firstFlash: null, settledAt: null, frames: 0 };
  const tick = () => {
    const film = window.__smgFilm;
    film.frames++;
    const body = document.body;
    if (body) {
      const settled = body.classList.contains('smg-game-ready') || body.classList.contains('smg-game-failed')
        || body.classList.contains('smg-rpg-active');
      if (settled && film.settledAt === null) {
        film.settledAt = Math.round(performance.now());
      }
      if (!settled) {
        for (const que of document.querySelectorAll('#responseform .que')) {
          const style = getComputedStyle(que);
          const rect = que.getBoundingClientRect();
          if (style.visibility === 'visible' && style.display !== 'none' && rect.width * rect.height > 0) {
            film.flashes++;
            if (film.firstFlash === null) {
              film.firstFlash = Math.round(performance.now());
            }
            break;
          }
        }
      }
    }
    requestAnimationFrame(tick);
  };
  requestAnimationFrame(tick);
}

/**
 * Capture the first second of a document and read the sampler.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} step The step name.
 * @param {Array} timeline Collects one entry per step.
 */
async function film(page, step, timeline) {
  const shots = [];
  for (let i = 0; i < 10; i++) {
    const file = test.info().outputPath(`${LABEL}-${step}-${String(i).padStart(2, '0')}.png`);
    const ok = await page.screenshot({ path: file }).then(() => true).catch(() => false);
    if (ok) {
      shots.push(file.split('/').pop());
    }
    await page.waitForTimeout(100);
  }
  await page.waitForTimeout(1200);
  const seen = await page.evaluate(() => window.__smgFilm || null);
  timeline.push({ step, ...seen, shots });
}

test(`filmstrip over four scenes and a level boundary (${LABEL})`, async ({ page }) => {
  const seed = process.env.SMG_SEED_FILE
    ? JSON.parse(fs.readFileSync(process.env.SMG_SEED_FILE, 'utf8'))
    : helper('seed', 'levels');
  await page.setViewportSize({ width: 1366, height: 900 });
  await page.addInitScript(sampler);
  const timeline = [];

  await system.signIn(page, seed.username, seed.password);
  await system.openCourse(page, seed.courseid);
  await ui.openActivity(page, seed.quizname);
  await page.locator('form[action*="startattempt.php"]').first()
    .locator('button[type="submit"], input[type="submit"]').first().click();
  await page.waitForURL(/attempt\.php/, { waitUntil: 'commit' });
  await film(page, 'scene1', timeline);

  for (const number of [2, 3, 4]) {
    const button = page.locator(`#quiznavbutton${number}`);
    if (!(await button.isVisible().catch(() => false))) {
      // The quiz navigation sits in the block drawer, which Boost closes on narrower windows.
      await page.locator('button[data-toggler="drawers"][data-action="toggle"][data-target="theme_boost-drawers-blocks"]')
        .filter({ visible: true }).first().click();
    }
    await button.click();
    await page.waitForLoadState('commit');
    await film(page, `scene${number}${number === 3 ? '-level2' : ''}`, timeline);
  }
  await page.reload({ waitUntil: 'commit' });
  await film(page, 'reload', timeline);
  await page.goBack({ waitUntil: 'commit' });
  await film(page, 'back', timeline);

  fs.writeFileSync(test.info().outputPath(`${LABEL}-timeline.json`), JSON.stringify(timeline, null, 2));
  test.info().annotations.push({ type: 'timeline', description: JSON.stringify(timeline.map((t) => ({
    step: t.step, flashes: t.flashes, firstFlash: t.firstFlash, settledAt: t.settledAt,
  }))) });
  if (EXPECT_CLEAN) {
    for (const entry of timeline) {
      expect(entry.flashes, `${entry.step}: frames with the plain quiz before the game`).toBe(0);
    }
  }
});
