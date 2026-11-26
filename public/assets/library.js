/* Project Library: filtering over the catalogue already rendered on the page,
   saving a catalogue project into the account's own project list, and the
   mobile filter sheet.

   The two filter layouts share one state: the desktop selects are the only
   source of truth, and the sheet writes into them before the same apply() runs.
   Nothing here decides access — the server re-checks ownership, duplicates and
   the plan's active-project limit on every request; the DOM only follows. */
(() => {
  const root = document.querySelector('[data-library]');
  if (!root) return;
  const search = root.querySelector('[data-library-search]');
  const selects = Array.from(root.querySelectorAll('[data-library-filter]'));
  const topics = Array.from(root.querySelectorAll('[data-library-topic]'));
  const cards = Array.from(root.querySelectorAll('[data-library-card]'));
  const count = root.querySelector('[data-library-count]');
  const empty = root.querySelector('[data-library-empty]');
  const reset = Array.from(root.querySelectorAll('[data-library-reset]'));
  const message = root.querySelector('[data-library-message]');
  if (!search || !cards.length) return;

  const norm = value => (value || '').toString().trim().toLowerCase();
  const fa = value => value.toLocaleString('fa-IR');
  const total = cards.length;
  const pick = key => selects.find(select => select.dataset.libraryFilter === key) || null;
  const category = pick('category');
  const level = pick('level');

  const termCount = shown => (shown === total ? fa(total) + ' پروژه' : fa(shown) + ' از ' + fa(total) + ' پروژه');

  const apply = () => {
    const query = norm(search.value);
    const picks = selects.map(select => [select.dataset.libraryFilter, norm(select.value)]);
    let shown = 0;
    cards.forEach(card => {
      let match = query === '' || (card.dataset.search || '').includes(query);
      picks.forEach(([key, value]) => {
        if (!match || value === '') return;
        match = norm(card.dataset[key]) === value;
      });
      card.hidden = !match;
      if (match) shown++;
    });
    if (count) count.textContent = termCount(shown);
    if (empty) empty.hidden = shown !== 0;
    const active = query !== '' || picks.some(([, value]) => value !== '');
    reset.forEach(button => { button.hidden = !active; });
    paintCount();
  };

  // ── Shared state helpers ────────────────────────────────────────────────
  const syncTopics = () => {
    const current = category ? category.value : '';
    topics.forEach(link => {
      if ((link.dataset.libraryTopic || '') === current) link.setAttribute('aria-current', 'page');
      else link.removeAttribute('aria-current');
    });
  };

  let frame = 0;
  const schedule = () => {
    if (frame) return;
    frame = requestAnimationFrame(() => { frame = 0; apply(); syncTopics(); });
  };

  const clearAll = () => {
    search.value = '';
    selects.forEach(select => { select.value = ''; });
    apply();
    syncTopics();
  };

  search.addEventListener('input', schedule);
  selects.forEach(select => select.addEventListener('change', () => { apply(); syncTopics(); }));
  reset.forEach(button => button.addEventListener('click', () => { clearAll(); search.focus(); }));
  topics.forEach(link => {
    link.addEventListener('click', event => {
      if (!category) return;
      event.preventDefault();
      category.value = link.dataset.libraryTopic || '';
      apply();
      syncTopics();
    });
  });

  // ── Mobile filter sheet ─────────────────────────────────────────────────
  // The platform supplies Escape, the overlay, focus containment and the
  // inert background. This script adds the labelled close path, the exit
  // animation, the scroll lock and the commit/cancel split.
  const sheet = root.querySelector('[data-library-sheet]');
  const trigger = root.querySelector('[data-library-open-sheet]');
  const countChip = root.querySelector('[data-library-filter-count]');
  const reduceMotion = () => typeof window !== 'undefined' && window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const groups = sheet ? Array.from(sheet.querySelectorAll('[data-library-sheet-group]')) : [];
  // The sheet's own selection: applied to the selects only on «اعمال فیلترها»,
  // so closing without applying leaves the current list exactly as it was.
  const draft = { category: '', level: '' };

  function paintCount() {
    if (!countChip) return;
    const active = selects.filter(select => select.value !== '').length + (search.value.trim() === '' ? 0 : 1);
    countChip.textContent = active ? fa(active) : '';
    countChip.hidden = active === 0;
  }

  function paintDraft() {
    groups.forEach(group => {
      const key = group.dataset.librarySheetGroup;
      group.querySelectorAll('.pn-sheet__chip').forEach(chip => {
        const value = chip.dataset.value || '';
        chip.setAttribute('aria-pressed', value === (draft[key] || '') ? 'true' : 'false');
      });
    });
  }

  let closing = false;
  function openSheet() {
    if (!sheet || closing) return;
    draft.category = category ? category.value : '';
    draft.level = level ? level.value : '';
    paintDraft();
    if (typeof sheet.showModal === 'function') sheet.showModal();
    else sheet.setAttribute('open', '');
    // Locking the page behind the sheet is the one thing the platform leaves
    // out; the class is removed by closeSheet so the page never stays frozen.
    document.body.classList.add('has-sheet');
  }
  function closeSheet(restoreFocus) {
    if (!sheet || !sheet.hasAttribute('open') || closing) return;
    closing = true;
    const finish = () => {
      closing = false;
      if (typeof sheet.close === 'function') sheet.close();
      else sheet.removeAttribute('open');
      document.body.classList.remove('has-sheet');
      if (restoreFocus && trigger) trigger.focus();
    };
    if (reduceMotion()) { finish(); return; }
    sheet.classList.add('is-closing');
    const panel = sheet.querySelector('.pn-sheet__panel');
    let done = false;
    const once = () => { if (done) return; done = true; sheet.classList.remove('is-closing'); finish(); };
    if (panel) panel.addEventListener('animationend', once, { once: true });
    // The animation's end event is the signal; the timer only guarantees the
    // sheet can never stay open if that event is missed.
    setTimeout(once, 280);
  }
  function resetSheet() {
    draft.category = '';
    draft.level = '';
    paintDraft();
  }

  if (sheet && trigger) {
    trigger.addEventListener('click', openSheet);
    const close = sheet.querySelector('[data-library-sheet-close]');
    if (close) close.addEventListener('click', () => closeSheet(true));
    // A click that lands on the dialog itself is a click on the backdrop: the
    // panel is the only child that covers the dialog's own box.
    sheet.addEventListener('click', event => { if (event.target === sheet) closeSheet(true); });
    // Escape always takes the same exit path, so the scroll lock is released
    // even when the motion is skipped.
    sheet.addEventListener('cancel', event => { event.preventDefault(); closeSheet(true); });
    groups.forEach(group => {
      const key = group.dataset.librarySheetGroup;
      group.addEventListener('click', event => {
        const chip = event.target.closest('.pn-sheet__chip');
        if (!chip) return;
        draft[key] = chip.dataset.value || '';
        paintDraft();
      });
    });
    const applyButton = sheet.querySelector('[data-library-sheet-apply]');
    if (applyButton) applyButton.addEventListener('click', () => {
      if (category) category.value = draft.category;
      if (level) level.value = draft.level;
      apply();
      syncTopics();
      closeSheet(true);
    });
    const resetButton = sheet.querySelector('[data-library-sheet-reset]');
    if (resetButton) resetButton.addEventListener('click', () => { resetSheet(); clearAll(); });
  }

  // ── Save / remove ───────────────────────────────────────────────────────
  const say = (text, isError = false) => {
    if (!message) return;
    message.textContent = text;
    message.dataset.state = isError ? 'error' : 'ok';
  };

  // One request contract for both actions: a bounded wait, a response that is
  // known to be JSON, and the server's own message when it refuses. The caller
  // always restores its button, so a failure can never leave it spinning.
  async function request(form) {
    const controller = new AbortController();
    let timedOut = false;
    const timer = setTimeout(() => { timedOut = true; controller.abort(); }, 25000);
    let response;
    try {
      response = await fetch(form.action, { method: 'POST', body: new FormData(form), credentials: 'same-origin', signal: controller.signal, headers: { Accept: 'application/json' } });
    } catch (error) {
      const offline = typeof navigator !== 'undefined' && navigator.onLine === false;
      const failure = new Error(timedOut
        ? 'پاسخ سرور در زمان مجاز نرسید؛ وضعیت پروژه نامشخص است. فهرست را دوباره بارگذاری کن و پیش از تکرار بررسی کن.'
        : offline
          ? 'اتصال به سرور قطع است. پس از وصل‌شدن دوباره تلاش کن.'
          : 'ارتباط با سرور برقرار نشد. اتصال را بررسی کن و دوباره تلاش کن.');
      failure.transport = true;
      throw failure;
    } finally { clearTimeout(timer); }
    if (!response.headers.get('Content-Type')?.includes('application/json')) {
      throw new Error(response.status === 419
        ? 'نشست شما منقضی شده است؛ صفحه را دوباره بارگذاری کن و پس از ورود دوباره تلاش کن.'
        : 'پاسخ سرور قابل خواندن نبود؛ صفحه را دوباره بارگذاری کن.');
    }
    let body;
    try { body = await response.json(); }
    catch (error) { throw new Error('پاسخ سرور قابل خواندن نبود؛ صفحه را دوباره بارگذاری کن.'); }
    if (!response.ok) {
      const failure = new Error(body.error || 'این تغییر انجام نشد. صفحه را دوباره بارگذاری کن.');
      failure.body = body;
      throw failure;
    }
    return body;
  }

  const cardOf = form => form.closest('[data-library-card]');

  const buildForm = (action, source, label, style) => {
    const form = document.createElement('form');
    form.className = 'stack-form';
    form.action = action;
    form.method = 'post';
    form.setAttribute('data-library-action', action.endsWith('/save') ? 'save' : 'remove');
    const csrf = document.createElement('input');
    csrf.type = 'hidden'; csrf.name = 'csrf'; csrf.value = source.elements.csrf.value;
    const index = document.createElement('input');
    index.type = 'hidden'; index.name = 'index'; index.value = source.elements.index.value;
    const button = document.createElement('button');
    button.type = 'button';
    button.className = style;
    button.textContent = label;
    form.append(csrf, index, button);
    return form;
  };

  const paint = (card, saved, id) => {
    const badge = card.querySelector('[data-library-badge]');
    const foot = card.querySelector('.pn-challenge__foot');
    const current = foot.querySelector('form[data-library-action]');
    if (!current) return;
    const guide = foot.querySelector('.pn-challenge__guide');

    if (saved) {
      card.classList.remove('is-new', 'is-archived');
      card.classList.add('is-saved');
      if (badge) { badge.textContent = 'در فهرست من'; badge.className = 'pn-status pn-status--done'; }
      let open = foot.querySelector('[data-library-open]');
      if (!open) {
        open = document.createElement('a');
        open.className = 'pn-btn pn-btn--primary';
        open.setAttribute('data-library-open', '');
        open.textContent = 'بازکردن میزکار';
        foot.prepend(open);
      }
      open.href = '/dashboard/workspace/' + id;
      current.remove();
      foot.insertBefore(buildForm('/workspace/library/remove', current, 'حذف از فهرست من', 'pn-btn pn-btn--ghost'), guide);
    } else {
      card.classList.remove('is-saved');
      card.classList.add('is-archived');
      if (badge) { badge.textContent = 'در سطل بازیافت'; badge.className = 'pn-status pn-status--idle'; }
      const open = foot.querySelector('[data-library-open]');
      if (open) open.remove();
      current.replaceWith(buildForm('/workspace/library/save', current, 'بازگرداندن به فهرست من', 'pn-btn pn-btn--primary'));
    }
  };

  root.addEventListener('click', async event => {
    const button = event.target.closest('form[data-library-action] button');
    if (!button) return;
    event.preventDefault();
    const form = button.closest('form');
    const card = cardOf(form);
    if (!card || form.dataset.busy === '1') return;
    form.dataset.busy = '1';
    const label = button.textContent;
    const action = form.dataset.libraryAction;
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    button.textContent = action === 'save' ? 'در حال ذخیره…' : 'در حال برداشتن…';
    const title = card.querySelector('.pn-challenge__title')?.textContent?.trim() || 'پروژه';
    try {
      const body = await request(form);
      if (action === 'save') {
        paint(card, true, body.id);
        // The workspace exists only once the server has answered with its id,
        // so navigation happens here and never before it.
        say('«' + title + '» به فهرست پروژه‌های تو اضافه شد؛ میزکار باز می‌شود.');
        location.assign('/dashboard/workspace/' + body.id);
        return;
      }
      paint(card, false, null);
      say('«' + title + '» از فهرست تو برداشته شد؛ فایل‌هایش تا بازگردانی در سطل بازیافت می‌مانند.');
    } catch (error) {
      // The workspace script owns the persistent quota dialog; the library only
      // reports the refusal and keeps its own inline line for anything else, so
      // both surfaces explain the limit the same way. An environment without
      // CustomEvent keeps the inline line and loses nothing else.
      if (error.body?.code === 'project_limit' && typeof CustomEvent === 'function') {
        document.dispatchEvent(new CustomEvent('pn:project-limit', { detail: error.body }));
      }
      say(error.message, true);
    } finally {
      form.dataset.busy = '';
      // The save form may already be gone from the DOM (the card was repainted)
      // or the page may be navigating; restoring a detached button is harmless.
      button.disabled = false;
      button.removeAttribute('aria-busy');
      button.textContent = label;
    }
  });

  apply();
})();
