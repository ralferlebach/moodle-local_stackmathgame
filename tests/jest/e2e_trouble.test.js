/**
 * The E2E trouble report: Moodle core's unhandled preference rejection is told apart from faults
 * (issue #20, re-audit 21.12.2026). Values as seen in the trace of the failing run and in CI.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const diag = require('../playwright/e2e/support/artifact-summary.js');

const PREF = 'qbank_managecategories_includesubcategories_filter_default';
const STATUS = `Invalid parameter value detected (Invalid value for preference '${PREF}': '')`;
const BANK = 'http://127.0.0.1:8000/question/edit.php?courseid=3';
const STRUCTURE = 'http://127.0.0.1:8000/mod/quiz/edit.php?cmid=29';

/**
 * A collector as watchForTrouble() fills it.
 *
 * @param {Array} rejections Failed preference requests.
 * @param {Array} uncaught Uncaught errors.
 * @returns {Object} The collector.
 */
function collector(rejections, uncaught) {
  return {
    consoleErrors: [], pageErrors: [], failedRequests: [], badResponses: [], serviceErrors: [],
    corePreferenceRejections: rejections, coreExcluded: [], uncaught,
  };
}

describe('the E2E trouble report', () => {
  test('core\'s rejected preference request is excluded and named, in both forms the browser reports it', () => {
    const c = collector(
      [{ url: BANK, status: 400, statusText: STATUS }, { url: STRUCTURE, status: 400, statusText: STATUS }],
      [
        // Locally (trace): split at ": " into name and message.
        { name: `Invalid parameter value detected (Invalid value for preference '${PREF}'`, message: "'')", stack: '', url: BANK },
        // CI: the message only.
        { name: 'Error', message: 'Invalid parameter value detected', stack: '', url: STRUCTURE },
      ]
    );
    expect(diag.describeTrouble(c)).toBe('');
    expect(c.coreExcluded).toHaveLength(2);
    expect(c.coreExcluded[0]).toContain('400');
    expect(c.coreExcluded[0]).toContain(PREF);
  });

  test('without that failed request on the same page the error counts', () => {
    const c = collector(
      [{ url: BANK, status: 400, statusText: STATUS }],
      [{ name: 'Error', message: 'Invalid parameter value detected', stack: '', url: STRUCTURE }]
    );
    expect(diag.describeTrouble(c)).toContain('Uncaught JavaScript errors');
    expect(c.coreExcluded).toHaveLength(0);
  });

  test('an error with a stack, another message or on another page counts', () => {
    const c = collector(
      [{ url: BANK, status: 400, statusText: STATUS }, { url: 'http://127.0.0.1:8000/mod/quiz/view.php?id=1', status: 400,
        statusText: STATUS }],
      [
        { name: 'Error', message: 'Invalid parameter value detected', stack: 'Error\n at x.js:1', url: BANK },
        { name: 'TypeError', message: 'game is undefined', stack: '', url: BANK },
        { name: 'Error', message: 'Invalid parameter value detected', stack: '', url: 'http://127.0.0.1:8000/mod/quiz/view.php?id=1' },
      ]
    );
    const report = diag.describeTrouble(c);
    expect(report.match(/ on http/g)).toHaveLength(3);
    expect(c.coreExcluded).toHaveLength(0);
  });
});
