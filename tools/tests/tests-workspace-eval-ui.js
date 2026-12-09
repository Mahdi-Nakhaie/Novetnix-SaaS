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
        assessment: {passed: false, version: 'v', key: 'py-hello', xp: 25, claimable: false, claimed: false, met: 1, total: 3, checks: [
          {id: 'c1', order: 1, name: 'خروجی فقط کلید message را با مقدار متنی دارد.', passed: true, execution_state: 'succeeded', detail: 'خروجی همهٔ ورودی‌ها ساختار قرارداد را دارد.'},
          {id: 'c2', order: 2, name: 'برای هر نام معتبر، پیام «سلام، <نام>!» با نام بدون فاصلهٔ دو طرف ساخته می‌شود.', passed: false, execution_state: 'succeeded', detail: 'ورودی ۲: مقدارهای خروجی با پاسخ درست برابر نیست.', hint: 'همین فیلد را برای ورودی گزارش‌شده دوباره حساب کن.'},
          {id: 'c3', order: 3, name: 'نام خالی یا فقط فاصله، به‌جای پیام ناقص، «دوست» را در پیام می‌گذارد.', passed: null, execution_state: 'pending', detail: ''},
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
    assert.ok(steps[0].textContent.includes('خروجی فقط کلید message'), 'the first criterion keeps its real name');
    assert.deepStrictEqual(steps.map(step => step.dataset.state), ['pending', 'pending', 'pending'], 'every step starts neutral');
    await drain();
    await sleep(260); await drain(); await sleep(260); await drain(); await sleep(260); await drain();
    assert.strictEqual(steps[0].dataset.state, 'passed', 'the first criterion passes');
    assert.strictEqual(steps[1].dataset.state, 'failed', 'the second fails');
    assert.ok(steps[1].textContent.includes('ورودی ۲'), 'the failure reason is the server detail');
    assert.strictEqual(steps[2].dataset.state, 'pending', 'the criterion after the failure is never marked done');
    assert.ok(steps[1].textContent.includes('همین فیلد را'), 'the failure carries the server hint');
    assert.ok(dialog.querySelector('[data-ws-eval-verdict]').textContent.includes('از ۳ معیار'), 'the report counts the proven criteria');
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
          {id: 'c1', order: 1, name: 'خروجی فقط کلید message را با مقدار متنی دارد.', passed: true, execution_state: 'succeeded', detail: ''},
          {id: 'c2', order: 2, name: 'برای هر نام معتبر، پیام «سلام، <نام>!» با نام بدون فاصلهٔ دو طرف ساخته می‌شود.', passed: true, execution_state: 'succeeded', detail: ''},
          {id: 'c3', order: 3, name: 'نام خالی یا فقط فاصله، به‌جای پیام ناقص، «دوست» را در پیام می‌گذارد.', passed: true, execution_state: 'succeeded', detail: ''},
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


  await test('a notebook challenge is assessed on its notebook, not on the open file', async () => {
    const notebook = Buffer.from(JSON.stringify({cells: [], metadata: {}, nbformat: 4, nbformat_minor: 5})).toString('base64');
    const h = boot({fetch: (url, init) => {
      if (/\/workspace\/data\?/.test(url)) return {body: {
        files: {
          'main.ipynb': {kind: 'file', data: notebook},
          'request.json': {kind: 'file', data: Buffer.from('{}').toString('base64')},
        },
        entrypoint: 'main.ipynb', revision: 5, runner_ready: true, dataset_paths: [],
        plan: {plan: 'pro'}, capabilities: {terminal: true}, budget: {limit: 50, used: 0, remaining: 50, reset_at: null},
        versions: {plan: 'pro', enabled: true, limit: null}, terminal: {plan: 'pro', enabled: true, full: true},
        usage: {plan: 'pro', storage: {used: 2048, limit: 10485760, project_bytes: 1024, version_bytes: 512, history_bytes: 512},
          file: {count: 2, largest: 30, limit: 1048576},
          processing: {seconds: 30, duration_seconds: 2592000, failed_runs: 0, failed_seconds: 0},
          runtime: {runs: 1, peak_memory_bytes: 1024, cpu_millis: 0, memory_mb: 512},
          concurrency: {active: 0, limit: 3}, projects: {active: 1, archived: 0, total: 1, limit: 10},
          run_budget: {limit: 50, used: 1, remaining: 49, reset_at: null}, plan_status: {read_only: false}},
        projects: {open: 1, limit: 10},
        multi_file: {granted: true, limit: null, files: 0, multi_file: false, blocked: false},
        plan_status: {read_only: false},
        challenge: {key: 'img-resize', title: 'تغییر اندازهٔ تصاویر', xp: 60, completed: false, collected_xp: 0, total_xp: 0,
          criteria: [{id: 'c1', order: 1, title: 'ابعاد خروجی درست است.'}]},
      }};
      if (/\/workspace\/run-state/.test(url)) return {body: {
        state: 'succeeded', stdout: '', stderr: '', local_id: 21,
        assessment: {passed: true, key: 'img-resize', xp: 60, claimable: true, claimed: false,
          checks: [{id: 'c1', order: 1, name: 'ابعاد خروجی درست است.', passed: true, execution_state: 'succeeded', detail: ''}]},
      }};
      if (/\/workspace\/run(\?|$)/.test(url)) return {body: {local_id: 21}};
      return null;
    }});
    await sleep(20); await drain();
    // notebook.js owns the document; this double answers its save request the
    // way the real module does, with the file's bytes and the new revision.
    const surface = h.root.querySelector('[data-ws-notebook]');
    assert.ok(surface, 'the notebook surface exists in the page');
    surface.addEventListener('ws:notebook', event => {
      const detail = event.detail || {};
      if (detail.type === 'save' && typeof detail.resolve === 'function') {
        detail.resolve({data: notebook, revision: 6, path: 'main.ipynb'});
      }
    });
    // Open another file first: the assessment must not follow the pane.
    const other = h.dom.querySelectorAll('[data-name]').find(node => node.getAttribute('data-name') === 'request.json');
    assert.ok(other, 'the project tree lists the practice request');
    other.click();
    await drain();
    q(h, '[data-ws-action="assess"]').click();
    await sleep(30); await drain(); await sleep(30); await drain();
    const run = h.calls.filter(call => /\/workspace\/run(\?|$)/.test(call.url)).pop();
    assert.ok(run, 'the assessment reached the server');
    assert.strictEqual(run.body.data.get('entrypoint'), 'main.ipynb', 'the notebook is the graded file');
    assert.strictEqual(run.body.data.get('assess'), '1', 'the request is an assessment');
  });


  const failed = results.filter(([ok]) => !ok);
  console.log('\nworkspace-eval-ui: ' + results.length + ' cases, ' + failed.length + ' failed');
  process.exit(failed.length ? 1 : 0);
})();
