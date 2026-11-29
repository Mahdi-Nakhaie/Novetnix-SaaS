// Notebook front-end behaviour, against the shipped script.
//
// The real notebook.js is executed in a small DOM double with a stubbed fetch
// and a controlled clock, so what is tested is the script that ships: how it
// renders the document the server returns, in what order it runs cells, how it
// shows an output and how it escapes markdown. No browser is opened.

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
  focus() { document.activeElement = this; }
  setSelectionRange(start, end) { this.selectionStart = start; this.selectionEnd = end; }
  addEventListener(type, handler) { (this.listeners[type] = this.listeners[type] || []).push(handler); }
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
let doc = null;
const results = new Map();
const json = (status, body) => Promise.resolve({
  ok: status >= 200 && status < 300, status,
  headers: {get: () => 'application/json; charset=utf-8'},
  json: () => Promise.resolve(body),
});
async function fetchStub(url, options) {
  const body = options && options.body ? options.body.fields : {};
  calls.push({url, method: options && options.method, body});
  if (url.startsWith('/workspace/notebook?id=')) return json(200, JSON.parse(JSON.stringify(doc)));
  if (url.startsWith('/workspace/notebook-save')) return json(200, {saved: true, revision: (doc.revision += 1)});
  if (url.startsWith('/workspace/notebook-execute')) {
    const token = 'tok-' + body.cell + '-' + calls.filter(c => c.url.includes('notebook-execute')).length;
    results.set(token, {state: 'done', cell: body.cell, execution_count: 1,
      output: {status: 'ok', stdout: 'ran ' + body.cell + '\n', stderr: '', error: '', result: null, images: [], truncated: false}});
    return json(202, {cell: body.cell, token, kernel: {state: 'starting'}, seconds: 10});
  }
  if (url.startsWith('/workspace/notebook-cell')) {
    const token = decodeURIComponent(url.split('token=')[1]);
    return json(200, results.get(token) || {state: 'running'});
  }
  if (url.startsWith('/workspace/notebook-clear')) {
    delete doc.outputs[body.cell];
    if (!body.cell) doc.outputs = {};
    return json(200, {cleared: body.cell || 'all'});
  }
  if (url.startsWith('/workspace/notebook-interrupt')) return json(200, {kernel: {state: 'interrupted'}});
  if (url.startsWith('/workspace/notebook-restart')) return json(200, {kernel: {state: 'starting'}, execution_count: 0});
  if (url.startsWith('/workspace/notebook-shutdown')) return json(200, {kernel: {state: 'stopped'}});
  return json(404, {error: 'unexpected ' + url});
}

// ---- the page the server renders ----------------------------------------
const cellIds = ['11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222', '33333333-3333-4333-8333-333333333333'];
const shell = new El('main'); shell.className = 'ws-shell'; shell.dataset.csrf = 'test-token';
const main = new El('section'); main.className = 'ws-main';
const notebook = new El('section'); notebook.className = 'ws-notebook';
notebook.dataset.wsNotebook = ''; notebook.dataset.wsNbProject = '7'; notebook.hidden = true;
const head = new El('header'); head.className = 'ws-nb-head';
head.appendChild(el('span', {'data-ws-nb-dot': ''}));
head.appendChild(el('span', {'data-ws-nb-state': ''}));
head.appendChild(el('span', {'data-ws-nb-meta': ''}));
const toolbar = new El('div'); toolbar.className = 'ws-nb-toolbar';
const saveNode = new El('p'); saveNode.dataset.wsNbSave = '';
toolbar.appendChild(saveNode);
const cellsNode = new El('div'); cellsNode.dataset.wsNbCells = '';
const empty = new El('p'); empty.dataset.wsNbEmpty = ''; empty.hidden = true;
notebook.appendChild(head); notebook.appendChild(toolbar); notebook.appendChild(cellsNode); notebook.appendChild(empty);
const switchFile = new El('button'); switchFile.dataset.wsNbSwitch = 'file';
const switchNotebook = new El('button'); switchNotebook.dataset.wsNbSwitch = 'notebook';
main.appendChild(notebook);
shell.appendChild(main);
document.body.appendChild(shell);
document.body.appendChild(switchFile);
document.body.appendChild(switchNotebook);
function el(tag, attributes) {
  const node = new El(tag);
  Object.entries(attributes || {}).forEach(([key, value]) => node.setAttribute(key, value));
  return node;
}
const toolButtons = {};
['run', 'run-below', 'run-all', 'interrupt', 'restart', 'shutdown', 'add-code', 'add-markdown', 'clear-all'].forEach(name => {
  const button = el('button', {'data-ws-nb': name});
  button.disabled = name === 'interrupt';
  toolButtons[name] = button;
  toolbar.appendChild(button);
});

// ---- the document the server returns ------------------------------------
doc = {
  project: 7, revision: 4, runner_ready: true, can_run: true, seconds: 10,
  kernel: {id: 'k-1', state: 'idle', execution_count: 2, error: ''},
  cells: [
    {id: cellIds[0], type: 'code', source: 'x = 100'},
    {id: cellIds[1], type: 'markdown', source: '# عنوان\n**پررنگ** و <script>alert(1)</script>'},
    {id: cellIds[2], type: 'code', source: 'print(x)'},
  ],
  outputs: {[cellIds[0]]: {status: 'error', stdout: '', stderr: '', error: 'NameError: name x is not defined',
    result: null, images: [], truncated: false}},
  pending: null,
};

// ---- run the shipped script ---------------------------------------------
const context = {
  document, window: {addEventListener() {}, confirm: () => true},
  fetch: fetchStub, FormData: FormDataDouble, crypto: {randomUUID: () => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'},
  setTimeout: setTimeoutFake, clearTimeout: clearTimeoutFake, console,
  encodeURIComponent, Promise, Set, Map, JSON, Object, Array, String, Number, Math, Boolean, Error, Date,
};
vm.createContext(context);
vm.runInContext(fs.readFileSync(SCRIPT, 'utf8'), context, {filename: SCRIPT});

(async () => {
  console.log('-- opening the notebook');
  ok(notebook.hidden, 'the notebook surface starts hidden');
  await switchNotebook.fire('click');
  await advance(10);
  ok(!notebook.hidden, 'choosing the notebook shows it');
  same(main.dataset.wsMode, 'notebook', 'the editor switches to notebook mode');
  same(cellsNode.querySelectorAll('.ws-nb-cell').length, 3, 'every saved cell is rendered');
  const labels = cellsNode.querySelectorAll('.ws-nb-cell__index').map(node => node.textContent);
  same(labels, ['[1]', '[2]', '[3]'], 'cells are numbered in document order');
  same(notebook.querySelector('[data-ws-nb-state]').textContent, 'هسته: آماده', 'the kernel state is shown in words');
  same(notebook.querySelector('[data-ws-nb-meta]').textContent, '۰۲ اجرا', 'the execution count is shown');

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
  same(calls.find(call => call.url.includes('notebook-execute')).body.cell, cellIds[0], 'the focused cell is the one that ran');
  same(calls.find(call => call.url.includes('notebook-execute')).body.code, 'x = 100', 'the cell text is what the editor holds');
  const ranOut = cellsNode.querySelector('[data-ws-nb-out="' + cellIds[0] + '"]');
  ok(ranOut.textContent.includes('ran ' + cellIds[0]), 'the new output replaces the old one under the same cell');
  same(notebook.querySelector('[data-ws-nb-state]').textContent, 'هسته: آماده', 'the kernel returns to ready after a cell');

  console.log('-- running everything');
  calls.length = 0;
  await toolButtons['run-all'].fire('click');
  await advance(20000);
  const executed = calls.filter(call => call.url.includes('notebook-execute')).map(call => call.body.cell);
  same(executed, [cellIds[0], cellIds[2]], 'Run All runs code cells in document order and skips markdown');
  same(toolButtons['run'].disabled, false, 'the run controls come back when the queue is empty');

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
  same(Object.keys(saveCall.body).sort(), ['cells', 'csrf', 'id', 'revision'], 'autosave sends only the fields the endpoint accepts');

  console.log('-- adding and reordering');
  calls.length = 0;
  await toolButtons['add-markdown'].fire('click');
  same(cellsNode.querySelectorAll('.ws-nb-cell').length, 4, 'a markdown cell can be added');
  const lastCell = cellsNode.querySelectorAll('.ws-nb-cell')[3];
  await lastCell.querySelector('[data-nb-cell="up"]').fire('click');
  const types = cellsNode.querySelectorAll('.ws-nb-cell').map(node => node.dataset.type);
  same(types, ['code', 'markdown', 'markdown', 'code'], 'a cell can be moved up without losing the others');

  console.log('-- clearing');
  calls.length = 0;
  await toolButtons['clear-all'].fire('click');
  await advance(10);
  same(cellsNode.querySelectorAll('.ws-nb-out').filter(node => node.textContent).length, 0, 'clear all empties every output');
  ok(calls.some(call => call.url.includes('notebook-clear')), 'the clear is stored, not only hidden');

  console.log('-- kernel controls');
  await toolButtons['shutdown'].fire('click');
  await advance(10);
  same(notebook.querySelector('[data-ws-nb-state]').textContent, 'هسته: خاموش', 'shutdown shows the kernel as off');

  console.log('-- a notebook file imported by the workspace reloads the document');
  // The workspace imports a real .ipynb and tells this surface to reread the
  // server; what is on screen must be the new document, not the old cells.
  calls.length = 0;
  doc = {...doc, revision: 9, cells: [{id: cellIds[0], type: 'code', source: 'imported = True'}]};
  document.fire('ws:notebook-changed');
  await advance(10);
  ok(calls.some(call => call.url.includes('/workspace/notebook?')), 'the import makes the notebook read the server again');
  same(cellsNode.querySelectorAll('.ws-nb-cell').map(node => node.dataset.type), ['code'], 'the imported document replaces the cells on screen');

  console.log('');
  console.log('notebook-ui: ' + pass + ' passed, ' + fail + ' failed');
  process.exit(fail === 0 ? 0 : 1);
})();
