// Disconnection and concurrent-operation scenarios for the workspace state
// layer. The real workspace.js is loaded into a minimal DOM double with a
// stubbed fetch, so these assert the script's own state transitions rather
// than a hand-written imitation of them.

'use strict';
const fs = require('fs');
const vm = require('vm');
const assert = require('assert');

const SCRIPT = process.argv[2] || '/project/public/assets/workspace.js';
const source = fs.readFileSync(SCRIPT, 'utf8');

// ---- DOM double ---------------------------------------------------------
class Node {
  constructor(tag = 'div', attrs = {}) {
    this.tagName = tag.toUpperCase();
    this.children = [];
    this.attributes = {};
    this.dataset = {};
    this.listeners = {};
    this.parentNode = null;
    this.hidden = Boolean(attrs.hidden);
    this.style = {setProperty() {}, removeProperty() {}, getPropertyValue: () => ''};
    this.disabled = Boolean(attrs.disabled);
    this.value = '';
    this.textContent = '';
    this.dir = '';
    this.files = [];
    this.open = false;
    this.scrollHeight = 100; this.scrollTop = 100; this.clientHeight = 100;
    for (const [key, value] of Object.entries(attrs)) {
      if (key.startsWith('data-')) {
        const name = key.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase());
        this.dataset[name] = value;
      } else if (key === 'class') this.className = value;
      else this.attributes[key] = value;
    }
  }
  get className() { return this.attributes.class || ''; }
  set className(value) { this.attributes.class = value; }
  append(...nodes) { for (const node of nodes) { if (node && node.parentNode) node.parentNode.children = node.parentNode.children.filter(n => n !== node); node.parentNode = this; this.children.push(node); } }
  replaceChildren(...nodes) { this.children.forEach(n => { n.parentNode = null; }); this.children = []; this.append(...nodes); }
  remove() { if (this.parentNode) this.parentNode.children = this.parentNode.children.filter(n => n !== this); }
  setAttribute(name, value) { if (name.startsWith('data-')) this.dataset[name.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase())] = value; else this.attributes[name] = String(value); }
  getAttribute(name) { return name.startsWith('data-') ? this.dataset[name.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase())] : this.attributes[name]; }
  removeAttribute(name) { if (name.startsWith('data-')) delete this.dataset[name.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase())]; else delete this.attributes[name]; }
  addEventListener(type, fn) { (this.listeners[type] ||= []).push(fn); }
  removeEventListener(type, fn) { this.listeners[type] = (this.listeners[type] || []).filter(f => f !== fn); }
  dispatch(type, event = {}) { for (const fn of this.listeners[type] || []) fn({type, target: this, currentTarget: this, preventDefault() {}, defaultPrevented: false, ...event}); }
  click() { this.dispatch('click'); }
  focus() {} select() {}
  setRangeText() {}
  matches() { return false; }
  closest() { return null; }
  walk(fn) { fn(this); for (const child of this.children) child.walk(fn); }
  all(selector) {
    const found = [];
    const wanted = selector.trim();
    this.walk(node => { if (node !== this && matches(node, wanted)) found.push(node); });
    return found;
  }
  querySelector(selector) { return this.all(selector)[0] || null; }
  querySelectorAll(selector) { return this.all(selector); }
}
function matches(node, selector) {
  const parts = selector.split(',').map(part => part.trim()).filter(Boolean);
  return parts.some(part => {
    const last = part.split(/\s+/).pop();
    const m = last.match(/^([a-zA-Z]*)((?:\[[^\]]+\]|:[a-z-]+)*)$/);
    if (!m) return false;
    const [, tag, rest] = m;
    if (tag && node.tagName !== tag.toUpperCase()) return false;
    for (const bit of rest.match(/\[[^\]]+\]|:[a-z-]+/g) || []) {
      if (bit.startsWith(':')) continue;
      const body = bit.slice(1, -1);
      if (body.includes('=')) {
        const [key, raw] = body.split('=');
        const value = raw.replace(/^['"]|['"]$/g, '');
        if (String(node.getAttribute(key) ?? '') !== value) return false;
      } else if (node.getAttribute(body) === undefined || node.getAttribute(body) === null) return false;
    }
    return true;
  });
}

// ---- Fixture ------------------------------------------------------------
// Every node the workspace script looks up on the real page, so the script
// follows the same path it does in production instead of bailing early on a
// selector the double is missing.
const VIEW_NODES = `
data-ws-action data-ws-assessment data-ws-assessment-title data-ws-budget data-ws-checks
data-ws-code data-ws-code-wrap data-ws-command data-ws-compare-open data-ws-create
data-ws-create-cancel data-ws-create-hint data-ws-create-input data-ws-create-label
data-ws-create-submit data-ws-diff data-ws-download data-ws-editor-status data-ws-entry
data-ws-entry-note data-ws-error-panel data-ws-errors data-ws-file-count data-ws-filename
data-ws-form data-ws-image data-ws-image-preview data-ws-lines data-ws-message data-ws-output
data-ws-pane data-ws-plan-notice data-ws-plot-count data-ws-plots data-ws-restore-cancel
data-ws-restore-confirm data-ws-restore-dialog data-ws-restore-note data-ws-restore-open
data-ws-restore-result data-ws-restore-target data-ws-restore-warning data-ws-run-state
data-ws-runtime data-ws-sync data-ws-tab data-ws-term data-ws-term-body data-ws-term-clear
data-ws-term-clock data-ws-term-collapse data-ws-term-connect data-ws-term-disconnect
data-ws-term-form data-ws-term-jump data-ws-term-locked data-ws-term-log data-ws-term-path
data-ws-term-process data-ws-term-quota data-ws-term-resize data-ws-term-session
data-ws-term-status data-ws-term-stop data-ws-term-submit data-ws-timeline data-ws-tree
data-ws-upload data-ws-upload-list data-ws-upload-note data-ws-usage data-ws-version-badge
data-ws-version-detail data-ws-version-files data-ws-version-preview data-ws-version-title
data-ws-versions data-ws-versions-body data-ws-versions-locked data-ws-versions-refresh
data-ws-versions-status data-ws-zip data-ws-terminal-submit
data-hf-detail data-hf-imports data-hf-message data-hf-query data-hf-refresh data-hf-results data-hf-search
`.split(/\s+/).filter(Boolean);

function build() {
  const root = new Node('main', {'data-ws-project': '7', 'data-csrf': 'tok'});
  const nodes = {};
  // Keyed by the full attribute name: ws-message and hf-message are separate
  // nodes on the page and must stay separate here.
  for (const attr of VIEW_NODES) nodes[attr.slice(5)] = new Node('div', {[attr]: ''});
  const code = nodes['ws-code']; code.tagName = 'TEXTAREA'; code.value = "print('main')\n"; code.disabled = false;
  const buttons = {};
  const actions = ['save', 'run', 'cancel', 'reload', 'remove-file', 'rename', 'move', 'upload', 'apply'];
  for (const action of actions) buttons[action] = new Node('button', {'data-ws-action': action, disabled: true});
  for (const action of new Set(VIEW_NODES.filter(a => a.startsWith('data-ws-action')))) {
    buttons[action.slice(15)] ||= new Node('button', {[action]: ''});
  }
  // Panels are mounted where the script looks for them: terminal nodes and
  // version-history nodes live inside their own panel, as in the view.
  const PANELS = {'ws-term': ['ws-term-'], 'ws-versions': ['ws-versions-', 'ws-timeline', 'ws-version-', 'ws-restore-', 'ws-compare-open', 'ws-diff']};
  const panelNodes = new Set();
  for (const [panelKey, prefixes] of Object.entries(PANELS)) {
    const inner = Object.entries(nodes)
      .filter(([key]) => key !== panelKey && prefixes.some(p => key === p || key.startsWith(p)))
      .map(([, node]) => node);
    inner.forEach(node => panelNodes.add(node));
    nodes[panelKey].append(...inner);
  }
  // The confirmation dialog owns its buttons, as it does in the view.
  const dialogInner = ['ws-restore-cancel', 'ws-restore-confirm', 'ws-restore-warning', 'ws-restore-target', 'ws-restore-result']
    .filter(key => nodes[key]).map(key => nodes[key]);
  dialogInner.forEach(node => panelNodes.add(node));
  nodes['ws-restore-dialog'].append(...dialogInner);
  // A panel must never be re-parented into another panel or twice into the root.
  const top = Object.values(nodes).filter(n => n !== code && !panelNodes.has(n) && n.parentNode === null);
  root.append(...top, code, nodes['ws-term'], nodes['ws-versions'], ...Object.values(buttons));
  nodes['ws-entry'].value = 'main.py';
  nodes['ws-upload'].files = []; nodes['ws-zip'].files = [];
  // hf-* and ws-* names never collide once keyed by their full attribute.
  const document = {
    querySelector(selector) { return selector === '[data-ws-project]' ? root : root.querySelector(selector); },
    querySelectorAll(selector) { return selector === '[data-ws-project]' ? [root] : root.querySelectorAll(selector); },
    createElement(tag) { return new Node(tag); },
    createDocumentFragment() { return new Node('fragment'); },
  };
  return {
    root, code, buttons, document,
    sync: nodes['ws-sync'], msg: nodes['ws-message'], runtime: nodes['ws-runtime'], budget: nodes['ws-budget'], runState: nodes['ws-run-state'],
    output: nodes['ws-output'],
  };
}

// ---- Runtime harness ----------------------------------------------------
function boot(fixture, opts = {}) {
  const calls = [];
  const windowListeners = {};
  const storage = new Map();
  const navigator = {onLine: true};
  const responses = opts.responses || (() => ({ok: true}));
  // Anything a case does not override answers as a healthy workspace: the
  // page load, the runtime probe and terminal setup all succeed.
  const healthy = url => /\/workspace\/runtime/.test(url) ? {python: '3.12.0', packages: {numpy: '2.0.0'}}
    : /\/workspace\/save/.test(url) ? {revision: 6}
    : /workspace\/terminal-(open|state)/.test(url) ? {id: 's1', state: 'open', remaining: 10, policy: {enabled: true, plan: 'gold', seconds: 60}}
    : /\/workspace\/versions/.test(url) ? {policy: {enabled: true, plan: 'gold', limit: 20}, versions: []}
    : /\/workspace\/datasets-state/.test(url) ? {imports: []}
    : {files: {'main.py': {kind: 'file', data: Buffer.from("print('main')\n").toString('base64')}}, revision: 5, runner_ready: true, dataset_paths: []};
  async function fetch(url, init) {
    const call = {url, body: init && init.body};
    calls.push(call);
    const token = {};
    pending.add(token);
    try { await sleep(1); } finally { pending.delete(token); }
    const behaviour = opts.fetch ? await opts.fetch(url, init, call, calls) : undefined;
    if (behaviour instanceof Error) throw behaviour;
    const spec = behaviour || responses(url);
    if (spec.reject) throw new TypeError('Failed to fetch');
    return {
      ok: spec.ok !== false,
      status: spec.status || (spec.ok === false ? 422 : 200),
      headers: {get: () => spec.type || 'application/json'},
      json: async () => {
        if (spec.badJson) throw new SyntaxError('bad');
        const body = spec.body === undefined ? healthy(url) : spec.body;
        return body;
      },
    };
  }
  const context = {
    document: fixture.document,
    navigator,
    fetch,
    FormData: class { constructor() { this.data = new Map(); } append(k, v) { this.data.set(k, v); } },
    AbortController: class { constructor() { this.signal = {}; } abort() { this.aborted = true; } },
    setTimeout: (fn, ms) => { const id = setTimeout(fn, ms); return id; },
    clearTimeout,
    console,
    performance: {now: () => Date.now()},
    crypto: {randomUUID: () => '0000-1111'},
    sessionStorage: {getItem: k => storage.get(k) ?? null, setItem: (k, v) => storage.set(k, v)},
    localStorage: {getItem: k => storage.get(k) ?? null, setItem: (k, v) => storage.set(k, v), removeItem: k => storage.delete(k)},
    location: {assign() {}},
    confirm: opts.confirm || (() => true),
    alert() {},
    prompt: () => null,
    URL: {createObjectURL: () => 'blob:x', revokeObjectURL() {}},
    Blob: class {},
    TextEncoder, TextDecoder, atob, btoa,
    window: {addEventListener: (type, fn) => { (windowListeners[type] ||= []).push(fn); }},
    matchMedia: () => ({matches: false, addEventListener() {}}),
    requestAnimationFrame: fn => setTimeout(fn, 0),
  };
  context.globalThis = context;
  context.self = context;
  vm.createContext(context);
  try { vm.runInContext(source, context, {filename: SCRIPT}); } catch (e) { console.error("BOOT " + e.stack.split("\n").slice(0,5).join("\n")); throw e; }
  return {calls, windowListeners, navigator, fixture, context};
}

const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
const pending = new Set();
async function drain() {
  for (let round = 0; round < 200; round++) {
    await sleep(2);
    if (!pending.size) { await sleep(4); if (!pending.size) return; }
  }
}
const text = node => node.textContent;
let passed = 0;
function check(name, fn) { return fn().then(() => { passed++; console.log('  ok  ' + name); }); }

(async () => {
  // 1. A lost connection during load leaves the panel offline and says why,
  //    rather than showing an editor as if the project were empty.
  {
    const fixture = build();
    const harness = boot(fixture, {fetch: url => url.includes('/workspace/data') ? {reject: true} : null});
    await drain();
    await sleep(30); await drain();
    assert.strictEqual(fixture.root.dataset.wsConnection, 'offline', 'connection marked offline');
    assert.strictEqual(fixture.sync.dataset.state, 'offline', 'sync line reports the lost connection');
    assert.ok(/ارتباط|اتصال/.test(text(fixture.msg)), 'the message explains the connection, not a raw browser error');
    assert.ok(!/Failed to fetch/.test(text(fixture.msg)), 'no raw browser error reaches the user');
    assert.ok(fixture.buttons.save.disabled, 'controls stay disabled with no server copy');
    await passed++;
    console.log('  ok  a load with no connection is reported as offline, not as an empty project');
  }

  // 2. A save that fails in transport keeps the buffer and the dirty state.
  {
    const fixture = build();
    let saving = false;
    const harness = boot(fixture, {fetch: (url) => {
      if (url.includes('/workspace/save')) { saving = true; return {reject: true}; }
      return null;
    }});
    await drain();
    fixture.code.value = "print('edited')\n";
    fixture.code.dispatch('input');
    assert.strictEqual(fixture.sync.dataset.state, 'dirty', 'an edit marks the buffer unsaved');
    fixture.buttons.save.disabled = false;
    fixture.buttons.save.click();
    await drain();
    assert.ok(saving, 'the save was attempted');
    assert.strictEqual(fixture.sync.dataset.state, 'offline', 'the failed save is reported as a connection problem');
    assert.strictEqual(fixture.code.value, "print('edited')\n", 'the typed buffer is untouched');
    assert.ok(/محفوظ|ذخیره‌نشده/.test(text(fixture.sync)), 'the line tells the user the work is kept');
    console.log('  ok  a save over a dead connection keeps the unsaved buffer');
  }

  // 3. Reconnecting does not silently reload over unsaved work.
  {
    const fixture = build();
    let dataLoads = 0;
    const harness = boot(fixture, {fetch: url => { if (url.includes('/workspace/data')) dataLoads++; return null; }});
    await drain();
    const before = dataLoads;
    fixture.code.value = "print('mine')\n";
    fixture.code.dispatch('input');
    for (const fn of harness.windowListeners.online || []) fn();
    await drain();
    assert.strictEqual(dataLoads, before, 'coming back online does not reload the server copy');
    assert.strictEqual(fixture.code.value, "print('mine')\n", 'the unsaved buffer survives reconnection');
    assert.strictEqual(fixture.sync.dataset.state, 'dirty', 'the line still says the work is unsaved');
    assert.strictEqual(fixture.root.dataset.wsConnection, 'online', 'the connection flag is back online');
    console.log('  ok  reconnection resumes without overwriting unsaved work');
  }

  // 4. A version conflict names the server revision and never overwrites it.
  {
    const fixture = build();
    const harness = boot(fixture, {fetch: (url) => url.includes('/workspace/save')
      ? {ok: false, status: 409, body: {error: 'نسخه تغییر کرده است', conflict: true, revision: 9}}
      : null});
    await drain();
    fixture.code.value = "print('stale')\n";
    fixture.code.dispatch('input');
    fixture.buttons.save.disabled = false;
    fixture.buttons.save.click();
    await drain();
    assert.strictEqual(fixture.sync.dataset.state, 'conflict', 'the line reports a version conflict');
    assert.ok(text(fixture.msg).includes('۹'), 'the message names the revision the server holds');
    assert.ok(text(fixture.msg).includes('نسخه تغییر کرده است'), 'the backend message is shown as sent');
    assert.strictEqual(fixture.code.value, "print('stale')\n", 'the local buffer is kept');
    console.log('  ok  a version conflict names the server revision and keeps the buffer');
  }

  // 5. Reload after an explicit discard really reloads; the dirty guard does
  //    not turn the confirmed action into a no-op.
  {
    const fixture = build();
    let dataLoads = 0;
    const harness = boot(fixture, {fetch: url => { if (url.includes('/workspace/data')) dataLoads++; return null; }});
    await drain();
    const before = dataLoads;
    fixture.code.value = "print('discard me')\n";
    fixture.code.dispatch('input');
    harness.fixture.buttons.reload.disabled = false;
    fixture.buttons.reload.click();
    await drain();
    assert.strictEqual(dataLoads, before + 1, 'the confirmed reload fetched the server copy');
    assert.strictEqual(fixture.code.value, "print('main')\n", 'the editor shows the server copy');
    console.log('  ok  a confirmed reload actually reloads the server copy');
  }

  // 6. A non-JSON answer (expired session) is reported as a session problem
  //    and is not treated as a rejected save.
  {
    const fixture = build();
    const harness = boot(fixture, {fetch: url => url.includes('/workspace/save')
      ? {ok: false, status: 403, type: 'text/html', body: {}}
      : null});
    await drain();
    fixture.code.value = "print('keep')\n";
    fixture.code.dispatch('input');
    fixture.buttons.save.disabled = false;
    fixture.buttons.save.click();
    await drain();
    assert.ok(/نشست/.test(text(fixture.msg)), 'an expired session is named');
    assert.strictEqual(fixture.code.value, "print('keep')\n", 'the buffer is kept through the failed save');
    console.log('  ok  a redirected/expired session is reported as such, not as a rejection');
  }

  // 7. Concurrent clicks on save send exactly one request.
  {
    const fixture = build();
    const harness = boot(fixture);
    await drain();
    const savesBefore = harness.calls.filter(c => c.url.includes('/workspace/save')).length;
    fixture.buttons.save.disabled = false;
    fixture.buttons.save.click();
    fixture.buttons.save.click();
    fixture.buttons.save.click();
    await drain();
    const savesAfter = harness.calls.filter(c => c.url.includes('/workspace/save')).length;
    assert.strictEqual(savesAfter - savesBefore, 1, 'overlapping save clicks collapse into one request');
    console.log('  ok  overlapping save clicks are serialised into one request');
  }

  console.log('\nALL DISCONNECTION CASES PASSED');
})().catch(error => { console.error('FAIL: ' + error.message); process.exit(1); });
