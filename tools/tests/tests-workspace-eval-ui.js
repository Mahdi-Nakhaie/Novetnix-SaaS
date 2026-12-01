// Stage 4 — challenge evaluation, driven against the markup the server renders
// for a challenge project and the script that ships.
//
// The page is parsed from outputs/editor-fixture-challenge.html, rendered by the
// same fixture tool as the editor fixture with FIXTURE_CHALLENGE=1, so the
// criteria, the stepper and the claim button are the real ones.
//
//   node tools/tests/tests-workspace-eval-ui.js

'use strict';
const assert = require('assert');
const path = require('path');
process.env.WS_MARKUP = process.env.WS_MARKUP || path.join(__dirname, '../../outputs/editor-fixture-challenge.html');
const {boot, drain, sleep} = require('./ui-harness.js');

const results = [];
async function test(name, fn) {
  try { await fn(); results.push([true, name]); console.log('  ok  ' + name); }
  catch (error) { results.push([false, name]); console.log('  FAIL ' + name + '\n       ' + String(error.message).split('\n')[0]); }
}
const q = (h, selector) => h.root.querySelector(selector);

(async () => {
  await test('evaluation opens the challenge criteria, then reveals the server verdicts in order', async () => {
    const h = boot({fetch: url => {
      if (/\/workspace\/run-state/.test(url)) return {body: {
        state: 'succeeded', stdout: 'ok\n', stderr: '', exit_code: 0, local_id: 9,
        assessment: {passed: false, version: 'v', key: 'py-hello', xp: 25, claimable: false, claimed: false, checks: [
          {id: 'c1', order: 1, name: 'ساختار و نوع خروجی با قرارداد چالش برابر است.', passed: true, execution_state: 'succeeded', detail: 'خروجی همهٔ ورودی‌ها ساختار قرارداد را دارد.'},
          {id: 'c2', order: 2, name: 'محاسبه برای همهٔ ورودی‌های عادی درست است.', passed: false, execution_state: 'succeeded', detail: 'ورودی ۲: مقدارهای خروجی با پاسخ درست برابر نیست.'},
          {id: 'c3', order: 3, name: 'حالت‌های مرزی و ورودی نامعتبر درست مدیریت می‌شوند.', passed: null, execution_state: 'pending', detail: ''},
        ]},
      }};
      if (/\/workspace\/run(\?|$)/.test(url)) return {body: {local_id: 9}};
      return null;
    }});
    await drain();
    // The button opens the report before anything runs, with the challenge's
    // own criteria in the catalogue order.
    q(h, '[data-ws-action="assess"]').click();
    const dialog = q(h, '[data-ws-eval-dialog]');
    const steps = dialog.querySelectorAll('.ws-step');
    // Read before the run's answer can arrive: every criterion is shown, and
    // none of them is already dressed as a success.
    assert.strictEqual(dialog.open, true, 'the evaluation dialog opens on the click');
    assert.strictEqual(steps.length, 3, 'one step per catalogue criterion');
    assert.ok(steps[0].textContent.includes('ساختار و نوع خروجی'), 'the first criterion keeps its real name');
    assert.deepStrictEqual(steps.map(step => step.dataset.state), ['pending', 'pending', 'pending'], 'every step starts neutral');
    await drain();
    await sleep(260); await drain(); await sleep(260); await drain(); await sleep(260); await drain();
    assert.strictEqual(steps[0].dataset.state, 'passed', 'the first criterion passes');
    assert.strictEqual(steps[1].dataset.state, 'failed', 'the second fails');
    assert.ok(steps[1].textContent.includes('ورودی ۲'), 'the failure reason is the server detail');
    assert.strictEqual(steps[2].dataset.state, 'pending', 'the criterion after the failure is never marked done');
    const claim = dialog.querySelector('[data-ws-eval-claim]');
    assert.strictEqual(claim.hidden, true, 'a failed evaluation offers no XP button');
    const back = dialog.querySelector('[data-ws-eval-back]');
    assert.strictEqual(back.hidden, false, 'the way back to the editor is offered');
  });

  await test('a passed evaluation pays XP once, through the server', async () => {
    let claims = 0;
    const h = boot({fetch: (url, init, calls) => {
      if (/\/workspace\/run-state/.test(url)) return {body: {
        state: 'succeeded', stdout: '', stderr: '', exit_code: 0, local_id: 12,
        assessment: {passed: true, version: 'v', key: 'py-hello', xp: 25, claimable: true, claimed: false, checks: [
          {id: 'c1', order: 1, name: 'ساختار و نوع خروجی با قرارداد چالش برابر است.', passed: true, execution_state: 'succeeded', detail: ''},
          {id: 'c2', order: 2, name: 'محاسبه برای همهٔ ورودی‌های عادی درست است.', passed: true, execution_state: 'succeeded', detail: ''},
          {id: 'c3', order: 3, name: 'حالت‌های مرزی و ورودی نامعتبر درست مدیریت می‌شوند.', passed: true, execution_state: 'succeeded', detail: ''},
        ]},
      }};
      if (/\/workspace\/run(\?|$)/.test(url)) return {body: {local_id: 12}};
      if (/\/workspace\/claim-xp/.test(url)) {
        claims++;
        return {body: claims === 1 ? {awarded: true, already: false, xp: 25, total: 85, key: 'py-hello'} : {awarded: false, already: true, xp: 25, total: 85, key: 'py-hello'}};
      }
      return null;
    }});
    await drain();
    q(h, '[data-ws-action="assess"]').click();
    await drain();
    await sleep(700); await drain(); await sleep(200); await drain();
    const dialog = q(h, '[data-ws-eval-dialog]');
    const claim = dialog.querySelector('[data-ws-eval-claim]');
    assert.strictEqual(claim.hidden, false, 'a full pass offers the XP button');
    assert.ok(claim.textContent.includes('۲۵'), 'and names the catalogue reward');
    claim.click();
    await sleep(30); await drain(); await sleep(30); await drain();
    assert.strictEqual(claims, 1, 'the claim is one server request');
    assert.strictEqual(claim.hidden, true, 'the button does not offer a second collection');
    assert.ok(dialog.querySelector('[data-ws-eval-xp]').textContent.includes('۸۵'), 'the new total comes back from the server');
    // A second click cannot reach the server because the button is gone.
    claim.click();
    await sleep(30); await drain();
    assert.strictEqual(claims, 1, 'a repeated click is not sent again');
  });


  const failed = results.filter(([ok]) => !ok);
  console.log('\nworkspace-eval-ui: ' + results.length + ' cases, ' + failed.length + ' failed');
  process.exit(failed.length ? 1 : 0);
})();
