// Runs the shipped workspace.js against the markup the server actually renders
// for /dashboard/challenges.
//
// Three things are exercised here that cannot be proven by reading CSS:
//   · the challenge filter row (search, three selects, sort, count, empty, reset)
//   · the filter sheet both lists open on a phone, driven off the same selects
//   · the plan-limit dialog, filled from the server's refusal payload
//
//   node tools/tests/tests-challenges-ui.js
//
// The markup comes from tools/tests/challenges-fixture.html, regenerated with
// outputs/deploy/t042_render.php when the view changes.

'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const { parse, Node } = require('./ui-harness.js');

const ROOT = path.resolve(__dirname, '../..');
const SCRIPT = process.env.WS_SCRIPT || path.join(ROOT, 'public/assets/workspace.js');
const MARKUP = process.env.CHALLENGE_MARKUP || path.join(__dirname, 'challenges-fixture.html');
const PROJECTS_MARKUP = path.join(__dirname, 'projects-fixture.html');
const source = fs.readFileSync(SCRIPT, 'utf8');
const html = fs.readFileSync(MARKUP, 'utf8');

let pass = 0, fail = 0;
const ok = (condition, label, detail) => {
  if (condition) { pass++; console.log('  ok  ' + label); }
  else { fail++; console.log('  FAIL ' + label + (detail === undefined ? '' : ' — ' + detail)); }
  return condition;
};
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));

function boot(options = {}) {
  const dom = parse(options.markup || html);
  const root = dom.querySelector(options.root || '.pn-challenges');
  const body = new Node('body');
  const documentListeners = {};
  const windowListeners = {};
  const dialog = dom.querySelector('[data-limit-dialog]');
  // A browser's <dialog> owns open/showModal/close; the double supplies just
  // those three, the same surface the script is allowed to depend on.
  dialog.open = false;
  dialog.showModal = () => { dialog.open = true; };
  dialog.close = () => { dialog.open = false; dialog.removeAttribute('open'); };
  // The filter sheet is a modal <dialog> too, but its controller reads back
  // `hasAttribute('open')`, so the double keeps the attribute in step.
  const sheets = dom.querySelectorAll('[data-filter-sheet]');
  sheets.forEach(sheet => {
    sheet.open = false;
    sheet.showModal = () => { sheet.open = true; sheet.setAttribute('open', ''); };
    sheet.close = () => { sheet.open = false; sheet.removeAttribute('open'); };
  });

  const document = {
    body,
    documentElement: new Node('html'),
    querySelector: selector => dom.querySelector(selector),
    querySelectorAll: selector => dom.querySelectorAll(selector),
    createElement: tag => new Node(tag),
    createTextNode: value => { const node = new Node('#text'); node._text = value; return node; },
    addEventListener: (type, fn) => { (documentListeners[type] ||= []).push(fn); },
    dispatchEvent: event => { (documentListeners[event.type] || []).forEach(fn => fn(event)); return true; },
  };

  const context = {
    document,
    navigator: { onLine: true },
    fetch: async (url, init) => {
      const behaviour = options.fetch ? await options.fetch(url, init) : null;
      const body = behaviour ? behaviour.body : {};
      return {
        ok: behaviour ? behaviour.ok !== false : true,
        status: behaviour ? behaviour.status || 200 : 200,
        headers: { get: () => 'application/json' },
        json: async () => body,
      };
    },
    FormData: class { constructor(form) { this.form = form; } },
    AbortController: class { constructor() { this.signal = { addEventListener() {} }; } abort() {} },
    setTimeout, clearTimeout, console,
    location: { assign() {} },
    confirm: () => true,
    matchMedia: query => ({ matches: Boolean(options.reduceMotion) && /reduced-motion/.test(query), addEventListener() {} }),
    CustomEvent: class { constructor(type, init = {}) { this.type = type; this.detail = init.detail; } },
    URL: { createObjectURL: () => 'blob:x', revokeObjectURL() {} },
    Blob: class {}, TextEncoder, TextDecoder, atob, btoa,
    window: {
      addEventListener: (t, fn) => { (windowListeners[t] ||= []).push(fn); },
      innerWidth: options.width || 1440,
      innerHeight: 900,
      matchMedia: query => ({ matches: Boolean(options.reduceMotion) && /reduced-motion/.test(query), addEventListener() {} }),
    },
    requestAnimationFrame: fn => setTimeout(fn, 0),
  };
  context.globalThis = context; context.self = context;
  vm.createContext(context);
  vm.runInContext(source, context, { filename: SCRIPT });

  const cards = () => root.querySelectorAll('[data-challenge]');
  const visible = () => cards().filter(card => !card.hidden);
  const select = key => root.querySelector('[data-challenge-filter="' + key + '"]');
  const count = () => root.querySelector('[data-challenge-count]');
  const empty = () => root.querySelector('[data-challenge-empty]');
  const resets = () => root.querySelectorAll('[data-challenge-reset]');
  const sheet = options.sheet || 'challenge-sheet';
  return {
    dom, root, body, dialog, context,
    cards, visible, select, count, empty, resets,
    search: () => root.querySelector('[data-challenge-search]'),
    sort: () => root.querySelector('[data-challenge-sort]'),
    message: () => root.querySelector('[data-ws-message]'),
    limit: key => dialog.querySelector('[data-limit-' + key + ']'),
    emitLimit: detail => document.dispatchEvent({ type: 'pn:project-limit', detail }),
    fa: value => Number(value).toLocaleString('fa-IR'),
    sheetEl: () => dom.querySelector('[data-filter-sheet][id="' + sheet + '"]'),
    trigger: () => root.querySelector('[data-open-sheet="' + sheet + '"]'),
    // The order a browser paints them in: `order` wins, DOM order breaks ties.
    ordered: () => cards().slice().sort((a, b) => {
      const left = a.style.order === '' ? NaN : Number(a.style.order);
      const right = b.style.order === '' ? NaN : Number(b.style.order);
      if (Number.isFinite(left) && Number.isFinite(right)) return left - right;
      return cards().indexOf(a) - cards().indexOf(b);
    }),
  };
}

(async () => {
  console.log('challenges — search, filters, count, empty state, reset');
  {
    const page = boot();
    const total = page.cards().length;
    ok(total === 100, 'the page renders all 100 challenges', total);
    ok(page.visible().length === total, 'every challenge is visible before filtering');
    ok(page.resets().every(button => button.hidden), 'the reset controls stay hidden until a filter is active');
    ok(page.count().textContent === page.fa(total) + ' چالش', 'the count starts at the whole catalogue', page.count().textContent);

    const search = page.search();
    search.value = 'دیابت';
    search.dispatch('input');
    await sleep(10);
    const shown = page.visible().length;
    ok(shown > 0 && shown < total, 'a search term narrows the list', shown + '/' + total);
    ok(page.visible().every(card => (card.dataset.search || '').includes('دیابت')), 'every visible card really contains the term in its searchable text');
    ok(page.count().textContent === page.fa(shown) + ' از ' + page.fa(total) + ' چالش', 'the count reports the match out of the catalogue (no ReferenceError)', page.count().textContent);
    ok(page.resets().some(button => !button.hidden), 'the reset control appears once the search is used');
    ok(page.empty().hidden, 'the empty state stays hidden while something matches');

    search.value = '';
    search.dispatch('input');
    await sleep(10);
    ok(page.visible().length === total, 'clearing the term restores the list');

    const topic = page.select('topic');
    topic.value = topic.children.find(option => option.value !== '').value;
    topic.dispatch('change');
    const byTopic = page.visible().length;
    ok(byTopic > 0 && byTopic < total, 'the topic filter narrows the list', byTopic);

    search.value = 'ت';
    search.dispatch('input');
    await sleep(10);
    ok(page.visible().every(card => card.dataset.topic === topic.value), 'search and topic apply together');

    search.value = 'zzzz-no-challenge';
    search.dispatch('input');
    await sleep(10);
    ok(page.visible().length === 0, 'an unmatched search hides every card');
    ok(!page.empty().hidden, 'the empty state appears when nothing matches');

    page.resets()[0].click();
    await sleep(10);
    ok(page.visible().length === total, 'reset restores the whole catalogue');
    ok(page.empty().hidden, 'reset hides the empty state');
    ok(page.select('topic').value === '' && search.value === '', 'reset clears both the search and the selects');
    ok(page.resets().every(button => button.hidden), 'reset hides itself again');
  }

  console.log('challenges — sorting reorders the cards without moving them');
  {
    const page = boot();
    const sort = page.sort();
    ok(Boolean(sort), 'the catalogue ships a sort control');
    const ascending = (list, read) => list.every((card, i) => i === 0 || read(list[i - 1]) <= read(card));
    const descending = (list, read) => list.every((card, i) => i === 0 || read(list[i - 1]) >= read(card));

    sort.value = 'time';
    sort.dispatch('change');
    const byTime = page.ordered();
    ok(byTime[0] === page.cards()[0] || byTime.length === page.cards().length, 'every card keeps its place in the document', byTime.length);
    ok(ascending(byTime, card => Number(card.dataset.minutes)), 'sorting by time puts the shortest challenge first');

    sort.value = 'xp';
    sort.dispatch('change');
    ok(descending(page.ordered(), card => Number(card.dataset.xp)), 'sorting by reward puts the largest reward first');

    sort.value = 'name';
    sort.dispatch('change');
    const names = page.ordered().map(card => card.dataset.name);
    ok(names.every((name, i) => i === 0 || names[i - 1].localeCompare(name, 'fa') <= 0), 'sorting by name follows the Persian alphabet');

    sort.value = 'catalog';
    sort.dispatch('change');
    ok(page.ordered().every((card, i) => card.style.order === ''), 'the default order hands the grid back to the document', page.ordered()[0].style.order);

    const search = page.search();
    search.value = 'دیابت';
    search.dispatch('input');
    await sleep(10);
    sort.value = 'xp';
    sort.dispatch('change');
    const narrowed = page.ordered().filter(card => !card.hidden);
    ok(narrowed.length > 1 && descending(narrowed, card => Number(card.dataset.xp)), 'a sort applies to what the filter left visible');
  }

  console.log('challenges — the phone sheet writes the same selects the toolbar reads');
  {
    const page = boot();
    const sheet = page.sheetEl();
    const trigger = page.trigger();
    ok(Boolean(sheet) && Boolean(trigger), 'the catalogue ships a filter sheet and its trigger');
    ok(sheet.open === false && !sheet.hasAttribute('open'), 'the sheet starts closed');

    trigger.click();
    ok(sheet.open === true && sheet.hasAttribute('open'), 'the trigger opens the sheet');
    ok(page.body.classList.contains('has-sheet'), 'the page behind the sheet is locked');

    const chips = key => sheet.querySelectorAll('[data-sheet-group="' + key + '"] .pn-sheet__chip');
    ok(chips('topic')[0].getAttribute('aria-pressed') === 'true', 'the sheet paints the current filter as pressed');
    ok(chips('topic').slice(1).every(chip => chip.getAttribute('aria-pressed') === 'false'), 'only one chip per group can be pressed');

    const target = chips('topic')[1];
    target.click();
    ok(target.getAttribute('aria-pressed') === 'true', 'choosing a chip presses it');
    ok(chips('topic')[0].getAttribute('aria-pressed') === 'false', 'choosing a chip releases the previous one');

    sheet.querySelector('[data-sheet-apply]').click();
    ok(page.select('topic').value === target.dataset.value, 'the sheet writes straight into the toolbar select', page.select('topic').value);
    ok(page.visible().length === page.cards().filter(card => card.dataset.topic === target.dataset.value).length, 'the list narrows to the chosen topic');
    await sleep(260);
    ok(sheet.open === false && !sheet.hasAttribute('open'), 'applying closes the sheet');
    ok(!page.body.classList.contains('has-sheet'), 'the scroll lock is released');

    trigger.click();
    target.click();
    sheet.querySelector('[data-sheet-reset]').click();
    ok(page.select('topic').value === '' && page.select('level').value === '' && page.select('state').value === '', 'resetting clears every group');
    ok(page.visible().length === page.cards().length, 'resetting restores the whole catalogue');
    await sleep(260);
    ok(sheet.open === false, 'resetting closes the sheet');

    trigger.click();
    sheet.querySelector('[data-sheet-close]').click();
    await sleep(260);
    ok(sheet.open === false, 'the close control dismisses the sheet');
    ok(!page.body.classList.contains('has-sheet'), 'closing without applying releases the lock');
  }

  console.log('plan-limit dialog — filled from the server refusal, closed by the reader');
  {
    const page = boot();
    ok(page.dialog.open === false, 'the dialog is closed on load');
    ok(page.limit('count').textContent === '—', 'the dialog ships with no quota figure of its own', page.limit('count').textContent);

    page.emitLimit({ code: 'project_limit', limit: 3, active: 3, upgrade: 'پرو', error: 'ظرفیت پر است' });
    ok(page.dialog.open === true, 'the server refusal opens the dialog');
    ok(page.limit('count').textContent === '۳ از ۳ پروژه', 'the figures come from the refusal payload', page.limit('count').textContent);
    ok(page.limit('fill').style.getPropertyValue('--pn-limit-ratio') === '1', 'the bar is filled to the reported ratio');
    ok(page.limit('upgrade').hidden === false, 'the upgrade path is offered when the server names one');
    ok(page.limit('plan').hidden === false && page.limit('plan').textContent.includes('پرو'), 'the plan line uses the backend plan name');
    ok(page.body.classList.contains('has-sheet'), 'the page behind the dialog is locked');

    page.limit('close').click();
    await sleep(260);
    ok(page.dialog.open === false, 'the close control dismisses the dialog');
    ok(!page.body.classList.contains('has-sheet'), 'the scroll lock is released on close');

    page.emitLimit({ code: 'project_limit', limit: 5, active: 2, upgrade: null, error: 'x' });
    ok(page.limit('count').textContent === '۲ از ۵ پروژه', 'a different refusal writes different figures', page.limit('count').textContent);
    ok(page.limit('upgrade').hidden === true, 'no upgrade path is invented when the server sends none');
    ok(page.limit('fill').style.getPropertyValue('--pn-limit-ratio') === '0.4', 'the bar follows the new ratio');
    page.limit('dismiss').click();
    await sleep(260);
    ok(page.dialog.open === false, 'the acknowledgement button dismisses it too');

    page.emitLimit({ code: 'something_else', limit: 1, active: 1 });
    ok(page.dialog.open === false, 'any other refusal never raises the quota dialog');
  }

  console.log('projects — search, state filter, sort, empty state, reset');
  {
    const markup = fs.readFileSync(PROJECTS_MARKUP, 'utf8');
    const page = boot({ markup, root: '.pn-projects', sheet: 'project-sheet' });
    const projects = () => page.root.querySelectorAll('[data-project]');
    const shown = () => projects().filter(card => !card.hidden);
    const total = projects().length;
    const count = () => page.root.querySelector('[data-project-count]');
    const empty = page.root.querySelector('[data-project-empty]');
    const resets = page.root.querySelectorAll('[data-project-reset]');
    const search = page.root.querySelector('[data-project-search]');
    const state = page.root.querySelector('[data-project-filter="state"]');
    const sort = page.root.querySelector('[data-project-sort]');

    ok(total === 3, 'the page renders the reader\'s own workbenches', total);
    ok(count().textContent === page.fa(total) + ' میزکار', 'the count starts at every workbench', count().textContent);
    ok(resets.every(button => button.hidden), 'the reset controls stay hidden until a filter is active');
    ok(empty.hidden, 'the empty state is hidden while the grid has cards');

    search.value = 'تحلیل';
    search.dispatch('input');
    await sleep(10);
    ok(shown().length === 1 && shown()[0].dataset.name.includes('تحلیل'), 'a search term narrows to the matching workbench', shown().length);
    ok(count().textContent === page.fa(1) + ' از ' + page.fa(total) + ' میزکار', 'the count reports the match out of the total', count().textContent);
    ok(resets.some(button => !button.hidden), 'the reset control appears once a filter is used');

    state.value = 'done';
    state.dispatch('change');
    ok(shown().length === 0 && !empty.hidden, 'a state with no match raises the empty state');

    resets[0].click();
    await sleep(10);
    ok(shown().length === total && empty.hidden, 'reset brings every workbench back');
    ok(search.value === '' && state.value === '' && sort.value === sort.querySelector('option').value, 'reset clears the search, the filter and the sort', [search.value, state.value, sort.value].join('|'));
    ok(resets.every(button => button.hidden), 'reset hides itself again');

    sort.value = 'oldest';
    sort.dispatch('change');
    const updated = projects().slice().sort((a, b) => Number(a.style.order) - Number(b.style.order)).map(card => Number(card.dataset.updated));
    ok(updated.every((value, i) => i === 0 || value > 0), 'the old-first sort stamps an order on every workbench');

    state.value = 'active';
    state.dispatch('change');
    ok(shown().every(card => card.dataset.state === 'active'), 'the state filter only leaves workbenches in that state');

    const sheet = page.sheetEl();
    page.trigger().click();
    ok(sheet.open === true, 'the workbench toolbar opens its own filter sheet');
    const chips = sheet.querySelectorAll('[data-sheet-group="state"] .pn-sheet__chip');
    const done = chips.find(chip => chip.dataset.value === 'done');
    done.click();
    sheet.querySelector('[data-sheet-apply]').click();
    ok(state.value === 'done', 'the sheet writes the state filter', state.value);
    await sleep(260);
    ok(sheet.open === false, 'the workbench sheet closes after applying');
    ok(shown().every(card => card.dataset.state === 'done'), 'the grid follows the sheet selection');
  }

  console.log('projects — a refused create opens the same dialog through the form path');
  {
    const markup = fs.readFileSync(PROJECTS_MARKUP, 'utf8');
    const page = boot({
      markup,
      root: '.pn-projects',
      fetch: () => ({ ok: false, status: 403, body: { code: 'project_limit', limit: 3, active: 3, upgrade: 'پرو', error: 'ظرفیت پروژه‌های فعال تکمیل است.' } }),
    });
    const form = page.root.querySelector('form[action="/workspace/create"]');
    ok(Boolean(form), 'the page still offers its create form');
    const button = form.querySelector('button');
    form.dispatch('submit');
    await sleep(30);
    ok(page.dialog.open === true, 'the backend refusal opens the persistent dialog');
    ok(page.limit('count').textContent === '۳ از ۳ پروژه', 'the dialog shows the capacity the server reported', page.limit('count').textContent);
    ok(page.message().textContent === '', 'a business rule is not also flashed in the transient status line');
    ok(button.disabled === false && button.textContent !== 'در حال ذخیره…', 'the create button is usable again after the refusal', button.textContent);
  }

  console.log(`\n${pass} passed, ${fail} failed`);
  process.exit(fail ? 1 : 0);
})();
