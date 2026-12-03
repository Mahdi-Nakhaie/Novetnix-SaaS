// The notebook surface.
//
// A notebook is a file of the project, opened the way every other file is: the
// explorer selects `analysis.ipynb`, the editor area shows its cells, and the
// document follows the tab. There is no separate notebook page and no switch:
// the path of the open tab is the identity of the document.
//
// Two things are written, and they are deliberately separate. The cell
// document is autosaved to the notebook table, so switching tabs or reloading
// the page never loses typing. The `.ipynb` file itself is written only on an
// explicit save, through the project's own storage, so the file on disk is
// always a moment the reader chose to record — never a keystroke.
//
// Everything shown here comes from the server: the document revision, the
// pending cell, the kernel state and the outputs. The page never decides that
// a cell finished; it reads the answer the backend stored.
(() => {
  'use strict';
  const root = document.querySelector('[data-ws-notebook]');
  if (!root) return;

  const shell = root.closest('.ws-shell');
  const project = Number(root.dataset.wsNbProject || 0);
  const csrf = shell?.dataset.csrf || '';
  const cellsNode = root.querySelector('[data-ws-nb-cells]');
  const emptyNode = root.querySelector('[data-ws-nb-empty]');
  const saveNode = root.querySelector('[data-ws-nb-save]');
  const stateNode = root.querySelector('[data-ws-nb-state]');
  const metaNode = root.querySelector('[data-ws-nb-meta]');
  const dotNode = root.querySelector('[data-ws-nb-dot]');
  const nameNode = root.querySelector('[data-ws-nb-name]');
  const interruptNode = root.querySelector('[data-ws-nb-interrupt]');

  const STATE_LABELS = {
    starting: 'هسته: در حال راه‌اندازی', idle: 'هسته: آماده', busy: 'هسته: در حال اجرا',
    interrupted: 'هسته: متوقف‌شده', error: 'هسته: خطا', stopped: 'هسته: خاموش',
    unavailable: 'هسته: در دسترس نیست', queued: 'هسته: در انتظار ظرفیت',
    disabled: 'هسته: نیازمند پلن اجرا',
  };
  const state = {
    path: '', loaded: false, revision: 0, cells: [], outputs: {}, pending: null,
    kernel: {state: 'stopped', execution_count: 0}, selected: null,
    canRun: false, runnerReady: false, saveTimer: null, saving: false,
    saveStale: false, dirty: false, fileDirty: false, queue: [], afterRun: null,
    running: false, pollToken: null, note: '', noteKind: '', focusAfterLoad: null,
  };

  // --- transport ---------------------------------------------------------

  class Refusal extends Error {
    constructor(message, status, body) {
      super(message);
      this.status = status;
      this.body = body || {};
    }
  }
  // Every request names the document it is about. A request without a path is
  // refused by the server rather than answered with another file's cells.
  const documentParam = () => 'document=' + encodeURIComponent(state.path);
  async function request(url, data) {
    const body = new FormData();
    if (data) {
      body.set('csrf', csrf);
      Object.entries(data).forEach(([key, value]) => {
        if (value !== undefined && value !== null) body.set(key, String(value));
      });
    }
    const response = await fetch(url, {
      method: data ? 'POST' : 'GET', body: data ? body : undefined,
      credentials: 'same-origin', headers: {Accept: 'application/json'},
    });
    const type = response.headers.get('Content-Type') || '';
    if (!type.includes('application/json')) {
      throw new Refusal('پاسخ سرور قابل خواندن نبود؛ اتصال یا نشست را بررسی کنید.', response.status);
    }
    const result = await response.json();
    if (!response.ok) throw new Refusal(result.error || 'درخواست انجام نشد.', response.status, result);
    return result;
  }
  const uuid = () => (window.crypto && crypto.randomUUID ? crypto.randomUUID()
    : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, character => {
      const random = Math.random() * 16 | 0;
      return (character === 'x' ? random : (random & 0x3 | 0x8)).toString(16);
    }));
  const faDigits = value => String(value).replace(/\d/g, digit => '۰۱۲۳۴۵۶۷۸۹'[digit]);

  // --- small dom helpers -------------------------------------------------

  function node(tag, className, text) {
    const element = document.createElement(tag);
    if (className) element.className = className;
    if (text !== undefined) element.textContent = text;
    return element;
  }
  // Markdown is rendered from user text, so it is built as DOM nodes and never
  // as HTML: an angle bracket in a cell stays a character, not markup.
  function inline(parent, text) {
    const pattern = /(`[^`]+`|\*\*[^*]+\*\*|\*[^*]+\*|\[[^\]]+\]\((https?:\/\/[^\s)]+)\))/g;
    let index = 0;
    for (const match of text.matchAll(pattern)) {
      if (match.index > index) parent.appendChild(document.createTextNode(text.slice(index, match.index)));
      const token = match[0];
      if (token.startsWith('`')) parent.appendChild(node('code', 'ws-md-code', token.slice(1, -1)));
      else if (token.startsWith('**')) parent.appendChild(node('strong', '', token.slice(2, -2)));
      else if (token.startsWith('[')) {
        const link = node('a', '', match[1]);
        link.href = match[2];
        link.rel = 'noopener noreferrer';
        link.target = '_blank';
        parent.appendChild(link);
      } else parent.appendChild(node('em', '', token.slice(1, -1)));
      index = match.index + token.length;
    }
    if (index < text.length) parent.appendChild(document.createTextNode(text.slice(index)));
  }
  function renderMarkdown(source) {
    const holder = node('div', 'ws-md');
    const lines = String(source).split('\n');
    let list = null;
    let fence = null;
    let code = null;
    for (const line of lines) {
      if (fence !== null) {
        if (line.trim().startsWith('```')) { holder.appendChild(code); fence = null; code = null; }
        else code.textContent += line + '\n';
        continue;
      }
      if (line.trim().startsWith('```')) {
        fence = line.trim().slice(3);
        code = node('pre', 'ws-md-pre');
        code.appendChild(node('code', '', ''));
        list = null;
        continue;
      }
      const heading = /^(#{1,6})\s+(.*)$/.exec(line);
      if (heading) {
        const title = node('h' + Math.min(6, heading[1].length + 2), 'ws-md-h');
        inline(title, heading[2]);
        holder.appendChild(title);
        list = null;
        continue;
      }
      const item = /^\s*[-*]\s+(.*)$/.exec(line);
      if (item) {
        if (!list) { list = node('ul', 'ws-md-list'); holder.appendChild(list); }
        const entry = node('li');
        inline(entry, item[1]);
        list.appendChild(entry);
        continue;
      }
      if (line.trim() === '') { list = null; continue; }
      list = null;
      const paragraph = node('p', 'ws-md-p');
      inline(paragraph, line);
      holder.appendChild(paragraph);
    }
    if (code) holder.appendChild(code);
    if (!holder.childNodes.length) holder.appendChild(node('p', 'ws-md-p ws-md-muted', 'سلول متن خالی است.'));
    return holder;
  }

  // --- status ------------------------------------------------------------

  // The header line answers one question: is the file on disk behind what is
  // on screen? Run messages ride on top of it for a moment, then the question
  // comes back.
  function refreshStatus() {
    if (!saveNode) return;
    if (state.note) { saveNode.textContent = state.note; saveNode.dataset.state = state.noteKind || 'idle'; return; }
    if (state.saveStale) { saveNode.dataset.state = 'conflict'; return; }
    if (state.saving) { saveNode.textContent = 'در حال ذخیره…'; saveNode.dataset.state = 'saving'; return; }
    if (state.fileDirty) {
      saveNode.textContent = 'تغییرات در فایل نوشته نشده — Ctrl/Cmd+S ذخیرهٔ فایل';
      saveNode.dataset.state = 'pending';
      return;
    }
    saveNode.textContent = state.loaded ? 'فایل نوتبوک ذخیره شده است' : 'در حال بارگذاری نوتبوک…';
    saveNode.dataset.state = state.loaded ? 'saved' : 'saving';
  }
  function status(text, kind) {
    state.note = text || '';
    state.noteKind = kind || 'idle';
    refreshStatus();
  }
  // The tab dot has one meaning in the whole workspace: the server copy is
  // behind. The notebook feeds it the same flag it shows in its header.
  function report() {
    root.dispatchEvent(new CustomEvent('ws:notebook-state', {detail: {path: state.path, dirty: state.fileDirty}}));
    refreshStatus();
  }
  function touched() {
    if (!state.path) return;
    state.fileDirty = true;
    report();
  }

  // --- persistence -------------------------------------------------------

  function scheduleSave() {
    if (state.saveStale) return;
    clearTimeout(state.saveTimer);
    state.dirty = true;
    touched();
    state.saveTimer = setTimeout(saveCells, 1200);
  }
  async function saveCells() {
    if (state.saving || state.saveStale || !state.dirty || !state.path) return;
    clearTimeout(state.saveTimer);
    state.dirty = false;
    state.saving = true;
    refreshStatus();
    try {
      const answer = await request('/workspace/notebook-save', {
        id: project, document: state.path, revision: state.revision,
        cells: JSON.stringify(state.cells.map(cell => ({id: cell.id, type: cell.type, source: cell.source}))),
      });
      state.revision = answer.revision;
    } catch (error) {
      state.dirty = true;
      if (error.status === 409) {
        // Another tab wrote this document. Autosave stops instead of
        // overwriting that work, and the reader is told what to do.
        state.saveStale = true;
        state.note = error.message + ' برای ادامه، صفحه را تازه کنید.';
        state.noteKind = 'conflict';
      } else {
        state.note = error.message;
        state.noteKind = 'error';
      }
    } finally {
      state.saving = false;
      refreshStatus();
    }
  }
  // A run must not start on a document the server has not seen, otherwise the
  // outputs would describe cells the saved notebook no longer contains.
  async function flushSave() {
    if (state.saveStale) throw new Refusal('نسخهٔ ذخیره‌شده و صفحه یکی نیستند؛ صفحه را تازه کنید.', 409);
    if (!state.dirty) return;
    clearTimeout(state.saveTimer);
    await saveCells();
    if (state.saveStale) throw new Refusal('نسخهٔ ذخیره‌شده و صفحه یکی نیستند؛ صفحه را تازه کنید.', 409);
  }
  // Writing the .ipynb. The server builds the notebook JSON from its own cell
  // document, so a half-typed line can never produce a broken file; the answer
  // carries the exact bytes it wrote, and the workspace keeps them as the
  // file's new saved content.
  async function saveFile() {
    if (!state.path) throw new Refusal('این سند به فایلی از پروژه متصل نیست.', 422);
    await flushSave();
    status('در حال نوشتن فایل نوتبوک…', 'saving');
    try {
      const answer = await request('/workspace/notebook-file-save', {id: project, document: state.path});
      state.fileDirty = false;
      state.note = '';
      state.noteKind = '';
      report();
      status('فایل «' + state.path + '» ذخیره شد.', 'saved');
      setTimeout(() => { if (!state.fileDirty) { state.note = ''; refreshStatus(); } }, 2500);
      return answer;
    } catch (error) {
      status(error.message, 'error');
      throw error;
    }
  }

  // --- kernel status -----------------------------------------------------

  function showKernel(kernel) {
    state.kernel = Object.assign({state: 'stopped', execution_count: 0}, kernel || {});
    const label = STATE_LABELS[state.kernel.state] || STATE_LABELS.stopped;
    if (stateNode) stateNode.textContent = label;
    if (dotNode) dotNode.dataset.state = state.kernel.state;
    if (metaNode) {
      const count = state.kernel.execution_count;
      metaNode.textContent = count > 0 ? (count < 10 ? '۰' : '') + faDigits(count) + ' اجرا' : '';
    }
    if (interruptNode) interruptNode.hidden = state.kernel.state !== 'busy';
    root.dataset.kernel = state.kernel.state;
  }

  // --- cells -------------------------------------------------------------

  function selectedCell() {
    return state.cells.find(cell => cell.id === state.selected) || null;
  }
  function cellById(id) {
    return state.cells.find(cell => cell.id === id) || null;
  }
  function currentSource(cell) {
    const area = cellsNode.querySelector('[data-ws-nb-source="' + cell.id + '"]');
    return area ? area.value : cell.source;
  }

  function renderOutput(holder, output) {
    holder.textContent = '';
    thinLines(holder, 24);
    if (!output) return;
    const labelled = (label, text, className) => {
      if (!text) return;
      const block = node('div', 'ws-nb-out__block');
      block.appendChild(node('span', 'ws-nb-out__label', label));
      block.appendChild(node('pre', className, text));
      holder.appendChild(block);
    };
    labelled('stdout', output.stdout, 'ws-nb-out__text');
    labelled('stderr', output.stderr, 'ws-nb-out__text ws-nb-out__text--err');
    if (output.result !== null && output.result !== undefined) labelled('نتیجه', output.result, 'ws-nb-out__text ws-nb-out__text--value');
    labelled('خطا', output.error, 'ws-nb-out__text ws-nb-out__text--err');
    if (Array.isArray(output.images) && output.images.length) {
      const grid = node('div', 'ws-nb-figures');
      output.images.forEach(image => {
        const figure = node('figure', 'ws-nb-figure');
        const img = node('img');
        img.alt = 'نمودار تولیدشده در این سلول';
        img.src = 'data:image/png;base64,' + image.data;
        figure.appendChild(img);
        grid.appendChild(figure);
      });
      holder.appendChild(grid);
    }
    if (output.truncated) {
      holder.appendChild(node('p', 'ws-nb-out__note', 'خروجی این سلول به سقف مجاز رسید و ادامهٔ آن نمایش داده نشده است.'));
    }
    holder.dataset.status = output.status || 'ok';
  }
  // A long output must scroll inside its cell, not stretch the notebook past
  // the panel, so its line count becomes the CSS cap.
  function thinLines(element, lines) {
    element.style.setProperty('--ws-nb-out-lines', String(lines));
  }

  function buildCell(cell, index) {
    const wrapper = node('article', 'ws-nb-cell');
    wrapper.dataset.cell = cell.id;
    wrapper.dataset.type = cell.type;
    if (cell.id === state.selected) wrapper.classList.add('is-selected');
    if (state.pending && state.pending.cell === cell.id) wrapper.classList.add('is-running');

    const head = node('div', 'ws-nb-cell__head');
    const label = node('button', 'ws-nb-cell__index', '[' + faDigits(index + 1) + ']');
    label.type = 'button';
    label.title = 'انتخاب این سلول';
    label.setAttribute('aria-label', 'انتخاب سلول ' + faDigits(index + 1));
    label.addEventListener('click', () => select(cell.id));
    head.appendChild(label);
    head.appendChild(node('span', 'ws-nb-cell__type', cell.type === 'code' ? 'Python' : 'Markdown'));

    const tools = node('div', 'ws-nb-cell__tools');
    const tool = (name, text, title, handler, disabled) => {
      const button = node('button', 'ws-nb-cell__tool', text);
      button.type = 'button';
      button.title = title;
      button.setAttribute('aria-label', title);
      button.dataset.nbCell = name;
      if (disabled) button.disabled = true;
      button.addEventListener('click', handler);
      tools.appendChild(button);
      return button;
    };
    if (cell.type === 'code') {
      tool('run', '▷', 'اجرای این سلول (Ctrl/Cmd+Enter)', () => { select(cell.id); runCells([cell.id]); }, !state.canRun || state.running);
    }
    tool('up', '↑', 'انتقال به بالا', () => move(cell.id, -1), index === 0);
    tool('down', '↓', 'انتقال به پایین', () => move(cell.id, 1), index === state.cells.length - 1);
    tool('clear', '⌫', 'پاک‌کردن خروجی این سلول', () => clearOutput(cell.id), !state.outputs[cell.id]);
    tool('remove', '✕', 'حذف این سلول', () => removeCell(cell.id));
    head.appendChild(tools);
    wrapper.appendChild(head);

    if (cell.type === 'code') {
      const area = node('textarea', 'ws-nb-source');
      area.dir = 'ltr';
      area.spellcheck = false;
      area.value = cell.source;
      area.dataset.wsNbSource = cell.id;
      area.setAttribute('aria-label', 'کد سلول ' + faDigits(index + 1));
      area.rows = Math.min(24, Math.max(3, cell.source.split('\n').length));
      area.addEventListener('focus', () => select(cell.id));
      area.addEventListener('input', () => {
        cell.source = area.value;
        scheduleSave();
      });
      area.addEventListener('keydown', event => {
        if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
          event.preventDefault();
          select(cell.id);
          runCells([cell.id]);
        } else if (event.key === 'Enter' && event.shiftKey) {
          event.preventDefault();
          select(cell.id);
          runCells([cell.id], () => focusCell(state.cells[index + 1]?.id));
        } else if (event.key === 'Tab') {
          // Indentation stays inside the cell instead of moving focus out of
          // the editor, the way the code editor behaves.
          event.preventDefault();
          const start = area.selectionStart;
          area.setRangeText('    ', start, area.selectionEnd, 'end');
          cell.source = area.value;
          scheduleSave();
        }
      });
      wrapper.appendChild(area);
    } else {
      const editor = node('textarea', 'ws-nb-source ws-nb-source--md');
      editor.value = cell.source;
      editor.dataset.wsNbSource = cell.id;
      editor.dir = 'auto';
      editor.rows = Math.min(16, Math.max(2, cell.source.split('\n').length));
      editor.setAttribute('aria-label', 'متن سلول ' + faDigits(index + 1));
      const preview = renderMarkdown(cell.source);
      const toggle = node('button', 'ws-nb-md-toggle', 'نمایش قالب‌بندی');
      toggle.type = 'button';
      toggle.addEventListener('click', () => {
        const shown = wrapper.dataset.mdMode === 'preview';
        wrapper.dataset.mdMode = shown ? 'edit' : 'preview';
        toggle.textContent = shown ? 'نمایش قالب‌بندی' : 'ویرایش متن';
        if (shown) editor.focus();
      });
      editor.addEventListener('focus', () => {
        wrapper.dataset.mdMode = 'edit';
        toggle.textContent = 'نمایش قالب‌بندی';
        select(cell.id);
      });
      editor.addEventListener('input', () => {
        cell.source = editor.value;
        const fresh = renderMarkdown(cell.source);
        preview.replaceChildren(...Array.from(fresh.childNodes));
        scheduleSave();
      });
      wrapper.dataset.mdMode = 'edit';
      wrapper.appendChild(toggle);
      wrapper.appendChild(editor);
      wrapper.appendChild(preview);
    }

    const out = node('div', 'ws-nb-out');
    out.dataset.wsNbOut = cell.id;
    renderOutput(out, state.outputs[cell.id]);
    if (cell.type === 'code') wrapper.appendChild(out);
    // Clicking a cell selects it, so the toolbar's cell actions always name a
    // target the reader just touched.
    wrapper.addEventListener('mousedown', event => {
      if (event.target.closest('button,textarea,a')) return;
      select(cell.id);
    });
    return wrapper;
  }

  function render() {
    const focus = document.activeElement;
    const focusId = focus && focus.dataset ? focus.dataset.wsNbSource : null;
    const selection = focus && typeof focus.selectionStart === 'number' ? focus.selectionStart : null;
    cellsNode.replaceChildren(...state.cells.map(buildCell));
    if (emptyNode) emptyNode.hidden = state.cells.length > 0;
    if (focusId) {
      const again = cellsNode.querySelector('[data-ws-nb-source="' + focusId + '"]');
      if (again) {
        again.focus();
        if (selection !== null) again.setSelectionRange(selection, selection);
      }
    }
    showKernel(state.kernel);
    updateTools();
  }
  // Only the output of one cell changes after a run; rebuilding the whole
  // document would throw the reader's cursor away for nothing.
  function renderCellOutput(id) {
    const out = cellsNode.querySelector('[data-ws-nb-out="' + id + '"]');
    if (out) renderOutput(out, state.outputs[id]);
    const wrapper = cellsNode.querySelector('[data-cell="' + id + '"]');
    if (wrapper) {
      wrapper.classList.toggle('is-running', Boolean(state.pending && state.pending.cell === id));
      const clear = wrapper.querySelector('[data-nb-cell="clear"]');
      if (clear) clear.disabled = !state.outputs[id];
    }
    updateTools();
  }
  function select(id) {
    if (state.selected === id) return;
    state.selected = id;
    cellsNode.querySelectorAll('.ws-nb-cell').forEach(element => {
      element.classList.toggle('is-selected', element.dataset.cell === id);
    });
    updateTools();
  }
  function focusCell(id) {
    if (!id) return;
    const area = cellsNode.querySelector('[data-ws-nb-source="' + id + '"]');
    if (area) { area.focus(); select(id); area.scrollIntoView({block: 'nearest'}); }
  }
  // A project-search hit names a cell and a line inside it. The caret is placed
  // on that line and the line is selected, so the reader lands on the words the
  // result showed instead of at the top of the cell.
  function focusHit(cellIndex, line) {
    const cell = state.cells[cellIndex];
    if (!cell) return false;
    select(cell.id);
    const area = cellsNode.querySelector('[data-ws-nb-source="' + cell.id + '"]');
    if (!area) return false;
    const lines = area.value.split('\n');
    const row = Math.max(0, Math.min(Number(line || 1) - 1, lines.length - 1));
    let start = 0;
    for (let i = 0; i < row; i++) start += lines[i].length + 1;
    area.focus();
    area.setSelectionRange(start, start + lines[row].length);
    area.scrollIntoView({block: 'center'});
    return true;
  }
  // A snippet is inserted into the cell the reader is working in: the selected
  // cell when it holds code, otherwise a new code cell after it. Nothing is
  // written to a markdown cell, where Python would be prose.
  function insertSnippet(text) {
    let cell = selectedCell();
    if (!cell || cell.type !== 'code') {
      addCell('code', cell ? cell.id : null);
      cell = selectedCell();
    }
    if (!cell) return false;
    const area = cellsNode.querySelector('[data-ws-nb-source="' + cell.id + '"]');
    if (area) {
      const start = area.selectionStart ?? area.value.length;
      const end = area.selectionEnd ?? start;
      const prefix = start > 0 && area.value[start - 1] !== '\n' ? '\n' : '';
      area.setRangeText(prefix + text, start, end, 'end');
      area.focus();
      cell.source = area.value;
    } else {
      cell.source = (cell.source ? cell.source.replace(/\n*$/, '\n') : '') + text;
    }
    scheduleSave();
    return true;
  }
  function move(id, delta) {
    const index = state.cells.findIndex(cell => cell.id === id);
    const target = index + delta;
    if (index < 0 || target < 0 || target >= state.cells.length) return;
    const [cell] = state.cells.splice(index, 1);
    state.cells.splice(target, 0, cell);
    render();
    focusCell(id);
    scheduleSave();
  }
  function addCell(type, afterId) {
    const cell = {id: uuid(), type: type, source: ''};
    const at = afterId ? state.cells.findIndex(item => item.id === afterId) : state.cells.length - 1;
    state.cells.splice(at + 1, 0, cell);
    state.selected = cell.id;
    render();
    focusCell(cell.id);
    scheduleSave();
  }
  function removeCell(id) {
    const cell = cellById(id);
    if (!cell) return;
    if (cell.source.trim() !== '' && !window.confirm('این سلول حذف شود؟ متن آن از فایل نوتبوک هم برداشته می‌شود.')) return;
    const index = state.cells.findIndex(item => item.id === id);
    state.cells = state.cells.filter(item => item.id !== id);
    delete state.outputs[id];
    if (state.selected === id) state.selected = state.cells[Math.min(index, state.cells.length - 1)]?.id || null;
    render();
    scheduleSave();
  }
  function toggleType() {
    const cell = selectedCell();
    if (!cell) return;
    if (cell.source.trim() !== '' && !window.confirm('نوع این سلول از ' + (cell.type === 'code' ? 'کد' : 'متن') + ' به ' + (cell.type === 'code' ? 'متن' : 'کد') + ' تغییر کند؟ متن سلول حفظ می‌شود.')) return;
    cell.type = cell.type === 'code' ? 'markdown' : 'code';
    if (cell.type === 'markdown') delete state.outputs[cell.id];
    render();
    focusCell(cell.id);
    scheduleSave();
  }

  // --- toolbar -----------------------------------------------------------

  // The toolbar acts on the selected cell, so its cell actions are enabled by
  // whether there is one — not by whether the reader remembers a shortcut.
  function updateTools() {
    const index = state.cells.findIndex(cell => cell.id === state.selected);
    root.querySelectorAll('[data-ws-nb]').forEach(button => {
      const action = button.dataset.wsNb;
      if (button.dataset.wsNbNeeds === 'cell') {
        button.disabled = index < 0;
        if (action === 'up') button.disabled = index <= 0;
        if (action === 'down') button.disabled = index < 0 || index >= state.cells.length - 1;
        return;
      }
      if (action === 'run' || action === 'run-all') {
        button.disabled = state.running || !state.canRun;
        return;
      }
      if (action === 'restart') { button.disabled = state.running; return; }
      if (action === 'add-code' || action === 'add-markdown') button.disabled = !state.loaded;
    });
    if (interruptNode) interruptNode.hidden = state.kernel.state !== 'busy';
  }

  // --- execution ---------------------------------------------------------

  function setBusy(busy) {
    state.running = busy;
    root.dataset.running = busy ? '1' : '0';
    cellsNode.querySelectorAll('[data-nb-cell="run"]').forEach(button => { button.disabled = busy || !state.canRun; });
    updateTools();
  }

  async function runCells(ids, after) {
    if (state.running) return;
    const cells = ids.map(id => cellById(id)).filter(cell => cell && cell.type === 'code');
    if (!cells.length) { status('سلولی برای اجرا انتخاب نشده است.', 'error'); return; }
    if (!state.canRun) { status('اجرای کد در پلن شما فعال نیست؛ برای اجرا پلن را ارتقا دهید.', 'error'); return; }
    if (!state.runnerReady) { status('موتور اجرای ایزوله در دسترس نیست؛ ذخیرهٔ سلول‌ها همچنان کار می‌کند.', 'error'); return; }
    state.queue = cells.map(cell => cell.id);
    state.afterRun = typeof after === 'function' ? after : null;
    setBusy(true);
    try { await flushSave(); }
    catch (error) { status(error.message, 'error'); setBusy(false); state.queue = []; return; }
    await nextInQueue();
  }
  async function nextInQueue() {
    const id = state.queue.shift();
    if (!id) {
      setBusy(false);
      state.pollToken = null;
      const after = state.afterRun;
      state.afterRun = null;
      if (after) after();
      return;
    }
    const cell = cellById(id);
    if (!cell) { await nextInQueue(); return; }
    // Reordering or deleting while a run is queued must not run a cell whose
    // text no longer matches what the reader sees.
    state.selected = id;
    cell.source = currentSource(cell);
    if (!cell.source.trim()) { await nextInQueue(); return; }
    try {
      const answer = await request('/workspace/notebook-execute', {id: project, document: state.path, cell: id, code: cell.source});
      state.pending = {cell: answer.cell, token: answer.token};
      showKernel(Object.assign({}, state.kernel, answer.kernel || {}, {state: 'busy'}));
      const wrapper = cellsNode.querySelector('[data-cell="' + id + '"]');
      if (wrapper) wrapper.classList.add('is-running');
      await poll(answer.token);
    } catch (error) {
      if (error.status === 429 && error.body && error.body.code === 'cell_running') {
        status('یک سلول دیگر در حال اجراست؛ تا پایان آن صبر کنید.', 'error');
      } else {
        status(error.message, 'error');
        showKernel(Object.assign({}, state.kernel, {state: error.status === 503 ? 'error' : state.kernel.state}));
      }
      state.pending = null;
      await nextInQueue();
      return;
    }
    await nextInQueue();
  }
  async function poll(token) {
    state.pollToken = token;
    for (;;) {
      if (state.pollToken !== token) return;
      let answer;
      try {
        answer = await request('/workspace/notebook-cell?id=' + project + '&' + documentParam() + '&token=' + encodeURIComponent(token));
      } catch (error) {
        status(error.message, 'error');
        state.pending = null;
        return;
      }
      if (answer.state !== 'done') {
        await new Promise(resolve => setTimeout(resolve, 450));
        continue;
      }
      state.pending = null;
      if (answer.output) {
        state.outputs[answer.cell] = answer.output;
        renderCellOutput(answer.cell);
        // The output now differs from what the .ipynb holds until the next
        // explicit save; the tab says so like any other unsaved change.
        touched();
      }
      if (answer.stale) status('نتیجهٔ این سلول در دسترس نیست؛ دوباره اجرا کنید.', 'error');
      else if (answer.output && answer.output.status === 'ok') status('اجرا تمام شد.', 'saved');
      else status('اجرا با پیام پایان یافت؛ جزئیات در خروجی سلول است.', 'error');
      // The cell is over either way: the kernel is idle again and keeps every
      // name it defined, including after an error or an interrupt.
      state.kernel.execution_count = answer.execution_count || state.kernel.execution_count;
      showKernel(Object.assign({}, state.kernel, {state: 'idle', execution_count: state.kernel.execution_count}));
      return;
    }
  }

  function cellIdsFrom(id) {
    const start = state.cells.findIndex(cell => cell.id === id);
    if (start < 0) return [];
    return state.cells.slice(start).filter(cell => cell.type === 'code').map(cell => cell.id);
  }

  async function clearOutput(cellId) {
    try {
      await request('/workspace/notebook-clear', {id: project, document: state.path, cell: cellId});
      delete state.outputs[cellId];
      renderCellOutput(cellId);
      touched();
      status('خروجی سلول پاک شد.', 'saved');
    } catch (error) { status(error.message, 'error'); }
  }
  async function clearAll() {
    if (!Object.keys(state.outputs).length) { status('خروجی‌ای برای پاک‌کردن نیست.', 'error'); return; }
    try {
      await request('/workspace/notebook-clear', {id: project, document: state.path});
      state.outputs = {};
      render();
      touched();
      status('همهٔ خروجی‌ها پاک شد.', 'saved');
    } catch (error) { status(error.message, 'error'); }
  }

  async function kernelAction(action) {
    const labels = {interrupt: 'توقف هسته', restart: 'راه‌اندازی دوباره', shutdown: 'خاموش‌کردن هسته'};
    try {
      status(labels[action] + '…', 'saving');
      const answer = await request('/workspace/notebook-' + action, {id: project, document: state.path});
      if (action === 'interrupt') {
        // The cell still has to answer; the poll that is already running
        // collects its interrupted result.
        showKernel(Object.assign({}, state.kernel, answer.kernel || {}));
        status('درخواست توقف فرستاده شد.', 'saved');
        return;
      }
      state.pollToken = null;
      state.pending = null;
      state.queue = [];
      state.afterRun = null;
      setBusy(false);
      showKernel(Object.assign({}, answer.kernel || {state: 'stopped'}, action === 'restart' ? {state: 'starting'} : {}));
      if (action === 'restart') {
        // The namespace is gone, the document is not: cells and their saved
        // outputs stay, which is the promise the confirmation makes.
        status('هسته از نو راه‌اندازی شد؛ همهٔ متغیرها و importهای قبلی پاک شدند.', 'saved');
        setTimeout(refreshKernel, 1500);
      } else status('هسته خاموش شد.', 'saved');
    } catch (error) {
      status(error.message, 'error');
      showKernel(Object.assign({}, state.kernel, {state: 'error'}));
    }
  }
  async function refreshKernel() {
    try {
      const doc = await request('/workspace/notebook?id=' + project + '&' + documentParam());
      showKernel(doc.kernel);
    } catch (error) { /* the panel keeps the last state it was shown */ }
  }

  // --- wiring ------------------------------------------------------------

  const actions = {
    'run': () => {
      const id = state.selected && selectedCell()?.type === 'code'
        ? state.selected : state.cells.find(cell => cell.type === 'code')?.id;
      if (id) runCells([id]);
    },
    'run-next': () => {
      const cell = selectedCell();
      if (!cell) return;
      const index = state.cells.indexOf(cell);
      if (cell.type !== 'code') { focusCell(state.cells[index + 1]?.id); return; }
      runCells([cell.id], () => focusCell(state.cells[index + 1]?.id));
    },
    'run-all': () => runCells(state.cells.filter(cell => cell.type === 'code').map(cell => cell.id)),
    'interrupt': () => kernelAction('interrupt'),
    'restart': () => {
      if (window.confirm('هسته دوباره راه‌اندازی شود؟ همهٔ متغیرها و importهای فعلی پاک می‌شوند. سلول‌ها و خروجی‌های ذخیره‌شده باقی می‌مانند.')) kernelAction('restart');
    },
    'add-code': () => addCell('code', state.selected),
    'add-markdown': () => addCell('markdown', state.selected),
    'up': () => { if (state.selected) move(state.selected, -1); },
    'down': () => { if (state.selected) move(state.selected, 1); },
    'type': () => toggleType(),
    'remove': () => { if (state.selected) removeCell(state.selected); },
    'clear': () => {
      const cell = selectedCell();
      if (!cell) { status('اول یک سلول را انتخاب کنید.', 'error'); return; }
      clearOutput(cell.id);
    },
    'save': () => { saveFile().catch(() => {}); },
  };
  root.querySelectorAll('[data-ws-nb]').forEach(button => {
    const action = button.dataset.wsNb;
    button.addEventListener('click', () => { if (actions[action]) actions[action](); });
  });

  // Ctrl/Cmd+S while the notebook has the focus writes the file, the same way
  // it writes the textarea's file everywhere else in the editor.
  root.addEventListener('keydown', event => {
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
      event.preventDefault();
      saveFile().catch(() => {});
    }
  });

  // --- open / close ------------------------------------------------------

  function reset() {
    clearTimeout(state.saveTimer);
    state.loaded = false;
    state.focusAfterLoad = null;
    state.revision = 0;
    state.cells = [];
    state.outputs = {};
    state.pending = null;
    state.selected = null;
    state.queue = [];
    state.afterRun = null;
    state.dirty = false;
    state.saving = false;
    state.saveStale = false;
    state.fileDirty = false;
    state.note = '';
    state.noteKind = '';
    state.pollToken = null;
    cellsNode.replaceChildren();
    showKernel({state: 'stopped', execution_count: 0});
  }

  async function open(path) {
    if (!path) return;
    root.hidden = false;
    if (path === state.path && state.loaded) { refreshStatus(); return; }
    // The document of the file that is leaving is flushed before the surface
    // takes the next one: its autosave would otherwise land under a path the
    // reader can no longer see.
    if (state.path && state.path !== path && state.dirty) {
      try { await flushSave(); } catch (_) { /* the header already reports it */ }
    }
    if (state.path !== path) reset();
    state.path = path;
    root.dataset.wsNbPath = path;
    if (nameNode) { nameNode.textContent = path; nameNode.title = path; }
    await load();
    // Opening a notebook is the moment the workspace kernel should be ready,
    // so the first cell does not wait for a boot that could have happened
    // already. The call is idempotent: a second notebook finds the same
    // interpreter instead of starting one of its own.
    if (state.canRun) warmKernel().catch(() => {});
  }
  function close() {
    // Switching tabs is not a save; the cell document is kept server-side by
    // autosave, and the file keeps whatever it last held until the reader
    // saves it. Nothing is thrown away here.
    clearTimeout(state.saveTimer);
    if (state.dirty) saveCells();
    state.note = '';
    state.noteKind = '';
  }

  async function load() {
    status('در حال بارگذاری نوتبوک…', 'saving');
    try {
      const doc = await request('/workspace/notebook?id=' + project + '&' + documentParam());
      if (doc.path !== state.path) return;
      state.loaded = true;
      state.revision = doc.revision;
      state.cells = Array.isArray(doc.cells) ? doc.cells : [];
      state.outputs = doc.outputs || {};
      state.pending = doc.pending || null;
      state.canRun = Boolean(doc.can_run);
      state.runnerReady = Boolean(doc.runner_ready);
      state.dirty = false;
      state.note = '';
      showKernel(doc.kernel);
      render();
      setBusy(false);
      report();
      // A cell that was running when the page was closed is still the
      // kernel's; its answer is collected here instead of being lost.
      if (state.pending) {
        const token = state.pending.token;
        state.pending = null;
        setBusy(true);
        await poll(token);
        setBusy(false);
      }
      refreshStatus();
      // A search hit or a snippet that arrived while the document was loading
      // is applied now that its cells exist.
      const pendingAction = state.focusAfterLoad;
      state.focusAfterLoad = null;
      if (pendingAction) pendingAction();
    } catch (error) {
      state.loaded = false;
      status(error.message, 'error');
    }
  }

  // --- entry warm-up -----------------------------------------------------
  //
  // The interpreter is asked for when the workspace opens, not when the first
  // cell runs. The server owns the decision: a plan without execution, a
  // runner that is down or a full host all answer with a state instead of an
  // error, and a second visit finds the same kernel because the warm call is
  // idempotent. A kernel that is still booting is re-checked a few times; it
  // is never requested a second time.
  let warmTries = 0, warmTimer = 0;
  // A document is warmed once per page load. The set is keyed by the document
  // path, so switching to a notebook that was never opened still asks the
  // server — which answers with the workspace's existing kernel — and coming
  // back to one already warmed does not ask again.
  const warmedPaths = new Set();
  function announce(detail) {
    root.dispatchEvent(new CustomEvent('ws:kernel-warm', {detail}));
  }
  async function warmKernel(force) {
    if (!force && warmedPaths.has(state.path)) return;
    const path = state.path;
    warmedPaths.add(path);
    try {
      const answer = await request('/workspace/notebook-warm', {id: project, document: path});
      if (path !== state.path) return;
      state.canRun = Boolean(answer.can_run);
      state.runnerReady = Boolean(answer.runner_ready);
      // A cell that is already running owns the display: a warm answer that
      // crossed it would otherwise write "idle" over a busy kernel.
      if (state.kernel.state !== 'busy') showKernel(answer.kernel);
      announce(answer);
      const kernelState = answer.kernel && answer.kernel.state;
      if ((kernelState === 'starting' || kernelState === 'queued') && warmTries < 5) {
        warmTries += 1;
        clearTimeout(warmTimer);
        warmTimer = setTimeout(() => { warmTries -= 1; warmKernel(path === state.path); }, 1800);
      } else warmTries = 0;
    } catch (error) {
      // The workspace keeps working without a kernel; the indicator says why.
      announce({kernel: {state: 'error', error: error.message}, can_run: false});
    }
  }
  // A restarted or failed kernel is the same document's kernel, so the same
  // idempotent call is what brings it back without creating another one.
  function warmAfterAction() { warmedPaths.delete(state.path); warmTries = 0; warmKernel(true).catch(() => {}); }

  root.addEventListener('ws:notebook', event => {
    const detail = event.detail || {};
    if (detail.type === 'open') open(detail.path).catch(error => status(error.message, 'error'));
    else if (detail.type === 'close') close();
    else if (detail.type === 'focus') {
      // The cell list may still be loading when a search result asks for it;
      // the request waits for the document it belongs to.
      const apply = () => { if (state.path === detail.path) focusHit(detail.cell, detail.line); };
      if (state.loaded && state.path === detail.path) apply();
      else state.focusAfterLoad = apply;
    } else if (detail.type === 'snippet') {
      const apply = () => { if (state.path === detail.path) insertSnippet(detail.code); };
      if (state.loaded && state.path === detail.path) apply();
      else state.focusAfterLoad = apply;
    } else if (detail.type === 'save') {
      const reply = detail;
      saveFile().then(answer => reply.resolve(answer)).catch(error => reply.reject(error));
    }
  });

  window.addEventListener('beforeunload', event => {
    if (state.dirty || state.saving) {
      event.preventDefault();
      event.returnValue = '';
    }
  });

  refreshStatus();
  // Entering the workspace is what asks for the interpreter. The call is made
  // once for the project's own notebook; a plan without execution or a runner
  // that is down answers with a state, never an error.
  warmKernel().catch(() => {});
})();
