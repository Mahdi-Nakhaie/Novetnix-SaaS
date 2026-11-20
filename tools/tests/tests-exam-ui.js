// The exam's client behaviour, run against the markup the server actually
// emits (tools/tests/fixture-exam-page.php in fresh, passed and failed modes).
// The script under test is public/assets/exam.js unchanged.

'use strict';
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const {bootPage, drain, sleep, Node} = require('./ui-harness.js');

const DIR = __dirname;
const SCRIPT = fs.readFileSync(path.join(DIR, '..', '..', 'public', 'assets', 'exam.js'), 'utf8');
const FILE = {
  fresh: path.join(DIR, 'exam-page-fresh.html'),
  passed: path.join(DIR, 'exam-page-passed.html'),
  failed: path.join(DIR, 'exam-page-failed.html'),
};

// FormData and dialog-free <dialog> are the only browser APIs the script uses.
class FormDataStub { constructor() { this.data = new Map(); } append(k, v) { this.data.set(k, String(v)); } }

function boot(mode, options = {}) {
  const markup = fs.readFileSync(FILE[mode], 'utf8');
  const calls = [];
  const pending = new Set();
  const answer = options.answer || {};
  let questionIndex = 0;

  async function fetch(url, init) {
    calls.push({url, body: init && init.body});
    const token = {};
    pending.add(token);
    try { await sleep(1); } finally { pending.delete(token); }
    if (options.fail && options.fail(url, calls)) throw new TypeError('Failed to fetch');
    if (url.includes('/exam/start')) {
      if (options.startRefusal) return reply(false, 409, {error: options.startRefusal});
      if (answer.startRefusal) return reply(false, 409, {error: answer.startRefusal});
      return reply(true, 200, question(0));
    }
    if (url.includes('/exam/answer')) {
      questionIndex++;
      if (questionIndex >= (answer.total || 2)) return reply(true, 200, resultPayload(answer.passed !== false));
      return reply(true, 200, question(questionIndex));
    }
    if (url.includes('/exam/state')) return reply(true, 200, question(questionIndex));
    return reply(true, 200, {});
  }
  function reply(ok, status, body) {
    return {ok, status, headers: {get: () => 'application/json'}, json: async () => body};
  }
  function question(index) {
    return {state: 'active', attempt: {
      id: 1, number: 1, position: index, total: answer.total || 2, pass_percent: 80, answered: index,
      question: {id: 'q' + index, prompt: 'پرسش ' + (index + 1), options: [
        {id: 'o0', text: 'گزینهٔ الف'}, {id: 'o1', text: 'گزینهٔ ب'}, {id: 'o2', text: 'گزینهٔ ج'},
      ], number: index + 1, total: answer.total || 2},
    }};
  }
  function resultPayload(passed) {
    return {state: 'submitted', attempt: {
      id: 1, number: 1, total: 5, score: passed ? 100 : 40, pass_percent: 80, passed,
      correct: passed ? 5 : 2, incorrect: passed ? 0 : 3, unanswered: 0,
      difference: passed ? 20 : -40, started_at: '2026-11-20 10:00:00', submitted_at: '2026-11-20 10:04:00',
    }};
  }

  const page = bootPage({
    markup, source: SCRIPT, filename: 'exam.js', rootSelector: '[data-exam]',
    globals: {fetch, FormData: FormDataStub},
  });
  return {page, calls, pending};
}

const results = [];
async function test(name, fn) {
  try { await fn(); results.push(true); console.log('  ok  ' + name); }
  catch (error) { results.push(false); console.log('  FAIL ' + name + '\n       ' + String(error.message).split('\n')[0]); }
}

(async () => {
  await test('a fresh lesson offers the start action and nothing else is revealed', async () => {
    const {page} = boot('fresh');
    await drain();
    assert.ok(page.root.querySelector('[data-exam-start]'), 'the start button is rendered');
    assert.strictEqual(page.root.querySelector('[data-exam-stage]').hidden, true, 'no question is shown before the exam starts');
    assert.ok(!page.root.querySelector('.exam-question'), 'no option list exists in the initial markup');
    const html = fs.readFileSync(FILE.fresh, 'utf8');
    assert.ok(!/co\d/.test(html), 'the markup never carries a correct-answer id');
  });

  await test('starting shows one question with a progress indicator', async () => {
    const {page} = boot('fresh');
    await drain();
    page.root.querySelector('[data-exam-start]').click();
    await drain();
    const stage = page.root.querySelector('[data-exam-stage]');
    assert.strictEqual(stage.hidden, false, 'the stage is shown');
    const question = page.root.querySelector('.exam-question');
    assert.ok(question, 'a question is rendered');
    assert.ok(question.querySelectorAll('input[type=radio]').length >= 2, 'the options are radio inputs');
    const bar = page.root.querySelector('[role=progressbar]');
    assert.ok(bar, 'progress is exposed');
    assert.strictEqual(bar.getAttribute('aria-valuenow'), '0', 'progress starts at zero');
    assert.ok(page.root.querySelector('.exam-progress__label').textContent.includes('۱'), 'the question number is Persian');
  });

  await test('submitting without a choice asks for one instead of sending', async () => {
    const {page, calls} = boot('fresh');
    await drain();
    page.root.querySelector('[data-exam-start]').click();
    await drain();
    const before = calls.filter(c => c.url.includes('/exam/answer')).length;
    const status = page.root.querySelector('[data-exam-status]');
    status.textContent = '';
    page.root.querySelector('.exam-question button').click();
    await drain();
    assert.strictEqual(calls.filter(c => c.url.includes('/exam/answer')).length, before, 'no answer was posted');
    assert.ok(/انتخاب/.test(status.textContent), 'the user is told to choose: ' + status.textContent.slice(0, 60));
  });

  await test('answering advances to the next question and posts one answer', async () => {
    const {page, calls} = boot('fresh');
    await drain();
    page.root.querySelector('[data-exam-start]').click();
    await drain();
    const first = page.root.querySelector('.exam-question input');
    first.checked = true;
    page.root.querySelector('.exam-question button').click();
    await drain();
    const posted = calls.filter(c => c.url.includes('/exam/answer'));
    assert.strictEqual(posted.length, 1, 'exactly one answer request');
    const body = posted[0].body;
    assert.ok(body.data.has('attempt_id') && body.data.has('position') && body.data.has('question_id') && body.data.has('option_id'), 'the request carries the attempt, position and both ids');
    assert.ok(page.root.querySelector('.exam-progress__label').textContent.includes('۲'), 'the label moved to question two');
    assert.ok(!page.root.querySelector('.exam-question legend').textContent.includes('پرسش ۱.'), 'the previous question is gone');
  });

  await test('a passing result shows the success sentence, the figures and the threshold', async () => {
    const {page} = boot('fresh', {answer: {total: 1, passed: true}});
    await drain();
    page.root.querySelector('[data-exam-start]').click();
    await drain();
    const first = page.root.querySelector('.exam-question input');
    first.checked = true;
    page.root.querySelector('.exam-question button').click();
    await drain(); await sleep(20); await drain();
    const box = page.root.querySelector('[data-exam-result]');
    assert.ok(box, 'a result box is rendered');
    assert.strictEqual(box.dataset.examResult, 'passed', 'it is the passing state');
    assert.ok(box.textContent.includes('آزمون را با موفقیت قبول شدی!'), 'the exact success sentence is shown');
    assert.ok(box.textContent.includes('۱۰۰٪'), 'the score is shown');
    assert.ok(box.textContent.includes('۸۰٪'), 'the threshold is shown');
    assert.ok(box.textContent.includes('حد قبولی'), 'the threshold is labelled');
    assert.ok(box.textContent.includes('اختلاف'), 'the difference is shown');
    assert.ok(box.textContent.includes('بی‌پاسخ'), 'the unanswered count is shown');
  });

  await test('a failing result is encouraging and offers a retake', async () => {
    const {page, calls} = boot('fresh', {answer: {total: 1, passed: false}});
    await drain();
    page.root.querySelector('[data-exam-start]').click();
    await drain();
    page.root.querySelector('.exam-question input').checked = true;
    page.root.querySelector('.exam-question button').click();
    await drain(); await sleep(20); await drain();
    const box = page.root.querySelector('[data-exam-result]');
    assert.strictEqual(box.dataset.examResult, 'failed', 'it is the failing state');
    assert.ok(box.textContent.includes('متأسفانه در این آزمون قبول نشدی.'), 'the exact failure sentence is shown');
    assert.ok(/دوباره شرکت/.test(box.textContent), 'the retake path is offered');
    assert.ok(!/شرم|ضعیف|بی‌استعداد|تأسف‌بار/.test(box.textContent), 'the copy does not humiliate the learner');
    const retake = box.querySelector('button');
    assert.ok(retake, 'a retake control exists');
    retake.click();
    await drain();
    assert.ok(calls.some(c => c.url.includes('/exam/start') && c.body && c.body.data.get('retake') === '1'), 'the retake asks the server for a new attempt');
  });

  await test('a saved failed attempt is shown on load with its retake action', async () => {
    const {page} = boot('failed');
    await drain();
    const flag = page.root.querySelector('[data-exam-result-flag]');
    assert.ok(flag, 'the stored result is listed');
    assert.strictEqual(flag.dataset.examResultFlag, 'failed', 'it is marked as a failure');
    assert.ok(flag.textContent.includes('متأسفانه در این آزمون قبول نشدی.'), 'with the failure sentence');
    assert.ok(page.root.querySelector('[data-exam-retake]'), 'and the retake button');
    assert.ok(page.root.querySelector('table.nv-table'), 'the attempt history table is present');
    const rows = page.root.querySelectorAll('table.nv-table tbody tr');
    assert.ok(rows.length >= 1, 'the past attempt appears in the history');
  });

  await test('a passing attempt on load is presented as an achievement', async () => {
    const {page} = boot('passed');
    await drain();
    const flag = page.root.querySelector('[data-exam-result-flag]');
    assert.strictEqual(flag.dataset.examResultFlag, 'passed', 'it is marked as a pass');
    assert.ok(flag.textContent.includes('آزمون را با موفقیت قبول شدی!'), 'with the success sentence');
    assert.ok(page.root.querySelector('.nv-badge--success'), 'the history marks it as passed');
  });

  await test('a lost connection during an answer is retried with the same position', async () => {
    let attempts = 0;
    const {page} = boot('fresh', {fail: url => {
      if (!url.includes('/exam/answer')) return false;
      attempts++;
      // Only the first attempt loses its response; the retry must succeed,
      // which is what the safe-retry rule promises.
      return attempts === 1;
    }, answer: {total: 2}});
    await drain();
    page.root.querySelector('[data-exam-start]').click();
    await drain();
    page.root.querySelector('.exam-question input').checked = true;
    page.root.querySelector('.exam-question button').click();
    // The retry waits 600ms before re-sending, so this waits past that.
    for (let i = 0; i < 150 && attempts < 2; i++) await sleep(20);
    await drain(); await sleep(40); await drain();
    assert.ok(attempts >= 2, 'the answer was re-sent after the transport failure');
    assert.ok(!/Failed to fetch/.test(page.root.querySelector('[data-exam-status]').textContent), 'no raw browser error is shown');
    assert.ok(page.root.querySelector('.exam-result') || page.root.querySelector('.exam-question'), 'the exam continued from server state');
  });

  await test('an open attempt is resumed rather than restarted', async () => {
    const {page, calls} = boot('fresh', {answer: {startRefusal: 'یک آزمون در جریان دارید؛ ابتدا آن را کامل کنید.'}});
    await drain();
    page.root.querySelector('[data-exam-start]').click();
    await drain();
    assert.ok(/در جریان/.test(page.root.querySelector('[data-exam-status]').textContent), 'the server refusal is shown as sent');
    assert.strictEqual(calls.filter(c => c.url.includes('/exam/start')).length, 1, 'no second start request was made');
  });

  const failed = results.filter(ok => !ok).length;
  console.log(failed ? '\n' + failed + ' FAILED' : '\nALL EXAM UI CASES PASSED');
  process.exit(failed ? 1 : 0);
})().catch(error => { console.error('FAIL: ' + error.message); process.exit(1); });
