(() => {
  'use strict';
  const messageNode = document.querySelector('[data-ws-message]');
  const message = text => { if (messageNode) messageNode.textContent = text; };
  // A request that never reached the server has no server message to show, so
  // it is marked here and replaced with one plain sentence instead of the
  // browser's own "Failed to fetch". The caller keeps its unsaved state.
  const offline = () => (typeof navigator !== 'undefined' && navigator.onLine === false);
  function transportError(cause, timedOut) {
    const error = new Error(timedOut
      ? 'پاسخ سرور در زمان مجاز نرسید؛ عملیات نامشخص است. پیش از تکرار، وضعیت فایل‌ها را از سرور بازخوانی کنید.'
      : offline()
        ? 'اتصال به سرور قطع است؛ تغییرات ذخیره‌نشده در همین صفحه محفوظ می‌ماند و پس از وصل‌شدن دوباره تلاش کنید.'
        : 'ارتباط با سرور برقرار نشد؛ تغییرات ذخیره‌نشده در همین صفحه محفوظ می‌ماند. اتصال را بررسی کنید.');
    error.transport = true;
    error.timedOut = Boolean(timedOut);
    error.cause = cause;
    return error;
  }
  async function request(url, data) {
    const controller = new AbortController();
    let timedOut = false;
    const timer = setTimeout(() => { timedOut = true; controller.abort(); }, 30000);
    let response;
    try {
      response = await fetch(url, {method: data ? 'POST' : 'GET', body: data, credentials: 'same-origin', signal: controller.signal, headers: {'Accept': 'application/json'}});
    } catch (error) {
      throw transportError(error, timedOut);
    } finally { clearTimeout(timer); }
    const type = response.headers.get('Content-Type') || '';
    if (!type.includes('application/json')) {
      // A redirected login page or an error page: the session, not the data,
      // is what failed. Marked so a save never claims its content was rejected.
      const error = new Error(response.status === 401 || response.status === 403
        ? 'نشست شما منقضی شده است؛ پس از ورود دوباره همین تغییرات را ذخیره کنید.'
        : 'پاسخ سرور قابل خواندن نبود؛ وضعیت واقعی را با بازخوانی نسخه از سرور بررسی کنید.');
      error.transport = true;
      error.status = response.status;
      throw error;
    }
    let result;
    try { result = await response.json(); }
    catch (error) { throw transportError(error, false); }
    if (!response.ok) {
      // The backend's own message is shown as-is; only the status is attached
      // so callers can tell a version conflict apart from a refusal.
      const error = new Error(result.error || 'درخواست انجام نشد.');
      error.status = response.status;
      error.body = result;
      throw error;
    }
    return result;
  }
  document.querySelectorAll('[data-confirm]').forEach(button => {
    button.addEventListener('click', event => {
      if (!event.defaultPrevented && !window.confirm(button.dataset.confirm)) event.preventDefault();
    });
  });
  document.querySelectorAll('.pn-categories [data-ws-form] :is(input,select,textarea)').forEach(field => {
    const custom = field.tagName === 'SELECT';
    field.addEventListener('invalid', () => {
      if (custom) field.setCustomValidity('یک گزینه انتخاب کنید.');
      message(field.validationMessage);
    });
    field.addEventListener('input', () => { if (custom) field.setCustomValidity(''); });
    field.addEventListener('change', () => { if (custom) field.setCustomValidity(''); });
  });
  document.querySelectorAll('[data-ws-form]').forEach(form => {
    form.addEventListener('submit', async event => {
      // Category actions answer with a redirect and a flash message, which fetch
      // cannot surface, so they are left to the browser.
      if (form.action.includes('/category/')) return;
      event.preventDefault();
      const button = form.querySelector('button');
      if (button.disabled) return;
      const label = button.textContent;
      button.disabled = true;
      button.setAttribute('aria-busy', 'true');
      button.textContent = 'در حال ذخیره…';
      try {
        const result = await request(form.action, new FormData(form));
        if (form.action.endsWith('/create') || form.action.endsWith('/legacy')) location.assign('/dashboard/workspace/' + result.id);
        else if (form.action.endsWith('/admin-template-save')) location.assign('/dashboard/workspace-templates?edit=' + result.id);
        else location.reload();
      } catch (error) {
        message(error.message);
        button.disabled = false;
        button.removeAttribute('aria-busy');
        button.textContent = label;
      }
    });
  });
  const root = document.querySelector('[data-ws-project]');
  if (!root) return;
  const project = Number(root.dataset.wsProject);
  const csrf = root.dataset.csrf;
  const code = root.querySelector('[data-ws-code]');
  const tree = root.querySelector('[data-ws-tree]');
  const filename = root.querySelector('[data-ws-filename]');
  const createForm = root.querySelector('[data-ws-create]');
  const createInput = root.querySelector('[data-ws-create-input]');
  const createLabel = root.querySelector('[data-ws-create-label]');
  const createHint = root.querySelector('[data-ws-create-hint]');
  const entry = root.querySelector('[data-ws-entry]');
  const runState = root.querySelector('[data-ws-run-state]');
  const output = root.querySelector('[data-ws-output]');
  const download = root.querySelector('[data-ws-download]');
  const lines = root.querySelector('[data-ws-lines]');
  const commandInput = root.querySelector('[data-ws-command]');
  const commandSubmit = root.querySelector('[data-ws-terminal-submit]');
  const history = [];
  let historyIndex = 0, historyDraft = '', pendingCommand = '';
  const buttons = Object.fromEntries(Array.from(root.querySelectorAll('[data-ws-action]'), node => [node.dataset.wsAction, node]));
  let files = {}, selected = '', revision = 0, dirty = false, busy = false, ready = false, runner = false;
  const collapsed = new Set();
  let runId = null, requestKey = null, pendingEntry = '', pendingAssess = false, result = null, timer = null, termOwned = false, termPending = null;
  let datasetPaths = new Set(), downloading = null, previewUrl = null, artifactUrls = [], uploadsValid = false;
  const tabs = Array.from(root.querySelectorAll('[data-ws-tab]'));
  function showPane(name) {
    tabs.forEach(tab => { const selected = tab.dataset.wsTab === name; tab.setAttribute('aria-selected', String(selected)); tab.tabIndex = selected ? 0 : -1; });
    root.querySelectorAll('[data-ws-pane]').forEach(pane => { pane.hidden = pane.dataset.wsPane !== name; });
  }
  tabs.forEach((tab, index) => {
    tab.addEventListener('click', () => showPane(tab.dataset.wsTab));
    tab.addEventListener('keydown', event => {
      if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
      event.preventDefault();
      const next = event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1 : (index + (event.key === 'ArrowLeft' ? 1 : -1) + tabs.length) % tabs.length;
      showPane(tabs[next].dataset.wsTab); tabs[next].focus();
    });
  });
  function pngUrl(data) {
    try {
      const bytes = Uint8Array.from(atob(data), c => c.charCodeAt(0));
      if (![137, 80, 78, 71, 13, 10, 26, 10].every((value, i) => bytes[i] === value)) return null;
      return URL.createObjectURL(new Blob([bytes], {type: 'image/png'}));
    } catch (_) { return null; }
  }
  function renderPlots(items) {
    artifactUrls.forEach(url => URL.revokeObjectURL(url)); artifactUrls = [];
    const gallery = root.querySelector('[data-ws-plots]'); gallery.replaceChildren();
    for (const [name, file] of Object.entries(items || {})) {
      if (file.kind !== 'file' || !/\.png$/i.test(name)) continue;
      const url = pngUrl(file.data); if (!url) continue;
      artifactUrls.push(url);
      const card = document.createElement('figure');
      const image = document.createElement('img'); image.src = url; image.alt = 'نمودار یا تصویر خروجی: ' + name; image.loading = 'lazy';
      const caption = document.createElement('figcaption');
      const title = document.createElement('span'); title.textContent = name; title.dir = 'ltr';
      const download = document.createElement('a'); download.href = url; download.download = name.split('/').pop(); download.textContent = 'دانلود PNG';
      caption.append(title, download); card.append(image, caption); gallery.append(card);
    }
    root.querySelector('[data-ws-plot-count]').textContent = artifactUrls.length.toLocaleString('fa-IR');
    if (!artifactUrls.length) { const empty = document.createElement('p'); empty.className = 'ws-plots-empty'; empty.textContent = 'نموداری در خروجی این اجرا وجود ندارد. نمودار را باز نگه دار یا با plt.savefig("chart.png") ذخیره کن.'; gallery.append(empty); }
    return artifactUrls.length;
  }
  let multiFileState = null, runBudget = null, planInfo = null, capabilities = null, planStatus = null;
  // The server decides multi-file access; the editor only reports it, so a
  // plan change is never something the browser can talk its way around.
  function renderMultiFile(info) {
    multiFileState = info || null;
    const note = root.querySelector('[data-ws-entry-note]');
    if (!note) return;
    if (!info) { note.textContent = ''; note.dataset.state = ''; return; }
    if (!info.granted) { note.textContent = 'اجرای بیش از یک فایل پایتون در پلن فعلی فعال نیست؛ تنها فایل ورودی اجرا می‌شود.'; note.dataset.state = 'limited'; return; }
    if (info.limit === null) { note.textContent = 'پروژه چندفایلی: همهٔ فایل‌های پایتون در پوشهٔ پروژه در دسترس اجرا هستند.'; note.dataset.state = 'ready'; return; }
    note.textContent = 'پروژه چندفایلی تا ' + info.limit.toLocaleString('fa-IR') + ' فایل پایتون؛ اکنون ' + Number(info.files || 0).toLocaleString('fa-IR') + ' فایل.';
    note.dataset.state = info.blocked ? 'limited' : 'ready';
  }
  function refreshUploads() {
    const items = [...root.querySelector('[data-ws-upload]').files];
    const zip = root.querySelector('[data-ws-zip]').files[0];
    const list = root.querySelector('[data-ws-upload-list]'); list.replaceChildren();
    let error = '';
    for (const file of [...items, ...(zip ? [zip] : [])]) {
      const item = document.createElement('li');
      const name = document.createElement('span'); name.textContent = file.name; name.dir = 'ltr';
      const size = document.createElement('small'); size.textContent = (file.size / 1024).toLocaleString('fa-IR', {maximumFractionDigits: 1}) + ' کیلوبایت';
      item.append(name, size); list.append(item);
    }
    if (items.some(file => file.size > 1048576 || !pathValid(file.name) || !/\.(py|csv|json|txt|md|png|joblib|pkl|npy|npz)$/i.test(file.name))) error = 'نام، قالب یا حجم فایل معتبر نیست؛ هر فایل حداکثر ۱ مگابایت.';
    if (zip && (!/\.zip$/i.test(zip.name) || zip.size > 5242880)) error = 'مجموعه باید ZIP و حداکثر ۵ مگابایت باشد.';
    if (items.length > 100 || items.reduce((total, file) => total + file.size, 0) > 5242880) error = 'مجموع فایل‌ها بیشتر از سهمیهٔ ۵ مگابایتی یا ۱۰۰ فایل است.';
    uploadsValid = Boolean(items.length || zip) && !error;
    const note = root.querySelector('[data-ws-upload-note]'); note.textContent = error || (uploadsValid ? 'آمادهٔ بارگذاری؛ فایل هم‌نام جایگزین می‌شود. سهمیه و محتوای ZIP روی سرور بررسی می‌شوند.' : 'هر فایل حداکثر ۱ مگابایت؛ کل پروژه ۵ مگابایت.'); note.dataset.error = String(Boolean(error));
    refreshButtons();
  }
  root.querySelector('[data-ws-upload]').addEventListener('change', refreshUploads);
  root.querySelector('[data-ws-zip]').addEventListener('change', refreshUploads);
  const binary = name => /\.(png|joblib|pkl|npy|npz)$/i.test(name);
  const pathValid = path => typeof path === 'string' && path.length <= 160 && /^[A-Za-z0-9_][A-Za-z0-9_. /-]*$/.test(path) && path.split('/').every(p => p && !p.startsWith('.') && p.trim() === p);
  const encode = text => { const bytes = new TextEncoder().encode(text); let raw = ''; for (const byte of bytes) raw += String.fromCharCode(byte); return btoa(raw); };
  const decode = data => new TextDecoder('utf-8', {fatal: true}).decode(Uint8Array.from(atob(data), c => c.charCodeAt(0)));
  const active = () => runId !== null;
  function refreshButtons() {
    const locked = busy || downloading !== null;
    code.readOnly = datasetPaths.has(selected) || locked;
    Object.values(buttons).forEach(button => { button.disabled = !ready || locked; });
    const budgetSpent = runBudget !== null && runBudget.limit > 0 && runBudget.remaining === 0;
    buttons.run.disabled = !ready || locked || !runner || budgetSpent;
    buttons.run.textContent = active() ? 'بررسی وضعیت اجرا' : requestKey ? 'تلاش مجدد همان درخواست' : budgetSpent ? 'سهمیهٔ ۵ ساعت تکمیل شد' : 'اجرای Python';
    buttons.cancel.disabled = !ready || locked || !active();
    if (termEl('stop')) termEl('stop').disabled = !ready || !active();
    if (buttons.assess) buttons.assess.disabled = !ready || locked || !runner || active() || requestKey !== null;
    buttons.apply.disabled = !ready || locked || active() || dirty || !result || !['succeeded', 'program_error'].includes(result.state) || result.revision !== revision;
    buttons['remove-file'].disabled = !ready || locked || !selected || datasetPaths.has(selected);
    commandInput.disabled = commandSubmit.disabled = !ready || locked || !runner || active() || requestKey !== null || !(termSession && termSession.state === 'open');
    buttons.rename.disabled = !ready || locked || !selected || datasetPaths.has(selected);
    buttons.move.disabled = !ready || locked || !selected || datasetPaths.has(selected);
    buttons.upload.disabled = !ready || locked || !uploadsValid;
    buttons.upload.textContent = busy ? 'در حال پردازش…' : 'بارگذاری فایل‌های انتخابی';
    // A save that failed for a conflict or a transport error keeps priority over
    // the plain unsaved label until the next successful save or load.
    const syncNode = root.querySelector('[data-ws-sync]');
    if (syncNode && dirty && !['conflict', 'offline'].includes(syncNode.dataset.state)) setSync('dirty', '');
  }
  function updateLines() {
    const count = code.value.split('\n').length;
    lines.textContent = Array.from({length: count}, (_, i) => i + 1).join('\n');
    root.querySelector('[data-ws-editor-status]').textContent = (selected ? selected.split('.').pop().toUpperCase() : 'Python') + (binary(selected) ? ' · فایل باینری' : ' · UTF-8 · ' + count.toLocaleString('fa-IR') + ' خط') + (datasetPaths.has(selected) ? ' · فقط‌خواندنی' : dirty ? ' · ذخیره‌نشده' : '');
  }
  function commitEditor() {
    if (selected && files[selected] && files[selected].kind === 'file' && !code.disabled && !datasetPaths.has(selected)) files[selected].data = encode(code.value);
  }
  function select(name) {
    commitEditor(); selected = name || '';
    filename.textContent = selected || 'فایل را انتخاب کنید';
    if (selected && files[selected]?.kind === 'directory') collapsed.delete(selected);
    const item = files[selected];
    code.readOnly = datasetPaths.has(selected) || downloading !== null;
    code.disabled = !item || item.kind === 'directory' || binary(selected);
    code.value = '';
    if (item && item.kind === 'file' && !binary(selected)) {
      try { code.value = decode(item.data); code.disabled = false; }
      catch (_) { code.disabled = true; message('فایل UTF-8 نیست؛ بدون تبدیل دانلود کنید.'); }
    }
    download.hidden = !item || item.kind !== 'file';
    download.href = '/workspace/download?id=' + project + '&file=' + encodeURIComponent(selected);
    if (previewUrl) URL.revokeObjectURL(previewUrl); previewUrl = null;
    const preview = root.querySelector('[data-ws-image-preview]'); preview.hidden = true;
    root.querySelector('[data-ws-code-wrap]').hidden = false;
    if (item?.kind === 'file' && /\.png$/i.test(selected)) {
      previewUrl = pngUrl(item.data);
      if (previewUrl) { root.querySelector('[data-ws-image]').src = previewUrl; preview.hidden = false; root.querySelector('[data-ws-code-wrap]').hidden = true; }
      else message('این فایل محتوای PNG معتبر ندارد؛ نسخهٔ اصلی را دانلود کنید.');
    }
    updateLines(); renderTree(); refreshButtons();
  }
  function renderTree() {
    tree.replaceChildren();
    renameField = null;
    const names = Object.keys(files).sort((a, b) => a.localeCompare(b));
    root.querySelector('[data-ws-file-count]').textContent = names.filter(name => files[name].kind === 'file').length.toLocaleString('fa-IR');
    if (!names.length) { const empty = document.createElement('p'); empty.textContent = 'اولین فایل پروژه را بساز یا بارگذاری کن.'; empty.className = 'ws-tree-empty'; tree.append(empty); return; }
    const children = new Map([['', []]]);
    const ensure = path => { if (!children.has(path)) children.set(path, []); return children.get(path); };
    names.forEach(name => {
      if (files[name].kind === 'directory' && !children.has(name)) children.set(name, []);
      const parts = name.split('/'); parts.pop();
      const parent = parts.join('/');
      ensure(parent).push(name);
    });
    const build = (parent, depth) => {
      const list = document.createElement('ul');
      list.className = 'ws-tree-group'; list.setAttribute('role', 'group');
      if (parent !== '') list.style.setProperty('--ws-depth', String(depth));
      (children.get(parent) || []).sort((a, b) => {
        const da = files[a].kind === 'directory', db = files[b].kind === 'directory';
        if (da !== db) return da ? -1 : 1;
        return a.localeCompare(b);
      }).forEach(name => {
        const item = document.createElement('li'); item.className = 'ws-tree-item';
        const isDir = files[name].kind === 'directory';
        const open = isDir && !collapsed.has(name);
        if (renaming === name) {
          const field = document.createElement('input');
          field.type = 'text'; field.dir = 'ltr'; field.className = 'ws-tree-rename'; field.maxLength = 120;
          field.value = name.split('/').pop(); field.setAttribute('aria-label', 'نام جدید ' + name);
          field.dataset.wsRename = '1';
          field.addEventListener('keydown', event => {
            if (event.key === 'Enter') { event.preventDefault(); commitRename(field.value); }
            else if (event.key === 'Escape') { event.preventDefault(); renaming = ''; renderTree(); }
          });
          field.addEventListener('blur', () => { if (renaming === name) commitRename(field.value); });
          renameField = field;
          item.append(field); list.append(item); return;
        }
        const button = document.createElement('button');
        button.type = 'button'; button.dir = 'ltr'; button.title = name; button.setAttribute('role', 'treeitem');
        button.style.setProperty('--ws-depth', String(depth));
        button.setAttribute('aria-level', String(depth + 1));
        button.setAttribute('aria-pressed', String(selected === name));
        const icon = document.createElement('span'); icon.className = 'ws-tree-icon'; icon.setAttribute('aria-hidden', 'true');
        icon.textContent = isDir ? (open ? '▾' : '▸') : '·';
        const path = document.createElement('span'); path.className = 'ws-file-path'; path.textContent = name.split('/').pop();
        button.append(icon, path);
        if (datasetPaths.has(name)) { const lock = document.createElement('small'); lock.textContent = 'فقط‌خواندنی'; lock.dir = 'rtl'; button.append(lock); }
        if (isDir) {
          button.setAttribute('aria-expanded', String(open));
          const caret = document.createElement('span'); caret.className = 'ws-tree-caret';
          button.append(caret);
          // A folder selects itself for rename/move/delete targets; the
          // chevron (or a second click) folds it.
          button.addEventListener('click', event => {
            if (event.target.closest('.ws-tree-caret') || selected === name) { event.preventDefault(); toggle(name); }
            else select(name);
          });
          button.addEventListener('dblclick', event => { event.preventDefault(); toggle(name); });
        } else button.addEventListener('click', () => select(name));
        // Dragging a row onto a folder moves it there. Only folders accept a
        // drop, and read-only dataset paths never start a drag.
        if (!datasetPaths.has(name)) {
          button.draggable = true;
          button.addEventListener('dragstart', event => {
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', name);
            dragging = name;
          });
          button.addEventListener('dragend', () => { dragging = ''; });
        }
        if (isDir && !datasetPaths.has(name)) {
          button.addEventListener('dragover', event => {
            if (!dragging || dragging === name || name.startsWith(dragging + '/')) return;
            event.preventDefault(); event.dataTransfer.dropEffect = 'move'; button.dataset.drop = '1';
          });
          button.addEventListener('dragleave', () => { delete button.dataset.drop; });
          button.addEventListener('drop', async event => {
            event.preventDefault(); delete button.dataset.drop;
            const source = dragging || event.dataTransfer.getData('text/plain');
            if (!source || source === name || name.startsWith(source + '/')) return;
            if (datasetPaths.has(source)) { message('فایل‌های دیتاست قابل جابه‌جایی نیستند.'); return; }
            if (busy || !ready) return;
            busy = true; refreshButtons();
            try { await fsOp('move', {parent: name, path: source}); }
            catch (error) { message(error.message); }
            finally { busy = false; dragging = ''; refreshButtons(); }
          });
        }
        item.append(button);
        if (isDir && open) item.append(build(name, depth + 1));
        list.append(item);
      });
      return list;
    };
    tree.append(build('', 0));
    const usage = root.querySelector('[data-ws-usage]');
    if (usage) {
      const used = names.reduce((total, name) => total + (files[name].kind === 'file' ? decodedSize(name) : 0), 0);
      usage.textContent = names.length.toLocaleString('fa-IR') + ' مسیر · ' + (used / 1048576).toLocaleString('fa-IR', {maximumFractionDigits: 2}) + ' مگابایت از سقف پلن.';
    }
  }
  function toggle(name) {
    if (collapsed.has(name)) collapsed.delete(name); else collapsed.add(name);
    renderTree();
  }
  const decodedSize = name => {
    const data = files[name]?.data || '';
    return Math.max(0, Math.floor(data.length * 3 / 4) - (data.endsWith('==') ? 2 : data.endsWith('=') ? 1 : 0));
  };
  function form(values = {}) {
    const data = new FormData();
    Object.entries({csrf, id: project, revision, ...values}).forEach(([key, value]) => data.append(key, String(value)));
    return data;
  }
  // The five-hour command allowance is a plan value the server computed; the
  // panel only shows it and blocks the button when it is spent.
  const fa5 = value => Number(value).toLocaleString('fa-IR');
  // The server decides what a downgrade took away and what is over the new
  // ceiling; the panel only repeats it, so the reason is never a guess made here.
  function renderPlanStatus() {
    const node = root.querySelector('[data-ws-plan-notice]');
    if (!node) return;
    const note = planStatus && planStatus.read_only ? planStatus.notice : '';
    node.textContent = note || '';
    node.hidden = !note;
  }
  function renderBudget() {
    const node = root.querySelector('[data-ws-budget]');
    if (!node || !runBudget) return;
    if (!runBudget.limit) { node.textContent = 'سهمیهٔ اجرا تعریف نشده'; node.dataset.state = 'none'; return; }
    node.textContent = 'اجرا در ۵ ساعت: ' + fa5(runBudget.used) + ' از ' + fa5(runBudget.limit);
    node.dataset.state = runBudget.remaining === 0 ? 'empty' : 'ok';
    const reset = root.querySelector('[data-ws-budget-reset]');
    if (reset) reset.hidden = !(runBudget.remaining === 0 && runBudget.reset_at);
  }
  async function refreshBudget() {
    try { runBudget = (await request('/workspace/data?id=' + project)).budget || runBudget; renderBudget(); refreshButtons(); }
    catch (error) { /* the next load retries; the button state stays as shown */ }
  }

  /* Reads the server's copy. When this tab holds unsaved changes, that copy is
     stale by definition and loading it would silently throw the user's work
     away, so callers must resolve that first; the flag makes the choice
     explicit instead of relying on every call site remembering. */
  let loading = false;
  async function load(force = false) {
    if (dirty && !force) throw new Error('تغییرات ذخیره‌نشده هنوز روی سرور نگه داشته نشده‌اند؛ پیش از بازخوانی نسخه، ذخیره کنید.');
    if (loading) return;
    loading = true;
    let state;
    try { state = await request('/workspace/data?id=' + project); }
    finally { loading = false; }
    // A load that raced another tab's save must not replace the editor with a
    // newer state than the revision this tab will send next.
    selected = ''; files = {...state.files}; datasetPaths = new Set(state.dataset_paths || []); revision = state.revision; runner = state.runner_ready; dirty = false; ready = true;
    setSync('saved', '');
    if (state.pending_run) {
      // A terminal job left in flight belongs to its previous session. It is
      // reported as resumable polling only, never re-sent and never replayed.
      termPending = state.pending_run.entrypoint === 'noventix_terminal.py' ? state.pending_run : null;
      if (!termPending && state.pending_run.remote_id) runId = Number(state.pending_run.id);
      else if (!termPending) { requestKey = state.pending_run.request_key; pendingEntry = state.pending_run.entrypoint; }
      else if (state.pending_run.remote_id) runId = Number(state.pending_run.id);
    }
    if (state.entrypoint && !state.pending_run) entry.value = state.entrypoint;
    runBudget = state.budget || null; planInfo = state.plan || null; capabilities = state.capabilities || null; planStatus = state.plan_status || null;
    renderMultiFile(state.multi_file);
    renderBudget();
    renderPlanStatus();
    select(files['main.py'] ? 'main.py' : Object.keys(files)[0] || '');
    message('نسخه ' + revision.toLocaleString('fa-IR') + ' از سرور باز شد.' + (runner ? '' : ' موتور اجرا راه‌اندازی نشده است؛ ذخیره فایل‌ها فعال است.'));
    refreshButtons();
    const runtimeNode = root.querySelector('[data-ws-runtime]');
    if (!runner) {
      runtimeNode.textContent = 'موتور اجرای Python در دسترس نیست؛ ذخیره و ویرایش فایل‌ها فعال است.';
      runtimeNode.dataset.state = 'offline';
    } else {
      runtimeNode.textContent = 'در حال بررسی اتصال به موتور Python…';
      runtimeNode.dataset.state = 'checking';
      request('/workspace/runtime').then(runtime => {
        runtimeNode.textContent = 'Python ' + runtime.python + ' | ' + Object.entries(runtime.packages).map(([name, version]) => name + '==' + version).join(' | ');
        runtimeNode.dataset.state = 'ready';
      }).catch(error => {
        runner = false; refreshButtons();
        runtimeNode.textContent = 'اتصال به موتور Python برقرار نشد؛ ذخیره و ویرایش فایل‌ها فعال است.';
        runtimeNode.dataset.state = 'offline';
        message(error.message + ' ذخیره فایل‌ها همچنان در دسترس است.');
      });
    }
    if (runId && !timer) poll();
  }
  /* Saves the editor. Any failure leaves `dirty` true and the buffer intact:
     a refused or unreachable save never discards what the user typed. A
     version conflict is reported as such, and the older side is never written
     over the newer one. */
  async function save() {
    commitEditor();
    try {
      const state = await request('/workspace/save', form({files: JSON.stringify(files)}));
      revision = state.revision; dirty = false; updateLines();
      message('فایل‌ها در حساب شما ذخیره شدند؛ نسخه ' + revision.toLocaleString('fa-IR') + '.');
      setSync('saved', '');
      refreshButtons();
    } catch (error) {
      // A version conflict means another tab saved first. The server copy is
      // newer, so it is never overwritten from here and the local edits stay.
      if (error.status === 409) {
        const onServer = Number.isInteger(error.body?.revision) ? ' نسخهٔ فعلی روی سرور: ' + error.body.revision.toLocaleString('fa-IR') + '.' : '';
        setSync('conflict', error.message);
        message('ذخیره نشد: ' + error.message + onServer + ' تغییرات این تب از بین نرفته و روی سرور نوشته نشده‌اند؛ برای ادامه، نسخهٔ ذخیره‌شده را بازخوانی کنید.');
      } else if (error.transport) {
        setSync('offline', error.message);
        message('ذخیره نشد: ' + error.message);
      } else {
        setSync('error', error.message);
        message('ذخیره نشد: ' + error.message);
      }
      updateLines();
      throw error;
    }
  }
  /* One line that says whether the buffer in this tab is on the server. It is
     derived from `dirty` and the last request outcome, never assumed. */
  function setSync(state, note) {
    const node = root.querySelector('[data-ws-sync]');
    if (!node) return;
    const labels = {saved: 'همهٔ تغییرات روی سرور ذخیره شده است', dirty: 'تغییرات ذخیره‌نشده — Ctrl/Cmd+S', conflict: 'تعارض نسخه — تغییرات این تب روی سرور نیست', offline: 'ارتباط قطع است — تغییرات این تب محفوظ است', error: 'آخرین ذخیره انجام نشد'};
    node.dataset.state = state;
    node.textContent = labels[state] || '';
    node.title = note || '';
  }
  const labels = {queued: 'در صف', running: 'در حال اجرا', cancelling: 'در حال توقف', cancelled: 'متوقف‌شده', succeeded: 'موفق', program_error: 'خطای برنامه', dependency_error: 'وابستگی غیرمجاز یا نسخه ناسازگار', memory_limit: 'پایان سهمیه حافظه', cpu_limit: 'پایان سهمیه پردازنده', artifact_limit: 'محدودیت فایل خروجی', timeout: 'پایان مهلت اجرا', output_limit: 'خروجی بیش از حد مجاز', infrastructure_error: 'خطای زیرساخت اجرا'};
  async function poll() {
    clearTimeout(timer); timer = null;
    if (!runId) return;
    try {
      const state = await request('/workspace/run-state?id=' + runId);
      runState.textContent = labels[state.state] || state.state; runState.dataset.state = state.state;
      if (!termOwned) {
        output.textContent = state.stdout || (['queued', 'running', 'cancelling'].includes(state.state) ? 'در انتظار نتیجهٔ اجرا…' : 'خروجی متنی برای این اجرا ثبت نشده است.');
        root.querySelector('[data-ws-errors]').textContent = state.stderr || '';
        root.querySelector('[data-ws-error-panel]').hidden = !state.stderr;
      }
      if (termOwned && ['queued', 'running', 'cancelling'].includes(state.state)) termSetProcess('running', labels[state.state] || state.state);
      if (['queued', 'running', 'cancelling'].includes(state.state)) timer = setTimeout(poll, 1000);
      else {
        if (termOwned) termSettle(state);
        const assessment = root.querySelector('[data-ws-assessment]');
        assessment.hidden = !state.assessment;
        const checks = root.querySelector('[data-ws-checks]'); checks.replaceChildren();
        if (state.assessment) {
          root.querySelector('[data-ws-assessment-title]').textContent = state.assessment.passed ? (state.xp_awarded ? 'ارزیابی موفق؛ امتیاز ثبت شد.' : 'ارزیابی موفق؛ امتیاز قبلاً ثبت شده یا نسخه تغییر کرده است.') : 'ارزیابی ناموفق؛ معیارها را بررسی و دوباره تلاش کن.';
          for (const check of state.assessment.checks || []) {
            const item = document.createElement('li');
            item.textContent = (check.passed ? 'موفق' : 'ناموفق') + ' · ' + check.name + ' · ' + (labels[check.execution_state] || check.execution_state);
            checks.append(item);
          }
        }
        const plots = renderPlots(state.files);
        if (plots) showPane('plots');
        else if (state.stderr && !termOwned) showPane('output');
        result = state; runId = null; requestKey = null; pendingCommand = ''; pendingAssess = false; termOwned = false;
        message('اجرا پایان یافت؛ برای نگهداری فایل‌های تولیدشده دکمه ذخیره خروجی را بزنید.');
      }
    } catch (error) {
      // The run is still in flight on the server; a lost connection is not a
      // finished run. The state shown stays as it was and polling resumes,
      // obeying `navigator.onLine`, until the server answers or the come-back
      // listener retries it.
      if (error.transport) {
        // The label is left untouched: the last state the server reported was
        // an in-flight one, and inventing a "finished" label here would lie.
        message(error.message + ' اجرا همچنان در سرور در جریان است؛ وضعیت خودکار به‌روز می‌شود.');
        timer = setTimeout(poll, error.timedOut ? 4000 : 5000);
      } else {
        message(error.message + ' برای ادامه، بررسی وضعیت اجرا را بزنید؛ اجرای جدیدی ارسال نمی‌شود.');
      }
    }
    refreshButtons();
  }
  async function startRun(command = '', assess = false) {
    if (runId) { await poll(); return; }
    if (!requestKey) {
      const target = assess ? 'main.py' : entry.value.trim();
      if (!command && (!pathValid(target) || !target.endsWith('.py') || files[target]?.kind !== 'file')) throw new Error('فایل اجرایی پایتون موجود و معتبر انتخاب کنید.');
      if (!command && multiFileState?.blocked) throw new Error('پروژه چندفایلی از سقف پلن شما بیشتر است؛ اجرا با فایل‌های کمتر یا ارتقای پلن ممکن است.');
      await save(); requestKey = crypto.randomUUID(); pendingEntry = target; pendingCommand = command; pendingAssess = assess; termOwned = Boolean(command);
    }
    const state = await request('/workspace/run', form({request_key: requestKey, entrypoint: pendingEntry, terminal_command: pendingCommand, assess: pendingAssess ? '1' : '0'}));
    root.querySelector('[data-ws-assessment]').hidden = true;
    renderPlots({}); showPane(command ? 'terminal' : 'output');
    root.querySelector('[data-ws-error-panel]').hidden = true;
    output.textContent = 'در انتظار شروع اجرا…';
    runId = state.local_id; result = null; runState.textContent = 'در صف اجرا'; runState.dataset.state = 'queued'; await poll();
  }
  /* Terminal panel. Every command goes to the real isolated runtime through a
     terminal session, so the panel holds no simulated output: it shows what the
     runner produced and nothing else. Commands run one at a time; the stop
     button cancels the running job and the panel reports the state it got back. */
  const term = root.querySelector('[data-ws-term]');
  let termSession = null, termPolicy = null, termState = 'idle', termPolling = false;
  let termTimer = null, termStarted = 0, termOutput = '', termChunks = [];
  const termNum = value => Number(value).toLocaleString('fa-IR');
  const termEl = name => term && term.querySelector('[data-ws-term-' + name + ']');
  const termStatus = text => {
    const node = termEl('status');
    if (!node) return;
    node.textContent = text || '';
    node.hidden = !text;
    if (text) node.dataset.state = 'error';
    else delete node.dataset.state;
  };
  const termSessionLabel = () => {
    const node = termEl('session');
    if (!node) return;
    if (!termSession) { node.textContent = 'نشست: ایجاد نشده'; node.dataset.state = 'closed'; return; }
    if (termSession.state !== 'open') {
      node.textContent = termSession.state === 'expired' ? 'نشست: منقضی شده' : 'نشست: بسته شده';
      node.dataset.state = 'closed';
      return;
    }
    node.textContent = 'نشست: متصل' + (termSession.remaining !== null ? ' · ' + termNum(termSession.remaining) + ' فرمان' : ' · نامحدود');
    node.dataset.state = 'open';
  };
  const termSetProcess = (state, label) => {
    const node = termEl('process');
    if (!node) return;
    node.dataset.state = state;
    node.textContent = label;
  };
  const termQuota = () => {
    const node = termEl('quota');
    if (!node) return;
    if (!termPolicy) { node.textContent = '—'; return; }
    const left = termSession && termSession.remaining !== null ? termNum(termSession.remaining) : null;
    node.textContent = (left === null ? 'نامحدود' : left + ' فرمان') + (termPolicy.seconds > 0 ? ' · ' + termNum(termPolicy.seconds) + ' ثانیه' : '');
  };
  const termRender = () => {
    const log = termEl('log');
    if (!log) return;
    const atEnd = log.scrollHeight - log.scrollTop - log.clientHeight < 40;
    // The jump button exists to leave an auto-following log, so it is shown only
    // once the log has left the bottom; it was hidden exactly when needed.
    termEl('jump').hidden = atEnd;
    const fragment = document.createDocumentFragment();
    for (const chunk of termChunks) {
      const line = document.createElement('span');
      if (chunk.kind === 'input') line.className = 'ws-term-line ws-term-line-input';
      else if (chunk.kind === 'error') line.className = 'ws-term-line ws-term-line-error';
      else if (chunk.kind === 'note') line.className = 'ws-term-line ws-term-line-note';
      line.textContent = chunk.text;
      fragment.append(line);
    }
    log.replaceChildren(fragment);
    if (!termChunks.length) {
      const empty = document.createElement('span');
      empty.className = 'ws-term-line ws-term-line-note';
      empty.textContent = 'NOVENTIX · Python Terminal — برای دیدن فرمان‌های مجاز help را بزن.';
      log.append(empty);
    }
    termAutoScroll(atEnd);
  };
  // The log survives a page reload for this browser tab, which is the lifetime
  // of a terminal session. It is per project and never leaves the browser.
  const termStore = () => 'wsTermLog:' + project;
  const termSave = () => { try { sessionStorage.setItem(termStore(), JSON.stringify(termChunks.slice(-800))); } catch (error) { /* storage full or blocked */ } };
  const termRestore = () => {
    try { const raw = sessionStorage.getItem(termStore()); if (raw) termChunks = JSON.parse(raw); } catch (error) { termChunks = []; }
    if (!Array.isArray(termChunks)) termChunks = [];
  };
  const termPush = (text, kind = 'out') => {
    if (!text) return;
    termChunks.push({text: text.replace(/\n+$/, ''), kind});
    if (termChunks.length > 800) termChunks = termChunks.slice(-800);
    termSave();
    termRender();
  };
  const termAutoScroll = force => {
    const log = termEl('log');
    if (!log) return;
    const pinned = term.pinned !== false || force;
    if (pinned) log.scrollTop = log.scrollHeight;
    termEl('jump').hidden = log.scrollHeight - log.scrollTop - log.clientHeight < 40;
  };
  const termClock = () => {
    const node = termEl('clock');
    if (!node) return;
    if (!termStarted || termState !== 'running') return;
    node.textContent = ((performance.now() - termStarted) / 1000).toFixed(1) + 's';
    termTimer = setTimeout(termClock, 100);
  };
  function termApply(policy) {
    termPolicy = {...(termPolicy || {}), ...(policy || {})};
    const blocked = termEl('locked');
    if (blocked) blocked.hidden = !!termPolicy.enabled;
    if (!termPolicy.enabled) {
      if (termEl('lockedText')) termEl('lockedText').textContent = termPolicy.plan === 'silver'
        ? 'ترمینال در پلن نقره‌ای هنوز پیکربندی نشده است. پس از فعال‌شدن سهمیه توسط تیم پشتیبانی، ترمینال در همین صفحه باز می‌شود.'
        : 'ترمینال اختصاصی Python با پلن نقره‌ای به‌صورت محدود و با پلن طلایی و تیتانیومی به‌صورت کامل فعال است.';
    }
    termQuota();
  }
  function termRefresh() {
    termSessionLabel(); termQuota();
    const connected = !!termSession && termSession.state === 'open';
    if (termEl('connect')) termEl('connect').disabled = connected || !termPolicy?.enabled || !!termSession;
    if (termEl('disconnect')) termEl('disconnect').disabled = !connected;
    if (typeof refreshButtons === 'function' && ready) refreshButtons();
  }
  async function termOpen() {
    termStatus('');
    termSetProcess('loading', 'در حال اتصال…');
    if (termEl('connect')) termEl('connect').disabled = true;
    try {
      const data = await request('/workspace/terminal-open', form({revision}));
      termSession = data; termApply(data.policy);
      termPush('نشست ترمینال ایجاد شد. قصد اتصال به Runtime ایزوله. برای شروع، فرمان بزن.', 'note');
      termSetProcess('idle', 'آماده');
    } catch (error) {
      termSession = null;
      termStatus(error.plan === 'silver' ? 'ترمینال پلن نقره‌ای هنوز سهمیه‌بندی نشده است؛ با پشتیبانی تماس بگیرید.' : error.message);
      setPlanLock(error);
      termSetProcess('error', 'اتصال ناموفق');
      message(error.message);
    } finally { termRefresh(); }
  }
  // A refusal explains the upgrade path in the panel rather than only in a
  // toast. The server sends the message; the plan shown is the one the account
  // already had, never guessed here.
  function setPlanLock(error) {
    if (!/فعال نیست|نقره‌ای|ارتقا|سقف/.test(error.message || '')) return;
    const locked = termEl('locked');
    if (!locked) return;
    locked.hidden = false;
    if (termEl('lockedText')) termEl('lockedText').textContent = error.message;
  }
  async function termClose(quiet) {
    if (!termSession) return;
    const closing = termSession;
    termSession = null; termRefresh();
    try {
      const data = await request('/workspace/terminal-close', form({session: closing.id}));
      if (!quiet) termPush('نشست بسته شد · ' + termNum(data.commands) + ' فرمان اجرا شد.', 'note');
    } catch (error) { if (!quiet) termStatus(error.message); }
    termSessionLabel();
  }
  async function termStop() {
    if (!runId) return;
    if (termEl('stop')) termEl('stop').disabled = true;
    termSetProcess('stopping', 'در حال توقف…');
    try {
      await request('/workspace/cancel', form({run_id: runId, session: termSession?.id || ''}));
      termPush('درخواست توقف فرستاده شد.', 'note');
    } catch (error) { termStatus(error.message); }
    poll();
  }
  /* The panel reuses the workspace run pipeline so terminal commands and code
     runs share one queue, one stop control and one resource ceiling. */
  async function termRun(command) {
    if (!termSession || termSession.state !== 'open') throw new Error('نشست ترمینال باز نیست؛ روی اتصال بزن.');
    termStatus('');
    termPush('/workspace $ ' + command, 'input');
    termState = 'queued'; termSetProcess('running', 'در صف اجرا…');
    termStarted = performance.now(); clearTimeout(termTimer); termTimer = termClock();
    termRefresh();
    try {
      await save();
      const data = await request('/workspace/run', form({
        request_key: crypto.randomUUID(), entrypoint: entry.value.trim() || 'main.py',
        terminal_command: command, terminal_session: termSession.id, assess: '0',
      }));
      runId = data.local_id; result = null;
      termState = 'running';
      runState.textContent = 'در حال اجرا'; runState.dataset.state = 'running';
      termSetProcess('running', 'در حال اجرا');
      termRefresh();
      await poll();
    } catch (error) {
      termState = 'idle'; clearTimeout(termTimer);
      termPush(error.message, 'error');
      termStatus(error.message);
      termSetProcess('error', 'اجرا ناموفق');
      setPlanLock(error);
      termRefresh();
      // A closed or exhausted session is re-read from the server, which is the
      // authority on its state and remaining budget.
      if (/نشست|سقف فرمان/.test(error.message || '')) await termRefreshQuota();
    }
  }
  // Output is revealed line by line from the real result the runtime returned.
  // Nothing is invented: every line shown is a line the runner produced.
  function termStream(text, kind) {
    const lines = String(text).replace(/\n$/, '').split('\n');
    for (const line of lines) termPush(line, kind);
    if (typeof termEnsureVisible === 'function') termEnsureVisible();
  }
  function termReset() {
    termState = 'idle'; termStarted = 0; clearTimeout(termTimer);
    if (termEl('clock')) termEl('clock').textContent = '0.0s';
    termSetProcess('idle', 'آماده');
    termRefresh();
  }
  function termTimeoutNote(state) {
    // The ceiling comes from the runtime, which decides the deadline. The panel
    // only repeats the number the plan reports, and stays quiet when there is none.
    const ceiling = termNum(termPolicy?.seconds) !== '0' ? ' (' + termNum(termPolicy.seconds) + ' ثانیه)' : '';
    if (state === 'timeout') termPush('مهلت اجرا' + ceiling + ' پایان یافت و پردازه متوقف شد. اجرای طولانی‌تر را به بخش‌های کوچک‌تر تقسیم کن.', 'note');
    else if (state === 'cancelled') termPush('اجرا با درخواست کاربر متوقف شد.', 'note');
    else if (state === 'output_limit') termPush('حجم خروجی از سقف Runtime بیشتر شد و اجرا متوقف شد.', 'note');
    else if (state === 'memory_limit' || state === 'cpu_limit') termPush('سهمیهٔ منابع Runtime تکمیل شد و اجرا متوقف شد.', 'note');
  }
  // Calls made by poll() when a terminal run settles.
  function termSettle(state) {
    clearTimeout(termTimer);
    const elapsed = ((performance.now() - termStarted) / 1000).toFixed(1) + 's';
    if (termEl('clock')) termEl('clock').textContent = elapsed;
    if (state.stdout) termStream(state.stdout, 'out');
    if (state.stderr) termStream(state.stderr, 'error');
    termPush('[' + (labels[state.state] || state.state) + ' · exit ' + (state.exit_code ?? '—') + ' · ' + elapsed + ']', 'note');
    termTimeoutNote(state.state);
    termReset();
    termRefreshQuota();
  }
  async function termRefreshQuota() {
    if (!termSession) return;
    try { const data = await request('/workspace/terminal-state', form({session: termSession.id})); termSession = data; termApply(data.policy); } catch (error) { if (termSession) termSession = {...termSession, state: 'closed'}; }
    termRefresh();
  }
  if (term) {
    term.pinned = true;
    termEl('connect').addEventListener('click', () => termOpen());
    termEl('disconnect').addEventListener('click', () => termClose(false));
    termEl('stop').addEventListener('click', () => termStop());
    termEl('clear').addEventListener('click', () => { termChunks = []; termSave(); termRender(); termEl('jump').hidden = true; commandInput.focus(); });
    termEl('collapse').addEventListener('click', event => {
      const body = termEl('body');
      const closing = !body.hidden;
      body.hidden = closing;
      termEl('resize').hidden = closing;
      event.currentTarget.setAttribute('aria-expanded', String(!closing));
      event.currentTarget.textContent = closing ? 'بازکردن پنل' : 'بستن پنل';
    });
    termEl('jump').addEventListener('click', () => { term.pinned = true; termAutoScroll(true); });
    commandInput.addEventListener('keydown', event => {
      if (!['ArrowUp', 'ArrowDown'].includes(event.key) || commandInput.disabled) return;
      event.preventDefault();
      if (historyIndex === history.length) historyDraft = commandInput.value;
      historyIndex = Math.max(0, Math.min(history.length, historyIndex + (event.key === 'ArrowUp' ? -1 : 1)));
      commandInput.value = history[historyIndex] ?? historyDraft;
      if (event.key === 'ArrowDown' && historyIndex === history.length) commandInput.value = historyDraft;
    });
    termEl('log').addEventListener('scroll', event => {
      const log = event.currentTarget;
      const atEnd = log.scrollHeight - log.scrollTop - log.clientHeight < 40;
      term.pinned = atEnd;
      if (atEnd) log.scrollTop = log.scrollHeight;
      termEl('jump').hidden = atEnd;
    });
    termEl('form').addEventListener('submit', async event => {
      event.preventDefault();
      const value = commandInput.value.trim();
      if (!value || commandInput.disabled) return;
      history.push(value); historyIndex = history.length; historyDraft = ''; commandInput.value = '';
      commandInput.disabled = true; termEl('submit').disabled = true;
      try { await termRun(value); }
      finally { termRefresh(); if (!commandInput.disabled) commandInput.focus(); }
    });
  }
  /* Resize is pointer- and keyboard-driven, and the height is kept per user so
     the editor layout survives a reload. */
  if (term && termEl('resize')) {
    const handle = termEl('resize');
    const body = termEl('body');
    const stored = Number(localStorage.getItem('wsTermHeight'));
    if (stored >= 180) body.style.height = stored + 'px';
    const apply = height => {
      const next = Math.max(180, Math.min(Math.round(window.innerHeight * 0.75), Math.round(height)));
      body.style.height = next + 'px';
      termEl('log').scrollTop = termEl('log').scrollHeight;
    };
    handle.addEventListener('pointerdown', event => {
      if (event.button !== 0) return;
      event.preventDefault();
      handle.setPointerCapture(event.pointerId);
      const startY = event.clientY, startH = body.getBoundingClientRect().height;
      const move = moveEvent => apply(startH + (moveEvent.clientY - startY));
      const up = () => {
        handle.removeEventListener('pointermove', move);
        handle.removeEventListener('pointerup', up);
        handle.removeEventListener('pointercancel', up);
        localStorage.setItem('wsTermHeight', String(Math.round(body.getBoundingClientRect().height)));
      };
      handle.addEventListener('pointermove', move);
      handle.addEventListener('pointerup', up);
      handle.addEventListener('pointercancel', up);
    });
    handle.addEventListener('keydown', event => {
      if (!['ArrowUp', 'ArrowDown', 'Home'].includes(event.key)) return;
      event.preventDefault();
      const now = body.getBoundingClientRect().height;
      if (event.key === 'Home') apply(240);
      else apply(now + (event.key === 'ArrowUp' ? -30 : 30));
      localStorage.setItem('wsTermHeight', String(Math.round(body.getBoundingClientRect().height)));
    });
  }
  createForm.addEventListener('submit', async event => {
    event.preventDefault();
    if (busy || !ready) return;
    busy = true; refreshButtons();
    try { await submitCreate(); }
    catch (error) { createHint.textContent = error.message; createInput.focus(); }
    finally { busy = false; refreshButtons(); }
  });
  root.querySelector('[data-ws-create-cancel]').addEventListener('click', closeCreate);
  createInput.addEventListener('keydown', event => { if (event.key === 'Escape') { event.preventDefault(); closeCreate(); } });
  // A dropped row that lands outside any folder is ignored, not an error.
  tree.addEventListener('dragover', event => { if (dragging) event.preventDefault(); });
  tree.addEventListener('drop', event => { if (dragging && !event.defaultPrevented) event.preventDefault(); });
  // Creating while a folder is selected puts the new entry inside it.
  function folderTarget() {
    if (!selected) return '';
    if (files[selected]?.kind === 'directory') return selected;
    return selected.includes('/') ? selected.slice(0, selected.lastIndexOf('/')) : '';
  }
  async function fsOp(operation, values) {
    commitEditor();
    const data = form({operation, ...values});
    let state;
    try { state = await request('/workspace/files', data); }
    catch (error) {
      // Same rule as save(): a version conflict or a lost connection never
      // clears the editor buffer, and the reason is named, not guessed.
      if (error.status === 409) { setSync('conflict', ''); throw new Error('این پروژه در تب دیگری تغییر کرده است؛ برای این تغییر، نسخهٔ ذخیره‌شده را بازخوانی کنید. تغییرات این تب حفظ شده است.'); }
      if (error.transport) setSync('offline', error.message);
      throw error;
    }
    files = {...state.files}; revision = state.revision; dirty = false; setSync('saved', '');
    if (operation === 'file' || operation === 'folder') selected = values.parent ? values.parent + '/' + values.path : values.path;
    else if (operation === 'rename' && state.files[values.target]) selected = values.target;
    else if (operation === 'delete') selected = '';
    select(selected);
    message('تغییرات ساختار فایل‌ها ذخیره شد؛ نسخه ' + revision.toLocaleString('fa-IR') + '.');
  }
  // --- Inline creation ---------------------------------------------------
  // The two toolbar buttons open one small form instead of a permanent field,
  // so what will be created is always stated next to the name being typed.
  let createKind = '';
  function openCreate(kind) {
    createKind = kind;
    const folder = folderTarget();
    createLabel.textContent = kind === 'folder' ? 'نام پوشهٔ جدید' : 'نام فایل جدید';
    createHint.textContent = folder ? 'داخل پوشهٔ «' + folder + '» ساخته می‌شود.' : 'در ریشهٔ پروژه ساخته می‌شود.';
    createForm.hidden = false;
    root.querySelector('[data-ws-action="new-file"]').setAttribute('aria-expanded', String(kind === 'file'));
    root.querySelector('[data-ws-action="new-folder"]').setAttribute('aria-expanded', String(kind === 'folder'));
    createInput.value = '';
    createInput.focus();
  }
  function closeCreate() {
    createKind = ''; createForm.hidden = true; createInput.value = ''; createHint.textContent = '';
    root.querySelectorAll('[data-ws-action="new-file"],[data-ws-action="new-folder"]').forEach(button => button.setAttribute('aria-expanded', 'false'));
  }
  async function submitCreate() {
    const name = createInput.value.trim();
    if (!createKind) return;
    if (!pathValid(name) || name.includes('/')) throw new Error('نام را بدون اسلش وارد کن؛ حروف لاتین، رقم، خط تیره و نقطه مجاز است.');
    await fsOp(createKind, {parent: folderTarget(), path: name});
    closeCreate();
  }
  // --- Inline rename -----------------------------------------------------
  // Renaming replaces the tree row with an input holding the current name, so
  // Enter commits and Escape abandons without touching the other controls.
  let renaming = '';
  let dragging = '';
  let renameField = null;
  function beginRename() {
    if (!selected || datasetPaths.has(selected)) return;
    renaming = selected; renderTree();
    if (renameField) { renameField.focus(); renameField.select(); }
  }
  async function commitRename(value) {
    const previous = renaming;
    if (!previous) return;
    renaming = '';
    const name = String(value || '').trim();
    if (!name || !pathValid(name) || name.includes('/')) { renderTree(); message('نام جدید معتبر نیست؛ تغییر نام انجام نشد.'); return; }
    const parts = previous.split('/'); parts.pop();
    if (parts.concat(name).join('/') === previous) { renderTree(); return; }
    busy = true; refreshButtons();
    try { await fsOp('rename', {path: previous, target: parts.concat(name).join('/')}); }
    catch (error) { renderTree(); message(error.message); }
    finally { busy = false; refreshButtons(); }
  }
  async function act(action) {
    if (busy || !ready || downloading !== null) return;
    if (action === 'new-file' || action === 'new-folder') {
      if (createKind === (action === 'new-folder' ? 'folder' : 'file') && !createForm.hidden) { closeCreate(); return; }
      openCreate(action === 'new-folder' ? 'folder' : 'file'); return;
    }
    if (action === 'rename') { beginRename(); return; }
    busy = true; refreshButtons();
    try {
      if (action === 'save') await save();
      // The confirmation above is the user agreeing to discard the buffer, so
      // the load is forced; without it the dirty guard would refuse the reload
      // the user just approved and the button would look broken.
      if (action === 'reload' && (!dirty || confirm('تغییرات ذخیره‌نشده کنار گذاشته شوند؟'))) await load(true);
      if (action === 'move') {
        throw new Error('برای انتقال، فایل یا پوشه را با ماوس یا لمس بکش و روی پوشهٔ مقصد رها کن.');
      }
      if (action === 'remove-file' && selected) {
        const children = Object.keys(files).filter(path => path.startsWith(selected + '/'));
        const label = files[selected].kind === 'directory' ? 'پوشه' : 'فایل';
        if (!confirm(label + ' «' + selected + '»' + (children.length ? ' و ' + children.length.toLocaleString('fa-IR') + ' مورد داخل آن' : '') + ' حذف شود؟')) return;
        if (datasetPaths.has(selected)) throw new Error('فایل‌های دیتاست فقط‌خواندنی‌اند.');
        await fsOp('delete', {path: selected, recursive: children.length ? '1' : '0'});
      }
      if (action === 'upload') {
        if (!uploadsValid) throw new Error('ابتدا فایل معتبر انتخاب کن.');
        await save();
        const data = form();
        for (const file of root.querySelector('[data-ws-upload]').files) data.append('files[]', file);
        const zip = root.querySelector('[data-ws-zip]').files[0];
        if (zip) data.append('archive', zip);
        await request('/workspace/upload', data); await load(true);
        root.querySelector('[data-ws-upload]').value = ''; root.querySelector('[data-ws-zip]').value = ''; refreshUploads();
      }
      if (action === 'run') await startRun();
      if (action === 'assess') await startRun('', true);
      if (action === 'cancel' && runId) { await request('/workspace/cancel', form({run_id: runId})); await poll(); }
      if (action === 'apply' && result) {
        if (dirty) throw new Error('ابتدا تغییرات را ذخیره کنید؛ خروجی روی نسخه جدید بازنویسی نمی‌شود.');
        await request('/workspace/apply-output', form({run_id: result.local_id})); result = null; await load(true);
      }
      if (action === 'delete' && confirm('پروژه به سطل بازیافت منتقل شود؟')) {
        await request('/workspace/delete', form()); location.assign('/dashboard/workspace');
      }
    } catch (error) {
      // save() already wrote the explanation for its own failures — including
      // which revision the server holds on a conflict — so a generic re-fill
      // here would replace it with less than it says.
      if (action !== 'save') message(error.message);
    }
    finally { busy = false; refreshButtons(); }
  }
  const hfMessage = root.querySelector('[data-hf-message]');
  const hfResults = root.querySelector('[data-hf-results]');
  const hfDetail = root.querySelector('[data-hf-detail]');
  const hfImports = root.querySelector('[data-hf-imports]');
  const hfText = text => { hfMessage.textContent = text; };
  const hfNode = (tag, text) => { const node = document.createElement(tag); node.textContent = text; return node; };
  const bytesLabel = bytes => bytes === null ? 'نامشخص' : Number(bytes).toLocaleString('fa-IR') + ' بایت';
  function hfMetadata(dataset, container) {
    const title = hfNode('h3', dataset.id); title.dir = 'ltr'; container.append(title);
    const description = hfNode('p', dataset.description || 'توضیحی برای این دیتاست ثبت نشده است.'); description.className = 'ws-dataset-description'; container.append(description);
    const metadata = hfNode('div', ''); metadata.className = 'ws-dataset-tags';
    for (const text of [dataset.formats.join(' · ') || 'قالب نامشخص', bytesLabel(dataset.approximate_bytes), 'مجوز: ' + (Array.isArray(dataset.license) ? dataset.license.join('، ') : dataset.license || 'نامشخص')]) metadata.append(hfNode('span', text));
    container.append(metadata);
    const source = hfNode('a', 'منبع و شرایط استفاده'); source.className = 'ws-text-link'; source.href = dataset.source; source.target = '_blank'; source.rel = 'noopener noreferrer'; container.append(source);
  }
  async function hfShow(id) {
    hfText('در حال بررسی دسترسی، نسخه و فایل‌ها…');
    const data = await request('/workspace/datasets-detail?id=' + project + '&dataset=' + encodeURIComponent(id));
    hfDetail.replaceChildren(); hfDetail.hidden = false; hfMetadata(data, hfDetail);
    hfDetail.append(hfNode('p', data.notice));
    const options = hfNode('div', ''); options.className = 'ws-dataset-files';
    data.files.forEach(file => {
      const label = hfNode('label', ''); const input = document.createElement('input'); input.type = 'checkbox'; input.value = file.path;
      const text = hfNode('span', file.path); text.className = 'ws-dataset-file-name'; text.dir = 'ltr';
      const size = hfNode('small', bytesLabel(file.size)); size.className = 'ws-dataset-file-size';
      const kind = hfNode('span', file.path.split('.').pop().toUpperCase()); kind.className = 'ws-dataset-file-type';
      label.append(input, kind, text, size); options.append(label);
    });
    const heading = hfNode('h4', data.files.length.toLocaleString('fa-IR') + ' فایل قابل دریافت'); heading.className = 'ws-dataset-file-heading'; hfDetail.append(heading, options);
    const add = hfNode('button', 'افزودن فایل‌های انتخابی به پروژه'); add.className = 'btn btn-primary'; add.type = 'button'; add.disabled = !data.files.length;
    const selection = hfNode('p', 'هیچ فایلی انتخاب نشده است.'); selection.setAttribute('role', 'status');
    options.addEventListener('change', () => {
      const count = options.querySelectorAll('input:checked').length;
      selection.textContent = count.toLocaleString('fa-IR') + ' فایل از حداکثر ۱۰ فایل انتخاب شده است.';
    });
    hfDetail.append(selection);
    add.addEventListener('click', async () => {
      if (busy || !ready || downloading) { hfText('ابتدا عملیات جاری را پایان دهید.'); return; }
      const chosen = Array.from(options.querySelectorAll('input:checked'), input => input.value);
      if (!chosen.length || chosen.length > 10) { hfText('بین ۱ تا ۱۰ فایل انتخاب کنید.'); return; }
      busy = true; add.disabled = true; refreshButtons();
      try {
        await save();
        const job = await request('/workspace/datasets-begin', form({dataset: data.id, dataset_revision: data.revision, selected_files: JSON.stringify(chosen)}));
        await hfContinue(job);
      } catch (error) { hfText(error.message + ' وضعیت دریافت‌ها را بررسی کنید؛ ارسال تکراری فایل جدید نمی‌سازد.'); }
      finally { busy = false; add.disabled = false; refreshButtons(); await hfRefresh().catch(error => hfText(error.message)); }
    });
    hfDetail.append(add); hfText(data.files.length ? 'فایل‌ها را انتخاب کنید؛ دریافت فقط برای قالب و حجم مجاز فعال است.' : 'این دیتاست فایل کوچک و سازگار با MVP ندارد.');
  }
  async function hfContinue(job) {
    if (downloading) return;
    if (dirty) throw new Error('پیش از ادامه دریافت، تغییرات ویرایشگر را ذخیره کنید.');
    downloading = job.id; code.readOnly = true; refreshButtons();
    try {
      while (job.state === 'downloading') {
        hfText('دریافت ' + job.dataset_id + ': ' + Number(job.completed_files).toLocaleString('fa-IR') + ' از ' + Number(job.file_count).toLocaleString('fa-IR') + ' فایل تأیید شده است.');
        await hfRefresh();
        job = await request('/workspace/datasets-step', form({import_id: job.id}));
      }
      if (job.state === 'succeeded') {
        hfText('دیتاست در ' + job.directory + ' ذخیره شد. فایل‌های اصلی فقط‌خواندنی‌اند؛ در Python با مسیر نسبی بخوانید.');
        if (!dirty) await load();
        else message('دریافت کامل شد؛ پس از نگهداری تغییرات، نسخه سرور را باز کنید.');
      } else hfText(job.error || (job.state === 'cancelled' ? 'دریافت لغو شد.' : 'دریافت ناموفق بود.'));
    } finally { downloading = null; code.readOnly = datasetPaths.has(selected); refreshButtons(); }
  }
  async function hfRefresh() {
    const state = await request('/workspace/datasets-state?id=' + project);
    hfImports.replaceChildren();
    if (!state.imports.length) {
      const empty = hfNode('p', 'هنوز دیتاستی اضافه نکرده‌ای. با جست‌وجوی بالا اولین دادهٔ پروژه را پیدا کن.'); empty.className = 'ws-dataset-empty'; hfImports.append(empty);
    }
    state.imports.forEach(job => {
      const card = hfNode('article', ''); card.className = 'ws-dataset-import';
      const label = {downloading: 'در حال دریافت', succeeded: 'ذخیره و checksum تأیید شد', failed: 'ناموفق', cancelled: 'لغوشده'}[job.state] || job.state;
      card.append(hfNode('p', job.dataset_id + ' · ' + label + ' · ' + job.completed_files.toLocaleString('fa-IR') + '/' + job.file_count.toLocaleString('fa-IR')));
      card.append(hfNode('p', 'مجوز: ' + (Array.isArray(job.metadata.license) ? job.metadata.license.join('، ') : job.metadata.license || 'نامشخص')));
      const source = hfNode('a', 'منبع دیتاست'); source.href = job.metadata.source; source.target = '_blank'; source.rel = 'noopener noreferrer'; card.append(source);
      if (job.error) card.append(hfNode('p', job.error));
      if (job.state === 'succeeded') { const path = hfNode('code', job.directory); path.dir = 'ltr'; card.append(path); }
      if (job.state === 'downloading') {
        const resume = hfNode('button', downloading === job.id ? 'در حال دریافت…' : 'ادامه دریافت / بررسی وضعیت'); resume.type = 'button'; resume.disabled = downloading !== null;
        resume.addEventListener('click', () => { if (busy || !ready) { hfText('ابتدا عملیات میزکار را پایان دهید.'); return; } hfContinue(job).then(hfRefresh).catch(error => hfText(error.message)); });
        const cancel = hfNode('button', 'لغو دریافت'); cancel.type = 'button';
        cancel.addEventListener('click', async () => { cancel.disabled = true; try { await request('/workspace/datasets-cancel', form({import_id: job.id})); await hfRefresh(); hfText('درخواست لغو ثبت شد.'); } catch (error) { hfText(error.message); cancel.disabled = false; } });
        resume.className = 'btn btn-outline'; cancel.className = 'btn btn-outline'; card.append(resume, cancel);
      }
      hfImports.append(card);
    });
  }
  root.querySelector('[data-hf-search]').addEventListener('submit', async event => {
    event.preventDefault(); const button = event.currentTarget.querySelector('button'); button.disabled = true; button.textContent = 'در حال جست‌وجو…'; hfResults.setAttribute('aria-busy', 'true'); hfText('در حال جست‌وجوی منابع عمومی…');
    try {
      const query = root.querySelector('[data-hf-query]').value.trim();
      const data = await request('/workspace/datasets-search?id=' + project + '&q=' + encodeURIComponent(query));
      hfResults.replaceChildren(); hfDetail.hidden = true;
      data.datasets.forEach(dataset => {
        const card = hfNode('article', ''); hfMetadata(dataset, card);
        const inspect = hfNode('button', 'بررسی فایل‌ها'); inspect.className = 'btn btn-outline'; inspect.type = 'button';
        inspect.addEventListener('click', async () => { inspect.disabled = true; try { await hfShow(dataset.id); } catch (error) { hfText(error.message); } finally { inspect.disabled = false; } });
        card.append(inspect); hfResults.append(card);
      });
      if (!data.datasets.length) { const empty = hfNode('p', 'نتیجه‌ای پیدا نشد؛ یک نام کوتاه‌تر یا موضوع دیگری را امتحان کن.'); empty.className = 'ws-dataset-empty'; hfResults.append(empty); }
      hfText(data.datasets.length ? data.datasets.length.toLocaleString('fa-IR') + ' دیتاست پیدا شد؛ برای انتخاب فایل‌ها، جزئیات را بررسی کن.' : 'دیتاست عمومی سازگار با جست‌وجو پیدا نشد.');
    } catch (error) { hfText(error.message); }
    finally { button.disabled = false; button.textContent = 'جست‌وجوی دیتاست'; hfResults.setAttribute('aria-busy', 'false'); }
  });
  root.querySelector('[data-hf-refresh]').addEventListener('click', () => hfRefresh().catch(error => hfText(error.message)));
  hfRefresh().catch(error => hfText(error.message));
  /* Version history panel. It shows stored versions and restores one only after
     an explicit confirmation; the server re-checks ownership and the plan. */
  (() => {
    const panel = root.querySelector('[data-ws-versions]');
    if (!panel) return;
    const fa = value => Number(value).toLocaleString('fa-IR');
    const statusNode = panel.querySelector('[data-ws-versions-status]');
    const locked = panel.querySelector('[data-ws-versions-locked]');
    const body = panel.querySelector('[data-ws-versions-body]');
    const timeline = panel.querySelector('[data-ws-timeline]');
    const detail = panel.querySelector('[data-ws-version-detail]');
    const detailTitle = panel.querySelector('[data-ws-version-title]');
    const badge = panel.querySelector('[data-ws-version-badge]');
    const fileList = panel.querySelector('[data-ws-version-files]');
    const preview = panel.querySelector('[data-ws-version-preview]');
    const refresh = panel.querySelector('[data-ws-versions-refresh]');
    const restoreOpen = panel.querySelector('[data-ws-restore-open]');
    const restoreNote = panel.querySelector('[data-ws-restore-note]');
    const dialog = panel.querySelector('[data-ws-restore-dialog]');
    const warning = panel.querySelector('[data-ws-restore-warning]');
    const target = panel.querySelector('[data-ws-restore-target]');
    const compareOpen = panel.querySelector('[data-ws-compare-open]');
    const diffBox = panel.querySelector('[data-ws-diff]');
    const resultNode = panel.querySelector('[data-ws-restore-result]');
    const confirmRestore = panel.querySelector('[data-ws-restore-confirm]');
    const sources = {create: 'ایجاد پروژه', save: 'ذخیرهٔ ویرایشگر', files: 'تغییر ساختار فایل'};
    const stamp = value => {
      const date = new Date(String(value).replace(' ', 'T') + 'Z');
      return Number.isNaN(date.getTime()) ? String(value) : date.toLocaleString('fa-IR', {dateStyle: 'medium', timeStyle: 'short'});
    };
    const setStatus = (text, state) => {
      statusNode.textContent = text;
      statusNode.hidden = text === '';
      if (state) statusNode.dataset.state = state; else delete statusNode.dataset.state;
    };
    let current = null, policy = {}, restoring = false;
    function showLocked(policy) {
      locked.replaceChildren(); locked.hidden = false; body.hidden = true;
      const box = document.createElement('div'); box.className = 'ws-versions-lock';
      const title = document.createElement('h3');
      title.textContent = policy.plan === 'bronze' ? 'تاریخچهٔ نسخه‌ها در پلن برنزی فعال نیست' : 'تاریخچهٔ نسخه‌ها در پلن رایگان فعال نیست';
      const text = document.createElement('p');
      text.textContent = 'با پلن نقره‌ای تاریخچهٔ محدود و با پلن طلایی و تیتانیومی تاریخچه و بازیابی کامل نسخه‌ها در دسترس است.';
      const link = document.createElement('a'); link.href = '/pricing'; link.className = 'ws-text-link'; link.textContent = 'مشاهدهٔ پلن‌ها و ارتقا';
      box.append(title, text, link); locked.append(box);
      setStatus('', null);
    }
    function showEmpty(message) {
      locked.hidden = true; body.hidden = false; timeline.replaceChildren(); detail.hidden = true;
      const empty = document.createElement('li'); empty.className = 'ws-timeline-empty'; empty.textContent = message;
      timeline.append(empty); setStatus('', null);
    }
    function refreshRestoreButton() {
      const allowed = !!policy.restore;
      restoreOpen.disabled = !current || restoring || !allowed || (current && current.current);
      if (current && current.current) restoreNote.textContent = 'این محتوا هم‌اکنون فعال است؛ بازیابی لازم نیست.';
      else if (current && !allowed) restoreNote.textContent = policy.plan === 'silver' ? 'بازیابی نسخه در پلن نقره‌ای هنوز فعال نشده است؛ با پشتیبانی تماس بگیرید.' : 'بازیابی نسخه در پلن فعلی شما در دسترس نیست.';
      else restoreNote.textContent = '';
      // A version that already is the live state has nothing to compare against.
      compareOpen.disabled = !current || !policy.enabled || !!current.current;
      if (!current) { diffBox.hidden = true; diffBox.replaceChildren(); }
    }
    // Compares the open version with the live state (to=0, server side). The
    // server checks the plan and the owner; this only renders what it returns.
    async function openCompare() {
      if (!current) return;
      compareOpen.disabled = true;
      compareOpen.textContent = 'در حال مقایسه…';
      try {
        const data = await request('/workspace/version-compare?id=' + project + '&version=' + current.id + '&to=0');
        diffBox.replaceChildren();
        if (!data.files.length) {
          const note = document.createElement('p'); note.className = 'ws-diff-note';
          note.textContent = 'این نسخه با وضعیت فعلی پروژه یکسان است.'; diffBox.append(note);
        }
        for (const file of data.files) {
          const head = document.createElement('p'); head.className = 'ws-diff-file';
          const label = file.status === 'added' ? 'فقط در وضعیت فعلی' : file.status === 'removed' ? 'فقط در این نسخه' : 'تغییر کرده';
          head.textContent = file.path + ' · ' + label;
          diffBox.append(head);
          if (!file.lines.length) continue;
          const table = document.createElement('div'); table.className = 'ws-diff-lines';
          for (const row of file.lines) {
            const line = document.createElement('div'); line.className = 'ws-diff-row';
            for (const side of ['left', 'right']) {
              const cell = document.createElement('code');
              cell.className = 'ws-diff-cell ws-diff-' + side;
              cell.textContent = row[side] === null ? '' : String(row[side]);
              line.append(cell);
            }
            table.append(line);
          }
          diffBox.append(table);
          if (file.truncated) { const more = document.createElement('p'); more.className = 'ws-diff-note'; more.textContent = 'فایل طولانی است؛ فقط بخشی از تفاوت نمایش داده شد.'; diffBox.append(more); }
        }
        diffBox.hidden = false;
      } catch (error) {
        diffBox.replaceChildren();
        const note = document.createElement('p'); note.className = 'ws-diff-note';
        note.textContent = 'مقایسه انجام نشد: ' + error.message; diffBox.append(note);
        diffBox.hidden = false;
      } finally {
        compareOpen.disabled = !current || !policy.enabled || !!(current && current.current);
        compareOpen.textContent = 'مقایسه با وضعیت فعلی';
      }
    }
    async function openVersion(id, button) {
      timeline.querySelectorAll('button[aria-pressed=true]').forEach(node => node.setAttribute('aria-pressed', 'false'));
      button.setAttribute('aria-pressed', 'true');
      current = null; refreshRestoreButton();
      detail.hidden = false; detailTitle.textContent = 'در حال خواندن نسخه…'; fileList.replaceChildren(); preview.textContent = '';
      try {
        const data = await request('/workspace/version?id=' + project + '&version=' + id);
        current = data; policy = {...policy, ...(data.policy || {})};
        detailTitle.textContent = 'نسخهٔ ' + termNum(data.seq) + ' · ' + (sources[data.source] || data.source);
        badge.textContent = data.current ? 'هم‌اکنون فعال' : 'نسخهٔ قبلی';
        badge.dataset.current = String(!!data.current);
        const pickable = data.files.filter(file => file.kind === 'file');
        if (!pickable.length) preview.textContent = 'این نسخه فایلی ندارد.';
        pickable.forEach((file, index) => {
          const item = document.createElement('button'); item.type = 'button'; item.className = 'ws-version-file';
          const name = document.createElement('span'); name.textContent = file.path; name.dir = 'ltr';
          const size = document.createElement('small'); size.textContent = termNum(file.bytes) + ' بایت';
          item.append(name, size);
          item.addEventListener('click', () => {
            fileList.querySelectorAll('button').forEach(node => node.setAttribute('aria-pressed', 'false'));
            item.setAttribute('aria-pressed', 'true');
            preview.textContent = file.text === null || file.text === undefined ? 'این فایل محتوای متنی ندارد و در این نمایش خوانده نمی‌شود.' : (file.text || '(فایل خالی)');
          });
          fileList.append(item);
          if (index === 0) item.click();
        });
        refreshRestoreButton();
      } catch (error) {
        current = null; refreshRestoreButton();
        detailTitle.textContent = 'خواندن نسخه ممکن نشد';
        preview.textContent = error.message;
      }
    }
    function openDialog() {
      if (!current || restoring) return;
      resultNode.hidden = true; resultNode.textContent = ''; resultNode.dataset.state = '';
      confirmRestore.disabled = false; confirmRestore.textContent = 'بازیابی نسخه';
      warning.textContent = 'محتوای فعلی پروژه با نسخهٔ ' + termNum(current.seq) + ' جایگزین می‌شود. فایل‌هایی که فقط در وضعیت فعلی وجود دارند بعد از بازیابی در پروژهٔ زنده نخواهند بود.';
      target.textContent = 'نسخه ' + termNum(current.seq) + ' · ' + stamp(current.created_at);
      if (typeof dialog.showModal === 'function') dialog.showModal(); else dialog.setAttribute('open', '');
    }
    function closeDialog() {
      if (restoring) return;
      if (dialog.open) dialog.close(); else dialog.removeAttribute('open');
    }
    async function runRestore() {
      if (!current || restoring) return;
      restoring = true;
      confirmRestore.disabled = true; confirmRestore.textContent = 'در حال بازیابی…';
      resultNode.hidden = false; resultNode.dataset.state = 'loading'; resultNode.textContent = 'در حال بازیابی نسخه؛ تغییری در فایل‌ها نمی‌دهی.';
      try {
        const data = await request('/workspace/version-restore', form({revision, version: current.id}));
        resultNode.dataset.state = 'success';
        resultNode.textContent = 'نسخه ' + termNum(current.seq) + ' بازیابی شد؛ نسخه ' + termNum(data.revision) + ' اکنون فعال است. وضعیت قبلی به‌عنوان Snapshot نگه داشته شد.';
        restoring = false;
        // The editor is reloaded from the server so the files shown are the
        // ones that were just restored, not a stale browser copy. The restore
        // already committed on the server, so a failed reload is reported
        // separately instead of turning a successful restore into an error.
        let reloaded = true;
        try { await load(true); await loadVersions(); }
        catch (reloadError) {
          reloaded = false;
          message('نسخه بازیابی شد، اما بازخوانی ویرایشگر انجام نشد: ' + reloadError.message);
        }
        if (reloaded) message('نسخه ' + termNum(current.seq) + ' بازیابی شد؛ نسخه ' + termNum(data.revision) + ' اکنون فعال است.');
        if (dialog.open) dialog.close(); else dialog.removeAttribute('open');
        return;
      } catch (error) {
        resultNode.dataset.state = 'error';
        resultNode.textContent = 'بازیابی انجام نشد: ' + error.message;
      } finally {
        restoring = false;
        confirmRestore.disabled = false; confirmRestore.textContent = 'بازیابی نسخه';
        refreshRestoreButton();
      }
    }
    function renderList(data) {
      policy = data.policy || {};
      if (!policy.enabled && policy.plan !== 'gold' && policy.plan !== 'titanium') { showLocked(policy); return; }
      locked.hidden = true; body.hidden = false; timeline.replaceChildren(); detail.hidden = true; current = null;
      refreshRestoreButton();
      const versions = data.versions || [];
      if (!versions.length) { showEmpty('هنوز نسخه‌ای ثبت نشده است؛ با اولین ذخیرهٔ واقعی، نسخهٔ فعلی در این فهرست نگه داشته می‌شود.'); return; }
      const limit = policy.limit;
      versions.forEach(version => {
        const item = document.createElement('li'); item.className = 'ws-timeline-item';
        const button = document.createElement('button'); button.type = 'button'; button.className = 'ws-timeline-button';
        button.setAttribute('aria-pressed', 'false');
        const head = document.createElement('span'); head.className = 'ws-timeline-head';
        const seq = document.createElement('strong'); seq.textContent = 'نسخه ' + termNum(version.seq);
        const source = document.createElement('span'); source.className = 'ws-timeline-source';
        source.textContent = version.restored_from ? 'بازیابی نسخه ' + termNum(version.revision) : (sources[version.source] || version.source);
        head.append(seq, source);
        const meta = document.createElement('span'); meta.className = 'ws-timeline-meta';
        const time = document.createElement('time'); time.dateTime = String(version.created_at).replace(' ', 'T') + 'Z'; time.textContent = stamp(version.created_at);
        const size = document.createElement('span'); size.textContent = termNum(version.bytes) + ' بایت';
        meta.append(time, size);
        button.append(head, meta);
        button.addEventListener('click', () => openVersion(version.id, button).catch(error => { detailTitle.textContent = 'خواندن نسخه ممکن نشد'; preview.textContent = error.message; }));
        item.append(button); timeline.append(item);
      });
      if (limit === null || limit === undefined) setStatus('', null);
      else setStatus('تاریخچهٔ محدود: ' + termNum(versions.length) + ' از ' + termNum(limit) + ' نسخهٔ مجاز این پلن. نسخه‌های قدیمی‌تر خودکار کنار گذاشته می‌شوند.', null);
    }
    async function loadVersions() {
      setStatus('در حال بارگذاری تاریخچه…', 'loading'); locked.hidden = true; body.hidden = true;
      refresh.disabled = true; refresh.setAttribute('aria-busy', 'true');
      try { renderList(await request('/workspace/versions?id=' + project)); }
      catch (error) { setStatus(error.message, 'error'); locked.hidden = true; body.hidden = true; }
      finally { refresh.disabled = false; refresh.removeAttribute('aria-busy'); }
    }
    refresh.addEventListener('click', () => loadVersions());
    compareOpen.addEventListener('click', () => openCompare());
    restoreOpen.addEventListener('click', openDialog);
    confirmRestore.addEventListener('click', () => runRestore());
    dialog.querySelector('[data-ws-restore-cancel]').addEventListener('click', event => { event.preventDefault(); closeDialog(); });
    // Escape closes natively; this keeps state in sync while a request is open.
    dialog.addEventListener('cancel', event => { if (restoring) event.preventDefault(); });
    loadVersions();
  })();
  Object.entries(buttons).forEach(([action, button]) => button.addEventListener('click', () => act(action)));
  code.addEventListener('input', () => { dirty = true; updateLines(); refreshButtons(); });
  code.addEventListener('scroll', () => { lines.scrollTop = code.scrollTop; });
  code.addEventListener('keydown', event => {
    if (event.key === 'Tab' && !code.readOnly && !code.disabled) { event.preventDefault(); code.setRangeText('    ', code.selectionStart, code.selectionEnd, 'end'); dirty = true; updateLines(); }
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') { event.preventDefault(); act('save'); }
  });
  window.addEventListener('beforeunload', event => { if (dirty) { event.preventDefault(); event.returnValue = ''; } });
  window.addEventListener('pagehide', () => { artifactUrls.forEach(url => URL.revokeObjectURL(url)); if (previewUrl) URL.revokeObjectURL(previewUrl); });
  /* Reconnection: the browser telling us the link is back is the signal to
     resume what a lost connection paused, not to reload data over the buffer.
     A dirty editor is never reloaded; a run in flight resumes its polling. */
  window.addEventListener('offline', () => {
    // Unsaved work outranks the connection notice: it is what the user must
    // not lose, so the sync line keeps saying so and the toast explains why.
    root.dataset.wsConnection = 'offline';
    if (!dirty) setSync('offline', '');
    message('اتصال به شبکه قطع شد؛ تغییرات ذخیره‌نشده در همین صفحه باقی می‌ماند و پس از وصل‌شدن دوباره ذخیره می‌شود.');
  });
  window.addEventListener('online', () => {
    root.dataset.wsConnection = 'online';
    if (dirty) setSync('dirty', 'اتصال برقرار شد؛ تغییرات این تب هنوز ذخیره نشده است.');
    if (runId && !timer) poll();
    if (termSession && termSession.state === 'open') termRefreshQuota();
  });
  if (typeof navigator !== 'undefined' && navigator.onLine === false) root.dataset.wsConnection = 'offline';
  else root.dataset.wsConnection = 'online';
  /* The terminal reads its plan policy once, so the locked state and the quota
     are right before the first click. A refusal here is informational only: the
     server enforces the plan again on every command. */
  async function termInit() {
    if (!term) return;
    termRestore(); termRender();
    try {
      const data = await request('/workspace/terminal-open', form({revision}));
      termSession = data;
      termApply(data.policy);
      termPush('نشست ترمینال ایجاد شد · ' + (data.remaining === null ? 'سهمیهٔ نامحدود' : termNum(data.remaining) + ' فرمان باقی‌مانده'), 'note');
    } catch (error) {
      termSession = null;
      termPolicy = termPolicy || {enabled: false, plan: 'free'};
      setPlanLock(error);
      if (!termEl('locked').hidden) termApply({...termPolicy, enabled: false});
      else termStatus(error.message + ' دوباره تلاش کن.');
    }
    if (termPending) termPush('اجرای ترمینال از نشست قبلی در حال پردازش است؛ وضعیت به‌روز می‌شود.', 'note');
    termRefresh();
  }
  // A first load that cannot reach the server leaves every control disabled
  // rather than showing an empty editor as if the project were empty.
  load(true).then(termInit).catch(error => {
    message(error.message);
    if (error.transport) { root.dataset.wsConnection = 'offline'; setSync('offline', error.message); }
  });
})();

/* Challenges index: client-side filtering over the catalogue that is already
   rendered on the page. Nothing is fetched; counts come from the DOM. */
(() => {
  const root = document.querySelector('.pn-challenges');
  if (!root) return;
  const search = root.querySelector('[data-challenge-search]');
  const selects = Array.from(root.querySelectorAll('[data-challenge-filter]'));
  const cards = Array.from(root.querySelectorAll('[data-challenge]'));
  const count = root.querySelector('[data-challenge-count]');
  const empty = root.querySelector('[data-challenge-empty]');
  if (!search || !cards.length) return;

  const norm = value => (value || '').toString().trim().toLowerCase();
  const fa = value => value.toLocaleString('fa-IR');

  const apply = () => {
    const query = norm(search.value);
    const picks = selects.map(select => [select.dataset.challengeFilter, norm(select.value)]);
    let shown = 0;
    cards.forEach(card => {
      const title = norm(card.querySelector('.pn-challenge__title')?.textContent);
      let match = query === '' || title.includes(query);
      picks.forEach(([key, value]) => {
        if (!match || value === '') return;
        match = norm(card.dataset[key]) === value;
      });
      card.hidden = !match;
      if (match) shown++;
    });
    if (count) count.textContent = termNum(shown) + ' چالش';
    if (empty) empty.hidden = shown !== 0;
  };

  let frame = 0;
  const schedule = () => {
    if (frame) return;
    frame = requestAnimationFrame(() => { frame = 0; apply(); });
  };
  search.addEventListener('input', schedule);
  selects.forEach(select => select.addEventListener('change', apply));
  apply();
})();
