/* Sequential exam client.
 *
 * The server owns the sequence, the locked answers and the result; this file
 * only shows the question it is handed and posts one answer at a time. It
 * never holds a question list, so nothing here can reveal an earlier question
 * or a correct option.
 */
(() => {
  'use strict';
  const root = document.querySelector('[data-exam]');
  if (!root) return;

  const lessonId = Number(root.dataset.examLesson);
  const csrf = root.dataset.examCsrf;
  const stage = root.querySelector('[data-exam-stage]');
  const status = root.querySelector('[data-exam-status]');
  const startButton = root.querySelector('[data-exam-start]');
  const resumeButton = root.querySelector('[data-exam-resume]');
  const retakeButton = root.querySelector('[data-exam-retake]');
  let attemptId = null;
  let submitting = false;
  // The position and question the browser believes it is on. A retry re-sends
  // exactly this, and the server decides whether it was already recorded.
  let pending = null;

  const say = text => { if (status) { status.textContent = text || ''; status.hidden = !text; } };
  const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
  const fa = value => Number(value).toLocaleString('fa-IR');

  async function request(path, fields) {
    const body = new FormData();
    body.append('csrf', csrf);
    for (const [key, value] of Object.entries(fields)) body.append(key, String(value));
    let response;
    try {
      response = await fetch(path, {method: 'POST', body, credentials: 'same-origin', headers: {Accept: 'application/json'}});
    } catch (error) {
      const failure = new Error('ارتباط با سرور برقرار نشد؛ پاسخ شما ارسال نشد. دوباره تلاش کنید.');
      failure.transport = true;
      throw failure;
    }
    const type = response.headers.get('Content-Type') || '';
    if (!type.includes('application/json')) {
      throw new Error('پاسخ سرور خوانده نشد؛ صفحه را دوباره باز کنید.');
    }
    const data = await response.json();
    if (!response.ok) {
      const error = new Error(data.error || 'درخواست انجام نشد.');
      error.status = response.status;
      throw error;
    }
    return data;
  }

  function clearStage() {
    if (stage) { stage.replaceChildren(); stage.hidden = true; }
  }

  function showProgress(attempt) {
    const wrap = document.createElement('div');
    wrap.className = 'exam-progress';
    const label = document.createElement('p');
    label.className = 'exam-progress__label';
    label.textContent = 'پرسش ' + fa(attempt.position + 1) + ' از ' + fa(attempt.total);
    const bar = document.createElement('div');
    bar.className = 'nv-progress';
    bar.setAttribute('role', 'progressbar');
    bar.setAttribute('aria-valuemin', '0');
    bar.setAttribute('aria-valuemax', String(attempt.total));
    bar.setAttribute('aria-valuenow', String(attempt.position));
    bar.setAttribute('aria-label', 'پیشرفت آزمون');
    const fill = document.createElement('span');
    fill.className = 'nv-progress__bar';
    fill.style.width = Math.round((attempt.position / Math.max(1, attempt.total)) * 100) + '%';
    bar.append(fill);
    wrap.append(label, bar);
    return wrap;
  }

  function renderQuestion(attempt) {
    clearStage();
    const question = attempt.question;
    if (!question) { say('پرسشی برای نمایش نیست.'); return; }
    stage.hidden = false;
    stage.append(showProgress(attempt));

    const fieldset = document.createElement('fieldset');
    fieldset.className = 'exam-question';
    const legend = document.createElement('legend');
    legend.className = 'exam-question__prompt';
    legend.textContent = fa(question.number) + '. ' + question.prompt;
    fieldset.append(legend);

    const options = document.createElement('div');
    options.className = 'exam-options';
    const name = 'exam-option-' + question.id;
    question.options.forEach((option, index) => {
      const label = document.createElement('label');
      label.className = 'exam-option';
      const input = document.createElement('input');
      input.type = 'radio';
      input.name = name;
      input.value = option.id;
      input.id = name + '-' + index;
      const text = document.createElement('span');
      text.className = 'exam-option__text';
      text.textContent = option.text;
      label.append(input, text);
      options.append(label);
    });
    fieldset.append(options);

    const submit = document.createElement('button');
    submit.type = 'button';
    submit.className = 'btn btn-primary';
    submit.textContent = question.number === attempt.total ? 'ثبت پاسخ و پایان آزمون' : 'ثبت پاسخ و پرسش بعدی';
    submit.addEventListener('click', () => {
      // Read the group directly rather than through a `:checked` selector: the
      // state is on the inputs themselves and does not depend on selector
      // support, which also keeps this readable in a DOM without CSS.
      const group = Array.from(options.querySelectorAll('input'));
      const chosen = group.find(input => input.checked);
      if (!chosen) {
        say('یک گزینه را انتخاب کنید.');
        if (group[0]) group[0].focus();
        return;
      }
      answer(attempt.position, question.id, chosen.value);
    });

    fieldset.append(submit);
    fieldset.addEventListener('keydown', event => {
      if (event.key === 'Enter' && event.target.tagName === 'INPUT') { event.preventDefault(); submit.click(); }
    });
    stage.append(fieldset);
    const first = options.querySelector('input');
    if (first) first.focus();
    say('');
  }

  async function answer(position, questionId, optionId) {
    if (submitting) return;
    submitting = true;
    pending = {position, questionId, optionId};
    const submit = stage.querySelector('button');
    if (submit) { submit.disabled = true; submit.setAttribute('aria-busy', 'true'); }
    try {
      const data = await request('/exam/answer', {
        attempt_id: attemptId, position, question_id: questionId, option_id: optionId,
      });
      pending = null;
      applyState(data);
    } catch (error) {
      // A lost response is retried with the same position; the server records
      // the answer once and tells us where it really is either way.
      if (error.transport || error.status >= 500) {
        say(error.message + ' پاسخ دوباره ارسال می‌شود؛ پرسش تکرار نمی‌شود.');
        await retryOnce();
      } else {
        // A refusal (already answered, stale position) is authoritative: the
        // server's own state is reloaded rather than guessed at.
        say(error.message);
        if (error.status === 409) await reloadState();
        else if (submit) { submit.disabled = false; submit.removeAttribute('aria-busy'); }
      }
    } finally {
      submitting = false;
    }
  }

  async function retryOnce() {
    if (!pending) return;
    const {position, questionId, optionId} = pending;
    await sleep(600);
    try {
      const data = await request('/exam/answer', {
        attempt_id: attemptId, position, question_id: questionId, option_id: optionId,
      });
      pending = null;
      applyState(data);
    } catch (error) {
      say(error.message + ' پرسش‌های ثبت‌شده محفوظ‌اند؛ صفحه را دوباره باز کنید تا ادامه دهید.');
      await reloadState().catch(() => {});
    }
  }

  async function reloadState() {
    const data = await request('/exam/state', {attempt_id: attemptId});
    applyState(data);
  }

  function applyState(data) {
    // The id comes from the payload, not from a variable set elsewhere: the
    // first answer must already know which attempt it belongs to.
    if (data.attempt && data.attempt.id) attemptId = data.attempt.id;
    if (data.state === 'submitted') { showResult(data.attempt); return; }
    renderQuestion(data.attempt);
  }

  function showResult(result) {
    clearStage();
    attemptId = result.id;
    const box = document.createElement('div');
    box.className = 'exam-result ' + (result.passed ? 'is-passed' : 'is-failed');
    box.setAttribute('data-exam-result', result.passed ? 'passed' : 'failed');

    const heading = document.createElement('h3');
    heading.textContent = result.passed ? 'آزمون را با موفقیت قبول شدی!' : 'متأسفانه در این آزمون قبول نشدی.';
    box.append(heading);

    const facts = document.createElement('dl');
    facts.className = 'exam-result__facts';
    const rows = [
      ['نمرهٔ نهایی', fa(result.score) + '٪'],
      ['پاسخ درست', fa(result.correct) + ' از ' + fa(result.total)],
      ['پاسخ نادرست', fa(result.incorrect)],
      ['بی‌پاسخ', fa(result.unanswered)],
      ['حد قبولی', fa(result.pass_percent) + '٪'],
      ['اختلاف با حد قبولی', (result.difference >= 0 ? '+' : '−') + fa(Math.abs(result.difference)) + ' درصد'],
    ];
    for (const [label, value] of rows) {
      const group = document.createElement('div');
      const dt = document.createElement('dt'); dt.textContent = label;
      const dd = document.createElement('dd'); dd.textContent = value;
      group.append(dt, dd); facts.append(group);
    }
    box.append(facts);

    const note = document.createElement('p');
    note.className = 'exam-result__note';
    note.textContent = result.passed
      ? 'این درس تکمیل شد و جلسهٔ بعد باز می‌شود.'
      : 'این نتیجه ثبت شد. می‌توانی با آماده‌سازی بیشتر دوباره شرکت کنی؛ تلاش‌های قبلی در تاریخچه می‌مانند.';
    box.append(note);

    const action = document.createElement('button');
    action.type = 'button';
    action.className = result.passed ? 'btn btn-primary' : 'btn btn-outline';
    action.textContent = result.passed ? 'ادامهٔ مسیر' : 'شرکت مجدد در آزمون';
    action.addEventListener('click', () => {
      if (result.passed) { location.reload(); return; }
      start(true);
    });
    box.append(action);
    stage.hidden = false;
    stage.append(box);
    say('');
    if (typeof box.scrollIntoView === 'function') box.scrollIntoView({block: 'nearest'});
  }

  async function start(retake) {
    if (submitting) return;
    submitting = true;
    say(retake ? 'در حال آماده‌سازی آزمون تازه…' : 'در حال شروع آزمون…');
    if (startButton) startButton.disabled = true;
    if (resumeButton) resumeButton.disabled = true;
    if (retakeButton) retakeButton.disabled = true;
    try {
      const data = await request('/exam/start', {lesson_id: lessonId, retake: retake ? '1' : '0'});
      applyState(data);
    } catch (error) {
      say(error.message);
      if (startButton) startButton.disabled = false;
      if (resumeButton) resumeButton.disabled = false;
      if (retakeButton) retakeButton.disabled = false;
    } finally {
      submitting = false;
    }
  }

  if (startButton) startButton.addEventListener('click', () => start(false));
  if (resumeButton) resumeButton.addEventListener('click', () => start(false));
  if (retakeButton) retakeButton.addEventListener('click', () => start(true));
})();
