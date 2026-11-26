// Runs the shipped workspace.js against the markup the server actually renders
// for /dashboard/challenges.
//
// Two things are exercised here that cannot be proven by reading CSS:
//   · the challenge filter row (search, three selects, count, empty state, reset)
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
  return {
    dom, root, body, dialog, context,
    cards, visible, select, count, empty, resets,
    search: () => root.querySelector('[data-challenge-search]'),
    message: () => root.querySelector('[data-ws-message]'),
    limit: key => dialog.querySelector('[data-limit-' + key + ']'),
    emitLimit: detail => document.dispatchEvent({ type: 'pn:project-limit', detail }),
    fa: value => Number(value).toLocaleString('fa-IR'),
  };
}

(async () => {
  console.log('challenges — search, filters, count, empty state, reset');
  {
    const page = boot();
    const total = page.cards().length;
    ok(total === 48, 'the page renders all 48 challenges', total);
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
