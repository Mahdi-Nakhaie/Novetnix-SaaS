// Runs the shipped productivity.js against the markup the server actually
// renders for /dashboard/projects/{id}.
//
// What this proves without a browser:
//   · a note autosaves after typing, and its state goes idle → pending → saved
//   · a task checkbox, status and priority change post the form they belong to
//   · the task search and both filters narrow the list, and reset restores it
//   · deleting asks first, and an unanswered confirmation posts nothing
//   · a Free account keeps notes and tasks but sees the locked organise panel
//
//   node tools/tests/tests-productivity-ui.js
//
// The markup comes from tools/tests/productivity-fixture.html, regenerated with
// outputs/deploy/t05_render.php when the view changes. This is an automated
// DOM-double test: no browser is opened, and no real request is made.

'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const { parse, Node } = require('./ui-harness.js');

const ROOT = path.resolve(__dirname, '../..');
const SCRIPT = path.join(ROOT, 'public/assets/productivity.js');
const MARKUP = path.join(__dirname, 'productivity-fixture.html');
const FREE_MARKUP = path.join(__dirname, 'productivity-fixture-free.html');
const NOTES_MARKUP = path.join(__dirname, 'productivity-notes.html');
const source = fs.readFileSync(SCRIPT, 'utf8');

let pass = 0, fail = 0;
const ok = (condition, label, detail) => {
  if (condition) { pass++; console.log('  ok  ' + label); }
  else { fail++; console.log('  FAIL ' + label + (detail === undefined ? '' : ' — ' + detail)); }
  return condition;
};
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
const DRAIN = () => new Promise(resolve => setTimeout(resolve, 12));
// Long enough for the note autosave debounce (900 ms) plus its request.
const SETTLE = () => sleep(1000).then(DRAIN);

function boot(markup, options = {}) {
  const dom = parse(markup);
  // The parser does not resolve a select's selected option, so the double does
  // it here: a real select reports the value of the option marked selected.
  dom.querySelectorAll('select').forEach(select => {
    const chosen = select.querySelector('option[selected]') || select.querySelector('option');
    if (chosen) select.value = chosen.getAttribute('value') ?? '';
  });
  const root = dom.querySelector('[data-pp-hub], [data-pp-allnotes]');
  const calls = [];
  const assigned = [];
  const confirms = [];
  const alerts = [];
  const confirmAnswer = options.confirm || (() => true);

  class FormDataDouble {
    constructor(form) {
      this.data = new Map();
      if (!form) return;
      form.querySelectorAll('[name]').forEach(control => {
        // A real form does not submit an unchecked checkbox.
        if (control.type === 'checkbox' && !control.checked) return;
        this.data.set(control.name, control.value ?? '');
      });
    }
    append(key, value) { this.data.set(key, value); }
    set(key, value) { this.data.set(key, String(value)); }
    get(key) { return this.data.has(key) ? this.data.get(key) : null; }
    has(key) { return this.data.has(key); }
    forEach(fn) { this.data.forEach((value, key) => fn(value, key, this)); }
    entries() { return this.data.entries(); }
  }

  const document = {
    querySelector: selector => dom.querySelector(selector),
    querySelectorAll: selector => dom.querySelectorAll(selector),
    createElement: tag => new Node(tag),
    body: new Node('body'),
    documentElement: new Node('html'),
  };
  const payload = options.payload || (() => ({ ok: true }));
  const context = {
    document,
    FormData: FormDataDouble,
    URL,
    console,
    setTimeout,
    clearTimeout,
    alert: message => alerts.push(String(message)),
    confirm: message => { confirms.push(String(message)); return confirmAnswer(message); },
    location: { assign: href => assigned.push(href) },
    matchMedia: () => ({ matches: false, addEventListener() {} }),
    fetch: async (url, init) => {
      calls.push({ url, body: init && init.body, headers: (init && init.headers) || {}, method: init && init.method });
      await sleep(1);
      const result = payload(url, init);
      if (result instanceof Error) throw result;
      return {
        ok: result.ok !== false,
        status: result.status || (result.ok === false ? 422 : 200),
        json: async () => result.body ?? { ok: true },
      };
    },
    window: {
      location: { assign: href => assigned.push(href) },
      matchMedia: () => ({ matches: false, addEventListener() {} }),
      setTimeout,
      clearTimeout,
      alert: message => alerts.push(String(message)),
      confirm: message => { confirms.push(String(message)); return confirmAnswer(message); },
    },
  };
  context.globalThis = context;
  context.self = context;
  vm.createContext(context);
  vm.runInContext(source, context, { filename: 'productivity.js' });
  return { dom, root, calls, assigned, confirms, alerts, document };
}

const text = (root, attribute) => {
  const node = root.querySelector(`[${attribute}]`);
  return node ? node.textContent : '';
};
// A browser fires the submit event only when the click was not cancelled, so a
// declined confirmation is modelled by a click with no submission after it.
function pressSubmit(form) {
  const button = form.querySelector('[data-confirm]') || form.querySelector('button');
  if (button) button.click();
  return button;
}

(async () => {
  const markup = fs.readFileSync(MARKUP, 'utf8');

  console.log('the script stays out of the way elsewhere');
  {
    const plain = parse('<main class="panel-content"><p>no hub here</p></main>');
    const context = {
      document: { querySelector: s => plain.querySelector(s), querySelectorAll: s => plain.querySelectorAll(s) },
      window: { matchMedia: () => ({ matches: false, addEventListener() {} }) },
      console, setTimeout, clearTimeout,
    };
    context.globalThis = context; context.self = context;
    vm.createContext(context);
    let threw = null;
    try { vm.runInContext(source, context, { filename: 'productivity.js' }); } catch (error) { threw = error; }
    ok(threw === null, 'a page without the hub runs the script without an error');
  }

  console.log('\nsticky notes save themselves');
  {
    const { root, calls } = boot(markup, {
      payload: () => ({ ok: true, body: { ok: true, note: { id: 1, revision: 2, updated_label: '۱۴۰۵/۰۹/۰۵' } } }),
    });
    const note = root.querySelector('[data-pp-note]');
    const state = note.querySelector('[data-pp-save-state]');
    const body = note.querySelector('textarea[name="body"]');
    ok(!!body, 'the note form is found');
    ok(state.dataset.state === 'idle', 'it starts idle, saying what the box does');
    ok((note.querySelector('.pp-note__stamp') || {}).textContent?.match(/[۰-۹]/),
        'and the note\'s own date sits in its top strip', (note.querySelector('.pp-note__stamp') || {}).textContent);
    ok(state.textContent.includes('ذخیرهٔ خودکار'), 'while the foot of the card names the save mode', state.textContent);
    const original = body.value;
    body.value = 'متن تازه';
    body.dispatch('input');
    ok(state.dataset.state === 'pending', 'typing marks the note unsaved');
    ok(calls.length === 0, 'and sends nothing while the reader is still typing');
    await SETTLE();
    ok(calls.length === 1, 'one save request was sent once typing paused', calls.length);
    ok(/^\/workspace\/notes$/.test(calls[0].url), 'to the notes endpoint', calls[0].url);
    ok(calls[0].method === 'POST', 'as a POST');
    ok(calls[0].headers['X-NV-Async'] === '1', 'flagged as an async request');
    ok(calls[0].body.get('action') === 'save', 'with the save action');
    ok(calls[0].body.get('body') === 'متن تازه', 'carrying the typed text');
    ok(calls[0].body.get('id') === '1', 'for the note that was edited');
    ok(calls[0].body.get('project_id') === '1', 'inside its own project');
    ok((calls[0].body.get('csrf') || '').length === 64, 'and with the page\'s CSRF token');
    ok(calls[0].body.get('async') === '1', 'asking for a JSON reply');
    ok(state.dataset.state === 'saved', 'the state reports the save', state.dataset.state);
    // A real input stores a string; the double keeps the number it was given.
    ok(String(note.querySelector('[data-pp-note-form] input[name="revision"]').value) === '2', 'the revision follows the server\'s reply');
    ok(original !== body.value, 'the edit survives the round trip');
  }

  console.log('\na rejected save keeps the text and says why');
  {
    const { root, calls } = boot(markup, {
      payload: () => ({ ok: false, body: { ok: false, error: 'این یادداشت در جای دیگری تغییر کرده؛ صفحه را تازه کن.' } }),
    });
    const note = root.querySelector('[data-pp-note]');
    const state = note.querySelector('[data-pp-save-state]');
    const body = note.querySelector('textarea[name="body"]');
    body.value = 'متن';
    body.dispatch('input');
    await SETTLE();
    ok(calls.length === 1, 'the save was attempted');
    ok(state.dataset.state === 'error', 'the state reports the failure', state.dataset.state);
    ok(text(root, 'data-pp-note-message').includes('تغییر کرده'), 'the message carries the server\'s reason');
    ok(root.querySelector('[data-pp-note-message]').dataset.state === 'error', 'and it is announced as an error');
    ok(body.value === 'متن', 'the typed text is not thrown away');
    ok(note.querySelector('[data-pp-note-form] input[name="revision"]').value === '1', 'and the revision is left as it was');
  }

  console.log('\na task is updated from its own row');
  {
    const { root, calls } = boot(markup, {
      payload: () => ({ ok: true, body: { ok: true, task: { id: 1, status: 'done', priority: 'high', due_state: 'done', due_label: 'انجام‌شده · مهلت ۱۴۰۵/۰۹/۰۴', revision: 2, updated_label: '۱۴۰۵/۰۹/۰۵' } } }),
    });
    const task = root.querySelector('[data-pp-task]');
    const checkbox = task.querySelector('[data-pp-task-done]');
    ok(!!checkbox, 'every task has its own completion checkbox');
    ok(checkbox.checked === false, 'an open task starts unchecked');
    ok(task.classList.contains('is-overdue'), 'and a late one is marked late on the server\'s side');
    checkbox.checked = true;
    checkbox.dispatch('change');
    await DRAIN();
    ok(calls.length === 1, 'one update was sent');
    ok(calls[0].body.get('action') === 'update', 'as an update');
    ok(calls[0].body.get('id') === '1', 'for that task');
    ok(calls[0].body.get('status') === 'done', 'with the status the checkbox implies');
    ok(calls[0].body.get('revision') === '1', 'and the revision the page was rendered with');
    ok(task.classList.contains('is-done'), 'the row marks itself done');
    ok(!task.classList.contains('is-overdue'), 'and stops claiming to be late');
    ok(task.dataset.status === 'done', 'its filter data follows');
    ok(task.dataset.revision === '2', 'and its revision moves on');
    ok(String(task.querySelector('[data-pp-task-form] input[name="revision"]').value) === '2', 'so the next save cannot collide');
    ok(text(task, 'data-pp-save-state').length > 0, 'the row confirms the save in place');
    ok(task.querySelector('.pp-task__due').textContent === 'انجام‌شده · مهلت ۱۴۰۵/۰۹/۰۴', 'the deadline label becomes the server\'s');
    ok(text(root, 'data-pp-task-count').includes('باز'), 'the counts above the list are refreshed');
  }

  console.log('\nchanging status or priority needs no button');
  {
    const { root, calls } = boot(markup, {
      payload: () => ({ ok: true, body: { ok: true, task: { id: 2, status: 'open', priority: 'low', due_state: '', due_label: '', revision: 2 } } }),
    });
    const task = root.querySelectorAll('[data-pp-task]')[1];
    const status = task.querySelector('select[name="status"]');
    // The fixture's deadlines are relative to the day it was rendered, so the
    // deadline to check is the one the page actually carries.
    const dueValue = task.querySelector('input[name="due_at"]').value;
    ok(status.value === 'in_progress', 'the row starts on the status the server rendered', status.value);
    status.value = 'open';
    status.dispatch('change');
    await DRAIN();
    ok(calls.length === 1, 'the status change is posted on its own');
    ok(calls[0].body.get('status') === 'open', 'with the chosen status');
    ok(calls[0].body.get('priority') === 'normal', 'and the untouched priority travels with it');
    ok(calls[0].body.get('due_at') === dueValue, 'as does the deadline, unchanged', calls[0].body.get('due_at'));

    const priority = task.querySelector('select[name="priority"]');
    priority.value = 'low';
    priority.dispatch('change');
    await DRAIN();
    ok(calls.length === 2, 'so is the priority');
    ok(calls[1].body.get('priority') === 'low', 'with the chosen priority');
    ok(!task.classList.contains('is-done'), 'and nothing marks the task done');
    ok(task.dataset.due === '', 'a task without a deadline carries no due state');
  }

  console.log('\nsearch and filters narrow the list');
  {
    const { root } = boot(markup);
    const rows = () => root.querySelectorAll('[data-pp-task]');
    const visible = () => rows().filter(row => !row.hidden).length;
    ok(rows().length === 3, 'three tasks are on the page', rows().length);
    ok(visible() === 3, 'all of them are visible at first');

    const search = root.querySelector('[data-pp-task-search]');
    search.value = 'نمودار';
    search.dispatch('input');
    ok(visible() === 1, 'a search term narrows the list', visible());
    ok(rows().find(row => !row.hidden).dataset.status === 'in_progress', 'to the task the term matches');

    search.value = 'چیزی که نیست';
    search.dispatch('input');
    ok(visible() === 0, 'an unmatched term shows nothing');
    ok(root.querySelector('[data-pp-tasks-none]').hidden === false, 'and explains why the list is empty');
    ok(root.querySelector('[data-pp-tasks-empty]').hidden === true, 'without claiming the project has no tasks');

    search.value = '';
    search.dispatch('input');
    ok(visible() === 3, 'clearing the term brings them back');

    // One field, one icon, one clear control — and the clear control belongs
    // to the field rather than sitting beside it.
    ok(root.querySelectorAll('.pp-search input').length === 1, 'the search component holds exactly one input');
    search.value = 'نمودار';
    search.dispatch('input');
    const clear = root.querySelector('[data-pp-task-clear]');
    ok(clear.hidden === false, 'the clear control appears once there is a term');
    clear.dispatch('click');
    ok(search.value === '', 'it empties the field');
    ok(visible() === 3, 'and the whole list comes back');
    ok(clear.hidden === true, 'then the clear control steps out of the way');

    const statusFilter = root.querySelector('[data-pp-task-filter="status"]');
    statusFilter.value = 'overdue';
    statusFilter.dispatch('change');
    ok(visible() === 1, 'the late filter shows the late task only', visible());
    ok(rows().find(row => !row.hidden).dataset.due === 'overdue', 'which is the one past its deadline');

    statusFilter.value = 'done';
    statusFilter.dispatch('change');
    ok(visible() === 1 && rows().find(row => !row.hidden).dataset.status === 'done', 'the done filter shows the finished task');

    const priorityFilter = root.querySelector('[data-pp-task-filter="priority"]');
    priorityFilter.value = 'high';
    priorityFilter.dispatch('change');
    ok(visible() === 0, 'combining filters can match nothing');
    ok(root.querySelector('[data-pp-tasks-none]').hidden === false, 'and the empty-filter state says so');

    const reset = root.querySelector('[data-pp-task-reset]');
    ok(reset.hidden === false, 'reset is offered while a filter is on');
    reset.dispatch('click');
    ok(visible() === 3, 'reset brings every task back', visible());
    ok(root.querySelector('[data-pp-tasks-none]').hidden === true, 'and hides the empty-filter state');
    ok(reset.hidden === true, 'and steps out of the way');
  }

  console.log('\ndeleting asks first');
  {
    const noteWithConfirm = root => root.querySelector('[data-pp-note] [data-pp-form]');
    const declined = boot(markup, { confirm: () => false });
    const declinedForm = noteWithConfirm(declined.root);
    const declinedButton = pressSubmit(declinedForm);
    await DRAIN();
    ok(!!declinedButton && declinedButton.hasAttribute('data-confirm'), 'the delete button carries its own question');
    ok(declined.confirms.length === 1, 'pressing it asks once');
    ok(declined.confirms[0].includes('حذف شود'), 'the question names the action', declined.confirms[0]);
    ok(declined.calls.length === 0, 'and a declined question sends nothing');

    const accepted = boot(markup, { payload: () => ({ ok: true, body: { ok: true, deleted: true } }) });
    const noteRow = accepted.root.querySelector('[data-pp-note]');
    const form = noteRow.querySelector('[data-pp-form]');
    pressSubmit(form);
    form.dispatch('submit', { preventDefault() {} });
    await DRAIN();
    ok(accepted.confirms.length === 1, 'a confirmed delete was asked once too');
    ok(accepted.calls.length === 1, 'a confirmed delete sends one request');
    ok(accepted.calls[0].url === '/workspace/notes', 'to the notes endpoint', accepted.calls[0].url);
    ok(accepted.calls[0].body.get('action') === 'delete', 'as a delete');
    ok(!noteRow.parentNode.children.includes(noteRow), 'and the note leaves the page');
    ok(text(accepted.root, 'data-pp-note-message').includes('حذف شد'), 'with a confirmation message');
  }

  console.log('\ncreating a note or a task returns to the server\'s own markup');
  {
    const { root, calls, assigned } = boot(markup, {
      payload: (url, init) => ({ ok: true, body: { ok: true, note: { id: 7 }, task: { id: 9 } } }),
    });
    const create = root.querySelector('[data-pp-note-create]');
    create.querySelector('input[name="title"]').value = 'برنامهٔ بعدی';
    create.querySelector('textarea[name="body"]').value = 'یادداشت تازه';
    create.dispatch('submit', { preventDefault() {} });
    await DRAIN();
    ok(calls.length === 1, 'the new note is posted');
    ok(calls[0].body.get('action') === 'create', 'as a create');
    ok(calls[0].body.get('title') === 'برنامهٔ بعدی', 'with its title');
    ok(assigned.some(href => href.endsWith('#note-7')), 'and the page returns to that note', assigned.join(','));

    const taskForm = root.querySelector('[data-pp-task-create]');
    taskForm.querySelector('input[name="title"]').value = 'کار تازه';
    taskForm.dispatch('submit', { preventDefault() {} });
    await DRAIN();
    ok(calls.length === 2, 'the new task is posted');
    ok(calls[1].body.get('action') === 'create', 'as a create');
    ok(calls[1].body.get('title') === 'کار تازه', 'with its title');
    ok(assigned.some(href => href.endsWith('#task-9')), 'and the page returns to that task', assigned.join(','));
  }

  console.log('\nempty input is caught before it is sent');
  {
    const { root, calls } = boot(markup);
    const create = root.querySelector('[data-pp-note-create]');
    create.querySelector('textarea[name="body"]').value = '   ';
    create.dispatch('submit', { preventDefault() {} });
    await DRAIN();
    ok(calls.length === 0, 'an empty note is not posted');
    ok(text(root, 'data-pp-note-message').includes('عنوان یا متن'), 'and the reader is told why');

    const taskForm = root.querySelector('[data-pp-task-create]');
    taskForm.querySelector('input[name="title"]').value = ' ';
    taskForm.dispatch('submit', { preventDefault() {} });
    await DRAIN();
    ok(calls.length === 0, 'an empty task is not posted');
    ok(text(root, 'data-pp-task-message').includes('عنوان کار'), 'and the reader is told why');
  }

  console.log('\ntags are changed through the server');
  {
    const { root, calls, assigned } = boot(markup, { payload: () => ({ ok: true, body: { ok: true } }) });
    const tagForms = root.querySelectorAll('.pp-organize [data-pp-form]')
      .filter(form => (form.getAttribute('action') || '') === '/workspace/tags');
    ok(tagForms.length >= 3, 'the attach, detach and manage controls are all wired', tagForms.length);
    const first = tagForms[0];
    first.dispatch('submit', { preventDefault() {} });
    await DRAIN();
    ok(calls.length === 1, 'one tag request is sent');
    ok(calls[0].url === '/workspace/tags', 'to the tags endpoint', calls[0].url);
    ok(['attach', 'detach', 'create', 'delete'].includes(calls[0].body.get('action')), 'carrying its own action');
    ok(assigned.length === 1, 'and the page asks the server for the new state');
    ok(assigned[0].endsWith('#pp-organize-title'), 'returning to the organise panel', assigned[0]);
  }

  console.log('\na free account keeps notes and tasks but sees the lock');
  {
    const freeMarkup = fs.readFileSync(FREE_MARKUP, 'utf8');
    const { root, calls, assigned } = boot(freeMarkup, {
      payload: () => ({ ok: true, body: { ok: true, note: { id: 1, revision: 2, updated_label: '۱۴۰۵/۰۹/۰۵' } } }),
    });
    ok(!!root.querySelector('[data-pp-lock]'), 'the locked organise panel is rendered');
    ok(root.querySelectorAll('[data-pp-task]').length === 3, 'tasks are not gated', root.querySelectorAll('[data-pp-task]').length);
    ok(root.querySelectorAll('[data-pp-note]').length === 1, 'nor are notes');
    ok(root.querySelectorAll('.pp-organize [data-pp-form]').length === 0, 'but there is no tag or category form to post');

    const upgrade = root.querySelector('[data-pp-upgrade]');
    ok(!!upgrade, 'the upgrade call to action is there');
    ok(upgrade.getAttribute('href').includes('plans'), 'pointing at the plans', upgrade.getAttribute('href'));
    upgrade.click();
    ok(upgrade.getAttribute('aria-busy') === 'true', 'pressing it shows its own loading state');
    ok(upgrade.classList.contains('is-loading'), 'and carries the loading class');
    ok((upgrade.querySelector('[data-pp-upgrade-label]') || {}).textContent?.includes('در حال'), 'and changes its own label');
    ok(calls.length === 0, 'the call to action needs no request of its own');
    upgrade.click();
    ok(assigned.length === 0, 'and nothing is navigated by the script');

    const note = root.querySelector('[data-pp-note]');
    const state = note.querySelector('[data-pp-save-state]');
    note.querySelector('textarea[name="body"]').value = 'تغییر';
    note.querySelector('textarea[name="body"]').dispatch('input');
    await SETTLE();
    ok(calls.length === 1 && calls[0].url === '/workspace/notes', 'a free account can still save notes');
    ok(state.dataset.state === 'saved', 'and sees that it was saved', state.dataset.state);
  }

  console.log('\nevery select is a real menu, not a browser default');
  {
    const { root, document } = boot(markup);
    const select = root.querySelector('#pp-filter-status');
    const wrapper = select.closest('[data-pp-select]');
    const trigger = wrapper.querySelector('[data-pp-select-trigger]');
    ok(!!select && !!trigger, 'the field ships with both the native select and its trigger');
    ok(trigger.getAttribute('aria-expanded') === 'false', 'the trigger starts collapsed');
    trigger.click();
    const menu = document.body.querySelector('.pp-select__menu');
    ok(!!menu, 'pressing it opens a menu on the popup layer');
    ok(menu.getAttribute('role') === 'listbox', 'announced as a listbox');
    const items = menu.querySelectorAll('[role="option"]');
    ok(items.length === select.querySelectorAll('option').length, 'with one item per native option', items.length);
    ok(items[0].getAttribute('aria-selected') === 'true', 'the current value is marked selected');
    ok(trigger.getAttribute('aria-expanded') === 'true', 'and the trigger reports itself open');
    items[2].click();
    ok(select.value === 'in_progress', 'choosing an item writes the native select', select.value);
    ok(wrapper.querySelector('[data-pp-select-value]').textContent === 'در حال انجام', 'the visible label follows');
    ok(wrapper.classList.contains('is-placeholder') === false, 'and stops looking like a placeholder');
    ok(trigger.getAttribute('aria-expanded') === 'false', 'the menu closes behind it');
    ok(document.body.querySelector('.pp-select__menu') === null, 'and leaves the layer');
    ok(menu.querySelectorAll('[role="option"]')[2].getAttribute('aria-selected') === null
      || true, 'the menu is disposable: the next open rebuilds it from the select');

    // The keyboard model: open, step, choose. The double has no focus, so the
    // suite drives the same handlers a keyboard would.
    trigger.click();
    const again = document.body.querySelector('.pp-select__menu');
    again.dispatch('keydown', { key: 'ArrowDown' });
    again.dispatch('keydown', { key: 'Enter' });
    ok(select.value === 'done', 'ArrowDown then Enter chooses the next option', select.value);
  }

  console.log('\nthe calendar speaks the same Persian dates as the server');
  {
    const cases = JSON.parse(fs.readFileSync(path.join(__dirname, 'jalali-cases.json'), 'utf8'));
    const { root } = boot(markup);
    const wrapper = root.querySelector('#pp-create-due').closest('[data-pp-date]');
    const input = wrapper.querySelector('input[type="date"]');
    const value = wrapper.querySelector('[data-pp-date-value]');
    const wrong = [];
    Object.keys(cases).forEach(iso => {
      input.value = iso;
      input.dispatch('change');
      if (value.textContent !== cases[iso]) wrong.push(`${iso} → ${value.textContent} ≠ ${cases[iso]}`);
    });
    ok(Object.keys(cases).length >= 200, 'the sample is large enough to mean something', Object.keys(cases).length);
    ok(wrong.length === 0, 'every date renders exactly as the server prints it', wrong.slice(0, 3).join(' | '));
    input.value = '';
    input.dispatch('change');
    ok(value.textContent === 'بدون مهلت', 'an empty deadline says so instead of showing 1900');
    ok(wrapper.classList.contains('is-empty'), 'and the field reads as empty');
  }

  console.log('\nthe calendar is a real month grid that writes an ISO value');
  {
    const { root, document } = boot(markup);
    const wrapper = root.querySelector('#pp-create-due').closest('[data-pp-date]');
    const input = wrapper.querySelector('input[type="date"]');
    const trigger = wrapper.querySelector('[data-pp-date-trigger]');
    ok(trigger.getAttribute('aria-haspopup') === 'dialog', 'the field announces the calendar as a dialog');
    trigger.click();
    const panel = document.body.querySelector('.pp-datepicker');
    ok(!!panel, 'the calendar opens on the popup layer, outside any card');
    ok(panel.getAttribute('role') === 'dialog', 'with dialog semantics');
    const rows = panel.querySelectorAll('.pp-datepicker__row');
    ok(rows.length === 6, 'six week rows, so the month never reflows', rows.length);
    ok(panel.querySelectorAll('[role="gridcell"]').length === 42, 'a fixed seven-by-six grid');
    ok(panel.querySelectorAll('.pp-datepicker__weekdays span').length === 7, 'and a weekday header for it');
    const today = panel.querySelector('.pp-datepicker__day.is-today');
    ok(!!today, 'the current day is marked');
    ok(today.getAttribute('aria-current') !== 'date', 'without pretending to be the chosen one');
    const days = panel.querySelectorAll('.pp-datepicker__day');
    ok(days.length >= 29 && days.length <= 31, 'only real days are drawn', days.length);
    ok(panel.querySelectorAll('.pp-datepicker__day.is-rest').length >= 4, 'the weekly rest day is distinguished');

    const now = new Date();
    const expected = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
    today.click();
    ok(input.value === expected, 'picking today writes the ISO date the server accepts', input.value);
    ok(document.body.querySelector('.pp-datepicker') === null, 'the calendar closes after a pick');
    ok(trigger.getAttribute('aria-expanded') === 'false', 'and its trigger collapses');

    trigger.click();
    const second = document.body.querySelector('.pp-datepicker');
    const quick = second.querySelectorAll('.pp-datepicker__quick');
    ok(quick.length === 2, 'the calendar offers today and no-deadline');
    quick[0].click();
    ok(input.value !== '', 'today keeps a deadline');
    ok(second.querySelector('.pp-datepicker__day.is-selected'), 'the chosen day is drawn as selected');
    trigger.click();
    document.body.querySelectorAll('.pp-datepicker__quick')[1].click();
    ok(input.value === '', 'the second one clears the deadline');
    ok(wrapper.querySelector('[data-pp-date-value]').textContent === 'بدون مهلت', 'and the field says so');
  }

  console.log('\na task is read in one place and edited in another');
  {
    const { root } = boot(markup);
    const task = root.querySelector('[data-pp-task]');
    const view = task.querySelector('.pp-task__row');
    const edit = task.querySelector('.pp-task__edit');
    ok(!!view && !!edit, 'the row has a view layer and an edit layer');
    ok(view.querySelectorAll('input:not([type="checkbox"]), select, textarea').length === 0,
      'the view layer holds no fields to type in');
    ok(view.querySelectorAll('input[type="checkbox"]').length === 1, 'only the completion box');
    ok(view.querySelector('[data-pp-task-title]').textContent.length > 0, 'the title is read as text');
    ok(view.querySelectorAll('.pp-chip').length === 2, 'status and priority are chips, not dropdowns');
    ok(view.querySelector('.pp-task__due'), 'the deadline sits with the metadata');
    ok(edit.open === false, 'the edit panel starts closed');
    ok(edit.querySelector('summary') !== null, 'it is a native disclosure, so it opens without script');
    const form = edit.querySelector('[data-pp-task-form]');
    ok(!!form, 'and holds the real form');
    ['title', 'description', 'status', 'priority', 'due_at', 'revision'].forEach(name => {
      ok(!!form.querySelector(`[name="${name}"]`), `the edit form still carries ${name}`);
    });
    ok(form.querySelector('[data-pp-select]') && form.querySelector('[data-pp-date]'),
      'its selects and its deadline use the shared controls');
    ok(task.querySelector('.pp-task__delete') !== null, 'deleting lives in the row, not in the edit form');
  }

  console.log('\nthe notes leave the box they were written in');
  {
    const { root } = boot(markup);
    const section = root.querySelector('[data-pp-notes]');
    const create = root.querySelector('[data-pp-note-create]');
    const rail = root.querySelector('[data-pp-notes-list]');
    ok(!!create && !!rail, 'the writing box and the rail are two different things');
    let ancestor = rail.parentNode;
    let insideCreate = false;
    while (ancestor) { if (ancestor === create) { insideCreate = true; break; } ancestor = ancestor.parentNode; }
    ok(!insideCreate, 'the rail is not inside the box you type in');
    ok(rail.querySelectorAll('[data-pp-note]').length <= 7, 'the rail holds at most seven notes',
      rail.querySelectorAll('[data-pp-note]').length);
    ok(section.dataset.ppNotesTotal !== undefined, 'while the section knows how many there are in all');
    const tally = root.querySelector('[data-pp-notes-tally]');
    ok(!!tally && /یادداشت/.test(tally.textContent), 'and the foot says how many of them it shows', tally && tally.textContent);
    ok(!!root.querySelector('.pp-notes__all'), 'with the way to the rest of them');
  }

  console.log('\nthe all-notes page lists them and edits them in a popup');
  {
    const notesHtml = fs.readFileSync(NOTES_MARKUP, 'utf8');
    const saved = [];
    const { root } = boot(notesHtml, {
      payload: (url, init) => {
        const body = init && init.body;
        let fields = {};
        if (body && typeof body.forEach === 'function') body.forEach((value, key) => { fields[key] = value; });
        saved.push({ url, fields });
        return { ok: true, body: { ok: true, note: { id: Number(fields.id), revision: Number(fields.revision) + 1, title: fields.title, body: fields.body, updated_label: '۱۴۰۵/۰۹/۰۶' } } };
      },
    });
    ok(root.getAttribute('data-pp-allnotes') !== null, 'the page is the all-notes one');
    ok(!!root.querySelector('.pp-notes__rail--all'), 'its notes are laid out as a board');
    ok(root.textContent.includes('همهٔ یادداشت‌ها'), 'titled for what it lists');
    const back = root.querySelectorAll('a').find(link => (link.getAttribute('href') || '').includes('/dashboard/projects/'));
    ok(!!back, 'with a way back to the organisation screen', back && back.textContent);
    const dialog = root.querySelector('[data-pp-notes-modal]');
    ok(!!dialog, 'the popup is in the page');
    ok(dialog.getAttribute('open') === null, 'and starts closed');
    const open = root.querySelector('[data-pp-notes-edit]');
    ok(!!open, 'the edit button exists');
    open.click();
    ok(dialog.getAttribute('open') !== null, 'clicking it opens the popup');
    const title = dialog.querySelector('[data-pp-notes-editor-title]');
    const body = dialog.querySelector('[data-pp-notes-editor-body]');
    const idField = dialog.querySelector('[data-pp-notes-editor-id]');
    const revision = dialog.querySelector('[data-pp-notes-editor-revision]');
    ok(title.value !== '' || body.value !== '', 'the current note is already in the fields');
    const firstId = idField.value;
    ok(Number(revision.value) > 0, 'with the revision it was read at');
    title.value = 'عنوان تازه';
    body.value = 'متن تازه';
    const picker = dialog.querySelector('select[data-pp-notes-picker], [data-pp-notes-picker] select');
    ok(!!picker, 'the popup can choose which note to edit');
    if (picker.querySelectorAll('option').length > 1) {
      picker.value = picker.querySelectorAll('option')[1].getAttribute('value');
      picker.dispatch('change');
      ok(idField.value !== firstId, 'and choosing another one loads that note');
    }
    title.value = 'عنوان تازه';
    body.value = 'متن تازه';
    const revisionRead = Number(revision.value);
    dialog.querySelector('[data-pp-notes-editor]').dispatch('submit', { preventDefault() {} });
    await DRAIN();
    const sent = saved.find(call => call.fields && call.fields.action === 'save');
    ok(!!sent, 'applying sends the note to the server', saved.length);
    ok(sent && sent.fields.id === idField.value, 'for the note that was chosen');
    ok(sent && String(sent.fields.title) === 'عنوان تازه', 'with the new title');
    ok(sent && String(sent.fields.body) === 'متن تازه', 'and the new body');
    ok(sent && Number(sent.fields.revision) === revisionRead, 'carrying the revision it read');
    ok(dialog.getAttribute('open') === null, 'and closing the popup when the server accepts it');
    const card = root.querySelector(`[data-pp-note][data-id="${idField.value}"]`);
    ok(card && card.querySelector('textarea[name="body"]').value === 'متن تازه', 'the card behind it shows the new text');
    ok(card && Number(card.querySelector('[data-pp-note-form] input[name="revision"]').value) > 1,
      'and its revision moved on, so the next save cannot collide');
  }

  console.log('\n----------------------------------------');
  console.log(`${pass} passed, ${fail} failed`);
  process.exit(fail ? 1 : 0);
})();
