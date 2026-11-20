// The projects catalogue's client behaviour, run against the markup the server
// actually renders (tools/tests/projects-page.html, captured from /projects).
// The script under test is public/assets/projects.js unchanged.

'use strict';
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const {bootPage, drain, sleep} = require('./ui-harness.js');

const SCRIPT = fs.readFileSync(path.join(__dirname, '..', '..', 'public', 'assets', 'projects.js'), 'utf8');
const MARKUP = fs.readFileSync(process.env.PROJECTS_MARKUP || path.join(__dirname, 'projects-page.html'), 'utf8');

function boot(options = {}) {
  return bootPage({
    markup: MARKUP,
    source: SCRIPT,
    filename: 'projects.js',
    rootSelector: '.projects-page',
    globals: {
      performance: {now: () => Date.now()},
      location: {search: options.search || ''},
      URLSearchParams,
      // The real window always has matchMedia; the double needs the one call
      // the script makes to respect prefers-reduced-motion.
      window: {matchMedia: () => ({matches: false, addEventListener() {}}), addEventListener() {}},
    },
  });
}

const results = [];
async function test(name, fn) {
  try { await fn(); results.push(true); console.log('  ok  ' + name); }
  catch (error) { results.push(false); console.log('  FAIL ' + name + '\n       ' + String(error.message).split('\n')[0]); }
}

const cards = root => root.querySelectorAll('.project-card');
// The harness matcher splits on whitespace, so an attribute selector cannot
// carry a value with a space in it; chips are looked up by their data instead.
const chip = (root, filter, value) => root.querySelectorAll('[data-filter="' + filter + '"]').find(c => (c.dataset.value || '') === value);
const visible = root => cards(root).filter(card => !card.hidden);

(async () => {
  await test('every catalogue project is rendered with its own data', async () => {
    const {root} = boot();
    assert.ok(root, 'the page root exists');
    assert.strictEqual(cards(root).length, 48, 'all 48 projects are in the markup');
    const card = cards(root)[0];
    assert.ok(card.dataset.topic, 'the card carries its topic for filtering');
    assert.ok(card.dataset.level, 'the card carries its level');
    assert.ok(card.dataset.search, 'the card carries its search text');
    assert.ok(card.querySelector('.project-facts'), 'time, reward and step count are shown');
    assert.ok(card.querySelector('a.btn.btn-primary'), 'the primary action links to the project');
  });

  await test('the statistics are the server numbers, not a client guess', async () => {
    const {root} = boot();
    const values = root.querySelectorAll('[data-count]').map(node => node.dataset.count);
    assert.deepStrictEqual(values, ['48', '36', '12', '201'], 'total, python, machine learning and steps');
    const labels = root.querySelectorAll('.projects-stat__label').map(node => node.textContent);
    assert.deepStrictEqual(labels, ['کل پروژه‌ها', 'تمرین پایتون', 'پروژهٔ یادگیری ماشین', 'گام‌های عملی']);
  });

  await test('a topic chip narrows the grid to that topic', async () => {
    const {root} = boot();
    await drain();
    chip(root, 'topic', 'Machine Learning').click();
    const shown = visible(root);
    assert.strictEqual(shown.length, 12, 'only the machine-learning projects remain');
    assert.ok(shown.every(card => card.dataset.topic === 'Machine Learning'), 'no other topic leaks through');
    assert.strictEqual(chip(root, 'topic', 'Machine Learning').getAttribute('aria-pressed'), 'true', 'the active chip says so');
    assert.strictEqual(chip(root, 'topic', '').getAttribute('aria-pressed'), 'false', 'the previous chip is released');
  });

  await test('level and topic filters combine', async () => {
    const {root} = boot();
    await drain();
    chip(root, 'topic', 'Python').click();
    chip(root, 'level', 'از صفر').click();
    const shown = visible(root);
    assert.ok(shown.length > 0 && shown.length < 36, 'the two filters intersect');
    assert.ok(shown.every(card => card.dataset.topic === 'Python' && card.dataset.level === 'از صفر'), 'both conditions hold');
  });

  await test('the status line reports how many projects match', async () => {
    const {root} = boot();
    await drain();
    const status = root.querySelector('[data-projects-status]');
    assert.ok(status.textContent.includes('۴۸'), 'the full count is shown at first: ' + status.textContent);
    chip(root, 'topic', 'Machine Learning').click();
    assert.ok(status.textContent.includes('۱۲') && status.textContent.includes('۴۸'), 'the filtered count is shown: ' + status.textContent);
  });

  await test('typing filters immediately and the empty state appears when nothing matches', async () => {
    const {root} = boot();
    await drain();
    const input = root.querySelector('#projects-search');
    input.value = 'رگرسیون';
    input.dispatch('input');
    const shown = visible(root);
    assert.ok(shown.length > 0 && shown.length < 48, 'the search narrows the list');
    assert.ok(shown.every(card => card.dataset.search.includes('رگرسیون')), 'every remaining card matches');
    input.value = 'چیزی که وجود ندارد';
    input.dispatch('input');
    assert.strictEqual(visible(root).length, 0, 'nothing matches');
    assert.strictEqual(root.querySelector('[data-projects-empty]').hidden, false, 'the empty state is revealed');
  });

  await test('clearing the filters restores every project', async () => {
    const {root} = boot();
    await drain();
    const input = root.querySelector('#projects-search');
    input.value = 'چیزی که وجود ندارد';
    input.dispatch('input');
    root.querySelector('[data-projects-reset]').click();
    assert.strictEqual(visible(root).length, 48, 'all projects are back');
    assert.strictEqual(input.value, '', 'the search box is cleared');
    assert.strictEqual(root.querySelector('[data-projects-empty]').hidden, true, 'the empty state is gone');
  });

  await test('a query in the URL is applied on load', async () => {
    const {root} = boot({search: '?q=رگرسیون'});
    await drain();
    assert.strictEqual(root.querySelector('#projects-search').value, 'رگرسیون', 'the box is prefilled');
    const shown = visible(root);
    assert.ok(shown.length > 0 && shown.length < 48, 'the list starts filtered');
  });

  await test('Persian letter variants still match the same word', async () => {
    const {root} = boot();
    await drain();
    const input = root.querySelector('#projects-search');
    // An Arabic-form kaf must find the same projects as the Persian kaf.
    input.value = 'كتاب';
    input.dispatch('input');
    assert.strictEqual(visible(root).length, 2, 'the variant spelling matches the same two projects');
  });

  await test('counters settle on the server value and the cards animate in once', async () => {
    const {root} = boot();
    await drain();
    // The counters run for 700ms of real time; wait for them to settle.
    const valuesOf = () => root.querySelectorAll('[data-count]').map(node => node.textContent);
    for (let i = 0; i < 120 && valuesOf().join() !== '۴۸,۳۶,۱۲,۲۰۱'; i++) { await sleep(20); await drain(); }
    assert.ok(root.classList.contains('is-ready'), 'the page is marked ready');
    assert.ok(root.classList.contains('is-entered'), 'the staggered entrance runs');
    assert.deepStrictEqual(valuesOf(), ['۴۸', '۳۶', '۱۲', '۲۰۱'], 'the counters land on the real figures');
    const last = cards(root)[Math.min(48, 12)];
    assert.ok(last.style.getPropertyValue('--i'), 'each card carries its stagger index');
  });

  const failed = results.filter(ok => !ok).length;
  console.log(failed ? '\n' + failed + ' FAILED' : '\nALL PROJECTS UI CASES PASSED');
  process.exit(failed ? 1 : 0);
})().catch(error => { console.error('FAIL: ' + error.message); process.exit(1); });
