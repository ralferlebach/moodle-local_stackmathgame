/**
 * First paint and composition of the game, across modes, viewports, zoom, editor and scenes
 * (issues #20, #15, #5).
 *
 * For every combination, from the start of each document: no question of the attempt form is
 * visible before the game has settled (no raw quiz flash); once ready, exactly one question is
 * visible, inside the game; its check control is on screen and not covered; nothing shifts the
 * layout after "ready" (Chromium's layout-shift record; Firefox has no such API, recorded N/A).
 * Each combination walks: first scene, the next scene, across a real level boundary (a quiz
 * section heading), a reload and the browser's back button. Scene changes use the quiz's own
 * navigation, so the walk is the same for every mode.
 *
 * A filmstrip of the first second of every document is written to the test's output folder.
 * The sampling interval is one animation frame for the flash check and about 100 ms for the
 * filmstrip; a flash shorter than one frame cannot be seen by either.
 *
 * Run with SMG_BROWSER=firefox for the second engine. Signing in and opening the course are
 * system functions; everything else is clicked.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { test, expect } = require('@playwright/test');
const { helper } = require('./support/play');
const system = require('./support/system');
const ui = require('./support/ui');

test.setTimeout(10 * 60 * 1000);

const MODES = [
  { slug: 'rpg_default', name: 'rpg' },
  { slug: 'exitgames_default', name: 'exit' },
  { slug: 'wisewizzard_default', name: 'mentor' },
];
const VIEWS = [
  { name: 'desktop', width: 1366, height: 900, zoom: 1 },
  { name: 'phone390', width: 390, height: 844, zoom: 1 },
  // Page zoom at 200 %: the browser lays the page out in half as many CSS pixels.
  { name: 'zoom200', width: 1366, height: 900, zoom: 2 },
];
const EDITOR = ['off', 'on'];

/**
 * Installed before any page script: records native flashes, the settle time and layout shifts.
 */
function instrument() {
  window.__smg = { flashes: [], shifts: [], settledAt: 0, start: performance.now() };
  try {
    new PerformanceObserver((list) => {
      list.getEntries().forEach((entry) => {
        if (!entry.hadRecentInput) {
          window.__smg.shifts.push({ at: Math.round(entry.startTime), value: entry.value });
        }
      });
    }).observe({ type: 'layout-shift', buffered: true });
    window.__smg.cls = true;
  } catch (e) {
    window.__smg.cls = false;
  }
  const tick = () => {
    const body = document.body;
    if (body) {
      const settled = body.classList.contains('smg-game-ready') || body.classList.contains('smg-game-failed');
      if (settled && !window.__smg.settledAt) {
        window.__smg.settledAt = Math.round(performance.now());
      }
      if (!settled) {
        document.querySelectorAll('#responseform .que').forEach((que) => {
          const style = getComputedStyle(que);
          const rect = que.getBoundingClientRect();
          if (style.visibility === 'visible' && style.display !== 'none' && rect.width * rect.height > 0) {
            window.__smg.flashes.push({ at: Math.round(performance.now()), id: que.id });
          }
        });
      }
    }
    requestAnimationFrame(tick);
  };
  requestAnimationFrame(tick);
}

/**
 * Capture a short filmstrip of the document as it loads.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} prefix File name prefix.
 */
async function filmstrip(page, prefix) {
  for (let i = 0; i < 8; i++) {
    await page.screenshot({ path: test.info().outputPath(`${prefix}-${String(i).padStart(2, '0')}.png`) })
      .catch(() => null);
    await page.waitForTimeout(100);
  }
}

/**
 * Wait for the game to settle, then judge the scene.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} where Which scene of the walk, for messages.
 */
async function judge(page, where) {
  await expect(page.locator('body.smg-game-ready, body.smg-game-failed')).toHaveCount(1, { timeout: 60000 });
  await expect(page.locator('body.smg-game-ready'), `${where}: the game did not start`).toHaveCount(1);
  // Let late work (MathJax, editor, images) happen, then look.
  await page.waitForTimeout(1500);
  // On a small window Boost lays an open block drawer over the page and stops the page from
  // scrolling (Moodle 5.x opens it by default); a player closes it to reach the game. That is
  // Moodle's drawer, not the game's layout, so it is closed - by its own button - before judging.
  const drawerclose = page.locator('.drawer.show [data-action="closedrawer"]').filter({ visible: true });
  if (await page.evaluate(() => window.innerWidth < 992) && await drawerclose.count()) {
    await drawerclose.first().click();
    await page.waitForTimeout(500);
    test.info().annotations.push({ type: where, description: 'block drawer closed first (small window)' });
  }
  const seen = await page.evaluate(() => {
    const visible = (el) => {
      const s = getComputedStyle(el);
      const r = el.getBoundingClientRect();
      return s.visibility === 'visible' && s.display !== 'none' && r.width * r.height > 0;
    };
    const formulations = Array.from(document.querySelectorAll('#responseform .formulation')).filter(visible);
    const checks = Array.from(document.querySelectorAll('.smg-action-check')).filter(visible);
    let covered = null;
    if (checks[0]) {
      // Instantly: Moodle 5.x (Bootstrap 5) scrolls smoothly, so a smooth scroll would still be
      // on its way when the position is read.
      checks[0].scrollIntoView({ block: 'center', behavior: 'instant' });
      const r = checks[0].getBoundingClientRect();
      const top = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
      covered = !(top && (top === checks[0] || checks[0].contains(top)));
    }
    const settled = window.__smg.settledAt;
    const late = window.__smg.shifts.filter((s) => s.at > settled + 50).reduce((a, s) => a + s.value, 0);
    return {
      flashes: window.__smg.flashes,
      formulations: formulations.length,
      checks: checks.length,
      covered,
      cls: window.__smg.cls,
      lateShift: Math.round(late * 1000) / 1000,
      hscroll: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
    };
  });
  expect(seen.flashes, `${where}: the plain quiz showed before the game`).toEqual([]);
  expect(seen.formulations, `${where}: not exactly one question visible`).toBe(1);
  expect(seen.checks, `${where}: not exactly one check control`).toBe(1);
  expect(seen.covered, `${where}: the check control is covered`).toBe(false);
  if (seen.cls) {
    expect(seen.lateShift, `${where}: the layout moved after the game was ready`).toBeLessThan(0.1);
  }
  test.info().annotations.push({ type: where, description: JSON.stringify({ lateShift: seen.cls ? seen.lateShift : 'N/A (no layout-shift API)', hscroll: seen.hscroll }) });
}

/**
 * Open a question through the quiz navigation block.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {number} number The question number.
 */
async function openQuestion(page, number) {
  const link = page.locator(`#quiznavbutton${number}`);
  if (!(await link.isVisible().catch(() => false))) {
    // On a phone the navigation sits in the closed block drawer: its opener (not the drawer's own,
    // hidden close button, which carries the same target).
    await page.locator('button[data-toggler="drawers"][data-action="toggle"][data-target="theme_boost-drawers-blocks"]')
      .filter({ visible: true }).first().click();
  }
  await link.scrollIntoViewIfNeeded();
  await link.click();
  await page.waitForLoadState('domcontentloaded');
}

// The full matrix (3 modes x 3 views x 2 editor states) with SMG_MATRIX=full; by default every
// mode on the desktop, and the RPG on the phone and at 200 % - with and without the editor.
const FULL = process.env.SMG_MATRIX === 'full';
const included = (mode, view, editor) => FULL
  || (view.name === 'desktop' && editor === 'off')
  || (mode.name === 'rpg' && view.name !== 'desktop');

for (const mode of MODES) {
  for (const view of VIEWS) {
    for (const editor of EDITOR) {
      if (!included(mode, view, editor)) {
        continue;
      }
      test(`${mode.name} / ${view.name} / editor ${editor}: first paint and composition across scenes`, async ({ page }) => {
        helper('editor', editor);
        const seed = helper('seed', 'quest', mode.slug);
        expect(seed.blockers).toEqual([]);
        await page.setViewportSize({ width: view.width, height: view.height });
        await page.addInitScript(instrument);
        if (view.zoom !== 1) {
          await page.addInitScript((zoom) => {
            document.addEventListener('DOMContentLoaded', () => {
              document.documentElement.style.zoom = String(zoom);
            });
          }, view.zoom);
        }
        await system.signIn(page, seed.username, seed.password);
        await system.openCourse(page, seed.courseid);
        await ui.openActivity(page, seed.quizname);
        const start = page.locator('form[action*="startattempt.php"]').first()
          .locator('button[type="submit"], input[type="submit"]').first();
        await start.click();
        await page.waitForURL(/attempt\.php/, { waitUntil: 'commit' });
        await filmstrip(page, `${mode.name}-${view.name}-${editor}-first`);
        await judge(page, 'first scene');

        // Slots 1-3 are a quest on one page; slot 4 opens "Level 2". Question 4 is the next page.
        await openQuestion(page, 4);
        await filmstrip(page, `${mode.name}-${view.name}-${editor}-level2`);
        await judge(page, 'level boundary');

        await page.reload({ waitUntil: 'commit' });
        await filmstrip(page, `${mode.name}-${view.name}-${editor}-reload`);
        await judge(page, 'reload');

        await page.goBack({ waitUntil: 'commit' });
        await judge(page, 'back');
      });
    }
  }
}
