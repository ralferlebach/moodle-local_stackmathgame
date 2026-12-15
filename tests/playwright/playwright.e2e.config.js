/**
 * Playwright configuration for the UI-only acceptance journey.
 *
 * Separate from playwright.config.js because the two suites want opposite things. The seeded
 * specs are short, independent and parallel; this one is a single long journey where each step
 * depends on the last.
 *
 * No retries, deliberately. A journey that only works the second time is not working, and a retry
 * would restart against a half-built course and fail for a different reason than the first
 * attempt - which makes the report harder to read, not easier.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { defineConfig } = require('@playwright/test');

// SMG_VIEWPORT=1920x1080 for reference captures at a given size. Unset in CI, which keeps
// Playwright's default.
const viewport = (process.env.SMG_VIEWPORT || '').match(/^(\d+)x(\d+)$/);

module.exports = defineConfig({
  testDir: './e2e',
  testMatch: '**/*.spec.js',
  // One-off records (the #20 before/after filmstrip, the #1 flow overview check, the #13 menu
  // check per Moodle version) run only when asked for: they are evidence taken once, not
  // regressions to repeat on every push.
  testIgnore: process.env.SMG_ONEOFF
    ? []
    : ['**/flicker-filmstrip.spec.js', '**/flow-overview.spec.js', '**/menu-check.spec.js'],
  timeout: 20 * 60 * 1000,
  expect: { timeout: 30000 },
  retries: 0,
  workers: 1,
  use: {
    // chromium (default) or firefox: the same specs on the second engine (issues #16, #20).
    browserName: process.env.SMG_BROWSER || 'chromium',
    baseURL: process.env.SMG_BASE_URL || 'http://127.0.0.1:8000',
    headless: true,
    ...(viewport ? { viewport: { width: Number(viewport[1]), height: Number(viewport[2]) } } : {}),
    // Only for local reference captures behind an intercepting proxy, where third-party HTTPS -
    // MathJax's CDN, for one - fails certificate checks and the maths stays as raw TeX. Never set
    // in CI, where certificates are real.
    ignoreHTTPSErrors: !!process.env.SMG_IGNORE_HTTPS_ERRORS,
    // Recorded on success as well as on failure. A green run is the deliverable here: a watchable
    // record of the finished game, usable for documentation and for showing the plugin to people
    // who will never read a test report.
    // SMG_NO_RECORD=1 turns recording off for a faster local iteration. It is not needed for the
    // journey to pass: an earlier suspicion that recording broke the login turned out to be the
    // login retry failing to recognise its own success. CI records.
    video: process.env.SMG_NO_RECORD ? 'off' : 'on',
    screenshot: 'on',
    trace: process.env.SMG_NO_RECORD ? 'off' : 'on',
    // A Chromium that is already installed, instead of the one this Playwright release downloads.
    // For local runs on a machine without network access to the browser CDN; unset in CI.
    ...(process.env.SMG_CHROMIUM_PATH ? { launchOptions: { executablePath: process.env.SMG_CHROMIUM_PATH } } : {}),
    actionTimeout: 60000,
    navigationTimeout: 90000,
  },
  reporter: [
    ['list'],
    ['html', { open: 'never', outputFolder: 'e2e-report' }],
    ['json', { outputFile: 'e2e-report/results.json' }],
  ],
  outputDir: 'e2e-artifacts',
});
