// The notebook surface.
//
// It is a second view inside the existing workspace editor: the same shell,
// the same project and the same plan gates. What this file adds is the cell
// document and the conversation with the kernel the runner holds for this
// notebook — one cell at a time, because the interpreter keeps its namespace
// and two cells must never interleave inside it.
//
// Every state shown here comes from the server: the document revision, the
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

  const STATE_LABELS = {
    starting: 'هسته: در حال راه‌اندازی', idle: 'هسته: آماده', busy: 'هسته: در حال اجرا',
    interrupted: 'هسته: متوقف‌شده', error: 'هسته: خطا', stopped: 'هسته: خاموش',
    unavailable: 'هسته: در دسترس نیست',
  };
  const state = {
    loaded: false, revision: 0, cells: [], outputs: {}, pending: null,
    kernel: {state: 'stopped', execution_count: 0}, selected: null,
    canRun: false, runnerReady: false, saveTimer: null, saving: false,
    saveStale: false, dirty: false, queue: [], running: false, pollToken: null,
  };

  // --- transport ---------------------------------------------------------

  class Refusal extends Error {
    constructor(message, status, body) {
      super(message);
      this.status = status;
      this.body = body || {};
    }
  }
  async function request(url, data) {
    const body = new FormData();
    if (data) {
      body.set('csrf', csrf);
      Object.entries(data).forEach(([key, value]) => body.set(key, String(value)));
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

  // --- persistence -------------------------------------------------------

  function saveStatus(text, kind) {
    if (!saveNode) return;
    saveNode.textContent = text;
    saveNode.dataset.state = kind || 'idle';
  }
  function scheduleSave() {
    if (state.saveStale) return;
    clearTimeout(state.saveTimer);
    state.dirty = true;
    saveStatus('تغییر ذخیره‌نشده…', 'pending');
    state.saveTimer = setTimeout(saveCells, 1200);
  }
  async function saveCells() {
    if (state.saving || state.saveStale || !state.dirty) return;
    clearTimeout(state.saveTimer);
    state.dirty = false;
    state.saving = true;
    saveStatus('در حال ذخیره…', 'saving');
    try {
      const answer = await request('/workspace/notebook-save', {
        id: project, revision: state.revision,
        cells: JSON.stringify(state.cells.map(cell => ({id: cell.id, type: cell.type, source: cell.source}))),
      });
      state.revision = answer.revision;
      saveStatus('ذخیره شد', 'saved');
    } catch (error) {
      state.dirty = true;
      if (error.status === 409) {
        // Another tab wrote the document. Autosave stops instead of
        // overwriting that work, and the reader is told what to do.
        state.saveStale = true;
        saveStatus(error.message + ' برای ادامه، صفحه را تازه کنید.', 'conflict');
      } else saveStatus(error.message, 'error');
    } finally { state.saving = false; }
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

  // --- kernel status -----------------------------------------------------

  function showKernel(kernel) {
    state.kernel = Object.assign({state: 'stopped', execution_count: 0}, kernel || {});
    const label = STATE_LABELS[state.kernel.state] || STATE_LABELS.stopped;
    if (stateNode) stateNode.textContent = label;
    if (dotNode) dotNode.dataset.state = state.kernel.state;
    if (metaNode) {
      metaNode.textContent = state.kernel.execution_count > 0
        ? (state.kernel.execution_count < 10 ? '۰' : '') + String(state.kernel.execution_count).replace(/\d/g, d => '۰۱۲۳۴۵۶۷۸۹'[d]) + ' اجرا'
        : '';
    }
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

  function buildCell(cell, index) {
    const wrapper = node('article', 'ws-nb-cell');
    wrapper.dataset.cell = cell.id;
    wrapper.dataset.type = cell.type;
    if (cell.id === state.selected) wrapper.classList.add('is-selected');
    if (state.pending && state.pending.cell === cell.id) wrapper.classList.add('is-running');

    const head = node('div', 'ws-nb-cell__head');
    const label = node('button', 'ws-nb-cell__index', '[' + (index + 1) + ']');
    label.type = 'button';
    label.title = 'انتخاب این سلول';
    label.setAttribute('aria-label', 'انتخاب سلول ' + (index + 1));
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
      tool('run', '▷', 'اجرای این سلول', () => { select(cell.id); runCells([cell.id]); }, !state.canRun || state.running);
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
      area.setAttribute('aria-label', 'کد سلول ' + (index + 1));
      area.addEventListener('focus', () => select(cell.id));
      area.addEventListener('input', () => {
        cell.source = area.value;
        scheduleSave();
      });
      area.addEventListener('keydown', event => {
        if (event.key === 'Enter' && (event.ctrlKey || event.metaKey || event.shiftKey)) {
          event.preventDefault();
          select(cell.id);
          runCells([cell.id]);
          if (event.shiftKey) focusCell(state.cells[index + 1]?.id);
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
      editor.setAttribute('aria-label', 'متن سلول ' + (index + 1));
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
  }
  function select(id) {
    if (state.selected === id) return;
    state.selected = id;
    cellsNode.querySelectorAll('.ws-nb-cell').forEach(element => {
      element.classList.toggle('is-selected', element.dataset.cell === id);
    });
  }
  function focusCell(id) {
    if (!id) return;
    const area = cellsNode.querySelector('[data-ws-nb-source="' + id + '"]');
    if (area) { area.focus(); select(id); }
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
    render();
    focusCell(cell.id);
    scheduleSave();
  }
  function removeCell(id) {
    const cell = cellById(id);
    if (!cell) return;
    if (cell.type === 'code' && cell.source.trim() !== '' && !window.confirm('این سلول و خروجی آن حذف شود؟')) return;
    state.cells = state.cells.filter(item => item.id !== id);
    delete state.outputs[id];
    if (state.selected === id) state.selected = null;
    render();
    scheduleSave();
  }

  // --- execution ---------------------------------------------------------

  function setBusy(busy) {
    state.running = busy;
    root.dataset.running = busy ? '1' : '0';
    root.querySelectorAll('[data-ws-nb]').forEach(button => {
      if (button.dataset.wsNb === 'interrupt') button.disabled = !busy;
      if (button.dataset.wsNb === 'run' || button.dataset.wsNb === 'run-all' || button.dataset.wsNb === 'run-below') {
        button.disabled = busy || !state.canRun;
      }
    });
    cellsNode.querySelectorAll('[data-nb-cell="run"]').forEach(button => { button.disabled = busy || !state.canRun; });
  }
  function status(text, kind) {
    saveStatus(text, kind);
  }

  async function runCells(ids) {
    if (state.running) return;
    const cells = ids.map(id => cellById(id)).filter(cell => cell && cell.type === 'code');
    if (!cells.length) { status('سلولی برای اجرا انتخاب نشده است.', 'error'); return; }
    if (!state.canRun) { status('اجرای کد در پلن شما فعال نیست؛ برای اجرا پلن را ارتقا دهید.', 'error'); return; }
    if (!state.runnerReady) { status('موتور اجرای ایزوله در دسترس نیست؛ ذخیرهٔ سلول‌ها همچنان کار می‌کند.', 'error'); return; }
    state.queue = cells.map(cell => cell.id);
    setBusy(true);
    try { await flushSave(); }
    catch (error) { status(error.message, 'error'); setBusy(false); state.queue = []; return; }
    await nextInQueue();
  }
  async function nextInQueue() {
    const id = state.queue.shift();
    if (!id) { setBusy(false); state.pollToken = null; return; }
    const cell = cellById(id);
    if (!cell) { await nextInQueue(); return; }
    // Reordering or deleting while a run is queued must not run a cell whose
    // text no longer matches what the reader sees.
    state.selected = id;
    cell.source = currentSource(cell);
    try {
      const answer = await request('/workspace/notebook-execute', {id: project, cell: id, code: cell.source});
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
    }
    await nextInQueue();
  }
  async function poll(token) {
    state.pollToken = token;
    for (;;) {
      if (state.pollToken !== token) return;
      let answer;
      try {
        answer = await request('/workspace/notebook-cell?id=' + project + '&token=' + encodeURIComponent(token));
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
      }
      if (answer.stale) status('نتیجهٔ این سلول در دسترس نیست؛ دوباره اجرا کنید.', 'error');
      else status(answer.output && answer.output.status === 'ok' ? 'اجرا تمام شد.' : 'اجرا با پیام پایان یافت.', 'saved');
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
      await request('/workspace/notebook-clear', {id: project, cell: cellId});
      delete state.outputs[cellId];
      renderCellOutput(cellId);
      status('خروجی سلول پاک شد.', 'saved');
    } catch (error) { status(error.message, 'error'); }
  }
  async function clearAll() {
    if (!Object.keys(state.outputs).length) { status('خروجی‌ای برای پاک‌کردن نیست.', 'error'); return; }
    try {
      await request('/workspace/notebook-clear', {id: project});
      state.outputs = {};
      render();
      status('همهٔ خروجی‌ها پاک شد.', 'saved');
    } catch (error) { status(error.message, 'error'); }
  }

  async function kernelAction(action) {
    const labels = {interrupt: 'توقف هسته', restart: 'راه‌اندازی دوباره', shutdown: 'خاموش‌کردن هسته'};
    try {
      status(labels[action] + '…', 'saving');
      const answer = await request('/workspace/notebook-' + action, {id: project});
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
      setBusy(false);
      showKernel(Object.assign({}, answer.kernel || {state: 'stopped'}, action === 'restart' ? {state: 'starting'} : {}));
      if (action === 'restart') {
        status('هسته از نو راه‌اندازی شد؛ متغیرها و importهای قبلی پاک شدند.', 'saved');
        // The fresh kernel reports ready on the next document read.
        setTimeout(refreshKernel, 1500);
      } else status('هسته خاموش شد.', 'saved');
    } catch (error) {
      status(error.message, 'error');
      showKernel(Object.assign({}, state.kernel, {state: 'error'}));
    }
  }
  async function refreshKernel() {
    try {
      const doc = await request('/workspace/notebook?id=' + project);
      showKernel(doc.kernel);
    } catch (error) { /* the panel keeps the last state it was shown */ }
  }

  // --- wiring ------------------------------------------------------------

  const actions = {
    'run': () => {
      const id = state.selected || state.cells.find(cell => cell.type === 'code')?.id;
      if (id) runCells([id]);
    },
    'run-below': () => {
      const id = state.selected || state.cells.find(cell => cell.type === 'code')?.id;
      if (id) runCells(cellIdsFrom(id));
    },
    'run-all': () => runCells(state.cells.filter(cell => cell.type === 'code').map(cell => cell.id)),
    'interrupt': () => kernelAction('interrupt'),
    'restart': () => {
      if (window.confirm('هسته دوباره راه‌اندازی شود؟ همهٔ متغیرها و importهای فعلی پاک می‌شوند و خروجی سلول‌ها هم پاک خواهد شد.')) kernelAction('restart');
    },
    'shutdown': () => {
      if (window.confirm('هسته خاموش شود؟ سلول‌های بعدی هستهٔ تازه می‌سازند و متغیرهای فعلی پاک می‌شوند.')) kernelAction('shutdown');
    },
    'add-code': () => addCell('code', state.selected),
    'add-markdown': () => addCell('markdown', state.selected),
    'clear-all': clearAll,
  };
  root.querySelectorAll('[data-ws-nb]').forEach(button => {
    const action = button.dataset.wsNb;
    button.addEventListener('click', () => { if (actions[action]) actions[action](); });
  });

  document.querySelectorAll('[data-ws-nb-switch]').forEach(button => {
    button.addEventListener('click', () => switchView(button.dataset.wsNbSwitch));
  });
  function switchView(mode) {
    const notebook = mode === 'notebook';
    root.hidden = !notebook;
    const main = root.closest('.ws-main');
    if (main) main.dataset.wsMode = mode;
    document.querySelectorAll('[data-ws-nb-switch]').forEach(button => {
      button.setAttribute('aria-pressed', String(button.dataset.wsNbSwitch === mode));
    });
    if (notebook && !state.loaded) load();
  }

  async function load() {
    status('در حال بارگذاری نوتبوک…', 'saving');
    try {
      const doc = await request('/workspace/notebook?id=' + project);
      state.loaded = true;
      state.revision = doc.revision;
      state.cells = Array.isArray(doc.cells) ? doc.cells : [];
      state.outputs = doc.outputs || {};
      state.pending = doc.pending || null;
      state.canRun = Boolean(doc.can_run);
      state.runnerReady = Boolean(doc.runner_ready);
      showKernel(doc.kernel);
      render();
      setBusy(false);
      status('نوتبوک بارگذاری شد.', 'saved');
      // A cell that was running when the page was closed is still the
      // kernel's; its answer is collected here instead of being lost.
      if (state.pending) {
        const token = state.pending.token;
        const cell = state.pending.cell;
        state.pending = null;
        setBusy(true);
        await poll(token);
        setBusy(false);
        if (!state.outputs[cell]) status('ادامهٔ اجرای سلول قبلی بررسی شد.', 'saved');
      }
    } catch (error) {
      status(error.message, 'error');
    }
  }

  // The workspace can replace this document from a real .ipynb file it just
  // imported; the notebook rereads the server instead of showing stale cells.
  document.addEventListener('ws:notebook-changed', () => {
    if (!state.loaded) return;
    state.loaded = false;
    state.saveTimer = null;
    load();
  });

  window.addEventListener('beforeunload', event => {
    if (state.saveTimer || state.saving) {
      event.preventDefault();
      event.returnValue = '';
    }
  });
})();
