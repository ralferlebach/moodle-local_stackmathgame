/**
 * The runtime cases the re-audit of 15.12.2026 still lists as open (issues #16, #15, #5, #20).
 *
 *  - #16 AK06: closing the tab. A saved scene closes without a question; an unsaved edit raises
 *    the browser's own leave question, which keeps the tab when declined. Reopened, the same attempt
 *    continues with the saved answer, and the question engine holds exactly that.
 *  - #15 DoD: the question's DOM before the check, after it and after a reload, as a small JSON
 *    record: one editor per input, the toolbar, the active slot, the frame state.
 *  - #5 L05a: one answer correlated end to end - the visible input before and after the editor's
 *    flush, the request the game sent (attempt, slot, field names; no session key), the question
 *    engine's steps, state and marks, the feedback, fragment or full page, the way on, Moodle's own
 *    summary before finishing and the result after it.
 *  - #5 L05b: each request after a recorded answer fails on its own - narrative, prefetch, profile,
 *    question fragment, and fragment plus full page. The answer stays recorded once, the way on and
 *    the editor come back, nothing is paid twice, and only a lost refresh is reported as an error.
 *  - #20 AK01/02/04/05/16: slow optional requests hold back neither the stage nor the editor, late scripts
 *    keep the frame, a missing engine gives way at once - never a native flash; and in every mode
 *    a real level boundary - the quest solved through the interface - shows the question, the
 *    editor, the feedback, the HUD where the mode has one and the mode's own way on, also after a
 *    reload.
 *
 * Signing in and opening the course are system functions; everything else is typed and clicked.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const fs = require('fs');
const path = require('path');
const { test, expect } = require('@playwright/test');
const {
  check, helper, stackField, submitFromSummary, typeAnswer, typeChain, waitForGame, waitForValidation, goToQuestion, helperRunning,
} = require('./support/play');
const system = require('./support/system');
const ui = require('./support/ui');
const games = {
  rpg: require('./support/games/rpg'),
  exitgames: require('./support/games/exitgames'),
  wisewizzard: require('./support/games/wisewizzard'),
};

// Each case seeds its own participant: independent, so one failure does not hide the others.
test.setTimeout(15 * 60 * 1000);

/** Where the small JSON records of this spec go (next to the traces of the run). */
const RECORDS = path.join(__dirname, '..', 'e2e-artifacts', 'records');

/**
 * Keep a small JSON record of a run, as a file and as an attachment.
 *
 * @param {import('@playwright/test').TestInfo} info The test info.
 * @param {string} name The record's name.
 * @param {Object} data The record.
 */
async function record(info, name, data) {
  fs.mkdirSync(RECORDS, { recursive: true });
  const file = path.join(RECORDS, `${name}-${info.project.use.browserName || process.env.SMG_BROWSER || 'chromium'}.json`);
  fs.writeFileSync(file, JSON.stringify(data, null, 2));
  await info.attach(name, { body: JSON.stringify(data, null, 2), contentType: 'application/json' });
}

/**
 * Open the quiz from its course page and start or continue the attempt, as the participant does.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {Object} seed The seed.
 * @param {Function} ready Waits until the mode has taken over (the RPG's by default).
 * @returns {Promise<number>} The attempt id.
 */
async function enter(page, seed, ready = waitForGame) {
  await system.openCourse(page, seed.courseid);
  await ui.openActivity(page, seed.quizname);
  await page.locator('form[action*="startattempt.php"]').first()
    .locator('button[type="submit"], input[type="submit"]').first().click();
  await page.waitForURL(/attempt\.php/, { waitUntil: 'domcontentloaded' });
  await ready(page);
  return Number(new URL(page.url()).searchParams.get('attempt'));
}

/**
 * The question engine's record.
 *
 * @param {Object} seed The seed.
 * @returns {Object} The state.
 */
function stored(seed) {
  return helper('state', seed.username, String(seed.cmid));
}

/**
 * The DOM of the active question, reduced to what #15 asks about.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<Object>} The description.
 */
function describeDom(page) {
  return page.evaluate(() => {
    // The presented question: in the RPG its formulation sits in the stage's panel, in the other
    // modes it stays in the question Moodle rendered.
    const controlled = document.querySelector('.que[data-smg-controlled="1"]');
    const field = 'input[name$="_ans1"], textarea[name$="_ans1"]';
    const active = [document.querySelector('.smg-rpg-panel'), controlled]
      .find((root) => root && root.querySelector(field)) || controlled;
    const inputs = active ? Array.from(active.querySelectorAll(field)) : [];
    return {
      slot: controlled ? Number(controlled.getAttribute('data-smg-slot') || 0) : 0,
      frame: ['smg-game-booting', 'smg-game-pending', 'smg-game-ready', 'smg-game-failed']
        .filter((c) => document.body.classList.contains(c)),
      inputs: inputs.length,
      editorsPerInput: inputs.map((input) => {
        const wrap = input.closest('.stackinputfield, .stackinput, .formulation') || input.parentElement;
        return wrap ? wrap.querySelectorAll('.sme-mq-container').length : 0;
      }),
      toolbars: active ? active.querySelectorAll('.sme-toolbar').length : 0,
      equivRows: active ? active.querySelectorAll('.sme-equiv-row').length : 0,
      fieldValues: inputs.map((input) => input.value),
      status: (document.querySelector('.smg-runtime-status') || {}).getAttribute
        ? document.querySelector('.smg-runtime-status').getAttribute('data-smg-status') : null,
    };
  });
}

/**
 * Record the submit requests the game sends, without the session key.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Array} The requests: methodname and args.
 */
function watchCalls(page) {
  const calls = [];
  page.on('request', (request) => {
    const url = request.url();
    if (url.includes('/lib/ajax/service.php')) {
      let body = [];
      try {
        body = JSON.parse(request.postData() || '[]');
      } catch (e) {
        body = [];
      }
      for (const call of body) {
        calls.push({ methodname: call.methodname, args: call.args });
      }
    } else if (request.resourceType() === 'fetch' && /\/mod\/quiz\/attempt\.php/.test(url)) {
      calls.push({ methodname: 'fullpage', args: {} });
    }
  });
  return calls;
}

test('#16 closing the tab: saved closes quietly, unsaved is protected, the attempt resumes', async ({ page, context }, info) => {
  const editor = helper('editor', 'on').editor === 'on';
  const seed = helper('seed');
  await system.signIn(page, seed.username, seed.password);
  const attempt = await enter(page, seed);
  const dom = { before: null, after: null, reload: null };

  // A saved scene.
  await typeAnswer(page, editor, ['5']);
  await waitForValidation(page, true);
  dom.before = await describeDom(page);
  expect(await check(page)).toBe('status_saved');
  dom.after = await describeDom(page);
  const quiet = [];
  page.on('dialog', async (dialog) => {
    quiet.push(dialog.type());
    await dialog.accept();
  });
  await page.close({ runBeforeUnload: true });
  await expect.poll(() => page.isClosed(), { timeout: 15000 }).toBe(true);
  expect(quiet, 'A saved scene asked before closing').toEqual([]);

  // Reopened: the same attempt, the saved answer, nothing asked.
  const second = await context.newPage();
  expect(await enter(second, seed), 'Not the same attempt').toBe(attempt);
  await goToQuestion(second, 1);
  dom.reload = await describeDom(second);
  await expect(stackField(second)).toHaveValue('5');
  expect(stored(seed).slots[1].vars.ans1).toBe('5');

  // An unsaved edit on the next scene: the browser's own question keeps the tab when declined.
  await goToQuestion(second, 2);
  await typeAnswer(second, editor, editor ? ['x^2', 'ArrowRight', '+1'] : ['x^2+1']);
  const asked = [];
  let decline = true;
  second.on('dialog', async (dialog) => {
    asked.push(dialog.type());
    await (decline ? dialog.dismiss() : dialog.accept());
  });
  await second.close({ runBeforeUnload: true });
  await expect.poll(() => asked.length, { message: 'An unsaved edit closed without a question', timeout: 15000 })
    .toBeGreaterThan(0);
  expect(asked[0]).toBe('beforeunload');
  await second.waitForTimeout(500);
  expect(second.isClosed(), 'Declining the question closed the tab anyway').toBe(false);
  const steps = stored(seed).slots[2].steps.filter((s) => s.data.ans1 !== undefined && s.data['-submit'] !== undefined);
  expect(steps, 'The unsaved edit was graded').toEqual([]);
  decline = false;
  await second.close({ runBeforeUnload: true });
  await expect.poll(() => second.isClosed(), { timeout: 15000 }).toBe(true);

  // Again the same attempt; slot 1 still saved and graded once.
  const third = await context.newPage();
  expect(await enter(third, seed)).toBe(attempt);
  const state = stored(seed);
  expect(state.slots[1].vars.ans1).toBe('5');
  expect(state.slots[1].steps.filter((s) => s.data.ans1 === '5' && s.data['-submit'] !== undefined).length).toBe(1);
  expect(state.profile.nodes['1'].solved).toBe(1);
  await record(info, 'dom-15-before-after-reload', { editor, attempt, dom });
  // One editor per input, before, after and after the reload (#15).
  for (const [when, snapshot] of Object.entries(dom)) {
    expect(snapshot.inputs, `${when}: no input`).toBeGreaterThan(0);
    if (editor) {
      expect(snapshot.editorsPerInput.every((n) => n === 1), `${when}: not exactly one editor per input`).toBe(true);
      expect(snapshot.toolbars, `${when}: no toolbar`).toBeGreaterThan(0);
    }
    expect(snapshot.frame, `${when}: the game is not in charge`).toEqual(['smg-game-ready']);
  }
  await third.close();
});

test('#5 one answer correlated from the visible input to the result after finishing', async ({ page }, info) => {
  const editor = helper('editor', 'on').editor === 'on';
  const seed = helper('seed');
  const calls = watchCalls(page);
  await system.signIn(page, seed.username, seed.password);
  const attempt = await enter(page, seed);
  const trail = { editor, attempt, steps: [] };

  // Slot 3 ("2 cubed"): typed, flushed, checked.
  await goToQuestion(page, 3);
  await typeAnswer(page, editor, ['27']);
  const typed = await describeDom(page);
  await waitForValidation(page, false);
  const flushed = await describeDom(page);
  const before = calls.length;
  const status = await check(page);
  const sent = calls.slice(before).filter((c) => c.methodname === 'local_stackmathgame_submit_answer');
  const afterdom = await describeDom(page);
  const state = stored(seed);
  const slot = state.slots[3];
  trail.steps.push({
    what: 'slot 3 checked',
    visibleTyped: typed.fieldValues,
    visibleFlushed: flushed.fieldValues,
    request: sent.map((c) => ({ attemptid: c.args.attemptid, slot: c.args.slot,
      fields: (c.args.answers || []).map((a) => ({ name: a.name.replace(/^q\d+:/, 'q*:'), value: a.value })) })),
    status,
    refresh: calls.slice(before).map((c) => c.methodname).filter((m) => m === 'local_stackmathgame_get_question_fragment' || m === 'fullpage'),
    engine: { state: slot.state, fraction: slot.fraction, mark: slot.mark, vars: slot.vars,
      graded: slot.steps.filter((s) => s.data['-submit'] !== undefined).length },
    feedback: (await page.locator('.smg-rpg-feedback').first().textContent()).trim(),
    next: await page.locator('a.smg-rpg-next[href]').count(),
    domAfter: afterdom,
  });
  expect(status).toBe('status_saved');
  expect(sent, 'Not exactly one submit').toHaveLength(1);
  expect(sent[0].args.attemptid).toBe(attempt);
  expect(sent[0].args.slot).toBe(3);
  const field = sent[0].args.answers.find((a) => /_ans1$/.test(a.name));
  expect(field.value, 'The request did not carry the visible value').toBe(flushed.fieldValues[0]);
  expect(slot.vars.ans1, 'The engine holds something else than was sent').toBe(field.value);
  expect(slot.fraction).toBeGreaterThan(0.99);
  expect(trail.steps[0].feedback).toContain('Correct');

  // Slot 4 typed but never checked - the state the historic report describes (0,00, "incomplete").
  await goToQuestion(page, 4);
  await typeChain(page, editor, ['1+2*3^3', '1+2*27']);
  const unsent = await describeDom(page);

  // Moodle's own summary, reached through the quiz navigation as a participant does.
  await page.locator('.endtestlink, a[href*="summary.php"]').first().click();
  await page.waitForURL(/summary\.php/);
  const rows = await page.locator('table.quizsummaryofattempt tbody tr').evaluateAll((trs) => trs.map((tr) => ({
    question: (tr.querySelector('td.c0, th') || {}).textContent ? (tr.querySelector('td.c0, th').textContent || '').trim() : '',
    status: (tr.querySelector('td.c1') || {}).textContent ? tr.querySelector('td.c1').textContent.trim() : '',
  })));
  const engine = stored(seed);
  trail.steps.push({
    what: 'summary before finishing',
    slot4Visible: unsent.fieldValues,
    summary: rows,
    engine: Object.fromEntries(Object.entries(engine.slots).map(([n, s]) => [n, { state: s.state, summary: s.summary }])),
  });
  expect(engine.slots[3].state).toBe('complete');
  expect(['todo', 'invalid', 'complete']).toContain(engine.slots[4].state);
  // One row per question (the table may carry a heading row as well).
  expect(rows.filter((r) => r.status !== '').length).toBe(4);

  // Finished from the summary: the result is the engine's.
  await submitFromSummary(page);
  const done = stored(seed);
  trail.steps.push({
    what: 'after finishing',
    attemptstate: done.state,
    slots: Object.fromEntries(Object.entries(done.slots).map(([n, s]) => [n, { state: s.state, mark: s.mark }])),
  });
  expect(done.state).toBe('finished');
  expect(done.slots[3].state).toBe('gradedright');
  expect(done.slots[3].mark).toBeGreaterThan(0);
  // The unchecked slot is graded by the finish, from what Moodle saved - not from the game.
  expect(done.slots[4].state).not.toBe('gradedright');
  await record(info, 'l05a-correlation', trail);
});

for (const fault of [
  { name: 'narrative', match: 'local_stackmathgame_get_narrative' },
  { name: 'prefetch', match: 'local_stackmathgame_prefetch_next_node' },
  { name: 'profile', match: 'local_stackmathgame_get_profile_state' },
  { name: 'fragment', match: 'local_stackmathgame_get_question_fragment' },
  { name: 'fragment and full page', match: 'local_stackmathgame_get_question_fragment', fullpage: true },
]) {
  test(`#5 a failing ${fault.name} request after a recorded answer`, async ({ page }, info) => {
    const editor = helper('editor', 'on').editor === 'on';
    const seed = helper('seed');
    await system.signIn(page, seed.username, seed.password);
    await enter(page, seed);
    const calls = watchCalls(page);
    let failed = 0;
    // Armed only now: the page is up, the next requests are those after the answer.
    await page.route('**/lib/ajax/service.php**', async (route) => {
      if ((route.request().postData() || '').includes(fault.match)) {
        failed++;
        await route.fulfill({ status: 500, contentType: 'text/plain', body: 'injected fault' });
        return;
      }
      await route.continue();
    });
    if (fault.fullpage) {
      await page.route('**/mod/quiz/attempt.php**', async (route) => {
        if (route.request().resourceType() === 'fetch') {
          failed++;
          await route.fulfill({ status: 500, contentType: 'text/plain', body: 'injected fault' });
          return;
        }
        await route.continue();
      });
    }
    await typeAnswer(page, editor, ['5']);
    await waitForValidation(page, true);
    const status = await check(page);
    expect(failed, `The ${fault.name} request was never made`).toBeGreaterThan(0);
    const submits = calls.filter((c) => c.methodname === 'local_stackmathgame_submit_answer');
    expect(submits, 'The answer was sent more than once').toHaveLength(1);
    const state = stored(seed);
    expect(state.slots[1].vars.ans1).toBe('5');
    expect(state.slots[1].steps.filter((s) => s.data['-submit'] !== undefined).length, 'Graded twice').toBe(1);
    // One processed submission for the scene, solved once: nothing was sent or paid twice.
    expect(state.profile.nodes['1'].attempts, 'The scene counted more than one submission').toBe(1);
    expect(state.profile.nodes['1'].solved).toBe(1);
    const dom = await describeDom(page);
    if (fault.fullpage) {
      // Neither refresh worked: the player is told, and the typed answer is still on screen.
      expect(status).toBe('status_refreshfailed');
      expect(dom.fieldValues[0]).toBe('5');
    } else {
      expect(status).toBe('status_saved');
      await expect(page.locator('a.smg-rpg-next[href]')).toHaveCount(1);
      expect(dom.fieldValues[0]).toBe('5');
      if (editor) {
        // After the fragment failed the whole page was fetched and the editor started anew (#15).
        expect(dom.editorsPerInput.every((n) => n === 1), 'The editor did not come back').toBe(true);
      }
    }
    await record(info, `l05b-${fault.name.replace(/ /g, '-')}`, {
      fault: fault.name, status, failed, submits: submits.length,
      refresh: calls.map((c) => c.methodname).filter((m) => m === 'local_stackmathgame_get_question_fragment' || m === 'fullpage'),
      engine: { state: state.slots[1].state, fraction: state.slots[1].fraction, ans1: state.slots[1].vars.ans1 },
      node: { attempts: state.profile.nodes['1'].attempts, solved: state.profile.nodes['1'].solved }, dom,
    });
  });
}

/**
 * Record every frame in which the native question is painted while the game has neither started nor
 * given way (#20 AK01/AK05), from the page's first script on.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<void>}
 */
async function watchFlashes(page) {
  await page.addInitScript(() => {
    window.__smgFlashes = [];
    const tick = () => {
      const body = document.body;
      if (body && !body.classList.contains('smg-game-ready') && !body.classList.contains('smg-game-failed')) {
        document.querySelectorAll('#responseform .que').forEach((que) => {
          const style = getComputedStyle(que);
          const rect = que.getBoundingClientRect();
          if (style.visibility === 'visible' && style.display !== 'none' && rect.width * rect.height > 0) {
            window.__smgFlashes.push({ at: Math.round(performance.now()), id: que.id });
          }
        });
      }
      requestAnimationFrame(tick);
    };
    requestAnimationFrame(tick);
  });
}

test('#20 slow optional requests keep the frame, without a native flash', async ({ page }) => {
  helper('editor', 'off');
  const seed = helper('seed');
  await watchFlashes(page);
  let slowed = 0;
  let released = 0;
  await page.route('**/lib/ajax/service.php**', async (route) => {
    const body = route.request().postData() || '';
    if (/local_stackmathgame_(get_profile_state|get_narrative|prefetch_next_node)/.test(body)) {
      slowed++;
      await new Promise((resolve) => setTimeout(resolve, 6000));
      released++;
    }
    await route.continue();
  });
  await system.signIn(page, seed.username, seed.password);
  await enter(page, seed);
  // The stage stands and none of them has been answered yet: they did not hold it back (AK04).
  expect(released, 'The stage waited for the optional requests').toBe(0);
  expect(slowed, 'No optional request was slowed').toBeGreaterThan(0);
  await expect(page.locator('body')).toHaveClass(/smg-game-ready/);
  expect(await page.evaluate(() => window.__smgFlashes), 'The native view flashed while optional requests were slow')
    .toEqual([]);
  // The game is fully usable: an answer is checked and recorded.
  await typeAnswer(page, false, ['5']);
  await waitForValidation(page, true);
  expect(await check(page)).toBe('status_saved');
});

test('#20 scripts that arrive late keep the frame and then start the game, once', async ({ page }) => {
  helper('editor', 'off');
  const seed = helper('seed');
  await system.signIn(page, seed.username, seed.password);
  await watchFlashes(page);
  // A cold cache on a slow line: Moodle's bundle with the engine in it takes longer than the 8 seconds
  // after which the stylesheet used to show the native page.
  let late = 0;
  await page.route(/\/lib\/(requirejs\.php|javascript\.php).*(core\/first|game_engine)/, async (route) => {
    if (/\/attempt\.php/.test(route.request().headers().referer || '')) {
      late++;
      await new Promise((resolve) => setTimeout(resolve, 11000));
    }
    await route.continue();
  });
  await enter(page, seed, async (p) => {
    // While nothing of the engine is there: the frame with its status, not the question, not an empty page.
    await expect(p.locator('#smg-early-status')).toBeVisible();
    await expect(p.locator('#smg-early-status')).not.toHaveText('');
    await waitForGame(p);
  });
  expect(late, 'No script was held back').toBeGreaterThan(0);
  expect(await page.evaluate(() => performance.getEntriesByName('smg-stage')[0].startTime)).toBeGreaterThan(8000);
  expect(await page.evaluate(() => window.__smgFlashes), 'The native view flashed while the scripts were late').toEqual([]);
  await typeAnswer(page, false, ['5']);
  await waitForValidation(page, true);
  expect(await check(page)).toBe('status_saved');
});

test('#20 an engine that cannot be loaded gives way at once to a usable standard view', async ({ page }) => {
  helper('editor', 'off');
  const seed = helper('seed');
  await system.signIn(page, seed.username, seed.password);
  await page.route(/\/lib\/(requirejs\.php|javascript\.php).*(core\/first|game_engine)/, (route) => (
    /\/attempt\.php/.test(route.request().headers().referer || '') ? route.abort() : route.continue()));
  await enter(page, seed, async (p) => {
    await expect(p.locator('body')).toHaveClass(/smg-game-failed/, { timeout: 5000 });
  });
  await expect(page.locator('.formulation input[type="text"]').first()).toBeVisible();
  await expect(page.locator('#smg-early-status')).toBeVisible();
  await expect(page.locator('body')).not.toHaveClass(/smg-game-(pending|ready)/);
});

for (const [slug, mode] of Object.entries({ rpg: 'rpg_default', exitgames: 'exitgames_default', wisewizzard: 'wisewizzard_default' })) {
  test(`#20 ${slug}: a solved level boundary shows question, editor, feedback and the mode's way on`, async ({ page }, info) => {
    const editor = helper('editor', 'on').editor === 'on';
    const driver = games[slug];
    // Ready: the engine is in charge and the mode's surface is there. (The drivers' own readiness
    // checks expect a scene intro in the speech bubble, which the quest seed's scenes do not have.)
    const ready = async (p) => {
      await expect(p.locator('body'), 'The game did not take over').toHaveClass(/smg-game-ready/, { timeout: 60000 });
      await expect(p.locator('.smg-rpg-stage, .smg-eg-guide, .smg-ww-chat').first(), 'No mode surface').toBeVisible();
    };
    const seed = helper('seed', 'quest', mode);
    expect(seed.blockers).toEqual([]);
    await system.signIn(page, seed.username, seed.password);
    await enter(page, seed, ready);
    const answers = [['5'], editor ? ['x^2', 'ArrowRight', '+2*x+1'] : ['x^2+2*x+1'], ['27']];
    const seen = [];
    const expected = ['5', 'x^2+2*x+1', '27'];
    for (let stage = 0; stage < 3; stage++) {
      await typeAnswer(page, editor, answers[stage]);
      // The editor writes to STACK's field as the student types; the check waits for that to land,
      // as a student's click lands after the last key.
      await expect.poll(async () => (await stackField(page).inputValue()).replace(/\s+/g, ''),
        { message: `stage ${stage + 1}: the field` }).toBe(expected[stage]);
      await waitForValidation(page, stage === 0);
      expect(await check(page), `stage ${stage + 1}`).toBe('status_saved');
      // The mode's feedback for the solved stage, its HUD, and its own way on.
      // The mode's own feedback surface, or STACK's feedback inside the presented question.
      await expect(page.locator('.smg-rpg-feedback, .smg-eg-bubble, .smg-ww-chat, .que[data-smg-controlled="1"] .stackprtfeedback')
        .filter({ hasText: /Correct|well done/i }).first(), `stage ${stage + 1}: no feedback`).toBeVisible();
      const hud = await driver.readHud(page);
      seen.push({ stage: stage + 1, hud });
      // The mentor keeps its way on in the tutor's bubble; a player opens the tutor to read it.
      const tutor = page.locator('.smg-ww-chat:not(.is-open) .smg-ww-avatarwrap').first();
      if (await tutor.isVisible().catch(() => false)) {
        await tutor.click();
      }
      // The mode's own way on (the visible one: a mode may keep a template copy in the page).
      const way = page.locator('a.smg-rpg-next[href], a.smg-eg-next[href], a.smg-ww-next[href]')
        .filter({ visible: true }).first();
      await expect(way, `stage ${stage + 1}: no way on`).toBeVisible();
      await way.click();
      await page.waitForLoadState('domcontentloaded');
      await ready(page);
    }
    // Level 2, reached by solving level 1: its question with the editor or the field, inside the
    // mode's surface, within the first screen.
    const judgeHere = async (where) => {
      const dom = await describeDom(page);
      expect(dom.frame, `${where}: frame`).toEqual(['smg-game-ready']);
      expect(dom.inputs + dom.equivRows, `${where}: no input in the level's question`).toBeGreaterThan(0);
      if (editor) {
        expect(dom.equivRows + dom.editorsPerInput.reduce((a, b) => a + b, 0), `${where}: editor missing`).toBeGreaterThan(0);
      }
      const check = page.locator('.smg-action-check').first();
      await expect(check, `${where}: no check control`).toBeVisible();
      expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth), `${where}: sideways scroll`)
        .toBeLessThanOrEqual(1);
      return dom;
    };
    const atBoundary = await judgeHere('level 2');
    const state = stored(seed);
    expect([1, 2, 3].every((n) => state.profile.nodes[String(n)] && state.profile.nodes[String(n)].solved === 1),
      'The quest was not solved on the server').toBe(true);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await ready(page);
    const afterReload = await judgeHere('level 2 after reload');
    await record(info, `level-boundary-${slug}`, { editor, stages: seen, atBoundary, afterReload });
  });
}

test('#5/#15 a quest page with the editor: the solved stages keep their stored answers when Moodle submits the page', async ({ page }, info) => {
  // The STACK Math Editor writes every editor on a page into its field before a check; an editor
  // re-initialised from "x^2+2* x+1" writes "x^2+2x+1". Moodle's quiz navigation submits the whole
  // page, so the hidden, solved stage 2 used to get that other answer stored - "todo" again, graded
  // as written when the attempt is finished. The engine puts back hidden questions' fields.
  const editor = helper('editor', 'on').editor === 'on';
  test.skip(!editor, 'Without the STACK Math Editor nothing rewrites a hidden field.');
  const seed = helper('seed', 'quest', 'rpg_default');
  await system.signIn(page, seed.username, seed.password);
  await enter(page, seed);
  const answers = [['5'], ['x^2', 'ArrowRight', '+2*x+1'], ['27']];
  const statuses = [];
  for (let stage = 0; stage < 3; stage++) {
    await typeAnswer(page, true, answers[stage]);
    await waitForValidation(page, stage === 0);
    statuses.push(await check(page));
    if (stage < 2) {
      await page.locator('a.smg-rpg-next[href]').first().click();
      await page.waitForLoadState('domcontentloaded');
      await waitForGame(page);
    }
  }
  const before = stored(seed);
  // Through Moodle's quiz navigation, which submits the page's form.
  await goToQuestion(page, 4);
  const after = stored(seed);
  const brief = (state) => Object.fromEntries([1, 2, 3].map((n) => [n, { state: state.slots[n].state, ans1: state.slots[n].vars.ans1 }]));
  await record(info, 'quest-hidden-fields', { statuses, before: brief(before), after: brief(after) });
  expect(statuses).toEqual(['status_saved', 'status_saved', 'status_saved']);
  for (const n of [1, 2, 3]) {
    expect(after.slots[n].state, `stage ${n} lost its graded state`).toBe(before.slots[n].state);
    expect(after.slots[n].vars.ans1, `stage ${n}'s stored answer changed`).toBe(before.slots[n].vars.ans1);
  }
});

/**
 * The server answers the game's submit with "use the native path" (an injected fault of the
 * pageless path); everything else is real.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function requireNativeFallback(page) {
  await page.route('**/lib/ajax/service.php**', async (route) => {
    const body = route.request().postData() || '';
    if (!body.includes('local_stackmathgame_submit_answer')) {
      await route.continue();
      return;
    }
    await route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify([{ error: false, data: { status: 'notprocessed', processed: false, requiresnativefallback: true } }]),
    });
  });
}

test('#5 the native fallback submits the answered slot itself, never another question', async ({ page }, info) => {
  // A quest page holds three STACK questions; stage 1 is answered. The pageless path asks for the
  // native one: the form is submitted with stage 1's own check button, for real, and only stage 1
  // is graded. Without that button nothing is submitted - not with stage 2's - and the typed answer
  // stays.
  const editor = helper('editor', 'on').editor === 'on';
  const seed = helper('seed', 'quest', 'rpg_default');
  await system.signIn(page, seed.username, seed.password);
  await enter(page, seed);
  const before = stored(seed);
  await requireNativeFallback(page);

  await typeAnswer(page, editor, ['5']);
  await waitForValidation(page, true);
  const posts = [];
  page.on('request', (request) => {
    if (request.method() === 'POST' && /\/mod\/quiz\/processattempt\.php/.test(request.url())) {
      posts.push(request.url());
    }
  });
  // Negative first: stage 1's native button is gone (an orphaned page), stage 2's is there.
  // Removed just before the check: the question's own scripts render it late.
  await page.evaluate(() => {
    const own = Array.from(document.querySelectorAll('#responseform [type=submit]'))
      .find((node) => /^q\d+:1_-submit$/.test(node.name));
    if (own) {
      own.remove();
    }
  });
  const left = await page.evaluate(() => Array.from(document.querySelectorAll('#responseform [type=submit]'))
    .map((node) => node.name));
  expect(left.filter((name) => /^q\d+:1_-submit$/.test(name))).toEqual([]);
  expect(left.filter((name) => /^q\d+:2_-submit$/.test(name))).toHaveLength(1);
  const negative = await check(page);
  // Nothing may follow the message: no late native submit either.
  await page.waitForTimeout(1500);
  const negativeposts = posts.slice();
  const afterNegative = stored(seed);
  const value = await page.locator('#responseform input[name$=":1_ans1"]').first().inputValue();

  // Positive: a fresh page with its buttons; the same answer through the real native submit.
  // The unsaved answer makes the reload ask first; that is accepted.
  page.on('dialog', (dialog) => dialog.accept().catch(() => null));
  await page.reload({ waitUntil: 'domcontentloaded' });
  await waitForGame(page);
  await typeAnswer(page, editor, ['5']);
  await waitForValidation(page, true);
  const navigation = page.waitForURL(/\/mod\/quiz\/attempt\.php/, { waitUntil: 'domcontentloaded', timeout: 90000 });
  // Listened for before the click: a fast native submit is sent within the click.
  const posted = page.waitForRequest((request) => request.method() === 'POST' && /processattempt\.php/.test(request.url()),
    { timeout: 60000 });
  await page.locator('.smg-action-check').first().click();
  await posted;
  await navigation;
  await waitForGame(page);
  const afterPositive = stored(seed);
  const brief = (state) => Object.fromEntries([1, 2, 3].map((n) => [n, { state: state.slots[n].state, steps: state.slots[n].steps,
    ans1: state.slots[n].vars.ans1 }]));
  await record(info, 'native-fallback-slot', {
    editor,
    negative: { status: negative, posts: negativeposts.length, fieldkept: value, before: brief(before), after: brief(afterNegative) },
    positive: { after: brief(afterPositive) },
  });

  expect(negative).toBe('status_nofallback');
  expect(negativeposts, 'Something was submitted without the slot\'s own button').toEqual([]);
  expect(value.replace(/\s/g, '')).toBe('5');
  expect(brief(afterNegative), 'A question was graded although nothing may be submitted').toEqual(brief(before));

  expect(afterPositive.slots[1].vars.ans1, 'Stage 1 was not stored by the native submit').toBe('5');
  expect(afterPositive.slots[1].state).not.toBe(before.slots[1].state);
  for (const n of [2, 3]) {
    expect(afterPositive.slots[n].state, `stage ${n} was graded by stage 1's fallback`).toBe(before.slots[n].state);
    expect(afterPositive.slots[n].steps, `stage ${n} got a step`).toEqual(before.slots[n].steps);
  }
});

test('#5 an answer stored and then not counted by the game is never sent a second time', async ({ page }, info) => {
  // The scene is busy: another request holds its reward lock. The answer reaches the question
  // engine, which stores it, and the game refuses to count it. A native resubmission of the old
  // page would send it a second time; instead the question shows what is stored, the other stages
  // keep what is typed in them, nothing is rewarded - and the next check, when the scene is free,
  // counts it once.
  const editor = helper('editor', 'on').editor === 'on';
  const seed = helper('seed', 'quest', 'rpg_default');
  await system.signIn(page, seed.username, seed.password);
  await enter(page, seed);
  const before = stored(seed);
  const xpbefore = helper('state', seed.username, String(seed.cmid)).profile;
  const posts = [];
  page.on('request', (request) => {
    if (request.method() === 'POST' && /\/mod\/quiz\/processattempt\.php/.test(request.url())) {
      posts.push(request.url());
    }
  });
  const responses = [];
  page.on('response', async (response) => {
    if ((response.request().postData() || '').includes('local_stackmathgame_submit_answer')) {
      const body = await response.json().catch(() => null);
      if (body && body[0] && body[0].data) {
        const d = body[0].data;
        responses.push({ processed: d.processed, qesaved: d.qesaved, native: d.requiresnativefallback, state: d.state });
      }
    }
  });

  const hold = await helperRunning('hold-scene', seed.username, String(seed.cmid), '1', '14');
  expect(hold.first.held).toBe(true);
  await typeAnswer(page, editor, ['5']);
  await waitForValidation(page, true);
  const status = await check(page);
  const afterRefusal = stored(seed);
  const field = await page.locator('#responseform input[name$=":1_ans1"]').first().inputValue();
  const scoreRefused = helper('state', seed.username, String(seed.cmid)).profile;
  await hold.done;

  // The scene is free again: the same answer is checked once more and counted, once.
  const second = await check(page);
  const afterCount = stored(seed);
  const third = await check(page);
  const end = helper('state', seed.username, String(seed.cmid)).profile;
  const brief = (state) => Object.fromEntries([1, 2, 3].map((n) => [n, { state: state.slots[n].state, steps: state.slots[n].steps.length,
    ans1: state.slots[n].vars.ans1 }]));
  await record(info, 'stored-not-counted', {
    editor, status, second, third, posts: posts.length, responses, field,
    before: brief(before), afterRefusal: brief(afterRefusal), afterCount: brief(afterCount),
    score: { before: xpbefore && xpbefore.score, refused: scoreRefused && scoreRefused.score, end: end && end.score },
  });

  expect(responses[0]).toEqual(expect.objectContaining({ processed: false, qesaved: true, native: false }));
  expect(status).toBe('status_savednotcounted');
  expect(posts, 'The stored answer was sent natively a second time').toEqual([]);
  expect(afterRefusal.slots[1].steps.length, 'not exactly one stored step').toBe(before.slots[1].steps.length + 1);
  expect(afterRefusal.slots[1].vars.ans1).toBe('5');
  expect(field.replace(/\s/g, '')).toBe('5');
  for (const n of [2, 3]) {
    expect(afterRefusal.slots[n].steps.length, `stage ${n} got a step`).toBe(before.slots[n].steps.length);
  }
  expect(scoreRefused.score, 'rewarded although the game did not count it').toBe(xpbefore.score);
  expect(second).toBe('status_saved');
  expect(end.score).toBeGreaterThan(xpbefore.score);
  expect(third).toBe('status_saved');
  expect(posts).toEqual([]);
  // Counted once: the third check (same answer) adds nothing.
  const scoreAfterSecond = helper('state', seed.username, String(seed.cmid)).profile.score;
  expect(scoreAfterSecond).toBe(end.score);
  expect(afterCount.slots[1].state).toBe(stored(seed).slots[1].state);
});
