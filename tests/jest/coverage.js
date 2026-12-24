/* eslint-env node */
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * JavaScript coverage of every AMD source this plugin ships (issue #32).
 *
 *   npm run coverage                 run Jest with instrumented sources, then this report
 *   node coverage.js FILE.json       only the report, from a coverage-final.json and its stamp
 *   node coverage.js --stamp [FILE]  right after a run: note which sources were measured (FILE.source.json)
 *
 * The source directories decide what has to be in the report. A source no test loads is counted with
 * 0 of its statements, branches, functions and lines, and named. An empty report, one that knows files
 * the plugin does not have, or one made from another version of a source is refused (exit 2): the stamp's
 * checksums of the report and of every source, the three maps of what is counted and the counters
 * themselves have to fit. There is no threshold for JavaScript: that is the owner's decision.
 *
 * @module     local_stackmathgame/tests/coverage
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const { createCoverageMap } = require('istanbul-lib-coverage');
const { createInstrumenter } = require('istanbul-lib-instrument');

const root = process.env.SMG_COVERAGE_ROOT || path.resolve(__dirname, '..', '..');
const refuse = (message) => {
  process.stderr.write(`NICHT BEWERTBAR: ${message}\n`);
  process.exit(2);
};

const dirs = ['amd/src'].concat(fs.readdirSync(path.join(root, 'mode')).map((mode) => `mode/${mode}/amd/src`));
const expected = dirs.filter((dir) => fs.existsSync(path.join(root, dir)))
  .flatMap((dir) => fs.readdirSync(path.join(root, dir)).filter((f) => f.endsWith('.js')).map((f) => `${dir}/${f}`));

const sha = (file) => crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex');
const hashes = () => Object.fromEntries(expected.map((rel) => [rel, sha(path.join(root, rel))]));
const args = process.argv.slice(2).filter((arg) => arg !== '--stamp');
const reportFile = args[0] || path.join(__dirname, 'coverage', 'coverage-final.json');
if (process.argv.includes('--stamp')) {
  if (!fs.existsSync(reportFile)) {
    refuse('Kein Stempel: der Report fehlt.');
  }
  const written = fs.statSync(reportFile).mtimeMs;
  const later = expected.filter((rel) => fs.statSync(path.join(root, rel)).mtimeMs > written);
  if (later.length) {
    refuse(`Kein Stempel: nach dem Lauf geaendert: ${later.join(', ')}`);
  }
  fs.writeFileSync(`${reportFile}.source.json`, `${JSON.stringify({
    report: sha(reportFile),
    commit: process.env.GITHUB_SHA || '',
    run: process.env.GITHUB_RUN_ID || 'local',
    files: hashes(),
  }, null, 2)}\n`);
  process.exit(0);
}
let raw = null;
try {
  raw = JSON.parse(fs.readFileSync(reportFile, 'utf8'));
} catch (e) {
  refuse(`Report nicht lesbar: ${reportFile}`);
}
let stamp = null;
try {
  stamp = JSON.parse(fs.readFileSync(`${reportFile}.source.json`, 'utf8'));
} catch (e) {
  refuse('Zu diesem Report fehlt der Stempel der gemessenen Quellen (--stamp).');
}
if (stamp.report !== sha(reportFile)) {
  refuse('Der Stempel gehoert zu einem anderen Report.');
}
if (JSON.stringify(stamp.files) !== JSON.stringify(hashes())) {
  refuse('Gemessen wurde ein anderer Stand der Quellen.');
}
const known = {};
Object.keys(raw).forEach((file) => {
  const rel = expected.find((name) => file.split(path.sep).join('/').endsWith(`/${name}`));
  if (!rel) {
    refuse(`Datei gehoert nicht zu den ausgelieferten Quellen: ${file}`);
  }
  if (known[rel]) {
    refuse(`Doppelt im Report: ${rel}`);
  }
  known[rel] = raw[file];
});
if (!Object.keys(known).length) {
  refuse('Der Report enthaelt keine Quelle dieses Plugins.');
}

// The counters of one file belong to its maps: the same keys, whole numbers from 0.
const count = (n) => Number.isInteger(n) && n >= 0;
const sameKeys = (a, b) => JSON.stringify(Object.keys(a || {})) === JSON.stringify(Object.keys(b || {}));
const fits = (data, empty) => ['statementMap', 'fnMap', 'branchMap']
  .every((name) => JSON.stringify(data[name]) === JSON.stringify(empty[name]))
  && sameKeys(data.s, empty.s) && sameKeys(data.f, empty.f) && sameKeys(data.b, empty.b)
  && Object.values(data.s).every(count) && Object.values(data.f).every(count)
  && Object.entries(data.b).every(([id, hits]) => Array.isArray(hits) && hits.length === empty.b[id].length && hits.every(count));

const map = createCoverageMap({});
const missing = [];
const rows = expected.map((rel) => {
  const file = path.join(root, rel);
  const instrumenter = createInstrumenter({ esModules: false });
  instrumenter.instrumentSync(fs.readFileSync(file, 'utf8'), file);
  const empty = instrumenter.lastFileCoverage();
  if (!known[rel]) {
    missing.push(rel);
  } else if (!fits(known[rel], empty)) {
    refuse(`Der Report passt nicht zu ${rel}`);
  }
  const data = Object.assign({}, known[rel] || empty, { path: file });
  map.addFileCoverage(data);
  return [rel, map.fileCoverageFor(file).toSummary()];
});

if (!map.getCoverageSummary().statements.covered) {
  refuse('Der Report enthaelt keine einzige Messung.');
}

const cell = (metric) => `${metric.pct.toFixed(2).padStart(6)}% (${metric.covered}/${metric.total})`.padEnd(20);
const line = (name, summary) => `${name.padEnd(36)} ${['statements', 'branches', 'functions', 'lines']
  .map((metric) => cell(summary[metric])).join(' ')}\n`;
process.stdout.write(`${'Quelle'.padEnd(36)} ${['Statements', 'Branches', 'Funktionen', 'Zeilen'].map((h) => h.padEnd(20)).join(' ')}\n`);
rows.forEach(([rel, summary]) => process.stdout.write(line(rel, summary)));
process.stdout.write(line(`gesamt (${expected.length} Quellen)`, map.getCoverageSummary()));
if (missing.length) {
  process.stdout.write(`Von keinem Jest-Test geladen (mit 0 gezaehlt): ${missing.join(', ')}\n`);
}
