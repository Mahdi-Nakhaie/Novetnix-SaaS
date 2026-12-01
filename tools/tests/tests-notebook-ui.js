// Notebook front-end behaviour, against the shipped script.
//
// The real notebook.js is executed in a small DOM double with a stubbed fetch
// and a controlled clock, so what is tested is the script that ships: how it
// opens the file the explorer selected, renders the document the server
// returns, in what order it runs cells, how it shows an output, how it escapes
// markdown and what it sends when the file is saved. No browser is opened.
//
// The workspace only ever talks to this surface through one element: it
// dispatches `ws:notebook` with an instruction and reads `ws:notebook-state`
// back. The test drives exactly that contract, so a change that breaks the
// bridge fails here rather than in a tab.

'use strict';
const fs = require('fs');
const vm = require('vm');
const path = require('path');

const SCRIPT = process.env.NB_SCRIPT || path.join(__dirname, '../../public/assets/notebook.js');

let pass = 0; let fail = 0;
function ok(condition, label) {
  if (condition) { pass += 1; console.log('  ok  ' + label); }
  else { fail += 1; console.log('  FAIL ' + label); }
}
function same(got, want, label) {
  const a = JSON.stringify(got); const b = JSON.stringify(want);
  if (a === b) { pass += 1; console.log('  ok  ' + label); }
  else { fail += 1; console.log('  FAIL ' + label + '\n        got ' + a + '\n        want ' + b); }
}

// ---- DOM double ----------------------------------------------------------
const kebab = name => name.replace(/[A-Z]/g, c => '-' + c.toLowerCase());
function matches(element, selector) {
  const sel = selector.trim();
  if (sel.startsWith('[')) {
    const found = /^\[([\w-]+)(?:="([^"]*)")?\]$/.exec(sel);
    if (!found) throw new Error('unsupported selector ' + sel);
    const value = element.getAttribute(found[1]);
    return found[2] === undefined ? value !== null : value === found[2];
  }
  if (sel.startsWith('.')) return element.className.split(/\s+/).includes(sel.slice(1));
  return element.tagName === sel.toUpperCase();
}
class El {
  constructor(tag) {
    this.tagName = String(tag).toUpperCase();
    this._attrs = {};
    this.childNodes = [];
    this.parentNode = null;
    this.listeners = {};
    this._text = '';
    this.value = '';
    this.hidden = false;
    this.disabled = false;
    this.dir = '';
    this.selectionStart = 0;
    this.selectionEnd = 0;
    this.style = {
      props: {},
      setProperty(name, value) { this.props[name] = String(value); },
      getPropertyValue(name) { return this.props[name] || ''; },
    };
    this.dataset = new Proxy({}, {
      get: (_, key) => this.getAttribute('data-' + kebab(String(key))),
      set: (_, key, value) => { this.setAttribute('data-' + kebab(String(key)), String(value)); return true; },
      has: (_, key) => this.getAttribute('data-' + kebab(String(key))) !== null,
    });
    this.classList = {
      toggle: (name, on) => {
        const set = new Set(this.className.split(/\s+/).filter(Boolean));
        if (on === undefined ? !set.has(name) : on) { set.add(name); this.className = [...set].join(' '); }
        else { set.delete(name); this.className = [...set].join(' '); }
      },
      add: name => this.classList.toggle(name, true),
      remove: name => this.classList.toggle(name, false),
      contains: name => this.className.split(/\s+/).includes(name),
    };
  }
  get className() { return this.getAttribute('class') || ''; }
  set className(value) { this.setAttribute('class', value); }
  get textContent() { return this.childNodes.length ? this.childNodes.map(node => node.textContent).join('') : this._text; }
  set textContent(value) { this.childNodes = []; this._text = String(value); }
  setAttribute(name, value) { if (value === null) delete this._attrs[name]; else this._attrs[name] = String(value); }
  getAttribute(name) { return Object.prototype.hasOwnProperty.call(this._attrs, name) ? this._attrs[name] : null; }
  removeAttribute(name) { delete this._attrs[name]; }
  appendChild(child) { child.parentNode = this; this.childNodes.push(child); return child; }
  append(...children) { children.forEach(child => this.appendChild(child)); }
  replaceChildren(...children) { this.childNodes = []; this._text = ''; children.forEach(child => this.appendChild(child)); }
  setRangeText(text, start, end) {
    this.value = this.value.slice(0, start) + text + this.value.slice(end);
    this.selectionStart = this.selectionEnd = start + text.length;
  }
  focus() { document.activeElement = this; document.activeElement?.fire?.('focus'); }
  setSelectionRange(start, end) { this.selectionStart = start; this.selectionEnd = end; }
  scrollIntoView() { this.scrolled = true; }
  addEventListener(type, handler) { (this.listeners[type] = this.listeners[type] || []).push(handler); }
  dispatchEvent(event) { (this.listeners[event.type] || []).slice().forEach(handler => handler(event)); return true; }
  async fire(type, event = {}) {
    const detail = Object.assign({type, preventDefault() {}, stopPropagation() {}}, event);
    for (const handler of this.listeners[type] || []) await handler(detail);
    return detail;
  }
  descendants() {
    const all = [];
    const walk = node => node.childNodes.forEach(child => { all.push(child); walk(child); });
    walk(this);
    return all;
  }
  querySelectorAll(selector) { return this.descendants().filter(node => matches(node, selector)); }
  querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
  closest(selector) {
    let node = this;
    while (node) { if (matches(node, selector)) return node; node = node.parentNode; }
    return null;
  }
}
const documentListeners = {};
const document = { activeElement: null, body: new El('body'),
  addEventListener(type, fn) { (documentListeners[type] ||= []).push(fn); },
  fire(type, detail) { (documentListeners[type] || []).slice().forEach(fn => fn({type, detail})); } };
document.createElement = tag => new El(tag);
document.createTextNode = text => { const node = new El('#text'); node._text = String(text); return node; };
document.querySelector = selector => document.body.querySelector(selector);
document.querySelectorAll = selector => document.body.querySelectorAll(selector);

// ---- clock and transport -------------------------------------------------
let clock = 0; let timerId = 0; let timers = [];
const setTimeoutFake = (fn, ms) => { const id = ++timerId; timers.push({id, at: clock + (ms || 0), fn}); return id; };
const clearTimeoutFake = id => { timers = timers.filter(timer => timer.id !== id); };
const flush = () => new Promise(resolve => setImmediate(resolve));
async function advance(ms) {
  const end = clock + ms;
  for (;;) {
    await flush();
    const due = timers.filter(timer => timer.at <= end).sort((a, b) => a.at - b.at)[0];
    if (!due) break;
    timers = timers.filter(timer => timer !== due);
    clock = due.at;
    due.fn();
  }
  clock = end;
  await flush();
}

class FormDataDouble {
  constructor() { this.fields = {}; }
  set(key, value) { this.fields[key] = String(value); }
  get(key) { return Object.prototype.hasOwnProperty.call(this.fields, key) ? this.fields[key] : null; }
}
const calls = [];
const docs = {};
let projectRevision = 40;
const results = new Map();
const json = (status, body) => Promise.resolve({
  ok: status >= 200 && status < 300, status,
  headers: {get: () => 'application/json; charset=utf-8'},
  json: () => Promise.resolve(body),
});
const query = url => Object.fromEntries(new URL(url, 'https://example.test').searchParams);
async function fetchStub(url, options) {
  const body = options && options.body ? options.body.fields : {};
  calls.push({url, method: options && options.method, body});
  if (url.startsWith('/workspace/notebook?id=')) {
    const which = query(url).document || '';
    const doc = docs[which];
    if (!doc) return json(422, {error: 'مسیر نوتبوک معتبر نیست.'});
    return json(200, JSON.parse(JSON.stringify(doc)));
  }
  if (url.startsWith('/workspace/notebook-save')) {
    const doc = docs[body.document];
    doc.revision += 1;
    doc.cells = JSON.parse(body.cells);
    return json(200, {saved: true, revision: doc.revision, path: body.document});
  }
  if (url.startsWith('/workspace/notebook-file-save')) {
    const doc = docs[body.document];
    if (!doc) return json(422, {error: 'این سند به فایلی از پروژه متصل نیست.'});
    projectRevision += 1;
    const written = JSON.stringify({nbformat: 4, cells: doc.cells});
    return json(200, {saved: true, path: body.document, bytes: written.length, data: Buffer.from(written).toString('base64'), revision: projectRevision});
  }
  if (url.startsWith('/workspace/notebook-warm')) {
    // The server decides; the stub answers with the document's own kernel, the
    // way the backend reads it from the runner, and a free slot on the host.
    const doc = docs[body.document || ''];
    return json(200, {kernel: (doc && doc.kernel) || {id: 'k-warm', state: 'idle', execution_count: 0, error: ''}, can_run: true, runner_ready: true});
  }
  if (url.startsWith('/workspace/notebook-execute')) {
    const token = 'tok-' + body.cell + '-' + calls.filter(call => call.url.includes('notebook-execute')).length;
    results.set(token, {state: 'done', cell: body.cell, execution_count: 1,
      output: {status: 'ok', stdout: 'ran ' + body.cell + '\n', stderr: '', error: '', result: null, images: [], truncated: false}});
    return json(202, {cell: body.cell, token, kernel: {state: 'starting'}, seconds: 10});
  }
  if (url.startsWith('/workspace/notebook-cell')) {
    const token = query(url).token;
    return json(200, results.get(token) || {state: 'running'});
  }
  if (url.startsWith('/workspace/notebook-clear')) {
    const doc = docs[body.document];
    if (body.cell) delete doc.outputs[body.cell]; else doc.outputs = {};
    return json(200, {cleared: body.cell || 'all'});
  }
  if (url.startsWith('/workspace/notebook-interrupt')) return json(200, {kernel: {state: 'interrupted'}});
  if (url.startsWith('/workspace/notebook-restart')) {
    docs[body.document].kernel = {state: 'starting', execution_count: 0};
    return json(200, {kernel: {state: 'starting'}, execution_count: 0});
  }
  return json(404, {error: 'unexpected ' + url});
}

// ---- the page the server renders ----------------------------------------
const cellIds = ['11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222', '33333333-3333-4333-8333-333333333333'];
const shell = new El('main'); shell.className = 'ws-shell'; shell.dataset.csrf = 'test-token';
const main = new El('section'); main.className = 'ws-main';
const notebook = new El('section'); notebook.className = 'ws-notebook';
notebook.dataset.wsNotebook = ''; notebook.dataset.wsNbProject = '7'; notebook.hidden = true;
const head = new El('header'); head.className = 'ws-nb-head';
const nameNode = new El('h2'); nameNode.dataset.wsNbName = '';
head.appendChild(nameNode);
head.appendChild(el('span', {'data-ws-nb-dot': ''}));
head.appendChild(el('span', {'data-ws-nb-state': ''}));
head.appendChild(el('span', {'data-ws-nb-meta': ''}));
const saveNode = new El('p'); saveNode.dataset.wsNbSave = '';
head.appendChild(saveNode);
const toolbar = new El('div'); toolbar.className = 'ws-nb-toolbar';
const cellsNode = new El('div'); cellsNode.dataset.wsNbCells = '';
const empty = new El('p'); empty.dataset.wsNbEmpty = ''; empty.hidden = true;
notebook.appendChild(head); notebook.appendChild(toolbar); notebook.appendChild(empty); notebook.appendChild(cellsNode);
main.appendChild(notebook);
shell.appendChild(main);
document.body.appendChild(shell);
function el(tag, attributes) {
  const node = new El(tag);
  Object.entries(attributes || {}).forEach(([key, value]) => node.setAttribute(key, value));
  return node;
}
// The toolbar exactly as ws_notebook_view() renders it: document actions with
// words on the left, run actions as icons on the right, and the interrupt
// control in the header that exists only while a cell runs.
const toolButtons = {};
['add-code', 'add-markdown', 'up', 'down', 'type', 'remove', 'clear'].forEach(name => {
  const button = el('button', {'data-ws-nb': name, 'data-ws-nb-needs': 'cell'});
  toolButtons[name] = button;
  toolbar.appendChild(button);
});
['run', 'run-next', 'run-all', 'restart'].forEach(name => {
  const button = el('button', {'data-ws-nb': name});
  toolButtons[name] = button;
  toolbar.appendChild(button);
});
const interrupt = el('button', {'data-ws-nb': 'interrupt', 'data-ws-nb-interrupt': ''});
interrupt.hidden = true;
toolButtons.interrupt = interrupt;
head.appendChild(interrupt);

// ---- the documents the server returns -----------------------------------
const makeDoc = (which, cells, outputs) => ({
  project: 7, path: which, revision: 4, runner_ready: true, can_run: true, seconds: 10,
  kernel: {id: 'k-' + which, state: 'idle', execution_count: 2, error: ''},
  cells, outputs, pending: null,
});
docs['analysis.ipynb'] = makeDoc('analysis.ipynb', [
  {id: cellIds[0], type: 'code', source: 'x = 100'},
  {id: cellIds[1], type: 'markdown', source: '# عنوان\n**پررنگ** و <script>alert(1)</script>'},
  {id: cellIds[2], type: 'code', source: 'print(x)'},
], {[cellIds[0]]: {status: 'error', stdout: '', stderr: '', error: 'NameError: name x is not defined',
  result: null, images: [], truncated: false}});
docs['other.ipynb'] = makeDoc('other.ipynb', [{id: '99999999-9999-4999-8999-999999999999', type: 'code', source: 'print("other")'}], {});

// ---- run the shipped script ---------------------------------------------
class CustomEventDouble {
  constructor(type, init) { this.type = type; this.detail = init && init.detail; }
  preventDefault() {}
}
const context = {
  document, window: {addEventListener() {}, confirm: () => true},
  fetch: fetchStub, FormData: FormDataDouble, crypto: {randomUUID: () => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'},
  setTimeout: setTimeoutFake, clearTimeout: clearTimeoutFake, console, CustomEvent: CustomEventDouble,
  encodeURIComponent, Promise, Set, Map, JSON, Object, Array, String, Number, Math, Boolean, Error, Date, URL,
};
vm.createContext(context);
vm.runInContext(fs.readFileSync(SCRIPT, 'utf8'), context, {filename: SCRIPT});

const tell = detail => notebook.dispatchEvent(new CustomEventDouble('ws:notebook', {detail}));
const states = [];
notebook.addEventListener('ws:notebook-state', event => states.push(event.detail));

(async () => {
  console.log('-- entering the workspace');
  // The interpreter is asked for as soon as the script starts, not when the
  // first cell runs: one call, for the project's own notebook, and the header
  // already reads ready.
  await advance(10);
  const warmCalls = calls.filter(call => call.url.startsWith('/workspace/notebook-warm'));
  same(warmCalls.length, 1, 'entering the workspace asks for the kernel once');
  same(warmCalls[0].body.document, '', 'the project notebook is the document warmed');
  same(notebook.querySelector('[data-ws-nb-state]').textContent, 'هسته: آماده', 'the header shows the kernel ready before any cell runs');
  same(notebook.dataset.kernel, 'idle', 'the surface carries the state the top bar repeats');

  console.log('-- opening a notebook file');
  ok(notebook.hidden, 'the notebook surface starts hidden');
  calls.length = 0;
  tell({type: 'open', path: 'analysis.ipynb'});
  await advance(10);
  ok(!notebook.hidden, 'opening an .ipynb shows the surface');
  same(query(calls.find(call => call.url.startsWith('/workspace/notebook?id=')).url).document, 'analysis.ipynb', 'the read names the file it opens');
  same(cellsNode.querySelectorAll('.ws-nb-cell').length, 3, 'every saved cell is rendered');
  same(cellsNode.querySelectorAll('.ws-nb-cell__index').map(node => node.textContent), ['[۱]', '[۲]', '[۳]'], 'cells are numbered in document order');
  same(nameNode.textContent, 'analysis.ipynb', 'the header names the open file');
  same(notebook.querySelector('[data-ws-nb-state]').textContent, 'هسته: آماده', 'the kernel state is shown in words');
  same(notebook.querySelector('[data-ws-nb-meta]').textContent, '۰۲ اجرا', 'the execution count is shown');
  same(saveNode.dataset.state, 'saved', 'a file that matches its saved copy says so');
  same(states.at(-1), {path: 'analysis.ipynb', dirty: false}, 'the tab is told the file is on disk');

  console.log('-- markdown');
  const markdown = cellsNode.querySelectorAll('.ws-md')[0];
  ok(markdown !== undefined, 'a markdown cell has a rendered preview');
  ok(markdown.textContent.includes('<script>alert(1)</script>'), 'angle brackets stay text, not markup');
  same(markdown.querySelectorAll('script').length, 0, 'no script element is created from cell text');
  ok(markdown.textContent.includes('عنوان'), 'the heading text is rendered');

  console.log('-- saved output');
  const errorOut = cellsNode.querySelector('[data-ws-nb-out="' + cellIds[0] + '"]');
  ok(errorOut.textContent.includes('NameError'), 'a saved traceback is shown under its cell');
  same(errorOut.dataset.status, 'error', 'the output carries its status for styling');

  console.log('-- running one cell');
  calls.length = 0;
  const first = cellsNode.querySelector('[data-ws-nb-source="' + cellIds[0] + '"]');
  await first.fire('keydown', {key: 'Enter', ctrlKey: true});
  await advance(5000);
  same(calls.filter(call => call.url.includes('notebook-execute')).length, 1, 'Ctrl+Enter starts exactly one cell');
  const execute = calls.find(call => call.url.includes('notebook-execute'));
  same(execute.body.cell, cellIds[0], 'the focused cell is the one that ran');
  same(execute.body.code, 'x = 100', 'the cell text is what the editor holds');
  same(execute.body.document, 'analysis.ipynb', 'the run names the open notebook');
  same(query(calls.find(call => call.url.includes('notebook-cell')).url).document, 'analysis.ipynb', 'the poll reads the same notebook');
  const ranOut = cellsNode.querySelector('[data-ws-nb-out="' + cellIds[0] + '"]');
  ok(ranOut.textContent.includes('ran ' + cellIds[0]), 'the new output replaces the old one under the same cell');
  same(notebook.querySelector('[data-ws-nb-state]').textContent, 'هسته: آماده', 'the kernel returns to ready after a cell');
  same(states.at(-1).dirty, true, 'a new output marks the file as behind its saved copy');

  console.log('-- running everything and moving on');
  calls.length = 0;
  await toolButtons['run-all'].fire('click');
  await advance(20000);
  same(calls.filter(call => call.url.includes('notebook-execute')).map(call => call.body.cell), [cellIds[0], cellIds[2]], 'Run All runs code cells in document order and skips markdown');
  same(toolButtons.run.disabled, false, 'the run controls come back when the queue is empty');
  // Run and next: the cell runs, then the following cell takes the focus, so
  // a reader can walk a notebook with one key.
  calls.length = 0;
  await first.fire('focus');
  await toolButtons['run-next'].fire('click');
  await advance(5000);
  same(calls.filter(call => call.url.includes('notebook-execute')).map(call => call.body.cell), [cellIds[0]], 'run and next runs the selected cell only');
  ok(document.activeElement === cellsNode.querySelector('[data-ws-nb-source="' + cellIds[1] + '"]'), 'run and next moves the focus to the following cell');
  await first.fire('focus');

  console.log('-- autosave');
  calls.length = 0;
  const second = cellsNode.querySelector('[data-ws-nb-source="' + cellIds[2] + '"]');
  second.value = 'print(x + 1)';
  await second.fire('input');
  await advance(1500);
  const saveCall = calls.find(call => call.url.includes('notebook-save'));
  ok(Boolean(saveCall), 'editing a cell schedules a save');
  const savedCells = JSON.parse(saveCall.body.cells);
  same(savedCells[2].source, 'print(x + 1)', 'the saved document holds the new text');
  same(saveCall.body.revision, '4', 'the save names the revision it was built on');
  same(saveCall.body.document, 'analysis.ipynb', 'the save names the file it belongs to');
  same(Object.keys(saveCall.body).sort(), ['cells', 'csrf', 'document', 'id', 'revision'], 'autosave sends only the fields the endpoint accepts');

  console.log('-- writing the .ipynb');
  calls.length = 0;
  let written = null;
  tell({type: 'save', path: 'analysis.ipynb', resolve: answer => { written = answer; }, reject: error => { written = {error}; }});
  await advance(10);
  const write = calls.find(call => call.url.includes('notebook-file-save'));
  ok(Boolean(write), 'a save request writes the file');
  same(write.body.document, 'analysis.ipynb', 'the write names the open file');
  ok(written && !written.error, 'the workspace gets the answer it waited for');
  ok(written && typeof written.data === 'string' && written.data.length > 0, 'the answer carries the bytes the server wrote');
  same(written && written.revision, 41, 'the answer carries the project revision');
  same(states.at(-1).dirty, false, 'the tab is told the file is now on disk');
  same(saveNode.dataset.state, 'saved', 'the header agrees with the tab');

  console.log('-- adding, moving and changing a cell');
  await toolButtons['add-markdown'].fire('click');
  same(cellsNode.querySelectorAll('.ws-nb-cell').length, 4, 'a markdown cell can be added');
  same(cellsNode.querySelectorAll('.ws-nb-cell').map(node => node.dataset.type), ['code', 'markdown', 'markdown', 'code'], 'the new cell lands after the selected one');
  const lastCell = cellsNode.querySelectorAll('.ws-nb-cell')[3];
  await lastCell.querySelector('[data-nb-cell="up"]').fire('click');
  same(cellsNode.querySelectorAll('.ws-nb-cell').map(node => node.dataset.type), ['code', 'markdown', 'code', 'markdown'], 'a cell can be moved up without losing the others');
  ok(Boolean(cellsNode.querySelector('.is-selected')), 'the moved cell stays selected');
  toolButtons['type'].disabled = false;
  await toolButtons['type'].fire('click');
  await advance(10);
  same(cellsNode.querySelector('.is-selected').dataset.type, 'markdown', 'the selected code cell becomes a markdown cell');
  await toolButtons['type'].fire('click');
  await advance(10);
  same(cellsNode.querySelector('.is-selected').dataset.type, 'code', 'and back again');

  console.log('-- clearing an output');
  calls.length = 0;
  const firstIndex = cellsNode.querySelector('[data-ws-nb-source="' + cellIds[0] + '"]');
  await firstIndex.fire('focus');
  await toolButtons['clear'].fire('click');
  await advance(10);
  same(cellsNode.querySelector('[data-ws-nb-out="' + cellIds[0] + '"]').textContent, '', 'the selected cell loses its output');
  ok(calls.some(call => call.url.includes('notebook-clear') && call.body.cell === cellIds[0]), 'the clear is stored, not only hidden');

  console.log('-- switching files');
  calls.length = 0;
  const third = cellsNode.querySelector('[data-ws-nb-source="' + cellIds[2] + '"]');
  third.value = 'print("unsaved edit")';
  await third.fire('input');
  tell({type: 'open', path: 'other.ipynb'});
  await advance(20);
  ok(calls.some(call => call.url.includes('notebook-save') && call.body.document === 'analysis.ipynb'), 'the file that is leaving is flushed before the next one opens');
  same(query(calls.find(call => call.url.startsWith('/workspace/notebook?id=')).url).document, 'other.ipynb', 'the new file is read by its path');
  same(cellsNode.querySelectorAll('.ws-nb-cell').length, 1, 'the new file replaces the cells on screen');
  same(nameNode.textContent, 'other.ipynb', 'the header follows the file');

  console.log('-- kernel controls');
  tell({type: 'open', path: 'analysis.ipynb'});
  await advance(20);
  calls.length = 0;
  await toolButtons['restart'].fire('click');
  await advance(10);
  const restart = calls.find(call => call.url.includes('notebook-restart'));
  same(restart.body.document, 'analysis.ipynb', 'restart names the notebook whose kernel it restarts');
  same(notebook.querySelector('[data-ws-nb-state]').textContent, 'هسته: در حال راه‌اندازی', 'restart shows the kernel starting again');
  ok(cellsNode.querySelectorAll('.ws-nb-cell').length === docs['analysis.ipynb'].cells.length, 'restarting the kernel keeps every cell and its source');

  console.log('-- closing');
  tell({type: 'close', path: 'analysis.ipynb'});
  await advance(10);
  ok(true, 'closing the surface does not throw on a clean document');

  console.log('');
  console.log('notebook-ui: ' + pass + ' passed, ' + fail + ' failed');
  process.exit(fail === 0 ? 0 : 1);
})();
