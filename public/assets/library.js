/* Project Library: filtering over the catalogue already rendered on the page,
   plus saving a catalogue project into the account's own project list.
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
  };
  const termCount = shown => (shown === total ? fa(total) + ' پروژه' : fa(shown) + ' از ' + fa(total) + ' پروژه');

  const category = selects.find(select => select.dataset.libraryFilter === 'category');
  topics.forEach(link => {
    link.addEventListener('click', event => {
      if (!category) return;
      event.preventDefault();
      category.value = link.dataset.libraryTopic || '';
      apply();
    });
  });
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
  search.addEventListener('input', schedule);
  selects.forEach(select => select.addEventListener('change', () => { apply(); syncTopics(); }));
  reset.forEach(button => button.addEventListener('click', () => {
    search.value = '';
    selects.forEach(select => { select.value = ''; });
    apply();
    syncTopics();
    search.focus();
  }));

  const say = (text, isError = false, upgrade = null) => {
    if (!message) return;
    message.replaceChildren(document.createTextNode(text));
    if (upgrade) {
      const link = document.createElement('a');
      link.href = '/courses#plans';
      link.textContent = ' ارتقا به ' + upgrade;
      link.style.marginInlineStart = '0.4rem';
      message.append(link);
    }
    message.dataset.state = isError ? 'error' : 'ok';
  };

  const cardOf = form => form.closest('[data-library-card]');

  const paint = (card, saved, id) => {
    const badge = card.querySelector('[data-library-badge]');
    const foot = card.querySelector('.pn-challenge__foot');
    const current = foot.querySelector('form[data-library-action]');
    if (!current) return;
    const removeForm = document.createElement('form');
    removeForm.className = 'stack-form';
    removeForm.action = '/workspace/library/remove';
    removeForm.method = 'post';
    removeForm.dataset.libraryAction = 'remove';
    removeForm.innerHTML = '<input type="hidden" name="csrf" value="">' +
      '<input type="hidden" name="index" value="' + current.elements.index.value + '">' +
      '<button type="button" class="pn-btn pn-btn--ghost">حذف از فهرست من</button>';
    removeForm.elements.csrf.value = current.elements.csrf.value;

    const existingOpen = foot.querySelector('[data-library-open]');
    if (saved) {
      card.classList.remove('is-new', 'is-archived');
      card.classList.add('is-saved');
      if (badge) { badge.textContent = 'در فهرست من'; badge.className = 'pn-status pn-status--done'; }
      let open = existingOpen;
      if (!open) {
        open = document.createElement('a');
        open.className = 'pn-btn pn-btn--primary';
        open.dataset.libraryOpen = '';
        open.textContent = 'بازکردن میزکار';
        foot.prepend(open);
      }
      open.href = '/dashboard/workspace/' + id;
      current.remove();
      foot.insertBefore(removeForm, foot.querySelector('.pn-challenge__guide'));
    } else {
      card.classList.remove('is-new', 'is-saved');
      card.classList.add('is-archived');
      if (badge) { badge.textContent = 'در سطل بازیافت'; badge.className = 'pn-status pn-status--idle'; }
      if (existingOpen) existingOpen.remove();
      const saveForm = document.createElement('form');
      saveForm.className = 'stack-form';
      saveForm.action = '/workspace/library/save';
      saveForm.method = 'post';
      saveForm.dataset.libraryAction = 'save';
      saveForm.innerHTML = '<input type="hidden" name="csrf" value="">' +
        '<input type="hidden" name="index" value="' + current.elements.index.value + '">' +
        '<button type="button" class="pn-btn pn-btn--primary">بازگرداندن به فهرست من</button>';
      saveForm.elements.csrf.value = current.elements.csrf.value;
      current.replaceWith(saveForm);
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
    button.disabled = true;
    const title = card.querySelector('.pn-challenge__title')?.textContent?.trim() || 'پروژه';
    try {
      const response = await fetch(form.action, {
        method: 'POST',
        body: new FormData(form),
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
      });
      const body = await response.json().catch(() => ({}));
      if (!response.ok) {
        say(body.error || 'این تغییر انجام نشد. صفحه را دوباره بارگذاری کنید.', true, body.code === 'project_limit' ? body.upgrade : null);
        return;
      }
      if (form.dataset.libraryAction === 'save') {
        paint(card, true, body.id);
        say('«' + title + '» به فهرست پروژه‌های تو اضافه شد و در میزکار باز می‌شود.');
      } else {
        paint(card, false, null);
        say('«' + title + '» از فهرست تو برداشته شد؛ فایل‌هایش تا بازگردانی در سطل بازیافت می‌مانند.');
      }
    } catch (error) {
      say('ارتباط با سرور برقرار نشد. اتصال را بررسی کن و دوباره تلاش کن.', true);
    } finally {
      form.dataset.busy = '';
      button.disabled = false;
    }
  });

  apply();
})();
