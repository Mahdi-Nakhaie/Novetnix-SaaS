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
  const root = dom.querySelector('[data-pp-hub]');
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
  return { dom, root, calls, assigned, confirms, alerts };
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
    ok(state.dataset.state === 'idle', 'it starts idle, showing the server\'s own stamp');
    ok(state.textContent.includes('آخرین ویرایش'), 'and that stamp is the server\'s last-edit label', state.textContent);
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
    ok(String(note.querySelector('input[name="revision"]').value) === '2', 'the revision follows the server\'s reply');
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
    ok(note.querySelector('input[name="revision"]').value === '1', 'and the revision is left as it was');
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
    ok(String(task.querySelector('input[name="revision"]').value) === '2', 'so the next save cannot collide');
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
    ok(status.value === 'in_progress', 'the row starts on the status the server rendered', status.value);
    status.value = 'open';
    status.dispatch('change');
    await DRAIN();
    ok(calls.length === 1, 'the status change is posted on its own');
    ok(calls[0].body.get('status') === 'open', 'with the chosen status');
    ok(calls[0].body.get('priority') === 'normal', 'and the untouched priority travels with it');
    ok(calls[0].body.get('due_at') === '2026-12-01', 'as does the deadline', calls[0].body.get('due_at'));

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

  console.log('\n----------------------------------------');
  console.log(`${pass} passed, ${fail} failed`);
  process.exit(fail ? 1 : 0);
})();
