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

/*
 * Concurrency (write) gate: many simultaneous submissions of the SAME answer to the SAME
 * slot compete to be rewarded.
 *
 * This is the complement to the PHPUnit tests for issue #5 ("wiederholtes Absenden derselben
 * bereits geloesten Frage erzeugt kein Reward-Farming"). Those can prove that a second,
 * sequential submission grants nothing, but they cannot prove mutual exclusion: a single PHP
 * process reads and writes the profile inside one database session, so the read-modify-write
 * on local_stackmathgame_profile always sees its own earlier write. Only genuinely parallel
 * requests - separate sessions - can interleave between the "already solved?" check and the
 * XP increment, which is exactly what this scenario produces.
 *
 * The gate is the plugin's own behaviour, not just latency: one solved slot must increase XP
 * exactly once, no matter how many requests arrive together. Over-granting shows up as a
 * final XP total above the slot's configured reward.
 *
 * Prerequisites: a seeded course and token from tests/load/seed_large.php, and a slot whose
 * configjson carries a non-zero rewards.xp (the load seed leaves the schema default of 0, so
 * set one first - see tests/load/README.md).
 *
 * Environment: BASE_URL, TOKEN, VERIFYTOKEN, QUIZID, ATTEMPTID, SLOT, ANSWERS, EXPECTED_XP,
 * optional VUS and NODES (all printed by tests/load/seed_capacity.php).
 *
 * The run fails (exit code != 0) unless all of these hold: the fixture is fresh (no scene of the
 * race answered yet), XP grew by exactly EXPECTED_XP per scene, and the quiz's own question
 * states show every scene graded right - read through mod_quiz_get_attempt_data with a separate
 * token, so the evidence does not come from the plugin under test.
 *
 * Run: k6 run -e BASE_URL=... -e TOKEN=... -e ATTEMPTID=... tests/load/stackmathgame-capacity-race.js
 */

import http from 'k6/http';
import { check } from 'k6';
import { Counter } from 'k6/metrics';
import exec from 'k6/execution';

// The decision itself lives in race_oracle.js so that it can be tested without k6
// (tests/jest/race_oracle.test.js).
const { verdict, readable, gradedVerdict, unanswered } = require('./race_oracle.js');

const BASE_URL = __ENV.BASE_URL;
const TOKEN = __ENV.TOKEN;
const VERIFYTOKEN = __ENV.VERIFYTOKEN;
const QUIZID = __ENV.QUIZID;
const ATTEMPTID = __ENV.ATTEMPTID;
const SLOT = Number(__ENV.SLOT || 1);
// Every part of the question, input name => value: a race on one part of a four-part question
// only ever earns partial credit (the scene is solved by the whole mark). The default answers the
// fixture of seed_capacity.php completely.
const ANSWERS = (() => {
  try {
    return JSON.parse(__ENV.ANSWERS || '{"ans1":"x^3","ans2":"x^4","ans3":"0","ans4":"true"}');
  } catch (e) {
    return null;
  }
})();
const EXPECTED_XP = Number(__ENV.EXPECTED_XP);
const VUS = Number(__ENV.VUS || 30);
// NODES > 1: the requests are spread over that many different scenes of the same profile, and
// every scene must pay exactly once (issue #22: parallel writes to different scenes must not
// drop each other's progress or rewards).
const NODES = Number(__ENV.NODES || 1);
const FIELDPREFIX = __ENV.FIELDPREFIX || '';

// The field names of this attempt, from seed_capacity.php (FIELDPREFIX is the usage's "q<id>:").
// Rebuilding them without it would mean guessing the question usage id, and a wrong name is
// accepted silently: the request succeeds and nothing is graded - which the question-engine
// oracle in teardown() now catches.
const SUBMITFIELD = __ENV.SUBMITFIELD;
const SEQFIELD = __ENV.SEQFIELD;
// Fault injection for the negative check of the oracle only (issue #19): "teardown-profile" makes
// the final profile read fail after a successful setup and race. The run must then fail; a pass
// would mean an unreadable end state is taken for a result.
const FAULT = __ENV.FAULT || '';

const WS = `${BASE_URL}/webservice/rest/server.php`;

// Counted separately from the HTTP status: a refusal is a legitimate 200 carrying an exception,
// so the status code alone cannot tell a win from a loss in this race.
const accepted = new Counter('stackmathgame_accepted');
const refused = new Counter('stackmathgame_refused');

export const options = {
  scenarios: {
    // All virtual users start at once and fire a single write each: the sharpest possible race.
    stampede: {
      executor: 'shared-iterations',
      vus: VUS,
      iterations: VUS,
      maxDuration: '60s',
    },
  },
  thresholds: {
    // Losing the race must be a clean refusal, not a 500.
    http_req_failed: ['rate<0.01'],
    // Every request must be answered one way or the other; a silent drop would let an
    // over-grant slip past the teardown check below.
    'checks{kind:answered}': ['rate>0.99'],
  },
};

/**
 * Call a local_stackmathgame web service function.
 *
 * @param {string} fn The function name without the plugin prefix.
 * @param {Object} params Additional POST parameters.
 * @param {string} [token] Another token than the player's (fault injection only).
 * @returns {Object} The k6 response object.
 */
function ws(fn, params, token) {
  const body = Object.assign(
    {
      wstoken: token || TOKEN,
      wsfunction: `local_stackmathgame_${fn}`,
      moodlewsrestformat: 'json',
    },
    params
  );
  return http.post(WS, body, { tags: { endpoint: fn } });
}

/**
 * Read the current XP of the seeded player.
 *
 * @param {string} [token] Another token (fault injection only).
 * @returns {number} The XP value, or NaN when it cannot be read.
 */
function readXp(token) {
  const response = ws('get_profile_state', { quizid: QUIZID }, token);
  try {
    return readable(JSON.parse(response.body).profile.xp);
  } catch (e) {
    return NaN;
  }
}

/**
 * The slots the race answers.
 *
 * @returns {number[]} Slot numbers.
 */
function raceSlots() {
  return NODES > 1 ? Array.from({ length: NODES }, (_, i) => i + 1) : [SLOT];
}

/**
 * Read the question engine's state of every slot of the attempt, through Moodle's own quiz API.
 *
 * @returns {Object<number, Object>|null} State, mark and maximum by slot, or null when unreadable.
 */
function questionStates() {
  const states = {};
  for (let page = 0; page < 1000; page++) {
    const response = http.post(WS, {
      wstoken: VERIFYTOKEN,
      wsfunction: 'mod_quiz_get_attempt_data',
      moodlewsrestformat: 'json',
      attemptid: ATTEMPTID,
      page: page,
    }, { tags: { endpoint: 'verify' } });
    let body = null;
    try {
      body = JSON.parse(response.body);
    } catch (e) {
      return null;
    }
    if (!body || body.exception) {
      return page === 0 ? null : states;
    }
    (body.questions || []).forEach((q) => {
      // Reported during the attempt because seed_capacity.php shows correctness and marks then.
      states[q.slot] = { state: q.state || q.stateclass, mark: q.mark, maxmark: q.maxmark };
    });
    if (!body.questions || body.questions.length === 0 || body.nextpage === -1) {
      return states;
    }
  }
  return states;
}

/**
 * Fail fast on a broken environment and record the XP the race starts from.
 *
 * @returns {Object} The baseline XP, handed to the default function and teardown.
 */
export function setup() {
  if (!BASE_URL || !TOKEN || !VERIFYTOKEN || !QUIZID || !ATTEMPTID || !FIELDPREFIX || !SUBMITFIELD) {
    throw new Error(
      'BASE_URL, TOKEN, VERIFYTOKEN, QUIZID, ATTEMPTID und die Feldnamen muessen gesetzt sein ' +
        '(siehe tests/load/seed_capacity.php).'
    );
  }
  // The oracle must be able to fail (issue #19): every number it works with is checked here,
  // so a missing or mistyped value stops the run instead of turning into 0 or NaN.
  const whole = { EXPECTED_XP: EXPECTED_XP, VUS: VUS, NODES: NODES, SLOT: SLOT,
    QUIZID: Number(QUIZID), ATTEMPTID: Number(ATTEMPTID) };
  Object.keys(whole).forEach((name) => {
    if (!Number.isInteger(whole[name]) || whole[name] <= 0) {
      throw new Error(`${name} muss eine positive ganze Zahl sein (gesetzt: ${__ENV[name]}).`);
    }
  });
  if (!ANSWERS || typeof ANSWERS !== 'object' || Array.isArray(ANSWERS) || Object.keys(ANSWERS).length === 0) {
    throw new Error(`ANSWERS muss ein JSON-Objekt Eingabename -> Wert sein (gesetzt: ${__ENV.ANSWERS}).`);
  }
  if (VUS < NODES) {
    throw new Error(`VUS (${VUS}) muss mindestens NODES (${NODES}) sein: jede Szene braucht einen Submit.`);
  }
  const baseline = readXp();
  if (Number.isNaN(baseline)) {
    throw new Error('Profilstand nicht lesbar - Token oder Quiz pruefen.');
  }
  // A fresh fixture: no scene of the race may be answered already, or a race that granted
  // nothing could "pass" on an earlier grant.
  const states = questionStates();
  if (!states) {
    throw new Error('Fragezustaende nicht lesbar - VERIFYTOKEN pruefen.');
  }
  raceSlots().forEach((slot) => {
    if (!(slot in states)) {
      throw new Error(`Slot ${slot} gehoert nicht zum Versuch.`);
    }
    if (!unanswered(states[slot].state)) {
      throw new Error(`Fixture nicht frisch: Slot ${slot} ist bereits "${states[slot].state}".`);
    }
  });
  return { baseline: baseline };
}

export default function () {
  const slot = NODES > 1 ? 1 + (exec.scenario.iterationInTest % NODES) : SLOT;
  const field = (suffix, single) => (NODES > 1 ? `${FIELDPREFIX}${slot}_${suffix}` : single);
  const named = (suffix) => (NODES > 1 ? `${FIELDPREFIX}${slot}_${suffix}` : `${FIELDPREFIX}${SLOT}_${suffix}`);
  const body = { attemptid: ATTEMPTID, slot: slot };
  let i = 0;
  Object.keys(ANSWERS).forEach((input) => {
    body[`answers[${i}][name]`] = named(input);
    body[`answers[${i++}][value]`] = String(ANSWERS[input]);
    // STACK grades an input only once it has been confirmed, so its validation field goes too
    // (inputs without validation ignore it).
    body[`answers[${i}][name]`] = named(`${input}_val`);
    body[`answers[${i++}][value]`] = String(ANSWERS[input]);
  });
  body[`answers[${i}][name]`] = field('-submit', SUBMITFIELD);
  body[`answers[${i++}][value]`] = '1';
  body[`answers[${i}][name]`] = field(':sequencecheck', SEQFIELD);
  body[`answers[${i++}][value]`] = '1';
  const response = ws('submit_answer', body);

  check(response, { 'Submit wurde beantwortet': (r) => r.status === 200 }, { kind: 'answered' });

  let payload = null;
  try {
    payload = JSON.parse(response.body);
  } catch (e) {
    payload = null;
  }
  if (payload && !payload.exception) {
    accepted.add(1);
  } else {
    refused.add(1);
  }
}

/**
 * The decisive gate. Counting "accepted" responses is not enough: every parallel submission of
 * an already-solved question is a legitimate 200, so the invariant lives in the profile, not
 * in the response codes. XP may grow by the reward of one solve - never by a multiple of it.
 *
 * @param {Object} data The baseline recorded in setup().
 * @returns {void}
 */
export function teardown(data) {
  const finalxp = readXp(FAULT === 'teardown-profile' ? 'fault-injected-invalid-token' : undefined);
  const gained = finalxp - data.baseline;
  console.log(`XP vorher: ${data.baseline}, nachher: ${finalxp}, Zuwachs: ${gained}`);
  // Exactly one grant (issue #19): more is farming; nothing means the race never solved the
  // scene - a wrong answer field, a broken seed or a refused submit would otherwise "pass"; an
  // unreadable profile proves nothing.
  const result = verdict(data.baseline, finalxp, EXPECTED_XP * NODES);
  if (result !== 'ok') {
    throw new Error(`Race-Orakel: ${result} (Zuwachs ${gained} XP, erwartet genau ${EXPECTED_XP * NODES}, `
      + `${VUS} Submits auf ${NODES} Szene(n)).`);
  }
  // And the question engine must say the same: every scene graded right. XP alone could come
  // from somewhere else; the attempt's question states cannot.
  const states = questionStates();
  const graded = gradedVerdict(states, raceSlots());
  console.log(`Fragezustaende: ${JSON.stringify(states)}`);
  if (graded !== 'ok') {
    throw new Error(`Race-Orakel (Question Engine): ${graded}.`);
  }
}
