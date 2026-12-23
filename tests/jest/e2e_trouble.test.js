/**
 * The E2E trouble report (issues #18, #20; re-audits 21. and 22.12.2026).
 *
 * Driven through the real collector: watchForTrouble() gets a page that emits the browser events,
 * describeTrouble() and writeStepSummary() write what the run shows publicly. Moodle core's one
 * unhandled preference rejection is excluded - and only it: 400, POST, that preference, value '',
 * the exact status text, one error per rejection. Everything public is redacted first, and
 * withheld when it cannot be made safe.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const fs = require('fs');
const os = require('os');
const path = require('path');
const diag = require('../playwright/e2e/support/artifact-summary.js');

const BASE = 'http://127.0.0.1:8000';
const PREF = 'qbank_managecategories_includesubcategories_filter_default';
const ENDPOINT = `${BASE}/r.php/api/rest/v2/user/current/preferences/${PREF}`;
const STATUS = 'Invalid parameter value detected';
const STATUS_DEBUG = `${STATUS} (Invalid value for preference '${PREF}': '')`;
const BANK = `${BASE}/question/edit.php?courseid=3`;
const STRUCTURE = `${BASE}/mod/quiz/edit.php?cmid=29`;
const MARKER = 'SYNTHETICMARKER0123456789';

/**
 * A page that records the collector's listeners and lets a test emit browser events.
 *
 * @returns {Object} page (for watchForTrouble), emit(type, payload), go(url).
 */
function fakePage() {
  const handlers = {};
  let current = BANK;
  return {
    page: {
      on: (type, fn) => {
        (handlers[type] = handlers[type] || []).push(fn);
      },
      url: () => current,
    },
    emit: (type, payload) => (handlers[type] || []).forEach((fn) => fn(payload)),
    go: (url) => {
      current = url;
    },
  };
}

/**
 * A response as Playwright hands it to the 'response' listener.
 *
 * @param {Object} o url, status, statusText, method, body (request post data), text (response).
 * @returns {Object} The response.
 */
function response(o) {
  return {
    url: () => o.url,
    status: () => o.status,
    statusText: () => o.statusText,
    request: () => ({ method: () => o.method || 'POST', postData: () => o.body, url: () => o.url }),
    text: () => Promise.resolve(o.text || ''),
    json: () => Promise.resolve(o.json || {}),
  };
}

/**
 * Core's rejection as the trace shows it.
 *
 * @param {Object} extra Fields to change.
 * @returns {Object} The response.
 */
function rejection(extra = {}) {
  return response(Object.assign({ url: ENDPOINT, status: 400, statusText: STATUS_DEBUG, body: '{"value":""}' }, extra));
}

/**
 * Collect one page's events.
 *
 * @param {Function} drive Gets emit and go.
 * @returns {Object} The collector.
 */
function collect(drive) {
  const p = fakePage();
  const collected = diag.watchForTrouble(p.page, BASE);
  drive(p.emit, p.go);
  return collected;
}

// The forms in which the browser reports the rejection: split at ": " (trace, debugging on), and
// the message alone (CI, debugging off: the status text has no debug part).
const LOCAL = { name: `${STATUS} (Invalid value for preference '${PREF}'`, message: "'')", stack: '' };
const CI = { name: 'Error', message: STATUS, stack: '' };

describe('the E2E trouble report: core\'s rejection, and only it', () => {
  test('the documented rejection is excluded, named, and annotated after classification', () => {
    const c = collect((emit, go) => {
      emit('response', rejection());
      emit('pageerror', LOCAL);
      go(STRUCTURE);
      emit('response', rejection({ statusText: STATUS }));
      emit('pageerror', CI);
    });
    expect(diag.coreExclusions(c)).toHaveLength(0);
    expect(diag.describeTrouble(c)).toBe('');
    const lines = diag.coreExclusions(c);
    expect(lines).toHaveLength(2);
    expect(lines[0]).toContain('400 POST');
    expect(lines[0]).toContain(PREF);
  });

  test.each([
    ['a 500 on that endpoint', { status: 500, statusText: 'Internal Server Error' }, { name: 'Error', message: 'Internal Server Error' }],
    ['a 400 for another value', { body: '{"value":"1"}', statusText: STATUS }, CI],
    ['a 400 for another method', { method: 'GET', body: null, statusText: STATUS }, CI],
    ['a 400 with another text', { statusText: 'Invalid parameter value detected (something else)' },
      { name: 'Error', message: 'Invalid parameter value detected (something else)' }],
    ['a 400 with a query string', { url: `${ENDPOINT}?x=1`, statusText: STATUS }, CI],
  ])('%s stays red', (name, change, error) => {
    const c = collect((emit) => {
      emit('response', rejection(change));
      emit('pageerror', Object.assign({ stack: '' }, error));
    });
    const report = diag.describeTrouble(c);
    expect(report).toContain('HTTP 4xx/5xx responses');
    expect(report).toContain('Uncaught JavaScript errors');
    expect(diag.coreExclusions(c)).toHaveLength(0);
  });

  test('a message that only begins like the status text is not the rejection', () => {
    // The debug status text was seen; the error only shares its beginning.
    const c = collect((emit) => {
      emit('response', rejection());
      emit('pageerror', CI);
    });
    expect(diag.describeTrouble(c)).toContain('Uncaught JavaScript errors');
    expect(diag.coreExclusions(c)).toHaveLength(0);
  });

  test('one rejection excuses one error, not two', () => {
    const c = collect((emit) => {
      emit('response', rejection({ statusText: STATUS }));
      emit('pageerror', CI);
      emit('pageerror', CI);
    });
    expect(diag.describeTrouble(c)).toContain('Uncaught JavaScript errors');
    expect(diag.coreExclusions(c)).toHaveLength(1);
  });

  test('an error with a stack, on another page or after a rejection on another page counts', () => {
    const c = collect((emit, go) => {
      emit('response', rejection({ statusText: STATUS }));
      emit('pageerror', Object.assign({}, CI, { stack: 'Error\n at x.js:1' }));
      go(`${BASE}/mod/quiz/view.php?id=1`);
      emit('pageerror', CI);
      go(STRUCTURE);
      emit('pageerror', CI);
    });
    const report = diag.describeTrouble(c);
    expect(report.match(/ on /g)).toHaveLength(3);
    expect(diag.coreExclusions(c)).toHaveLength(0);
  });
});

describe('the E2E trouble report: nothing secret in a public place', () => {
  let summary;
  beforeEach(() => {
    summary = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'smg-summary-')), 'summary.md');
    process.env.GITHUB_STEP_SUMMARY = summary;
  });
  afterEach(() => {
    delete process.env.GITHUB_STEP_SUMMARY;
  });

  test('a failed request with a session key reaches the step summary without it', () => {
    // The auditor's case: a synthetic 500 whose URL carries a fake sesskey, through describeTrouble
    // into writeStepSummary - the GitHub step summary must not show the marker.
    const c = collect((emit) => {
      emit('response', response({ url: `${BASE}/lib/ajax/service.php?sesskey=${MARKER}&info=x`, status: 500,
        statusText: 'Internal Server Error', method: 'POST', body: `[{"args":{"sesskey":"${MARKER}"}}]` }));
      emit('requestfailed', { url: () => `${BASE}/mod/quiz/attempt.php?attempt=7&sesskey=${MARKER}`,
        failure: () => ({ errorText: 'net::ERR_ABORTED' }) });
      emit('pageerror', { name: 'Error', message: `boom at ${BASE}/x.php?sesskey=${MARKER}`, stack: '' });
    });
    const report = diag.describeTrouble(c);
    expect(report).toContain('HTTP 4xx/5xx responses');
    expect(report).not.toContain(MARKER);
    diag.writeStepSummary(['The site was prepared'], 'The game was played', `Error: ${report}\nMoodleSession=${MARKER}`, 'RPG');
    const written = fs.readFileSync(summary, 'utf8');
    expect(written).toContain('The game was played');
    expect(written).not.toContain(MARKER);
  });

  test('a credential in a form the redactor does not know withholds the summary detail', () => {
    diag.writeStepSummary([], 'The game was played', `Authorisation header was Bearer ${MARKER}XYZ`, 'RPG');
    const written = fs.readFileSync(summary, 'utf8');
    expect(written).not.toContain(MARKER);
    expect(written).toContain('zurückgehalten');
  });

  test('a web service error names the call without its session key', () => {
    const c = collect((emit) => {
      const r = response({ url: `${BASE}/lib/ajax/service.php?sesskey=${MARKER}&info=local_x`, status: 200, statusText: 'OK',
        body: `[{"methodname":"local_x","args":{"sesskey":"${MARKER}","slot":1}}]`,
        json: [{ error: true, exception: { errorcode: 'invalidparameter', message: 'Invalid parameter value detected' } }] });
      emit('response', r);
      emit('pageerror', { name: 'TypeError', message: 'game is undefined', stack: 'TypeError\n at game.js:1' });
    });
    return Promise.resolve().then(() => null).then(() => {
      const report = diag.describeTrouble(c);
      expect(report).toContain('local_x');
      expect(report).not.toContain(MARKER);
    });
  });
});
