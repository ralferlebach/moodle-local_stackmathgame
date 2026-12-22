/**
 * Collecting browser trouble, and writing the run summary GitHub shows.
 *
 * @module     local_stackmathgame/e2e/artifact-summary
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const fs = require('fs');

/**
 * Watch a page for the failures that never raise an exception.
 *
 * An uncaught JavaScript error, a 404 for a sprite or a 500 from a web service all leave the test
 * green: Playwright only fails on what it was told to assert. In this plugin those are exactly
 * the failures that matter - a missing asset is invisible in the rendered page, and a broken AMD
 * module simply means nothing happens.
 *
 * Requests that fail for reasons outside the plugin - a favicon, an analytics beacon - would
 * make the suite flaky, so only same-origin requests are counted.
 *
 * @param {import('@playwright/test').Page} page The page to watch.
 * @param {string} baseurl The site's own origin.
 * @returns {{consoleErrors: string[], pageErrors: string[], failedRequests: string[], badResponses: string[]}}
 *          The collector, filled as the run proceeds.
 */
function watchForTrouble(page, baseurl) {
  const collected = {
    consoleErrors: [],
    pageErrors: [],
    failedRequests: [],
    badResponses: [],
    serviceErrors: [],
    corePreferenceRejections: [],
    coreExcluded: [],
    uncaught: [],
  };

  page.on('console', (message) => {
    if (message.type() !== 'error') {
      return;
    }
    // "Failed to load resource" is Chromium echoing a network failure into the console, without
    // the URL. The network itself is judged below by requestfailed and response, which do know
    // the URL and count only the site's own requests. Counting the echo as well let every
    // third-party asset the sandbox could not reach - fonts and a CDN behind an intercepting
    // proxy, reported as ERR_CERT_AUTHORITY_INVALID - fail a journey whose own requests were all
    // fine. What this listener is for is script errors, and those it still catches.
    if (message.text().startsWith('Failed to load resource')) {
      return;
    }
    collected.consoleErrors.push(message.text());
  });

  page.on('pageerror', (error) => {
    // Moodle core, not this plugin (issue #20, re-audit 21.12.): on the question bank's page and the
    // quiz structure page, qbank_managecategories' category filter stores the "include subcategories"
    // preference through the REST API (core_user/repository setUserPreference) without a catch. With
    // the value '' core answers 400 "Invalid parameter value detected (Invalid value for preference
    // 'qbank_managecategories_includesubcategories_filter_default': '')"; core/fetch rejects with that
    // status text - a string, no stack - and the browser reports it as uncaught, split at ": " into
    // name and message ("'')" locally, "Invalid parameter value detected" in CI). Seen in the trace:
    // the POST, its 400 and the rejection on the same page. Such an error is excluded only when it is
    // provably that rejection: no stack, on one of those pages, and its text is the status text of a
    // failed request for that preference from the same page (decided when the report is made, so the
    // order of the two events does not matter). Anything else still counts; every exclusion is listed.
    collected.uncaught.push({ name: error.name || '', message: error.message || '', stack: error.stack || '', url: page.url() });
  });

  page.on('requestfailed', (request) => {
    if (request.url().startsWith(baseurl)) {
      collected.failedRequests.push(`${request.url()} (${request.failure()?.errorText})`);
    }
  });

  page.on('response', (response) => {
    if (!response.url().startsWith(baseurl)) {
      return;
    }
    // Moodle core, not this plugin: the question bank's category filter reads a user preference
    // through the REST API before it has ever been set, and an unset preference is answered with
    // 400. It happens once per fresh site, on the question bank page, and the filter then sets it.
    if (response.status() >= 400
        && /\/user\/current\/preferences\/qbank_managecategories_includesubcategories_filter_default$/.test(response.url())) {
      // Recorded, not counted: what the page's uncaught rejection is matched against (above).
      collected.corePreferenceRejections.push({ url: page.url(), status: response.status(), statusText: response.statusText() });
      response.text().then((body) => {
        collected.coreExcluded.push(`core preference request ${response.status()} "${response.statusText()}": `
          + `${body.replace(/\s+/g, ' ').slice(0, 300)} on ${page.url()}`);
      }).catch(() => null);
      return;
    }
    if (response.status() >= 400) {
      collected.badResponses.push(`${response.status()} ${response.url()}`);
    }
    // A web service call answers 200 with an error in the body. Which call failed, and with what,
    // is what an uncaught "Invalid parameter value detected" on a page does not say (issue #18).
    if (/\/lib\/ajax\/service(-nologin)?\.php/.test(response.url())) {
      let calls = [];
      try {
        calls = JSON.parse(response.request().postData() || '[]');
      } catch (e) {
        calls = [];
      }
      response.json().then((results) => {
        (Array.isArray(results) ? results : [results]).forEach((result, index) => {
          if (result && result.error) {
            const exception = result.exception || {};
            const call = calls[index] || {};
            collected.serviceErrors.push(`${call.methodname || '?'}(${JSON.stringify(call.args || {}).slice(0, 200)}): `
              + `${exception.errorcode || ''} ${exception.message || ''} on ${page.url()}`);
          }
        });
      }).catch(() => null);
    }
  });

  return collected;
}

/**
 * Sort the uncaught errors: core's unhandled preference rejection (see watchForTrouble), or a fault.
 *
 * @param {Object} collected The collector from watchForTrouble().
 */
function classifyUncaught(collected) {
  (collected.uncaught || []).splice(0).forEach((error) => {
    const text = error.name && error.name !== 'Error' ? `${error.name}: ${error.message}` : error.message;
    const core = !error.stack && /\/(mod\/quiz|question)\/edit\.php/.test(error.url) && error.message !== ''
      && collected.corePreferenceRejections.find((r) => r.url === error.url && r.statusText !== ''
        && (r.statusText === text || r.statusText === error.message || r.statusText.startsWith(error.message)));
    if (core) {
      collected.coreExcluded.push(`core_user setUserPreference/getUserPreference rejected (${core.status} "${core.statusText}") `
        + `on ${error.url}`);
      return;
    }
    // With the page and the first frame of the stack: an error whose message is empty - a
    // rejected promise with no reason - is otherwise reported as '' and cannot be traced.
    const where = error.stack.split('\n').slice(0, 3).join(' | ');
    collected.pageErrors.push(`${text || '(no message)'} on ${error.url} ${where}`.trim());
  });
}

/**
 * Turn the collector into a message, or an empty string when nothing went wrong.
 *
 * @param {Object} collected The collector from watchForTrouble().
 * @returns {string} A readable report, or ''.
 */
function describeTrouble(collected) {
  classifyUncaught(collected);
  const parts = [];
  const add = (label, list) => {
    if (list.length) {
      parts.push(`${label}:\n  ${list.slice(0, 10).join('\n  ')}`);
    }
  };

  add('Uncaught JavaScript errors', collected.pageErrors);
  add('Console errors', collected.consoleErrors);
  add('Failed requests', collected.failedRequests);
  add('HTTP 4xx/5xx responses', collected.badResponses);
  // Context, not a failure of its own: a page may handle a refused call itself. When something else
  // went wrong, the refused calls say which request was behind it.
  if (parts.length) {
    add('Web service errors (context)', collected.serviceErrors || []);
    add('Excluded as Moodle core (context)', collected.coreExcluded || []);
  }

  return parts.join('\n\n');
}

/**
 * Append a summary to the GitHub Actions step summary, when running there.
 *
 * Written from the test rather than the workflow because only the test knows how far it got. A
 * workflow-level summary can say "failed"; this one can say which step was the last to succeed,
 * which is the first thing anybody wants to know.
 *
 * @param {string[]} completed The steps that finished.
 * @param {string} [failed] The step that failed, if any.
 * @param {string} [detail] Extra detail about the failure.
 * @param {string} [game] The game the journey played, for the heading.
 */
function writeStepSummary(completed, failed, detail, game) {
  const target = process.env.GITHUB_STEP_SUMMARY;
  if (!target) {
    return;
  }

  const lines = [`# StackMathGame E2E – ${game || 'RPG'}`, ''];
  completed.forEach((step) => lines.push(`✅ ${step}  `));
  if (failed) {
    lines.push(`❌ ${failed}  `);
    if (detail) {
      lines.push('', '```', detail.slice(0, 2000), '```');
    }
  }
  lines.push(
    '',
    'Artifacts:',
    '- HTML report',
    '- screenshots',
    '- trace',
    '- full video',
    '- result JSON',
    ''
  );

  fs.appendFileSync(target, lines.join('\n'));
}

module.exports = { describeTrouble, watchForTrouble, writeStepSummary };
