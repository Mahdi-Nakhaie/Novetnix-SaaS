(() => {
  'use strict';
  const messageNode = document.querySelector('[data-ws-message]');
  /* Notifications. The status node keeps the last sentence for assistive
     technology; the visible form is a toast with a timer line and a close
     button. Repeating the same sentence resets its own toast instead of
     stacking duplicates, and the stack is capped so a burst of events can
     never cover the editor. */
  const TOAST_TITLES = {success: 'انجام شد', error: 'خطا', warning: 'توجه', info: 'اطلاع'};
  const TOAST_ICONS = {success: '✓', error: '!', warning: '!', info: 'i'};
  const TOAST_LIMIT = 4;
  function showToast(text, kind) {
    const host = document.querySelector('[data-ws-toasts]');
    if (!host) return;
    kind = TOAST_TITLES[kind] ? kind : 'info';
    const last = host.lastElementChild;
    if (last && last.dataset.text === text) { armToast(last); return; }
    while (host.children.length >= TOAST_LIMIT) host.firstElementChild.remove();
    const toast = document.createElement('div');
    toast.className = 'ws-toast'; toast.dataset.kind = kind; toast.dataset.text = text;
    toast.setAttribute('role', kind === 'error' ? 'alert' : 'status');
    const icon = document.createElement('span'); icon.className = 'ws-toast__icon'; icon.textContent = TOAST_ICONS[kind]; icon.setAttribute('aria-hidden', 'true');
    const body = document.createElement('span'); body.className = 'ws-toast__text';
    const title = document.createElement('strong'); title.className = 'ws-toast__title'; title.textContent = TOAST_TITLES[kind];
    const line = document.createElement('span'); line.className = 'ws-toast__body'; line.textContent = text;
    body.append(title, line);
    const close = document.createElement('button'); close.type = 'button'; close.className = 'ws-toast__close'; close.textContent = '✕'; close.setAttribute('aria-label', 'بستن پیام');
    close.addEventListener('click', () => leaveToast(toast));
    const timer = document.createElement('span'); timer.className = 'ws-toast__timer'; timer.setAttribute('aria-hidden', 'true');
    toast.append(icon, body, close, timer);
    host.append(toast);
    armToast(toast);
  }
  function armToast(toast) {
    const life = toast.dataset.kind === 'error' ? 9000 : 5500;
    if (toast._timer) clearTimeout(toast._timer);
    const bar = toast.querySelector('.ws-toast__timer');
    if (bar) {
      bar.style.animationDuration = life + 'ms';
      // Restart the line when the same sentence arrives again.
      bar.style.animation = 'none'; void bar.offsetWidth; bar.style.animation = '';
    }
    toast._timer = setTimeout(() => leaveToast(toast), life);
  }
  function leaveToast(toast) {
    if (!toast || toast.dataset.leaving) return;
    if (toast._timer) clearTimeout(toast._timer);
    toast.dataset.leaving = 'true';
    setTimeout(() => toast.remove(), 170);
  }
  // Until the page has loaded its project, a sentence belongs to the silent
  // status line: the initial "loading" state is not an event worth a toast.
  let notificationsArmed = false;
  function message(text, kind) {
    if (!text) return;
    if (messageNode) messageNode.textContent = text;
    if (notificationsArmed) showToast(text, kind || 'info');
  }
  // A Pro subscription can lapse while this page is open. The server refuses the
  // next Professional request with editor_capability; this handle lets the
  // editor section react in place, so the page drops to the Standard editor
  // without a reload that would throw away unsaved work.
  const editorGate = {revoked: false, revoke: null};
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
      if (result.code === 'editor_capability' && editorGate.revoke) editorGate.revoke();
      throw error;
    }
    return result;
  }
  // The plan's active-project ceiling. The server alone decides it: the dialog
  // is only filled from the refusal payload (limit, active, upgrade), so the
  // page never keeps a second copy of the quota rule. It stays open until the
  // reader closes it, unlike an operation message which is transient.
  const limitDialog = document.querySelector('[data-limit-dialog]');
  const limitFa = value => Number(value).toLocaleString('fa-IR');
  function showLimit(body) {
    if (!limitDialog || !body || body.code !== 'project_limit') return false;
    const limit = Number(body.limit);
    const active = Number(body.active);
    const countNode = limitDialog.querySelector('[data-limit-count]');
    const track = limitDialog.querySelector('[data-limit-track]');
    const fill = limitDialog.querySelector('[data-limit-fill]');
    const plan = limitDialog.querySelector('[data-limit-plan]');
    const upgrade = limitDialog.querySelector('[data-limit-upgrade]');
    if (countNode) countNode.textContent = limitFa(active) + ' از ' + limitFa(limit) + ' پروژه';
    if (track) track.setAttribute('aria-label', 'ظرفیت پروژه‌های فعال: ' + limitFa(active) + ' از ' + limitFa(limit));
    if (fill) fill.style.setProperty('--pn-limit-ratio', String(limit > 0 ? Math.min(active / limit, 1) : 1));
    if (plan) {
      plan.hidden = !body.upgrade;
      plan.textContent = body.upgrade ? 'ارتقا به پلن «' + body.upgrade + '» ظرفیت بیشتری برای پروژه‌های فعال می‌دهد.' : '';
    }
    if (upgrade) upgrade.hidden = !body.upgrade;
    if (limitDialog.open) return true;
    if (typeof limitDialog.showModal === 'function') limitDialog.showModal();
    else limitDialog.setAttribute('open', '');
    document.body.classList.add('has-sheet');
    return true;
  }
  if (limitDialog) {
    const reduced = () => window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    let closing = false;
    const finish = () => {
      closing = false;
      limitDialog.classList.remove('is-closing');
      if (typeof limitDialog.close === 'function') limitDialog.close();
      else limitDialog.removeAttribute('open');
      document.body.classList.remove('has-sheet');
    };
    const closeLimit = () => {
      if (!limitDialog.open || closing) return;
      // The exit is short and one-shot; a timer guarantees the dialog closes
      // even if the animation's end event never arrives.
      if (reduced()) { finish(); return; }
      closing = true;
      const panel = limitDialog.querySelector('.pn-limit__panel');
      let done = false;
      const once = () => { if (done) return; done = true; finish(); };
      limitDialog.classList.add('is-closing');
      if (panel) panel.addEventListener('animationend', once, { once: true });
      setTimeout(once, 220);
    };
    limitDialog.querySelector('[data-limit-close]')?.addEventListener('click', closeLimit);
    limitDialog.querySelector('[data-limit-dismiss]')?.addEventListener('click', closeLimit);
    // A click on the dialog element itself is a click on the backdrop; the
    // panel is the only child that covers the dialog's own box.
    limitDialog.addEventListener('click', event => { if (event.target === limitDialog) closeLimit(); });
    limitDialog.addEventListener('cancel', event => { event.preventDefault(); closeLimit(); });
  }
  // The library page runs its own script; it reports the same refusal here so
  // both surfaces raise one dialog rather than two different messages.
  document.addEventListener('pn:project-limit', event => showLimit(event.detail));

  // One rename popup serves every project card: the card only carries the id,
  // the revision and the current title, and the dialog is filled from them.
  const renameDialog = document.querySelector('[data-pn-rename-dialog]');
  if (renameDialog) {
    const idField = renameDialog.querySelector('[data-pn-rename-id]');
    const revisionField = renameDialog.querySelector('[data-pn-rename-revision]');
    const titleField = renameDialog.querySelector('[data-pn-rename-title]');
    const closeRename = () => {
      if (typeof renameDialog.close === 'function') renameDialog.close();
      else renameDialog.removeAttribute('open');
    };
    document.querySelectorAll('[data-pn-rename]').forEach(button => {
      button.addEventListener('click', () => {
        if (idField) idField.value = button.dataset.id || '';
        if (revisionField) revisionField.value = button.dataset.revision || '';
        if (titleField) titleField.value = button.dataset.title || '';
        if (typeof renameDialog.showModal === 'function') renameDialog.showModal();
        else renameDialog.setAttribute('open', '');
        if (titleField) {
          titleField.focus();
          if (typeof titleField.select === 'function') titleField.select();
        }
      });
    });
    renameDialog.querySelectorAll('[data-pn-rename-close]').forEach(button => {
      button.addEventListener('click', closeRename);
    });
    renameDialog.addEventListener('click', event => { if (event.target === renameDialog) closeRename(); });
    renameDialog.addEventListener('cancel', event => { event.preventDefault(); closeRename(); });
    // A real submit: the rename endpoint answers with a redirect and a flash,
    // which a fetch could not surface, so the browser follows it.
    renameDialog.querySelector('form')?.addEventListener('submit', () => {
      const submit = renameDialog.querySelector('button[type="submit"], .pp-btn--primary');
      if (submit) { submit.disabled = true; submit.textContent = 'در حال ذخیره…'; }
    });
  }

  // The two category popups: one button opens the empty create form, one opens
  // the edit form filled from the card it came from. Both post normally, since
  // the endpoint answers with a redirect and a flash.
  const categoryCreate = document.querySelector('[data-pn-category-create]');
  const categoryForm = document.querySelector('[data-pn-category-form]');
  const openDialog = dialog => {
    if (!dialog) return;
    if (typeof dialog.showModal === 'function') dialog.showModal();
    else dialog.setAttribute('open', '');
  };
  const closeDialog = dialog => {
    if (!dialog) return;
    if (typeof dialog.close === 'function') dialog.close();
    else dialog.removeAttribute('open');
  };
  document.querySelectorAll('[data-pn-category-new]').forEach(button => {
    button.addEventListener('click', () => {
      const form = categoryCreate?.querySelector('form');
      form?.reset();
      openDialog(categoryCreate);
      form?.querySelector('[name="name"]')?.focus();
    });
  });
  document.querySelectorAll('[data-pn-category-edit]').forEach(button => {
    button.addEventListener('click', () => {
      if (!categoryForm) return;
      const id = categoryForm.querySelector('[data-pn-category-id]');
      const revision = categoryForm.querySelector('[data-pn-category-revision]');
      const name = categoryForm.querySelector('[data-pn-category-name]');
      const description = categoryForm.querySelector('[data-pn-category-description]');
      if (id) id.value = button.dataset.id || '';
      if (revision) revision.value = button.dataset.revision || '';
      if (name) name.value = button.dataset.name || '';
      if (description) description.value = button.dataset.description || '';
      openDialog(categoryForm);
      if (name) { name.focus(); if (typeof name.select === 'function') name.select(); }
    });
  });
  [categoryCreate, categoryForm].forEach(dialog => {
    if (!dialog) return;
    dialog.querySelectorAll('[data-pn-category-close]').forEach(button => {
      button.addEventListener('click', () => closeDialog(dialog));
    });
    dialog.addEventListener('click', event => { if (event.target === dialog) closeDialog(dialog); });
    dialog.addEventListener('cancel', event => { event.preventDefault(); closeDialog(dialog); });
    dialog.querySelector('form')?.addEventListener('submit', () => {
      const submit = dialog.querySelector('.pp-btn--primary');
      if (submit) { submit.disabled = true; submit.textContent = 'در حال ذخیره…'; }
    });
  });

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
        // A quota refusal is a business rule, not a transient failure: it opens
        // the persistent dialog instead of flashing past in the status line.
        if (!showLimit(error.body)) message(error.message);
        button.disabled = false;
        button.removeAttribute('aria-busy');
        button.textContent = label;
      }
    });
  });
  const root = document.querySelector('[data-ws-project]');
  if (!root) return;
  // Icon-only controls explain themselves with a Persian tooltip. The title is
  // moved to data-tip so the page draws its own bubble — same wording, same
  // direction — instead of the browser's native one appearing alongside it.
  root.querySelectorAll('.ws-activity__item[title],.ws-toolbar .ws-tool--icon[title]').forEach(node => {
    if (!node.dataset.tip) node.dataset.tip = node.title;
    node.removeAttribute('title');
  });
  const project = Number(root.dataset.wsProject);
  const csrf = root.dataset.csrf;
  const code = root.querySelector('[data-ws-code]');
  const previewImage = root.querySelector('[data-ws-image]');
  // A blob the browser refuses to decode would leave the code frame hidden
  // behind a broken <img>, which reads as an editor that never loaded. Give the
  // frame back instead of showing an empty picture.
  previewImage?.addEventListener('error', () => {
    const preview = root.querySelector('[data-ws-image-preview]');
    const scroller = root.querySelector('[data-ws-code-wrap]');
    if (preview) preview.hidden = true;
    if (scroller) scroller.hidden = false;
    message('پیش‌نمایش تصویر باز نشد؛ نسخهٔ اصلی را از لینک دانلود بگیر.', 'warning');
  });
  const tree = root.querySelector('[data-ws-tree]');
  const tabBar = root.querySelector('[data-ws-file-tabs]');
  const highlight = root.querySelector('[data-ws-highlight]');
  const createForm = root.querySelector('[data-ws-create]');
  const createInput = root.querySelector('[data-ws-create-input]');
  const createLabel = root.querySelector('[data-ws-create-label]');
  const createHint = root.querySelector('[data-ws-create-hint]');
  const runFile = root.querySelector('[data-ws-run-file]');
  const runState = root.querySelector('[data-ws-run-state]');
  const output = root.querySelector('[data-ws-output]');
  const download = root.querySelector('[data-ws-download]');
  const lines = root.querySelector('[data-ws-lines]');
  const commandInput = root.querySelector('[data-ws-command]');
  const commandSubmit = root.querySelector('[data-ws-term-submit]');
  const history = [];
  let historyIndex = 0, historyDraft = '', pendingCommand = '';
  // Two buttons can carry the same action (the explorer and the toolbar both
  // create a file), so they are all wired rather than only the last one found.
  const actionNodes = Array.from(root.querySelectorAll('[data-ws-action]'));
  const buttons = Object.fromEntries(actionNodes.map(node => [node.dataset.wsAction, node]));
  const assessNodes = actionNodes.filter(node => node.dataset.wsAction === 'assess');
  let files = {}, selected = '', revision = 0, ready = false, runner = false;
  // Unsaved text is held per file, not per editor widget: switching tabs or
  // closing one must never drop what was typed in another.
  const buffers = new Map();
  const dirtySet = new Set();
  // `selected` is what the user asked for; `shown` is the file whose text is
  // actually in the textarea right now. They differ for the moment between a
  // structure change and the load that follows it, and that gap is exactly
  // where one file's text used to be written into another: stashing must
  // always target the file that is on screen, never the one just chosen.
  let shown = '';
  // Which pane owns the caret. The split editor has two independent buffers,
  // so Run has to know which of them the user is working in.
  let activePane = 'main';
  let dirty = false;
  let busy = false;
  const collapsed = new Set();
  const openFiles = [];
  let runId = null, requestKey = null, pendingEntry = '', pendingAssess = false, result = null, timer = null, termOwned = false, termPending = null;
  let runStartedAt = null;
  let datasetPaths = new Set(), downloading = null, previewUrl = null, artifactUrls = [], uploadsValid = false;
  const fa = value => Number(value).toLocaleString('fa-IR');
  const tabs = Array.from(root.querySelectorAll('[data-ws-bt]'));
  const subTabs = Array.from(root.querySelectorAll('[data-ws-sub]'));
  const shell = root;
  const workbench = root.querySelector('[data-ws-workbench]');
  /* The dock and the sidebar share one selection model. Every view lives in
     exactly one place — Terminal, Output, Problems, History and Datasets in the
     dock; Explorer, Search and Resources in the sidebar — so showing a view
     opens the surface that holds it and lights the matching activity item. The
     two navigations can therefore never disagree about what is on screen. */
  const sidePanes = new Set(['resources']);
  const sideTitles = {explorer: 'فایل‌های پروژه', search: 'جست‌وجو در فایل‌های پروژه', resources: 'مصرف منابع'};
  const dockTitles = {versions: 'تاریخچهٔ نسخه‌ها', datasets: 'کتابخانهٔ دیتاست'};
  const activity = Array.from(root.querySelectorAll('[data-ws-view]'));
  const sideViews = Array.from(root.querySelectorAll('[data-ws-side]'));
  const sideTitle = root.querySelector('[data-ws-side-title]');
  const fileCount = root.querySelector('[data-ws-file-count]');
  const dockView = root.querySelector('[data-ws-dock-view]');
  let currentView = 'explorer';
  /* The rail reports what is actually on screen, not what was clicked last: the
     sidebar entry is pressed while its view is open, and a dock entry is pressed
     while that pane is the one in the dock. Two surfaces can therefore be
     visible at once and both read correctly. */
  function refreshActivity() {
    const sidebarOpen = workbench.dataset.sidebar === 'open';
    const dockOpen = workbench.dataset.bottom !== 'closed';
    // Only the dock's own panes decide a dock entry; the sidebar holds a pane
    // of its own (resource usage) that must not be mistaken for one.
    const dock = root.querySelector('[data-ws-bottom]');
    const shown = Array.from((dock || root).querySelectorAll('[data-ws-pane]')).find(pane => !pane.hidden);
    const dockView = shown ? shown.dataset.wsPane : '';
    activity.forEach(item => {
      const view = item.dataset.wsView;
      const side = sideTitles[view] !== undefined;
      item.setAttribute('aria-pressed', String(side ? sidebarOpen && currentView === view : dockOpen && dockView === view));
    });
  }
  function syncActivity(view) {
    sideViews.forEach(pane => { pane.hidden = pane.dataset.wsSide !== view; });
    if (sideTitle) sideTitle.textContent = sideTitles[view] || 'نوار کناری';
    if (fileCount) fileCount.hidden = view !== 'explorer';
    // A sidebar view that is also a named pane (resource usage) is shown and
    // hidden by the same selection, so the rail and the pane cannot disagree.
    root.querySelectorAll('[data-ws-side] [data-ws-pane]').forEach(pane => { pane.hidden = pane.dataset.wsPane !== view; });
  }
  function setSidebar(open, persist = true) {
    workbench.dataset.sidebar = open ? 'open' : 'closed';
    root.querySelectorAll('[data-ws-action="sidebar"]').forEach(button => button.setAttribute('aria-expanded', String(open)));
    // Opening always paints the selected view, so a panel opened from the top
    // bar can never come back empty because another surface last hid its pane.
    if (open) syncActivity(currentView);
    if (persist) store('wsSidebarOpen', open ? '1' : '0');
    refreshActivity();
  }
  function showSide(name) {
    currentView = name;
    syncActivity(name);
    setSidebar(true);
    if (name === 'resources') loadResources();
    if (name === 'search') {
      const field = root.querySelector('[data-ws-side-search-input]');
      if (field) { field.focus(); field.select(); }
    }
    try { localStorage.setItem('wsSideView', name); } catch (_) {}
    refreshActivity();
  }
  function updateDockView(name) {
    if (!dockView) return;
    const title = dockTitles[name];
    dockView.hidden = !title;
    if (!title) { dockView.replaceChildren(); return; }
    dockView.replaceChildren();
    const label = document.createElement('span'); label.textContent = title;
    const close = document.createElement('button');
    close.type = 'button'; close.className = 'ws-dock__view-close'; close.textContent = '✕';
    close.setAttribute('aria-label', 'بستن ' + title);
    close.addEventListener('click', () => showPane('terminal'));
    dockView.append(label, close);
  }
  /* Bottom panel. `plots` is not a panel of its own: it is the second tab of
     Output, so it both selects Output and that subtab. Selecting a pane and
     opening the dock are two different intentions — a reader may want the
     terminal back on the next visit without the dock covering the editor on
     entry — so the selection is its own function and showPane is the explicit
     request that also opens the panel. */
  function selectPane(name) {
    const wanted = name === 'plots' ? 'output' : name;
    if (sidePanes.has(wanted)) { showSide(wanted); return ''; }
    const previous = (tabs.find(tab => tab.getAttribute('aria-selected') === 'true') || {}).dataset?.wsBt;
    tabs.forEach(tab => { const on = tab.dataset.wsBt === wanted; tab.setAttribute('aria-selected', String(on)); tab.tabIndex = on ? 0 : -1; });
    // Only the dock's own panes belong to this choice: the sidebar holds a pane
    // of its own (resource usage), and hiding it here would leave the sidebar
    // blank the next time it is opened.
    const dock = root.querySelector('[data-ws-bottom]');
    (dock || root).querySelectorAll('[data-ws-pane]').forEach(pane => { pane.hidden = pane.dataset.wsPane !== wanted; });
    refreshActivity();
    if (name === 'plots') showSubPane('plots');
    if (name === 'plots' || name === 'output') showSubPane(name === 'plots' ? 'plots' : 'result');
    if (wanted === 'resources') loadResources();
    if (wanted === 'versions') {
      if (historyView === 'commits') { if (commitsRefresh) commitsRefresh(); }
      else if (versionsRefresh) versionsRefresh();
    }
    if (wanted === 'problems') renderProblems();
    updateDockView(wanted);
    // Maximized is a deliberate, temporary state: choosing a different view
    // returns the dock to its normal share, so the editor stays visible above
    // the pane the reader just asked for.
    if (workbench.dataset.dockSize === 'maximized' && previous !== wanted) setDockSize('normal');
    try { localStorage.setItem('wsBottomTab', wanted); } catch (_) {}
    return wanted;
  }
  function showPane(name) {
    if (!selectPane(name)) return;
    // A gallery is built when its tab is opened, not for every file change: the
    // badges already say how many files there are without decoding a picture.
    if (name === 'charts') renderGallery(name);
    openBottom();
    refreshActivity();
    if (window.innerWidth <= 900) setMobileView('bottom');
  }
  function showSubPane(name) {
    subTabs.forEach(tab => { const on = tab.dataset.wsSub === name; tab.setAttribute('aria-selected', String(on)); tab.tabIndex = on ? 0 : -1; });
    root.querySelectorAll('[data-ws-subpane]').forEach(pane => { pane.hidden = pane.dataset.wsSubpane !== name; });
  }
  subTabs.forEach(function (tab, index) {
    tab.addEventListener('click', () => showSubPane(tab.dataset.wsSub));
    tab.addEventListener('keydown', event => {
      if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
      event.preventDefault();
      const next = event.key === 'Home' ? 0 : event.key === 'End' ? subTabs.length - 1 : (index + (event.key === 'ArrowLeft' ? 1 : -1) + subTabs.length) % subTabs.length;
      showSubPane(subTabs[next].dataset.wsSub); subTabs[next].focus();
    });
  });
  // Every control that names a dock pane is a tab, including the activity rail
  // entries for Terminal, Problems, History and Datasets; one handler drives all
  // of them, so a new entry only has to carry data-ws-bt.
  tabs.forEach(function (tab, index) {
    tab.addEventListener('click', () => showPane(tab.dataset.wsBt));
    tab.addEventListener('keydown', event => {
      if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
      event.preventDefault();
      const next = event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1 : (index + (event.key === 'ArrowLeft' ? 1 : -1) + tabs.length) % tabs.length;
      showPane(tabs[next].dataset.wsBt); tabs[next].focus();
    });
  });
  // Explorer and Search live in the sidebar and carry no dock tab of their own.
  activity.filter(item => !item.dataset.wsBt).forEach(item => {
    item.addEventListener('click', () => {
      if (workbench.dataset.sidebar === 'open' && item.getAttribute('aria-pressed') === 'true') { setSidebar(false); return; }
      showSide(item.dataset.wsView);
    });
  });
  /* The dock's open state is the reader's, not the page's: the editor is what
     the workspace is for, so a first visit starts with the dock closed and only
     an explicit choice — a tab, a rail entry, the keyboard map, or a remembered
     open — puts it on screen. `persist` is false during the initial restore, so
     an untouched default is never written back as if the reader had chosen it. */
  function openBottom(persist = true) {
    workbench.dataset.bottom = 'open';
    // A minimized dock that was closed reopens at its normal height; the strip
    // alone would read as a panel that failed to open.
    if (workbench.dataset.dockSize === 'minimized') setDockSize('normal');
    refreshActivity();
    root.querySelector('[data-ws-action="bottom"]')?.setAttribute('aria-expanded', 'true');
    if (persist) store('wsBottomOpen', '1');
  }
  function closeBottom(persist = true) {
    workbench.dataset.bottom = 'closed';
    refreshActivity();
    root.querySelector('[data-ws-action="bottom"]')?.setAttribute('aria-expanded', 'false');
    if (persist) store('wsBottomOpen', '0');
  }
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
      // A picture the project already held is not a chart the run produced:
      // only the root (where older projects save chart.png) and the chart
      // folder are shown here. Input and output pictures live in their own
      // gallery instead.
      if (file.kind !== 'file' || !/\.png$/i.test(name) || name.startsWith('inputs/') || name.startsWith('outputs/images/')) continue;
      const url = pngUrl(file.data); if (!url) continue;
      artifactUrls.push(url);
      const card = document.createElement('figure');
      const image = document.createElement('img'); image.src = url; image.alt = 'نمودار یا تصویر خروجی: ' + name; image.loading = 'lazy';
      // The image itself opens the preview: the link is the whole picture, not
      // a caption word, and the same blob is what the download saves.
      const open = document.createElement('button');
      open.type = 'button'; open.className = 'ws-plot-card-button';
      open.setAttribute('aria-label', 'بزرگ‌نمایی نمودار ' + name);
      open.append(image);
      open.addEventListener('click', () => openPlot(url, name));
      const caption = document.createElement('figcaption');
      const title = document.createElement('span'); title.textContent = name; title.dir = 'ltr';
      const zoom = document.createElement('button'); zoom.type = 'button'; zoom.className = 'ws-text-link ws-plot-zoom'; zoom.textContent = 'بزرگ‌نمایی'; zoom.addEventListener('click', () => openPlot(url, name));
      const download = document.createElement('a'); download.href = url; download.download = name.split('/').pop(); download.textContent = 'دانلود PNG';
      caption.append(title, zoom, download); card.append(open, caption); gallery.append(card);
    }
    root.querySelector('[data-ws-plot-count]').textContent = artifactUrls.length.toLocaleString('fa-IR');
    if (!artifactUrls.length) { const empty = document.createElement('p'); empty.className = 'ws-plots-empty'; empty.textContent = 'نموداری در خروجی این اجرا وجود ندارد. نمودار را باز نگه دار یا با plt.savefig("chart.png") ذخیره کن.'; gallery.append(empty); }
    return artifactUrls.length;
  }

  /* ---- Charts and Images galleries ---------------------------------------
     The project's own files are the catalogue. A chart is a file under
     outputs/charts/; a picture is a file under inputs/images/ or
     outputs/images/. The folder is the contract, not the extension, so a
     screenshot dropped into a data folder is not presented as a chart. Every
     action is real: preview and download read the project file, delete is the
     same server operation the explorer uses, and refresh asks the server. */
  // One gallery, for the charts a run produced. Pictures are not a subject of
  // this workspace any more, so there is no second image library beside it.
  const GALLERIES = {
    charts: {dirs: ['outputs/charts/'], formats: ['png', 'svg', 'pdf']},
  };
  const galleryUrls = {charts: []};
  function galleryFormat(name) {
    const ext = String(name).split('.').pop().toLowerCase();
    return ext === 'jpeg' ? 'jpg' : ext;
  }
  function galleryEntries(kind) {
    const spec = GALLERIES[kind];
    return Object.entries(files)
      .filter(([path, item]) => item.kind === 'file' && spec.dirs.some(dir => path.startsWith(dir)) && spec.formats.includes(galleryFormat(path)))
      .map(([path, item]) => ({path, item, format: galleryFormat(path)}))
      .sort((a, b) => a.path.localeCompare(b.path));
  }
  function galleryBytes(data) {
    try { return Uint8Array.from(atob(data), c => c.charCodeAt(0)); } catch (_) { return null; }
  }
  // Dimensions come from the file's own header, so the gallery reports what the
  // picture really is instead of guessing from its name.
  function gallerySize(bytes, format) {
    if (!bytes) return null;
    const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
    if (format === 'png' && bytes.length >= 24 && bytes[0] === 137 && bytes[1] === 80)
      return {width: view.getUint32(16), height: view.getUint32(20)};
    if (format === 'bmp' && bytes.length >= 26 && bytes[0] === 66 && bytes[1] === 77)
      return {width: Math.abs(view.getInt32(18, true)), height: Math.abs(view.getInt32(22, true))};
    if (format === 'jpg' && bytes.length > 4 && bytes[0] === 0xff && bytes[1] === 0xd8) {
      let at = 2;
      while (at + 9 < bytes.length) {
        if (bytes[at] !== 0xff) { at += 1; continue; }
        const marker = bytes[at + 1];
        const length = view.getUint16(at + 2);
        if (marker >= 0xc0 && marker <= 0xcf && ![0xc4, 0xc8, 0xcc].includes(marker))
          return {width: view.getUint16(at + 7), height: view.getUint16(at + 5)};
        at += 2 + length;
      }
    }
    if (format === 'webp' && bytes.length >= 30 && String.fromCharCode(...bytes.slice(12, 16)) === 'VP8X')
      return {width: 1 + (bytes[24] | bytes[25] << 8 | bytes[26] << 16), height: 1 + (bytes[27] | bytes[28] << 8 | bytes[29] << 16)};
    return null;
  }
  function galleryMime(format) {
    return {png: 'image/png', jpg: 'image/jpeg', webp: 'image/webp', bmp: 'image/bmp', svg: 'image/svg+xml', pdf: 'application/pdf'}[format] || '';
  }
  function galleryCount(kind) {
    return galleryEntries(kind).length;
  }
  function galleryBadges() {
    const charts = root.querySelector('[data-ws-chart-count]');
    if (charts) charts.textContent = galleryCount('charts').toLocaleString('fa-IR');
  }
  function renderGallery(kind) {
    const grid = root.querySelector('[data-ws-gallery-grid="' + kind + '"]');
    if (!grid) return 0;
    galleryUrls[kind].forEach(url => URL.revokeObjectURL(url));
    galleryUrls[kind] = [];
    grid.replaceChildren();
    const entries = galleryEntries(kind);
    const empty = root.querySelector('[data-ws-gallery-empty="' + kind + '"]');
    if (empty) empty.hidden = entries.length > 0;
    for (const entry of entries) {
      const bytes = galleryBytes(entry.item.data);
      const mime = galleryMime(entry.format);
      const url = bytes && mime ? URL.createObjectURL(new Blob([bytes], {type: mime})) : null;
      if (url) galleryUrls[kind].push(url);
      const card = document.createElement('figure');
      card.className = 'ws-gallery-card';
      card.dataset.path = entry.path;
      if (url && entry.format !== 'pdf') {
        // The picture itself opens the full-size preview; SVG is shown through
        // an <img>, which never runs a script inside the file.
        const image = document.createElement('img');
        image.src = url; image.alt = entry.path; image.loading = 'lazy';
        const open = document.createElement('button');
        open.type = 'button'; open.className = 'ws-plot-card-button';
        open.setAttribute('aria-label', 'بزرگ‌نمایی ' + entry.path);
        open.append(image);
        open.addEventListener('click', () => openPlot(url, entry.path));
        card.append(open);
      } else {
        const file = document.createElement('div');
        file.className = 'ws-gallery-card__file';
        file.textContent = entry.format.toUpperCase();
        card.append(file);
      }
      const caption = document.createElement('figcaption');
      const name = document.createElement('span');
      name.className = 'ws-gallery-card__name';
      name.textContent = entry.path.split('/').pop(); name.title = entry.path; name.dir = 'ltr';
      const facts = document.createElement('span');
      facts.className = 'ws-gallery-card__facts';
      const size = gallerySize(bytes, entry.format);
      const kilobytes = Math.max(1, Math.round((entry.item.data.length * 3) / 4 / 1024));
      facts.textContent = [entry.format.toUpperCase(), size ? size.width + '×' + size.height : '', kilobytes.toLocaleString('fa-IR') + ' KB'].filter(Boolean).join(' · ');
      const actions = document.createElement('span');
      actions.className = 'ws-gallery-card__actions';
      const download = document.createElement('a');
      download.href = '/workspace/download?id=' + project + '&file=' + encodeURIComponent(entry.path);
      download.download = entry.path.split('/').pop(); download.textContent = 'دانلود';
      actions.append(download);
      // An input picture is the learner's source and is never deleted from
      // here; only what the project produced can be removed.
      if (entry.path.startsWith('outputs/')) {
        const remove = document.createElement('button');
        remove.type = 'button'; remove.className = 'ws-text-link ws-gallery-card__remove'; remove.textContent = 'حذف';
        remove.dataset.wsGalleryRemove = '';
        remove.setAttribute('aria-label', 'حذف ' + entry.path);
        remove.addEventListener('click', () => removeGalleryFile(kind, entry.path));
        actions.append(remove);
      }
      caption.append(name, facts, actions);
      card.append(caption);
      grid.append(card);
    }
    galleryBadges();
    return entries.length;
  }
  async function removeGalleryFile(kind, path) {
    const accepted = await askConfirm({title: 'حذف خروجی', body: 'فایل «' + path + '» از پروژه حذف می‌شود. نسخهٔ قبلی در تاریخچه باقی می‌ماند.', confirm: 'حذف'});
    if (!accepted) return;
    try { await fsOp('delete', {path, recursive: '0'}); }
    catch (error) { message('حذف انجام نشد: ' + error.message, 'error'); return; }
    renderGallery(kind);
  }
  async function refreshGallery(kind) {
    const status = root.querySelector('[data-ws-gallery-status="' + kind + '"]');
    if (status) status.textContent = 'در حال خواندن پروژه از سرور…';
    try {
      const state = await request('/workspace/data?id=' + project);
      // An unsaved edit belongs to this tab; it is not overwritten just to
      // refresh a list. The gallery still re-reads what this tab holds.
      if (!dirty) {
        files = {...state.files};
        revision = state.revision;
        datasetPaths = new Set(state.dataset_paths || []);
      }
      const count = renderGallery(kind);
      if (status) status.textContent = dirty
        ? 'تغییرات ذخیره‌نشده در این فهرست دیده نمی‌شود؛ ابتدا ذخیره کن.'
        : count.toLocaleString('fa-IR') + ' فایل از سرور خوانده شد.';
    } catch (error) {
      if (status) status.textContent = error.message;
    }
  }
  root.querySelectorAll('[data-ws-gallery-refresh]').forEach(button => button.addEventListener('click', () => refreshGallery(button.dataset.wsGalleryRefresh)));
  let versionsRefresh = null;
  // Set by the version panel: a commit invalidates the list it already loaded.
  let versionsInvalidate = null;
  // Set by the commit history: the same commit invalidates its own list.
  let commitsRefresh = null, commitsInvalidate = null, commitsReload = null;
  // Set by the commit dialog: the toolbar's commit button opens it.
  let openCommitDialog = null;
  let multiFileState = null, runBudget = null, planInfo = null, capabilities = null, planStatus = null;
  let usageSnapshot = null, usageAt = 0, versionPolicy = null, terminalPolicy = null, projectCounts = null;
  // What the settings panel reports about the runtime: the probe's own answer
  // and the last kernel state the notebook module announced.
  let runtimeInfo = null, lastKernelState = '';
  let challengeInfo = null;
  // The file the server says this project is graded on. The assessment button
  // always uses it, never the file open in the pane: a notebook challenge is
  // graded on the notebook even while another tab is in front.
  let projectEntry = '';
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
  // The selection lives in this array, not in the file control: a FileList
  // cannot be edited, and taking one file back out of a multi-file pick must
  // leave the rest in place. The inputs are only the way a file gets in.
  let uploadFiles = [], uploadZip = null;
  const uploadLimits = () => {
    const panel = root.querySelector('[data-ws-upload-panel]');
    return {file: Number(panel?.dataset.wsLimitFile || 0), project: Number(panel?.dataset.wsLimitProject || 0)};
  };
  const fileKey = file => file.name + ':' + file.size + ':' + file.lastModified;
  function uploadRow(file, onRemove) {
    const item = document.createElement('li'); item.className = 'ws-upload-item';
    const remove = document.createElement('button');
    remove.type = 'button'; remove.className = 'ws-upload-item__remove';
    remove.textContent = '✕';
    remove.title = 'حذف از فهرست انتخاب‌شده';
    remove.setAttribute('aria-label', 'حذف ' + file.name + ' از فهرست انتخاب‌شده');
    remove.addEventListener('click', onRemove);
    const name = document.createElement('span'); name.className = 'ws-upload-item__name'; name.textContent = file.name; name.dir = 'ltr'; name.title = file.name;
    item.append(remove, name);
    return item;
  }
  function refreshUploads() {
    const list = root.querySelector('[data-ws-upload-list]'); list.replaceChildren();
    const empty = root.querySelector('[data-ws-upload-empty]');
    if (empty) empty.hidden = Boolean(uploadFiles.length || uploadZip);
    uploadFiles.forEach((file, index) => {
      list.append(uploadRow(file, () => { uploadFiles.splice(index, 1); refreshUploads(); }));
    });
    if (uploadZip) list.append(uploadRow(uploadZip, () => {
      uploadZip = null;
      const zipInput = root.querySelector('[data-ws-zip]'); if (zipInput) zipInput.value = '';
      refreshUploads();
    }));
    const limits = uploadLimits();
    let error = '';
    if (uploadFiles.some(file => !pathValid(file.name) || !/\.(py|csv|json|txt|md|png|joblib|pkl|npy|npz)$/i.test(file.name))) error = 'نام یا قالب یکی از فایل‌ها مجاز نیست.';
    else if (limits.file && uploadFiles.some(file => file.size > limits.file)) error = 'حجم یکی از فایل‌ها از سقف این پلن بیشتر است.';
    else if (uploadZip && !/\.zip$/i.test(uploadZip.name)) error = 'مجموعه باید با پسوند ZIP باشد.';
    else if (limits.project && uploadFiles.reduce((total, file) => total + file.size, 0) + (uploadZip ? uploadZip.size : 0) > limits.project) error = 'مجموع فایل‌ها از سقف حجم پروژه در این پلن بیشتر است.';
    else if (uploadFiles.length > 100) error = 'در هر بار حداکثر ۱۰۰ فایل انتخاب می‌شود.';
    uploadsValid = Boolean(uploadFiles.length || uploadZip) && !error;
    const note = root.querySelector('[data-ws-upload-note]');
    note.textContent = error || (uploadsValid ? 'آمادهٔ بارگذاری؛ بررسی نهایی حجم و محتوا روی سرور انجام می‌شود.' : 'فایلی انتخاب نشده است؛ با دکمهٔ «افزودن فایل به پروژه» شروع کن.');
    note.dataset.error = String(Boolean(error));
    refreshButtons();
  }
  root.querySelector('[data-ws-upload]')?.addEventListener('change', event => {
    [...event.currentTarget.files].forEach(file => {
      if (!uploadFiles.some(other => fileKey(other) === fileKey(file))) uploadFiles.push(file);
    });
    // Clearing the control is what lets the same file be picked again after it
    // was removed from the list: an unchanged value fires no change event.
    event.currentTarget.value = '';
    refreshUploads();
  });
  root.querySelector('[data-ws-zip]')?.addEventListener('change', event => {
    uploadZip = event.currentTarget.files[0] || null;
    event.currentTarget.value = '';
    refreshUploads();
  });
  root.querySelector('[data-ws-upload-open]')?.addEventListener('click', () => root.querySelector('[data-ws-upload]')?.click());
  root.querySelector('[data-ws-zip-open]')?.addEventListener('click', () => root.querySelector('[data-ws-zip]')?.click());
  const binary = name => /\.(png|joblib|pkl|npy|npz)$/i.test(name);
  // A notebook is a file like any other for the explorer and the tabs, but it
  // is edited by notebook.js: the cell document, not the JSON it is stored in.
  const notebookFile = name => /\.ipynb$/i.test(name || '');
  // The code frame only ever holds text. A picture or a notebook has its own
  // surface, so neither may be picked as "the file to open" by default.
  const editableFile = name => Boolean(name && files[name]?.kind === 'file' && !binary(name) && !notebookFile(name));
  const firstEditableFile = () => openFiles.find(editableFile) || Object.keys(files).find(editableFile) || '';
  // A notebook project opens on its notebook, so the fallbacks that used to
  // insist on a text file accept one too — a picture still never does.
  const openableFile = name => Boolean(name && files[name]?.kind === 'file' && !binary(name));
  const firstOpenableFile = () => openFiles.find(openableFile) || Object.keys(files).find(openableFile) || '';
  const pathValid = path => typeof path === 'string' && path.length <= 160 && /^[A-Za-z0-9_][A-Za-z0-9_. /-]*$/.test(path) && path.split('/').every(p => p && !p.startsWith('.') && p.trim() === p);
  // Run acts on the file in the pane the reader is working in. The path is the
  // identity: a name typed into a field, the last tab opened, or a fixed
  // "main.py" is never a substitute for the file on screen.
  const panePath = () => (activePane === 'split' && splitPath ? splitPath : selected);
  function runTarget() {
    const path = panePath();
    return path && files[path]?.kind === 'file' && /\.py$/i.test(path) ? path : '';
  }
  // The assessment's file is the project's declared entry — main.py for a
  // Python project, the work notebook for a machine-learning or data-analysis
  // one. The server refuses any other name, so a challenge is never graded
  // against a file the learner did not work in.
  function assessTarget() {
    return projectEntry && files[projectEntry]?.kind === 'file' ? projectEntry : 'main.py';
  }
  function renderRunTarget() {
    if (!runFile) return;
    const path = runTarget();
    runFile.textContent = path || '—';
    runFile.dataset.state = path ? 'ready' : 'idle';
    const box = runFile.closest('.ws-run-target');
    if (box) box.title = path ? 'فایل فعالی که با «اجرا» اجرا می‌شود: ' + path : 'برای اجرا، یک فایل پایتون با پسوند .py را در ویرایشگر باز کن.';
  }
  // Which pane the reader is working in decides what Run executes and which
  // tab carries the entry mark, so the pane that owns the caret is also marked
  // visibly — otherwise both panes would look equally active.
  function paintPaneFocus() {
    editorScrollNode?.classList.toggle('ws-pane--active', activePane === 'main');
    splitNode?.classList.toggle('ws-pane--active', activePane === 'split');
  }
  function setActivePane(pane) {
    const next = pane === 'split' ? 'split' : 'main';
    if (activePane === next) { paintPaneFocus(); return; }
    activePane = next;
    paintPaneFocus();
    renderTabs();
    renderRunTarget();
  }
  const encode = text => { const bytes = new TextEncoder().encode(text); let raw = ''; for (const byte of bytes) raw += String.fromCharCode(byte); return btoa(raw); };
  const decode = data => new TextDecoder('utf-8', {fatal: true}).decode(Uint8Array.from(atob(data), c => c.charCodeAt(0)));
  const active = () => runId !== null;
  function refreshButtons() {
    const locked = busy || downloading !== null;
    code.readOnly = datasetPaths.has(selected) || locked;
    actionNodes.forEach(button => {
      // A control outside the account's plan carries the server's own lock mark
      // and is never re-enabled here, so the page cannot grant a capability.
      if (button.dataset.locked) { button.disabled = true; return; }
      // The panel toggles and the file creators are always available: refusing
      // them until the project loads would make the page feel broken.
      if (!['explorer', 'sidebar', 'bottom', 'find', 'versions', 'project-settings', 'collapse-tree', 'clear-output', 'copy-output'].includes(button.dataset.wsAction)) button.disabled = !ready || locked;
    });
    const budgetSpent = runBudget !== null && runBudget.limit > 0 && runBudget.remaining === 0;
    // A notebook runs its cells through its own kernel; the Python runner
    // executes one entry file and would only be confused by an .ipynb. Any
    // other file may be opened, so Run stays pressable and the refusal that
    // names what is wrong comes from startRun, not from a dead button.
    buttons.run.disabled = !ready || locked || !runner || budgetSpent || (notebookActive() && notebookFile(selected));
    renderRunTarget();
    setActionLabel(buttons.run, active() ? 'بررسی وضعیت اجرا' : requestKey ? 'تلاش مجدد' : budgetSpent ? 'سهمیهٔ اجرا تکمیل شد' : 'اجرا');
    buttons.cancel.disabled = !ready || locked || !active();
    if (termEl('stop')) termEl('stop').disabled = !ready || !active() || !termOwned || termPhase === 'stopping';
    // The toolbar and the notebook each carry an assessment control; both have
    // to follow the same readiness, not just the last one found.
    assessNodes.forEach(button => { button.disabled = !ready || locked || !runner || active() || requestKey !== null; });
    buttons.apply.disabled = !ready || locked || active() || dirty || !result || !['succeeded', 'program_error'].includes(result.state) || result.revision !== revision;
    // Rename and delete live in the explorer's context menu now; the toolbar
    // keeps them for the tree's own keyboard users only when they exist.
    for (const action of ['remove-file', 'rename']) if (buttons[action]) buttons[action].disabled = !ready || locked || !selected || datasetPaths.has(selected);
    commandInput.disabled = commandSubmit.disabled = !ready || locked || !runner || active() || requestKey !== null || !(termSession && termSession.state === 'open') || !['connected', 'stopped'].includes(termPhase);
    buttons.upload.disabled = !ready || locked || !uploadsValid;
    setActionLabel(buttons.upload, busy ? 'در حال پردازش…' : 'بارگذاری فایل‌های انتخابی');
    // A notebook's file is saved even though its textarea is empty: the cell
    // document is what gets written.
    buttons.save.disabled = !ready || locked || !selected || binary(selected) || datasetPaths.has(selected) || (code.disabled && !(notebookActive() && notebookFile(selected)));
    // A plan without version history has no commits either; the same policy
    // the version panel reads decides it, and the server refuses regardless.
    if (buttons.commit) buttons.commit.disabled = !ready || locked || Boolean(versionPolicy && versionPolicy.enabled === false && versionPolicy.plan !== 'pro');
    // A save that failed for a conflict or a transport error keeps priority over
    // the plain unsaved label until the next successful save or load.
    const syncNode = root.querySelector('[data-ws-sync]');
    if (syncNode && dirty && !['conflict', 'offline'].includes(syncNode.dataset.state)) setSync('dirty', '');
    refreshFind();
    capabilityButtons();
  }
  // Buttons keep an icon span first, so the label is a separate text node.
  function setActionLabel(button, label) {
    if (!button) return;
    const text = button.querySelector('.ws-action-label');
    if (text) text.textContent = label; else button.textContent = label;
    // The label is not painted beside the icon, so the same words have to reach
    // the reader through the tooltip and the accessible name.
    if (button.dataset.tip) { button.dataset.tip = label; button.setAttribute('aria-label', label); }
  }
  function cursorLabel() {
    const node = root.querySelector('[data-ws-cursor]');
    if (!node) return;
    if (!selected || code.disabled) { node.textContent = ''; return; }
    const before = code.value.slice(0, code.selectionStart);
    const row = before.split('\n').length;
    const col = before.length - before.lastIndexOf('\n');
    node.textContent = 'Ln ' + fa(row) + ', Col ' + fa(col) + (code.selectionEnd > code.selectionStart ? ' (' + fa(code.selectionEnd - code.selectionStart) + ' انتخاب)' : '');
  }
  function updateLines() {
    const count = code.value.split('\n').length;
    lines.textContent = Array.from({length: count}, (_, i) => i + 1).join('\n');
    root.querySelector('[data-ws-editor-status]').textContent = (selected ? selected.split('.').pop().toUpperCase() : 'Python') + (binary(selected) ? ' · فایل باینری' : ' · UTF-8 · ' + count.toLocaleString('fa-IR') + ' خط') + (datasetPaths.has(selected) ? ' · فقط‌خواندنی' : dirtySet.has(selected) ? ' · ذخیره‌نشده' : '');
    paintCode();
    cursorLabel();
  }
  /* Highlighting is a plain tokenizer over the visible text: comments, strings,
     numbers, keywords and decorators. It runs on the code as typed and never
     changes it — the textarea underneath stays the single source of truth. */
  const KEYWORDS = new Set('False None True and as assert async await break class continue def del elif else except finally for from global if import in is lambda nonlocal not or pass raise return try while with yield match case'.split(' '));
  const BUILTINS = new Set('print len range str int float bool list dict set tuple sum min max abs round sorted enumerate zip map filter open input type isinstance super object repr format any all'.split(' '));
  const escapeHtml = text => text.replace(/[&<>]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;'}[c]));
  function tokenize(text, paint) {
    let out = '', i = 0, depth = 0;
    const marks = paint && paint.marks ? paint.marks : null;
    const push = (cls, value) => { out += cls ? '<span class="' + cls + '">' + escapeHtml(value) + '</span>' : escapeHtml(value); };
    while (i < text.length) {
      const rest = text.slice(i);
      const decorator = /^@[A-Za-z_][\w.]*/.exec(rest);
      if (decorator) { push('tok-decorator', decorator[0]); i += decorator[0].length; continue; }
      const comment = /^#[^\n]*/.exec(rest);
      if (comment) { push('tok-comment', comment[0]); i += comment[0].length; continue; }
      const string = /^(?:[rRbBuUfF]{0,2})("""[\s\S]*?"""|'''[\s\S]*?'''|"(?:[^"\\\n]|\\.)*"|'(?:[^'\\\n]|\\.)*')/.exec(rest);
      if (string) { push('tok-string', string[0]); i += string[0].length; continue; }
      const word = /^[A-Za-z_]\w*/.exec(rest);
      if (word) {
        const value = word[0];
        push(KEYWORDS.has(value) ? 'tok-keyword' : BUILTINS.has(value) ? 'tok-builtin' : '', value);
        i += value.length; continue;
      }
      const number = /^(?:0[xXbBoO][0-9a-fA-F_]+|\d[\d_]*(?:\.\d[\d_]*)?(?:[eE][+-]?\d+)?)/.exec(rest);
      if (number) { push('tok-number', number[0]); i += number[0].length; continue; }
      // A marked offset is a bracket the caret sits on or its partner; the mark
      // is what paints it, so the position itself stays the textarea's.
      if (marks && marks.has(i)) { push(marks.get(i), text[i]); i++; continue; }
      if (paint && paint.colors) {
        const ch = text[i];
        if ('([{'.includes(ch)) { push('tok-br-' + ((depth % 4) + 1), ch); depth++; i++; continue; }
        if (')]}'.includes(ch)) { depth = Math.max(0, depth - 1); push('tok-br-' + ((depth % 4) + 1), ch); i++; continue; }
      }
      if (paint && paint.whitespace && text[i] === ' ') { push('tok-space', '·'); i++; continue; }
      push('', text[i]); i++;
    }
    return out;
  }
  /* The painted copy must have exactly the same line boxes as the textarea.
     The two layers disagree at the last line: a textarea draws the trailing
     newline of a file as a real empty line, while a <pre> drops the final
     break. The copy was therefore one row shorter than the text, the textarea
     scrolled itself by a row to reach the caret, and the caret was painted a
     line above the glyphs it belonged to — which is also why the rows under the
     last line could not be clicked. Ending the paint with a zero-width space
     gives both layers the same row count without adding a visible character. */
  const PAINT_TAIL = '\u200B';
  /* The textarea answers a click only inside its own box, so the code area is
     grown to the visible height of the scroller: the empty rows under a short
     file belong to the editor too, and a click there places the caret instead
     of missing it. */
  function fitCodeArea(area, scroller) {
    if (!area) return;
    const visible = scroller ? scroller.clientHeight : 0;
    area.style.minHeight = visible > 0 ? visible + 'px' : '';
  }
  function paintCode() {
    if (!highlight) return;
    highlight.innerHTML = tokenize(code.value, paintOptions()) + PAINT_TAIL;
    fitCodeArea(code.closest('.ws-code-area'), root.querySelector('[data-ws-code-wrap]'));
    editorPainted();
  }
  function stashBuffer() {
    // The buffer belongs to the file that is in the textarea, not to the one
    // that has just been selected: fsOp changes `selected` before the new file
    // is loaded, and stashing the old text under the new name is how a fresh
    // file used to inherit the previous file's content.
    if (!shown) return;
    if (notebookFile(shown)) return;
    if (files[shown]?.kind === 'file' && !code.disabled && !binary(shown)) {
      buffers.set(shown, code.value);
      if (datasetPaths.has(shown)) return;
      files[shown].data = encode(code.value);
    }
  }
  function commitEditor() { stashBuffer(); stashSplitPane(); }
  /* Open-file tabs. A tab exists for every file that was opened in this
     session; its dot says whether this tab holds unsaved changes. */
  function renderTabs() {
    if (!tabBar) return;
    tabBar.replaceChildren();
    if (!openFiles.length) {
      const empty = document.createElement('p'); empty.className = 'ws-tabbar__empty'; empty.textContent = 'فایلی باز نیست';
      tabBar.append(empty); return;
    }
    for (const name of openFiles) {
      const tab = document.createElement('button');
      tab.type = 'button'; tab.className = 'ws-filetab'; tab.dataset.wsFile = name;
      tab.setAttribute('role', 'tab'); tab.setAttribute('aria-selected', String(name === selected));
      const label = document.createElement('span'); label.textContent = name.split('/').pop(); label.title = name;
      tab.append(label);
      // The mark belongs to the file Run would actually execute, which is the
      // one in the active pane — not a name typed somewhere else.
      if (name === runTarget()) { const mark = document.createElement('span'); mark.className = 'ws-filetab__entry'; mark.textContent = '▷'; mark.title = 'فایل اجرایی'; tab.append(mark); }
      if (dirtySet.has(name)) { const dot = document.createElement('span'); dot.className = 'ws-filetab__dirty'; dot.title = 'تغییرات ذخیره‌نشده'; dot.setAttribute('aria-label', 'تغییرات ذخیره‌نشده'); tab.append(dot); }
      const close = document.createElement('button');
      close.type = 'button'; close.className = 'ws-filetab__close'; close.textContent = '✕';
      close.setAttribute('aria-label', 'بستن ' + name);
      close.addEventListener('click', event => { event.stopPropagation(); closeFile(name); });
      tab.append(close);
      tab.addEventListener('click', () => select(name));
      tab.addEventListener('auxclick', event => { if (event.button === 1) { event.preventDefault(); closeFile(name); } });
      tabBar.append(tab);
    }
  }
  async function closeFile(name) {
    if (dirtySet.has(name) && !(await askConfirm({title: 'بستن تب', body: 'تغییرات ذخیره‌نشدهٔ «' + name + '» کنار گذاشته می‌شود. پیش از بستن می‌توانی ذخیره کنی.', confirm: 'بستن بدون ذخیره'}))) return;
    const index = openFiles.indexOf(name);
    if (index >= 0) openFiles.splice(index, 1);
    if (index >= 0) noteClosedTab(name);
    splitForget(name);
    dirtySet.delete(name); buffers.delete(name);
    if (selected === name) {
      const next = openFiles[Math.min(index, openFiles.length - 1)] || '';
      selected = '';
      // The discarded file must not own the textarea any more, or the switch
      // below would stash its text back under the name just closed.
      shown = '';
      if (next) select(next); else loadFile('', true);
    }
    syncDirty(); renderTabs(); refreshButtons();
  }
  function openTab(name) {
    if (name && !openFiles.includes(name)) openFiles.push(name);
  }
  // Unsaved changes are a property of the whole project, not of one file.
  function syncDirty() {
    dirty = dirtySet.size > 0;
    if (!dirty && root.querySelector('[data-ws-sync]')?.dataset.state === 'dirty') setSync('saved', '');
    renderTabs();
  }
  function markDirty() {
    if (!selected) return;
    dirtySet.add(selected);
    syncDirty();
  }
  /* ---- Notebook surface -------------------------------------------------
     One document at a time is shown, and it is the file the tabs selected.
     workspace.js owns the tabs and the toolbar; notebook.js owns the cells, the
     kernel and the .ipynb write. They talk through the notebook element only:
     `ws:notebook` carries an instruction down, `ws:notebook-state` reports
     back whether the file on disk is behind the cells on screen. */
  const notebookRoot = () => root.querySelector('[data-ws-notebook]');
  const notebookActive = () => { const box = notebookRoot(); return Boolean(box && !box.hidden); };
  function notebookTell(detail) {
    const box = notebookRoot();
    if (!box) return false;
    box.dispatchEvent(new CustomEvent('ws:notebook', {detail}));
    return true;
  }
  function setNotebookSurface(on, path) {
    const box = notebookRoot();
    if (!box) return;
    const main = box.closest('.ws-main');
    if (on) {
      if (main) main.dataset.wsMode = 'notebook';
      box.hidden = false;
      notebookTell({type: 'open', path});
    } else {
      if (!box.hidden) notebookTell({type: 'close', path: box.dataset.wsNbPath || ''});
      box.hidden = true;
      if (main) delete main.dataset.wsMode;
    }
    // The split pane is available in both surfaces; what it may hold changes
    // with the surface, so its list and the layout that draws it follow here.
    if (splitNode && !splitNode.hidden) { refreshSplitOptions(); syncSplitSurface(); }
  }
  /* The .ipynb is written through the notebook's own save, because the cells
     are the source of truth and only notebook.js has them. On success the
     project revision and the file's bytes in this tab move together, so a
     later project save writes the same notebook the server already holds. */
  async function saveNotebook() {
    const path = selected;
    const ask = {type: 'save', path};
    ask.done = new Promise((resolve, reject) => { ask.resolve = resolve; ask.reject = reject; });
    if (!notebookTell(ask)) throw new Error('نوتبوک باز نیست.');
    setSync('dirty', 'در حال نوشتن فایل نوتبوک');
    try {
      const answer = await ask.done;
      if (files[path]) files[path].data = answer.data;
      revision = answer.revision;
      dirtySet.delete(path);
      syncDirty();
      setSync('saved', '');
      message('نوتبوک «' + path + '» ذخیره شد؛ نسخه ' + revision.toLocaleString('fa-IR') + '.', 'success');
      refreshButtons();
      return answer;
    } catch (error) {
      dirtySet.add(path);
      syncDirty();
      setSync('error', error.message);
      message('ذخیرهٔ نوتبوک انجام نشد: ' + error.message, 'error');
      refreshButtons();
      throw error;
    }
  }
  /* Loads a file's text into the editor without ever writing it back: a switch
     to another tab is not an edit. */
  function loadFile(name, allowDirectory) {
    selected = name || '';
    // From here until the text is in place, no file owns the textarea.
    shown = '';
    if (!selected) { code.value = ''; code.disabled = true; updateLines(); renderTabs(); refreshButtons(); return; }
    if (files[selected]?.kind === 'directory' && !allowDirectory) { collapsed.delete(selected); }
    const item = files[selected];
    const preview = root.querySelector('[data-ws-image-preview]');
    const scroller = root.querySelector('[data-ws-code-wrap]');
    const notebook = Boolean(item?.kind === 'file' && notebookFile(selected));
    code.readOnly = datasetPaths.has(selected) || downloading !== null;
    code.disabled = !item || item.kind === 'directory' || binary(selected) || notebook;
    code.value = '';
    if (item && item.kind === 'file' && !binary(selected) && !notebook) {
      if (buffers.has(selected)) code.value = buffers.get(selected);
      else {
        try { code.value = decode(item.data); }
        catch (_) { code.disabled = true; message('فایل UTF-8 نیست؛ بدون تبدیل دانلود کنید.'); }
      }
    }
    if (item && item.kind === 'file' && !binary(selected) && !notebook) code.disabled = false;
    download.hidden = !item || item.kind !== 'file';
    download.href = '/workspace/download?id=' + project + '&file=' + encodeURIComponent(selected);
    if (previewUrl) URL.revokeObjectURL(previewUrl); previewUrl = null;
    if (preview) preview.hidden = true;
    if (scroller) scroller.hidden = false;
    // Selecting an .ipynb shows the cell surface in place of the code frame;
    // any other file puts the code frame back. The path is the whole contract
    // with notebook.js — it reads the document for that file from the server.
    setNotebookSurface(notebook, selected);
    // Only a file whose text is actually in the textarea owns the buffer.
    shown = item?.kind === 'file' && !binary(selected) && !notebook ? selected : '';
    if (item?.kind === 'file' && /\.png$/i.test(selected)) {
      previewUrl = pngUrl(item.data);
      if (previewUrl && preview) { root.querySelector('[data-ws-image]').src = previewUrl; preview.hidden = false; scroller.hidden = true; }
      else message('این فایل محتوای PNG معتبر ندارد؛ نسخهٔ اصلی را دانلود کنید.');
    }
    updateLines();
    renderTabs();
    refreshButtons();
  }
  function select(name) {
    stashBuffer();
    if (files[name]?.kind === 'directory') { collapsed.delete(name); loadFile('', true); selected = name; renderTree(); return; }
    if (name && files[name]?.kind === 'file' && !binary(name)) openTab(name);
    if (name && binary(name)) openTab(name);
    loadFile(name);
    renderTree();
  }
  function treeKind(name) {
    const ext = String(name).split('.').pop().toLowerCase();
    if (['py','ipynb','csv','json','md','png','txt','pkl','joblib','npy','npz'].includes(ext)) return ext;
    return String(name).includes('.') ? 'file' : 'text';
  }
  // One stroke set for the tree: the same 24px grid and weight as the rail, so
  // a folder and a file read as siblings rather than as a pictogram beside a
  // word. The type decides the glyph, and the folder glyph follows its state.
  const TREE_GLYPHS = {
    folder: '<path d="M3 7.5A2.5 2.5 0 0 1 5.5 5h3.2l2 2.2h7.8A2.5 2.5 0 0 1 21 9.7v7.8A2.5 2.5 0 0 1 18.5 20h-13A2.5 2.5 0 0 1 3 17.5z"/>',
    folderOpen: '<path d="M3 17.5V7.5A2.5 2.5 0 0 1 5.5 5h3.2l2 2.2h7.8A2.5 2.5 0 0 1 21 9.7v1.1"/><path d="M3 17.5 5.3 11a1.6 1.6 0 0 1 1.5-1h14a1 1 0 0 1 .96 1.3L19 17.6A2.5 2.5 0 0 1 16.6 20H5.5A2.5 2.5 0 0 1 3 17.5Z"/>',
    code: '<path d="m9 7-5 5 5 5"/><path d="m15 7 5 5-5 5"/>',
    notebook: '<rect x="4" y="4" width="16" height="16" rx="2.5"/><path d="M9 4v16"/><path d="M12.5 9h4M12.5 13h4"/>',
    table: '<rect x="3.5" y="5" width="17" height="14" rx="2"/><path d="M3.5 10h17M3.5 14.5h17M9.5 10v9"/>',
    image: '<rect x="3.5" y="4.5" width="17" height="15" rx="2.5"/><circle cx="8.6" cy="9.6" r="1.6"/><path d="m4.5 17 4.7-4.6 3.1 3 2.6-2.5 4.6 4.4"/>',
    doc: '<path d="M14 3.5H7A2 2 0 0 0 5 5.5v13A2 2 0 0 0 7 20.5h10a2 2 0 0 0 2-2V8.5z"/><path d="M14 3.5V8.5h5"/><path d="M8.5 12.5h7M8.5 16h4.5"/>'
  };
  const TREE_KIND_GLYPH = {py: 'code', ipynb: 'notebook', csv: 'table', json: 'table', npy: 'table', npz: 'table', png: 'image'};
  function treeIcon(name, isDir, open) {
    const kind = isDir ? 'folder' : treeKind(name);
    const glyph = TREE_GLYPHS[isDir ? (open ? 'folderOpen' : 'folder') : (TREE_KIND_GLYPH[kind] || 'doc')];
    return '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' + glyph + '</svg>';
  }
  function treeSortMode() { try { return localStorage.getItem('wsTreeSort') || 'name'; } catch (_) { return 'name'; } }
  function treeCompare(mode) {
    if (mode !== 'type') return (a, b) => a.localeCompare(b);
    // Type order groups a project by what its files are, with folders first and
    // the extension deciding the rest; ties fall back to the path.
    const ext = name => String(name).split('.').pop().toLowerCase();
    return (a, b) => {
      const da = files[a].kind === 'directory', db = files[b].kind === 'directory';
      if (da !== db) return da ? -1 : 1;
      if (!da && ext(a) !== ext(b)) return ext(a).localeCompare(ext(b));
      return a.localeCompare(b);
    };
  }
  function renderTree() {
    tree.replaceChildren();
    // The dock's two gallery badges count the same manifest the tree shows, so
    // they move with every create, rename, delete and save.
    galleryBadges();
    renameField = null;
    const sortMode = treeSortMode();
    const allNames = Object.keys(files).sort(treeCompare(sortMode));
    // A dataset import lands as `datasets/<id>/<file>` without folder rows of
    // its own, so the tree draws the folders that path implies; a file is
    // never hidden just because its parent is not a manifest entry.
    const implied = new Set();
    allNames.forEach(name => {
      const parts = name.split('/'); parts.pop(); let parent = '';
      parts.forEach(part => { parent = parent === '' ? part : parent + '/' + part; if (!files[parent]) implied.add(parent); });
    });
    const dirLike = name => files[name]?.kind === 'directory' || implied.has(name);
    const rows = [...new Set([...allNames, ...implied])].sort(treeCompare(sortMode));
    const query = (root.querySelector('[data-ws-tree-filter]')?.value || '').trim().toLowerCase();
    // A filter keeps a matching row and every folder on the way to it, so the
    // tree never shows a file without the path that leads to it.
    const names = query === '' ? rows : rows.filter(name => name.toLowerCase().includes(query) || allNames.some(other => other.toLowerCase().includes(query) && other.startsWith(name + '/')));
    if (query !== '' && !names.length) {
      root.querySelector('[data-ws-file-count]').textContent = '۰';
      const empty = document.createElement('p'); empty.className = 'ws-tree-empty';
      empty.textContent = 'فایلی با این نام پیدا نشد.';
      tree.append(empty); return;
    }
    root.querySelector('[data-ws-file-count]').textContent = allNames.filter(name => files[name].kind === 'file').length.toLocaleString('fa-IR');
    if (!allNames.length) { const empty = document.createElement('p'); empty.textContent = 'اولین فایل پروژه را بساز یا بارگذاری کن.'; empty.className = 'ws-tree-empty'; tree.append(empty); return; }
    const children = new Map([['', []]]);
    const ensure = path => { if (!children.has(path)) children.set(path, []); return children.get(path); };
    names.forEach(name => {
      if (dirLike(name) && !children.has(name)) children.set(name, []);
      const parts = name.split('/'); parts.pop();
      const parent = parts.join('/');
      ensure(parent).push(name);
    });
    const build = (parent, depth) => {
      const list = document.createElement('ul');
      list.className = 'ws-tree-group'; list.setAttribute('role', 'group');
      if (parent !== '') list.style.setProperty('--ws-depth', String(depth));
      (children.get(parent) || []).sort(treeCompare(sortMode)).forEach(name => {
        const item = document.createElement('li'); item.className = 'ws-tree-item';
        const isDir = dirLike(name);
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
        button.dataset.name = name; button.setAttribute('data-name', name);
        const icon = document.createElement('span'); icon.className = 'ws-tree-icon'; icon.setAttribute('aria-hidden', 'true');
        // A folder icon that opens and closes, and a glyph for the file type.
        // The extension still drives the colour through data-kind, so a
        // notebook reads differently from a module at a glance.
        icon.innerHTML = treeIcon(name, isDir, open);
        icon.dataset.kind = isDir ? 'folder' : treeKind(name);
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
  }
  function toggle(name) {
    if (collapsed.has(name)) collapsed.delete(name); else collapsed.add(name);
    renderTree();
  }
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
    selected = ''; files = {...state.files}; datasetPaths = new Set(state.dataset_paths || []); revision = state.revision; runner = state.runner_ready; ready = true; notificationsArmed = true;
    // A forced reload discards this tab's unsaved text on purpose. The textarea
    // still holds it until a file is loaded, so no file owns the buffer for
    // that moment; otherwise select() below would stash the discarded text back
    // over the server copy it was told to replace.
    shown = '';
    buffers.clear(); dirtySet.clear(); dirty = false;
    openFiles.length = 0;
    resetSplitPane();
    setSync('saved', '');
    if (state.pending_run) {
      // A terminal job left in flight belongs to its previous session. It is
      // reported as resumable polling only, never re-sent and never replayed.
      termPending = state.pending_run.entrypoint === 'noventix_terminal.py' ? state.pending_run : null;
      if (!termPending && state.pending_run.remote_id) runId = Number(state.pending_run.id);
      else if (!termPending) { requestKey = state.pending_run.request_key; pendingEntry = state.pending_run.entrypoint; }
      else if (state.pending_run.remote_id) { runId = Number(state.pending_run.id); termOwned = true; }
    }
    // The entry file is no longer a field to seed: Run always uses the file in
    // the active pane, so a stored entrypoint from an earlier session cannot
    // point the next run at a different file.
    runBudget = state.budget || null; planInfo = state.plan || null; capabilities = state.capabilities || null; planStatus = state.plan_status || null;
    usageSnapshot = state.usage || null;
    challengeInfo = state.challenge || null;
    versionPolicy = state.versions || versionPolicy;
    terminalPolicy = state.terminal || terminalPolicy;
    projectCounts = state.projects || null;
    renderMultiFile(state.multi_file);
    renderBudget();
    renderPlanStatus();
    renderUsage();
    renderProblemCount();
    // The project's declared entry file opens first — main.py for a Python
    // project, the empty work notebook for a machine-learning or data-analysis
    // one. A project without that file falls back to a text file, so a chart or
    // a notebook is never opened by accident.
    const entry = typeof state.entrypoint === 'string' && files[state.entrypoint]?.kind === 'file' ? state.entrypoint : '';
    projectEntry = entry;
    select(entry || (editableFile('main.py') ? 'main.py' : firstEditableFile() || Object.keys(files)[0] || ''));
    message('نسخه ' + revision.toLocaleString('fa-IR') + ' از سرور باز شد.' + (runner ? '' : ' موتور اجرا راه‌اندازی نشده است؛ ذخیره فایل‌ها فعال است.'));
    refreshButtons();
    probeRuntime();
    if (runId && !timer) poll();
  }
  /* The kernel belongs to the notebook module; the top bar only repeats what
     it reports, so a reader who never opens a notebook still sees whether the
     interpreter is booting, ready or unavailable. */
  const KERNEL_LABELS = {
    checking: 'هسته: در حال بررسی', starting: 'هسته: در حال راه‌اندازی', idle: 'هسته: آماده',
    busy: 'هسته: در حال اجرا', interrupted: 'هسته: متوقف', stopped: 'هسته: خاموش',
    error: 'هسته: خطا', unavailable: 'هسته: در دسترس نیست', queued: 'هسته: در انتظار ظرفیت',
    disabled: 'هسته: پلن اجرا لازم است',
  };
  root.addEventListener('ws:kernel-warm', event => {
    const kernel = event.detail && event.detail.kernel;
    if (kernel && kernel.state) {
      lastKernelState = String(kernel.state);
      if (projectDialog && projectDialog.open) renderProjectSettings();
    }
    const chip = root.querySelector('[data-ws-kernel]');
    if (!chip || !kernel) return;
    const value = String(kernel.state || 'stopped');
    chip.hidden = false;
    chip.textContent = KERNEL_LABELS[value] || KERNEL_LABELS.stopped;
    chip.dataset.state = value;
    chip.title = kernel.error ? String(kernel.error) : 'هستهٔ پایتون این پروژه';
  });
  /* The runtime line exists once, in Output, where the package list belongs
     beside the run it explains. */
  function renderRuntimeState(label, state) {
    const node = root.querySelector('[data-ws-runtime]');
    if (!node) return;
    if (!runner) { node.textContent = 'موتور اجرای Python در دسترس نیست؛ ذخیره و ویرایش فایل‌ها فعال است.'; node.dataset.state = 'offline'; return; }
    if (state !== 'ready') { node.textContent = 'در حال بررسی اتصال به موتور Python…'; node.dataset.state = 'checking'; return; }
    node.textContent = label || '';
    node.dataset.state = 'ready';
  }
  /* The ready line is built from elements rather than one string: a package
     list is a list, and a reader can scan names and versions as two columns
     instead of parsing a run of pipes. */
  function renderRuntime(runtime) {
    const node = root.querySelector('[data-ws-runtime]');
    if (!node) return;
    node.replaceChildren();
    node.dataset.state = 'ready';
    const python = document.createElement('span');
    python.className = 'ws-runtime__python';
    python.dir = 'ltr';
    python.textContent = 'Python ' + runtime.python;
    node.append(python);
    const packages = Object.entries(runtime.packages || {});
    if (!packages.length) return;
    const list = document.createElement('ul');
    list.className = 'ws-runtime__packages';
    list.setAttribute('aria-label', 'کتابخانه‌های محیط اجرا');
    for (const [name, version] of packages) {
      const item = document.createElement('li');
      item.className = 'ws-runtime__package';
      const label = document.createElement('span');
      label.className = 'ws-runtime__name';
      label.dir = 'ltr';
      label.textContent = name;
      const value = document.createElement('span');
      value.className = 'ws-runtime__version';
      value.dir = 'ltr';
      value.textContent = String(version);
      item.append(label, value);
      list.append(item);
    }
    node.append(list);
  }
  function probeRuntime() {
    if (!runner) { renderRuntimeState('', 'offline'); return; }
    renderRuntimeState('', 'checking');
    request('/workspace/runtime').then(runtime => {
      runtimeInfo = runtime;
      if (projectDialog && projectDialog.open) renderProjectSettings();
      renderRuntime(runtime);
    }).catch(error => {
      runner = false; renderRuntimeState('', 'offline'); refreshButtons();
      message(error.message + ' ذخیره فایل‌ها همچنان در دسترس است.');
    });
  }
  /* Saves the editor. Any failure leaves `dirty` true and the buffer intact:
     a refused or unreachable save never discards what the user typed. A
     version conflict is reported as such, and the older side is never written
     over the newer one. */
  async function save() {
    if (notebookActive() && notebookFile(selected)) return saveNotebook();
    commitEditor();
    try {
      const state = await request('/workspace/save', form({files: JSON.stringify(files)}));
      revision = state.revision; dirtySet.clear(); syncDirty(); updateLines();
      message('فایل‌ها در حساب شما ذخیره شدند؛ نسخه ' + revision.toLocaleString('fa-IR') + '.', 'success');
      setSync('saved', '');
      refreshButtons();
    } catch (error) {
      // A version conflict means another tab saved first. The server copy is
      // newer, so it is never overwritten from here and the local edits stay.
      if (error.status === 409) {
        const onServer = Number.isInteger(error.body?.revision) ? ' نسخهٔ فعلی روی سرور: ' + error.body.revision.toLocaleString('fa-IR') + '.' : '';
        setSync('conflict', error.message);
        message('ذخیره نشد: ' + error.message + onServer + ' تغییرات این تب از بین نرفته و روی سرور نوشته نشده‌اند؛ برای ادامه، نسخهٔ ذخیره‌شده را بازخوانی کنید.', 'error');
      } else if (error.transport) {
        setSync('offline', error.message);
        message('ذخیره نشد: ' + error.message, 'error');
      } else {
        setSync('error', error.message);
        message('ذخیره نشد: ' + error.message, 'error');
      }
      updateLines();
      throw error;
    }
  }
  /* One line that says whether the buffer in this tab is on the server. It is
     derived from `dirty` and the last request outcome, never assumed. It is a
     warning light rather than a permanent banner: once the buffer is saved the
     chip empties and `.ws-state:empty` takes it out of the bar, because the
     save itself is already reported once by the toast and the live line. */
  function setSync(state, note) {
    const node = root.querySelector('[data-ws-sync]');
    if (!node) return;
    // The shortcut has its own place next to the badge, so the dirty label no
    // longer repeats it; the badge has to stay readable at a glance.
    const labels = {saved: 'ذخیره‌شده روی سرور', dirty: 'ذخیره نشده', conflict: 'تعارض نسخه — تغییرات این تب روی سرور نیست', offline: 'ارتباط قطع است — تغییرات این تب محفوظ است', error: 'آخرین ذخیره انجام نشد'};
    node.dataset.state = state;
    node.textContent = labels[state] || '';
    node.title = note || '';
  }
  const labels = {queued: 'در صف', running: 'در حال اجرا', cancelling: 'در حال توقف', cancelled: 'متوقف‌شده', succeeded: 'موفق', program_error: 'خطای برنامه', dependency_error: 'وابستگی غیرمجاز یا نسخه ناسازگار', memory_limit: 'پایان سهمیه حافظه', cpu_limit: 'پایان سهمیه پردازنده', artifact_limit: 'محدودیت فایل خروجی', timeout: 'پایان مهلت اجرا', output_limit: 'خروجی بیش از حد مجاز', infrastructure_error: 'خطای زیرساخت اجرا'};
  async function poll() {
    clearTimeout(timer); timer = null;
    const watching = runId;
    if (!watching) return;
    try {
      const state = await request('/workspace/run-state?id=' + watching);
      // A newer run may have been started while this poll was in flight. Its
      // answer describes the old one and must not overwrite the state of the
      // run the panel is following now.
      if (runId !== watching) return;
      runState.textContent = labels[state.state] || state.state; runState.dataset.state = state.state;
      if (!termOwned) {
        output.textContent = state.stdout || (['queued', 'running', 'cancelling'].includes(state.state) ? 'در انتظار نتیجهٔ اجرا…' : 'خروجی متنی برای این اجرا ثبت نشده است.');
        root.querySelector('[data-ws-errors]').textContent = state.stderr || '';
        root.querySelector('[data-ws-error-panel]').hidden = !state.stderr;
        // Every entry in Problems comes from this run's own traceback or from
        // the buffer, so a stale line number can never point at nothing.
        runProblems = tracebackProblems(state.stderr);
        renderProblems();
      }
      // A running command is 'running' and a cancellation in flight is
      // 'stopping'; neither is reported as idle while the sandbox works.
      if (termOwned && ['queued', 'running', 'cancelling'].includes(state.state)) {
        termSetPhase(state.state === 'cancelling' ? 'stopping' : 'running', labels[state.state] || state.state);
      }
      if (['queued', 'running', 'cancelling'].includes(state.state)) timer = setTimeout(poll, 1000);
      else {
        if (termOwned) termSettle(state);
        const assessment = root.querySelector('[data-ws-assessment]');
        recordAssessment(state.assessment, state);
        assessment.hidden = !state.assessment;
        const checks = root.querySelector('[data-ws-checks]'); checks.replaceChildren();
        if (state.assessment) {
          const passed = state.assessment.passed === true;
          root.querySelector('[data-ws-assessment-title]').textContent = passed ? 'ارزیابی موفق؛ همهٔ معیارها برقرار شدند.' : 'ارزیابی ناموفق؛ معیارها را بررسی و دوباره تلاش کن.';
          for (const check of state.assessment.checks || []) {
            const item = document.createElement('li');
            const verdict = check.passed === true ? 'موفق' : check.passed === false ? 'ناموفق' : 'اجرا نشد';
            item.textContent = verdict + ' · ' + check.name;
            checks.append(item);
          }
          presentAssessment(state.assessment);
        }
        const plots = renderPlots(state.files);
        if (plots) showPane('plots');
        else if (state.stderr && !termOwned) showPane('output');
        result = state; runId = null; requestKey = null; pendingCommand = ''; pendingAssess = false;
        // A terminal command already printed its own outcome line in the panel;
        // the toast belongs to the Output pane's runs.
        if (!termOwned) message('اجرا پایان یافت؛ برای نگهداری فایل‌های تولیدشده دکمه ذخیره خروجی را بزنید.', state.stderr ? 'warning' : 'success');
        termOwned = false; runStartedAt = null;
        // The plan's counters moved because of this run; refresh what is shown
        // the next time Resource Usage is opened rather than polling for it.
        usageSnapshot = null;
        if (termPhase === 'stopping' || termPhase === 'running') termReset();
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
        // A run the server no longer knows can never settle, so waiting would
        // lock the terminal for good. Releasing it is the only truthful end;
        // the stop control would fail with the same answer.
        if (termOwned && error.status === 404) {
          termOwned = false; runId = null; requestKey = null; pendingCommand = ''; pendingAssess = false;
          termPush('این اجرا در سرور پیدا نشد؛ ترمینال برای فرمان تازه آزاد شد.', 'error');
          termReset();
        }
      }
    }
    refreshButtons();
  }
  async function startRun(command = '', assess = false) {
    if (runId) { await poll(); return; }
    if (!requestKey) {
      const target = assess ? assessTarget() : runTarget();
      if (!command && !assess && !target) {
        // The refusal names what is wrong with the file that is open, instead
        // of a generic "choose a valid Python file" that leaves the reader
        // guessing which control the editor is looking at.
        const path = panePath();
        if (!path) throw new Error('هیچ فایلی باز نیست؛ از فهرست فایل‌های پروژه یک فایل پایتون را باز کن و دوباره «اجرا» را بزن.');
        if (files[path]?.kind !== 'file') throw new Error('«' + path + '» فایل نیست؛ یک فایل پایتون را باز کن و دوباره «اجرا» را بزن.');
        throw new Error('فایل فعال «' + path + '» پایتون نیست؛ فایلی با پسوند .py را باز کن؛ نوتبوک‌ها با دکمه‌های اجرای سلول اجرا می‌شوند.');
      }
      if (!command && multiFileState?.blocked) throw new Error('پروژه چندفایلی از سقف پلن شما بیشتر است؛ اجرا با فایل‌های کمتر یا ارتقای پلن ممکن است.');
      // An assessment grades the project's own file, so a notebook project is
      // opened and its file written before the run: the graded snapshot is then
      // exactly the file the reader sees, and the reward can be claimed against
      // it even when the reader pressed the button from another tab.
      if (assess && notebookFile(target) && target !== selected) select(target);
      await save(); requestKey = crypto.randomUUID(); pendingEntry = target; pendingCommand = command; pendingAssess = assess; termOwned = Boolean(command);
    }
    const state = await request('/workspace/run', form({request_key: requestKey, entrypoint: pendingEntry, terminal_command: pendingCommand, assess: pendingAssess ? '1' : '0'}));
    root.querySelector('[data-ws-assessment]').hidden = true;
    renderPlots({}); showPane(command ? 'terminal' : 'output');
    root.querySelector('[data-ws-error-panel]').hidden = true;
    output.textContent = 'در انتظار شروع اجرا…';
    runId = state.local_id; result = null; runStartedAt = performance.now();
    runState.textContent = 'در صف اجرا'; runState.dataset.state = 'queued';
    runProblems = []; renderProblems();
    await poll();
  }
  /* Terminal panel. Every command goes to the real isolated runtime through a
     terminal session, so the panel holds no simulated output: it shows what the
     runner produced and nothing else. Commands run one at a time; the stop
     button cancels the running job and the panel reports the state it got back. */
  const term = root.querySelector('[data-ws-term]');
  const termTabsHost = root.querySelector('[data-ws-term-tabs]');
  const termNewButton = root.querySelector('[data-ws-term-new]');
  let termSession = null, termPolicy = null;
  // One phase describes the whole panel: the badge, the status line and every
  // button are derived from it, so the page can never show two different
  // answers at once. It follows the server, not a click: 'running' appears
  // when a run is accepted, 'stopping' while a cancellation is in flight, and
  // the phase after that comes from the state the run actually settled in.
  const TERM_PHASES = {disconnected: 'قطع', connecting: 'در حال اتصال…', connected: 'متصل',
    running: 'در حال اجرا', stopping: 'در حال توقف…', stopped: 'متوقف',
    reconnecting: 'در حال اتصال دوباره…', error: 'خطا'};
  let termPhase = 'disconnected';
  let termChunks = [];
  let termTabs = [], activeTerminal = null, termTabSeq = 0;
  let lastAssessment = null, lastRunPayload = null;
  const termNum = value => Number(value).toLocaleString('fa-IR');
  const termEl = name => term && term.querySelector('[data-ws-term-' + name + ']');
  // The session this browser last opened for this project. A reload, a
  // reconnect or a second tab hands it back instead of opening another one,
  // which is what keeps the plan's session ceiling from being spent by
  // refreshing. It holds an opaque id only, never anything of the project.
  const termSessionKey = () => 'wsTermSession:' + project;
  const termRemembered = () => { try { return localStorage.getItem(termSessionKey()) || ''; } catch (error) { return ''; } };
  const termRemember = id => { try { if (id) localStorage.setItem(termSessionKey(), id); else localStorage.removeItem(termSessionKey()); } catch (error) { /* storage blocked */ } };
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
    if (!termSession) {
      // A detached panel still has a session it can come back to; saying
      // "never created" there would hide that from the reader.
      node.textContent = termRemembered() ? 'نشست: قطع شده' : 'نشست: ایجاد نشده';
      node.dataset.state = 'closed';
      return;
    }
    if (termSession.state !== 'open') {
      node.textContent = termSession.state === 'expired' ? 'نشست: منقضی شده' : 'نشست: بسته شده';
      node.dataset.state = 'closed';
      return;
    }
    node.textContent = 'نشست: متصل' + (termSession.remaining !== null && termSession.remaining !== undefined ? ' · ' + termNum(termSession.remaining) + ' فرمان' : ' · نامحدود');
    node.dataset.state = termPhase === 'running' || termPhase === 'stopping' ? termPhase : 'open';
  };
  const termSetPhase = (phase, label) => {
    termPhase = phase;
    const node = termEl('process');
    if (node) {
      node.dataset.state = phase;
      node.textContent = label || TERM_PHASES[phase] || phase;
    }
    termSessionLabel();
  };
  // The prompt shows the directory the session is actually in: the value comes
  // from the session row the server keeps, not from a client-side guess, so a
  // `cd` that did not persist can never look like one that did.
  const termPath = () => '/workspace' + (termSession && termSession.cwd ? '/' + termSession.cwd : '');
  const termPathLabel = () => {
    const node = termEl('path');
    if (node) node.textContent = termPath();
  };
  const termRender = () => {
    if (activeTerminal) activeTerminal.chunks = termChunks;
    const log = termEl('log');
    if (!log) return;
    const atEnd = log.scrollHeight - log.scrollTop - log.clientHeight < 40;
    // Replacing the children drops the scroll offset to zero, so the offset the
    // reader had is read first and put back: scrolling up must survive the next
    // line of output instead of snapping the log back to its top.
    const previousTop = log.scrollTop;
    // The jump button exists to leave an auto-following log, so it is shown only
    // once the log has left the bottom; it was hidden exactly when needed.
    termEl('jump').hidden = atEnd;
    const fragment = document.createDocumentFragment();
    let index = 0;
    for (const chunk of termChunks) {
      const line = document.createElement('span');
      if (chunk.kind === 'input') line.className = 'ws-term-line ws-term-line-input' + (index > 0 ? ' ws-term-line--sep' : '');
      else if (chunk.kind === 'error') line.className = 'ws-term-line ws-term-line-error';
      else if (chunk.kind === 'note') line.className = 'ws-term-line ws-term-line-note';
      line.textContent = chunk.text;
      fragment.append(line);
      index++;
    }
    log.replaceChildren(fragment);
    // The empty state is a real element, so it can explain the first step and
    // offer example commands; it disappears the moment there is output.
    const empty = termEl('empty');
    if (empty) empty.hidden = termChunks.length > 0;
    const pinned = term.pinned !== false || atEnd;
    log.scrollTop = pinned ? log.scrollHeight : previousTop;
    termEl('jump').hidden = log.scrollHeight - log.scrollTop - log.clientHeight < 40;
  };
  // The log survives a page reload for this browser tab, which is the lifetime
  // of a terminal session. It is per project and never leaves the browser.
  const termStore = () => 'wsTermLog:' + project + ':' + (activeTerminal ? activeTerminal.key : 't1');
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
  function termApply(policy) {
    termPolicy = {...(termPolicy || {}), ...(policy || {})};
    const blocked = termEl('locked');
    if (blocked) blocked.hidden = !!termPolicy.enabled;
    if (!termPolicy.enabled) {
      if (termEl('lockedText')) termEl('lockedText').textContent = 'ترمینال اختصاصی Python در پلن پرو فعال است. با ارتقا به پلن پرو، ترمینال در همین صفحه باز می‌شود.';
    }
  }
  function termRefresh() {
    if (activeTerminal) { if (!activeTerminal.detached) activeTerminal.session = termSession; activeTerminal.chunks = termChunks; activeTerminal.phase = termPhase; }
    termSessionLabel(); termPathLabel();
    renderTermTabs();
    const live = !!termSession && termSession.state === 'open';
    const enabled = !!termPolicy?.enabled;
    const busy = termPhase === 'connecting' || termPhase === 'reconnecting';
    const running = termPhase === 'running' || termPhase === 'stopping';
    // Each control answers one question, and the phase answers it: connect only
    // while there is no live session, disconnect only while there is one and
    // nothing is running, reconnect while this browser remembers a session it
    // is not attached to.
    if (termEl('connect')) termEl('connect').disabled = live || !enabled || busy;
    if (termEl('reconnect')) {
      const remembered = termRemembered();
      termEl('reconnect').disabled = live || !enabled || busy || (!remembered && !termSession);
      termEl('reconnect').title = remembered
        ? 'بازگشت به نشست همین پروژه که مرورگر به یاد دارد'
        : 'نشست قبلی‌ای برای بازگشت به یاد سپرده نشده است';
    }
    if (termEl('disconnect')) {
      termEl('disconnect').disabled = !live || running;
      termEl('disconnect').title = running ? 'تا پایان یا توقف فرمان در حال اجرا، قطع اتصال انجام نمی‌شود' : 'بستن این نشست؛ فایل‌های پروژه دست‌نخورده می‌مانند';
    }
    if (termEl('stop')) termEl('stop').disabled = !ready || !termOwned || !runId || termPhase === 'stopping';
    // A suggestion only fills the field, so it is offered exactly when the
    // field itself can be used.
    if (term) term.querySelectorAll('[data-ws-term-suggest]').forEach(chip => {
      chip.disabled = !live || !enabled || running;
    });
    if (typeof refreshButtons === 'function' && ready) refreshButtons();
  }
  /* Attaching is one operation with two starting points: a first connection and
     a reconnection that hands back the id this browser remembers. The server is
     the one that decides whether that id is still open — a session that is gone
     is replaced by a new one in the same answer, never by a page stuck on
     "connected" — and the panel then reports the state it was given. */
  async function termOpen(resume = false) {
    termStatus('');
    termSetPhase(resume ? 'reconnecting' : 'connecting');
    termRefresh();
    // Every attach asks the server the same question: "is the session this
    // browser remembers still open?" A new id is only created when the answer
    // is no, so connecting after a disconnection resumes the same session —
    // with its working directory and command budget — instead of opening a
    // second one and leaving the first orphaned.
    // A session another tab is already using stays that tab's: resuming it here
    // would silently make two terminals share one working directory. Only when
    // no other tab holds a session does this browser hand back the one it
    // remembers, which is the reconnect path.
    const shared = termTabs.some(tab => tab !== activeTerminal && tab.session && tab.session.state === 'open' && !tab.detached);
    const remembered = shared ? '' : termRemembered();
    try {
      const data = await request('/workspace/terminal-open', form(remembered ? {session: remembered} : {}));
      termSession = data; termApply(data.policy);
      if (activeTerminal) activeTerminal.detached = false;
      termRemember(data.state === 'open' ? data.id : '');
      termSetPhase('connected');
      termPush(data.resumed
        ? 'به نشست قبلی این پروژه وصل شد؛ پوشهٔ کاری و سهمیهٔ فرمان همان نشست است.'
        : (remembered ? 'نشست قبلی در دسترس نبود؛ نشست تازه ساخته شد.' : 'نشست ترمینال ایجاد شد؛ قصد اتصال به Runtime ایزوله. برای شروع، فرمان بزن.'), 'note');
    } catch (error) {
      termSession = null; termRemember('');
      termStatus(error.message);
      setPlanLock(error);
      termSetPhase('error', 'اتصال ناموفق');
      message(error.message);
    } finally { termRefresh(); }
  }
  // A refusal explains the upgrade path in the panel rather than only in a
  // toast. The server sends the message; the plan shown is the one the account
  // already had, never guessed here.
  function setPlanLock(error) {
    if (!/فعال نیست|پرو|ارتقا|سقف/.test(error.message || '')) return;
    const locked = termEl('locked');
    if (!locked) return;
    locked.hidden = false;
    if (termEl('lockedText')) termEl('lockedText').textContent = error.message;
  }
  /* Disconnecting detaches this browser from the session; it does not end it.
     The row stays open (and expires on its own after the idle window), so
     "reconnect" comes back to the same working directory and command budget,
     the project's files are never touched, and no run is killed behind the
     panel's back. While a command from this panel is running the detachment is
     refused with that reason, so client and server always agree about who is
     watching the run. Closing a terminal tab is the explicit way to end a
     session. */
  async function termClose(quiet) {
    if (!termSession) return;
    if (termOwned && runId) { message('یک فرمان از این ترمینال در حال اجراست؛ نخست آن را متوقف کن یا پایانش را صبر کن.', 'warning'); return; }
    const detaching = termSession;
    termSession = null;
    // The tab keeps the row so closing it later is still an explicit end of
    // that session; the panel itself shows disconnected until the server is
    // asked again.
    if (activeTerminal) { activeTerminal.session = detaching; activeTerminal.detached = true; }
    termSetPhase('disconnected'); termRefresh();
    if (!quiet) termPush('اتصال این صفحه قطع شد · ' + termNum(detaching.commands || 0) + ' فرمان در این نشست اجرا شد. نشست، پوشهٔ کاری و فایل‌های پروژه حفظ می‌شوند؛ با «اتصال دوباره» به همین نشست برگرد.', 'note');
    termRefresh();
  }
  /* Stop asks the server to cancel this one run. The button is only enabled for
     a run the panel itself started, the phase moves to 'stopping' immediately,
     and the final phase is whatever the run settles in — the cancellation is
     never assumed to have happened. Pressing it again while stopping does
     nothing, so a double click cannot break the session. */
  async function termStop() {
    const stopping = runId;
    if (!stopping || !termOwned || termPhase === 'stopping') return;
    termSetPhase('stopping'); termRefresh();
    try {
      const data = await request('/workspace/cancel', form({run_id: stopping, session: termSession?.id || ''}));
      termPush('درخواست توقف فرستاده شد؛ Runtime پردازهٔ همین فرمان را متوقف می‌کند.', 'note');
      // The answer carries the session after the stop, so the quota is not
      // re-read by guessing.
      if (data.session && termSession && data.session.id === termSession.id) { termSession = data.session; termApply(data.session.policy); }
    } catch (error) {
      termStatus(error.message);
      termPush(error.message, 'error');
    }
    // The run's own poll reports the outcome ('cancelled' with the output it
    // produced up to that moment); asking it again now shows the truth.
    poll();
  }
  /* The panel reuses the workspace run pipeline so terminal commands and code
     runs share one queue, one stop control and one resource ceiling. */
  async function termRun(command) {
    if (!termSession || termSession.state !== 'open') throw new Error('نشست ترمینال باز نیست؛ روی «اتصال» بزن.');
    if (runId) throw new Error('یک اجرا در جریان است؛ تا پایان یا توقف آن صبر کن.');
    termStatus('');
    termPush(termPath() + ' $ ' + command, 'input');
    termSetPhase('running', 'در حال ارسال…');
    termRefresh();
    try {
      await save();
      const data = await request('/workspace/run', form({
        // A terminal command is its own entry program on the server; the file
        // named here is only the project's record of the active source.
        request_key: crypto.randomUUID(), entrypoint: runTarget() || 'main.py',
        terminal_command: command, terminal_session: termSession.id, assess: '0',
      }));
      runId = data.local_id; result = null; runStartedAt = performance.now();
      // This run belongs to the terminal panel: its output is printed into the
      // terminal log after the command line, not into the Output pane.
      termOwned = true;
      runState.textContent = 'در حال اجرا'; runState.dataset.state = 'running';
      termSetPhase('running', 'در حال اجرا');
      termRefresh();
      await poll();
    } catch (error) {
      termPush(error.message, 'error');
      termStatus(error.message);
      termSetPhase('error', 'اجرا ناموفق');
      setPlanLock(error);
      // The refusal's stable code says what the user can do next: a full server
      // or a busy account is worth retrying, a payload the sandbox refuses is
      // not. Without it every refusal would look like a plan limit.
      const code = error.body && error.body.code;
      if (code === 'capacity') termPush('ظرفیت لحظه‌ای سرور پر است؛ همین فرمان را چند لحظه بعد دوباره بزن.', 'note');
      else if (code === 'owner_capacity') termPush('یک اجرا از این حساب هنوز تمام نشده؛ پس از پایان یا توقف آن دوباره تلاش کن.', 'note');
      else if (code === 'runner_unavailable') termPush('ارتباط با موتور اجرا برقرار نشد؛ تلاش دوباره بی‌خطر است.', 'note');
      else if (code === 'invalid_request') termPush('این درخواست با محدودیت‌های محیط اجرا سازگار نیست؛ تکرار آن نتیجه‌ای ندارد.', 'note');
      termReset();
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
    termSetPhase(termSession && termSession.state === 'open' ? 'connected' : 'disconnected');
    termRefresh();
  }
  function termTimeoutNote(state) {
    // The ceiling comes from the runtime, which decides the deadline. The panel
    // only repeats the number the plan reports, and stays quiet when there is none.
    const ceiling = termNum(termPolicy?.seconds) !== '0' ? ' (' + termNum(termPolicy.seconds) + ' ثانیه)' : '';
    if (state === 'timeout') termPush('مهلت اجرا' + ceiling + ' پایان یافت و پردازه متوقف شد. اجرای طولانی‌تر را به بخش‌های کوچک‌تر تقسیم کن.', 'note');
    else if (state === 'cancelled') termPush('اجرا با درخواست کاربر متوقف شد؛ خطوطی که تا همان لحظه چاپ شده بود بالا نگه داشته شده است.', 'note');
    else if (state === 'output_limit') termPush('حجم خروجی از سقف Runtime بیشتر شد و اجرا متوقف شد.', 'note');
    else if (state === 'memory_limit' || state === 'cpu_limit') termPush('سهمیهٔ منابع Runtime تکمیل شد و اجرا متوقف شد.', 'note');
  }
  // Calls made by poll() when a terminal run settles.
  function termSettle(state) {
    if (state.stdout) termStream(state.stdout, 'out');
    if (state.stderr) termStream(state.stderr, 'error');
    // Every command starts a fresh interpreter, so a name defined by an earlier
    // command is genuinely gone. Naming that model beats letting NameError read
    // like a defect in the terminal.
    if (state.stderr && /NameError: name '[^']+' is not defined/.test(state.stderr))
      termPush('هر فرمان در مفسر تازه اجرا می‌شود؛ متغیرهای فرمان قبلی بین فرمان‌ها باقی نمی‌مانند.', 'note');
    // The wall clock this browser measured is the one thing the panel can say
    // about duration without inventing it; the server's own figure is used when
    // it has one. A measured value is never shown as 'undefined' or as zero.
    const measured = runStartedAt !== null ? (performance.now() - runStartedAt) / 1000 : null;
    const seconds = Number(state.usage?.elapsed_seconds) || measured;
    const took = seconds === null || !Number.isFinite(seconds) ? '' : ' · ' + (seconds < 10 ? seconds.toFixed(1) : Math.round(seconds)) + 's';
    termPush('[' + (labels[state.state] || state.state) + ' · exit ' + (state.exit_code ?? '—') + took + ']', 'note');
    termTimeoutNote(state.state);
    termReset();
    // A command that changed the project's files is written back through the
    // same guarded apply path every run uses, so the explorer shows the real
    // files instead of asking the reader to hunt for a button in another tab.
    termSyncFiles(state).catch(() => {});
    termRefreshQuota();
  }
  /* A terminal command works on the project's own files inside the sandbox. The
     server refuses the write when this tab has unsaved edits or when the
     project moved past the revision the run started from — in that case it says
     so and nothing is overwritten, on either side. */
  async function termSyncFiles(state) {
    const returned = state.files || {};
    const changed = Object.keys(returned).filter(path => {
      const before = files[path];
      if (!before) return true;
      if (before.kind !== returned[path].kind) return true;
      return before.kind === 'file' && before.data !== returned[path].data;
    });
    if (!changed.length) return;
    if (dirty) {
      termPush('این فرمان ' + termNum(changed.length) + ' فایل پروژه را تغییر داد؛ چون تغییرات ذخیره‌نشده‌ای در ویرایشگر داری، روی Explorer نوشته نشد. ابتدا ذخیره کن و بعد دوباره فرمان را بزن.', 'note');
      return;
    }
    try {
      const applied = await request('/workspace/apply-output', form({run_id: state.local_id ?? runId}));
      revision = Number(applied.revision);
      await refreshFiles(changed);
      termPush('تغییرات فایل‌های پروژه در Explorer ذخیره شد (نسخه ' + termNum(revision) + ').', 'note');
    } catch (error) {
      termPush('تغییرات فایل این فرمان روی Explorer نوشته نشد: ' + error.message, 'error');
    }
  }
  /* Re-reads the manifest after a run wrote files back, without reloading the
     editor: a file with unsaved edits keeps its buffer, and the tree, the tabs
     and the gallery badges follow the server's copy. */
  async function refreshFiles(touched = []) {
    const state = await request('/workspace/data?id=' + project);
    files = {...state.files};
    revision = state.revision;
    datasetPaths = new Set(state.dataset_paths || []);
    renderTree(); renderTabs(); galleryBadges();
    // The open file is reloaded only when the run is one of the writers and the
    // buffer is clean; anything else would discard what the reader is typing.
    if (selected && touched.includes(selected) && !dirtySet.has(selected) && files[selected]?.kind === 'file') loadFile(selected);
    refreshButtons();
  }
  async function termRefreshQuota() {
    if (!termSession) return;
    try {
      const data = await request('/workspace/terminal-state', form({session: termSession.id}));
      termSession = data; termApply(data.policy);
      // A session the server no longer accepts must not stay on screen as a
      // connected one: the remembered id is dropped and the panel goes back to
      // disconnected, ready for a fresh connect.
      if (data.state !== 'open') { termRemember(''); if (!runId) termSetPhase('disconnected'); }
      else if (!runId) termSetPhase('connected');
    } catch (error) {
      // The state could not be re-read, which says nothing about the session.
      // Keeping the last state the server reported is truthful; the next
      // command reports a session the server really closed, and then the
      // connect button is free to open a new one. A 404 is different: the row
      // is gone, so the connection is gone with it.
      if (error.status === 404) { termSession = null; termRemember(''); if (!runId) termSetPhase('disconnected'); }
      termStatus(error.message);
    }
    termRefresh();
  }
  if (term) {
    term.pinned = true;
    // Each of these is bound exactly once, at page load. Reconnecting reuses
    // them, so no listener, timer or interval is ever added twice.
    termEl('connect').addEventListener('click', () => termOpen(false));
    if (termEl('reconnect')) termEl('reconnect').addEventListener('click', () => termOpen(true));
    termEl('disconnect').addEventListener('click', () => termClose(false));
    termEl('stop').addEventListener('click', () => termStop());
    const copyLog = () => {
      const text = termChunks.map(chunk => chunk.text).join('\n');
      if (!text) { message('خروجی‌ای برای کپی وجود ندارد.', 'warning'); return; }
      const done = () => message('خروجی ترمینال کپی شد.', 'success');
      const failed = () => message('کپی در این مرورگر ممکن نشد؛ متن را دستی انتخاب کن.', 'warning');
      if (navigator.clipboard?.writeText) navigator.clipboard.writeText(text).then(done, failed); else failed();
    };
    termEl('copy')?.addEventListener('click', copyLog);
    termEl('clear').addEventListener('click', () => { termChunks = []; termSave(); termRender(); termEl('jump').hidden = true; commandInput.focus(); });
    termEl('jump').addEventListener('click', () => { term.pinned = true; termAutoScroll(true); });
    term.querySelectorAll('[data-ws-term-suggest]').forEach(chip => {
      chip.addEventListener('click', () => {
        if (commandInput.disabled) return;
        commandInput.value = chip.dataset.wsTermSuggest || '';
        commandInput.focus();
        commandInput.setSelectionRange(commandInput.value.length, commandInput.value.length);
      });
    });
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
      // `clear` is a panel action rather than a command: the log lives in this
      // browser, so clearing it costs no run and leaves nothing on the server.
      if (value === 'clear') {
        history.push(value); historyIndex = history.length; historyDraft = ''; commandInput.value = '';
        termChunks = []; termSave(); termRender(); termEl('jump').hidden = true;
        commandInput.focus();
        return;
      }
      history.push(value); historyIndex = history.length; historyDraft = ''; commandInput.value = '';
      commandInput.disabled = true; termEl('submit').disabled = true;
      try { await termRun(value); }
      finally { termRefresh(); if (!commandInput.disabled) commandInput.focus(); }
    });
  }
  /* The terminal shares the panel resizer with every other bottom tab, so a
     separate in-panel handle no longer exists; the stored height is applied by
     applyStoredLayout(). */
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
  // One search field for file names: typing narrows the tree, the clear
  // control appears only while there is something to clear, and the toolbar's
  // search button is just a second way to reach the same field.
  const treeFilterNode = root.querySelector('[data-ws-tree-filter]');
  const treeClearNode = root.querySelector('[data-ws-tree-clear]');
  function syncTreeFilter() {
    if (treeClearNode) treeClearNode.hidden = !(treeFilterNode && treeFilterNode.value.trim());
    renderTree();
  }
  treeFilterNode?.addEventListener('input', syncTreeFilter);
  treeClearNode?.addEventListener('click', () => {
    if (!treeFilterNode) return;
    treeFilterNode.value = '';
    syncTreeFilter();
    treeFilterNode.focus();
  });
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
    const serverFiles = state.files;
    // A structure change answers with the server's copy of the project. Text
    // this tab holds but has not saved lives only in `buffers`, so it is put
    // back before the tree is replaced: otherwise creating, renaming or
    // deleting would quietly drop an unsaved edit from the next save, and the
    // dirty mark would disappear with it.
    files = {...serverFiles};
    revision = state.revision;
    for (const path of [...buffers.keys()]) {
      const entry = files[path];
      if (!entry || entry.kind !== 'file' || binary(path) || datasetPaths.has(path)) { buffers.delete(path); continue; }
      files[path].data = encode(buffers.get(path));
    }
    dirtySet.clear();
    buffers.forEach((text, path) => {
      const server = serverFiles[path];
      if (server?.kind !== 'file' || binary(path)) return;
      let saved = '';
      try { saved = decode(server.data); } catch (_) { return; }
      if (text !== saved) dirtySet.add(path);
    });
    // A tab whose file no longer exists cannot stay open, and a split pane
    // showing it is forgotten with it.
    for (const path of [...openFiles]) {
      if (files[path]?.kind === 'file') continue;
      openFiles.splice(openFiles.indexOf(path), 1);
      splitForget(path);
    }
    if (operation === 'file' || operation === 'folder') selected = values.parent ? values.parent + '/' + values.path : values.path;
    else if (operation === 'rename' && state.files[values.target]) selected = values.target;
    else if (operation === 'delete') selected = '';
    select(selected);
    message('تغییرات ساختار فایل‌ها ذخیره شد؛ نسخه ' + revision.toLocaleString('fa-IR') + '.', 'success');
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
    // Editor capability actions (search across files, snippets, formatting,
    // split view, diff, settings) are dispatched first; each one is also
    // re-checked on the server by the same capability catalogue.
    if (capabilityAct(action)) return;
    // Panel switches never wait on the project: they only change what is shown.
    if (action === 'find') { toggleFind(); return; }
    if (action === 'versions') { showPane('versions'); return; }
    if (action === 'explorer' || action === 'sidebar') {
      const open = workbench.dataset.sidebar !== 'open';
      setSidebar(open);
      if (window.innerWidth <= 900) setMobileView(open ? 'explorer' : 'editor');
      return;
    }
    if (action === 'bottom') {
      if (workbench.dataset.bottom === 'closed') openBottom(); else closeBottom();
      if (window.innerWidth <= 900) setMobileView(workbench.dataset.bottom === 'closed' ? 'editor' : 'bottom');
      return;
    }
    if (action === 'project-settings') { openProjectDialog(); return; }
    if (action === 'refresh-tree') { if (ready && !busy && !dirty) load(true); else if (dirty) message('پیش از بازخوانی فهرست، تغییرات را ذخیره کن.', 'warning'); return; }
    if (action === 'collapse-tree') { Object.keys(files).forEach(name => { if (files[name].kind === 'directory') collapsed.add(name); }); renderTree(); return; }
    if (busy || !ready || downloading !== null) return;
    if (action === 'commit') { if (openCommitDialog) openCommitDialog(); return; }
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
      if (action === 'find-file') {
        showSide('explorer');
        if (treeFilterNode) { treeFilterNode.focus(); treeFilterNode.select(); }
        return;
      }
      if (action === 'reload' && (!dirty || await askConfirm({title: 'بازخوانی از سرور', body: 'تغییرات ذخیره‌نشدهٔ این تب کنار گذاشته می‌شود و نسخهٔ سرور بارگذاری می‌شود.', confirm: 'بازخوانی'}))) await load(true);
      if (action === 'move') {
        throw new Error('برای انتقال، فایل یا پوشه را با ماوس یا لمس بکش و روی پوشهٔ مقصد رها کن.');
      }
      if (action === 'remove-file' && selected) {
        const children = Object.keys(files).filter(path => path.startsWith(selected + '/'));
        const label = files[selected].kind === 'directory' ? 'پوشه' : 'فایل';
        if (datasetPaths.has(selected)) throw new Error('فایل‌های دیتاست فقط‌خواندنی‌اند.');
        const accepted = await askConfirm({title: 'حذف ' + label, body: label + ' «' + selected + '»' + (children.length ? ' و ' + children.length.toLocaleString('fa-IR') + ' مورد داخل آن' : '') + ' از پروژه حذف می‌شود. این عمل از همین صفحه برگشت‌پذیر نیست؛ نسخهٔ قبلی در تاریخچه باقی می‌ماند.', confirm: 'حذف'});
        if (!accepted) return;
        await fsOp('delete', {path: selected, recursive: children.length ? '1' : '0'});
      }
      if (action === 'upload') {
        if (!uploadsValid) throw new Error('ابتدا فایل معتبر انتخاب کن.');
        await save();
        const data = form();
        uploadFiles.forEach(file => data.append('files[]', file));
        if (uploadZip) data.append('archive', uploadZip);
        await request('/workspace/upload', data); await load(true);
        uploadFiles = []; uploadZip = null;
        const filesInput = root.querySelector('[data-ws-upload]'), zipInput = root.querySelector('[data-ws-zip]');
        if (filesInput) filesInput.value = '';
        if (zipInput) zipInput.value = '';
        refreshUploads();
      }
      if (action === 'copy-output') {
        // What is copied is exactly what the pane shows: the run's standard
        // output and its diagnostics, in that order.
        const parts = [output.textContent, root.querySelector('[data-ws-errors]').textContent].filter(text => text && text.trim());
        if (!parts.length) { message('خروجی‌ای برای کپی وجود ندارد.', 'warning'); return; }
        const done = () => message('خروجی پنل کپی شد.', 'success');
        const failed = () => message('کپی در این مرورگر ممکن نشد؛ متن را دستی انتخاب کن.', 'warning');
        if (navigator.clipboard?.writeText) navigator.clipboard.writeText(parts.join('\n')).then(done, failed); else failed();
        return;
      }
      if (action === 'clear-output') {
        if (runId) { message('یک اجرا در جریان است؛ پس از پایان آن خروجی را پاک کن.', 'warning'); return; }
        output.textContent = '';
        root.querySelector('[data-ws-errors]').textContent = '';
        root.querySelector('[data-ws-error-panel]').hidden = true;
        root.querySelector('[data-ws-assessment]').hidden = true;
        runProblems = []; renderProblems(); renderPlots({}); showSubPane('result');
        runState.textContent = 'اجرا نشده'; runState.dataset.state = 'idle';
        message('خروجی پنل پاک شد؛ نتیجهٔ اجرا روی سرور تغییری نکرد.', 'info');
      }
      if (action === 'run') await startRun();
      // Evaluation opens its report first: the challenge's criteria are shown
      // before the run, so the learner sees what is about to be checked.
      if (action === 'assess') { openEvaluation(true); return; }
      if (action === 'cancel' && runId) { await request('/workspace/cancel', form({run_id: runId})); await poll(); }
      if (action === 'apply' && result) {
        if (dirty) throw new Error('ابتدا تغییرات را ذخیره کنید؛ خروجی روی نسخه جدید بازنویسی نمی‌شود.');
        await request('/workspace/apply-output', form({run_id: result.local_id})); result = null; await load(true);
      }
      if (action === 'delete') openDeleteDialog();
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
  function hfMetadata(dataset, container, options = {}) {
    const head = hfNode('div', ''); head.className = 'ws-dataset-head';
    const source = hfNode('a', 'شرایط استفاده و منبع'); source.className = 'ws-dataset-source'; source.href = dataset.source; source.target = '_blank'; source.rel = 'noopener noreferrer';
    const title = hfNode('h3', dataset.id); title.dir = 'ltr'; title.className = 'ws-dataset-title';
    head.append(source, title);
    container.append(head);
    if (options.compact) return;
    const described = Boolean(dataset.description);
    const description = hfNode('p', described ? dataset.description : 'توضیحی برای این دیتاست ثبت نشده است.');
    description.className = 'ws-dataset-description';
    // Dataset copy is English in practice, so it reads left to right; the
    // Persian "no description" note, and any Persian description, stays right.
    description.dir = described && !/[؀-ۿݐ-ݿ]/.test(dataset.description) ? 'ltr' : 'rtl';
    container.append(description);
    const metadata = hfNode('div', ''); metadata.className = 'ws-dataset-tags';
    const chip = (text, tone) => { const node = hfNode('span', text); node.className = 'ws-chip' + (tone ? ' ws-chip--' + tone : ''); return node; };
    // Each fact is its own chip, and a fact the record does not carry is left
    // out instead of printed as "unknown".
    const formats = Array.isArray(dataset.formats) ? dataset.formats : [];
    if (formats.length) formats.forEach(format => metadata.append(chip(format)));
    else metadata.append(chip('قالب نامشخص', 'muted'));
    // The server lists a dataset only after reading its real files, so this
    // chip states a checked fact, not a promise. The size is the bytes that can
    // actually be added, not the whole repository, which can be far larger.
    if (dataset.importable_files !== undefined && dataset.importable_files !== null) {
      metadata.append(chip('سازگار با محیط اجرا', 'ok'));
      metadata.append(chip(Number(dataset.importable_files).toLocaleString('fa-IR') + ' فایل قابل‌افزودن'));
      metadata.append(chip('حجم قابل‌افزودن ' + bytesLabel(dataset.importable_bytes ?? 0)));
    } else if (dataset.approximate_bytes !== null && dataset.approximate_bytes !== undefined) metadata.append(chip('حجم ' + bytesLabel(dataset.approximate_bytes)));
    const license = Array.isArray(dataset.license) ? dataset.license.join('، ') : dataset.license;
    metadata.append(chip('مجوز: ' + (license || 'نامشخص'), license ? '' : 'muted'));
    metadata.append(dataset.access === 'public' ? chip('دسترسی آزاد', 'ok') : chip('دسترسی محدود', 'warn'));
    container.append(metadata);
  }
  async function hfShow(id) {
    hfText('در حال بررسی دسترسی، نسخه و فایل‌ها…');
    const data = await request('/workspace/datasets-detail?id=' + project + '&dataset=' + encodeURIComponent(id));
    hfDetail.replaceChildren(); hfDetail.hidden = false; hfMetadata(data, hfDetail, {compact: true});
    const options = hfNode('div', ''); options.className = 'ws-dataset-files';
    data.files.forEach(file => {
      const label = hfNode('label', ''); const input = document.createElement('input'); input.type = 'checkbox'; input.value = file.path;
      const text = hfNode('span', file.path); text.className = 'ws-dataset-file-name'; text.dir = 'ltr';
      const size = hfNode('small', bytesLabel(file.size)); size.className = 'ws-dataset-file-size';
      label.append(input, text, size); options.append(label);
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
    hfDetail.append(add); hfText(data.files.length ? 'فایل‌ها را انتخاب کنید؛ دریافت فقط برای قالب و حجم مجاز فعال است.' : 'این دیتاست از زمان جست‌وجو تغییر کرده و فایل قابل‌افزودنی ندارد؛ دوباره جست‌وجو کن تا فهرست به‌روز شود.');
    // The details open below the list inside one scroll container, so bring them
    // to the reader instead of leaving the new panel under the fold.
    hfDetail.scrollIntoView({block: 'nearest', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth'});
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
        // The imported files are part of the project from now on, so they are
        // added to the tree on screen immediately. A clean editor gets the
        // whole manifest back; a dirty one only receives the new dataset
        // entries, because a full reload would discard what is being typed.
        if (!dirty) await load();
        else {
          await mergeDatasetFiles();
          message('دریافت کامل شد؛ فایل‌های دیتاست در Explorer اضافه شدند و تغییرات ویرایشگر دست‌نخورده ماند.');
        }
      } else hfText(job.error || (job.state === 'cancelled' ? 'دریافت لغو شد.' : 'دریافت ناموفق بود.'));
    } finally { downloading = null; code.readOnly = datasetPaths.has(selected); refreshButtons(); }
  }
  // Adds the dataset files the server now holds to the tree without touching
  // the open buffer: only the read-only dataset paths are replaced.
  async function mergeDatasetFiles() {
    const state = await request('/workspace/data?id=' + project);
    const paths = new Set(Array.isArray(state.dataset_paths) ? state.dataset_paths : []);
    Object.keys(files).forEach(path => { if (datasetPaths.has(path) && !paths.has(path)) delete files[path]; });
    paths.forEach(path => { if (state.files && state.files[path]) files[path] = state.files[path]; });
    datasetPaths = paths;
    renderTree(); renderTabs(); galleryBadges(); refreshButtons();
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
      // The head states the dataset and its outcome; the rest of the card is
      // one fact per line, so a reader can scan a list of imports.
      const head = hfNode('div', ''); head.className = 'ws-dataset-import__head';
      const id = hfNode('strong', job.dataset_id); id.className = 'ws-dataset-import__id'; id.dir = 'ltr';
      const state = hfNode('span', label); state.className = 'ws-dataset-import__state'; state.dataset.state = job.state;
      head.append(id, state); card.append(head);
      const license = Array.isArray(job.metadata.license) ? job.metadata.license.join('، ') : job.metadata.license || 'نامشخص';
      const meta = hfNode('p', 'مجوز: ' + license + ' · ' + job.completed_files.toLocaleString('fa-IR') + ' از ' + job.file_count.toLocaleString('fa-IR') + ' فایل');
      meta.className = 'ws-dataset-import__meta'; card.append(meta);
      const source = hfNode('a', 'منبع دیتاست'); source.className = 'ws-dataset-import__source'; source.href = job.metadata.source; source.target = '_blank'; source.rel = 'noopener noreferrer'; card.append(source);
      if (job.error) { const error = hfNode('p', job.error); error.className = 'ws-dataset-import__error'; card.append(error); }
      if (job.state === 'succeeded') { const path = hfNode('code', job.directory); path.dir = 'ltr'; card.append(path); }
      if (job.state === 'downloading') {
        const actions = hfNode('div', ''); actions.className = 'ws-dataset-import__actions';
        const resume = hfNode('button', downloading === job.id ? 'در حال دریافت…' : 'ادامه دریافت / بررسی وضعیت'); resume.type = 'button'; resume.disabled = downloading !== null;
        resume.addEventListener('click', () => { if (busy || !ready) { hfText('ابتدا عملیات میزکار را پایان دهید.'); return; } hfContinue(job).then(hfRefresh).catch(error => hfText(error.message)); });
        const cancel = hfNode('button', 'لغو دریافت'); cancel.type = 'button';
        cancel.addEventListener('click', async () => { cancel.disabled = true; try { await request('/workspace/datasets-cancel', form({import_id: job.id})); await hfRefresh(); hfText('درخواست لغو ثبت شد.'); } catch (error) { hfText(error.message); cancel.disabled = false; } });
        resume.className = 'btn btn-outline'; cancel.className = 'btn btn-outline'; actions.append(resume, cancel); card.append(actions);
      }
      hfImports.append(card);
    });
  }
  // One search routine serves both the button and typing. A sequence number
  // stops a slow answer from replacing the results of a newer query, because
  // live search can have two requests in flight at once.
  let searchSeq = 0, searchTimer = 0, hfNext = null, hfSeen = new Set();
  const hfMore = root.querySelector('[data-hf-more]');
  function hfCard(dataset) {
    const card = hfNode('article', ''); hfMetadata(dataset, card);
    const inspect = hfNode('button', 'بررسی فایل‌ها'); inspect.className = 'btn btn-outline'; inspect.type = 'button';
    inspect.addEventListener('click', async () => {
      hfResults.querySelectorAll('article[aria-current]').forEach(other => other.removeAttribute('aria-current'));
      card.setAttribute('aria-current', 'true');
      inspect.disabled = true; try { await hfShow(dataset.id); } catch (error) { hfText(error.message); } finally { inspect.disabled = false; }
    });
    // The whole card is the target, so choosing a dataset never depends on
    // hitting a small button; links inside it keep their own behaviour.
    card.addEventListener('click', event => {
      if (event.target.closest('a, button, input, label')) return;
      inspect.click();
    });
    card.append(inspect);
    return card;
  }
  async function hfSearch(query, options = {}) {
    // "More results" asks for the next page of the same query and appends it;
    // anything else starts a new query from the top.
    const append = Boolean(options.append);
    const offset = append ? hfNext : 0;
    if (append && (offset === null || offset === undefined)) return;
    const seq = ++searchSeq;
    if (!append) { hfSeen = new Set(); hfNext = null; if (hfMore) hfMore.hidden = true; }
    else if (hfMore) hfMore.disabled = true;
    hfResults.setAttribute('aria-busy', 'true'); hfText(append ? 'در حال خواندن نتایج بیشتر…' : 'در حال جست‌وجوی منابع عمومی…');
    try {
      const data = await request('/workspace/datasets-search?id=' + project + '&q=' + encodeURIComponent(query) + '&offset=' + (offset || 0));
      if (seq !== searchSeq) return;
      if (!append) { hfResults.replaceChildren(); hfDetail.hidden = true; }
      // A page is appended by id, so a record the Hub returns twice across two
      // pages is shown once.
      const fresh = (data.datasets || []).filter(dataset => dataset && dataset.id && !hfSeen.has(dataset.id));
      fresh.forEach(dataset => { hfSeen.add(dataset.id); hfResults.append(hfCard(dataset)); });
      hfNext = data.next === null || data.next === undefined ? null : Number(data.next);
      if (hfMore) { hfMore.hidden = hfNext === null; hfMore.disabled = false; }
      if (!append && !fresh.length) { const empty = hfNode('p', 'نتیجه‌ای پیدا نشد؛ یک نام کوتاه‌تر یا موضوع دیگری را امتحان کن.'); empty.className = 'ws-dataset-empty'; hfResults.append(empty); }
      hfText(hfSeen.size
        ? fa(hfSeen.size) + ' دیتاست پیدا شد' + (hfNext === null ? '' : '؛ نتایج بیشتری هم هست') + '. برای انتخاب فایل‌ها، جزئیات را بررسی کن.'
        : 'دیتاست عمومی سازگار با جست‌وجو پیدا نشد.');
    } catch (error) { if (seq === searchSeq) hfText(error.message); }
    finally { if (seq === searchSeq) { hfResults.setAttribute('aria-busy', 'false'); if (hfMore && !hfMore.hidden) hfMore.disabled = false; } }
  }
  if (hfMore) hfMore.addEventListener('click', () => {
    const input = root.querySelector('[data-hf-query]');
    const query = input ? input.value.trim() : '';
    if (query.length >= 2) hfSearch(query, {append: true});
  });
  const hfClear = root.querySelector('[data-hf-clear]');
  const HF_HINT = 'نام یا موضوع دیتاست را جست‌وجو کن؛ قبل از دریافت می‌توانی فایل‌ها و مجوز را بررسی کنی.';
  // Clearing is its own action, not an empty keystroke: the query, the results
  // and the message all go back to the state the panel opened in, and a search
  // that was still in flight is dropped instead of repainting the list.
  function hfReset() {
    clearTimeout(searchTimer);
    searchSeq += 1;
    hfNext = null; hfSeen = new Set();
    if (hfMore) { hfMore.hidden = true; hfMore.disabled = false; }
    const input = root.querySelector('[data-hf-query]');
    if (input) input.value = '';
    if (hfResults) { hfResults.replaceChildren(); hfResults.setAttribute('aria-busy', 'false'); }
    if (hfDetail) { hfDetail.hidden = true; hfDetail.replaceChildren(); }
    if (hfClear) hfClear.hidden = true;
    hfText(HF_HINT);
  }
  if (hfClear) hfClear.addEventListener('click', () => { hfReset(); root.querySelector('[data-hf-query]')?.focus(); });
  root.querySelector('[data-hf-search]').addEventListener('submit', event => {
    event.preventDefault();
    clearTimeout(searchTimer);
    const query = root.querySelector('[data-hf-query]').value.trim();
    if (query.length >= 2) hfSearch(query);
  });
  // Typing is the search: after a short pause the list updates on its own, and
  // the button stays as an explicit way to repeat the same query. Emptying the
  // field is the clear action, so a query that is no longer in the box never
  // leaves its results behind to read as matches for nothing.
  root.querySelector('[data-hf-query]').addEventListener('input', event => {
    clearTimeout(searchTimer);
    const query = event.currentTarget.value.trim();
    if (hfClear) hfClear.hidden = query === '';
    if (query.length < 2) { if (query === '') hfReset(); return; }
    searchTimer = setTimeout(() => hfSearch(query), 400);
  });
  root.querySelector('[data-hf-refresh]').addEventListener('click', () => hfRefresh().catch(error => hfText(error.message)));
  hfRefresh().catch(error => hfText(error.message));
  /* History has two views: the commits a user registered, and every version the
     engine stored. They are two answers to different questions, so the panel
     switches between them instead of mixing them into one list. */
  const historyBody = root.querySelector('[data-ws-versions-body]');
  const commitsBox = root.querySelector('[data-ws-history-commits]');
  const historyTabs = Array.from(root.querySelectorAll('[data-ws-history-tab]'));
  const historyTabsRow = root.querySelector('.ws-history-tabs');
  let historyView = 'commits', versionsBodyOpen = false;
  const historyStamp = value => {
    const date = new Date(String(value).replace(' ', 'T') + 'Z');
    return Number.isNaN(date.getTime()) ? String(value) : date.toLocaleString('fa-IR', {dateStyle: 'medium', timeStyle: 'short'});
  };
  // One place decides which view is visible, so a list finishing its load can
  // never reveal itself under the other tab.
  function renderHistoryView() {
    historyTabs.forEach(tab => {
      const on = tab.dataset.wsHistoryTab === historyView;
      tab.setAttribute('aria-selected', String(on));
      tab.tabIndex = on ? 0 : -1;
    });
    if (commitsBox) commitsBox.hidden = historyView !== 'commits';
    if (historyBody) historyBody.hidden = !(versionsBodyOpen && historyView === 'versions');
    if (historyView === 'commits' && commitsRefresh) commitsRefresh();
    else if (historyView === 'versions' && versionsRefresh) versionsRefresh();
  }
  function setVersionsBodyOpen(open) {
    versionsBodyOpen = open;
    if (historyBody) historyBody.hidden = !(open && historyView === 'versions');
  }
  // One lock notice serves both views, so a free account reads the same
  // explanation whichever tab it opens first. The tabs go with it: a tab whose
  // only content is the same notice is a dead end, not a choice.
  const historyLockedBox = root.querySelector('[data-ws-versions-locked]');
  const historyRefresh = root.querySelector('[data-ws-versions-refresh]');
  const LOCK_ICON = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><rect x="4.5" y="10.5" width="15" height="10" rx="2.5"/><path d="M8 10.5V7.6a4 4 0 0 1 8 0v2.9"/></svg>';
  function showHistoryLocked() {
    if (!historyLockedBox) return;
    if (historyTabsRow) historyTabsRow.hidden = true;
    if (historyRefresh) historyRefresh.hidden = true;
    if (historyLockedBox.dataset.state === 'locked') return;
    historyLockedBox.dataset.state = 'locked';
    historyLockedBox.replaceChildren();
    const box = document.createElement('div'); box.className = 'ws-versions-lock';
    const icon = document.createElement('span'); icon.className = 'ws-versions-lock__icon'; icon.setAttribute('aria-hidden', 'true');
    icon.innerHTML = LOCK_ICON;
    const body = document.createElement('div'); body.className = 'ws-versions-lock__body';
    const plan = document.createElement('span'); plan.className = 'ws-versions-lock__plan'; plan.textContent = 'ویژگی پلن پرو';
    const title = document.createElement('h3');
    title.textContent = 'تاریخچهٔ نسخه‌ها در پلن فعلی در دسترس نیست';
    const text = document.createElement('p');
    text.textContent = 'با پلن پرو هر کامیت به‌صورت یک Snapshot تغییرناپذیر نگه داشته می‌شود؛ می‌توانی نسخه‌ها را ببینی، دو کامیت را با هم مقایسه کنی و سلامت هر Snapshot را بررسی کنی.';
    const list = document.createElement('ul');
    ['فهرست کامل کامیت‌ها و نسخه‌های پروژه', 'مقایسهٔ خط‌به‌خط دو کامیت', 'بررسی سلامت Snapshot هر کامیت'].forEach(item => {
      const li = document.createElement('li'); li.textContent = item; list.append(li);
    });
    const link = document.createElement('a'); link.href = '/courses#plans';
    link.className = 'ws-tool ws-tool--primary ws-versions-lock__cta';
    link.textContent = 'مشاهدهٔ پلن‌ها و ارتقا';
    body.append(plan, title, text, list, link);
    box.append(icon, body); historyLockedBox.append(box); historyLockedBox.hidden = false;
  }
  // A plan that does have history must get its tabs back: the same notice is
  // shown for a refusal that arrives before the project payload does.
  function hideHistoryLocked() {
    if (!historyLockedBox || historyLockedBox.hidden) return;
    historyLockedBox.hidden = true; historyLockedBox.dataset.state = '';
    historyLockedBox.replaceChildren();
    if (historyTabsRow) historyTabsRow.hidden = false;
    if (historyRefresh) historyRefresh.hidden = false;
  }
  historyTabs.forEach((tab, index) => {
    tab.addEventListener('click', () => { historyView = tab.dataset.wsHistoryTab; renderHistoryView(); });
    // Arrow keys move between tabs, as the rest of the panel's tabs do.
    tab.addEventListener('keydown', event => {
      if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
      event.preventDefault();
      const next = historyTabs[(index + (event.key === 'ArrowRight' ? 1 : historyTabs.length - 1)) % historyTabs.length];
      next.focus(); historyView = next.dataset.wsHistoryTab; renderHistoryView();
    });
  });
  renderHistoryView();
  /* Commit history. The list is commits only, newest first, one page at a time;
     the detail view is built from what the server verified, never from a guess
     in the browser. */
  (() => {
    if (!commitsBox) return;
    const statusNode = commitsBox.querySelector('[data-ws-commits-status]');
    const body = commitsBox.querySelector('[data-ws-commits-body]');
    const list = commitsBox.querySelector('[data-ws-commit-list]');
    const more = commitsBox.querySelector('[data-ws-commits-more]');
    const detail = commitsBox.querySelector('[data-ws-commit-detail]');
    const title = commitsBox.querySelector('[data-ws-commit-title]');
    const badge = commitsBox.querySelector('[data-ws-commit-badge]');
    const facts = commitsBox.querySelector('[data-ws-commit-facts]');
    const snapshotNode = commitsBox.querySelector('[data-ws-commit-snapshot]');
    const entriesTitle = commitsBox.querySelector('[data-ws-commit-entries-title]');
    const entries = commitsBox.querySelector('[data-ws-commit-entries]');
    // The detail's two actions are part of the panel's markup, so they exist
    // even before the first commit is opened.
    const detailBack = detail.querySelector('[data-ws-commit-back]');
    const detailCompare = detail.querySelector('[data-ws-commit-compare]');
    const detailRestore = detail.querySelector('[data-ws-commit-restore]');
    const restoreNote = detail.querySelector('[data-ws-commit-restore-note]');
    // The confirmation dialog is part of the versions panel, beside the commit
    // list rather than inside it, so it is reached from the editor root.
    const restoreDialog = root.querySelector('[data-ws-commit-restore-dialog]');
    const restoreFacts = restoreDialog ? restoreDialog.querySelector('[data-ws-commit-restore-facts]') : null;
    const restorePlanBox = restoreDialog ? restoreDialog.querySelector('[data-ws-commit-restore-plan]') : null;
    const restoreResult = restoreDialog ? restoreDialog.querySelector('[data-ws-commit-restore-result]') : null;
    const restoreConfirm = restoreDialog ? restoreDialog.querySelector('[data-ws-commit-restore-confirm]') : null;
    const restoreCancel = restoreDialog ? restoreDialog.querySelector('[data-ws-commit-restore-cancel]') : null;
    const PAGE = 20;
    let next = null, loading = false, loaded = false, current = null, queued = false;
    const setStatus = (text, state) => {
      statusNode.textContent = text;
      statusNode.hidden = text === '';
      if (state) statusNode.dataset.state = state; else delete statusNode.dataset.state;
    };
    const setBody = open => { body.hidden = !open; };
    const empty = (message, hint) => {
      const item = document.createElement('li'); item.className = 'ws-timeline-empty';
      const title = document.createElement('strong'); title.textContent = message;
      item.append(title);
      if (hint) { const note = document.createElement('span'); note.textContent = hint; item.append(note); }
      list.append(item);
    };
    // A plan without history has no commits either: the same policy the version
    // view reads decides it, and the server refuses the request regardless.
    const locked = () => Boolean(versionPolicy && versionPolicy.enabled === false && versionPolicy.plan !== 'pro');
    function renderCommit(commit) {
      const item = document.createElement('li'); item.className = 'ws-commit-item';
      const button = document.createElement('button'); button.type = 'button'; button.className = 'ws-commit-button';
      button.setAttribute('aria-pressed', 'false');
      const main = document.createElement('span'); main.className = 'ws-commit-main';
      const message = document.createElement('span'); message.className = 'ws-commit-message'; message.dir = 'auto'; message.textContent = commit.message;
      const meta = document.createElement('span'); meta.className = 'ws-commit-meta';
      const time = document.createElement('time'); time.dateTime = String(commit.created_at).replace(' ', 'T') + 'Z'; time.textContent = historyStamp(commit.created_at);
      const author = document.createElement('span'); author.textContent = commit.author;
      const ref = document.createElement('span'); ref.className = 'ws-commit-ref'; ref.dir = 'ltr'; ref.textContent = commit.reference;
      meta.append(time, author, ref);
      main.append(message, meta);
      // A row opens the detail beside it, so it says so before it is pressed.
      const chevron = document.createElement('span'); chevron.className = 'ws-commit-chevron'; chevron.setAttribute('aria-hidden', 'true'); chevron.textContent = '‹';
      button.append(main, chevron);
      button.dataset.wsCommitId = String(commit.id);
      button.addEventListener('click', () => openCommit(commit, button));
      item.append(button); list.append(item);
      commits.set(commit.id, commit);
    }
    // Two quick clicks must not let the slower answer paint over the newer one.
    let detailToken = 0;
    async function openCommit(commit, button) {
      const token = ++detailToken;
      list.querySelectorAll('button[aria-pressed=true]').forEach(node => node.setAttribute('aria-pressed', 'false'));
      button.setAttribute('aria-pressed', 'true');
      detail.hidden = false;
      title.textContent = commit.message;
      badge.textContent = ''; delete badge.dataset.current;
      // Restoring is offered only once the server has confirmed this commit,
      // its snapshot and the plan for this account.
      detailRestore.disabled = true; restoreNote.textContent = '';
      facts.replaceChildren(); entries.replaceChildren(); entriesTitle.hidden = true;
      snapshotNode.dataset.state = 'loading'; snapshotNode.textContent = 'در حال بررسی Snapshot این کامیت…';
      try {
        const data = await request('/workspace/commit-detail?id=' + project + '&commit=' + commit.id);
        if (token !== detailToken) return;
        current = data;
        title.textContent = data.message;
        // Content that equals this commit because it was restored from it is
        // said so; the commit row itself never becomes the live state.
        badge.textContent = data.current ? (data.restored ? 'بازیابی‌شده از این کامیت' : 'وضعیت فعلی') : 'کامیت قبلی';
        badge.dataset.current = String(!!data.current);
        const fact = (label, value, ltr) => {
          const dt = document.createElement('dt'); dt.textContent = label;
          const dd = document.createElement('dd'); dd.textContent = value; if (ltr) dd.dir = 'ltr';
          facts.append(dt, dd);
        };
        fact('زمان ثبت', historyStamp(data.created_at));
        fact('ثبت‌کننده', data.author);
        fact('شناسهٔ کامیت', data.reference, true);
        fact('نسخهٔ پروژه', termNum(data.revision));
        fact('محتوا', termNum(data.summary.files) + ' فایل و ' + termNum(data.summary.folders) + ' پوشه');
        fact('حجم', termNum(data.summary.bytes) + ' بایت');
        // The status is the verification result the server actually ran, not a
        // promise the browser makes.
        snapshotNode.dataset.state = data.snapshot.ok ? 'ok' : 'error';
        snapshotNode.textContent = data.snapshot.ok
          ? 'Snapshot این کامیت تأیید شد؛ محتوای ثبت‌شده در دسترس و بدون تغییر است.'
          : 'Snapshot این کامیت در دسترس یا تأییدشده نیست؛ محتوای آن در این نمایش خوانده نمی‌شود.';
        entriesTitle.hidden = !data.entries.length;
        data.entries.forEach(entry => {
          const row = document.createElement('li'); row.className = 'ws-commit-entry';
          const path = document.createElement('span'); path.dir = 'ltr'; path.textContent = entry.path;
          const size = document.createElement('small');
          size.textContent = entry.kind === 'directory' ? 'پوشه' : termNum(entry.bytes) + ' بایت';
          row.append(path, size); entries.append(row);
        });
        if (data.summary.shown < data.summary.total) {
          const note = document.createElement('li'); note.className = 'ws-commit-entry ws-commit-entry--note';
          note.textContent = 'فقط ' + termNum(data.summary.shown) + ' مورد از ' + termNum(data.summary.total) + ' مورد این Snapshot نمایش داده شد.';
          entries.append(note);
        }
        refreshRestore();
      } catch (error) {
        if (token !== detailToken) return;
        current = null;
        title.textContent = 'خواندن کامیت ممکن نشد';
        snapshotNode.dataset.state = 'error'; snapshotNode.textContent = error.message;
        refreshRestore();
      }
    }
    async function loadCommits(reset) {
      if (locked()) return;
      // A request is already in flight: remember that the list must be rebuilt
      // once it lands instead of starting a second overlapping one.
      if (loading) { queued = true; return; }
      loading = true; more.disabled = true;
      setStatus('', 'loading');
      if (reset) { next = null; list.replaceChildren(); detail.hidden = true; current = null; }
      try {
        const data = await request('/workspace/commits?id=' + project + '&limit=' + PAGE + (reset || next === null ? '' : '&before=' + next));
        if (reset) { list.replaceChildren(); detail.hidden = true; current = null; }
        const commits = data.commits || [];
        commits.forEach(renderCommit);
        next = data.next;
        more.hidden = next === null;
        hideHistoryLocked();
        setBody(true);
        if (!list.children.length) empty('هنوز کامیتی ثبت نشده است', 'با دکمهٔ «کامیت» در نوار ویرایشگر، وضعیت فعلی پروژه را به‌صورت یک کامیت ثبت کن.');
        else setStatus(data.total ? termNum(data.total) + ' کامیت برای این پروژه ثبت شده است.' : '', null);
        loaded = true;
        refreshCompareOptions();
      } catch (error) {
        // The plan can be discovered only here when the panel opens before the
        // project payload arrives; a refusal is the same lock, not an error.
        if (error.status === 403) { showHistoryLocked(); setStatus('', null); setBody(false); compareBox.hidden = true; return; }
        setStatus(error.message, 'error');
        setBody(false);
      } finally {
        loading = false; more.disabled = false;
        if (queued) { queued = false; loadCommits(true); }
      }
    }
    more.addEventListener('click', () => loadCommits(false));
    commitsRefresh = () => {
      if (locked()) { showHistoryLocked(); setStatus('', null); setBody(false); return; }
      if (!loaded) loadCommits(true);
    };
    // The panel's own refresh button asks the visible view to reload; on the
    // commits tab that means the list, whether or not it was already loaded.
    commitsReload = () => { if (!locked()) loadCommits(true); };
    // A new commit is the newest row, so the cached pages are no longer the
    // list the reader would get.
    commitsInvalidate = () => {
      loaded = false;
      if (commitsBox && !commitsBox.hidden) loadCommits(true);
    };
    /* Comparing two commits. The selects mirror the commits the list has
       loaded; the server validates both ids, the plan and the snapshot
       integrity, so nothing here is treated as authorization. */
    const compareBox = commitsBox.querySelector('[data-ws-compare]');
    const cmpFrom = compareBox.querySelector('[data-ws-compare-from]');
    const cmpTo = compareBox.querySelector('[data-ws-compare-to]');
    const cmpSwap = compareBox.querySelector('[data-ws-compare-swap]');
    const cmpGo = compareBox.querySelector('[data-ws-compare-go]');
    const cmpHint = compareBox.querySelector('[data-ws-compare-hint]');
    const cmpResult = compareBox.querySelector('[data-ws-compare-result]');
    const cmpVersus = compareBox.querySelector('[data-ws-compare-versus]');
    const cmpSummary = compareBox.querySelector('[data-ws-compare-summary]');
    const cmpFilters = compareBox.querySelector('[data-ws-compare-filters]');
    const cmpFiles = compareBox.querySelector('[data-ws-compare-files]');
    const cmpNote = compareBox.querySelector('[data-ws-compare-note]');
    const cmpFileTitle = compareBox.querySelector('[data-ws-compare-file-title]');
    const cmpFileTag = compareBox.querySelector('[data-ws-compare-file-tag]');
    const cmpFileStatus = compareBox.querySelector('[data-ws-compare-file-status]');
    const cmpDiff = compareBox.querySelector('[data-ws-compare-diff]');
    // Commits the list has shown so far, newest first, by id.
    const commits = new Map();
    const changeLabels = {added:'افزوده', modified:'تغییر یافته', deleted:'حذف شده', renamed:'تغییر نام', unchanged:'بدون تغییر'};
    const changeFilters = [['all','همه'], ['added','افزوده'], ['modified','تغییر یافته'], ['deleted','حذف شده'], ['renamed','تغییر نام']];
    let cmpData = null, cmpFilter = 'all', cmpPath = null, cmpToken = 0, cmpBusy = false, cmpError = '';
    // The shared dropdown mirrors the native select on its change event, so a
    // value set by script has to announce itself. The flag keeps that echo from
    // being read as a choice the reader just made.
    let cmpSyncing = false;
    function setCompareValue(select, value) {
      if (select.value === value) return;
      select.value = value;
      cmpSyncing = true;
      try { select.dispatchEvent(new Event('change', {bubbles: true})); } finally { cmpSyncing = false; }
    }
    const tagFor = status => {
      const tag = document.createElement('span');
      tag.className = 'ws-change-tag'; tag.dataset.status = status;
      tag.textContent = changeLabels[status] ?? status;
      return tag;
    };
    function fillCompareSelect(select, wanted) {
      select.replaceChildren();
      const placeholder = document.createElement('option');
      placeholder.value = ''; placeholder.textContent = 'انتخاب کامیت…';
      select.append(placeholder);
      commits.forEach(commit => {
        const option = document.createElement('option');
        option.value = String(commit.id);
        option.textContent = commit.message + ' · ' + commit.reference;
        select.append(option);
      });
      if (wanted !== '' && commits.has(Number(wanted))) select.value = wanted;
    }
    function refreshCompareGo() {
      const from = cmpFrom.value, to = cmpTo.value;
      cmpGo.disabled = cmpBusy || from === '' || to === '' || from === to;
      if (cmpBusy) cmpHint.textContent = 'در حال مقایسه…';
      // A refusal stays on screen until the reader changes the selection; a
      // hint that wiped it would hide why nothing happened.
      else if (cmpError) cmpHint.textContent = cmpError;
      else if (commits.size < 2) cmpHint.textContent = 'برای مقایسه به دست‌کم دو کامیت نیاز است.';
      else if (from !== '' && to !== '' && from === to) cmpHint.textContent = 'برای مقایسه دو کامیت متفاوت را انتخاب کنید.';
      else if (from === '' || to === '') cmpHint.textContent = 'دو کامیت متفاوت را انتخاب کنید.';
      else cmpHint.textContent = '';
    }
    // The newest pair is the most likely first question, so it is preselected
    // once; after that the reader's own choice is kept.
    function refreshCompareOptions() {
      const first = commits.size > 0 && cmpFrom.value === '' && cmpTo.value === '';
      fillCompareSelect(cmpFrom, cmpFrom.value);
      fillCompareSelect(cmpTo, cmpTo.value);
      if (first) {
        const ids = Array.from(commits.keys());
        setCompareValue(cmpTo, String(ids[0]));
        if (ids.length > 1) setCompareValue(cmpFrom, String(ids[1]));
      }
      if (detailCompare) detailCompare.disabled = commits.size < 2;
      refreshCompareGo();
    }
    function renderCompareFilters() {
      const hadFocus = cmpFilters.contains(document.activeElement);
      cmpFilters.replaceChildren();
      changeFilters.forEach(([key, label]) => {
        const count = key === 'all' ? cmpData.summary.total : (cmpData.summary[key] ?? 0);
        const button = document.createElement('button');
        button.type = 'button'; button.className = 'ws-compare__filter';
        button.setAttribute('aria-pressed', String(cmpFilter === key));
        button.textContent = label + ' ' + termNum(count);
        button.addEventListener('click', () => { cmpFilter = key; renderCompareFilters(); renderCompareFiles(); });
        cmpFilters.append(button);
      });
      // The row is rebuilt on every choice, so focus is put back on the choice
      // instead of being dropped on the body.
      if (hadFocus) { const on = cmpFilters.querySelector('[aria-pressed=true]'); if (on) on.focus(); }
    }
    function renderCompareFiles() {
      const hadFocus = cmpFiles.contains(document.activeElement);
      cmpFiles.replaceChildren();
      const files = (cmpData.files || []).filter(file => cmpFilter === 'all' || file.status === cmpFilter);
      if (!files.length) {
        const item = document.createElement('li'); item.className = 'ws-change-empty';
        item.textContent = cmpData.identical ? 'این دو کامیت محتوای یکسانی دارند.' : 'موردی در این دسته نیست.';
        cmpFiles.append(item); return;
      }
      files.forEach(file => {
        const item = document.createElement('li'); item.className = 'ws-change-item';
        const button = document.createElement('button');
        button.type = 'button'; button.className = 'ws-change-button';
        button.setAttribute('aria-pressed', String(file.path === cmpPath));
        const head = document.createElement('span'); head.className = 'ws-change-head';
        const path = document.createElement('span'); path.className = 'ws-change-path'; path.dir = 'ltr'; path.textContent = file.path;
        head.append(path, tagFor(file.status));
        button.append(head);
        if (file.from_path) {
          const from = document.createElement('span'); from.className = 'ws-change-from';
          from.textContent = 'از ' + file.from_path; from.dir = 'auto';
          button.append(from);
        }
        const size = document.createElement('span'); size.className = 'ws-change-size';
        if (file.status === 'added') size.textContent = termNum(file.to_bytes) + ' بایت';
        else if (file.status === 'deleted') size.textContent = termNum(file.from_bytes) + ' بایت';
        else if (file.from_bytes === file.to_bytes) size.textContent = termNum(file.to_bytes) + ' بایت';
        else size.textContent = termNum(file.from_bytes) + ' ← ' + termNum(file.to_bytes) + ' بایت';
        button.append(size);
        button.addEventListener('click', () => openCompareDiff(file));
        item.append(button); cmpFiles.append(item);
      });
      if (hadFocus) { const on = cmpFiles.querySelector('[aria-pressed=true]'); if (on) on.focus(); }
    }
    function renderCompareSummary() {
      cmpVersus.replaceChildren();
      // Which side is the older state is a fact of the data, not of the order
      // the two were chosen in, so the reader is told rather than left to guess.
      const fromSeq = Number(cmpData.from.seq), toSeq = Number(cmpData.to.seq);
      const orderOf = (seq, other) => {
        if (!Number.isFinite(seq) || !Number.isFinite(other) || seq === other) return null;
        return seq < other ? 'older' : 'newer';
      };
      const side = (label, commit, order) => {
        const box = document.createElement('span'); box.className = 'ws-compare__side';
        if (order) box.dataset.order = order;
        const name = document.createElement('span'); name.className = 'ws-compare__name'; name.textContent = label + ': ' + commit.message;
        const ref = document.createElement('span'); ref.className = 'ws-commit-ref'; ref.dir = 'ltr'; ref.textContent = commit.reference;
        box.append(name, ref);
        if (order) {
          const tag = document.createElement('span'); tag.className = 'ws-compare__order';
          tag.textContent = order === 'older' ? 'قدیمی‌تر' : 'جدیدتر';
          box.append(tag);
        }
        return box;
      };
      const versus = document.createElement('span'); versus.className = 'ws-compare__versus-word'; versus.textContent = 'در برابر';
      cmpVersus.append(side('پایه', cmpData.from, orderOf(fromSeq, toSeq)), versus, side('مقابل', cmpData.to, orderOf(toSeq, fromSeq)));
      cmpSummary.replaceChildren();
      if (cmpData.identical) {
        const same = document.createElement('p'); same.className = 'ws-compare__same';
        same.textContent = 'این دو کامیت محتوای یکسانی دارند؛ هیچ فایلی تغییر نکرده است.';
        cmpSummary.append(same);
      }
      changeFilters.slice(1).forEach(([key, label]) => {
        if (!cmpData.summary[key]) return;
        const chip = document.createElement('span'); chip.className = 'ws-compare__count'; chip.dataset.status = key;
        chip.textContent = label + ' ' + termNum(cmpData.summary[key]);
        cmpSummary.append(chip);
      });
      const dirs = cmpData.directories || {};
      if (dirs.added || dirs.deleted) {
        const note = document.createElement('span'); note.className = 'ws-compare__count';
        note.textContent = 'پوشه‌ها: ' + termNum(dirs.added) + ' افزوده، ' + termNum(dirs.deleted) + ' حذف‌شده';
        cmpSummary.append(note);
      }
      cmpNote.hidden = !cmpData.truncated;
      if (cmpData.truncated) cmpNote.textContent = 'فقط ' + termNum(cmpData.files.length) + ' مورد از ' + termNum(cmpData.total) + ' مورد نمایش داده شد؛ تغییرات پیش از فایل‌های بدون تغییر فهرست شده‌اند.';
    }
    function resetCompareDiff() {
      cmpToken++;
      cmpPath = null;
      cmpFileTitle.textContent = 'تفاوت فایل';
      cmpFileTitle.removeAttribute('dir');
      cmpFileTag.hidden = true; delete cmpFileTag.dataset.status;
      cmpFileStatus.textContent = '';
      cmpDiff.hidden = true; cmpDiff.replaceChildren();
    }
    function renderCompareDiff(data) {
      cmpFileStatus.textContent = '';
      cmpFileTag.hidden = false; cmpFileTag.dataset.status = data.status; cmpFileTag.textContent = changeLabels[data.status] ?? data.status;
      if (!data.available) {
        const reasons = {
          binary: 'این فایل دادهٔ دودویی است؛ محتوای آن هرگز به‌صورت متن مقایسه نمی‌شود.',
          too_large: 'حجم این فایل از سقف مقایسهٔ خط‌به‌خط بیشتر است؛ فقط مشخصات تغییر نمایش داده می‌شود.',
          unavailable: 'محتوای این فایل در دسترس یا تأییدشده نیست؛ تفاوت آن نمایش داده نمی‌شود.',
          unchanged: 'محتوای این فایل تغییری نکرده است.'
        };
        cmpFileStatus.textContent = reasons[data.reason] ?? 'تفاوت این فایل در دسترس نیست.';
        cmpDiff.hidden = true; cmpDiff.replaceChildren();
        return;
      }
      if (data.reason === 'unchanged' || !data.lines.length) {
        cmpFileStatus.textContent = data.reason === 'unchanged' ? 'محتوای این فایل تغییری نکرده است.' : 'تفاوتی برای نمایش نیست.';
        cmpDiff.hidden = true; cmpDiff.replaceChildren();
        return;
      }
      const notes = [];
      if (data.whitespace_only) notes.push('تنها تفاوت این دو نسخه در فاصله یا پایان خط است.');
      if (data.approximate) notes.push('تفاوت این فایل تقریبی است؛ برای محدود ماندن مقایسه، تغییرات میانی یک‌جا نشان داده شده‌اند.');
      if (data.truncated) notes.push('فقط بخشی از تفاوت‌ها نمایش داده شد.');
      if (notes.length) cmpFileStatus.textContent = notes.join(' ');
      const list = document.createElement('ol'); list.className = 'ws-diff-lines';
      data.lines.forEach(line => {
        const item = document.createElement('li'); item.className = 'ws-diff-line'; item.dataset.type = line.type;
        const oldNo = document.createElement('span'); oldNo.className = 'ws-diff-gutter'; oldNo.setAttribute('aria-hidden', 'true');
        oldNo.textContent = line.a === null ? '' : termNum(line.a);
        const newNo = document.createElement('span'); newNo.className = 'ws-diff-gutter'; newNo.setAttribute('aria-hidden', 'true');
        newNo.textContent = line.b === null ? '' : termNum(line.b);
        const sign = document.createElement('span'); sign.className = 'ws-diff-sign'; sign.setAttribute('aria-hidden', 'true');
        sign.textContent = line.type === 'add' ? '+' : line.type === 'remove' ? '−' : ' ';
        const spoken = document.createElement('span'); spoken.className = 'ws-diff-sr';
        spoken.textContent = line.type === 'add' ? 'افزوده: ' : line.type === 'remove' ? 'حذف‌شده: ' : 'بدون تغییر: ';
        const text = document.createElement('code'); text.className = 'ws-diff-text';
        text.textContent = line.text === '' ? ' ' : line.text;
        item.append(oldNo, newNo, sign, spoken, text);
        list.append(item);
      });
      cmpDiff.replaceChildren(list); cmpDiff.hidden = false;
    }
    async function openCompareDiff(file) {
      if (!cmpData) return;
      const token = ++cmpToken;
      cmpPath = file.path;
      renderCompareFiles();
      cmpFileTitle.dir = 'ltr';
      cmpFileTitle.textContent = file.from_path ? file.from_path + ' → ' + file.path : file.path;
      cmpFileTag.hidden = false; cmpFileTag.dataset.status = file.status; cmpFileTag.textContent = changeLabels[file.status] ?? file.status;
      cmpFileStatus.textContent = 'در حال خواندن تفاوت…';
      cmpDiff.hidden = true; cmpDiff.replaceChildren();
      try {
        const data = await request('/workspace/compare-diff?id=' + project + '&from=' + cmpData.from.id + '&to=' + cmpData.to.id + '&path=' + encodeURIComponent(file.path));
        if (token !== cmpToken) return;
        renderCompareDiff(data);
      } catch (error) {
        if (token !== cmpToken) return;
        cmpFileStatus.textContent = error.message;
      }
    }
    async function runCompare() {
      const from = Number(cmpFrom.value), to = Number(cmpTo.value);
      if (!from || !to || from === to || cmpBusy) return;
      cmpBusy = true; cmpError = ''; refreshCompareGo();
      cmpGo.setAttribute('aria-busy', 'true'); cmpGo.textContent = 'در حال مقایسه…';
      try {
        const data = await request('/workspace/compare?id=' + project + '&from=' + from + '&to=' + to);
        cmpData = data; cmpFilter = 'all';
        resetCompareDiff();
        cmpResult.hidden = false;
        renderCompareSummary();
        renderCompareFilters();
        renderCompareFiles();
        const firstChange = (data.files || []).find(file => file.status !== 'unchanged');
        if (firstChange) openCompareDiff(firstChange);
      } catch (error) {
        cmpData = null; cmpResult.hidden = true; cmpError = error.message;
        return;
      } finally {
        cmpBusy = false;
        cmpGo.removeAttribute('aria-busy'); cmpGo.textContent = 'مقایسه';
        refreshCompareGo();
      }
    }
    cmpFrom.addEventListener('change', () => { if (cmpSyncing) return; cmpError = ''; cmpResult.hidden = true; refreshCompareGo(); });
    cmpTo.addEventListener('change', () => { if (cmpSyncing) return; cmpError = ''; cmpResult.hidden = true; refreshCompareGo(); });
    cmpSwap.addEventListener('click', () => {
      const from = cmpFrom.value;
      setCompareValue(cmpFrom, cmpTo.value);
      setCompareValue(cmpTo, from);
      cmpError = ''; cmpResult.hidden = true; refreshCompareGo();
      const trigger = cmpFrom.closest('.nv-select');
      (trigger ? trigger.querySelector('.nv-select__trigger') : cmpFrom).focus();
    });
    cmpGo.addEventListener('click', runCompare);
    /* Restoring a commit. The dialog asks the server what the restore would
       change before it offers the button, and the server re-checks ownership,
       the plan, the snapshot integrity and the current revision when the button
       is pressed. Nothing here is treated as authorization. */
    const restoreLabels = {added:'افزوده می‌شود', modified:'تغییر می‌کند', deleted:'حذف می‌شود', renamed:'تغییر نام'};
    let restorePlan = null, restoring = false, restoreToken = 0;
    function refreshRestore() {
      if (!detailRestore) return;
      const data = current;
      const allowed = !!(data && data.policy && data.policy.restore);
      detailRestore.disabled = !data || restoring || !allowed || !!data.current;
      if (!data) restoreNote.textContent = '';
      else if (data.current && data.restored) restoreNote.textContent = 'این کامیت پیش‌تر بازیابی شده و محتوای پروژه با آن یکسان است؛ بازیابی دوباره چیزی را تغییر نمی‌دهد.';
      else if (data.current) restoreNote.textContent = 'محتوای پروژه همین حالا با این کامیت یکسان است؛ بازیابی لازم نیست.';
      else if (!allowed) restoreNote.textContent = 'بازیابی نسخه در پلن فعلی شما در دسترس نیست.';
      else restoreNote.textContent = '';
    }
    function renderRestorePlan(plan) {
      restorePlanBox.replaceChildren();
      restorePlanBox.dataset.state = 'ready';
      const counts = plan.changes.files || {};
      const chips = document.createElement('div'); chips.className = 'ws-restore-counts';
      ['added','modified','deleted','renamed'].forEach(key => {
        if (!counts[key]) return;
        const chip = document.createElement('span'); chip.className = 'ws-restore-count'; chip.dataset.status = key;
        chip.textContent = restoreLabels[key] + ' ' + termNum(counts[key]); chips.append(chip);
      });
      const head = document.createElement('p'); head.className = 'ws-restore-plan__head';
      if (plan.identical) head.textContent = 'این کامیت همین حالا محتوای پروژه است؛ هیچ فایلی تغییر نمی‌کند.';
      else if (!chips.childElementCount) head.textContent = 'هیچ فایل یا پوشه‌ای تغییر نمی‌کند.';
      else head.textContent = 'با این بازیابی، فایل‌های پروژه چنین تغییری می‌کنند:';
      restorePlanBox.append(head);
      if (chips.childElementCount) restorePlanBox.append(chips);
      const dirs = plan.changes.directories || {};
      if (dirs.added || dirs.deleted) {
        const line = document.createElement('p'); line.className = 'ws-restore-plan__note';
        line.textContent = 'پوشه‌ها: ' + termNum(dirs.added || 0) + ' افزوده، ' + termNum(dirs.deleted || 0) + ' حذف‌شده';
        restorePlanBox.append(line);
      }
      const entries = plan.changes.entries || [];
      if (entries.length) {
        const list = document.createElement('ul'); list.className = 'ws-restore-entries';
        entries.forEach(entry => {
          const item = document.createElement('li'); item.className = 'ws-restore-entry'; item.dataset.status = entry.status;
          const tag = document.createElement('span'); tag.className = 'ws-restore-entry__tag'; tag.textContent = restoreLabels[entry.status] || entry.status;
          const path = document.createElement('span'); path.className = 'ws-restore-entry__path'; path.dir = 'ltr';
          path.textContent = entry.from_path ? entry.from_path + ' → ' + entry.path : entry.path;
          item.append(tag, path); list.append(item);
        });
        restorePlanBox.append(list);
      }
      if (plan.changes.truncated) {
        const more = document.createElement('p'); more.className = 'ws-restore-plan__note';
        more.textContent = 'و ' + termNum(plan.changes.total - entries.length) + ' مورد دیگر.';
        restorePlanBox.append(more);
      }
      if (!plan.policy.restore) {
        const locked = document.createElement('p'); locked.className = 'ws-restore-plan__note';
        locked.textContent = 'بازیابی نسخه در پلن فعلی شما در دسترس نیست؛ با ارتقای پلن فعال می‌شود.';
        restorePlanBox.append(locked);
      }
      restoreConfirm.disabled = restoring || !plan.policy.restore || !!plan.identical;
    }
    function showRestoreError(message) {
      restorePlanBox.replaceChildren();
      restorePlanBox.dataset.state = 'error';
      const note = document.createElement('p'); note.className = 'ws-restore-plan__note';
      note.textContent = message; restorePlanBox.append(note);
      restoreConfirm.disabled = true;
    }
    async function openRestore() {
      if (!current || restoring) return;
      const commit = current;
      const token = ++restoreToken;
      restorePlan = null;
      restoreFacts.replaceChildren();
      restorePlanBox.replaceChildren(); restorePlanBox.dataset.state = 'loading';
      const loading = document.createElement('p'); loading.className = 'ws-restore-plan__note';
      loading.textContent = 'در حال بررسی Snapshot و آماده‌سازی فهرست تغییرات…'; restorePlanBox.append(loading);
      restoreResult.hidden = true; restoreResult.textContent = ''; delete restoreResult.dataset.state;
      restoreConfirm.disabled = true; restoreConfirm.textContent = 'بازیابی این کامیت';
      const fact = (label, value, ltr) => {
        const dt = document.createElement('dt'); dt.textContent = label;
        const dd = document.createElement('dd'); dd.textContent = value; if (ltr) dd.dir = 'ltr';
        restoreFacts.append(dt, dd);
      };
      fact('پیام کامیت', commit.message);
      fact('شناسهٔ کامیت', commit.reference, true);
      fact('زمان ثبت', historyStamp(commit.created_at));
      fact('محتوا', termNum(commit.summary.files) + ' فایل و ' + termNum(commit.summary.folders) + ' پوشه');
      if (typeof restoreDialog.showModal === 'function') restoreDialog.showModal(); else restoreDialog.setAttribute('open', '');
      restoreCancel.focus();
      try {
        const plan = await request('/workspace/restore-plan?id=' + project + '&commit=' + commit.id);
        if (token !== restoreToken) return;
        restorePlan = plan;
        renderRestorePlan(plan);
      } catch (error) {
        if (token !== restoreToken) return;
        showRestoreError(error.message);
      }
    }
    async function runRestore() {
      if (!restorePlan || restoring) return;
      const plan = restorePlan;
      restoring = true;
      restoreConfirm.disabled = true; restoreConfirm.textContent = 'در حال بازیابی…'; restoreConfirm.setAttribute('aria-busy', 'true');
      restoreCancel.disabled = true;
      restoreResult.hidden = false; restoreResult.dataset.state = 'loading';
      restoreResult.textContent = 'در حال جایگزینی فایل‌های پروژه؛ تا تأیید سرور پیام موفقیتی نمایش داده نمی‌شود.';
      try {
        const data = await request('/workspace/commit-restore', form({commit: plan.commit.id}));
        restoreResult.dataset.state = 'success';
        restoreResult.textContent = 'کامیت ' + plan.commit.reference + ' بازیابی شد؛ نسخهٔ ' + termNum(data.revision) + ' اکنون فعال است. وضعیت قبلی به‌عنوان Snapshot نگه داشته شد.';
        // The editor is read back from the server so it shows the restored
        // files, not the copy the browser held before the restore.
        try { await load(true); }
        catch (reloadError) { message('کامیت بازیابی شد، اما بازخوانی ویرایشگر انجام نشد: ' + reloadError.message); }
        restoring = false;
        // The list is rebuilt first so the closed dialog cannot hand focus back
        // to a button that is about to disappear with the detail.
        loadCommits(true);
        if (versionsInvalidate) versionsInvalidate();
        if (restoreDialog.open) restoreDialog.close(); else restoreDialog.removeAttribute('open');
        message('کامیت ' + plan.commit.reference + ' بازیابی شد؛ نسخهٔ ' + termNum(data.revision) + ' اکنون فعال است.');
        return;
      } catch (error) {
        restoreResult.dataset.state = 'error';
        restoreResult.textContent = 'بازیابی انجام نشد: ' + error.message;
        // A conflict means this tab holds a revision the project no longer has.
        // The safe retry is to read the project again before the next attempt.
        if (error.status === 409) { try { await load(true); } catch (reloadError) { /* the dialog already says what failed */ } }
      } finally {
        restoring = false;
        restoreConfirm.removeAttribute('aria-busy');
        restoreConfirm.textContent = 'بازیابی این کامیت';
        restoreCancel.disabled = false;
        restoreConfirm.disabled = !restorePlan || !restorePlan.policy.restore || !!restorePlan.identical;
        refreshRestore();
      }
    }
    if (detailRestore && restoreDialog) {
      detailRestore.addEventListener('click', () => { openRestore(); });
      restoreConfirm.addEventListener('click', () => { runRestore(); });
      restoreCancel.addEventListener('click', event => {
        event.preventDefault();
        if (restoring) return;
        if (restoreDialog.open) restoreDialog.close(); else restoreDialog.removeAttribute('open');
      });
      // Escape closes natively; this keeps state in sync while a request is open.
      restoreDialog.addEventListener('cancel', event => { if (restoring) event.preventDefault(); });
      restoreDialog.addEventListener('close', () => { if (!restoring && !detail.hidden) detailRestore.focus(); });
    }
    /* The detail's two actions: one returns to the list with the row it came
       from still focused, the other starts a comparison with this commit
       already on one side. */
    function closeCommitDetail() {
      detail.hidden = true;
      current = null;
      refreshRestore();
      const pressed = list.querySelector('button[aria-pressed=true]');
      if (pressed) { pressed.setAttribute('aria-pressed', 'false'); pressed.focus(); }
    }
    function compareFromDetail() {
      if (!current) return;
      const others = Array.from(commits.keys()).filter(id => id !== current.id);
      if (!others.length) { cmpHint.textContent = 'برای مقایسه به کامیت دیگری نیاز است.'; return; }
      // The opened commit is the base; the side already chosen is kept unless
      // it is the same commit. Either can be swapped from the bar.
      const keepTo = cmpTo.value !== '' && Number(cmpTo.value) !== current.id ? cmpTo.value : String(others[0]);
      setCompareValue(cmpFrom, String(current.id));
      setCompareValue(cmpTo, keepTo);
      cmpError = ''; cmpResult.hidden = true; refreshCompareGo();
      compareBox.scrollIntoView({block: 'nearest'});
      const trigger = cmpTo.closest('.nv-select');
      (trigger ? trigger.querySelector('.nv-select__trigger') : cmpTo).focus();
    }
    if (detailBack) detailBack.addEventListener('click', closeCommitDetail);
    if (detailCompare) detailCompare.addEventListener('click', compareFromDetail);
    if (locked()) { showHistoryLocked(); setStatus('', null); setBody(false); compareBox.hidden = true; }
  })();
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
    const sources = {create: 'ایجاد پروژه', save: 'ذخیرهٔ ویرایشگر', files: 'تغییر ساختار فایل', commit: 'کامیت'};
    const stamp = historyStamp;
    const setStatus = (text, state) => {
      statusNode.textContent = text;
      statusNode.hidden = text === '';
      if (state) statusNode.dataset.state = state; else delete statusNode.dataset.state;
    };
    let current = null, policy = {}, restoring = false;
    function showLocked(policy) {
      setVersionsBodyOpen(false); showHistoryLocked();
      setStatus('', null);
    }
    function showEmpty(title, hint) {
      locked.hidden = true; setVersionsBodyOpen(true); timeline.replaceChildren(); detail.hidden = true;
      const empty = document.createElement('li'); empty.className = 'ws-timeline-empty';
      const head = document.createElement('strong'); head.textContent = title;
      empty.append(head);
      if (hint) { const note = document.createElement('span'); note.textContent = hint; empty.append(note); }
      timeline.append(empty); setStatus('', null);
    }
    function refreshRestoreButton() {
      const allowed = !!policy.restore;
      restoreOpen.disabled = !current || restoring || !allowed || (current && current.current);
      if (current && current.current) restoreNote.textContent = 'این محتوا هم‌اکنون فعال است؛ بازیابی لازم نیست.';
      else if (current && !allowed) restoreNote.textContent = 'بازیابی نسخه در پلن فعلی شما در دسترس نیست.';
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
      compareOpen.textContent = 'در حال خواندن وضعیت فعلی…';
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
          const table = document.createElement('div'); table.className = 'ws-diff-pairs';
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
        compareOpen.textContent = 'مشاهدهٔ وضعیت فعلی';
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
        fileList.style.setProperty('--ws-version-rows', String(pickable.length));
        if (!pickable.length) preview.textContent = 'این نسخه فایلی ندارد.';
        pickable.forEach((file, index) => {
          const item = document.createElement('button'); item.type = 'button'; item.className = 'ws-version-file';
          const name = document.createElement('span'); name.textContent = file.path; name.dir = 'ltr'; name.className = 'ws-version-file-name';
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
      // The list is rebuilt after a successful restore, which clears `current`;
      // the confirmation's own version is read once, before that happens, so
      // the success message names the version the reader chose.
      const seq = current.seq, versionId = current.id;
      restoring = true;
      confirmRestore.disabled = true; confirmRestore.textContent = 'در حال بازیابی…';
      resultNode.hidden = false; resultNode.dataset.state = 'loading'; resultNode.textContent = 'در حال بازیابی نسخه؛ تغییری در فایل‌ها نمی‌دهی.';
      try {
        const data = await request('/workspace/version-restore', form({revision, version: versionId}));
        resultNode.dataset.state = 'success';
        resultNode.textContent = 'نسخه ' + termNum(seq) + ' بازیابی شد؛ نسخه ' + termNum(data.revision) + ' اکنون فعال است. وضعیت قبلی به‌عنوان Snapshot نگه داشته شد.';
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
        if (reloaded) message('نسخه ' + termNum(seq) + ' بازیابی شد؛ نسخه ' + termNum(data.revision) + ' اکنون فعال است.');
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
      if (!policy.enabled && policy.plan !== 'pro') { showLocked(policy); return; }
      hideHistoryLocked();
      locked.hidden = true; setVersionsBodyOpen(true); timeline.replaceChildren(); detail.hidden = true; current = null;
      refreshRestoreButton();
      const versions = data.versions || [];
      if (!versions.length) { showEmpty('هنوز نسخه‌ای ثبت نشده است', 'با اولین ذخیرهٔ واقعی، نسخهٔ فعلی در این فهرست نگه داشته می‌شود.'); return; }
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
    let loadedOnce = false;
    async function loadVersions() {
      setStatus('', 'loading'); locked.hidden = true; setVersionsBodyOpen(false);
      refresh.disabled = true; refresh.setAttribute('aria-busy', 'true');
      try { renderList(await request('/workspace/versions?id=' + project)); loadedOnce = true; }
      catch (error) { setStatus(error.message, 'error'); locked.hidden = true; setVersionsBodyOpen(false); }
      finally { refresh.disabled = false; refresh.removeAttribute('aria-busy'); }
    }
    refresh.addEventListener('click', () => {
      if (historyView === 'commits' && commitsReload) commitsReload();
      else loadVersions();
    });
    // The bottom panel only asks for the list when its tab is opened, so a
    // project that never touches history makes no version request at all.
    versionsRefresh = () => { if (!loadedOnce) loadVersions(); };
    // A commit adds a row the list may already have loaded: drop the cached
    // list, and redraw it now if the reader is looking at it.
    versionsInvalidate = () => {
      loadedOnce = false;
      if (root.querySelector('[data-ws-pane="versions"]') && !root.querySelector('[data-ws-pane="versions"]').hidden) loadVersions();
    };
    compareOpen.addEventListener('click', () => openCompare());
    restoreOpen.addEventListener('click', openDialog);
    confirmRestore.addEventListener('click', () => runRestore());
    dialog.querySelector('[data-ws-restore-cancel]').addEventListener('click', event => { event.preventDefault(); closeDialog(); });
    // Escape closes natively; this keeps state in sync while a request is open.
    dialog.addEventListener('cancel', event => { if (restoring) event.preventDefault(); });
    // A plan without history never needs the request: the policy the data
    // endpoint already sent says so, and the locked state is drawn from it.
    if (versionPolicy && versionPolicy.enabled === false && versionPolicy.plan !== 'pro') {
      renderList({versions: [], policy: {...versionPolicy, restore: false}});
      loadedOnce = false;
    }
  })();
  /* An explicit commit. The dialog only collects the message: ownership, the
     plan and the validity of the state are decided on the server, and the key
     this attempt was opened with travels with every retry of it, so a lost
     response can never turn one commit into two. */
  (() => {
    const dialog = root.querySelector('[data-ws-commit-dialog]');
    if (!dialog) return;
    const field = dialog.querySelector('[data-ws-commit-message]');
    const result = dialog.querySelector('[data-ws-commit-result]');
    const confirm = dialog.querySelector('[data-ws-commit-confirm]');
    let key = null, sending = false;
    const setResult = (text, state) => {
      result.hidden = !text; result.textContent = text;
      if (state) result.dataset.state = state; else delete result.dataset.state;
    };
    openCommitDialog = () => {
      key = crypto.randomUUID();
      field.value = '';
      setResult('', null);
      confirm.disabled = false; confirm.textContent = 'ثبت کامیت';
      if (typeof dialog.showModal === 'function') dialog.showModal(); else dialog.setAttribute('open', '');
      field.focus();
    };
    async function submit() {
      if (sending) return;
      const text = field.value.trim();
      if (!text) { setResult('پیام کامیت را بنویسید.', 'error'); field.focus(); return; }
      // A commit records what the project holds on the server, so anything
      // typed but not saved is saved first; a refused save cancels the commit.
      if (dirty) {
        try { await save(); }
        catch (error) { setResult('ابتدا ذخیره انجام نشد: ' + error.message, 'error'); return; }
      }
      sending = true; confirm.disabled = true; confirm.textContent = 'در حال ثبت…'; setResult('', null);
      try {
        const data = await request('/workspace/commit', form({message: text, commit_key: key}));
        setResult(data.duplicate
          ? 'این کامیت قبلاً ثبت شده بود؛ همان نسخه بدون تکرار حفظ شد.'
          : 'کامیت ' + termNum(data.seq) + ' ثبت شد؛ وضعیت فعلی به‌صورت نسخهٔ تغییرناپذیر نگه داشته شد.', 'success');
        message('کامیت ' + termNum(data.seq) + ' ثبت شد.');
        // The next commit is a new attempt and gets its own key.
        key = crypto.randomUUID();
        field.value = '';
        if (versionsInvalidate) versionsInvalidate();
        if (commitsInvalidate) commitsInvalidate();
        if (dialog.open) dialog.close(); else dialog.removeAttribute('open');
      } catch (error) {
        // The same key stays: pressing the button again retries this attempt
        // instead of registering a second commit for the same action.
        setResult('کامیت ثبت نشد: ' + error.message, 'error');
      } finally {
        sending = false; confirm.disabled = false; confirm.textContent = 'ثبت کامیت';
      }
    }
    confirm.addEventListener('click', submit);
    dialog.querySelector('[data-ws-commit-cancel]').addEventListener('click', event => {
      event.preventDefault();
      if (dialog.open) dialog.close(); else dialog.removeAttribute('open');
    });
    dialog.addEventListener('cancel', event => { if (sending) event.preventDefault(); });
    field.addEventListener('keydown', event => {
      if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) { event.preventDefault(); submit(); }
    });
  })();
  actionNodes.forEach(node => node.addEventListener('click', () => act(node.dataset.wsAction)));
  /* The toolbar's overflow panel. The six actions a learner uses most stay on
     the bar; the rest open here, and the panel closes as soon as one is chosen,
     on Escape, or on a click anywhere else. */
  const toolbarMore = root.querySelector('[data-ws-toolbar-more]');
  const toolbarPanel = root.querySelector('[data-ws-toolbar-more-panel]');
  function closeToolbarMore() {
    if (!toolbarPanel || toolbarPanel.hidden) return;
    toolbarPanel.hidden = true;
    toolbarMore?.setAttribute('aria-expanded', 'false');
  }
  toolbarMore?.addEventListener('click', event => {
    event.stopPropagation();
    const opening = toolbarPanel.hidden;
    toolbarPanel.hidden = !opening;
    toolbarMore.setAttribute('aria-expanded', String(opening));
    if (opening) toolbarPanel.querySelector('.ws-menu-item:not(:disabled)')?.focus();
  });
  toolbarPanel?.addEventListener('click', event => {
    if (event.target.closest('[data-ws-action]')) closeToolbarMore();
  });
  document.addEventListener('click', event => {
    if (!toolbarPanel || toolbarPanel.hidden) return;
    if (toolbarPanel.contains(event.target) || toolbarMore?.contains(event.target)) return;
    closeToolbarMore();
  });
  document.addEventListener('keydown', event => { if (event.key === 'Escape') closeToolbarMore(); });
  code.addEventListener('input', () => { setActivePane('main'); markDirty(); updateLines(); refreshButtons(); keepCaretInView(); });
  // A click or focus in this textarea means the main pane owns the caret; the
  // split pane takes it back the same way.
  code.addEventListener('pointerdown', () => setActivePane('main'));
  code.addEventListener('focus', () => setActivePane('main'));
  // One scroll box: the frame around the code, not the textarea inside it. The
  // textarea is sized to its text, so it never scrolls and never carries an
  // offset of its own for the rest of the editor to disagree with.
  const codeScroller = () => root.querySelector('[data-ws-code-wrap]');
  codeScroller()?.addEventListener('scroll', editorScrolled);
  code.addEventListener('click', cursorLabel);
  code.addEventListener('keyup', event => { if (['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End', 'PageUp', 'PageDown'].includes(event.key)) cursorLabel(); });
  code.addEventListener('select', cursorLabel);
  code.addEventListener('keydown', event => {
    if (event.key === 'Tab' && !code.readOnly && !code.disabled) { event.preventDefault(); editorIndent(event.shiftKey); }
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') { event.preventDefault(); act('save'); }
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'f') { event.preventDefault(); act('find'); }
    if (event.key === 'Escape' && !findBar.hidden) { event.preventDefault(); act('find'); }
  });
  window.addEventListener('beforeunload', event => { if (dirty) { event.preventDefault(); event.returnValue = ''; } });
  window.addEventListener('pagehide', () => { artifactUrls.forEach(url => URL.revokeObjectURL(url)); if (previewUrl) URL.revokeObjectURL(previewUrl); });
  /* ---------------------------------------------------------------------
     Find and replace. A match is a plain substring over the buffer; the
     editor moves its selection and scrolls the caret line into view, so
     what is highlighted is the same text the server will receive.
     --------------------------------------------------------------------- */
  const findBar = root.querySelector('[data-ws-findbar]');
  const findInput = root.querySelector('[data-ws-find-input]');
  const replaceInput = root.querySelector('[data-ws-replace-input]');
  const findCount = root.querySelector('[data-ws-find-count]');
  let matches = [], matchIndex = -1;
  function findMatches() {
    const needle = findInput ? findInput.value : '';
    matches = [];
    if (!needle || !code.value) return;
    const modes = findModes();
    if (modes.regex || modes.case || modes.word) {
      // The advanced modes are a Pro capability; a pattern that does not compile
      // yields no matches instead of an exception, and the count says why.
      let pattern;
      try {
        const body = modes.regex ? needle : needle.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        pattern = new RegExp(modes.word ? '(?<![\\w])' + body + '(?![\\w])' : body, 'g' + (modes.case ? '' : 'i'));
      } catch (_) { findPatternError = true; return; }
      findPatternError = false;
      let hit;
      while ((hit = pattern.exec(code.value)) !== null) {
        matches.push(hit.index);
        if (hit[0].length === 0) pattern.lastIndex++;
        if (matches.length > 2000) break;
      }
      return;
    }
    findPatternError = false;
    const haystack = code.value.toLowerCase();
    const query = needle.toLowerCase();
    let at = haystack.indexOf(query);
    while (at !== -1) { matches.push(at); at = haystack.indexOf(query, at + Math.max(1, query.length)); if (matches.length > 2000) break; }
  }
  function selectMatch(index) {
    if (!matches.length) { code.setSelectionRange(0, 0); return; }
    matchIndex = (index + matches.length) % matches.length;
    const start = matches[matchIndex];
    code.focus(); code.setSelectionRange(start, start + matchLengthAt(start));
    const line = code.value.slice(0, start).split('\n').length;
    const lineHeight = parseFloat(getComputedStyle(code).lineHeight) || 24;
    const scroller = root.querySelector('[data-ws-code-wrap]');
    if (scroller) scroller.scrollTop = Math.max(0, (line - 3) * lineHeight);
    refreshFind(true);
  }
  function refreshFind(keepIndex) {
    if (!findBar || findBar.hidden) return;
    findMatches();
    if (!keepIndex) { matchIndex = -1; }
    if (findCount) {
      findCount.textContent = !(findInput.value) ? '' : findPatternError ? 'الگوی نامعتبر' : matches.length ? fa(matches.length) + ' مورد' + (matchIndex >= 0 ? ' · ' + fa(matchIndex + 1) : '') : 'یافت نشد';
      findCount.dataset.state = findInput.value && (!matches.length || findPatternError) ? 'error' : '';
    }
    const replaceOne = root.querySelector('[data-ws-replace-one]');
    const replaceAll = root.querySelector('[data-ws-replace-all]');
    const locked = code.readOnly || code.disabled || datasetPaths.has(selected);
    if (replaceOne) replaceOne.disabled = !matches.length || locked;
    if (replaceAll) replaceAll.disabled = !matches.length || locked;
  }
  function replaceMatch(all) {
    if (!matches.length || code.disabled || code.readOnly) return;
    const needle = findInput.value;
    if (!needle) return;
    if (all) {
      // Replacing every match is one edit, from the end backwards, so earlier
      // offsets stay valid while later ones are rewritten.
      let text = code.value;
      for (let at = matches.length - 1; at >= 0; at--) text = text.slice(0, matches[at]) + replaceInput.value + text.slice(matches[at] + matchLengthAt(matches[at]));
      code.value = text;
    } else {
      const start = matches[matchIndex >= 0 ? matchIndex : 0];
      code.setRangeText(replaceInput.value, start, start + matchLengthAt(start), 'end');
    }
    markDirty(); updateLines(); refreshButtons(); refreshFind(false);
  }
  function toggleFind() {
    if (!findBar) return;
    const opening = findBar.hidden;
    findBar.hidden = !opening;
    const toggle = buttons.find;
    if (toggle) toggle.setAttribute('aria-pressed', String(opening));
    if (opening) {
      const picked = code.value.slice(code.selectionStart, code.selectionEnd);
      if (picked && !picked.includes('\n')) findInput.value = picked;
      findInput.focus(); findInput.select();
      refreshFind(false);
    } else { code.focus(); }
  }
  // F3 and Shift+F3 reach the same match list the buttons move through; when
  // the popup is closed they open it first, so the shortcut never silently
  // does nothing.
  function findStep(direction) {
    if (!findBar) return;
    if (findBar.hidden) { toggleFind(); return; }
    if (!findInput.value) { findInput.focus(); return; }
    selectMatch(matchIndex + direction);
  }
  function cycleTab(direction) {
    if (openFiles.length < 2 || !selected) return;
    const at = openFiles.indexOf(selected);
    if (at < 0) return;
    const next = openFiles[(at + direction + openFiles.length) % openFiles.length];
    if (next) select(next);
  }
  if (findBar) {
    findInput.addEventListener('input', () => refreshFind(false));
    findInput.addEventListener('keydown', event => {
      if (event.key === 'Enter') { event.preventDefault(); selectMatch(matchIndex + (event.shiftKey ? -1 : 1)); }
      if (event.key === 'Escape') { event.preventDefault(); toggleFind(); }
    });
    replaceInput?.addEventListener('keydown', event => {
      if (event.key === 'Escape') { event.preventDefault(); toggleFind(); }
    });
    root.querySelector('[data-ws-find-next]').addEventListener('click', () => selectMatch(matchIndex + 1));
    root.querySelector('[data-ws-find-prev]').addEventListener('click', () => selectMatch(matchIndex - 1));
    root.querySelector('[data-ws-replace-one]').addEventListener('click', () => replaceMatch(false));
    root.querySelector('[data-ws-replace-all]').addEventListener('click', () => replaceMatch(true));
    root.querySelector('[data-ws-find-close]').addEventListener('click', () => toggleFind());
  }
  /* ---------------------------------------------------------------------
     Problems. Every entry points at a real line: the traceback's own
     `File "main.py", line N` frames from the last run, plus editor warnings
     derived from the buffer itself.
     --------------------------------------------------------------------- */
  let runProblems = [];
  function parseTraceback(text) {
    const found = [];
    const pattern = /File "(?:\.\/)?([^"]+)", line (\d+)/g;
    let match, last = '';
    while ((match = pattern.exec(String(text || ''))) !== null) {
      // The deepest frame belongs to the user's file; the runner's own frames
      // point into the sandbox and are reported without a jump target.
      last = match[1];
      found.push({file: match[1], line: Number(match[2])});
    }
    return {frames: found, deepest: last};
  }
  function editorWarnings() {
    const text = code.value;
    const list = [];
    if (!selected || /\.py$/i.test(selected) === false) return list;
    text.split('\n').forEach((lineText, index) => {
      if (/^[ \t]*(if|for|while|def|class|with|else|elif|try|except|finally)\b[^#]*[^:\s#]\s*(#.*)?$/.test(lineText) && !/^[ \t]*(else|try|finally)\s*:/.test(lineText)) {
        list.push({severity: 'warning', file: selected, line: index + 1, text: 'این خط با «:» تمام نمی‌شود.'});
      }
    });
    return list.slice(0, 50);
  }
  function tracebackProblems(text) {
    const raw = String(text || '');
    if (!raw.trim()) return [];
    const {frames} = parseTraceback(raw);
    const userFrame = frames.filter(frame => !/^(_|noventix_|runpy)/.test(frame.file)).pop();
    const lines = raw.trimEnd().split('\n');
    const lastMessage = lines.length ? lines[lines.length - 1].trim() : '';
    const out = [];
    for (const frame of frames) out.push({severity: 'error', file: frame.file, line: frame.line, text: lastMessage || 'خطا در این خط'});
    if (!out.length) out.push({severity: 'error', file: userFrame ? userFrame.file : (pendingEntry || runTarget() || 'main.py'), line: userFrame ? userFrame.line : 1, text: lastMessage || 'اجرا با خطا پایان یافت.'});
    return out.slice(0, 40);
  }
  function currentProblems() {
    const frames = runProblems.map(problem => ({...problem}));
    return [...frames, ...editorWarnings()];
  }
  // Six rows are enough to see what a run left behind; past that the summary is
  // the answer and the list opens on request. The CSS hides from the seventh
  // row under the same number.
  const PROBLEM_PREVIEW = 10;
  const problemTally = problems => problems.reduce((tally, problem) => {
    const key = problem.severity === 'warning' ? 'warning' : problem.severity === 'info' ? 'info' : 'error';
    tally[key] += 1;
    return tally;
  }, {error: 0, warning: 0, info: 0});
  function renderProblemCount(problems) {
    problems = problems || currentProblems();
    const badge = root.querySelector('[data-ws-problem-count]');
    const rail = root.querySelector('[data-ws-activity-problems]');
    const tally = problemTally(problems);
    const errors = tally.error, warnings = tally.warning;
    if (badge) { badge.textContent = fa(problems.length); badge.dataset.state = problems.length ? 'error' : ''; }
    // The activity rail carries the same number as the dock tab, so a closed
    // panel still reports that the last run left something to read.
    if (rail) {
      rail.hidden = problems.length === 0;
      rail.textContent = fa(problems.length);
      rail.title = fa(errors) + ' خطا · ' + fa(warnings) + ' هشدار';
    }
    // The counters band only exists while there is something to count: an
    // empty bordered strip before the first error read as a stray field.
    const head = root.querySelector('[data-ws-problems-head]');
    if (head) head.hidden = problems.length === 0;
    // The head counts each severity once, and a severity with nothing in it is
    // not printed as a zero.
    const counts = root.querySelector('[data-ws-problem-counts]');
    if (counts) {
      counts.hidden = problems.length === 0;
      counts.querySelectorAll('[data-severity]').forEach(item => {
        const key = item.dataset.severity;
        const number = item.querySelector('b');
        if (!number) return;
        if (key === 'total') { number.textContent = fa(problems.length); return; }
        number.textContent = fa(tally[key]);
        item.hidden = tally[key] === 0;
      });
    }
    const summary = root.querySelector('[data-ws-problems-summary]');
    if (summary) {
      summary.hidden = problems.length === 0;
      summary.textContent = problems.length
        ? fa(errors) + ' خطا و ' + fa(warnings) + ' هشدار · ' + fa(problems.length) + ' مورد از اجرای آخر و ویرایشگر'
        : '';
    }
    // The toggle exists only when there is something left to open, and its
    // label says how many rows that is.
    const toggle = root.querySelector('[data-ws-problems-toggle]');
    const list = root.querySelector('[data-ws-problems]');
    if (toggle) {
      const collapsible = problems.length > PROBLEM_PREVIEW;
      toggle.hidden = !collapsible;
      const expanded = list ? list.dataset.collapsed === 'false' : false;
      toggle.textContent = expanded ? 'نمایش کمتر' : 'نمایش ' + fa(PROBLEM_PREVIEW) + ' مورد';
      toggle.setAttribute('aria-expanded', String(collapsible && expanded));
    }
  }
  function renderProblems() {
    const list = root.querySelector('[data-ws-problems]');
    if (!list) return;
    const problems = currentProblems();
    list.replaceChildren();
    // A fresh list starts folded when it is long; the reader's open choice is
    // kept for as long as the same list is on screen.
    list.dataset.collapsed = problems.length > PROBLEM_PREVIEW ? 'true' : 'false';
    renderProblemCount(problems);
    if (!problems.length) {
      const empty = document.createElement('li'); empty.className = 'ws-problems-empty';
      empty.textContent = 'خطا یا هشداری نیست. خطاهای اجرای بعدی همراه با شمارهٔ خط همین‌جا فهرست می‌شوند.';
      list.append(empty); return;
    }
    for (const problem of problems) {
      const item = document.createElement('li');
      const row = document.createElement('button');
      row.type = 'button'; row.className = 'ws-problem';
      row.dataset.severity = problem.severity || 'error';
      const icon = document.createElement('span'); icon.className = 'ws-problem__icon'; icon.setAttribute('aria-hidden', 'true');
      icon.textContent = problem.severity === 'warning' ? '!' : problem.severity === 'info' ? 'i' : '×';
      // A problem reads as a title and its explanation in one group: the kind
      // and the location name what failed, the message says why. Splitting them
      // across the row made a reader pair them up by eye.
      const body = document.createElement('span'); body.className = 'ws-problem__body';
      const title = document.createElement('span'); title.className = 'ws-problem__title';
      const kind = document.createElement('span'); kind.className = 'ws-problem__kind';
      kind.textContent = problem.severity === 'warning' ? 'هشدار' : problem.severity === 'info' ? 'اطلاع' : 'خطا';
      const where = document.createElement('span'); where.className = 'ws-problem__where';
      where.textContent = problem.file + ':' + problem.line;
      title.append(kind, where);
      const text = document.createElement('span'); text.className = 'ws-problem__text'; text.textContent = problem.text;
      body.append(title, text);
      row.append(icon, body);
      // A frame in a file this project holds opens that file at that line; a
      // sandbox frame has nowhere to jump and is shown as plain text.
      const target = files[problem.file] ? problem.file : Object.keys(files).find(name => name.endsWith('/' + problem.file));
      if (target) row.addEventListener('click', () => jumpTo(target, problem.line));
      else { row.disabled = true; row.title = 'این فایل داخل Runtime است و در پروژه نیست.'; }
      item.append(row); list.append(item);
    }
  }
  root.querySelector('[data-ws-problems-toggle]')?.addEventListener('click', event => {
    const list = root.querySelector('[data-ws-problems]');
    if (!list) return;
    list.dataset.collapsed = list.dataset.collapsed === 'false' ? 'true' : 'false';
    renderProblemCount();
    if (list.dataset.collapsed === 'false') event.currentTarget.focus();
  });
  function jumpTo(name, line) {
    if (selected !== name) select(name);
    const upto = code.value.split('\n').slice(0, Math.max(0, line - 1)).join('\n');
    const start = line > 1 ? upto.length + 1 : 0;
    const end = (() => { const next = code.value.indexOf('\n', start); return next === -1 ? code.value.length : next; })();
    code.focus(); code.setSelectionRange(start, end);
    const lineHeight = parseFloat(getComputedStyle(code).lineHeight) || 24;
    const scroller = root.querySelector('[data-ws-code-wrap]');
    if (scroller) scroller.scrollTop = Math.max(0, (line - 3) * lineHeight);
    cursorLabel();
  }
  /* ---------------------------------------------------------------------
     Resource usage. Every figure is the server's; a metric the backend does
     not report is shown as unavailable rather than estimated here.
     --------------------------------------------------------------------- */
  const bytesLabelFa = bytes => {
    const value = Number(bytes || 0);
    if (value >= 1073741824) return (value / 1073741824).toLocaleString('fa-IR', {maximumFractionDigits: 2}) + ' گیگابایت';
    if (value >= 1048576) return (value / 1048576).toLocaleString('fa-IR', {maximumFractionDigits: 1}) + ' مگابایت';
    return (value / 1024).toLocaleString('fa-IR', {maximumFractionDigits: 1}) + ' کیلوبایت';
  };
  const durationFa = seconds => {
    const total = Math.max(0, Math.round(Number(seconds) || 0));
    const h = Math.floor(total / 3600), m = Math.floor((total % 3600) / 60), s = total % 60;
    return h ? fa(h) + ' ساعت و ' + fa(m) + ' دقیقه' : m ? fa(m) + ' دقیقه و ' + fa(s) + ' ثانیه' : fa(s) + ' ثانیه';
  };
  // One card, already finished by the server: the figure, the ceiling it is
  // measured against, and the percentage its bar shows. The page never derives
  // a percentage of its own, so the bar and the number beside it cannot drift.
  function meter(card) {
    const box = document.createElement('article'); box.className = 'ws-meter';
    if (card.id) box.setAttribute('data-meter', card.id);
    if (card.state) box.dataset.state = card.state;
    const label = document.createElement('h3'); label.className = 'ws-meter__label'; label.textContent = card.label || '';
    const value = document.createElement('p'); value.className = 'ws-meter__value'; value.textContent = card.value || '—';
    box.append(label, value);
    if (card.caption) { const caption = document.createElement('p'); caption.className = 'ws-meter__cap'; caption.textContent = card.caption; box.append(caption); }
    const bar = document.createElement('div'); bar.className = 'ws-meter__bar';
    const fill = document.createElement('span'); fill.className = 'ws-meter__fill';
    if (typeof card.percent === 'number') {
      const percent = Math.max(0, Math.min(100, card.percent));
      fill.style.width = percent + '%';
      bar.setAttribute('role', 'progressbar');
      bar.setAttribute('aria-valuenow', String(percent));
      bar.setAttribute('aria-valuemin', '0');
      bar.setAttribute('aria-valuemax', '100');
      bar.setAttribute('aria-label', (card.label || '') + '، ' + percent + '٪');
    }
    bar.append(fill); box.append(bar);
    if (card.note) { const note = document.createElement('p'); note.className = 'ws-meter__note'; note.textContent = card.note; box.append(note); }
    return box;
  }
  // The plan is its own card: a running subscription is named with the dates it
  // actually holds, and one that has ended is never dressed as active.
  function planCard(card) {
    const box = document.createElement('section'); box.className = 'ws-plan-card'; box.dataset.state = card.state || 'free';
    const eyebrow = document.createElement('span'); eyebrow.className = 'ws-micro-label'; eyebrow.textContent = 'PLAN';
    const head = document.createElement('div'); head.className = 'ws-plan-card__head';
    const name = document.createElement('h3'); name.className = 'ws-plan-card__name'; name.textContent = card.name || '—';
    const state = document.createElement('span'); state.className = 'ws-plan-card__state';
    state.textContent = card.state === 'active' ? 'فعال' : card.state === 'expired' ? 'پایان‌یافته' : 'بدون اشتراک';
    head.append(name, state);
    box.append(eyebrow, head);
    if (card.starts_at || card.expires_at) {
      const facts = document.createElement('dl'); facts.className = 'ws-plan-card__facts';
      const row = (label, value) => { const box = document.createElement('div'); const dt = document.createElement('dt'); dt.textContent = label; const dd = document.createElement('dd'); dd.textContent = value; box.append(dt, dd); return box; };
      if (card.starts_at) facts.append(row('شروع', stampFa(card.starts_at)));
      if (card.expires_at) facts.append(row('پایان', stampFa(card.expires_at)));
      box.append(facts);
    }
    if (card.note) { const note = document.createElement('p'); note.className = 'ws-plan-card__note'; note.textContent = card.note; box.append(note); }
    return box;
  }
  function renderUsage() {
    const grid = root.querySelector('[data-ws-meters]');
    const facts = root.querySelector('[data-ws-resource-facts]');
    const planBox = root.querySelector('[data-ws-plan-card]');
    if (!grid || !facts) return;
    grid.replaceChildren(); facts.replaceChildren();
    const snapshot = usageSnapshot;
    if (!snapshot) return;
    const runtime = snapshot.runtime || {};
    const cards = Array.isArray(snapshot.cards) ? snapshot.cards : [];
    for (const card of cards) grid.append(meter(card));
    if (planBox) {
      planBox.replaceChildren();
      if (snapshot.plan_card) { planBox.append(planCard(snapshot.plan_card)); planBox.hidden = false; } else planBox.hidden = true;
    }
    const live = document.createElement('article'); live.className = 'ws-meter'; live.dataset.meter = 'live'; live.dataset.state = 'live';
    const liveLabel = document.createElement('h3'); liveLabel.className = 'ws-meter__label'; liveLabel.textContent = 'زمان اجرای جاری';
    const liveValue = document.createElement('p'); liveValue.className = 'ws-meter__value'; liveValue.dataset.wsRuntimeClock = ''; liveValue.textContent = runStartedAt ? ((performance.now() - runStartedAt) / 1000).toFixed(1) + 's' : '—';
    const liveNote = document.createElement('p'); liveNote.className = 'ws-meter__note';
    liveNote.textContent = runStartedAt ? 'اجرای در جریان؛ از لحظهٔ ارسال درخواست' : (result && result.usage && result.usage.elapsed_seconds !== undefined ? 'آخرین اجرا: ' + durationFa(result.usage.elapsed_seconds) : 'اجرایی در جریان نیست.');
    live.append(liveLabel, liveValue, liveNote);
    grid.append(live);
    const peak = Number(runtime.peak_memory_bytes || 0);
    const cpuMs = Number(runtime.cpu_millis || 0);
    const factRows = [
      ['حافظهٔ هر اجرا', runtime.memory_mb ? fa(runtime.memory_mb) + ' مگابایت' : '—'],
      ['بیشترین حافظهٔ این ماه', peak ? bytesLabelFa(peak) : '—'],
      ['پردازندهٔ مصرف‌شده', cpuMs ? durationFa(cpuMs / 1000) : '—'],
      ['نسخه‌ها', versionPolicy ? (versionPolicy.enabled ? (versionPolicy.limit ? 'تا ' + fa(versionPolicy.limit) + ' نسخه' : 'نامحدود') : 'در این پلن فعال نیست') : '—'],
      ['ترمینال', terminalPolicy ? (terminalPolicy.enabled ? (terminalPolicy.full ? 'کامل' : 'محدود') : 'در این پلن فعال نیست') : '—'],
      ['اجرای چندفایلی', multiFileState ? (multiFileState.granted ? (multiFileState.limit === null ? 'کامل' : 'تا ' + fa(multiFileState.limit) + ' فایل') : 'فقط فایل ورودی') : '—'],
      ['بازهٔ مصرف', snapshot.period ? stampFa(snapshot.period.start) + ' تا ' + stampFa(snapshot.period.end) : '—'],
    ];
    for (const [label, value] of factRows) {
      const box = document.createElement('div');
      const dt = document.createElement('dt'); dt.textContent = label;
      const dd = document.createElement('dd'); dd.textContent = value;
      if (value === '—' || value === 'در این پلن فعال نیست') dd.dataset.state = 'locked';
      box.append(dt, dd); facts.append(box);
    }
    // The status line belongs to loading and failure only; a successful read
    // has nothing to say, so it takes no room.
    const status = root.querySelector('[data-ws-resources-status]');
    if (status) {
      status.dataset.state = '';
      status.textContent = snapshot.notice || '';
      status.hidden = !snapshot.notice;
    }
  }
  const PLAN_NAMES = {free: 'رایگان', pro: 'پرو'};
  const planLabel = key => PLAN_NAMES[key] || key || '—';
  function stampFa(value) {
    if (!value) return '—';
    const date = new Date(String(value).replace(' ', 'T') + (String(value).endsWith('Z') ? '' : 'Z'));
    return Number.isNaN(date.getTime()) ? String(value) : date.toLocaleString('fa-IR', {dateStyle: 'medium', timeStyle: 'short'});
  }
  async function loadResources(force) {
    const status = root.querySelector('[data-ws-resources-status]');
    if (!force && usageSnapshot && Date.now() - usageAt < 15000) { renderUsage(); return; }
    if (status) { status.textContent = 'در حال خواندن مصرف منابع…'; status.dataset.state = 'loading'; status.hidden = false; }
    try {
      usageSnapshot = await request('/workspace/usage');
      usageAt = Date.now();
      renderUsage();
    } catch (error) {
      if (status) { status.textContent = 'خواندن مصرف منابع ممکن نشد: ' + error.message; status.dataset.state = 'error'; }
    }
  }
  root.querySelector('[data-ws-resources-refresh]')?.addEventListener('click', () => loadResources(true));
  /* The plan and its allowances are not a permanent badge in the top bar. They
     are shown where they are acted on — the resources view reads them live
     from /workspace/usage, and the project dialog names the plan. */
  /* ---------------------------------------------------------------------
     Layout: panel visibility and sizes belong to the user, so they are kept
     in this browser and restored on the next visit. A stored height or width
     outside what the viewport allows is clamped, never applied blindly.
     --------------------------------------------------------------------- */
  const stored = key => { try { return localStorage.getItem(key); } catch (_) { return null; } };
  const store = (key, value) => { try { localStorage.setItem(key, String(value)); } catch (_) {} };
  // The dock's ceiling is the stylesheet's own: `max(180px, min(var(--ws-dock-h),
  // 58%))` of the workbench. The script reads the same element the stylesheet
  // measures, so the handle stops exactly where the panel stops and the stored
  // height is the height on screen. The workbench's height does not change
  // during a dock drag — the panel is a layer, not a row — so measuring it here
  // cannot make a stored preference depend on when the gesture happened.
  function dockCeiling() {
    const measured = workbench ? workbench.getBoundingClientRect().height : 0;
    const basis = measured > 0 ? measured : window.innerHeight - 56;
    return Math.max(180, Math.round(basis * 0.58));
  }
  function applyStoredLayout() {
    const width = Number(stored('wsSidebarWidth') || stored('wsExplorerWidth'));
    // A saved width is clamped to the same range the drag uses, so a value
    // stored under an older layout cannot open the panel wider than the
    // editor floor allows.
    if (width > 0) root.style.setProperty('--ws-side-w', Math.max(240, Math.min(460, Math.round(width))) + 'px');
    const height = Number(stored('wsBottomHeight'));
    if (height >= 140) root.style.setProperty('--ws-dock-h', Math.min(height, dockCeiling()) + 'px');
    const theme = stored('wsCodeTheme');
    const scroller = root.querySelector('[data-ws-code-wrap]');
    if (scroller && (theme === 'dark' || theme === 'light')) scroller.dataset.theme = theme;
    const themeSelect = root.querySelector('[data-ws-theme]');
    if (themeSelect && (theme === 'dark' || theme === 'light')) themeSelect.value = theme;
    // A font size is a Professional setting: without that capability the editor
    // keeps its default size instead of applying a value the plan excludes.
    const size = Number(stored('wsCodeSize'));
    if (scroller && size >= 12 && size <= 20 && can('editor.advanced_settings')) scroller.style.setProperty('--ws-code-size', size + 'px');
    const fontSelect = root.querySelector('[data-ws-font]');
    if (fontSelect && size >= 12 && size <= 20) fontSelect.value = String(size);
    // The dock starts closed: the editor is what the reader came for, and an
    // empty reserved strip under it is height the code never gets back. The
    // last tab is still remembered, so a reader who opens the dock gets the
    // pane they left, but only an explicit saved open is restored on entry.
    const lastTab = stored('wsBottomTab');
    const dockable = lastTab && !sidePanes.has(lastTab);
    if (dockable) selectPane(lastTab);
    else if (!capabilities || capabilities.terminal !== false) selectPane('terminal');
    else selectPane('output');
    if (stored('wsBottomOpen') === '1') openBottom(false); else closeBottom(false);
    // The sidebar keeps one view at a time and remembers which one. A narrow
    // screen starts with it closed so the editor is the first thing on screen.
    const view = stored('wsSideView');
    currentView = view && sideTitles[view] ? view : 'explorer';
    syncActivity(currentView);
    if (window.innerWidth <= 1024) setSidebar(false, false);
    else setSidebar(stored('wsSidebarOpen') !== '0', false);
    syncMobile();
  }
  root.querySelector('[data-ws-font]')?.addEventListener('change', event => {
    const select = event.currentTarget;
    const size = Number(select.value);
    if (!can('editor.advanced_settings')) { select.value = '15'; message('اندازهٔ قلم ویرایشگر قابلیت پلن پرو است.', 'warning'); return; }
    const scroller = root.querySelector('[data-ws-code-wrap]');
    if (scroller && size >= 12 && size <= 20) scroller.style.setProperty('--ws-code-size', size + 'px');
    store('wsCodeSize', size);
  });
  root.querySelector('[data-ws-theme]')?.addEventListener('change', event => {
    const scroller = root.querySelector('[data-ws-code-wrap]');
    if (scroller) scroller.dataset.theme = event.currentTarget.value;
    store('wsCodeTheme', event.currentTarget.value);
  });
  /* Resizing: pointer drag plus arrow keys, so both a mouse and a keyboard can
     size the panels. The last size is written when the drag ends. */
  function makeResizer(node) {
    if (!node) return;
    const kind = node.dataset.wsResize;
    const horizontal = kind === 'sidebar';
    const apply = value => {
      // The narrow end keeps the tree readable; the wide end stops before the
      // editor column would drop under its own floor.
      if (horizontal) root.style.setProperty('--ws-side-w', Math.max(240, Math.min(460, Math.round(value))) + 'px');
      else {
        const max = dockCeiling();
        root.style.setProperty('--ws-dock-h', Math.max(180, Math.min(max, Math.round(value))) + 'px');
      }
    };
    const current = () => {
      if (horizontal) return parseFloat(getComputedStyle(root).getPropertyValue('--ws-side-w')) || 292;
      const stored = parseFloat(getComputedStyle(root).getPropertyValue('--ws-dock-h')) || 420;
      return Math.min(stored, dockCeiling());
    };
    const persist = () => store(horizontal ? 'wsSidebarWidth' : 'wsBottomHeight', Math.round(current()));
    node.addEventListener('pointerdown', event => {
      if (event.button !== 0) return;
      event.preventDefault();
      node.setPointerCapture(event.pointerId);
      node.dataset.active = 'true'; root.dataset.dragging = 'true';
      const startX = event.clientX, startY = event.clientY, startValue = current();
      // The sidebar sits at the reading-start edge, so dragging toward the
      // editor widens it; the direction of that gesture flips with the layout.
      const dir = getComputedStyle(root).direction === 'rtl' ? -1 : 1;
      const move = moveEvent => apply(startValue + (horizontal ? dir * (moveEvent.clientX - startX) : startY - moveEvent.clientY));
      const up = () => {
        node.removeEventListener('pointermove', move);
        node.removeEventListener('pointerup', up);
        node.removeEventListener('pointercancel', up);
        delete node.dataset.active; delete root.dataset.dragging;
        persist();
      };
      node.addEventListener('pointermove', move);
      node.addEventListener('pointerup', up);
      node.addEventListener('pointercancel', up);
    });
    node.addEventListener('keydown', event => {
      const keys = horizontal ? ['ArrowLeft', 'ArrowRight'] : ['ArrowUp', 'ArrowDown'];
      if (!keys.includes(event.key) && event.key !== 'Home') return;
      event.preventDefault();
      if (event.key === 'Home') apply(horizontal ? 292 : 420);
      else {
        const step = event.key === 'ArrowRight' || event.key === 'ArrowDown' ? 24 : -24;
        apply(current() + (horizontal ? step : -step));
      }
      persist();
    });
  }
  root.querySelectorAll('[data-ws-resize]').forEach(makeResizer);
  function syncMobile() {
    const phone = window.innerWidth <= 900;
    if (!phone) delete root.dataset.mobile;
    else if (!['editor', 'explorer', 'bottom'].includes(root.dataset.mobile)) root.dataset.mobile = 'editor';
    root.querySelectorAll('[data-ws-mobile-view]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.wsMobileView === (root.dataset.mobile || 'editor'))));
  }
  function setMobileView(view) {
    if (!['editor', 'explorer', 'bottom'].includes(view)) view = 'editor';
    root.dataset.mobile = view;
    if (view === 'bottom') openBottom();
    if (view === 'explorer') setSidebar(true);
    if (view === 'editor' && window.innerWidth <= 900) setSidebar(false, false);
    syncMobile();
    // Coming back to the code surface is a layout change: the line highlight,
    // breadcrumbs and minimap were measured against the view that was on screen
    // before, so they are repainted against the frame that is visible now.
    if (view === 'editor') editorPainted();
  }
  root.querySelectorAll('[data-ws-mobile-view]').forEach(button => button.addEventListener('click', () => {
    const view = button.dataset.wsMobileView;
    // The editor button asks for the code surface. A picture left open from the
    // explorer is not code, so the view falls back to the last file the editor
    // can show — a notebook included — instead of showing the same image again.
    if (view === 'editor' && selected && !openableFile(selected)) {
      const fallback = firstOpenableFile();
      if (fallback) select(fallback);
    }
    setMobileView(view);
  }));
  // The preview covers the code frame, so it carries its own way back: without
  // one, a phone reader who opened a chart has no control that returns to code.
  root.querySelector('[data-ws-image-back]')?.addEventListener('click', () => {
    const fallback = firstOpenableFile();
    if (fallback) select(fallback);
    else message('در این پروژه فایل متنی برای ویرایش نیست.', 'warning');
  });
  root.querySelector('[data-ws-bottom-close]')?.addEventListener('click', () => {
    // On a phone the bottom panel is a full view; closing it returns to the
    // editor instead of leaving an empty screen behind. Above that width the
    // dock is a real panel and closing it is what restores the editor's height.
    if (window.innerWidth <= 900) setMobileView('editor'); else closeBottom();
  });
  /* Between 901px and 1024px the sidebar is a drawer over the editor with a dim
     layer (`.ws-ide[data-sidebar=open]::after`). A pseudo-element has no target
     of its own, so a click on that layer arrives with the workbench as its
     target; closing on it is the outside-click a drawer is expected to have. */
  workbench.addEventListener('click', event => {
    if (window.innerWidth <= 900 || window.innerWidth > 1024) return;
    if (event.target !== workbench) return;
    if (workbench.dataset.sidebar === 'open') setSidebar(false);
  });
  /* The dock's size button walks three states instead of flipping between two
     heights: normal, maximized (the workbench's whole height, the editor
     collapsed but still mounted) and minimized (the tab strip only). The state
     is a row contract in CSS, so it cannot leave the editor with a negative
     height on a short screen the way a pixel toggle could. */
  const DOCK_SIZES = ['normal', 'maximized', 'minimized'];
  const DOCK_SIZE_LABELS = {
    normal: 'بزرگ‌کردن پنل پایین',
    maximized: 'بازگرداندن پنل پایین به اندازهٔ عادی',
    minimized: 'بازگرداندن پنل پایین',
  };
  function setDockSize(size) {
    if (!workbench) return;
    const next = DOCK_SIZES.includes(size) ? size : 'normal';
    if (next === 'normal') delete workbench.dataset.dockSize; else workbench.dataset.dockSize = next;
    const button = root.querySelector('[data-ws-bottom-size]');
    if (button) {
      button.dataset.size = next;
      button.setAttribute('aria-label', DOCK_SIZE_LABELS[next]);
      button.title = DOCK_SIZE_LABELS[next];
    }
  }
  root.querySelector('[data-ws-bottom-size]')?.addEventListener('click', () => {
    const current = workbench?.dataset.dockSize || 'normal';
    const next = current === 'normal' ? 'maximized' : current === 'maximized' ? 'minimized' : 'normal';
    setDockSize(next);
    if (next === 'normal') store('wsBottomHeight', Math.round(parseFloat(getComputedStyle(root).getPropertyValue('--ws-dock-h')) || 420));
  });
  window.addEventListener('resize', () => { syncMobile(); syncVisibleHeight(); editorPainted(); }, {passive: true});
  /* A phone keyboard shrinks only the visual viewport: the layout viewport keeps
     its height, so a frame measured in dvh keeps its lower rows behind the keys.
     The height the keyboard leaves is published on the page, where the shell
     reads it (see .ws-typing in workspace.css). Without a visual viewport — or
     with no keyboard — the property is removed and the frame is its own height. */
  function syncVisibleHeight() {
    const view = window.visualViewport;
    if (!view) return;
    const covered = window.innerHeight - view.height;
    const typing = window.innerWidth <= 900 && view.height > 0 && covered > 120;
    document.body.classList.toggle('ws-typing', typing);
    if (typing) document.body.style.setProperty('--ws-visible', Math.round(view.height) + 'px');
    else document.body.style.removeProperty('--ws-visible');
  }
  window.visualViewport?.addEventListener('resize', () => {
    syncVisibleHeight();
    editorPainted();
    // The keyboard just took a share of the screen; the row being typed must
    // still be inside the frame, not behind the keys.
    keepCaretInView();
  }, {passive: true});
  syncVisibleHeight();
  /* A touch drag that starts inside a text field belongs to the reader's
     scrolling, not to the browser's caret: a phone has no scrollbar to grab, and
     a textarea that follows the finger selects text instead of moving the frame,
     which is why a long file could not be scrolled on a phone. A mostly vertical
     drag now moves the nearest code or notebook scroller exactly as a mouse wheel
     would; a mostly horizontal drag is left to the browser, so selecting and
     dragging the caret still work. */
  let touchPan = null;
  const panScope = target => (target instanceof Element ? target.closest('.ws-editor-scroll,.ws-nb-cells') : null);
  function touchPanEnd() { touchPan = null; }
  root.addEventListener('touchstart', event => {
    touchPan = null;
    if (event.touches.length !== 1) return;
    const scroller = panScope(event.target);
    if (!scroller) return;
    const touch = event.touches[0];
    touchPan = {scroller, x: touch.clientX, y: touch.clientY, top: scroller.scrollTop, left: scroller.scrollLeft, active: false};
  }, {passive: true});
  root.addEventListener('touchmove', event => {
    if (!touchPan || event.touches.length !== 1) return;
    const touch = event.touches[0];
    const dx = touch.clientX - touchPan.x;
    const dy = touch.clientY - touchPan.y;
    if (!touchPan.active) {
      // A pan is a mostly vertical drag; a clearly sideways drag is a text
      // selection and stays native. The threshold is small and the ratio loose
      // because a thumb rarely travels straight: an angled swipe that leaned
      // 15% sideways used to be read as a selection, so the frame never moved.
      if (Math.abs(dy) < 6 || Math.abs(dy) < Math.abs(dx) * 0.85) return;
      touchPan.active = true;
    }
    if (event.cancelable) event.preventDefault();
    touchPan.scroller.scrollTop = touchPan.top - dy;
    touchPan.scroller.scrollLeft = touchPan.left - dx;
  }, {passive: false});
  root.addEventListener('touchend', touchPanEnd, {passive: true});
  root.addEventListener('touchcancel', touchPanEnd, {passive: true});
  /* ---------------------------------------------------------------------
     Editor capabilities. The page receives its tier, every granted capability
     name and the saved settings from the server; Standard features are always
     on, Professional ones are only initialised when their name is in that
     list. Every Pro action that touches project data is checked again on the
     server by the same catalogue, so editing the page cannot grant it.
     --------------------------------------------------------------------- */
  const editorTier = root.dataset.wsEditorTier || 'standard';
  const editorFeatureSet = new Set(String(root.dataset.wsEditorFeatures || '').split(',').filter(Boolean));
  // Revocation is one-way for the life of the page: once the server has said the
  // account no longer owns a Professional capability, the page stops offering
  // every Professional control until the next server render.
  const can = feature => !editorGate.revoked && editorFeatureSet.has(feature);
  // The server also says whether its formatter binary is installed. When it is
  // not, the Pro formatting control stays disabled instead of failing on use.
  const formatterReady = root.dataset.wsEditorFormatter !== '0';
  let editorSettings = {font_size: 14, tab_size: 4, minimap: true, word_wrap: false, line_highlight: true, bracket_colors: true, whitespace: false, sticky_scroll: true, breadcrumbs: true};
  try { Object.assign(editorSettings, JSON.parse(root.dataset.wsEditorSettings || '{}') || {}); } catch (_) { /* the defaults above stay */ }
  const professional = () => can('editor.advanced_settings');
  // A Professional setting is only read when its capability is granted; a Free
  // page falls back to the Standard behaviour instead of honouring it.
  const setting = (key, fallback) => professional() ? Boolean(editorSettings[key] ?? fallback) : fallback;
  const indentUnit = () => ' '.repeat(professional() ? Math.max(2, Math.min(8, Number(editorSettings.tab_size) || 4)) : 4);
  const decodeSafe = name => { try { return decode(files[name].data); } catch (_) { return ''; } };
  const lineHeight = () => parseFloat(getComputedStyle(code).lineHeight) || 24;
  let wrapOverride = null;
  const wrapped = () => wrapOverride === null ? (professional() && Boolean(editorSettings.word_wrap)) : wrapOverride;

  let bracketMarks = new Map();
  function bracketMarksFor(text, caret) {
    const marks = new Map();
    const openers = '([{', closers = ')]}';
    const pairs = {'(': ')', '[': ']', '{': '}'};
    const back = {')': '(', ']': '[', '}': '{'};
    let at = -1;
    if (openers.includes(text[caret] || '')) at = caret;
    else if (caret > 0 && closers.includes(text[caret - 1] || '')) at = caret - 1;
    if (at < 0) return marks;
    const open = text[at], close = pairs[open] || back[open];
    const forward = openers.includes(open) && pairs[open] !== undefined;
    let depth = 0, found = -1;
    if (forward) {
      for (let i = at; i < text.length; i++) {
        if (text[i] === open) depth++;
        else if (text[i] === close) { depth--; if (depth === 0) { found = i; break; } }
      }
    } else {
      for (let i = at; i >= 0; i--) {
        if (text[i] === close) depth++;
        else if (text[i] === open) { depth--; if (depth === 0) { found = i; break; } }
      }
    }
    marks.set(at, found >= 0 ? 'tok-bracket-pair' : 'tok-bracket-bad');
    if (found >= 0) marks.set(found, 'tok-bracket-pair');
    return marks;
  }
  function refreshBracketMarks() { bracketMarks = bracketMarksFor(code.value, code.selectionStart); }
  function paintOptions(marks = bracketMarks) {
    return {
      marks,
      // Bracket colouring and whitespace rendering are Pro capabilities with
      // their own settings; a Free page paints neither.
      colors: can('editor.bracket_pair_colorization') && (professional() ? Boolean(editorSettings.bracket_colors) : true),
      whitespace: can('editor.advanced_whitespace') && professional() && Boolean(editorSettings.whitespace),
    };
  }

  const editorHostNode = root.querySelector('.ws-editor-host');
  const editorScrollNode = root.querySelector('[data-ws-code-wrap]');
  const minimapNode = root.querySelector('[data-ws-minimap]');
  const minimapCanvas = root.querySelector('[data-ws-minimap-canvas]');
  const crumbsNode = root.querySelector('[data-ws-breadcrumbs]');
  const stickyNode = root.querySelector('[data-ws-sticky]');
  const splitNode = root.querySelector('[data-ws-split]');
  const codeAreaNode = code.closest('.ws-code-area');
  let lineHighlight = null;
  if (codeAreaNode) {
    lineHighlight = document.createElement('div');
    lineHighlight.className = 'ws-line-highlight';
    lineHighlight.hidden = true;
    codeAreaNode.insertBefore(lineHighlight, codeAreaNode.firstChild);
  }

  /* --- Standard editing: indentation, pairs, line operations ------------ */
  function blockLines(start, end) {
    const text = code.value;
    const first = text.lastIndexOf('\n', Math.max(0, start - 1)) + 1;
    let last = text.indexOf('\n', end);
    if (last < 0) last = text.length;
    return {first, last, lines: text.slice(first, last).split('\n')};
  }
  function editorIndent(outdent) {
    const text = code.value, start = code.selectionStart, end = code.selectionEnd;
    const unit = indentUnit();
    const {first, lines} = blockLines(start, end);
    if (start === end && !outdent) {
      code.setRangeText(unit, start, end, 'end');
      markDirty(); updateLines(); cursorLabel();
      return;
    }
    let cursorStart = start, cursorEnd = end, offset = first;
    const positions = lines.map(line => { const at = offset; offset += line.length + 1; return at; });
    for (let i = lines.length - 1; i >= 0; i--) {
      if (!lines[i].trim() && lines.length > 1) continue;
      const pos = positions[i];
      if (outdent) {
        const match = /^(\t| +)/.exec(lines[i]);
        if (!match) continue;
        const remove = Math.min(match[0] === '\t' ? 1 : match[0].length, unit.length);
        code.setRangeText('', pos, pos + remove, 'preserve');
        if (pos < cursorStart) cursorStart = Math.max(pos, cursorStart - remove);
        if (pos < cursorEnd) cursorEnd = Math.max(pos, cursorEnd - remove);
      } else {
        code.setRangeText(unit, pos, pos, 'end');
        if (pos < cursorStart) cursorStart += unit.length;
        cursorEnd += unit.length;
      }
    }
    code.setSelectionRange(Math.max(0, cursorStart), Math.max(0, cursorEnd));
    markDirty(); updateLines(); cursorLabel();
  }
  function editorNewline(event) {
    const text = code.value, start = code.selectionStart, end = code.selectionEnd;
    if (start !== end) return;
    const lineStart = text.lastIndexOf('\n', start - 1) + 1;
    const before = text.slice(lineStart, start);
    const indent = /^[ \t]*/.exec(before)[0];
    const body = before.trimEnd();
    if (!body) return;
    const extra = /(:|\(|\[|\{)$/.test(body) ? indentUnit() : '';
    event.preventDefault();
    code.setRangeText('\n' + indent + extra, start, end, 'end');
    markDirty(); updateLines(); cursorLabel();
  }
  const PAIRS = {'(': ')', '[': ']', '{': '}', '"': '"', "'": "'"};
  function editorPair(event) {
    const key = event.key, start = code.selectionStart, end = code.selectionEnd;
    if (PAIRS[key]) {
      // Inside a word a quote is text, not a pair.
      if ((key === '"' || key === "'") && /[\w]/.test(code.value[start - 1] || '')) return;
      event.preventDefault();
      const picked = code.value.slice(start, end);
      if (picked) {
        code.setRangeText(key + picked + PAIRS[key], start, end, 'end');
        code.setSelectionRange(start + 1, start + 1 + picked.length);
      } else {
        code.setRangeText(key + PAIRS[key], start, end, 'end');
        code.setSelectionRange(start + 1, start + 1);
      }
      markDirty(); updateLines(); cursorLabel();
      return;
    }
    const closers = {')': '(', ']': '[', '}': '{'};
    if (closers[key] && start === end && code.value[start] === key) {
      event.preventDefault();
      code.setSelectionRange(start + 1, start + 1);
      cursorLabel();
    }
  }
  function toggleComment() {
    const text = code.value, start = code.selectionStart, end = code.selectionEnd;
    const {first, last, lines} = blockLines(start, end);
    const meaningful = lines.filter(line => line.trim());
    if (!meaningful.length) return;
    const allCommented = meaningful.every(line => /^\s*#/.test(line));
    const next = lines.map(line => {
      if (!line.trim()) return line;
      if (allCommented) return line.replace(/^(\s*)#\s?/, '$1');
      const indent = /^\s*/.exec(line)[0];
      return indent + '# ' + line.slice(indent.length);
    }).join('\n');
    code.setRangeText(next, first, last, 'select');
    markDirty(); updateLines(); cursorLabel();
  }
  function duplicateLine() {
    const text = code.value, caret = code.selectionEnd;
    const start = text.lastIndexOf('\n', Math.max(0, caret - 1)) + 1;
    let end = text.indexOf('\n', caret);
    if (end < 0) end = text.length;
    const line = text.slice(start, end);
    code.setRangeText('\n' + line, end, end, 'end');
    markDirty(); updateLines(); cursorLabel();
  }
  // Ctrl+Shift+K removes the line the caret is on, or every line the selection
  // touches, and leaves the caret where the first removed line began.
  function deleteLine() {
    const text = code.value;
    const start = text.lastIndexOf('\n', Math.max(0, code.selectionStart - 1)) + 1;
    let end = text.indexOf('\n', code.selectionEnd);
    end = end < 0 ? text.length : end + 1;
    code.setRangeText('', start, end, 'end');
    code.setSelectionRange(start, Math.min(start, code.value.length));
    markDirty(); updateLines(); cursorLabel();
  }
  function moveLine(direction) {
    const text = code.value, caret = code.selectionStart;
    const start = text.lastIndexOf('\n', Math.max(0, caret - 1)) + 1;
    let end = text.indexOf('\n', caret);
    if (end < 0) end = text.length;
    const line = text.slice(start, end);
    if (direction < 0) {
      if (start === 0) return;
      const prevStart = text.lastIndexOf('\n', start - 2) + 1;
      const prev = text.slice(prevStart, start - 1);
      code.setRangeText(line + '\n' + prev, prevStart, end, 'end');
      const nextCaret = prevStart + line.length + 1 + (caret - start);
      code.setSelectionRange(nextCaret, nextCaret);
    } else {
      if (end >= text.length) return;
      const nextEnd = text.indexOf('\n', end + 1);
      const stop = nextEnd < 0 ? text.length : nextEnd;
      const nextLine = text.slice(end + 1, stop);
      code.setRangeText(nextLine + '\n' + line, start, stop, 'end');
      const nextCaret = start + nextLine.length + 1 + (caret - start);
      code.setSelectionRange(nextCaret, nextCaret);
    }
    markDirty(); updateLines(); cursorLabel();
  }
  function toggleWrap() {
    wrapOverride = !wrapped();
    applyEditorSettings();
    message(wrapped() ? 'شکستن خطوط روشن شد.' : 'شکستن خطوط خاموش شد.');
  }

  /* --- Go to line -------------------------------------------------------- */
  const gotoDialog = root.querySelector('[data-ws-goto-dialog]');
  const gotoInput = root.querySelector('[data-ws-goto-input]');
  const gotoNote = root.querySelector('[data-ws-goto-note]');
  // Dialog open/close come from the page-level helpers above; the editor uses
  // the same <dialog> behaviour as the other popups.
  function gotoLine(number) {
    const list = code.value.split('\n');
    const wanted = Number(number);
    if (!Number.isInteger(wanted) || wanted < 1 || wanted > list.length) return false;
    let offset = 0;
    for (let i = 1; i < wanted; i++) offset += list[i - 1].length + 1;
    code.focus();
    code.setSelectionRange(offset, offset);
    revealLine(wanted);
    cursorLabel(); refreshBracketMarks(); paintCode(); editorScrolled();
    return true;
  }
  function attemptGoto() {
    const count = code.value.split('\n').length;
    if (!gotoInput) return;
    if (!gotoLine(gotoInput.value)) {
      gotoNote.textContent = 'شمارهٔ خط باید عددی بین ۱ و ' + fa(count) + ' باشد.';
      gotoNote.dataset.state = 'error';
      gotoInput.focus(); gotoInput.select();
      return;
    }
    gotoNote.textContent = ''; gotoNote.dataset.state = '';
    closeDialog(gotoDialog);
  }
  function openGoto() {
    if (!gotoDialog || !gotoInput) return;
    const row = code.value.slice(0, code.selectionStart).split('\n').length;
    gotoInput.value = String(row);
    gotoNote.textContent = ''; gotoNote.dataset.state = '';
    openDialog(gotoDialog);
    gotoInput.focus(); gotoInput.select();
  }
  if (gotoInput) gotoInput.addEventListener('keydown', event => { if (event.key === 'Enter') { event.preventDefault(); attemptGoto(); } });
  root.querySelector('[data-ws-goto-go]')?.addEventListener('click', attemptGoto);
  if (gotoDialog) gotoDialog.addEventListener('submit', event => { event.preventDefault(); closeDialog(gotoDialog); });

  /* --- Find modes (Professional advanced find and replace) --------------- */
  let findPatternError = false;
  const findCaseNode = root.querySelector('[data-ws-find-case]');
  const findWordNode = root.querySelector('[data-ws-find-word]');
  const findRegexNode = root.querySelector('[data-ws-find-regex]');
  const findModesNode = root.querySelector('[data-ws-find-modes]');
  if (findModesNode) findModesNode.hidden = !can('editor.advanced_find_replace');
  function findModes() {
    if (!can('editor.advanced_find_replace')) return {case: false, word: false, regex: false};
    return {case: Boolean(findCaseNode && findCaseNode.checked), word: Boolean(findWordNode && findWordNode.checked), regex: Boolean(findRegexNode && findRegexNode.checked)};
  }
  function matchLengthAt(position) {
    const needle = findInput.value;
    const modes = findModes();
    if (!modes.regex) return needle.length;
    try {
      const hit = code.value.slice(position).match(new RegExp('^(?:' + needle + ')', modes.case ? '' : 'i'));
      return hit && hit[0] ? hit[0].length : needle.length;
    } catch (_) { return needle.length; }
  }
  [findCaseNode, findWordNode, findRegexNode].forEach(node => node?.addEventListener('change', () => refreshFind(false)));

  /* --- Minimap (Professional) ------------------------------------------- */
  function renderMinimap() {
    if (!minimapNode || !minimapCanvas || minimapNode.hidden) return;
    const width = minimapNode.clientWidth, height = minimapNode.clientHeight;
    if (!width || !height) return;
    const context = minimapCanvas.getContext('2d');
    if (!context) return;
    const dpr = Math.min(2, window.devicePixelRatio || 1);
    minimapCanvas.width = Math.round(width * dpr);
    minimapCanvas.height = Math.round(height * dpr);
    context.setTransform(dpr, 0, 0, dpr, 0, 0);
    context.clearRect(0, 0, width, height);
    const list = code.value.split('\n');
    if (list.length > 6000) return;
    const dark = editorScrollNode?.dataset.theme === 'dark';
    const rowHeight = Math.min(3, Math.max(1, height / Math.max(1, list.length)));
    const unit = width / 96;
    for (let i = 0; i < list.length; i++) {
      const line = list[i];
      if (!line.trim()) continue;
      const indent = line.length - line.trimStart().length;
      const length = Math.min(line.trim().length, 88);
      context.fillStyle = /^\s*(?:async\s+def|def|class)\b/.test(line) ? (dark ? '#C59BF0' : '#6A0DAD')
        : /^\s*#/.test(line) ? (dark ? '#8A8399' : '#9AA1AB')
        : /^\s*(?:import|from)\b/.test(line) ? (dark ? '#A9C4DE' : '#3F4B57')
        : (dark ? '#7C7189' : '#B9AFC4');
      context.fillRect(4 + indent * unit * 0.9, i * rowHeight, Math.max(1, length * unit), Math.max(1, rowHeight - 0.4));
    }
    const box = editorScrollNode;
    const total = Math.max(1, box ? box.scrollHeight : 1);
    const viewTop = ((box ? box.scrollTop : 0) / total) * height;
    const viewHeight = Math.max(6, ((box ? box.clientHeight : height) / total) * height);
    context.fillStyle = dark ? 'rgba(255,255,255,.10)' : 'rgba(106,13,173,.08)';
    context.fillRect(0, viewTop, width, viewHeight);
  }
  minimapNode?.addEventListener('click', event => {
    const bounds = minimapNode.getBoundingClientRect();
    const ratio = Math.min(1, Math.max(0, (event.clientY - bounds.top) / bounds.height));
    if (editorScrollNode) editorScrollNode.scrollTop = Math.max(0, ratio * editorScrollNode.scrollHeight - editorScrollNode.clientHeight / 2);
    editorScrolled();
  });

  /* --- Breadcrumbs, sticky block header, current-line highlight ---------- */
  function symbolPath() {
    const chain = [];
    for (const line of code.value.slice(0, code.selectionStart).split('\n')) {
      const header = /^(\s*)(?:async\s+def|def|class)\s+([A-Za-z_]\w*)/.exec(line);
      if (!header) continue;
      const indent = header[1].replace(/\t/g, '    ').length;
      while (chain.length && chain[chain.length - 1].indent >= indent) chain.pop();
      chain.push({indent, name: header[2]});
    }
    return chain.slice(-3).map(entry => entry.name);
  }
  function renderBreadcrumbs() {
    if (!crumbsNode || crumbsNode.hidden) return;
    const parts = [];
    if (selected) {
      const segments = selected.split('/');
      segments.forEach((segment, index) => {
        if (index) parts.push('<span aria-hidden="true">›</span>');
        parts.push(index === segments.length - 1 ? '<b>' + escapeHtml(segment) + '</b>' : escapeHtml(segment));
      });
    }
    const context = symbolPath();
    if (context.length) { parts.push('<span aria-hidden="true">›</span>'); parts.push(context.map(escapeHtml).join(' › ')); }
    crumbsNode.innerHTML = parts.join(' ');
  }
  function renderSticky() {
    if (!stickyNode || stickyNode.hidden) return;
    // The minimap reads the frame that actually scrolls. The line highlight
    // below sits in the text's own coordinates, so it takes the row and the
    // scroll offset from the same box the reader moves.
    const scrolled = editorScrollNode ? editorScrollNode.scrollTop : 0;
    const list = code.value.split('\n');
    const first = Math.min(list.length - 1, Math.max(0, Math.floor(scrolled / lineHeight())));
    const current = list[first] || '';
    const currentIndent = current.length - current.trimStart().length;
    let label = '';
    for (let i = first - 1; i >= 0; i--) {
      const line = list[i];
      if (!line.trim()) continue;
      const indent = line.length - line.trimStart().length;
      if (/^\s*(?:async\s+def|def|class)\b/.test(line) && indent < Math.max(1, currentIndent)) { label = line.trimEnd(); break; }
    }
    stickyNode.textContent = label;
  }
  function renderLineHighlight() {
    if (!lineHighlight) return;
    const visible = professional() && setting('line_highlight', true);
    if (!visible || !selected || code.disabled) { lineHighlight.hidden = true; return; }
    const row = code.value.slice(0, code.selectionStart).split('\n').length - 1;
    const height = lineHeight();
    // The highlight is a child of the code area, so its top is the row's own
    // offset — the frame's scroll is already applied to the whole area.
    const top = 12 + row * height;
    lineHighlight.style.top = top + 'px';
    lineHighlight.style.height = height + 'px';
    const box = editorScrollNode;
    if (!box) { lineHighlight.hidden = false; return; }
    lineHighlight.hidden = top + height < box.scrollTop || top > box.scrollTop + box.clientHeight;
  }
  function editorPainted() {
    fitCodeArea(code.closest('.ws-code-area'), root.querySelector('[data-ws-code-wrap]'));
    renderMinimap(); renderLineHighlight(); renderBreadcrumbs(); renderSticky();
  }
  // The editor's own height changes when the dock, the sidebar or the window
  // does, and the click surface has to follow it rather than keep the height it
  // had when the file opened.
  if (typeof ResizeObserver === 'function' && editorScrollNode) {
    new ResizeObserver(() => {
      fitCodeArea(codeAreaNode, editorScrollNode);
      if (splitCode && splitWrapNode) fitCodeArea(splitCode.closest('.ws-code-area'), splitWrapNode);
    }).observe(editorScrollNode);
  }
  function editorScrolled() { renderSticky(); renderLineHighlight(); renderMinimap(); }
  // Bring a row into view without moving the caret: the scroll belongs to the
  // frame, so the row's top is measured against the frame's own scroll offset.
  function revealLine(row) {
    const box = editorScrollNode;
    if (!box) return;
    const height = lineHeight();
    const top = 12 + Math.max(0, row - 1) * height;
    if (top < box.scrollTop + height || top + height > box.scrollTop + box.clientHeight) {
      box.scrollTop = Math.max(0, top - height * 2);
    }
    editorScrolled();
  }
  // The field is as tall as the file, so the browser has nothing of its own to
  // scroll: without this the caret walks below the visible band while the reader
  // types, and the frame stays where it was. The row is brought back to the
  // middle band the way revealLine does it, but only when it is really outside.
  function keepCaretInView() {
    const box = editorScrollNode;
    if (!box || document.activeElement !== code) return;
    const height = lineHeight();
    const row = code.value.slice(0, code.selectionStart).split('\n').length - 1;
    const top = 12 + row * height;
    const pad = height;
    if (top < box.scrollTop + pad) box.scrollTop = Math.max(0, top - pad);
    else if (top + height > box.scrollTop + box.clientHeight - pad) box.scrollTop = top + height - box.clientHeight + pad;
    editorScrolled();
  }
  function editorCaretMoved() { refreshBracketMarks(); paintCode(); cursorLabel(); keepCaretInView(); }

  /* --- Split editor (Professional) -------------------------------------- */
  let splitPath = '', splitCode = null, splitHighlight = null, splitLines = null, splitLine = null, splitWrapNode = null;
  // The second pane exists in a notebook project too. There the notebook owns
  // the main side and the second pane holds a code file beside it, so a helper
  // module can be edited while the cells stay on screen. The surface tells CSS
  // which layout to draw through one attribute, and it is removed again the
  // moment the pane closes.
  function syncSplitSurface() {
    const main = root.querySelector('.ws-main');
    if (!main) return;
    if (splitNode && !splitNode.hidden) main.dataset.wsSplit = 'on';
    else delete main.dataset.wsSplit;
  }
  // Closing the second pane keeps whatever the first pane holds; only the
  // second pane and its own file are let go, and the caret returns to the main
  // editor so the next keystroke lands somewhere visible.
  function closeSplitPane(quiet) {
    if (!splitNode || splitNode.hidden) return;
    splitNode.hidden = true;
    setActivePane('main');
    syncSplitSurface();
    if (!quiet) message('پنل مقابل بسته شد؛ ویرایشگر اصلی و فایل باز آن دست‌نخورده ماند.');
  }
  // Close All is the pane plus every other tab: the main editor's own file is
  // the one thing it never closes, which is what keeps its state intact. Tabs
  // holding unsaved text are named in the confirmation before anything closes.
  async function closeAllSplit() {
    const others = openFiles.filter(name => name !== selected);
    const dirtyOthers = others.filter(name => dirtySet.has(name));
    if (dirtyOthers.length && !(await askConfirm({title: 'بستن همهٔ پنل‌ها', body: 'ویرایشگر دوقسمتی بسته می‌شود و ' + fa(dirtyOthers.length) + ' تب دیگر که تغییر ذخیره‌نشده دارند کنار گذاشته می‌شوند. فایل اصلی باز می‌ماند.', confirm: 'بستن همه'}))) return;
    closeSplitPane(true);
    others.forEach(name => {
      dirtySet.delete(name); buffers.delete(name); splitForget(name);
      const at = openFiles.indexOf(name); if (at >= 0) openFiles.splice(at, 1);
    });
    if (selected) select(selected); else loadFile('');
    message('ویرایشگر دوقسمتی و تب‌های دیگر بسته شدند؛ فایل اصلی باز است.');
  }
  function splitMenu(anchor) {
    const others = openFiles.filter(name => name !== selected);
    openMenu([
      {label: 'مدیریت ویرایشگر دوقسمتی', heading: true},
      {label: 'بستن فایل مقابل', glyph: '✕', run: () => closeSplitPane()},
      {label: 'بستن همهٔ پنل‌ها', glyph: '⧉', disabled: !others.length, run: () => { closeAllSplit().catch(error => message(error.message)); }},
    ], {anchor, opener: anchor, onClose: () => anchor.setAttribute('aria-expanded', 'false')});
  }
  function buildSplit() {
    if (!splitNode || splitNode.dataset.built === '1') return;
    if (!editorHostNode || !editorScrollNode) return;
    splitNode.innerHTML = '<div class="ws-split__head"><label class="ws-split__label"><span class="ws-split__caption">فایل مقابل</span><select data-ws-split-file aria-label="فایل پنل مقابل"></select></label><button type="button" class="ws-tool ws-tool--icon ws-split__more" data-ws-split-more aria-haspopup="menu" aria-expanded="false" title="مدیریت ویرایشگر دوقسمتی" aria-label="مدیریت ویرایشگر دوقسمتی"><span aria-hidden="true">⋯</span></button></div>'
      + '<div class="ws-editor-scroll" data-ws-split-wrap dir="ltr" data-theme="light"><div class="ws-gutter" aria-hidden="true"><pre data-ws-split-lines aria-hidden="true">1</pre></div>'
      + '<div class="ws-code-area"><div class="ws-line-highlight" data-ws-split-line hidden></div><pre class="ws-highlight" aria-hidden="true"><code data-ws-split-highlight></code></pre>'
      + '<textarea data-ws-split-code spellcheck="false" autocapitalize="off" autocomplete="off" autocorrect="off" wrap="off" dir="ltr" aria-label="ویرایشگر پنل مقابل" disabled></textarea></div></div>';
    const panes = document.createElement('div');
    panes.className = 'ws-editor-panes';
    editorHostNode.insertBefore(panes, editorScrollNode);
    panes.append(editorScrollNode, splitNode);
    splitNode.dataset.built = '1';
    splitWrapNode = splitNode.querySelector('[data-ws-split-wrap]');
    splitCode = splitNode.querySelector('[data-ws-split-code]');
    splitHighlight = splitNode.querySelector('[data-ws-split-highlight]');
    splitLines = splitNode.querySelector('[data-ws-split-lines]');
    splitLine = splitNode.querySelector('[data-ws-split-line]');
    splitNode.querySelector('[data-ws-split-more]')?.addEventListener('click', event => {
      event.stopPropagation();
      splitMenu(event.currentTarget);
    });
    splitNode.querySelector('[data-ws-split-file]')?.addEventListener('change', event => splitSelect(event.currentTarget.value));
    splitCode.addEventListener('input', () => {
      setActivePane('split');
      if (!splitPath) return;
      buffers.set(splitPath, splitCode.value);
      if (files[splitPath]) files[splitPath].data = encode(splitCode.value);
      dirtySet.add(splitPath);
      syncDirty();
      paintSplit();
      refreshButtons();
    });
    splitCode.addEventListener('keydown', event => {
      if (event.key === 'Tab') {
        event.preventDefault();
        splitCode.setRangeText(indentUnit(), splitCode.selectionStart, splitCode.selectionEnd, 'end');
        splitCode.dispatchEvent(new Event('input'));
      }
    });
    splitWrapNode?.addEventListener('scroll', () => paintSplit());
    ['keyup', 'click', 'select'].forEach(name => splitCode.addEventListener(name, () => { paintSplit(); }));
    splitCode.addEventListener('pointerdown', () => setActivePane('split'));
    splitCode.addEventListener('focus', () => setActivePane('split'));
  }
  function refreshSplitOptions() {
    const selectNode = splitNode?.querySelector('[data-ws-split-file]');
    if (!selectNode) return;
    selectNode.replaceChildren();
    const empty = document.createElement('option');
    empty.value = ''; empty.textContent = 'فایلی انتخاب نشده';
    selectNode.append(empty);
    // A notebook stays on the main side; the second pane holds a code file. The
    // raw JSON of a notebook is not a file a reader edits beside itself, so it
    // is not offered here. In a notebook project the pane offers every Python
    // file of the project, not only the ones already open, because the helper a
    // reader wants beside the cells is usually not open yet.
    const notebooks = notebookActive();
    const names = notebooks
      ? Object.keys(files).filter(name => files[name]?.kind === 'file' && /\.py$/i.test(name))
      : openFiles.filter(name => files[name]?.kind === 'file' && !binary(name));
    names.forEach(name => {
      const option = document.createElement('option');
      option.value = name; option.textContent = name;
      selectNode.append(option);
    });
    selectNode.value = splitPath;
  }
  function splitSelect(path) {
    if (!splitCode) return;
    stashSplitPane();
    splitPath = path && files[path]?.kind === 'file' && !binary(path) ? path : '';
    // Choosing a file in this pane is the reader saying where they are working;
    // clearing the pane leaves the caret where it already was.
    if (splitPath) setActivePane('split');
    renderRunTarget();
    const selectNode = splitNode?.querySelector('[data-ws-split-file]');
    if (selectNode) selectNode.value = splitPath;
    if (!splitPath) {
      splitCode.value = ''; splitCode.disabled = true; splitCode.placeholder = 'یک فایل را از فهرست بالا انتخاب کن.';
      splitHighlight.innerHTML = ''; splitLines.textContent = '1';
      if (splitLine) splitLine.hidden = true;
      return;
    }
    splitCode.disabled = false;
    splitCode.readOnly = datasetPaths.has(splitPath);
    splitCode.placeholder = '';
    splitCode.value = buffers.has(splitPath) ? buffers.get(splitPath) : decodeSafe(splitPath);
    paintSplit();
  }
  function paintSplit() {
    if (!splitCode || !splitHighlight || splitCode.disabled) return;
    splitHighlight.innerHTML = tokenize(splitCode.value, paintOptions(bracketMarksFor(splitCode.value, splitCode.selectionStart))) + PAINT_TAIL;
    fitCodeArea(splitCode.closest('.ws-code-area'), splitWrapNode);
    const count = splitCode.value.split('\n').length;
    splitLines.textContent = Array.from({length: count}, (_, i) => i + 1).join('\n');
    if (splitLine) {
      const row = splitCode.value.slice(0, splitCode.selectionStart).split('\n').length - 1;
      const height = lineHeight();
      const top = 12 + row * height;
      splitLine.style.top = top + 'px';
      splitLine.style.height = height + 'px';
      const box = splitWrapNode;
      const scrolled = box ? box.scrollTop : 0;
      const visible = box ? box.clientHeight : 0;
      splitLine.hidden = !professional() || !setting('line_highlight', true) || top + height < scrolled || top > scrolled + visible;
    }
  }
  function stashSplitPane() {
    if (!splitPath || !splitCode || splitCode.disabled) return;
    buffers.set(splitPath, splitCode.value);
    if (files[splitPath]) files[splitPath].data = encode(splitCode.value);
  }
  function splitForget(name) {
    if (!splitPath || splitPath !== name) return;
    splitPath = '';
    if (splitCode) { splitCode.value = ''; splitCode.disabled = true; }
    if (splitHighlight) splitHighlight.innerHTML = '';
    if (splitLine) splitLine.hidden = true;
    if (activePane === 'split') setActivePane('main');
  }
  function resetSplitPane() {
    splitPath = '';
    if (splitNode) splitNode.hidden = true;
    if (splitCode) { splitCode.value = ''; splitCode.disabled = true; }
    if (splitHighlight) splitHighlight.innerHTML = '';
    if (activePane === 'split') setActivePane('main');
  }
  function toggleSplit() {
    buildSplit();
    if (!splitNode) return;
    if (!splitNode.hidden) { splitNode.hidden = true; setActivePane('main'); syncSplitSurface(); message('ویرایشگر دوقسمتی بسته شد.'); return; }
    splitNode.hidden = false;
    refreshSplitOptions();
    const other = openFiles.find(name => name !== selected && files[name]?.kind === 'file' && !binary(name) && !(notebookActive() && notebookFile(name)));
    splitSelect(other || '');
    syncSplitSurface();
    applyEditorSettings();
    message('ویرایشگر دوقسمتی باز شد؛ فایل دوم را از فهرست بالای پنل مقابل انتخاب کن.');
  }

  /* --- Tabs: close others and reopen closed ----------------------------- */
  const closedTabs = [];
  function noteClosedTab(name) {
    if (!name) return;
    closedTabs.push(name);
    if (closedTabs.length > 12) closedTabs.shift();
  }
  async function closeOtherTabs() {
    const others = openFiles.filter(name => name !== selected);
    if (!others.length) { message('تب دیگری باز نیست.'); return; }
    const dirtyCount = others.filter(name => dirtySet.has(name)).length;
    if (dirtyCount && !(await askConfirm({title: 'بستن تب‌ها', body: 'تغییرات ذخیره‌نشدهٔ ' + dirtyCount.toLocaleString('fa-IR') + ' تب دیگر کنار گذاشته می‌شود.', confirm: 'بستن'}))) return;
    [...others].forEach(name => {
      const index = openFiles.indexOf(name);
      if (index < 0) return;
      openFiles.splice(index, 1);
      noteClosedTab(name);
      splitForget(name);
      dirtySet.delete(name); buffers.delete(name);
    });
    syncDirty(); renderTabs(); refreshButtons();
  }
  function reopenTab() {
    const name = closedTabs.pop();
    if (!name) { message('تب بسته‌شده‌ای برای بازگشایی نیست.'); return; }
    if (!files[name] || files[name].kind !== 'file') { message('فایل «' + name + '» دیگر در پروژه نیست.'); return; }
    select(name);
    message('تب «' + name + '» بازگشایی شد.');
  }
  function toggleMinimap() {
    if (!minimapNode) return;
    minimapNode.hidden = !minimapNode.hidden;
    if (!minimapNode.hidden) renderMinimap();
    message(minimapNode.hidden ? 'نقشهٔ کد بسته شد.' : 'نقشهٔ کد باز شد؛ با کلیک روی آن، بخش همان‌جای کد نمایش داده می‌شود.');
  }

  /* --- Select all occurrences (Professional) ---------------------------- */
  function selectOccurrences() {
    let start = code.selectionStart, end = code.selectionEnd;
    const text = code.value;
    if (start === end) {
      const left = text.slice(0, start).match(/[\w.]+$/);
      const right = text.slice(start).match(/^[\w.]+/);
      if (!left && !right) { message('نشانگر روی یک نام نیست؛ یک واژه را انتخاب کن و دوباره بزن.'); return; }
      start -= left ? left[0].length : 0;
      end += right ? right[0].length : 0;
      code.setSelectionRange(start, end);
    }
    const word = text.slice(start, end);
    if (!word) return;
    if (findBar.hidden) toggleFind();
    findInput.value = word;
    if (findCaseNode) findCaseNode.checked = true;
    if (findWordNode) findWordNode.checked = true;
    refreshFind(false);
    findInput.focus(); findInput.select();
    message('همهٔ تکرارهای «' + word + '» برای جایگزینی مشخص شدند (' + fa(matches.length) + ' مورد)؛ متن جایگزین را بنویس و «همه» را بزن.');
  }

  /* --- Project search (Professional) ------------------------------------ */
  const projectSearchDialog = root.querySelector('[data-ws-editor-search]');
  const projectSearchInput = root.querySelector('[data-ws-editor-search-input]');
  const projectSearchCase = root.querySelector('[data-ws-editor-search-case]');
  const projectSearchStatus = root.querySelector('[data-ws-editor-search-status]');
  const projectSearchResults = root.querySelector('[data-ws-editor-search-results]');
  const projectSearchGo = root.querySelector('[data-ws-editor-search-go]');
  let projectSearchToken = 0;
  function openProjectSearch() {
    if (!projectSearchDialog) return;
    const picked = code.value.slice(code.selectionStart, code.selectionEnd);
    if (picked && !picked.includes('\n') && picked.length <= 80) projectSearchInput.value = picked;
    projectSearchStatus.textContent = 'فایل‌های پایتون، نوتبوک و CSV همین پروژه بررسی می‌شوند.';
    projectSearchStatus.dataset.state = '';
    projectSearchResults.replaceChildren();
    openDialog(projectSearchDialog);
    projectSearchInput.focus(); projectSearchInput.select();
  }
  function renderProjectSearch(data) {
    projectSearchResults.replaceChildren();
    const hits = Array.isArray(data.results) ? data.results : [];
    projectSearchStatus.textContent = hits.length
      ? fa(hits.length) + ' نتیجه' + (data.truncated ? ' · فهرست کوتاه شد؛ عبارت دقیق‌تری بزن' : '')
      : 'نتیجه‌ای در کد پایتون، نوتبوک‌ها و فایل‌های CSV پروژه یافت نشد.';
    projectSearchStatus.dataset.state = hits.length ? '' : 'error';
    hits.forEach(hit => {
      const item = document.createElement('li');
      const button = document.createElement('button');
      button.type = 'button';
      const file = document.createElement('span'); file.className = 'ws-hit-file'; file.textContent = hit.file;
      const line = document.createElement('span'); line.className = 'ws-hit-line';
      // A notebook hit names its cell as well as the line inside it; a CSV is
      // read by rows, so its hits are numbered as rows rather than code lines.
      line.textContent = (hit.cell !== undefined ? 'سلول ' + fa(Number(hit.cell) + 1) + ' · ' : '') + (hit.kind === 'csv' ? 'سطر ' : 'خط ') + fa(hit.line);
      const text = document.createElement('span'); text.className = 'ws-hit-text'; text.textContent = hit.text;
      button.append(file, line, text);
      button.addEventListener('click', () => { closeDialog(projectSearchDialog); jumpToHit(hit); });
      item.append(button);
      projectSearchResults.append(item);
    });
  }
  function jumpToHit(hit) {
    if (!files[hit.file] || files[hit.file].kind !== 'file') { message('این فایل در نسخهٔ فعلی پروژه نیست.'); return; }
    select(hit.file);
    // A notebook hit names the cell it was found in, so the caret goes to that
    // cell instead of a line number the hidden textarea does not have.
    if (notebookFile(hit.file)) { notebookTell({type: 'focus', path: hit.file, cell: hit.cell, line: hit.line}); return; }
    gotoLine(hit.line);
  }
  async function runProjectSearch() {
    const query = projectSearchInput.value.trim();
    if (!query) {
      projectSearchStatus.textContent = 'متن جست‌وجو را بنویس.';
      projectSearchStatus.dataset.state = 'error';
      projectSearchInput.focus();
      return;
    }
    const token = ++projectSearchToken;
    projectSearchGo.disabled = true;
    projectSearchStatus.textContent = 'در حال جست‌وجو…';
    projectSearchStatus.dataset.state = '';
    try {
      const data = await request('/workspace/search?id=' + project + '&q=' + encodeURIComponent(query) + '&case=' + (projectSearchCase && projectSearchCase.checked ? '1' : '0'));
      if (token !== projectSearchToken) return;
      renderProjectSearch(data);
    } catch (error) {
      if (token !== projectSearchToken) return;
      projectSearchStatus.textContent = error.message;
      projectSearchStatus.dataset.state = 'error';
    } finally {
      projectSearchGo.disabled = false;
    }
  }
  projectSearchGo?.addEventListener('click', runProjectSearch);
  projectSearchInput?.addEventListener('keydown', event => { if (event.key === 'Enter') { event.preventDefault(); runProjectSearch(); } });
  projectSearchDialog?.addEventListener('submit', event => { event.preventDefault(); closeDialog(projectSearchDialog); });

  /* --- Python snippets (Professional) ------------------------------------ */
  const SNIPPETS = [
    {name: 'تابع', hint: 'تعریف تابع با پارامتر و docstring', code: 'def function_name(arg):\n    """توضیح کوتاه تابع."""\n    return arg\n'},
    {name: 'شرط if / else', hint: 'ساختار شرط ساده', code: 'if condition:\n    pass\nelse:\n    pass\n'},
    {name: 'حلقهٔ for', hint: 'پیمایش یک بازه', code: 'for item in items:\n    print(item)\n'},
    {name: 'کلاس', hint: 'کلاس با سازنده', code: 'class Example:\n    def __init__(self, value):\n        self.value = value\n'},
    {name: 'try / except', hint: 'مدیریت خطا', code: 'try:\n    result = risky_call()\nexcept Exception as error:\n    print(error)\n'},
    {name: 'بلوک main', hint: 'نقطهٔ ورود برنامه', code: 'def main():\n    pass\n\n\nif __name__ == "__main__":\n    main()\n'},
    {name: 'خواندن CSV با pandas', hint: 'بارگذاری دیتافریم', code: 'import pandas as pd\n\ndata = pd.read_csv("data.csv")\nprint(data.head())\n'},
    {name: 'نمودار matplotlib', hint: 'رسم و نمایش نمودار', code: 'import matplotlib.pyplot as plt\n\nplt.plot(x, y)\nplt.show()\n'},
  ];
  function insertSnippet(text) {
    // In a notebook project the snippet belongs to the cell the reader is in,
    // not to the hidden textarea behind the cells.
    if (notebookActive()) {
      if (notebookTell({type: 'snippet', path: selected, code: text})) {
        message('قطعه‌کد در سلول انتخاب‌شده درج شد و تا ذخیره، تغییر ذخیره‌نشده است.');
        return;
      }
    }
    if (code.readOnly || code.disabled) { message('در این فایل امکان درج قطعه‌کد نیست.'); return; }
    const start = code.selectionStart, end = code.selectionEnd;
    const prefix = start > 0 && code.value[start - 1] !== '\n' ? '\n' : '';
    code.setRangeText(prefix + text, start, end, 'end');
    code.focus();
    markDirty(); updateLines(); cursorLabel();
    message('قطعه‌کد در محل نشانگر درج شد و تا ذخیره، تغییر ذخیره‌نشده است.');
  }
  function openSnippets() {
    const dialog = root.querySelector('[data-ws-snippets]');
    const list = root.querySelector('[data-ws-snippet-list]');
    if (!dialog || !list) return;
    list.replaceChildren();
    SNIPPETS.forEach(snippet => {
      const item = document.createElement('li');
      const button = document.createElement('button');
      button.type = 'button';
      const title = document.createElement('strong'); title.textContent = snippet.name;
      const hint = document.createElement('small'); hint.textContent = snippet.hint;
      const preview = document.createElement('code');
      preview.textContent = snippet.code.split('\n').slice(0, 3).join('\n');
      button.append(title, hint, preview);
      button.addEventListener('click', () => { insertSnippet(snippet.code); closeDialog(dialog); });
      item.append(button);
      list.append(item);
    });
    openDialog(dialog);
  }
  root.querySelector('[data-ws-snippets-close]')?.addEventListener('click', () => closeDialog(root.querySelector('[data-ws-snippets]')));

  /* --- Python formatting (Professional) ---------------------------------- */
  async function formatFile() {
    if (!selected || files[selected]?.kind !== 'file' || !/\.py$/i.test(selected)) {
      message('برای قالب‌بندی، یک فایل پایتون را باز کن.');
      return;
    }
    if (datasetPaths.has(selected)) { message('فایل‌های دیتاست فقط‌خواندنی‌اند؛ قالب‌بندی روی آن‌ها انجام نمی‌شود.'); return; }
    if (busy) return;
    busy = true; refreshButtons();
    const payload = new FormData();
    payload.append('csrf', csrf); payload.append('id', String(project));
    payload.append('path', selected); payload.append('content', code.value);
    try {
      const data = await request('/workspace/format', payload);
      if (!data.changed) { message('این فایل از قبل با نتیجهٔ قالب‌بندی یکسان است.'); return; }
      code.value = data.content;
      markDirty(); updateLines(); cursorLabel(); refreshButtons();
      message('قالب‌بندی اعمال شد و به‌صورت تغییر ذخیره‌نشده ماند؛ برای نگهداری، ذخیره کن.');
    } catch (error) {
      if (error.body && error.body.code === 'formatter_unavailable') {
        const button = actionNodes.find(node => node.dataset.wsAction === 'format');
        if (button) { button.disabled = true; button.dataset.locked = '1'; button.title = 'قالب‌بند پایتون روی این سرور در دسترس نیست'; }
      }
      message(error.message);
    } finally {
      busy = false; refreshButtons();
    }
  }

  /* --- Diff: the existing Version History comparison -------------------- */
  function openDiff() {
    showPane('versions');
    const compare = root.querySelector('[data-ws-compare]');
    if (compare && typeof compare.scrollIntoView === 'function') compare.scrollIntoView({block: 'nearest'});
    const from = root.querySelector('[data-ws-compare-from]');
    if (from && typeof from.focus === 'function') from.focus();
    message('مقایسهٔ نسخه‌ها در «تاریخچه» باز شد؛ دو نسخه را انتخاب کن. بازکردن مقایسه، فایل‌ها را تغییر نمی‌دهد.');
  }

  /* --- Professional editor settings ------------------------------------- */
  async function saveEditorSettings() {
    const status = root.querySelector('[data-ws-settings-status]');
    const payload = new FormData();
    // Only the fields the server names: settings belong to the account, not to a
    // project, and the endpoint rejects any key it does not know.
    payload.append('csrf', csrf);
    root.querySelectorAll('[data-ws-setting]').forEach(field => {
      const key = field.dataset.wsSetting;
      payload.append(key, field.type === 'checkbox' ? (field.checked ? '1' : '0') : String(field.value));
    });
    try {
      const data = await request('/workspace/editor-settings', payload);
      editorSettings = Object.assign({}, editorSettings, data.settings || {});
      applyEditorSettings();
      paintCode();
      if (status) { status.textContent = 'تنظیمات ذخیره شد؛ پس از بازخوانی صفحه هم همین‌ها اعمال می‌شوند.'; status.dataset.state = 'success'; }
    } catch (error) {
      if (status) { status.textContent = 'ذخیره نشد: ' + error.message; status.dataset.state = 'error'; }
    }
  }
  function openSettings() {
    const dialog = root.querySelector('[data-ws-editor-settings]');
    if (!dialog) return;
    root.querySelectorAll('[data-ws-setting]').forEach(field => {
      const key = field.dataset.wsSetting;
      if (!(key in editorSettings)) return;
      if (field.type === 'checkbox') field.checked = Boolean(editorSettings[key]);
      else field.value = String(editorSettings[key]);
    });
    const status = root.querySelector('[data-ws-settings-status]');
    if (status) { status.textContent = 'این تنظیمات برای حساب تو ذخیره می‌شود و با پایان اشتراک پرو حذف نمی‌شود.'; status.dataset.state = ''; }
    openDialog(dialog);
  }
  root.querySelector('[data-ws-settings-save]')?.addEventListener('click', saveEditorSettings);
  root.querySelector('[data-ws-editor-settings]')?.addEventListener('submit', event => { event.preventDefault(); closeDialog(root.querySelector('[data-ws-editor-settings]')); });

  function applyEditorSettings() {
    const size = Math.max(12, Math.min(20, Number(editorSettings.font_size) || 14));
    [editorScrollNode, splitWrapNode].filter(Boolean).forEach(node => {
      // A downgrade removes the Pro size instead of leaving the last Pro value
      // behind as an inline style the Standard editor would keep.
      if (professional()) node.style.setProperty('--ws-code-size', size + 'px');
      else node.style.removeProperty('--ws-code-size');
      node.style.setProperty('--ws-tab-size', professional() ? String(Math.max(2, Math.min(8, Number(editorSettings.tab_size) || 4))) : '4');
      node.dataset.wrap = wrapped() ? 'on' : 'off';
      const area = node.querySelector('textarea');
      if (area) area.wrap = wrapped() ? 'soft' : 'off';
    });
    if (minimapNode) minimapNode.hidden = !(can('editor.minimap') && setting('minimap', true));
    if (crumbsNode) crumbsNode.hidden = !(can('editor.breadcrumbs') && setting('breadcrumbs', true));
    if (stickyNode) stickyNode.hidden = !(can('editor.sticky_scroll') && setting('sticky_scroll', true));
    editorPainted();
  }

  /* --- Dispatch, buttons and shortcuts ---------------------------------- */
  function requireCapability(feature) {
    if (can(feature)) return true;
    message('این قابلیت در پلن فعلی فعال نیست؛ برای استفاده، پلن را به پرو ارتقا بده.');
    return false;
  }
  function capabilityAct(action) {
    switch (action) {
      case 'search-files': if (!requireCapability('editor.search_across_files')) return true; openProjectSearch(); return true;
      case 'snippets': if (!requireCapability('editor.code_snippets')) return true; openSnippets(); return true;
      case 'format': if (!requireCapability('editor.python_formatting')) return true; formatFile(); return true;
      case 'split': if (!requireCapability('editor.split_view')) return true; toggleSplit(); return true;
      case 'diff': if (!requireCapability('editor.diff_view')) return true; openDiff(); return true;
      case 'select-occurrences': selectOccurrences(); return true;
      case 'minimap': if (!requireCapability('editor.minimap')) return true; toggleMinimap(); return true;
      case 'settings': if (!requireCapability('editor.advanced_settings')) return true; openSettings(); return true;
      case 'close-others': if (!requireCapability('editor.close_other_tabs')) return true; closeOtherTabs(); return true;
      case 'reopen-tab': if (!requireCapability('editor.reopen_closed_tab')) return true; reopenTab(); return true;
      default: return false;
    }
  }
  function capabilityButtons() {
    const fileReady = Boolean(selected) && files[selected]?.kind === 'file' && !binary(selected) && !datasetPaths.has(selected) && !code.disabled;
    const allowed = {
      'format': fileReady && formatterReady,
      'select-occurrences': fileReady,
      'split': Boolean(selected),
      'close-others': openFiles.filter(name => name !== selected).length > 0,
      'reopen-tab': closedTabs.length > 0,
    };
    if (!formatterReady) actionNodes.forEach(node => {
      if (node.dataset.wsAction === 'format' && !node.dataset.locked) node.title = 'قالب‌بند پایتون روی این سرور در دسترس نیست';
    });
    Object.entries(allowed).forEach(([action, granted]) => {
      actionNodes.forEach(node => {
        if (node.dataset.wsAction !== action || node.dataset.locked) return;
        node.disabled = !granted || busy || !ready;
      });
    });
    if (splitNode && splitNode.dataset.built === '1' && !splitNode.hidden) {
      // Both panes never edit the same buffer: the second pane moves to another
      // open file instead of holding a second copy that could overwrite this one.
      if (splitPath && splitPath === selected) splitSelect(openFiles.find(name => name !== selected && files[name]?.kind === 'file' && !binary(name)) || '');
      refreshSplitOptions();
    }
  }

  // The server refused a Professional request: the subscription has lapsed (or
  // the account was moved off Pro) while this page was open. Close the Pro
  // surfaces the page built itself, lock their controls, and keep every file,
  // tab and unsaved buffer exactly as it is — the downgrade costs no data.
  editorGate.revoke = () => {
    if (editorGate.revoked) return;
    editorGate.revoked = true;
    if (splitNode) splitNode.hidden = true;
    if (minimapNode) minimapNode.hidden = true;
    if (stickyNode) stickyNode.hidden = true;
    if (crumbsNode) crumbsNode.hidden = true;
    if (findModesNode) findModesNode.hidden = true;
    actionNodes.forEach(node => {
      if (!node.dataset.wsEditorFeature) return;
      node.disabled = true;
      node.dataset.locked = '1';
      node.title = 'این قابلیت ویژهٔ پلن پرو است';
    });
    // The font size, tab size and wrap the Pro settings applied are put back to
    // the Standard values, without touching the buffer or the selected file.
    applyEditorSettings();
    message('اشتراک پرو فعال نیست؛ ویرایشگر به حالت استاندارد برگشت. فایل‌ها و تغییرات شما دست‌نخورده مانده‌اند.');
  };
  code.addEventListener('keydown', event => {
    if (code.readOnly || code.disabled) return;    const mod = event.ctrlKey || event.metaKey;
    const key = event.key.toLowerCase();
    if (mod && !event.shiftKey && key === 'g') { event.preventDefault(); openGoto(); return; }
    if (mod && event.shiftKey && key === 'd') { event.preventDefault(); duplicateLine(); return; }
    if (mod && event.shiftKey && key === 'k') { event.preventDefault(); deleteLine(); return; }
    if (mod && !event.shiftKey && key === 'd') { event.preventDefault(); selectOccurrences(); return; }
    if (mod && !event.shiftKey && key === 'h') { event.preventDefault(); act('find'); replaceInput?.focus(); return; }
    if (mod && !event.shiftKey && event.key === '/') { event.preventDefault(); toggleComment(); return; }
    if (mod && event.shiftKey && key === 'l') { event.preventDefault(); selectOccurrences(); return; }
    if (event.altKey && !mod && event.key === 'ArrowUp') { event.preventDefault(); moveLine(-1); return; }
    if (event.altKey && !mod && event.key === 'ArrowDown') { event.preventDefault(); moveLine(1); return; }
    if (event.altKey && !mod && key === 'z') { event.preventDefault(); toggleWrap(); return; }
    if (event.key === 'Enter' && !event.shiftKey && !mod && !event.altKey) { editorNewline(event); return; }
    if (event.key.length === 1 && !mod && !event.altKey) editorPair(event);
  });
  ['keyup', 'click', 'select'].forEach(name => code.addEventListener(name, () => editorCaretMoved()));
  window.addEventListener('resize', renderMinimap, {passive: true});
  applyEditorSettings();

  applyStoredLayout();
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
  /* The panel reads its plan policy once and, if this browser remembers a
     session for this project, tries to attach to it — a reload or a reconnect
     must not open a second session and spend a slot of the plan's ceiling.
     Nothing is created here: the first "connect" is the user's, and a session
     that is gone leaves the panel honestly disconnected, ready for it. A
     refusal here is informational only; the server enforces the plan again on
     every command. */
  async function termInit() {
    if (!term) return;
    termAddTab(true);
    const remembered = termRemembered();
    if (remembered) {
      termSetPhase('reconnecting');
      try {
        // The state is asked for first: the id is a view of the session, not a
        // claim that it is still open, and the server is the one that says.
        const data = await request('/workspace/terminal-state', form({session: remembered}));
        if (data.state === 'open') {
          termSession = data; termApply(data.policy); termSetPhase('connected');
          termPush('به نشست قبلی این پروژه وصل شد؛ پوشهٔ کاری و سهمیهٔ فرمان همان نشست است.', 'note');
        } else {
          termSession = null; termRemember(''); termSetPhase('disconnected');
          termPush('نشست قبلی بسته یا منقضی شده است؛ برای ادامه «اتصال» را بزن تا نشست تازه ساخته شود.', 'note');
        }
      } catch (error) {
        termSession = null;
        if (error.status === 404) { termRemember(''); termSetPhase('disconnected'); }
        else {
          // A transport fault says nothing about the session, so the id is kept
          // and the next reconnect can use it.
          termSetPhase('error', 'وضعیت نشست خوانده نشد');
          termStatus(error.message);
        }
      }
    } else termSetPhase('disconnected');
    termPolicy = termPolicy || {};
    try {
      const listing = await request('/workspace/terminal-sessions', form({}));
      termApply({...listing.policy, enabled: listing.policy?.enabled ?? terminalPolicy?.enabled ?? false});
    } catch (error) { setPlanLock(error); }
    if (termPending) termPush('اجرای ترمینال از نشست قبلی در حال پردازش است؛ وضعیت به‌روز می‌شود.', 'note');
    termRefresh();
  }
  // A first load that cannot reach the server leaves every control disabled
  // rather than showing an empty editor as if the project were empty.
  load(true).then(termInit).catch(error => {
    message(error.message);
    if (error.transport) { root.dataset.wsConnection = 'offline'; setSync('offline', error.message); }
  });
  /* ---------------------------------------------------------------------
     Workspace shell. Everything below is the IDE layer added on top of the
     editor that already exists: the project dialog, the shared menu, the
     explorer's context actions, project search in the sidebar, the evaluation
     report, the plot preview, terminal tabs and the keyboard map. None of it
     duplicates a request or re-implements a rule the server owns.
     --------------------------------------------------------------------- */
  function showDialogNode(dialog) {
    if (!dialog) return;
    if (typeof dialog.showModal === 'function') dialog.showModal(); else dialog.setAttribute('open', '');
  }
  function hideDialogNode(dialog) {
    if (!dialog) return;
    if (dialog.open) dialog.close(); else dialog.removeAttribute('open');
  }

  /* One confirmation dialog for every destructive action, so the page never
     falls back to the browser's own confirm box. The promise resolves true
     only when the reader presses the confirming button. */
  const confirmDialog = root.querySelector('[data-ws-confirm-dialog]');
  let confirmResolve = null;
  function askConfirm(options) {
    if (!confirmDialog) return Promise.resolve(false);
    confirmDialog.querySelector('[data-ws-confirm-title]').textContent = options.title || 'تأیید عملیات';
    confirmDialog.querySelector('[data-ws-confirm-body]').textContent = options.body || '';
    const ok = confirmDialog.querySelector('[data-ws-confirm-ok]');
    ok.textContent = options.confirm || 'تأیید';
    ok.dataset.danger = options.danger === false ? 'false' : 'true';
    showDialogNode(confirmDialog);
    ok.focus();
    return new Promise(resolve => { confirmResolve = resolve; });
  }
  function settleConfirm(value) {
    hideDialogNode(confirmDialog);
    if (confirmResolve) { const done = confirmResolve; confirmResolve = null; done(value); }
  }
  if (confirmDialog) {
    confirmDialog.querySelector('[data-ws-confirm-ok]').addEventListener('click', () => settleConfirm(true));
    confirmDialog.querySelector('[data-ws-confirm-cancel]').addEventListener('click', event => { event.preventDefault(); settleConfirm(false); });
    confirmDialog.addEventListener('cancel', event => { event.preventDefault(); settleConfirm(false); });
    confirmDialog.addEventListener('click', event => { if (event.target === confirmDialog) settleConfirm(false); });
  }

  /* Project settings: identity, plan and the destructive action, reachable from
     the top bar, the activity rail and each menu, never pinned to the page. */
  const projectDialog = root.querySelector('[data-ws-project-dialog]');
  function openProjectDialog() {
    if (!projectDialog) return;
    renderProjectSettings();
    showDialogNode(projectDialog);
    projectDialog.querySelector('[data-ws-project-dialog-close]')?.focus();
  }
  // The settings panel repeats the server's figures instead of keeping its own:
  // the plan, the storage and the ceilings come from the payload the workspace
  // already loaded, and the runtime facts from the probe. A value that has not
  // arrived yet reads as a dash, never as a guess.
  function renderProjectSettings() {
    if (!projectDialog) return;
    const set = (selector, text) => { const node = projectDialog.querySelector(selector); if (node) node.textContent = text; };
    const usage = usageSnapshot || {};
    const plan = (planInfo && planInfo.plan) || usage.plan || '';
    set('[data-ws-project-plan]', plan === 'pro' ? 'پرو (Pro)' : plan === 'free' ? 'رایگان (Free)' : '—');
    const readOnly = Boolean((planStatus || {}).read_only);
    set('[data-ws-project-state]', readOnly ? 'محدود — مصرف بیش از سقف پلن' : 'فعال');
    const storage = usage.storage || {};
    set('[data-ws-project-storage]', Number.isFinite(storage.used) && Number.isFinite(storage.limit) ? bytesLabel(storage.used) + ' از ' + bytesLabel(storage.limit) : '—');
    const projects = usage.projects || {};
    set('[data-ws-project-projects]', Number.isFinite(projects.active) && Number.isFinite(projects.limit) ? fa(projects.active) + ' از ' + fa(projects.limit) : '—');
    const file = usage.file || {};
    set('[data-ws-project-filelimit]', Number.isFinite(file.limit) ? bytesLabel(file.limit) : '—');
    set('[data-ws-project-runner]', runner ? 'در دسترس' : 'در دسترس نیست');
    set('[data-ws-project-python]', runtimeInfo && runtimeInfo.python ? String(runtimeInfo.python) : '—');
    const kernelNode = projectDialog.querySelector('[data-ws-project-kernel]');
    if (kernelNode) kernelNode.textContent = lastKernelState ? (KERNEL_LABELS[lastKernelState] || lastKernelState).replace('هسته: ', '') : '—';
  }
  // The identifier is a fact a reader may need to paste elsewhere, so the copy
  // is a real clipboard write with a visible acknowledgement; a browser without
  // the API says so instead of pretending.
  projectDialog?.querySelector('[data-ws-copy-project-id]')?.addEventListener('click', event => {
    const button = event.currentTarget;
    const id = (projectDialog.querySelector('[data-ws-project-id]')?.textContent || '').trim().replace(/^#/, '');
    const done = () => { button.textContent = 'کپی شد'; button.dataset.state = 'done'; setTimeout(() => { button.textContent = 'کپی'; delete button.dataset.state; }, 1600); };
    const failed = () => message('کپی شناسه در این مرورگر ممکن نشد؛ شناسه را دستی انتخاب کنید.');
    if (navigator.clipboard?.writeText) navigator.clipboard.writeText(id).then(done, failed);
    else failed();
  });
  root.querySelectorAll('[data-ws-project-dialog-close]').forEach(button => button.addEventListener('click', () => hideDialogNode(projectDialog)));
  projectDialog?.addEventListener('click', event => { if (event.target === projectDialog) hideDialogNode(projectDialog); });

  const deleteDialog = root.querySelector('[data-ws-delete-dialog]');
  const deleteResult = root.querySelector('[data-ws-delete-result]');
  function openDeleteDialog() {
    if (!deleteDialog) return;
    if (deleteResult) { deleteResult.hidden = true; deleteResult.textContent = ''; deleteResult.dataset.state = ''; }
    const confirmButton = deleteDialog.querySelector('[data-ws-delete-confirm]');
    if (confirmButton) { confirmButton.disabled = false; confirmButton.textContent = 'انتقال به سطل بازیافت'; }
    showDialogNode(deleteDialog);
  }
  deleteDialog?.querySelector('[data-ws-delete-cancel]')?.addEventListener('click', event => { event.preventDefault(); hideDialogNode(deleteDialog); });
  deleteDialog?.querySelector('[data-ws-delete-confirm]')?.addEventListener('click', async event => {
    const button = event.currentTarget;
    button.disabled = true; button.textContent = 'در حال انتقال…';
    try {
      await request('/workspace/delete', form());
      message('پروژه به سطل بازیافت منتقل شد؛ بازیابی از فهرست پروژه‌ها ممکن است.', 'success');
      location.assign('/dashboard/workspace');
    } catch (error) {
      button.disabled = false; button.textContent = 'انتقال به سطل بازیافت';
      if (deleteResult) { deleteResult.hidden = false; deleteResult.dataset.state = 'error'; deleteResult.textContent = error.message; }
      message(error.message, 'error');
    }
  });

  /* ---- Shared menu ---------------------------------------------------- */
  const menu = root.querySelector('[data-ws-menu]');
  let menuClose = null, menuOpener = null;
  function closeMenu() {
    if (!menu || menu.hidden) return;
    const back = menuClose; menuClose = null;
    menu.hidden = true; menu.replaceChildren();
    menu.style.left = ''; menu.style.top = '';
    if (menuOpener) menuOpener.setAttribute('aria-expanded', 'false');
    menuOpener = null;
    if (back) back();
  }
  function openMenu(items, place) {
    if (!menu) return;
    closeMenu();
    menu.replaceChildren();
    for (const item of items) {
      if (!item) { menu.append(document.createElement('hr')); continue; }
      if (item.label && item.heading) { const label = document.createElement('p'); label.className = 'ws-menu__label'; label.textContent = item.label; menu.append(label); continue; }
      const button = document.createElement('button');
      button.type = 'button'; button.setAttribute('role', 'menuitem');
      if (item.danger) button.dataset.danger = 'true';
      if (item.disabled) button.disabled = true;
      const icon = document.createElement('span'); icon.className = 'ws-menu__icon'; icon.setAttribute('aria-hidden', 'true'); icon.textContent = item.glyph || '';
      const text = document.createElement('span'); text.textContent = item.label;
      button.append(icon, text);
      button.addEventListener('click', () => { const run = item.run; closeMenu(); if (run) run(); });
      menu.append(button);
    }
    menu.hidden = false;
    // Place it at the pointer, then pull it inside the viewport by its real size
    // so a menu opened near an edge never leaves half of itself off screen.
    const rect = menu.getBoundingClientRect();
    const pad = 8;
    let left = place.x, top = place.y;
    if (place.anchor) {
      const box = place.anchor.getBoundingClientRect();
      left = getComputedStyle(root).direction === 'rtl' ? box.left : box.right - rect.width;
      top = box.bottom + 4;
    }
    left = Math.min(Math.max(pad, left), Math.max(pad, window.innerWidth - rect.width - pad));
    top = Math.min(Math.max(pad, top), Math.max(pad, window.innerHeight - rect.height - pad));
    menu.style.left = Math.round(left) + 'px';
    menu.style.top = Math.round(top) + 'px';
    if (place.opener) { menuOpener = typeof place.opener === 'string' ? root.querySelector(place.opener) : place.opener; if (menuOpener) menuOpener.setAttribute('aria-expanded', 'true'); }
    menuClose = place.onClose || null;
    menuButtons(menu)[0]?.focus();
  }
  document.addEventListener('pointerdown', event => { if (menu && !menu.hidden && !menu.contains(event.target)) closeMenu(); }, true);
  document.addEventListener('keydown', event => { if (event.key === 'Escape' && menu && !menu.hidden) { event.preventDefault(); closeMenu(); } });
  window.addEventListener('scroll', () => closeMenu(), {passive: true, capture: true});
  const menuButtons = node => Array.from(node.querySelectorAll('button')).filter(button => !button.disabled);
  menu?.addEventListener('keydown', event => {
    const buttons = menuButtons(menu);
    if (!buttons.length) return;
    const at = buttons.indexOf(document.activeElement);
    if (event.key === 'ArrowDown') { event.preventDefault(); buttons[(at + 1 + buttons.length) % buttons.length].focus(); }
    if (event.key === 'ArrowUp') { event.preventDefault(); buttons[(at - 1 + buttons.length) % buttons.length].focus(); }
  });

  /* ---- Explorer actions ---------------------------------------------- */
  function copyPath(name) {
    const done = () => message('مسیر «' + name + '» کپی شد.', 'success');
    const failed = () => message('کپی مسیر در این مرورگر ممکن نشد؛ مسیر را دستی انتخاب کن.', 'warning');
    if (navigator.clipboard?.writeText) navigator.clipboard.writeText(name).then(done, failed);
    else failed();
  }
  function explorerMenu(name, place) {
    const item = files[name];
    if (!item) return;
    const isDir = item.kind === 'directory';
    const readOnly = datasetPaths.has(name);
    const items = [];
    items.push({label: 'باز کردن', run: () => select(name)});
    if (isDir) {
      items.push(null);
      items.push({label: 'فایل جدید در این پوشه', run: () => { selected = name; openCreate('file'); }});
      items.push({label: 'پوشهٔ جدید در این پوشه', run: () => { selected = name; openCreate('folder'); }});
      items.push({label: 'بازخوانی فهرست', run: () => load(true)});
    } else {
      items.push({label: 'دانلود فایل', disabled: readOnly, run: () => location.assign('/workspace/download?id=' + project + '&file=' + encodeURIComponent(name))});
    }
    items.push(null);
    items.push({label: 'تغییر نام', disabled: readOnly, run: () => { selected = name; beginRename(); }});
    items.push({label: 'حذف', danger: true, disabled: readOnly, run: () => { selected = name; select(name); act('remove-file'); }});
    items.push({label: 'کپی مسیر', run: () => copyPath(name)});
    items.push(null);
    items.push({label: 'ترتیب فایل‌ها', heading: true});
    const sort = treeSortMode();
    items.push({label: (sort === 'name' ? '✓ ' : '') + 'بر اساس نام', run: () => { try { localStorage.setItem('wsTreeSort', 'name'); } catch (_) {} renderTree(); }});
    items.push({label: (sort === 'type' ? '✓ ' : '') + 'بر اساس نوع فایل', run: () => { try { localStorage.setItem('wsTreeSort', 'type'); } catch (_) {} renderTree(); }});
    openMenu(items, place);
  }
  function treeRowMenu(button, x, y) {
    const name = button.dataset.name || '';
    if (!name) return;
    if (!['directory'].includes(files[name]?.kind) && !files[name]) return;
    explorerMenu(name, {x, y, opener: button});
  }
  // A right click is a file menu; a long press is the same menu for a touch
  // screen, where no secondary click exists.
  let pressTimer = 0, pressPoint = null;
  tree.addEventListener('contextmenu', event => {
    const row = event.target.closest('[data-name]');
    if (!row) return;
    event.preventDefault();
    treeRowMenu(row, event.clientX, event.clientY);
  });
  tree.addEventListener('pointerdown', event => {
    if (event.pointerType === 'mouse' || event.button !== 0) return;
    const row = event.target.closest('[data-name]');
    if (!row) return;
    pressPoint = {x: event.clientX, y: event.clientY};
    clearTimeout(pressTimer);
    pressTimer = setTimeout(() => { if (pressPoint) treeRowMenu(row, pressPoint.x, pressPoint.y); pressPoint = null; }, 520);
  });
  const endPress = () => { clearTimeout(pressTimer); pressPoint = null; };
  tree.addEventListener('pointerup', endPress);
  tree.addEventListener('pointercancel', endPress);
  tree.addEventListener('pointermove', event => {
    if (!pressPoint) return;
    if (Math.abs(event.clientX - pressPoint.x) > 10 || Math.abs(event.clientY - pressPoint.y) > 10) endPress();
  });
  root.querySelector('[data-ws-explorer-more]')?.addEventListener('click', event => {
    const button = event.currentTarget;
    if (!selected || !files[selected]) { message('ابتدا یک فایل یا پوشه را انتخاب کن.', 'warning'); return; }
    const box = button.getBoundingClientRect();
    explorerMenu(selected, {x: box.left, y: box.bottom + 4, anchor: button, opener: '[data-ws-explorer-more]'});
  });

  /* ---- Open-file tabs ------------------------------------------------- */
  function tabMenu(place) {
    const items = [{label: 'تب‌های باز', heading: true}];
    if (!openFiles.length) items.push({label: 'فایلی باز نیست', disabled: true});
    openFiles.forEach(name => items.push({label: (dirtySet.has(name) ? '● ' : '') + name, run: () => select(name)}));
    items.push(null);
    items.push({label: 'بستن همه', disabled: !openFiles.length, run: () => closeAllTabs()});
    items.push({label: 'بستن تب‌های دیگر', disabled: openFiles.length < 2, run: () => closeTabsExcept(selected)});
    openMenu(items, place);
  }
  async function closeAllTabs() {
    const names = openFiles.slice();
    const dirtyNames = names.filter(name => dirtySet.has(name));
    if (dirtyNames.length && !(await askConfirm({title: 'بستن تب‌ها', body: 'تغییرات ذخیره‌نشدهٔ ' + fa(dirtyNames.length) + ' تب کنار گذاشته می‌شود.', confirm: 'بستن همه'}))) return;
    names.forEach(name => { dirtySet.delete(name); buffers.delete(name); });
    openFiles.length = 0;
    loadFile('');
  }
  async function closeTabsExcept(keep) {
    const names = openFiles.filter(name => name !== keep);
    const dirtyNames = names.filter(name => dirtySet.has(name));
    if (dirtyNames.length && !(await askConfirm({title: 'بستن تب‌های دیگر', body: 'تغییرات ذخیره‌نشدهٔ ' + fa(dirtyNames.length) + ' تب کنار گذاشته می‌شود.', confirm: 'بستن'}))) return;
    names.forEach(name => { dirtySet.delete(name); buffers.delete(name); const at = openFiles.indexOf(name); if (at >= 0) openFiles.splice(at, 1); });
    select(keep);
  }
  root.querySelector('[data-ws-tabbar-more]')?.addEventListener('click', event => {
    const box = event.currentTarget.getBoundingClientRect();
    tabMenu({x: box.left, y: box.bottom + 4, anchor: event.currentTarget, opener: '[data-ws-tabbar-more]'});
  });

  /* ---- Sidebar search ------------------------------------------------- */
  const sideSearchForm = root.querySelector('[data-ws-side-search]');
  const sideSearchInput = root.querySelector('[data-ws-side-search-input]');
  const sideSearchCase = root.querySelector('[data-ws-side-search-case]');
  const sideSearchStatus = root.querySelector('[data-ws-side-search-status]');
  const sideSearchResults = root.querySelector('[data-ws-side-search-results]');
  let sideSearchToken = 0;
  async function runSideSearch() {
    const query = (sideSearchInput?.value || '').trim();
    if (!query) {
      sideSearchStatus.textContent = 'متن جست‌وجو را بنویس.';
      sideSearchStatus.dataset.state = 'error';
      sideSearchInput.focus();
      return;
    }
    const token = ++sideSearchToken;
    sideSearchStatus.textContent = 'در حال جست‌وجو…';
    sideSearchStatus.dataset.state = '';
    try {
      const data = await request('/workspace/search?id=' + project + '&q=' + encodeURIComponent(query) + '&case=' + (sideSearchCase?.checked ? '1' : '0'));
      if (token !== sideSearchToken) return;
      sideSearchResults.replaceChildren();
      const hits = Array.isArray(data.results) ? data.results : [];
      sideSearchStatus.textContent = hits.length ? fa(hits.length) + ' نتیجه' + (data.truncated ? ' · فهرست کوتاه شد' : '') : 'نتیجه‌ای یافت نشد.';
      sideSearchStatus.dataset.state = hits.length ? '' : 'error';
      hits.forEach(hit => {
        const item = document.createElement('li');
        const button = document.createElement('button'); button.type = 'button';
        const file = document.createElement('span'); file.className = 'ws-hit-file'; file.textContent = hit.file;
        const line = document.createElement('span'); line.className = 'ws-hit-line';
      // A notebook hit names its cell as well as the line inside it; a CSV is
      // read by rows, so its hits are numbered as rows rather than code lines.
      line.textContent = (hit.cell !== undefined ? 'سلول ' + fa(Number(hit.cell) + 1) + ' · ' : '') + (hit.kind === 'csv' ? 'سطر ' : 'خط ') + fa(hit.line);
        const text = document.createElement('span'); text.className = 'ws-hit-text'; text.textContent = hit.text;
        button.append(file, line, text);
        button.addEventListener('click', () => jumpToHit(hit));
        item.append(button); sideSearchResults.append(item);
      });
    } catch (error) {
      if (token !== sideSearchToken) return;
      sideSearchStatus.textContent = error.message;
      sideSearchStatus.dataset.state = 'error';
      if (/پرو|فعال نیست|ارتقا/.test(error.message || '')) root.querySelector('[data-ws-side-search-lock]')?.removeAttribute('hidden');
    }
  }
  sideSearchForm?.addEventListener('submit', event => { event.preventDefault(); runSideSearch(); });
  // Project search is a Professional capability. A Standard account sees the
  // reason on the view itself instead of a form whose every request the server
  // would refuse; the server still decides, this only avoids a dead control.
  if (!editorFeatureSet.has('editor.search_across_files')) {
    const lock = root.querySelector('[data-ws-side-search-lock]');
    if (lock) lock.hidden = false;
    sideSearchForm?.querySelectorAll('input,button').forEach(field => { field.disabled = true; });
    if (sideSearchStatus) sideSearchStatus.textContent = 'جست‌وجوی سراسری در پروژه ویژهٔ پلن پرو است.';
  }

  /* ---- Challenge evaluation ------------------------------------------- */
  // The dialog is a stepper over the challenge's own criteria. They are shown
  // before anything runs, in the catalogue's order, and each one takes the
  // verdict the server returned for it — never a guess made here. A failed
  // criterion stops the walk, and the criteria after it stay untouched.
  const evalDialog = root.querySelector('[data-ws-eval-dialog]');
  const wait = ms => new Promise(resolve => setTimeout(resolve, ms));
  const EVAL_LABELS = {succeeded: 'اجرا موفق', failed: 'اجرا ناموفق', timeout: 'مهلت تمام شد', memory_limit: 'سقف حافظه', cpu_limit: 'سقف پردازنده', output_limit: 'سقف خروجی', artifact_limit: 'سقف فایل خروجی', dependency_error: 'خطای وابستگی', cancelled: 'متوقف شد', program_error: 'خطای برنامه', infrastructure_error: 'خطای زیرساخت'};
  function recordAssessment(assessment, state) {
    lastAssessment = assessment || null;
    lastRunPayload = state || null;
  }
  function evalSteps() {
    const list = evalDialog?.querySelector('[data-ws-eval-criteria]');
    return list ? Array.from(list.children) : [];
  }
  function buildStepper(criteria) {
    const list = evalDialog.querySelector('[data-ws-eval-criteria]');
    list.replaceChildren();
    (criteria || []).forEach((criterion, index) => {
      const item = document.createElement('li'); item.className = 'ws-step'; item.dataset.state = 'pending';
      item.setAttribute('data-criterion', criterion.id || ('c' + (index + 1)));
      const marker = document.createElement('span'); marker.className = 'ws-step__marker';
      const number = document.createElement('span'); number.className = 'ws-step__number'; number.textContent = fa(index + 1);
      const icon = document.createElement('span'); icon.className = 'ws-step__icon'; icon.setAttribute('aria-hidden', 'true');
      marker.append(number, icon);
      const body = document.createElement('div'); body.className = 'ws-step__body';
      const name = document.createElement('h3'); name.className = 'ws-step__name'; name.textContent = criterion.title || '';
      const detail = document.createElement('p'); detail.className = 'ws-step__detail';
      body.append(name, detail);
      item.append(marker, body);
      list.append(item);
    });
  }
  function stepState(step, state, detail, hint) {
    step.dataset.state = state;
    const icon = step.querySelector('.ws-step__icon');
    icon.textContent = state === 'passed' ? '✓' : state === 'failed' ? '✕' : '';
    const line = step.querySelector('.ws-step__detail');
    line.textContent = detail || '';
    let advice = step.querySelector('.ws-step__hint');
    if (hint) {
      if (!advice) { advice = document.createElement('p'); advice.className = 'ws-step__hint'; line.parentNode.append(advice); }
      advice.textContent = hint;
    } else if (advice) {
      advice.remove();
    }
  }
  function evalButtons() {
    return {
      claim: evalDialog?.querySelector('[data-ws-eval-claim]'),
      back: evalDialog?.querySelector('[data-ws-eval-back]'),
      result: evalDialog?.querySelector('[data-ws-eval-result]'),
      verdict: evalDialog?.querySelector('[data-ws-eval-verdict]'),
      xp: evalDialog?.querySelector('[data-ws-eval-xp]'),
      lead: evalDialog?.querySelector('[data-ws-eval-lead]'),
    };
  }
  function clearResult() {
    const ui = evalButtons();
    if (!ui.result) return;
    ui.result.hidden = true; ui.result.dataset.state = '';
    ui.verdict.textContent = ''; ui.xp.textContent = '';
    if (ui.claim) { ui.claim.hidden = true; ui.claim.disabled = false; }
    if (ui.back) ui.back.hidden = true;
  }
  // Revealing the checks one step at a time. The server answers in one batch,
  // so the order and the stopping point are the server's; only the pacing is
  // the panel's.
  async function revealChecks(assessment) {
    const steps = evalSteps();
    const checks = Array.isArray(assessment.checks) ? assessment.checks : [];
    if (!steps.length) return;
    for (let index = 0; index < steps.length; index++) {
      const check = checks[index];
      if (!check) { stepState(steps[index], 'pending', 'این معیار اجرا نشد.'); continue; }
      stepState(steps[index], 'running', 'در حال اجرا…');
      await wait(160);
      if (check.passed === true) stepState(steps[index], 'passed', check.detail || 'معیار برقرار است.', '');
      else if (check.passed === false) { stepState(steps[index], 'failed', check.detail || 'این معیار برقرار نشد.', check.hint || ''); return; }
      else { stepState(steps[index], 'pending', check.detail || 'این معیار اجرا نشد.', ''); return; }
    }
  }
  async function presentAssessment(assessment) {
    if (!evalDialog || !evalDialog.open || !assessment) return;
    const ui = evalButtons();
    if (ui.lead) ui.lead.textContent = 'نتیجهٔ هر معیار از سرور خوانده شد.';
    await revealChecks(assessment);
    const passed = assessment.passed === true;
    const xp = Number(assessment.xp || 0);
    const total = typeof assessment.total === 'number' ? assessment.total : 0;
    const met = typeof assessment.met === 'number' ? assessment.met : 0;
    ui.result.hidden = false;
    ui.result.dataset.state = passed ? 'passed' : 'failed';
    const share = total ? ' (' + fa(met) + ' از ' + fa(total) + ' معیار برقرار شد)' : '';
    ui.verdict.textContent = (passed ? 'همهٔ معیارهای این چالش برقرار شدند.' : 'ارزیابی در معیار ناموفق متوقف شد؛ بقیهٔ معیارها اجرا نشدند.') + share;
    if (passed) {
      ui.xp.textContent = assessment.claimed ? 'امتیاز این چالش قبلاً ثبت شده است و دوباره تخصیص نمی‌یابد.' : 'جایزهٔ این چالش ' + fa(xp) + ' XP است.';
    } else {
      ui.xp.textContent = 'تا وقتی همهٔ معیارها برقرار نشوند، XP تخصیص پیدا نمی‌کند.';
    }
    ui.claim.hidden = !(passed && assessment.claimable === true);
    ui.claim.disabled = false;
    ui.claim.textContent = 'دریافت ' + fa(xp) + ' XP';
    ui.back.hidden = false;
  }
  function openEvaluation(start = false) {
    if (!evalDialog) return;
    const criteria = challengeInfo && Array.isArray(challengeInfo.criteria) && challengeInfo.criteria.length
      ? challengeInfo.criteria
      : (lastAssessment && Array.isArray(lastAssessment.checks) ? lastAssessment.checks.map(check => ({id: check.id, title: check.name})) : []);
    buildStepper(criteria);
    clearResult();
    const ui = evalButtons();
    if (ui.lead) ui.lead.textContent = 'معیارهای این چالش یکی‌یکی اجرا می‌شوند و نتیجهٔ هرکدام از سرور خوانده می‌شود.';
    showDialogNode(evalDialog);
    if (lastAssessment) presentAssessment(lastAssessment);
    else if (start) startRun('', true).catch(() => {});
  }
  async function claimReward() {
    const ui = evalButtons();
    const runId = lastRunPayload && (lastRunPayload.local_id || lastRunPayload.id);
    // A second click on a spent button is not a second request: the button is
    // disabled for the whole exchange and hidden once the reward is recorded.
    if (!ui.claim || ui.claim.disabled || ui.claim.hidden || !runId) return;
    ui.claim.disabled = true;
    const label = ui.claim.textContent;
    ui.claim.textContent = 'در حال ثبت…';
    try {
      const answer = await request('/workspace/claim-xp', form({run_id: runId}));
      if (lastAssessment) { lastAssessment.claimed = true; lastAssessment.claimable = false; }
      if (challengeInfo) { challengeInfo.completed = true; challengeInfo.collected_xp = Number(answer.xp || 0); challengeInfo.total_xp = Number(answer.total || 0); }
      ui.claim.hidden = true;
      ui.xp.textContent = (answer.already ? 'امتیاز این چالش قبلاً ثبت شده بود.' : 'امتیاز ثبت شد.') + ' مجموع XP چالش‌های شما: ' + fa(Number(answer.total || 0)) + '.';
      message('XP چالش ثبت شد.', 'success');
      if (typeof renderBudget === 'function') renderBudget();
    } catch (error) {
      ui.claim.disabled = false;
      ui.claim.textContent = label;
      message(error.message || 'ثبت امتیاز ممکن نشد.', 'warning');
    }
  }
  root.querySelector('[data-ws-assessment-open]')?.addEventListener('click', () => openEvaluation(false));
  evalDialog?.querySelector('[data-ws-eval-claim]')?.addEventListener('click', claimReward);
  evalDialog?.querySelector('[data-ws-eval-back]')?.addEventListener('click', () => { hideDialogNode(evalDialog); root.querySelector('[data-ws-action="save"]')?.focus(); });
  evalDialog?.querySelectorAll('[data-ws-eval-close]').forEach(button => button.addEventListener('click', () => hideDialogNode(evalDialog)));
  evalDialog?.addEventListener('click', event => { if (event.target === evalDialog) hideDialogNode(evalDialog); });

  /* ---- Plot preview --------------------------------------------------- */
  const plotDialog = root.querySelector('[data-ws-plot-dialog]');
  const plotImage = root.querySelector('[data-ws-plot-image]');
  const plotDownload = root.querySelector('[data-ws-plot-download]');
  function openPlot(url, name) {
    if (!plotDialog || !plotImage) return;
    plotImage.src = url; plotImage.alt = 'نمودار ' + name + ' در اندازهٔ بزرگ';
    if (plotDownload) { plotDownload.setAttribute('href', url); plotDownload.setAttribute('download', String(name).split('/').pop()); }
    showDialogNode(plotDialog);
  }
  plotDialog?.querySelectorAll('[data-ws-plot-close]').forEach(button => button.addEventListener('click', () => hideDialogNode(plotDialog)));
  plotDialog?.addEventListener('click', event => { if (event.target === plotDialog) hideDialogNode(plotDialog); });

  /* ---- Terminal tabs -------------------------------------------------- */
  function termTabLimit() {
    const cap = Number(termPolicy?.sessions || 0);
    return cap > 0 ? cap : 8;
  }
  function renderTermTabs() {
    if (!termTabsHost) return;
    termTabsHost.replaceChildren();
    termTabs.forEach(tab => {
      const button = document.createElement('button');
      button.type = 'button'; button.className = 'ws-term-tab'; button.setAttribute('role', 'tab');
      button.setAttribute('aria-selected', String(tab === activeTerminal));
      button.dataset.termKey = tab.key;
      const dot = document.createElement('span'); dot.className = 'ws-term-tab__dot';
      dot.dataset.state = tab.session?.state === 'open' ? 'open' : 'closed';
      dot.setAttribute('aria-hidden', 'true');
      const label = document.createElement('span'); label.textContent = tab.name;
      const close = document.createElement('button'); close.type = 'button'; close.className = 'ws-term-tab__close'; close.textContent = '✕';
      close.setAttribute('aria-label', 'بستن ' + tab.name);
      close.addEventListener('click', event => { event.stopPropagation(); termCloseTab(tab); });
      button.append(dot, label, close);
      button.addEventListener('click', () => termActivateTab(tab));
      button.addEventListener('dblclick', event => { event.preventDefault(); termRenameTab(tab, label); });
      termTabsHost.append(button);
    });
    if (termNewButton) {
      termTabsHost.append(termNewButton);
      termNewButton.disabled = !(termPolicy?.enabled) || termTabs.length >= termTabLimit();
      termNewButton.title = termTabs.length >= termTabLimit()
        ? 'سقف نشست‌های هم‌زمان این پلن تکمیل است'
        : 'ترمینال جدید';
    }
  }
  function termRenameTab(tab, label) {
    const field = document.createElement('input');
    field.type = 'text'; field.maxLength = 40; field.value = tab.name; field.className = 'ws-term-tab__rename';
    field.setAttribute('aria-label', 'نام ترمینال');
    label.replaceWith(field);
    field.focus(); field.select();
    const commit = () => {
      const name = field.value.trim().slice(0, 40);
      if (name) tab.name = name;
      renderTermTabs();
    };
    field.addEventListener('keydown', event => {
      if (event.key === 'Enter') { event.preventDefault(); commit(); }
      else if (event.key === 'Escape') { event.preventDefault(); renderTermTabs(); }
      event.stopPropagation();
    });
    field.addEventListener('blur', commit);
    field.addEventListener('click', event => event.stopPropagation());
  }
  function termActivateTab(tab) {
    if (!tab || tab === activeTerminal) return;
    if (activeTerminal) { if (!activeTerminal.detached) activeTerminal.session = termSession; activeTerminal.chunks = termChunks; activeTerminal.phase = termPhase; }
    activeTerminal = tab;
    termSession = tab.detached ? null : (tab.session || null);
    termChunks = Array.isArray(tab.chunks) ? tab.chunks : [];
    if (!termChunks.length) { termRestore(); tab.chunks = termChunks; }
    // A tab carries the phase of its own session, so switching back to a tab
    // whose session ran something shows that, not a blanket "ready".
    const phase = tab.detached ? 'disconnected' : (tab.phase || (tab.session && tab.session.state === 'open' ? 'connected' : 'disconnected'));
    termStatus('');
    termSetPhase(phase);
    termRender(); termRefresh(); renderTermTabs();
    // Coming back to a tab that was disconnected is the same question as a page
    // reload: ask the server whether that session is still open.
    if (tab.detached && tab.session && tab.session.state === 'open') termOpen(true);
  }
  function termAddTab(activate = true) {
    if (termTabs.length >= termTabLimit()) {
      message('سقف نشست‌های هم‌زمان این پلن تکمیل است؛ یک ترمینال را ببند.', 'warning');
      return null;
    }
    termTabSeq += 1;
    const tab = {key: 't' + termTabSeq, name: 'ترمینال ' + fa(termTabs.length + 1), session: null, chunks: []};
    termTabs.push(tab);
    if (activate) termActivateTab(tab);
    renderTermTabs();
    return tab;
  }
  async function termCloseTab(tab) {
    if (tab === activeTerminal && runId && termOwned) {
      message('یک فرمان از این ترمینال در حال اجراست؛ نخست آن را متوقف کن.', 'warning');
      return;
    }
    // The tab's own row is the one being ended, connected or detached alike.
    const session = (tab === activeTerminal ? termSession : null) || tab.session || null;
    if (tab === activeTerminal) { activeTerminal = null; termSession = null; }
    if (session && session.state === 'open') {
      try { await request('/workspace/terminal-close', form({session: session.id})); } catch (_) { /* the tab still closes */ }
      // A remembered id that now points at a closed session would only make the
      // next reconnect look for a row that is gone.
      if (termRemembered() === session.id) termRemember('');
    }
    try { sessionStorage.removeItem('wsTermLog:' + project + ':' + tab.key); } catch (_) {}
    const at = termTabs.indexOf(tab);
    if (at >= 0) termTabs.splice(at, 1);
    if (!termTabs.length) {
      termTabs = [];
      termChunks = [];
      termAddTab(true);
      return;
    }
    if (!activeTerminal) termActivateTab(termTabs[Math.max(0, Math.min(at, termTabs.length - 1))]);
    else renderTermTabs();
  }
  termNewButton?.addEventListener('click', () => { termAddTab(true); if (activeTerminal) commandInput?.focus(); });

  /* ---- Notebook file bridge ------------------------------------------ */
  // The notebook reports whether the .ipynb on the server is behind the cells
  // on screen; that is exactly the tab dot's meaning, so it feeds the same
  // set the rest of the workspace uses to warn before closing a file.
  notebookRoot()?.addEventListener('ws:notebook-state', event => {
    const detail = event.detail || {};
    if (!detail.path) return;
    if (detail.dirty) dirtySet.add(detail.path);
    else if (files[detail.path] && dirtySet.has(detail.path)) dirtySet.delete(detail.path);
    syncDirty();
    refreshButtons();
  });

  /* ---- Keyboard map --------------------------------------------------- */
  document.addEventListener('keydown', event => {
    const target = event.target || {};
    // A form field owns the keyboard while it has focus; the code textarea is
    // the exception, because its shortcuts are the editor's own.
    const typing = Boolean(target.closest?.('input,textarea,select,[contenteditable="true"]')) && !target.dataset.wsCode;
    const modalOpen = Array.from(document.querySelectorAll('dialog')).some(d => d.open || d.hasAttribute('open'));
    const mod = event.ctrlKey || event.metaKey;
    // F3 / Shift+F3 move through the same match list as the popup's buttons.
    if (event.key === 'F3' && !typing && !modalOpen) { event.preventDefault(); findStep(event.shiftKey ? -1 : 1); return; }
    // Escape closes the find popup from anywhere outside its own fields; the
    // fields handle their own Escape so a half-typed query is not lost twice.
    if (event.key === 'Escape' && !typing && !modalOpen && findBar && !findBar.hidden) { event.preventDefault(); toggleFind(); return; }
    // Alt is the second modifier because Ctrl+W, Ctrl+Tab and Ctrl+PageUp are
    // the browser's own tab shortcuts and cannot be taken from it.
    if (event.altKey && !mod && !typing && !modalOpen) {
      if (event.key.toLowerCase() === 'w') { event.preventDefault(); if (selected) closeFile(selected); return; }
      if (event.key === 'PageDown') { event.preventDefault(); cycleTab(1); return; }
      if (event.key === 'PageUp') { event.preventDefault(); cycleTab(-1); return; }
      return;
    }
    if (!mod) return;
    if (event.altKey) {
      if (event.key.toLowerCase() === 'f' && !typing && !modalOpen) { event.preventDefault(); if (findBar?.hidden) toggleFind(); replaceInput?.focus(); }
      return;
    }
    if (modalOpen && !typing) return;
    const key = event.key.toLowerCase();
    if (key === 'b' && !typing) { event.preventDefault(); act('sidebar'); }
    if (event.key === '`') { event.preventDefault(); act('bottom'); commandInput?.focus(); }
    if (key === 'p' && !event.shiftKey && event.ctrlKey) { event.preventDefault(); showPane('terminal'); commandInput?.focus(); }
    if (event.key === 'Enter' && !typing && buttons.run && !buttons.run.disabled) { event.preventDefault(); act('run'); return; }
    if (event.key === '\\' && !typing && buttons.split && !buttons.split.disabled) { event.preventDefault(); act('split'); return; }
  });

})();
/* Project lists: one controller behind both the workspace list and the
   challenge catalogue. Search, the selects, the ordering and the mobile sheet
   all write into the same three controls, so a desk and a phone run one
   filtering path and can never disagree. Nothing is fetched: every row is
   already in the markup, and hiding one is a `hidden` attribute. */
(() => {
  const norm = value => (value || '').toString().trim().toLowerCase();
  const fa = value => Number(value).toLocaleString('fa-IR');
  const keyOf = select => select.dataset.challengeFilter || select.dataset.projectFilter || select.dataset.filterKey || '';

  function mountSheet(name, sync) {
    const sheet = document.querySelector('[data-filter-sheet][id="' + name + '"]');
    const trigger = document.querySelector('[data-open-sheet="' + name + '"]');
    if (!sheet || !trigger) return null;
    const groups = Array.from(sheet.querySelectorAll('[data-sheet-group]'));
    let closing = false;

    const paint = () => {
      groups.forEach(group => {
        const key = group.dataset.sheetGroup;
        const current = sync.read(key);
        group.querySelectorAll('.pn-sheet__chip').forEach(chip => {
          chip.setAttribute('aria-pressed', chip.dataset.value === current ? 'true' : 'false');
        });
      });
    };

    const open = () => {
      if (closing) return;
      paint();
      if (typeof sheet.showModal === 'function') sheet.showModal();
      else sheet.setAttribute('open', '');
      document.body.classList.add('has-sheet');
    };

    const close = restore => {
      if (!sheet.hasAttribute('open') || closing) return;
      const finish = () => {
        closing = false;
        sheet.classList.remove('is-closing');
        // The sheet is a real <dialog>: dropping the attribute would leave the
        // modal session running, so the exit goes through the element's API.
        if (typeof sheet.close === 'function') sheet.close();
        else sheet.removeAttribute('open');
        document.body.classList.remove('has-sheet');
        if (restore) trigger.focus();
      };
      closing = true;
      sheet.classList.add('is-closing');
      const done = () => { if (sheet.classList.contains('is-closing')) finish(); };
      sheet.addEventListener('animationend', done, { once: true });
      setTimeout(done, 220);
    };

    trigger.addEventListener('click', open);
    const closeButton = sheet.querySelector('[data-sheet-close]');
    if (closeButton) closeButton.addEventListener('click', () => close(true));
    sheet.addEventListener('click', event => { if (event.target === sheet) close(true); });
    sheet.addEventListener('cancel', event => { event.preventDefault(); close(true); });
    groups.forEach(group => {
      group.querySelectorAll('.pn-sheet__chip').forEach(chip => {
        chip.addEventListener('click', () => {
          group.querySelectorAll('.pn-sheet__chip').forEach(other => other.setAttribute('aria-pressed', 'false'));
          chip.setAttribute('aria-pressed', 'true');
        });
      });
    });
    const chosen = key => {
      const group = groups.find(node => node.dataset.sheetGroup === key);
      const chip = group && group.querySelector('.pn-sheet__chip[aria-pressed="true"]');
      return chip ? chip.dataset.value : '';
    };
    const applyButton = sheet.querySelector('[data-sheet-apply]');
    if (applyButton) applyButton.addEventListener('click', () => { sync.write(chosen); close(true); });
    const resetButton = sheet.querySelector('[data-sheet-reset]');
    if (resetButton) resetButton.addEventListener('click', () => { sync.clear(); close(true); });
    return { close };
  }

  function mountList(options) {
    const root = document.querySelector(options.root);
    if (!root) return;
    const search = root.querySelector(options.search);
    const selects = Array.from(root.querySelectorAll(options.filter));
    const sort = options.sort ? root.querySelector(options.sort) : null;
    const cards = Array.from(root.querySelectorAll(options.card));
    const count = root.querySelector(options.count);
    const empty = options.empty ? root.querySelector(options.empty) : null;
    const resets = Array.from(root.querySelectorAll(options.reset));
    if (!search || !cards.length) return;

    const total = cards.length;
    const label = shown => (shown === total ? fa(total) + ' ' + options.unit : fa(shown) + ' از ' + fa(total) + ' ' + options.unit);

    // Ordering never moves a node: each card carries its rank, so focus, the
    // details it holds and every event listener stay attached.
    const order = () => {
      const rule = sort ? (options.compare || {})[sort.value] : null;
      if (!rule) { cards.forEach(card => { card.style.order = ''; }); return; }
      cards.slice().sort(rule).forEach((card, index) => { card.style.order = String(index); });
    };

    const apply = () => {
      const query = norm(search.value);
      const picks = selects.map(select => [keyOf(select), norm(select.value)]);
      let shown = 0;
      cards.forEach(card => {
        let match = query === '' || (card.dataset.search || '').includes(query);
        picks.forEach(([key, value]) => {
          if (match && value !== '') match = norm(card.dataset[key]) === value;
        });
        card.hidden = !match;
        if (match) shown++;
      });
      order();
      if (count) count.textContent = label(shown);
      if (empty) empty.hidden = shown !== 0;
      const active = query !== '' || picks.some(([, value]) => value !== '');
      resets.forEach(button => { button.hidden = !active; });
    };

    const clearAll = focus => {
      search.value = '';
      selects.forEach(select => { select.value = ''; });
      // «تازه‌ترین» / «کاتالوگ» is whatever the server rendered first, so the
      // reset returns the list to the order it arrived in.
      if (sort) { const first = sort.querySelector('option'); if (first) sort.value = first.value; }
      apply();
      if (focus) search.focus();
    };

    let frame = 0;
    const schedule = () => {
      if (frame) return;
      frame = requestAnimationFrame(() => { frame = 0; apply(); });
    };
    search.addEventListener('input', schedule);
    selects.forEach(select => select.addEventListener('change', apply));
    if (sort) sort.addEventListener('change', apply);
    resets.forEach(button => button.addEventListener('click', () => clearAll(true)));

    if (options.sheet) {
      mountSheet(options.sheet, {
        read: key => { const select = selects.find(node => keyOf(node) === key); return select ? select.value : ''; },
        write: chosen => {
          selects.forEach(select => {
            if (chosen(keyOf(select)) !== undefined) select.value = chosen(keyOf(select));
          });
          apply();
        },
        clear: () => clearAll(false),
      });
    }

    apply();
  }

  const byText = (a, b) => (a.dataset.name || '').localeCompare(b.dataset.name || '', 'fa');
  const num = key => (a, b) => (Number(a.dataset[key]) || 0) - (Number(b.dataset[key]) || 0);

  mountList({
    root: '.pn-challenges',
    search: '[data-challenge-search]',
    filter: '[data-challenge-filter]',
    sort: '[data-challenge-sort]',
    card: '[data-challenge]',
    count: '[data-challenge-count]',
    empty: '[data-challenge-empty]',
    reset: '[data-challenge-reset]',
    sheet: 'challenge-sheet',
    unit: 'چالش',
    // Every rule is a real field of the catalogue entry, never an estimate.
    compare: {
      time: num('minutes'),
      xp: (a, b) => (Number(b.dataset.xp) || 0) - (Number(a.dataset.xp) || 0),
      name: byText,
    },
  });

  mountList({
    root: '.pn-projects',
    search: '[data-project-search]',
    filter: '[data-project-filter]',
    sort: '[data-project-sort]',
    card: '[data-project]',
    count: '[data-project-count]',
    empty: '[data-project-empty]',
    reset: '[data-project-reset]',
    sheet: 'project-sheet',
    unit: 'میزکار',
    compare: {
      recent: (a, b) => (Number(b.dataset.updated) || 0) - (Number(a.dataset.updated) || 0),
      oldest: (a, b) => (Number(a.dataset.updated) || 0) - (Number(b.dataset.updated) || 0),
      name: byText,
      state: (a, b) => (a.dataset.state === b.dataset.state ? 0 : (a.dataset.state === 'active' ? -1 : 1)),
    },
  });

})();
