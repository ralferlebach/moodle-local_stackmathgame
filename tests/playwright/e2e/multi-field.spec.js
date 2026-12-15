/**
 * A STACK question with two inputs and two response trees, played through the game (issue #5,
 * with #15/#16).
 *
 * Half right first: the request carries both visible values (and no session key), the question
 * engine stores both and grades the step with half the mark, the feedback says so, the scene is not
 * solved and the counters do not move. Then both right: full mark, the scene is solved once, the
 * counters move once, and the way on opens. A reload shows the stored state. Runs with the STACK
 * Math Editor off, and on when the site has it; "absent" when the site has none.
 *
 * Signing in and opening the course are system functions; answers are typed, controls clicked.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { test, expect } = require('@playwright/test');
const { check, helper, waitForGame, within } = require('./support/play');
const system = require('./support/system');
const ui = require('./support/ui');
const rpg = require('./support/games/rpg');

test.setTimeout(10 * 60 * 1000);

/**
 * Type into one of the presented question's inputs, the way a student does.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} input ans1 or ans2.
 * @param {string} text What to type.
 * @param {boolean} editor Whether the editor stands in front of the field.
 */
async function typeInto(page, input, text, editor) {
  const field = page.locator(within(`input[name$="_${input}"]`)).first();
  if (editor) {
    // The editor puts its wrapper directly in front of the original field, which it keeps in step.
    const mq = page.locator(within(`.sme-input-wrap:has(+ input[name$="_${input}"]) .mq-editable-field`)).first();
    await expect(mq, `The editor's field for ${input} is not visible`).toBeVisible();
    await mq.click();
  } else {
    await expect(field).toBeVisible();
    await field.click();
  }
  await page.keyboard.press('Control+a');
  await page.keyboard.press('Backspace');
  await page.keyboard.type(text);
  // STACK validates each input as it is typed; wait for this one.
  await expect.poll(async () => page.evaluate((name) => {
    const el = document.querySelector(`[name$="_${name}"]`);
    const box = el ? document.getElementById(el.name + '_val') : null;
    if (!box) {
      return 'no validation box';
    }
    return box.classList.contains('waiting') || box.classList.contains('loading') || box.textContent.trim() === ''
      ? 'validating' : 'validated';
  }, input), { timeout: 60000 }).toBe('validated');
}

for (const editorstate of ['off', 'on']) {
  test(`two inputs, half right then right, editor ${editorstate}`, async ({ page }) => {
    const editor = helper('editor', editorstate).editor;
    test.skip(editorstate === 'on' && editor === 'absent', 'The site has no STACK Math Editor.');
    test.info().annotations.push({ type: 'editor', description: editor });
    const seed = helper('seed', 'multifield');
    const bodies = [];
    page.on('request', (request) => {
      const body = request.postData() || '';
      if (body.includes('local_stackmathgame_submit_answer')) {
        bodies.push(body);
      }
    });

    await system.signIn(page, seed.username, seed.password);
    await system.openCourse(page, seed.courseid);
    await ui.openActivity(page, seed.quizname);
    await page.locator('form[action*="startattempt.php"]').first()
      .locator('button[type="submit"], input[type="submit"]').first().click();
    await page.waitForURL(/attempt\.php/, { waitUntil: 'domcontentloaded' });
    await waitForGame(page);
    const on = editor === 'on';
    const start = await rpg.readHud(page);

    // Half right.
    await typeInto(page, 'ans1', '5', on);
    await typeInto(page, 'ans2', '7', on);
    await page.screenshot({ path: test.info().outputPath(`editor-${editor}-half-typed.png`) });
    expect(await check(page)).toBe('status_saved');
    const sent = JSON.parse(bodies[bodies.length - 1] || '[]');
    const answers = Object.fromEntries(((sent[0] || {}).args || {}).answers.map((a) => [a.name.replace(/^q\d+:\d+_/, ''), a.value]));
    expect(answers.ans1, 'The first input was not sent as typed').toBe('5');
    expect(answers.ans2, 'The second input was not sent as typed').toBe('7');
    expect(Object.keys(answers).filter((k) => /sesskey/i.test(k)), 'A session key travelled among the answers').toEqual([]);
    let state = helper('state', seed.username, String(seed.cmid));
    let slot = state.slots[1];
    const graded = slot.steps.filter((s) => s.data['-submit'] !== undefined);
    expect(graded.length, 'The half-right answer was graded more or less than once').toBe(1);
    expect(graded[0].data.ans1).toBe('5');
    expect(graded[0].data.ans2).toBe('7');
    expect(slot.fraction, 'Half right is not half the mark').toBeCloseTo(0.5, 5);
    expect(((state.profile || {}).nodes || {})['1'] || {}).not.toMatchObject({ solved: 1 });
    await expect(page.locator(within('.stackprtfeedback, .prt-feedback, .specificfeedback')).first()).toBeVisible();
    await page.screenshot({ path: test.info().outputPath(`editor-${editor}-half-feedback.png`) });
    expect((await rpg.readHud(page)).fairies, 'A half-right answer counted as solved').toBe(start.fairies);

    // Both right.
    await typeInto(page, 'ans2', '12', on);
    expect(await check(page)).toBe('status_saved');
    state = helper('state', seed.username, String(seed.cmid));
    slot = state.slots[1];
    // STACK's penalty (0.1 per wrong try, here on part b, weighted by half) stays in the question's
    // mark; the scene is solved on the raw marks of the parts, all right now.
    expect(slot.fraction).toBeCloseTo(0.95, 5);
    expect(state.profile.nodes['1'].solved, 'Both parts right, but the scene is not solved').toBe(1);
    await expect.poll(async () => (await rpg.readHud(page)).fairies).toBe(start.fairies + 1);
    await expect(rpg.nextControl(page)).toBeVisible();
    await page.screenshot({ path: test.info().outputPath(`editor-${editor}-right.png`) });

    // A reload shows the stored state, and the counters stay.
    await page.reload({ waitUntil: 'domcontentloaded' });
    await waitForGame(page);
    expect((await rpg.readHud(page)).fairies).toBe(start.fairies + 1);
    await expect(page.locator(within('input[name$="_ans2"]')).first()).toHaveValue('12');
  });
}
