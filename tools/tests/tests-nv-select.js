// Runs the shared dropdown script against markup shaped like the panel's own
// command bars, and checks what a reader would meet:
//
//   · every plain <select> gets a NOVENTIX trigger and a listbox
//   · the native control keeps the value, and a choice fires its `change`
//   · a select the organisation screen already owns is left alone
//   · the trigger carries the label of the control it replaces
//
//   node tools/tests/tests-nv-select.js
//
// A DOM double, like the rest of these suites: no browser is opened.

'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const { parse, Node } = require('./ui-harness.js');

const ROOT = path.resolve(__dirname, '../..');
const SCRIPT = path.join(ROOT, 'public/assets/nv-select.js');
const source = fs.readFileSync(SCRIPT, 'utf8');

let pass = 0, fail = 0;
const ok = (condition, label, detail) => {
  if (condition) { pass++; console.log('  ok  ' + label); }
  else { fail++; console.log('  FAIL ' + label + (detail === undefined ? '' : ' — ' + detail)); }
  return condition;
};

// The closest ancestor that carries a class, since the double has no parents().
function wrapperOf(node) {
  let current = node.parentNode;
  while (current) {
    if (String(current.getAttribute('class') || '').split(/\s+/).includes('nv-select')) return current;
    current = current.parentNode;
  }
  return null;
}

function boot(markup, options = {}) {
  const dom = parse(markup);
  const body = dom.querySelector('body') || dom;
  dom.querySelectorAll('select').forEach(select => {
    const chosen = select.querySelector('option[selected]') || select.querySelector('option');
    if (chosen) select.value = chosen.getAttribute('value') ?? '';
  });
  const created = [];
  const listeners = {};
  const windowListeners = {};
  const document = {
    body,
    documentElement: { getAttribute: () => (options.dir || 'rtl') },
    querySelector: selector => dom.querySelector(selector),
    querySelectorAll: selector => dom.querySelectorAll(selector),
    createElement: tag => {
      const node = new Node(tag);
      created.push(node);
      return node;
    },
    addEventListener: (type, handler) => { (listeners[type] = listeners[type] || []).push(handler); },
  };
  const context = {
    document,
    console,
    setTimeout,
    clearTimeout,
    innerWidth: options.width || 1200,
    innerHeight: 900,
    addEventListener: () => {},
    window: {
      addEventListener: (type, handler) => { (windowListeners[type] = windowListeners[type] || []).push(handler); },
      innerWidth: options.width || 1200,
      innerHeight: 900,
    },
  };
  context.globalThis = context;
  context.self = context;
  vm.createContext(context);
  vm.runInContext(source, context, { filename: 'nv-select.js' });
  return { dom, document, created, listeners, windowListeners, body };
}

const COMMAND_BAR = `<body class="is-panel">
  <div class="pn-command">
    <label class="pn-command__field"><span>وضعیت</span><select data-project-filter="state"><option value="">همه</option><option value="active">در جریان</option><option value="done">تأییدشده</option></select></label>
    <label class="pn-command__field"><span>ترتیب</span><select data-project-sort><option value="recent">تازه‌ترین</option><option value="oldest">قدیمی‌ترین</option></select></label>
  </div>
  <select id="bare" aria-label="سطح دشواری"><option value="">همه</option><option value="hard">سخت</option></select>
  <div data-pp-select><select id="owned"><option>مال صفحهٔ سازمان</option></select></div>
</body>`;

console.log('every plain select becomes the panel\'s own dropdown');
{
  const { dom, body } = boot(COMMAND_BAR);
  const wrappers = dom.querySelectorAll('.nv-select');
  // Two in the command bar, one bare, and the organisation screen's own one left alone.
  ok(wrappers.length === 3, 'every plain select is wrapped', wrappers.length);
  ok(dom.querySelectorAll('[data-nv-select-trigger]').length === 3, 'and each one gets a trigger');
  ok(wrapperOf(dom.querySelector('#owned')) === null,
    'the organisation screen\'s own select is left to its own script');
  ok(body.classList.contains('nv-js'), 'the page is marked only after the work is done');
}

console.log('\nthe trigger says what the control says');
{
  const { dom } = boot(COMMAND_BAR);
  const wrapper = dom.querySelectorAll('.nv-select')[0];
  ok((wrapper.querySelector('[data-nv-select-value]') || {}).textContent === 'همه',
    'its value text starts at the current option');
  const trigger = wrapper.querySelector('[data-nv-select-trigger]');
  ok(trigger.getAttribute('aria-haspopup') === 'listbox', 'it announces a listbox');
  ok(trigger.getAttribute('aria-expanded') === 'false', 'and starts closed');
  ok(trigger.getAttribute('aria-label') === 'وضعیت', 'its name is the label beside the field', trigger.getAttribute('aria-label'));
  const bare = wrapperOf(dom.querySelector('#bare'));
  ok(bare.querySelector('[data-nv-select-trigger]').getAttribute('aria-label') === 'سطح دشواری',
    'or its own aria-label when it has no visible one');
}

console.log('\nchoosing an option is the same as choosing it natively');
{
  const { dom } = boot(COMMAND_BAR);
  const select = dom.querySelector('[data-project-filter="state"]');
  const wrapper = select.parentNode;
  let fired = 0;
  select.addEventListener('change', () => { fired++; });
  wrapper.querySelector('[data-nv-select-trigger]').click();
  const menu = dom.querySelector('.nv-select__menu');
  ok(!!menu, 'the trigger opens a menu');
  ok(menu.getAttribute('role') === 'listbox', 'with the listbox role');
  const options = menu.querySelectorAll('[role="option"]');
  ok(options.length === 3, 'one item per option', options.length);
  ok(options[0].getAttribute('aria-selected') === 'true', 'the current one is marked selected');
  options[2].click();
  ok(select.value === 'done', 'choosing the third sets the native value', select.value);
  ok(fired === 1, 'and fires the change event the page listens for', fired);
  ok(wrapper.querySelector('[data-nv-select-value]').textContent === 'تأییدشده',
    'the trigger now reads the chosen option');
  ok(dom.querySelector('.nv-select__menu') === null, 'and the menu is gone');
}

console.log('\nkeyboard and dismissal');
{
  const { dom } = boot(COMMAND_BAR);
  const wrapper = dom.querySelectorAll('.nv-select')[1];
  const trigger = wrapper.querySelector('[data-nv-select-trigger]');
  trigger.dispatch('keydown', { key: 'ArrowDown', preventDefault() {} });
  ok(!!dom.querySelector('.nv-select__menu'), 'ArrowDown opens the menu from the trigger');
  ok(dom.querySelector('.nv-select__menu').getAttribute('aria-label') === 'ترتیب', 'named for its field');
  ok(trigger.getAttribute('aria-expanded') === 'true', 'and the trigger says it is open');
}

console.log('\na disabled control cannot be opened');
{
  const markup = COMMAND_BAR.replace('<select id="bare" aria-label="سطح دشواری">', '<select id="bare" disabled aria-label="سطح دشواری">');
  const { dom } = boot(markup);
  const wrapper = wrapperOf(dom.querySelector('#bare'));
  const trigger = wrapper.querySelector('[data-nv-select-trigger]');
  ok(trigger.disabled === true, 'its trigger is disabled too');
  trigger.click();
  ok(dom.querySelector('.nv-select__menu') === null, 'and clicking it opens nothing');
}

console.log('\na page that is not the panel is left alone');
{
  const { dom, body } = boot(`<body><select id="public"><option>one</option></select></body>`);
  ok(dom.querySelectorAll('.nv-select').length === 0, 'no wrapper is added on a public page');
  ok(!body.classList.contains('nv-js'), 'and the class that hides native controls is never set');
}

console.log('\na long list scrolls inside the menu');
{
  const { dom, windowListeners } = boot(COMMAND_BAR);
  const trigger = dom.querySelector('[data-nv-select-trigger]');
  trigger.click();
  const menu = dom.querySelector('.nv-select__menu');
  ok(!!menu, 'the menu is open');
  const onScroll = (windowListeners.scroll || [])[0];
  ok(typeof onScroll === 'function', 'the page watches scroll while a menu is open');
  onScroll({ target: menu });
  ok(dom.querySelector('.nv-select__menu') === menu, 'scrolling the menu itself leaves it open');
  onScroll({ target: dom.querySelector('body') });
  ok(dom.querySelector('.nv-select__menu') === null, 'scrolling the page closes it');
}

console.log('\n----------------------------------------');
console.log(`${pass} passed, ${fail} failed`);
process.exit(fail === 0 ? 0 : 1);
