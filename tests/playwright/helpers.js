/*
 * This file is part of Moodle - https://moodle.org/
 *
 * Moodle is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Moodle is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Moodle.  If not, see <https://www.gnu.org/licenses/>.
 */

/*
 * Shared helpers for the STACK Math Game browser suites.
 *
 * Each plugin carries its own copy: a Moodle plugin repository has to stand on its own, and a
 * shared package would tie the four repositories together at test level as well.
 *
 * The awkward parts are deliberate and were each learned from a failing run - see the comments on
 * fillStable() and chooseCourse() in particular.
 */

const { expect, test } = require('@playwright/test');

/**
 * Fill a field and make sure the value survives.
 *
 * Moodle's login password uses the `toggle_sensitive` component, whose JavaScript initialises after
 * the markup is in place and resets the field. Filling before that happens silently produced an
 * empty password: the value looked right, and the server then answered "Invalid login".
 *
 * @param {import('@playwright/test').Locator} field The input to fill.
 * @param {string} value The value to enter.
 * @returns {Promise<void>}
 */
async function fillStable(field, value) {
  let current = '';
  for (let attempt = 0; attempt < 3; attempt++) {
    await field.fill(value);
    // Give a late-initialising component the chance to reset the field before trusting the value.
    await field.page().waitForTimeout(300);
    current = await field.inputValue();
    if (current === value) {
      return;
    }
  }
  throw new Error(`The field kept losing its value; it now holds "${current}".`);
}

/**
 * Log in through Moodle's login form.
 *
 * Scoped to the login form and with the entered values verified: filling `#password` page-wide can
 * land on a different element, and the empty value only surfaces later as "Invalid login" on the
 * server. Checking the field before submitting turns that into an immediate, obvious failure.
 *
 * @param {import('@playwright/test').Page} page The page under test.
 * @param {string} username The username to use.
 * @param {string} password The password to use.
 * @returns {Promise<void>}
 */
async function loginAs(page, username, password) {
  await page.goto('/login/index.php');
  for (let attempt = 1; ; attempt++) {
    // Let the page's JavaScript settle first, otherwise a component that initialises afterwards can
    // still discard what was typed.
    await page.waitForLoadState('domcontentloaded');
    const form = page.locator('form[action*="login/index.php"]').first();
    const user = form.locator('input[name="username"]');
    const pass = form.locator('input[name="password"]');
    await fillStable(user, username);
    await fillStable(pass, password);
    // Waited for, not just clicked: a page opened straight after the click overtook the login
    // request, arrived without a session and showed the login form instead (issue #18). The wait
    // ends on the outcome - signed in, or back on the login form.
    await Promise.all([
      page.waitForURL((url) => !/\/login\/index\.php$/.test(url.pathname) || url.search.includes('loginredirect'),
        { timeout: 30000 }),
      form.locator('#loginbtn, button[type="submit"], input[type="submit"]').first().click(),
    ]);
    if (!/\/login\/index\.php$/.test(new URL(page.url()).pathname)) {
      return;
    }
    // Moodle answered with the login form again ("?loginredirect=1"): on a site whose caches were
    // just purged, the very first sign-in of a fresh session is now and then refused once - seen
    // in the server log as POST 303 -> GET /login/index.php?loginredirect=1. The form is filled
    // in again, once; a second refusal is a real failure.
    if (attempt >= 2) {
      throw new Error(`Sign-in as ${username} was refused twice (still at ${page.url()}).`);
    }
  }
}

/**
 * Fill a Moodle `passwordunmask` field.
 *
 * The element renders the real input behind an "click to enter text" anchor and keeps it hidden
 * until that anchor is used, so filling the input directly times out.
 *
 * @param {import('@playwright/test').Page} page The page under test.
 * @param {string} name The form field name.
 * @param {string} value The password to type.
 * @returns {Promise<void>}
 */
async function fillPasswordUnmask(page, name, value) {
  const input = page.locator(`input[name="${name}"]`);
  // The element hides the real input behind a "click to enter text" anchor until it is used.
  const edit = page.locator(
    `[data-passwordunmask="wrapper"]:has(input[name="${name}"]) [data-passwordunmask="edit"]`
  );
  if (await edit.count() && !(await input.isVisible())) {
    await edit.first().click();
  }
  await input.waitFor({ state: 'visible' });
  await fillStable(input, value);
}

/**
 * Open a page and assert it rendered rather than redirecting to login or erroring out.
 *
 * @param {import('@playwright/test').Page} page The page under test.
 * @param {string} url The URL to open.
 * @returns {Promise<void>}
 */
async function open(page, url) {
  const response = await page.goto(url);
  // Deliberately not 'networkidle': pages carrying an AJAX autocomplete keep polling and never
  // reach that state, which consumed the whole test timeout.
  await page.waitForLoadState('domcontentloaded');
  expect(response, `No response for ${url}`).not.toBeNull();
  expect(response.status(), `Unexpected HTTP status for ${url}`).toBe(200);
  await expect(page.locator('body')).not.toContainText(/Coding error|Exception|Debug info/i);
}

/**
 * Submit the form on the current page.
 *
 * Scoped to the form itself: a page-wide "first submit button" can pick up an unrelated control
 * from the header, which then never completes the action and only surfaces as a timeout.
 *
 * @param {import('@playwright/test').Page} page The page under test.
 * @returns {Promise<void>}
 */
async function submitForm(page) {
  // Moodle gives the primary submit of a moodleform the id `id_submitbutton`. Searching for "the
  // first form containing an input" instead picked up the search box in the page header, whose
  // button never completes the action and only showed up as a timeout.
  const button = page
    .locator('#id_submitbutton')
    .or(page.locator('[role="main"] button[type="submit"], [role="main"] input[type="submit"]'))
    .first();
  await button.waitFor({ state: 'visible' });
  await button.click();
}

/**
 * Choose a course in Moodle's AJAX course selector.
 *
 * The visible control is an autocomplete; the value that gets submitted lives in a hidden select
 * behind it. Calling selectOption on a plain `select[name="courseid"]` therefore silently did
 * nothing and left the required field empty.
 *
 * @param {import('@playwright/test').Page} page The page under test.
 * @param {string} courseId The course id to select.
 * @returns {Promise<void>}
 */
async function chooseCourse(page, courseId, courseName) {
  const hidden = page.locator('select[name="courseid"]');
  // The hidden select starts out EMPTY: Moodle fills it over AJAX once a search has run. Calling
  // selectOption on it therefore waits forever for an option that does not exist yet, so the
  // autocomplete has to be driven the way a user would.
  if (await hidden.locator(`option[value="${courseId}"]`).count()) {
    await hidden.selectOption(courseId, { force: true });
    return;
  }
  const input = page.locator('input[id^="form_autocomplete_input"]').first();
  await input.click();
  // Typed rather than set, so the widget's key handlers fire and the search actually starts.
  await input.pressSequentially(courseName);
  // Pick the suggestion that actually names the seeded course, not merely the first one the
  // search happened to return.
  const suggestion = page
    .locator('[id^="form_autocomplete_suggestions"] [role="option"]')
    .filter({ hasText: courseName })
    .first();
  await suggestion.waitFor({ state: 'visible', timeout: 15000 });
  await suggestion.click();
  // Confirm the choice reached the field that is actually submitted.
  await expect(hidden).toHaveValue(courseId);
}

/**
 * The student this worker plays as.
 *
 * Every worker has its own (seed.php creates SMG_STUDENT_WORKERS of them, the configuration runs
 * as many workers): attempts of one student are never started by two workers at once (issue #18).
 *
 * @returns {{username: string, password: string}} The worker's student.
 */
function studentAccount() {
  const base = process.env.SMG_STUDENT_USER;
  const count = Math.max(1, parseInt(process.env.SMG_STUDENT_WORKERS || '1', 10));
  const index = test.info().parallelIndex;
  if (index >= count) {
    throw new Error(`Worker ${index + 1} has no student of its own: only ${count} seeded (SMG_STUDENT_WORKERS).`);
  }
  return { username: index === 0 ? base : `${base}${index + 1}`, password: process.env.SMG_STUDENT_PASS };
}

/** How long an attempt start may take: STACK instantiates the question through the CAS. */
const ATTEMPT_START_TIMEOUT = 45000;

/**
 * Record the requests the page has sent but not yet seen answered.
 *
 * Used to name the request a navigation is stuck on, instead of failing with a bare timeout.
 *
 * @param {import('@playwright/test').Page} page The page under test.
 * @returns {{describe: function(): string, stop: function(): void}} Tracker.
 */
function trackPendingRequests(page) {
  const open = new Map();
  const failed = [];
  const started = (request) => open.set(request, Date.now());
  const finished = (request) => open.delete(request);
  const broke = (request) => {
    open.delete(request);
    const failure = request.failure();
    failed.push(`${request.method()} ${new URL(request.url()).pathname} (${failure ? failure.errorText : 'failed'})`);
  };
  page.on('request', started);
  page.on('requestfinished', finished);
  page.on('requestfailed', broke);
  return {
    describe: () => {
      const pending = Array.from(open.entries()).map(([request, since]) => {
        const seconds = Math.round((Date.now() - since) / 1000);
        return `${request.method()} ${new URL(request.url()).pathname} (no answer for ${seconds} s)`;
      });
      return pending.concat(failed).join(', ');
    },
    stop: () => {
      page.off('request', started);
      page.off('requestfinished', finished);
      page.off('requestfailed', broke);
    },
  };
}

/**
 * Start (or resume) a quiz attempt and wait until the game runtime has taken over.
 *
 * The attempt page renders before game_engine.js has finished its bootstrap, so asserting on
 * the game UI immediately after navigation raced the four web-service calls and failed at
 * random. Waiting for the runtime shell the engine injects is the only reliable signal that
 * the game - rather than the plain quiz - is on screen.
 *
 * @param {import('@playwright/test').Page} page The page under test.
 * @param {string} cmid The quiz course-module id.
 * @returns {Promise<void>}
 */
async function startGameAttempt(page, cmid) {
  await open(page, `/mod/quiz/view.php?id=${cmid}`);

  // Addressed through the form that starts an attempt, not through button text. The label is
  // translated and differs between Moodle versions ("Attempt quiz", "Re-attempt quiz", "Continue
  // your attempt"), and a text locator silently matched nothing - the test then waited 60s for a
  // question that was never going to appear.
  const startForm = page.locator('form[action*="startattempt.php"]');
  if (await startForm.count()) {
    const pending = trackPendingRequests(page);
    // Not awaited on its own: Playwright's click() waits for the navigation it starts, so a start
    // request the server never answers would hang inside the click with no diagnosis at all.
    const clicked = startForm.first().locator('button[type="submit"], input[type="submit"]').first().click()
      .catch(() => {});
    // Synchronised on the outcome, not on a snapshot: after the click either the attempt page
    // loads or Moodle shows its preflight/confirmation dialog first. Counting the dialog right
    // after the click raced the navigation - and when the server never answered, the test died
    // inside count() with no hint why (issue #18, L18b).
    const confirm = page.locator('#id_submitbutton, .modal-dialog button[data-action="save"]').first();
    const outcome = await Promise.race([
      page.waitForURL(/\/mod\/quiz\/attempt\.php/, { timeout: ATTEMPT_START_TIMEOUT }).then(() => 'attempt', () => 'none'),
      confirm.waitFor({ state: 'visible', timeout: ATTEMPT_START_TIMEOUT }).then(() => 'confirm', () => 'none'),
    ]);
    if (outcome !== 'none') {
      await clicked;
    }
    if (outcome === 'confirm') {
      await confirm.click();
      await page.waitForURL(/\/mod\/quiz\/attempt\.php/, { timeout: ATTEMPT_START_TIMEOUT }).catch(() => {});
    }
    if (!/\/mod\/quiz\/attempt\.php/.test(page.url())) {
      // Said what the page says, not a bare timeout: Moodle's error box (with debug info where
      // the site shows it) names the cause. A duplicate attempt number means two starts for the
      // same student - the per-worker isolation is broken, which is a failure, not a retry case.
      const shown = await page.locator('.errorbox, .alert-danger, [data-rel="fatalerror"], .debuginfo')
        .allInnerTexts().catch(() => []);
      const said = shown.join(' | ').replace(/\s+/g, ' ').slice(0, 600);
      if (/quiuseatt|duplicate key|Duplicate entry/i.test(said + (await page.content().catch(() => '')))) {
        throw new Error(`Two attempt starts for the same student (attempt number taken): ${said || 'see page'}. `
          + 'Each worker must play as its own student (helpers.studentAccount(), seed.php SMG_STUDENT_WORKERS).');
      }
      throw new Error(`The quiz attempt did not open within ${ATTEMPT_START_TIMEOUT / 1000} s. Still at ${page.url()}; `
        + `the page says: ${said || 'nothing'}; `
        + `open or failed requests: ${pending.describe() || 'none'}. A pending POST /mod/quiz/startattempt.php `
        + 'means the server is still working on the attempt start - for STACK typically the CAS (see the '
        + 'Maxima check in the workflow).');
    }
    pending.stop();
  }

  // Synchronised on what the student actually sees. The RPG hides the original .que on purpose
  // and shows the question in its own panel, so waiting for a visible .que timed out there and
  // passed only on the retry, by luck of timing (issue #18). The shell proves the engine started;
  // one of the modes' own surfaces proves the mode did.
  await page.locator('.smg-runtime-shell').waitFor({ state: 'attached', timeout: 60000 });
  await page.locator(
    '.smg-rpg-stage:visible, .smg-eg-bubble:visible, .smg-ww-chat:visible, .que[data-smg-controlled="1"]:visible'
  ).first().waitFor({ state: 'visible', timeout: 60000 });
  // And shown: the frame lifts once the page has settled; until then nothing can be used.
  await page.locator('body.smg-game-ready').waitFor({ state: 'attached', timeout: 60000 });
}

/**
 * Return the asset URLs the active game mode actually requested.
 *
 * Issue #4 is about assets that resolve to the wrong path, and a wrong path is invisible in the
 * DOM - the element is simply blank. Recording the network instead makes a 404 an assertable
 * fact rather than something a human has to notice in a screenshot.
 *
 * @param {import('@playwright/test').Page} page The page under test.
 * @returns {{urls: string[], failed: string[]}} Collector, filled while the page runs.
 */
function collectAssetRequests(page) {
  const collector = { urls: [], failed: [] };
  page.on('response', (response) => {
    const url = response.url();
    if (!url.includes('/local/stackmathgame/')) {
      return;
    }
    collector.urls.push(url);
    if (response.status() >= 400) {
      collector.failed.push(`${response.status()} ${url}`);
    }
  });
  return collector;
}

module.exports = {
  fillStable,
  loginAs,
  fillPasswordUnmask,
  open,
  submitForm,
  chooseCourse,
  startGameAttempt,
  studentAccount,
  collectAssetRequests,
};

