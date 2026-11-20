// Behaviour of the design-system specimen page and the components it shows.
// The markup is the one the server renders (captured from tools/tests/
// fixture-design-system.php), so these checks fail if a component loses a hook
// or the script points at a selector the view no longer emits.

'use strict';
const assert = require('assert');
const fs = require('fs');
const path = require('path');

const {bootPage, drain} = require('./ui-harness.js');
const markup = fs.readFileSync(process.env.DS_MARKUP || path.join(__dirname, 'design-system-fixture.html'), 'utf8');
const script = fs.readFileSync(path.join(__dirname, '..', '..', 'public', 'assets', 'design-system.js'), 'utf8');

const results = [];
async function test(name, fn) {
  try { await fn(); results.push(true); console.log('  ok  ' + name); }
  catch (error) { results.push(false); console.log('  FAIL ' + name + '\n       ' + String(error.message).split('\n')[0]); }
}

(async () => {
  // <dialog> is a real element in the browser; the double needs the two methods
  // the script calls, and nothing more.
  const {Node} = require('./ui-harness.js');
  const originalParse = require('./ui-harness.js').parse;
  const h = bootPage({
    markup,
    source: script,
    filename: 'design-system.js',
    rootSelector: '[data-ds-page]',
    globals: {},
  });
  for (const dialog of h.dom.querySelectorAll('[data-ds-modal]')) {
    dialog.open = false;
    dialog.showModal = function () { this.open = true; this.setAttribute('open', ''); };
    dialog.close = function () { this.open = false; this.removeAttribute('open'); };
  }
  await drain();

  await test('the specimen page renders every required component', async () => {
    const {root, dom} = h;
    assert.ok(root, 'the page has its root hook');
    const need = ['nv-btn', 'nv-card', 'nv-input', 'nv-select', 'nv-textarea', 'nv-choice',
                  'nv-switch', 'nv-badge', 'nv-alert', 'nv-empty', 'nv-skeleton',
                  'nv-tabs', 'nv-crumbs', 'nv-pagination', 'nv-table', 'nv-modal',
                  'nv-progress', 'nv-ring', 'nv-metric'];
    const html = markup;
    for (const name of need) {
      assert.ok(html.includes(name), 'component rendered: ' + name);
    }
    assert.ok(dom.querySelectorAll('.nv-btn--primary').length >= 1, 'a primary button is present');
  });

  await test('the outline is built from the sections actually rendered', async () => {
    const outline = h.root.querySelector('[data-ds-outline]');
    assert.ok(outline, 'outline exists');
    const sections = h.root.querySelectorAll('section[id]');
    assert.ok(sections.length >= 6, 'at least six sections are rendered');
    const links = outline.querySelectorAll('a');
    assert.strictEqual(links.length, sections.length, 'one outline link per rendered section');
    assert.ok(links[0].getAttribute('href').startsWith('#'), 'links point at section ids');
  });

  await test('the theme preview switches the document theme and reports it on the button', async () => {
    const dark = h.root.querySelector('[data-ds-theme][data-theme-value="dark"]');
    dark.click();
    assert.strictEqual(h.documentElement.dataset.theme, 'dark', 'the document switches to dark');
    assert.strictEqual(dark.getAttribute('aria-pressed'), 'true', 'the chosen button says so');
    const light = h.root.querySelector('[data-ds-theme][data-theme-value="light"]');
    light.click();
    assert.ok(!h.documentElement.dataset.theme, 'light clears the attribute rather than setting "light"');
    assert.strictEqual(light.getAttribute('aria-pressed'), 'true', 'the light button is the pressed one');
  });

  await test('the confirmation dialog opens and closes through its own controls', async () => {
    const dialog = h.root.querySelector('[data-ds-modal]');
    const open = h.root.querySelector('[data-ds-modal-open]');
    assert.ok(dialog && open, 'both the dialog and its trigger exist');
    open.click();
    assert.ok(dialog.open === true || dialog.hasAttribute('open'), 'the dialog is open');
    const close = h.root.querySelector('[data-ds-modal-close]');
    close.click();
    assert.ok(dialog.open === false || !dialog.hasAttribute('open'), 'its cancel control closes it');
  });

  await test('form controls expose a label, not only a placeholder', async () => {
    for (const id of ['ds-name', 'ds-email', 'ds-plan', 'ds-note']) {
      const field = h.root.querySelector('#' + id);
      assert.ok(field, 'field exists: ' + id);
      const label = h.root.querySelector('label[for="' + id + '"]');
      assert.ok(label && label.textContent.trim(), 'field has a visible label: ' + id);
    }
  });

  await test('an invalid field is marked for assistive technology', async () => {
    const email = h.root.querySelector('#ds-email');
    assert.strictEqual(email.getAttribute('aria-invalid'), 'true', 'the invalid field says so');
    const described = email.getAttribute('aria-describedby');
    assert.ok(described, 'the field points at its error text');
    const error = h.root.querySelector('#' + described);
    assert.ok(error && /معتبر/.test(error.textContent), 'the error text is the one it points at');
  });

  await test('status states carry a word as well as a colour', async () => {
    const badges = h.root.querySelectorAll('.nv-badge');
    assert.ok(badges.length >= 5, 'several status badges are shown');
    for (const badge of badges) {
      assert.ok(badge.textContent.trim().length > 0, 'each badge has text, not colour alone');
    }
  });

  await test('progress exposes its value to assistive technology', async () => {
    const bar = h.root.querySelector('.nv-progress');
    assert.strictEqual(bar.getAttribute('role'), 'progressbar', 'the bar is a progressbar');
    assert.strictEqual(bar.getAttribute('aria-valuenow'), '35', 'its value matches the drawn width');
    assert.ok(bar.getAttribute('aria-label'), 'it has an accessible name');
  });

  await test('the table has a caption and column headers', async () => {
    const table = h.root.querySelector('.nv-table');
    assert.ok(table.querySelector('caption'), 'the table is captioned');
    const heads = table.querySelectorAll('th');
    assert.ok(heads.length >= 3, 'column headers exist');
    assert.ok(heads.every(th => th.hasAttribute('scope')), 'every header declares its scope');
  });

  await test('code and identifiers stay left to right inside Persian', async () => {
    const code = h.root.querySelector('.nv-type-code');
    assert.ok(code, 'a code specimen exists');
    // The rule lives in the stylesheet, so every code specimen is covered
    // without each one repeating dir="ltr"; the markup may also set it.
    const css = fs.readFileSync(path.join(__dirname, '..', '..', 'public', 'assets', 'design-system.css'), 'utf8');
    const rule = /\.nv-type-code\{[^}]*direction:ltr/.test(css);
    assert.ok(rule || code.getAttribute('dir') === 'ltr', 'code is explicitly LTR');
    assert.ok(/\.nv-input--ltr\{[^}]*direction:ltr/.test(css), 'LTR inputs are explicit too');
    const email = h.root.querySelector('.nv-input--ltr');
    assert.strictEqual(email.getAttribute('dir'), 'ltr', 'an LTR field declares it in the markup as well');
  });

  const failed = results.filter(ok => !ok).length;
  console.log(failed ? '\n' + failed + ' FAILED' : '\nALL DESIGN SYSTEM UI CASES PASSED');
  process.exit(failed ? 1 : 0);
})().catch(error => { console.error('FAIL: ' + error.message); process.exit(1); });
