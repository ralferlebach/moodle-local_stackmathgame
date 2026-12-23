/**
 * Diagnostic text made safe for a public place (issue #18, re-audit 22.12.2026).
 *
 * The GitHub step summary, test annotations, failure messages and the job log are public. What a
 * test writes there itself goes through the same redactor as the artefacts (.github/
 * redact_artifacts.py, --text): one rule set for both, nothing ported. Fail closed - when the
 * redactor cannot run or finds anything left after redacting, the text is withheld and only a
 * marker is shown.
 *
 * @module     local_stackmathgame/e2e/redact
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const path = require('path');
const { spawnSync } = require('child_process');

const REDACTOR = path.resolve(__dirname, '../../../../.github/redact_artifacts.py');
const WITHHELD = '[Diagnose zurückgehalten: die Ausgabe konnte nicht sicher redigiert werden]';

// Query parameters whose values say where a failure happened and nothing about a session.
const PLAIN_PARAMS = new Set(['attempt', 'cmid', 'courseid', 'id', 'page', 'slot', 'cat', 'info', 'lastchanged']);

/**
 * A URL reduced to what a report needs: the path on the site and only the plain parameters'
 * values; every other parameter keeps its name, not its value.
 *
 * @param {string} url The URL.
 * @param {string} [baseurl] The site's origin, removed when given.
 * @returns {string} The reduced URL.
 */
function safeUrl(url, baseurl = '') {
  let parsed;
  try {
    parsed = new URL(url);
  } catch (e) {
    return '(unreadable URL)';
  }
  const params = [];
  parsed.searchParams.forEach((value, name) => {
    params.push(PLAIN_PARAMS.has(name) && /^[\w./%-]{0,80}$/.test(value) ? `${name}=${value}` : `${name}=…`);
  });
  const origin = baseurl && url.startsWith(baseurl) ? '' : parsed.origin;
  return `${origin}${parsed.pathname}${params.length ? '?' + params.join('&') : ''}`;
}

/**
 * The text as it may be shown publicly, or the withheld marker.
 *
 * @param {string} text Diagnostic text.
 * @returns {string} The redacted text, or the marker when it cannot be made safe.
 */
function publicText(text) {
  if (!text) {
    return '';
  }
  const run = spawnSync('python3', ['-I', REDACTOR, '--text', '--secret-env', 'GITHUB_TOKEN'], {
    input: String(text),
    encoding: 'utf8',
    timeout: 20000,
  });
  return run.status === 0 && !run.error ? run.stdout : WITHHELD;
}

module.exports = { publicText, safeUrl, WITHHELD };
