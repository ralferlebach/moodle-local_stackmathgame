/**
 * The game under the browsers' own zoom and text size, not under a narrowed CSS viewport (issue #20,
 * AK08, AK10-AK12, AK16).
 *
 * The runtime matrix lays the page out at the size a 200 % zoom produces - half the CSS viewport at
 * twice the density. That shows the layout, but it is not zoom: no browser setting is in play. Here
 * the browsers' own mechanisms are used, each only inside this test's own browser profile:
 *
 *  - Chromium page zoom 200 %: a test-only extension calls chrome.tabs.setZoom(), the API behind
 *    Ctrl/Cmd + and the zoom menu. The page then reports half the CSS width and twice the pixel
 *    ratio, exactly as after a user's zoom.
 *  - Chromium font size: the profile's "Font size" setting (Settings > Appearance), 32 px instead of
 *    16 px - text only, the layout width stays.
 *  - Firefox font size: the profile's Settings > Fonts > Size, 32 px instead of 16 px - text only.
 *
 * In each: the quest's first scene is answered with the keyboard alone (focus moves to the check by
 * Tab, Enter checks, the focus is visible), the feedback and the way on are visible and reachable,
 * nothing scrolls sideways, and the way on leads into the next scene.
 *
 * Signing in and opening the course are system functions; everything else is typed.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const fs = require('fs');
const os = require('os');
const path = require('path');
const { test, expect, chromium, firefox } = require('@playwright/test');
const { helper, waitForGame, typeAnswer, waitForValidation, stackField } = require('./support/play');
const system = require('./support/system');
const ui = require('./support/ui');

test.describe.configure({ mode: 'serial' });
test.setTimeout(10 * 60 * 1000);

const WINDOW = { width: 1280, height: 800 };

/**
 * A Chromium extension that zooms every tab of the test profile to the given factor.
 *
 * @param {number} factor The zoom factor.
 * @returns {string} The extension's directory.
 */
function zoomExtension(factor) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'smg-zoom-ext-'));
  fs.writeFileSync(path.join(dir, 'manifest.json'), JSON.stringify({
    manifest_version: 3,
    name: 'StackMathGame test zoom',
    version: '1.0',
    permissions: ['tabs'],
    background: { service_worker: 'sw.js' },
  }));
  fs.writeFileSync(path.join(dir, 'sw.js'),
    `chrome.tabs.onUpdated.addListener((id, info) => { if (info.status) { chrome.tabs.setZoom(id, ${factor}); } });\n`);
  return dir;
}

/**
 * A Chromium profile whose font size setting is the given size.
 *
 * @param {number} size The default font size in pixels.
 * @returns {string} The profile directory.
 */
function fontSizeProfile(size) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'smg-font-profile-'));
  fs.mkdirSync(path.join(dir, 'Default'));
  fs.writeFileSync(path.join(dir, 'Default', 'Preferences'), JSON.stringify({
    webkit: { webprefs: { default_font_size: size, default_fixed_font_size: Math.round(size * 0.8125) } },
  }));
  return dir;
}

const CASES = [
  {
    name: 'Chromium page zoom 200 % (browser zoom API)',
    open: async () => {
      const ext = zoomExtension(2);
      const context = await chromium.launchPersistentContext(fs.mkdtempSync(path.join(os.tmpdir(), 'smg-zoom-')), {
        channel: 'chromium',
        headless: true,
        viewport: WINDOW,
        args: [`--disable-extensions-except=${ext}`, `--load-extension=${ext}`],
      });
      return context;
    },
    expectZoom: async (page) => {
      await expect.poll(() => page.evaluate(() => window.devicePixelRatio), { timeout: 15000 }).toBeCloseTo(2, 1);
      expect(await page.evaluate(() => window.innerWidth)).toBeLessThanOrEqual(WINDOW.width / 2 + 1);
    },
  },
  {
    name: 'Chromium font size setting 32 px',
    open: async () => chromium.launchPersistentContext(fontSizeProfile(32), {
      // The profile's settings are read by the full browser, not by the headless shell.
      channel: 'chromium', headless: true, viewport: WINDOW,
    }),
    expectZoom: async (page) => {
      expect(await page.evaluate(() => parseFloat(getComputedStyle(document.documentElement).fontSize)))
        .toBeGreaterThanOrEqual(30);
    },
  },
  {
    name: 'Firefox font size setting 32 px',
    open: async () => {
      // Settings > Fonts > Size, as stored in the profile.
      const browser = await firefox.launch({ headless: true, firefoxUserPrefs: {
        'font.size.variable.x-western': 32, 'font.size.monospace.x-western': 26,
      } });
      const context = await browser.newContext({ viewport: WINDOW });
      context.on('close', () => browser.close());
      return context;
    },
    expectZoom: async (page) => {
      expect(await page.evaluate(() => parseFloat(getComputedStyle(document.documentElement).fontSize)))
        .toBeGreaterThanOrEqual(30);
    },
  },
];

for (const zoom of CASES) {
  test(`${zoom.name}: the scene is answered by keyboard, its feedback and way on stay usable`, async ({}, info) => {
    helper('editor', 'off');
    const seed = helper('seed', 'quest', 'rpg_default');
    expect(seed.blockers).toEqual([]);
    const context = await zoom.open();
    const page = context.pages()[0] || await context.newPage();
    await system.signIn(page, seed.username, seed.password);
    await system.openCourse(page, seed.courseid);
    await ui.openActivity(page, seed.quizname);
    await page.locator('form[action*="startattempt.php"]').first()
      .locator('button[type="submit"], input[type="submit"]').first().click();
    await page.waitForURL(/attempt\.php/, { waitUntil: 'domcontentloaded' });
    await waitForGame(page);
    await zoom.expectZoom(page);

    const sideways = () => page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    expect(await sideways(), 'The page scrolls sideways').toBeLessThanOrEqual(1);
    await expect(page.locator('.smg-rpg-stage').first(), 'The stage is not shown').toBeVisible();

    // Keyboard only: into the field, type, Tab to the check, Enter.
    await stackField(page).focus();
    await typeAnswer(page, false, ['5']);
    await waitForValidation(page, true);
    let reached = false;
    for (let i = 0; i < 25 && !reached; i++) {
      await page.keyboard.press('Tab');
      reached = await page.evaluate(() => !!document.activeElement && document.activeElement.matches('.smg-action-check'));
    }
    expect(reached, 'Tab never reaches the check control').toBe(true);
    expect(await page.evaluate(() => document.activeElement.matches(':focus-visible')), 'The focus is not visible')
      .toBe(true);
    await page.keyboard.press('Enter');
    const status = page.locator('.smg-runtime-status');
    await expect.poll(async () => status.getAttribute('data-smg-status'), { timeout: 90000 }).toBe('status_saved');

    const feedback = page.locator('.smg-rpg-feedback').first();
    await expect(feedback).toContainText('Correct');
    await feedback.scrollIntoViewIfNeeded();
    await expect(feedback).toBeInViewport();
    const way = page.locator('a.smg-rpg-next[href]').first();
    await way.scrollIntoViewIfNeeded();
    await expect(way).toBeInViewport();
    expect(await sideways(), 'The page scrolls sideways after the answer').toBeLessThanOrEqual(1);
    const box = await way.boundingBox();
    const hit = await page.evaluate(([x, y]) => {
      const el = document.elementFromPoint(x, y);
      return el && el.closest('a.smg-rpg-next') ? 'the control' : (el ? el.outerHTML.slice(0, 120) : 'nothing');
    }, [box.x + box.width / 2, box.y + box.height / 2]);
    expect(hit, 'Something covers the way on').toBe('the control');
    await way.focus();
    await page.keyboard.press('Enter');
    await page.waitForLoadState('domcontentloaded');
    await waitForGame(page);
    await expect(page.locator('.smg-rpg-stage').first()).toBeVisible();
    expect(await sideways()).toBeLessThanOrEqual(1);
    await info.attach('zoom', {
      body: JSON.stringify(await page.evaluate(() => ({
        dpr: window.devicePixelRatio, innerWidth: window.innerWidth,
        rootFont: getComputedStyle(document.documentElement).fontSize,
      }))),
      contentType: 'application/json',
    });
    await context.close();
  });
}
