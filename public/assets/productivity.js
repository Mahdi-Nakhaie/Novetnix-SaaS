/* Project organisation screen: sticky-note autosave, inline task updates, tag
 * toggles and the Pro upgrade call to action.
 *
 * The server is the only source of truth. Every request below sends the same
 * fields the plain form would, so a rejected request leaves the screen exactly
 * as the server left it and no local state can drift ahead of the database. If
 * this file never loads, every feature still works through ordinary form
 * posts; this layer only removes the page reload.
 */
(() => {
  const hub = document.querySelector('[data-pp-hub]');
  if (!hub) return;

  const projectId = hub.dataset.project;
  const projectHref = `/dashboard/projects/${projectId}`;
  const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  const announce = (node, text, isError = false) => {
    if (!node) return;
    node.textContent = text;
    node.dataset.state = isError ? 'error' : 'ok';
  };

  async function post(url, fields) {
    const body = new FormData();
    Object.keys(fields).forEach(key => body.set(key, fields[key] ?? ''));
    body.set('async', '1');
    const response = await fetch(url, {
      method: 'POST',
      body,
      credentials: 'same-origin',
      headers: { 'X-NV-Async': '1', Accept: 'application/json' },
    });
    let payload = null;
    try { payload = await response.json(); } catch (error) { payload = null; }
    if (!response.ok || !payload || !payload.ok) {
      throw new Error((payload && payload.error) || 'ذخیره انجام نشد؛ دوباره تلاش کن.');
    }
    return payload;
  }

  function formFields(form) {
    const fields = {};
    new FormData(form).forEach((value, key) => { fields[key] = typeof value === 'string' ? value : ''; });
    return fields;
  }

  /* ---------- Sticky notes: autosave ---------- */
  const noteMessage = hub.querySelector('[data-pp-note-message]');

  function noteCount() {
    const count = hub.querySelectorAll('[data-pp-note]').length;
    const label = hub.querySelector('[data-pp-note-count]');
    if (label) label.textContent = toPersian(count);
    const empty = hub.querySelector('[data-pp-notes-empty]');
    if (empty) empty.hidden = count > 0;
    return count;
  }

  function toPersian(value) {
    return String(value).replace(/[0-9]/g, digit => '۰۱۲۳۴۵۶۷۸۹'[Number(digit)]);
  }

  function bindNote(note) {
    const form = note.querySelector('[data-pp-note-form]');
    const state = note.querySelector('[data-pp-save-state]');
    if (!form) return;
    let timer = null;
    let inflight = null;
    let dirty = false;
    const stamp = state ? state.textContent : '';

    const paint = (kind, text) => {
      if (!state) return;
      state.dataset.state = kind;
      state.textContent = text;
    };

    async function save() {
      if (inflight) { dirty = true; return; }
      clearTimeout(timer);
      timer = null;
      dirty = false;
      paint('saving', 'در حال ذخیره…');
      inflight = post('/workspace/notes', formFields(form));
      try {
        const payload = await inflight;
        form.elements.revision.value = payload.note.revision;
        paint('saved', payload.note.updated_label ? `ذخیره شد · ${payload.note.updated_label}` : 'ذخیره شد');
      } catch (error) {
        paint('error', error.message);
        announce(noteMessage, error.message, true);
      } finally {
        inflight = null;
        if (dirty) save();
      }
    }

    const schedule = () => {
      dirty = true;
      paint('pending', 'تغییر ذخیره نشده…');
      clearTimeout(timer);
      timer = setTimeout(save, 900);
    };

    note.querySelectorAll('input[name="title"], textarea[name="body"]').forEach(field => {
      field.addEventListener('input', schedule);
      field.addEventListener('blur', () => { if (dirty) save(); });
    });
    form.addEventListener('submit', event => { event.preventDefault(); save(); });
    if (stamp && state) state.textContent = stamp;
  }

  hub.querySelectorAll('[data-pp-note]').forEach(bindNote);

  /* ---------- Notes: create ---------- */
  const noteCreate = hub.querySelector('[data-pp-note-create]');
  if (noteCreate) {
    noteCreate.addEventListener('submit', async event => {
      event.preventDefault();
      const button = noteCreate.querySelector('button[type="submit"], button:not([type])');
      const fields = formFields(noteCreate);
      if ((fields.title || '').trim() === '' && (fields.body || '').trim() === '') {
        announce(noteMessage, 'یک عنوان یا متن بنویس تا یادداشت ساخته شود.', true);
        noteCreate.querySelector('textarea')?.focus();
        return;
      }
      if (button) { button.disabled = true; button.dataset.label = button.textContent; button.textContent = 'در حال ذخیره…'; }
      try {
        const payload = await post('/workspace/notes', fields);
        // The note's own markup comes from the server; reloading is how it
        // arrives without a second, drifting copy of it in this file.
        window.location.assign(`${projectHref}#note-${payload.note.id}`);
        return;
      } catch (error) {
        announce(noteMessage, error.message, true);
        if (button) { button.disabled = false; button.textContent = button.dataset.label || 'افزودن یادداشت'; }
      }
    });
  }

  /* ---------- Tasks ---------- */
  const taskMessage = hub.querySelector('[data-pp-task-message]');

  function taskCounts() {
    const rows = Array.from(hub.querySelectorAll('[data-pp-task]'));
    const open = rows.filter(row => row.dataset.status !== 'done').length;
    const done = rows.length - open;
    const label = hub.querySelector('[data-pp-task-count]');
    if (label) label.textContent = `${toPersian(open)} باز · ${toPersian(done)} انجام‌شده`;
    const empty = hub.querySelector('[data-pp-tasks-empty]');
    if (empty) empty.hidden = rows.length > 0;
  }

  function bindTask(task) {
    const form = task.querySelector('[data-pp-task-form]');
    if (!form) return;
    const state = task.querySelector('[data-pp-save-state]');
    const due = task.querySelector('.pp-task__due');
    const stamp = task.querySelector('.pp-task__stamp');
    const checkbox = task.querySelector('[data-pp-task-done]');
    const status = form.elements.status;
    let busy = false;

    const paint = (kind, text) => {
      if (!state) return;
      state.dataset.state = kind;
      state.textContent = text;
    };

    async function save(quiet = false) {
      if (busy) return;
      busy = true;
      if (!quiet) paint('saving', 'در حال ذخیره…');
      try {
        const payload = await post('/workspace/tasks', formFields(form));
        const row = payload.task;
        form.elements.revision.value = row.revision;
        task.dataset.revision = String(row.revision);
        task.dataset.status = row.status;
        task.dataset.priority = row.priority;
        task.dataset.due = row.due_state === 'overdue' ? 'overdue' : '';
        task.classList.toggle('is-done', row.status === 'done');
        task.classList.toggle('is-overdue', row.due_state === 'overdue');
        if (checkbox) checkbox.checked = row.status === 'done';
        if (due) {
          due.className = `pp-task__due pp-task__due--${row.due_state}`;
          due.textContent = row.due_label || '';
          due.hidden = !row.due_label;
        }
        if (stamp && row.updated_label) stamp.textContent = `آخرین تغییر ${row.updated_label}`;
        paint('saved', 'ذخیره شد');
        taskCounts();
        applyTaskFilter();
      } catch (error) {
        paint('error', error.message);
        announce(taskMessage, error.message, true);
      } finally {
        busy = false;
      }
    }

    form.addEventListener('submit', event => { event.preventDefault(); save(); });
    [status, form.elements.priority, form.elements.due_at].forEach(control => {
      if (!control) return;
      control.addEventListener('change', () => {
        announce(taskMessage, '', false);
        save();
      });
    });
    if (checkbox) {
      checkbox.addEventListener('change', () => {
        status.value = checkbox.checked ? 'done' : 'open';
        save();
      });
    }
    // A title edit is saved on blur rather than on every keystroke: renaming a
    // task is not the kind of change that should hit the database mid-word.
    form.elements.title?.addEventListener('blur', () => save(true));
    form.elements.description?.addEventListener('blur', () => save(true));
    form.elements.description?.addEventListener('change', () => save(true));
  }

  hub.querySelectorAll('[data-pp-task]').forEach(bindTask);

  /* ---------- Destructive actions ask first ---------- */
  // The confirmation lives on the button, so it also covers the plain form post
  // when this file is not running. It asks before the submission, not after.
  hub.querySelectorAll('[data-confirm]').forEach(button => {
    button.addEventListener('click', event => {
      if (!event.defaultPrevented && !window.confirm(button.dataset.confirm)) event.preventDefault();
    });
  });

  /* ---------- Delete: notes and tasks ---------- */
  hub.querySelectorAll('[data-pp-note] [data-pp-form], [data-pp-task] [data-pp-form]').forEach(form => {
    form.addEventListener('submit', async event => {
      if (form.dataset.busy === '1') return;
      // workspace.js already asked for confirmation on click for [data-confirm];
      // this only intercepts the submission that follows a confirmed click.
      event.preventDefault();
      form.dataset.busy = '1';
      const container = form.closest('[data-pp-note], [data-pp-task]');
      const isNote = !!form.closest('[data-pp-note]');
      try {
        await post(form.getAttribute('action'), formFields(form));
        container?.remove();
        if (isNote) { noteCount(); announce(noteMessage, 'یادداشت حذف شد.', false); }
        else { taskCounts(); applyTaskFilter(); announce(taskMessage, 'کار حذف شد.', false); }
      } catch (error) {
        form.dataset.busy = '';
        announce(isNote ? noteMessage : taskMessage, error.message, true);
      }
    });
  });

  /* ---------- Task create ---------- */
  const taskCreate = hub.querySelector('[data-pp-task-create]');
  if (taskCreate) {
    taskCreate.addEventListener('submit', async event => {
      event.preventDefault();
      const button = taskCreate.querySelector('button');
      const fields = formFields(taskCreate);
      if ((fields.title || '').trim() === '') {
        announce(taskMessage, 'عنوان کار را وارد کن.', true);
        taskCreate.querySelector('input[name="title"]')?.focus();
        return;
      }
      if (button) { button.disabled = true; button.dataset.label = button.textContent; button.textContent = 'در حال ذخیره…'; }
      try {
        const payload = await post('/workspace/tasks', fields);
        window.location.assign(`${projectHref}#task-${payload.task.id}`);
      } catch (error) {
        announce(taskMessage, error.message, true);
        if (button) { button.disabled = false; button.textContent = button.dataset.label || 'افزودن'; }
      }
    });
  }

  /* ---------- Task filters ---------- */
  const search = hub.querySelector('[data-pp-task-search]');
  const statusFilter = hub.querySelector('[data-pp-task-filter="status"]');
  const priorityFilter = hub.querySelector('[data-pp-task-filter="priority"]');
  const reset = hub.querySelector('[data-pp-task-reset]');
  const none = hub.querySelector('[data-pp-tasks-none]');

  function applyTaskFilter() {
    if (!search) return;
    const term = search.value.trim().toLowerCase();
    const statusValue = statusFilter ? statusFilter.value : '';
    const priorityValue = priorityFilter ? priorityFilter.value : '';
    let shown = 0;
    hub.querySelectorAll('[data-pp-task]').forEach(row => {
      const text = (row.dataset.search || '').toLowerCase();
      const matchesTerm = term === '' || text.includes(term);
      const matchesStatus = statusValue === ''
        || (statusValue === 'overdue' ? row.dataset.due === 'overdue' : row.dataset.status === statusValue);
      const matchesPriority = priorityValue === '' || row.dataset.priority === priorityValue;
      const visible = matchesTerm && matchesStatus && matchesPriority;
      row.hidden = !visible;
      if (visible) shown++;
    });
    if (none) none.hidden = shown !== 0 || hub.querySelectorAll('[data-pp-task]').length === 0;
    if (reset) reset.hidden = term === '' && statusValue === '' && priorityValue === '';
  }

  [search, statusFilter, priorityFilter].forEach(control => {
    if (!control) return;
    control.addEventListener('input', applyTaskFilter);
    control.addEventListener('change', applyTaskFilter);
  });
  reset?.addEventListener('click', () => {
    if (search) search.value = '';
    if (statusFilter) statusFilter.value = '';
    if (priorityFilter) priorityFilter.value = '';
    applyTaskFilter();
  });

  /* ---------- Tags: toggle, create, delete ---------- */
  const tagForms = Array.from(hub.querySelectorAll('.pp-organize [data-pp-form]'))
    .filter(form => (form.getAttribute('action') || '').includes('/workspace/tags'));

  tagForms.forEach(form => {
    form.addEventListener('submit', async event => {
      event.preventDefault();
      if (form.dataset.busy === '1') return;
      form.dataset.busy = '1';
      const button = form.querySelector('button');
      if (button) button.classList.add('is-busy');
      try {
        await post(form.getAttribute('action'), formFields(form));
        // Tag chips, counts and the category select are rendered together by the
        // server, so the page is asked for that state again.
        window.location.assign(`${projectHref}#pp-organize-title`);
      } catch (error) {
        form.dataset.busy = '';
        if (button) button.classList.remove('is-busy');
        if (!reduceMotion) form.classList.add('is-error');
        window.setTimeout(() => form.classList.remove('is-error'), 1200);
        window.alert(error.message);
      }
    });
  });

  /* ---------- Upgrade call to action ---------- */
  hub.querySelectorAll('[data-pp-upgrade]').forEach(link => {
    link.addEventListener('click', () => {
      if (link.dataset.busy === '1') return;
      link.dataset.busy = '1';
      link.setAttribute('aria-busy', 'true');
      link.classList.add('is-loading');
      const label = link.querySelector('[data-pp-upgrade-label]');
      if (label) label.textContent = 'در حال باز کردن پلن‌ها…';
    });
  });
})();
