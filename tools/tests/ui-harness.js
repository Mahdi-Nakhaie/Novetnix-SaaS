// Shared harness for the workspace front-end tests: parses the markup the
// server actually renders and runs the real workspace.js against it with a
// stubbed fetch, so the view and the script are tested as they ship together.

'use strict';
const fs = require('fs');
const vm = require('vm');

const SCRIPT = process.env.WS_SCRIPT || '/project/public/assets/workspace.js';
const MARKUP = process.env.WS_MARKUP || '/project/outputs/editor-fixture.html';
const source = fs.readFileSync(SCRIPT, 'utf8');
const html = fs.readFileSync(MARKUP, 'utf8');

// ---- DOM -----------------------------------------------------------------
const VOID = new Set(['input', 'img', 'br', 'hr', 'meta', 'link', 'source']);
// One focus target at a time, as a document has one active element.
let activeElement = null;
class Event {
  constructor(type, options = {}) { this.type = type; this.bubbles = Boolean(options.bubbles); this.isTrusted = false; }
}
class Node {
  constructor(tag = 'div') {
    this.tagName = tag.toUpperCase();
    this.children = [];
    this.attributes = {};
    this.dataset = {};
    this.listeners = {};
    this.parentNode = null;
    this.hidden = false;
    this.disabled = false;
    this.value = '';
    this._text = '';
    this.dir = '';
    this.files = [];
    this.open = false;
    this.scrollHeight = 100; this.scrollTop = 0; this.clientHeight = 100;
    this.style = { _v: {}, setProperty: (k, v) => { this.style._v[k] = v; }, removeProperty() {}, getPropertyValue: k => this.style._v[k] || '' };
  }
  get className() { return this.attributes.class || ''; }
  // A checked radio unchecks the rest of its group, as a real document does.
  get checked() { return Boolean(this._checked); }
  set checked(value) {
    this._checked = Boolean(value);
    if (value && this.name && this.parentNode) {
      const group = this.rootNode().all('input[name="' + this.name + '"]');
      for (const other of group) if (other !== this) other._checked = false;
    }
  }
  rootNode() { let node = this; while (node.parentNode) node = node.parentNode; return node; }
  set className(v) { this.attributes.class = v; }
  get textContent() {
    if (this.children.length) return this.children.map(c => c.textContent).join('');
    return this._text;
  }
  set textContent(v) { this.children.forEach(c => { c.parentNode = null; }); this.children = []; this._text = String(v); }
  get innerHTML() { return this._html || ''; }
  set innerHTML(v) {
    this.children.forEach(c => { c.parentNode = null; });
    this.children = []; this._text = ''; this._html = String(v);
    // A real element parses its markup; the double has to as well, or a view
    // that builds a pane with innerHTML would look empty to the test.
    if (this._html.includes('<')) {
      const parsed = parse(this._html);
      for (const child of [...parsed.children]) { child.parentNode = this; this.children.push(child); }
    }
  }
  append(...nodes) {
    for (const node of nodes) {
      if (!node) continue;
      if (node.parentNode) node.parentNode.children = node.parentNode.children.filter(n => n !== node);
      node.parentNode = this; this.children.push(node);
    }
  }
  prepend(...nodes) {
    const existing = [...this.children];
    for (const node of nodes) {
      if (!node) continue;
      if (node.parentNode) node.parentNode.children = node.parentNode.children.filter(n => n !== node);
      node.parentNode = this;
    }
    this.children = [...nodes.filter(Boolean), ...existing];
  }
  insertBefore(node, reference) {
    if (!node) return node;
    if (node.parentNode) node.parentNode.children = node.parentNode.children.filter(n => n !== node);
    const index = reference ? this.children.indexOf(reference) : -1;
    node.parentNode = this;
    if (index < 0) this.children.push(node); else this.children.splice(index, 0, node);
    return node;
  }
  replaceWith(...nodes) {
    const parent = this.parentNode;
    if (!parent) return;
    const index = parent.children.indexOf(this);
    if (index < 0) return;
    for (const node of nodes) { if (node) { node.parentNode = parent; } }
    parent.children.splice(index, 1, ...nodes.filter(Boolean));
    this.parentNode = null;
  }
  replaceChildren(...nodes) { this.children.forEach(n => { n.parentNode = null; }); this.children = []; this._text = ''; this.append(...nodes); }
  // Element children only, as the DOM reports it; the view uses it to decide
  // whether a chip row was produced at all.
  get childElementCount() { return this.children.filter(n => n.tagName !== '#TEXT').length; }
  get firstElementChild() { return this.children.find(n => n.tagName !== '#TEXT') || null; }
  get lastElementChild() { const list = this.children.filter(n => n.tagName !== '#TEXT'); return list[list.length - 1] || null; }
  remove() { if (this.parentNode) this.parentNode.children = this.parentNode.children.filter(n => n !== this); }
  setAttribute(name, value) {
    if (name.startsWith('data-')) this.dataset[name.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase())] = String(value);
    this.attributes[name] = String(value);
    if (name === 'type') this.type = String(value);
    if (name === 'name') this.name = String(value);
    if (name === 'checked') this.checked = true;
  }
  getAttribute(name) { return this.attributes[name] ?? null; }
  removeAttribute(name) { delete this.attributes[name]; }
  hasAttribute(name) { return name in this.attributes; }
  addEventListener(type, fn) { (this.listeners[type] ||= []).push(fn); }
  removeEventListener(type, fn) { this.listeners[type] = (this.listeners[type] || []).filter(f => f !== fn); }
  dispatch(type, event = {}) {
    const e = {type, target: this, currentTarget: this, preventDefault() {}, defaultPrevented: false, stopPropagation() {}, ...event};
    // A bubbling event walks up the tree, as the real one does; a plain click
    // in these tests stays on its own node unless it asks otherwise.
    const path = [];
    if (e.bubbles) for (let up = this; up; up = up.parentNode) path.push(up);
    for (const node of (path.length ? path : [this])) {
      for (const fn of [...(node.listeners[type] || [])]) fn({...e, currentTarget: node});
    }
    return e;
  }
  click() { return this.dispatch('click'); }
  // A script-built Event carries only its type and bubbles flag; dispatching
  // it walks the same path a real one does.
  dispatchEvent(event) { return this.dispatch(event.type, event); }
  // The document remembers what was focused, so a test can assert that a
  // rebuild put focus back where the reader left it.
  focus() { activeElement = this; }
  blur() { if (activeElement === this) activeElement = null; }
  select() {}
  showModal() { this.open = true; this.hidden = false; }
  close() { this.open = false; this.hidden = true; }
  contains(node) { for (let up = node; up; up = up.parentNode) if (up === this) return true; return false; }
  setRangeText(replacement, start, end) { this.value = this.value.slice(0, start) + replacement + this.value.slice(end); }
  setSelectionRange(a, b) { this.selectionStart = a; this.selectionEnd = b; }
  get classList() {
    const self = this;
    const list = () => String(self.attributes.class || '').split(/\s+/).filter(Boolean);
    const save = next => { self.attributes.class = [...new Set(next)].join(' '); };
    return {
      add: (...names) => save([...list(), ...names]),
      remove: (...names) => save(list().filter(c => !names.includes(c))),
      contains: name => list().includes(name),
      toggle: (name, force) => {
        const has = list().includes(name);
        const on = force === undefined ? !has : Boolean(force);
        save(on ? [...list(), name] : list().filter(c => c !== name));
        return on;
      },
    };
  }
  // A form's controls by name, as document.forms exposes them.
  get elements() {
    const map = {};
    for (const node of this.all('[name]')) map[node.getAttribute('name')] = node;
    return map;
  }
  get action() {
    const value = this.attributes.action || '';
    if (!value) return '';
    try { return new URL(value, 'https://noventix.ir').href; } catch (error) { return value; }
  }
  set action(value) { this.attributes.action = String(value); }
  get href() { return this.attributes.href || ''; }
  set href(value) { this.attributes.href = String(value); }
  scrollIntoView() {}
  setPointerCapture() {}
  setCustomValidity() {}
  checkValidity() { return true; }
  reportValidity() {}
  getBoundingClientRect() {
    // The workbench is the element the dock's ceiling is measured against, so a
    // case about panel heights has to be able to say how tall it is.
    const height = 'data-ws-workbench' in this.attributes ? harnessWorkbenchHeight : 260;
    return {height, width: 280, top: 0, left: 0, bottom: height, right: 280};
  }
  get scrollLeft() { return 0; } set scrollLeft(v) {}
  matches(selector) { return matches(this, selector); }
  closest(selector) { let node = this; while (node) { if (node.matches && node.matches(selector)) return node; node = node.parentNode; } return null; }
  walk(fn) { fn(this); for (const child of [...this.children]) child.walk(fn); }
  all(selector) { const found = []; this.walk(n => { if (n !== this && matches(n, selector)) found.push(n); }); return found; }
  querySelector(selector) { return this.all(selector)[0] || null; }
  querySelectorAll(selector) { return this.all(selector); }
}
function matches(node, selector) {
  return selector.split(',').map(s => s.trim()).filter(Boolean).some(part => {
    // A descendant selector is satisfied when the last compound matches this
    // node and every earlier compound matches one of its ancestors, in order.
    const parts = part.split(/\s+/).filter(Boolean);
    if (parts.length > 1) {
      const ancestors = [];
      for (let up = node.parentNode; up; up = up.parentNode) ancestors.push(up);
      let cursor = 0;
      for (let i = parts.length - 2; i >= 0; i--) {
        let found = -1;
        for (let j = cursor; j < ancestors.length; j++) {
          if (matches(ancestors[j], parts[i])) { found = j; break; }
        }
        if (found < 0) return false;
        cursor = found + 1;
      }
    }
    const last = parts.pop();
    const m = last.match(/^([a-zA-Z]*)((?:\.[\w-]+|#[\w-]+|\[[^\]]+\]|:[a-z-]+)*)$/);
    if (!m) return false;
    const [, tag, rest] = m;
    if (tag && node.tagName !== tag.toUpperCase()) return false;
    for (const cls of (rest.match(/\.[\w-]+/g) || [])) {
      if (!String(node.className || '').split(/\s+/).includes(cls.slice(1))) return false;
    }
    for (const id of (rest.match(/#[\w-]+/g) || [])) {
      if (node.getAttribute('id') !== id.slice(1)) return false;
    }
    for (const bit of rest.match(/\[[^\]]+\]|:[a-z-]+/g) || []) {
      if (bit.startsWith(':')) continue;
      const body = bit.slice(1, -1);
      if (body.includes('=')) {
        const [key, raw] = body.split('=');
        const value = raw.replace(/^['"]|['"]$/g, '');
        const actual = node.getAttribute(key) ?? (key in node ? String(node[key]) : '');
        if (String(actual) !== value) return false;
      } else if (node.getAttribute(body) === null) return false;
    }
    return true;
  });
}

// A deliberately small HTML parser: enough for the markup this page emits
// (no scripts, no comments, no CDATA, attributes always quoted).
function parse(sourceHtml) {
  const root = new Node('body');
  const stack = [root];
  const re = /<(\/?)([a-zA-Z][\w-]*)((?:\s+[\w:-]+(?:\s*=\s*(?:"[^"]*"|'[^']*'|[^\s>]+))?)*)\s*(\/?)>/g;
  let last = 0, m;
  const decode = s => s.replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&#039;/g, "'").replace(/&amp;/g, '&');
  while ((m = re.exec(sourceHtml)) !== null) {
    const between = sourceHtml.slice(last, m.index);
    if (between.trim()) stack[stack.length - 1].append(text(decode(between)));
    last = re.lastIndex;
    const [full, closing, tag, attrs, selfClose] = m;
    if (closing) {
      for (let i = stack.length - 1; i > 0; i--) { if (stack[i].tagName === tag.toUpperCase()) { stack.length = i; break; } }
      continue;
    }
    const node = new Node(tag);
    const attrRe = /([\w:-]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>]+)))?/g;
    let a;
    while ((a = attrRe.exec(attrs)) !== null) {
      const value = decode(a[2] ?? a[3] ?? a[4] ?? '');
      node.setAttribute(a[1], value);
      if (a[1] === 'disabled') node.disabled = true;
      if (a[1] === 'hidden') node.hidden = true;
      if (a[1] === 'value') node.value = value;
    }
    stack[stack.length - 1].append(node);
    if (!selfClose && !VOID.has(tag.toLowerCase())) stack.push(node);
  }
  const tail = sourceHtml.slice(last);
  if (tail.trim()) stack[stack.length - 1].append(text(decode(tail)));
  return root;
}
function text(value) { const n = new Node('#text'); n._text = value; return n; }

// The workbench height a case wants; `boot` sets it and resets it each time.
let harnessWorkbenchHeight = 260;

// ---- Harness -------------------------------------------------------------
const sleep = ms => new Promise(r => setTimeout(r, ms));
const pending = new Set();
async function drain() {
  for (let i = 0; i < 300; i++) { await sleep(1); if (!pending.size) { await sleep(3); if (!pending.size) return; } }
}
const fa = n => Number(n).toLocaleString('fa-IR');

function boot(opts = {}) {
  harnessWorkbenchHeight = Number(opts.workbenchHeight) || 260;
  const dom = parse(html);
  const calls = [];
  const storage = new Map(Object.entries(opts.storage || {}));
  const session = new Map();
  const windowListeners = {};
  // A case may replace or extend the browser globals it needs (a clipboard,
  // for instance); the defaults stay for every other suite.
  const navigator = {onLine: true, ...(opts.navigator || {})};
  const healthy = url =>
    /\/workspace\/runtime/.test(url) ? {python: '3.12.0', packages: {numpy: '2.0.0'}} :
    /\/workspace\/save/.test(url) ? {revision: 6} :
    /\/workspace\/usage/.test(url) ? {
      plan: 'pro', period: {start: '2026-11-01 00:00:00', end: '2026-12-01 00:00:00'},
      storage: {used: 2048, limit: 10485760, remaining: 10483712, project_bytes: 1024, version_bytes: 512, history_bytes: 512, dataset_bytes: 0},
      file: {largest: 1024, limit: 1048576, count: 3},
      processing: {seconds: 90, duration_seconds: 2592000, failed_seconds: 0, failed_runs: 0, open: 0},
      runtime: {runs: 0, peak_memory_bytes: 0, cpu_millis: 0, memory_mb: 512},
      concurrency: {active: 0, limit: 3}, projects: {active: 1, archived: 0, total: 1, limit: 10},
      run_budget: {limit: 50, used: 2, remaining: 48, reset_at: null}, plan_status: {read_only: false},
      cards: [
        {id: 'storage', label: 'فضای ذخیره‌سازی', value: '۲ کیلوبایت', caption: '۲ کیلوبایت از ۱۰ مگابایت', percent: 0, state: 'ok', note: 'پروژه‌ها ۱ کیلوبایت'},
        {id: 'files', label: 'فایل‌ها', value: '۳ فایل', caption: 'بزرگ‌ترین فایل ۱ کیلوبایت از سقف ۱ مگابایت', percent: 0, state: 'ok', note: ''},
        {id: 'projects', label: 'پروژه‌های فعال', value: '۱ از ۱۰', caption: 'سقف پروژهٔ فعال این پلن', percent: 10, state: 'ok', note: ''},
        {id: 'memory', label: 'حافظهٔ هر اجرا', value: '۵۱۲ مگابایت', caption: '', percent: null, state: 'none', note: ''},
      ],
      plan_card: {plan: 'pro', name: 'پرو', state: 'active', starts_at: '2026-11-01 00:00:00', expires_at: '2026-12-01 00:00:00', note: 'فعال تا ۱۴۰۵/۰۹/۱۰'},
    } :
    /workspace\/terminal-(open|state)/.test(url) ? {id: 's1', state: 'open', remaining: 10, policy: {enabled: true, plan: 'pro', seconds: 60}} :
    /\/workspace\/commit-detail\?/.test(url) ? {
      id: 2, seq: 2, revision: 6, message: 'مقابل', created_at: '2026-11-20 10:05:00', author: 'مهدی', reference: 'c0ffee2',
      digest: 'd2', current: true, policy: {enabled: true, plan: 'pro', limit: null},
      snapshot: {ok: true, problems: [], files: 2, bytes: 512},
      summary: {files: 2, folders: 0, bytes: 512, total: 2, shown: 2},
      entries: [{path: 'main.py', kind: 'file', bytes: 300}, {path: 'notes.txt', kind: 'file', bytes: 212}],
    } :
    /\/workspace\/commits\?/.test(url) ? {commits: [
      {id: 2, seq: 2, revision: 6, message: 'مقابل', created_at: '2026-11-20 10:05:00', author: 'مهدی', reference: 'c0ffee2'},
      {id: 1, seq: 1, revision: 5, message: 'پایه', created_at: '2026-11-19 09:00:00', author: 'مهدی', reference: 'c0ffee1'},
    ], total: 2, next: null} :
    // What a restore would change, read before the confirmation is offered.
    /\/workspace\/restore-plan\?/.test(url) ? {
      commit: {id: 2, seq: 2, revision: 6, reference: 'c0ffee2', message: 'مقابل', created_at: '2026-11-20 10:05:00'},
      identical: false,
      changes: {
        files: {added: 1, modified: 1, deleted: 1, renamed: 0, unchanged: 1, total: 4},
        directories: {added: 0, deleted: 1, unchanged: 0},
        entries: [
          {path: 'notes.txt', status: 'added', from_path: null},
          {path: 'main.py', status: 'modified', from_path: null},
          {path: 'old.py', status: 'deleted', from_path: null},
        ],
        total: 3, truncated: false,
      },
      policy: {enabled: true, plan: 'pro', restore: true},
    } :
    /\/workspace\/commit-restore/.test(url) ? {
      revision: 7, restored_from: 2, seq: 9, restored_at: '2026-11-27 10:00:00', entrypoint: 'main.py',
      bytes: 512, origin: 'commit', commit: {id: 2, seq: 2, reference: 'c0ffee2'},
    } :
    /\/workspace\/compare-diff\?/.test(url) ? {
      path: 'main.py', status: 'modified', from_path: null, from_bytes: 280, to_bytes: 300,
      available: true, reason: null, truncated: false, whitespace_only: false, approximate: false,
      lines: [
        {type: 'context', a: 1, b: 1, text: 'print(1)'},
        {type: 'remove', a: 2, b: null, text: 'print(2)'},
        {type: 'add', a: null, b: 2, text: 'print(3)'},
      ],
    } :
    /\/workspace\/compare\?/.test(url) ? {
      from: {id: 1, seq: 1, revision: 5, reference: 'c0ffee1', message: 'پایه', created_at: '2026-11-19 09:00:00'},
      to: {id: 2, seq: 2, revision: 6, reference: 'c0ffee2', message: 'مقابل', created_at: '2026-11-20 10:05:00'},
      identical: false,
      summary: {added: 1, modified: 1, deleted: 0, renamed: 0, unchanged: 0, total: 2},
      directories: {added: 0, deleted: 0}, total: 2, truncated: false, policy: {enabled: true, plan: 'pro'},
      files: [
        {path: 'main.py', status: 'modified', from_path: null, from_bytes: 280, to_bytes: 300},
        {path: 'new.py', status: 'added', from_path: null, from_bytes: null, to_bytes: 40},
      ],
    } :
    /\/workspace\/versions/.test(url) ? {policy: {enabled: true, plan: 'pro', limit: 20}, versions: []} :
    /\/workspace\/datasets-state/.test(url) ? {imports: []} :
    /\/workspace\/datasets-search/.test(url) ? {datasets: [{id: 'owner/iris', description: 'گل‌های آیریس', formats: ['csv'],
      approximate_bytes: 4096, license: 'cc0-1.0', source: 'https://example.invalid/iris'}]} :
    /\/workspace\/datasets-detail/.test(url) ? {id: 'owner/iris', description: 'گل‌های آیریس', formats: ['csv'],
      approximate_bytes: 4096, license: 'cc0-1.0', source: 'https://example.invalid/iris', revision: 'a1b2c3',
      notice: 'فایل‌های کوچک و سازگار با قالب‌های مجاز.', files: [{path: 'iris.csv', size: 4096}]} :
    {files: {'main.py': {kind: 'file', data: Buffer.from("print('main')\n").toString('base64')}}, revision: 5, runner_ready: true, dataset_paths: [],
     plan: {plan: 'pro'}, capabilities: {terminal: true, concurrency: 3, run_per_5h: 50}, budget: {limit: 50, used: 1, remaining: 49, reset_at: null},
     versions: {plan: 'pro', enabled: true, limit: null, days: null}, terminal: {plan: 'pro', enabled: true, full: true},
     usage: {plan: 'pro', storage: {used: 2048, limit: 10485760, project_bytes: 1024, version_bytes: 512, history_bytes: 512}, file: {count: 1, largest: 30, limit: 1048576},
       processing: {seconds: 30, duration_seconds: 2592000, failed_runs: 0, failed_seconds: 0}, runtime: {runs: 1, peak_memory_bytes: 1024, cpu_millis: 0, memory_mb: 512},
       concurrency: {active: 0, limit: 3}, projects: {active: 1, archived: 0, total: 1, limit: 10}, run_budget: {limit: 50, used: 1, remaining: 49, reset_at: null}, plan_status: {read_only: false}},
     projects: {open: 1, limit: 10}, multi_file: {granted: true, limit: null, files: 1, multi_file: false, blocked: false}, plan_status: {read_only: false},
     challenge: {key: 'py-hello', title: 'چالش نمونه', xp: 25, completed: false, collected_xp: 0, total_xp: 0, criteria: [
       {id: 'c1', order: 1, title: 'خروجی فقط کلید message را با مقدار متنی دارد.'},
       {id: 'c2', order: 2, title: 'برای هر نام معتبر، پیام «سلام، <نام>!» با نام بدون فاصلهٔ دو طرف ساخته می‌شود.'},
       {id: 'c3', order: 3, title: 'نام خالی یا فقط فاصله، به‌جای پیام ناقص، «دوست» را در پیام می‌گذارد.'},
     ]}};
  async function fetch(url, init) {
    calls.push({url, body: init && init.body});
    // The token covers the whole answer, including a test that makes it slow:
    // drain() means "nothing is still in flight", so a delayed answer must keep
    // the page busy for as long as the delay lasts.
    const token = {};
    pending.add(token);
    try {
      await sleep(1);
      const behaviour = opts.fetch ? await opts.fetch(url, init, calls) : undefined;
      if (behaviour instanceof Error) throw behaviour;
      const spec = behaviour || {};
      if (spec.reject) throw new TypeError('Failed to fetch');
      return {
        ok: spec.ok !== false,
        status: spec.status || (spec.ok === false ? 422 : 200),
        headers: {get: () => spec.type || 'application/json'},
        json: async () => (spec.body === undefined ? healthy(url) : spec.body),
      };
    } finally { pending.delete(token); }
  }
  const style = new Node('style');
  const documentListeners = {};
  const context = {
    document: {
      body: dom,
      documentElement: new Node('html'),
      get activeElement() { return activeElement; },
      addEventListener: (type, fn) => { (documentListeners[type] ||= []).push(fn); },
      removeEventListener: (type, fn) => { documentListeners[type] = (documentListeners[type] || []).filter(f => f !== fn); },
      querySelector: s => s === '[data-ws-project]' ? dom.querySelector('[data-ws-project]') : dom.querySelector(s),
      querySelectorAll: s => s === '[data-ws-project]' ? dom.querySelectorAll('[data-ws-project]') : dom.querySelectorAll(s),
      createElement: tag => new Node(tag),
      createDocumentFragment: () => new Node('fragment'),
    },
    Event,
    // The workspace talks to the notebook surface with CustomEvent; the DOM
    // double only needs the type and the detail it carries.
    CustomEvent: class { constructor(type, init = {}) { this.type = type; this.detail = init.detail; } },
    navigator, fetch,
    FormData: class { constructor() { this.data = new Map(); } append(k, v) { this.data.set(k, v); } },
    AbortController: class { constructor() { this.signal = {}; } abort() {} },
    setTimeout, clearTimeout,
    console,
    performance: {now: () => Date.now()},
    crypto: {randomUUID: () => '0000-1111'},
    sessionStorage: {getItem: k => session.get(k) ?? null, setItem: (k, v) => session.set(k, v)},
    localStorage: {getItem: k => storage.get(k) ?? null, setItem: (k, v) => storage.set(k, v), removeItem: k => storage.delete(k)},
    location: {assign() {}},
    confirm: opts.confirm || (() => true),
    alert() {}, prompt: () => null,
    getComputedStyle: node => node.style,
    URL: {createObjectURL: () => 'blob:x', revokeObjectURL() {}},
    Blob: class {}, TextEncoder, TextDecoder, atob, btoa,
    window: {addEventListener: (t, fn) => { (windowListeners[t] ||= []).push(fn); }, innerWidth: opts.innerWidth || 1440, innerHeight: 900},
    matchMedia: () => ({matches: false, addEventListener() {}}),
    requestAnimationFrame: fn => setTimeout(fn, 0),
  };
  context.globalThis = context; context.self = context;
  vm.createContext(context);
  vm.runInContext(source, context, {filename: SCRIPT});
  const root = dom.querySelector('[data-ws-project]');
  const hook = name => root.querySelector('[data-ws-' + name + ']');
  return {dom, root, calls, hook, storage, session, windowListeners, navigator, documentListeners,
    get activeElement() { return activeElement; }, setActive(node) { activeElement = node; }};
}


// A boot() for a page other than the workspace: same DOM double and parser,
// but no workspace-shaped requests or hooks. The caller supplies the script,
// the markup and whatever globals the page's own script expects.
function bootPage(opts) {
  const dom = parse(opts.markup || html);
  const listeners = {};
  const root = opts.rootSelector ? dom.querySelector(opts.rootSelector) : dom.querySelector('body');
  const documentElement = new Node('html');
  const context = {
    document: {
      documentElement,
      querySelector: s => (opts.rootSelector && s === opts.rootSelector) ? root : dom.querySelector(s),
      querySelectorAll: s => dom.querySelectorAll(s),
      createElement: tag => new Node(tag),
      createElementNS: (ns, tag) => new Node(tag),
      createDocumentFragment: () => new Node('fragment'),
    },
    navigator: {onLine: true},
    setTimeout, clearTimeout, console,
    getComputedStyle: node => node.style,
    window: {addEventListener: (t, fn) => { (listeners[t] ||= []).push(fn); }, innerWidth: 1440, innerHeight: 900},
    matchMedia: () => ({matches: false, addEventListener() {}}),
    requestAnimationFrame: fn => setTimeout(fn, 0),
    ...(opts.globals || {}),
  };
  context.globalThis = context; context.self = context;
  vm.createContext(context);
  vm.runInContext(opts.source, context, {filename: opts.filename || 'page.js'});
  return {dom, root, documentElement, listeners, context};
}

module.exports = {boot, bootPage, drain, sleep, fa, Node, parse, source, html};
