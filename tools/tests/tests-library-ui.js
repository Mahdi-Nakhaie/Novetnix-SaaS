// Runs the shipped library.js against the markup the server actually renders.
//
// The filter row, the mobile sheet and the save button are all driven by the
// same script, so this exercises the real code against real card data with a
// stubbed network: what a browser would do to this DOM, without a browser.
//
//   node tools/tests/tests-library-ui.js
//
// The markup comes from fixture-library-html.php; regenerate it when the view
// changes (it is committed so the test needs nothing but Node).

'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const { parse, Node } = require('./ui-harness.js');

const ROOT = path.resolve(__dirname, '../..');
const SCRIPT = process.env.LIBRARY_SCRIPT || path.join(ROOT, 'public/assets/library.js');
const MARKUP = process.env.LIBRARY_MARKUP || path.join(__dirname, 'library-fixture.html');
const source = fs.readFileSync(SCRIPT, 'utf8');
const html = fs.readFileSync(MARKUP, 'utf8');

let pass = 0, fail = 0;
const ok = (condition, label, detail) => {
  if (condition) { pass++; console.log('  ok  ' + label); }
  else { fail++; console.log('  FAIL ' + label + (detail === undefined ? '' : ' — ' + detail)); }
  return condition;
};
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));

// Same normalisation the script uses, written independently so the expectation
// is not borrowed from the code under test.
const norm = value => (value || '').toString().trim().toLowerCase();

function boot(options = {}) {
  const dom = parse(html);
  const root = dom.querySelector('[data-library]');
  const body = new Node('body');
  const documentElement = new Node('html');
  const timeouts = [];
  const requests = [];
  const navigations = [];
  const events = [];
  const focusLog = [];
  let hanging = null;

  // The dialog is a native modal in a browser; here its two methods are the
  // only thing the double has to supply.
  const sheet = root.querySelector('[data-library-sheet]');
  sheet.showModal = () => sheet.setAttribute('open', '');
  sheet.close = () => sheet.removeAttribute('open');
  root.querySelectorAll('[data-library-open-sheet], [data-library-sheet-close]').forEach(node => {
    const original = node.focus.bind(node);
    node.focus = () => { focusLog.push(node); original(); };
  });

  class AbortController {
    constructor() {
      const callbacks = [];
      this.aborted = false;
      this.signal = { addEventListener: (type, cb) => { if (type === 'abort') callbacks.push(cb); } };
      this.abort = () => { this.aborted = true; callbacks.forEach(cb => cb()); };
    }
  }

  const textNode = value => { const node = new Node('#text'); node.textContent = value; return node; };

  async function fetch(url, init) {
    requests.push({ url, init });
    const behaviour = options.fetch ? await options.fetch(url, init, requests) : { body: { id: 77, index: 0, saved: true, revision: 1 } };
    if (behaviour && behaviour.hang) {
      hanging = { init };
      return new Promise((resolve, reject) => {
        if (init && init.signal) init.signal.addEventListener('abort', () => reject(new Error('aborted')));
      });
    }
    if (behaviour && behaviour.reject) throw new TypeError('Failed to fetch');
    return {
      ok: behaviour.ok !== false,
      status: behaviour.status || 200,
      headers: { get: () => behaviour.type || 'application/json' },
      json: async () => behaviour.body,
    };
  }

  const context = {
    document: {
      body,
      documentElement,
      querySelector: selector => dom.querySelector(selector),
      querySelectorAll: selector => dom.querySelectorAll(selector),
      createElement: tag => new Node(tag),
      createTextNode: textNode,
      // The quota dialog lives in the workspace script, which listens on the
      // document; the library only has to report the refusal to it.
      dispatchEvent: event => { events.push(event); return true; },
    },
    CustomEvent: class { constructor(type, init = {}) { this.type = type; this.detail = init.detail; } },
    navigator: { onLine: options.onLine !== false },
    fetch,
    FormData: class { constructor(form) { this.form = form; this.data = new Map(); } },
    AbortController,
    setTimeout: (fn, ms) => {
      if (ms === 25000) { timeouts.push(fn); return 0; }
      return setTimeout(fn, ms);
    },
    clearTimeout: id => { if (id) clearTimeout(id); },
    console,
    location: { assign: url => navigations.push(url) },
    matchMedia: query => ({ matches: Boolean(options.reduceMotion) && /reduced-motion/.test(query), addEventListener() {} }),
    window: { matchMedia: query => ({ matches: Boolean(options.reduceMotion), addEventListener() {} }), innerWidth: options.width || 390 },
    requestAnimationFrame: fn => setTimeout(fn, 0),
  };
  context.globalThis = context; context.self = context;
  vm.createContext(context);
  vm.runInContext(source, context, { filename: SCRIPT });

  const hook = name => root.querySelector('[data-library-' + name + ']');
  const hooks = name => root.querySelectorAll('[data-library-' + name + ']');
  const cards = () => root.querySelectorAll('[data-library-card]');
  const visible = () => cards().filter(card => !card.hidden);
  const select = key => root.querySelector('[data-library-filter="' + key + '"]');
  const message = () => root.querySelector('[data-library-message]');
  // The library head no longer carries a counter; this proves it stays gone.
  const count = () => root.querySelector('[data-library-count]');
  const chips = key => root.querySelectorAll('[data-library-sheet-group="' + key + '"] .pn-sheet__chip');
  const saveForm = card => card.querySelector('form[data-library-action]');
  return {
    dom, root, body, sheet, requests, navigations, events, focusLog, timeouts,
    hook, hooks, cards, visible, select, message, count, chips, saveForm,
    open: () => root.querySelector('[data-library-open-sheet]').click(),
    // The real page delegates chip clicks to the group, so the click is
    // dispatched where a bubbling browser click would end up.
    tapChip: chip => chip.parentNode.dispatch('click', { target: chip }),
    fireTimeout: () => timeouts.forEach(fn => fn()),
    hangingSignal: () => hanging,
  };
}

const fuzzy = (term, query) => query === '' || (term || '').includes(query);
function expected(cards, title, category, level) {
  return cards.filter(card => {
    let match = fuzzy(card.dataset.search, norm(title));
    if (category !== '') match = match && norm(card.dataset.category) === norm(category);
    if (level !== '') match = match && norm(card.dataset.level) === norm(level);
    return match;
  }).length;
}

(async () => {
  console.log('filters — search, category, difficulty, combined, reset, empty state');
  {
    const page = boot();
    const cards = page.cards();
    ok(cards.length === 48, 'the page renders all 48 catalogue projects', cards.length);
    ok(page.visible().length === 48 && page.hook('empty').hidden, 'every project is visible before filtering');
    ok(page.hooks('reset').every(button => button.hidden), 'the reset control stays hidden until a filter is active');

    const search = page.hook('search');
    search.value = 'دیابت';
    search.dispatch('input');
    await sleep(10);
    const byTitle = expected(cards, 'دیابت', '', '');
    ok(page.visible().length === byTitle && byTitle > 0, 'a search term narrows the list to matching projects', page.visible().length + '/' + byTitle);
    ok(page.count() === null, 'the library head carries no "x of y" counter');
    ok(page.hooks('reset').some(button => !button.hidden), 'the reset control appears once the search is used');

    search.value = '';
    search.dispatch('input');
    await sleep(10);
    page.select('category').value = 'Machine Learning';
    page.select('category').dispatch('change');
    const byCategory = expected(cards, '', 'Machine Learning', '');
    ok(page.visible().length === byCategory && byCategory === 12, 'the category filter shows only that category', page.visible().length);

    page.select('level').value = 'متوسط';
    page.select('level').dispatch('change');
    const both = expected(cards, '', 'Machine Learning', 'متوسط');
    ok(page.visible().length === both && both === 7, 'category and difficulty apply together', page.visible().length);
    ok(page.hooks('topic').some(link => link.getAttribute('aria-current') === 'page'), 'the category navigation follows the active category');

    search.value = 'دیابت';
    search.dispatch('input');
    await sleep(10);
    const mixed = expected(cards, 'دیابت', 'Machine Learning', 'متوسط');
    ok(page.visible().length === mixed && mixed === 2, 'search works together with both filters', page.visible().length);

    search.value = 'zzzz-no-project';
    search.dispatch('input');
    await sleep(10);
    ok(page.visible().length === 0, 'an unmatched search hides every card');
    ok(!page.hook('empty').hidden, 'the empty state appears when nothing matches');

    page.hooks('reset')[0].click();
    await sleep(10);
    ok(page.visible().length === 48, 'reset restores the whole catalogue');
    ok(page.hook('empty').hidden, 'reset hides the empty state');
    ok(page.select('category').value === '' && page.select('level').value === '', 'reset clears both filters');
    ok(search.value === '', 'reset clears the search field');
  }

  console.log('sheet — open, draft, apply, close, Escape, overlay, scroll lock');
  {
    const page = boot();
    ok(page.body.classList.contains('has-sheet') === false, 'the page scroll is not locked before opening');

    page.open();
    ok(page.sheet.hasAttribute('open'), 'the trigger opens the sheet');
    ok(page.body.classList.contains('has-sheet'), 'opening the sheet locks the page behind it');
    ok(page.chips('category').filter(chip => chip.getAttribute('aria-pressed') === 'true').length === 1, 'exactly one category chip is pressed on open');
    ok(page.chips('category')[0].getAttribute('aria-pressed') === 'true', 'the sheet opens on «همه» when no filter is active');

    page.tapChip(page.chips('category')[1]);
    const chosen = page.chips('category')[1].dataset.value;
    ok(page.chips('category')[1].getAttribute('aria-pressed') === 'true', 'selecting a chip marks it pressed');
    ok(page.chips('category')[0].getAttribute('aria-pressed') === 'false', 'the previous chip is released');
    ok(page.select('category').value === '', 'the choice is held in the sheet until it is applied');
    ok(page.visible().length === 48, 'the list does not change before apply');

    page.sheet.querySelector('[data-library-sheet-apply]').click();
    await sleep(300);
    ok(page.select('category').value === chosen, 'apply writes the choice into the shared category filter');
    ok(page.visible().length === expected(page.cards(), '', chosen, ''), 'apply updates the visible projects');
    ok(!page.sheet.hasAttribute('open'), 'apply closes the sheet');
    ok(!page.body.classList.contains('has-sheet'), 'closing releases the page scroll');
    ok(page.focusLog.length > 0, 'focus returns to the trigger after closing');

    page.open();
    const pressed = page.chips('category').filter(chip => chip.getAttribute('aria-pressed') === 'true');
    ok(pressed.length === 1 && pressed[0].dataset.value === chosen, 'reopening shows the active category, not a stale draft', pressed.map(chip => chip.dataset.value).join('|'));
    page.sheet.querySelector('[data-library-sheet-close]').click();
    await sleep(300);
    ok(!page.sheet.hasAttribute('open'), 'the close control closes the sheet');
    ok(page.select('category').value === chosen, 'closing without applying keeps the applied filters');

    page.open();
    page.tapChip(page.chips('level').find(chip => chip.dataset.value === 'کاربردی'));
    page.sheet.dispatch('click', { target: page.sheet });
    await sleep(300);
    ok(!page.sheet.hasAttribute('open'), 'clicking the overlay closes the sheet');
    ok(page.select('level').value === '', 'a dismissed choice is discarded');

    page.open();
    const cancel = page.sheet.dispatch('cancel');
    await sleep(300);
    ok(!page.sheet.hasAttribute('open'), 'Escape closes the sheet');

    page.open();
    page.sheet.querySelector('[data-library-sheet-reset]').click();
    await sleep(10);
    ok(page.select('category').value === '' && page.select('level').value === '', 'the sheet reset clears both filters');
    ok(page.visible().length === 48, 'the sheet reset restores the whole list');
    ok(page.chips('category')[0].getAttribute('aria-pressed') === 'true', 'the sheet reset returns the chips to «همه»');

    const groupListeners = page.dom.querySelector('[data-library-sheet-group="category"]').listeners.click.length;
    for (let i = 0; i < 3; i++) {
      page.open();
      page.sheet.querySelector('[data-library-sheet-close]').click();
      await sleep(300);
    }
    ok(page.dom.querySelector('[data-library-sheet-group="category"]').listeners.click.length === groupListeners && groupListeners === 1, 'repeated open and close does not add listeners');
    ok(page.requests.length === 0, 'opening the sheet never reaches the network');
  }

  console.log('reduced motion — the sheet opens and closes without waiting for an animation');
  {
    const page = boot({ reduceMotion: true });
    page.open();
    page.sheet.querySelector('[data-library-sheet-close]').click();
    ok(!page.sheet.hasAttribute('open'), 'with reduced motion the sheet closes immediately');
    ok(!page.body.classList.contains('has-sheet'), 'the scroll lock is released as well');
    page.open();
    page.sheet.dispatch('cancel');
    ok(!page.sheet.hasAttribute('open') && !page.body.classList.contains('has-sheet'), 'Escape releases the scroll lock without an animation');
  }

  console.log('save — loading state, success, failure, session loss, timeout, duplicate clicks');
  {
    const page = boot();
    const card = page.cards().find(node => node.dataset.libraryAction === undefined && node.querySelector('form[data-library-action="save"]'));
    const form = page.saveForm(card);
    const button = form.querySelector('button');
    const label = button.textContent;

    const click = () => page.root.dispatch('click', { target: button });
    click();
    ok(button.disabled && button.getAttribute('aria-busy') === 'true', 'the button enters a loading state');
    ok(button.textContent === 'در حال ذخیره…', 'the button says it is saving', button.textContent);
    click();
    ok(page.requests.length === 1, 'a second click while saving sends nothing');
    await sleep(20);
    ok(page.navigations.length === 1 && page.navigations[0] === '/dashboard/workspace/77', 'a confirmed save opens the new workspace', page.navigations.join(','));
    ok(card.querySelector('[data-library-open]') && card.querySelector('[data-library-open]').getAttribute('href') === '/dashboard/workspace/77', 'the card now links to the workspace');
    ok(card.querySelector('[data-library-badge]').textContent === 'در فهرست من', 'the card is marked as saved');
    ok(page.message().textContent.includes('فهرست'), 'a confirmation message is shown');

    const failing = boot({ fetch: () => ({ ok: false, status: 403, body: { error: 'سقف پروژه‌های فعال پلن شما تکمیل است.', code: 'project_limit', upgrade: 'پرو' } }) });
    const failCard = failing.cards().find(node => node.querySelector('form[data-library-action="save"]'));
    const failForm = failing.saveForm(failCard);
    const failButton = failForm.querySelector('button');
    const failLabel = failButton.textContent;
    failing.root.dispatch('click', { target: failButton });
    await sleep(20);
    ok(failing.message().textContent.includes('سقف'), 'a refusal shows the server’s own message');
    ok(failing.message().dataset.state === 'error', 'the message is marked as an error');
    ok(failing.events.length === 1 && failing.events[0].type === 'pn:project-limit', 'a plan-limit refusal is reported to the page dialog', failing.events.length);
    ok(failing.events[0] && failing.events[0].detail.code === 'project_limit' && failing.events[0].detail.upgrade === 'پرو', 'the dialog receives the server’s own quota payload');
    ok(failing.navigations.length === 0, 'a refused save does not navigate');
    ok(!failButton.disabled && failButton.textContent === failLabel && !failButton.hasAttribute('aria-busy'), 'a refused save restores the button', failButton.textContent);

    const stale = boot({ fetch: () => ({ ok: false, status: 419, type: 'text/html' }) });
    const staleCard = stale.cards().find(node => node.querySelector('form[data-library-action="save"]'));
    const staleButton = stale.saveForm(staleCard).querySelector('button');
    stale.root.dispatch('click', { target: staleButton });
    await sleep(20);
    ok(stale.message().textContent.includes('نشست شما منقضی شده'), 'an expired session is reported as such, not as a data error');
    ok(!staleButton.disabled && staleButton.textContent !== 'در حال ذخیره…', 'the button is usable again after a session loss');
    ok(stale.navigations.length === 0, 'a stale session cannot open a workspace');

    const offline = boot({ fetch: () => ({ reject: true }) });
    const offlineCard = offline.cards().find(node => node.querySelector('form[data-library-action="save"]'));
    const offlineButton = offline.saveForm(offlineCard).querySelector('button');
    offline.root.dispatch('click', { target: offlineButton });
    await sleep(20);
    ok(offline.message().textContent.includes('ارتباط با سرور برقرار نشد'), 'a transport failure has its own message');
    ok(offline.message().dataset.state === 'error' && !offlineButton.disabled, 'a transport failure restores the button');

    const slow = boot({ fetch: () => ({ hang: true }) });
    const slowCard = slow.cards().find(node => node.querySelector('form[data-library-action="save"]'));
    const slowButton = slow.saveForm(slowCard).querySelector('button');
    slow.root.dispatch('click', { target: slowButton });
    await sleep(5);
    ok(slow.timeouts.length === 1, 'a save has a bounded wait');
    slow.fireTimeout();
    await sleep(20);
    ok(slow.message().textContent.includes('زمان مجاز'), 'a save that never answers reports the timeout');
    ok(!slowButton.disabled && slowButton.textContent !== 'در حال ذخیره…', 'the button is restored after a timeout');
    ok(slow.navigations.length === 0, 'a timed-out save does not navigate');
  }

  console.log('remove — the same contract, without navigation');
  {
    const page = boot();
    const card = page.cards().find(node => node.querySelector('form[data-library-action="remove"]'));
    ok(Boolean(card), 'a saved project offers its remove form');
    const form = card.querySelector('form[data-library-action="remove"]');
    const button = form.querySelector('button');
    page.root.dispatch('click', { target: button });
    await sleep(20);
    ok(page.requests[0].url.endsWith('/workspace/library/remove'), 'removing posts to the remove endpoint');
    ok(Boolean(card.querySelector('form[data-library-action="save"]')), 'the card returns to its save state');
    ok(page.message().textContent.includes('سطل بازیافت'), 'removing explains that the files stay until restored');
    ok(card.querySelector('[data-library-badge]').textContent === 'در سطل بازیافت', 'the card is marked as archived');
    ok(page.navigations.length === 0, 'removing does not navigate');
  }

  console.log('\n' + (fail === 0 ? 'ALL LIBRARY UI TESTS PASSED' : 'SOME LIBRARY UI TESTS FAILED (' + fail + ' failed)'));
  process.exit(fail === 0 ? 0 : 1);
})();
