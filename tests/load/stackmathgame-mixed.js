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

/* eslint-env es2020 */

/**
 * The one combined load measurement: a class playing at the same time (issues #27/#32, audit Q17/S21).
 *
 * Every virtual user is one player with an attempt of their own and a long campaign behind them
 * (seed_mixed.php). Per scene: the four requests of a page start, some thinking, a wrong answer, the
 * refreshed question, a right answer, the refreshed question. So 8 of 10 requests read and 2 write and
 * mark through STACK. Reported per kind: median, p95, p99, and the share of answers that failed - an
 * exception inside an HTTP 200 counts as failed.
 *
 *   php tests/load/seed_mixed.php > /tmp/mixed.json      (umask 077: it holds tokens)
 *   k6 run -e SEED=/tmp/mixed.json -e SCENES=4 -e THINK=5 tests/load/stackmathgame-mixed.js
 *
 * The figures describe the machine they were taken on; the thresholds are those of docs/QUALITY.md.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import http from 'k6/http';
import { check, sleep } from 'k6';
import { Rate, Trend } from 'k6/metrics';

const seed = JSON.parse(open(__ENV.SEED));
const SCENES = Number(__ENV.SCENES || 4);
const THINK = Number(__ENV.THINK || 5);
const failed = new Rate('smg_failed');
const kinds = { start: new Trend('smg_page_start', true), read: new Trend('smg_read', true), write: new Trend('smg_answer', true) };

export const options = {
  scenarios: { players: { executor: 'per-vu-iterations', vus: seed.players.length, iterations: 1, maxDuration: '30m' } },
  summaryTrendStats: ['count', 'med', 'p(95)', 'p(99)', 'max'],
  thresholds: { smg_failed: ['rate<0.01'], smg_read: ['p(95)<2000'], smg_answer: ['p(95)<8000'] },
};

/**
 * One web service request, as form fields.
 *
 * @param {Object} player The player.
 * @param {string} fn The function without the prefix.
 * @param {Object} params Its parameters.
 * @returns {Object} A k6 request description.
 */
function request(player, fn, params) {
  return {
    method: 'POST',
    url: `${seed.base}/webservice/rest/server.php`,
    body: Object.assign({ wstoken: player.token, wsfunction: `local_stackmathgame_${fn}`, moodlewsrestformat: 'json' }, params),
    params: { tags: { endpoint: fn } },
  };
}

/**
 * Take a response: time it, and count an exception as a failure.
 *
 * @param {Object} response The k6 response.
 * @param {Object} trend Where its time belongs.
 * @returns {Object} The decoded body, {} when unusable.
 */
function take(response, trend) {
  let body = {};
  try {
    body = JSON.parse(response.body) || {};
  } catch (e) {
    body = { exception: 'unreadable' };
  }
  trend.add(response.timings.duration);
  failed.add(response.status !== 200 || !!body.exception);
  return body;
}

export default function() {
  const player = seed.players[__VU - 1];
  sleep(Math.random() * THINK);
  for (let slot = 1; slot <= SCENES; slot++) {
    const quiz = { quizid: seed.quizid };
    const began = Date.now();
    http.batch([
      request(player, 'get_quiz_config', quiz),
      request(player, 'get_profile_state', quiz),
      request(player, 'get_narrative', Object.assign({ scene: 'world_enter' }, quiz)),
      request(player, 'prefetch_next_node', Object.assign({ currentslot: slot, attemptid: player.attemptid }, quiz)),
    ]).forEach((response) => take(response, kinds.read));
    kinds.start.add(Date.now() - began);

    const p = `${player.prefix}${slot}_`;
    const refresh = () => {
      const req = request(player, 'get_question_fragment', { attemptid: player.attemptid, slot: slot });
      return take(http.request('POST', req.url, req.body, req.params), kinds.read).sequencecheck;
    };
    let seq = refresh();
    for (const [answer, right] of [['x^2', false], ['x^3', true]]) {
      sleep(THINK * (0.5 + Math.random()));
      const values = { ans1: answer, ans2: 'x^4', ans3: '0', ans4: 'true' };
      const fields = { [`${p}:sequencecheck`]: seq, [`${p}-submit`]: '1' };
      Object.keys(values).forEach((name) => {
        fields[p + name] = values[name];
        fields[`${p}${name}_val`] = values[name];
      });
      const params = { attemptid: player.attemptid, slot: slot };
      Object.keys(fields).forEach((name, i) => {
        params[`answers[${i}][name]`] = name;
        params[`answers[${i}][value]`] = fields[name];
      });
      const req = request(player, 'submit_answer', params);
      const body = take(http.request('POST', req.url, req.body, req.params), kinds.write);
      check(body, {
        'answer processed': (b) => b.processed === true,
        'only the right answer opens the way': (b) => !!b.cannext === right,
      });
      seq = refresh();
    }
  }
}
