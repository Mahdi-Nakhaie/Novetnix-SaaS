/* Project organisation screen: sticky-note autosave, inline task updates, tag
 * toggles, and the two controls a plain form cannot style — a select menu and a
 * Jalali date picker — plus the Pro upgrade call to action.
 *
 * The server is the only source of truth. Every request below sends the same
 * fields the plain form would, so a rejected request leaves the screen exactly
 * as the server left it and no local state can drift ahead of the database. If
 * this file never loads, every feature still works through ordinary form
 * posts: the native <select>, the native date field and the open task panels
 * are all in the markup, and only this layer replaces them.
 */
(() => {
  // The hub and the all-notes page share this file: both hold notes, and the
  // notes page adds the popup that edits them.
  const hub = document.querySelector('[data-pp-hub], [data-pp-allnotes]');
  if (!hub) return;

  const projectId = hub.dataset.project;
  const projectHref = `/dashboard/projects/${projectId}`;
  const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  const announce = (node, text, isError = false) => {
    if (!node) return;
    node.textContent = text;
    node.dataset.state = isError ? 'error' : 'ok';
  };

  const toPersian = value => String(value).replace(/[0-9]/g, digit => '۰۱۲۳۴۵۶۷۸۹'[Number(digit)]);
  const pad2 = value => String(value).padStart(2, '0');

  // A control changed by this file has to look changed to everyone else: the
  // rest of the page listens for the same events a reader would produce.
  function fire(node, type) {
    if (!node) return;
    if (typeof Event === 'function' && typeof node.dispatchEvent === 'function') {
      node.dispatchEvent(new Event(type, { bubbles: true }));
    } else if (typeof node.dispatch === 'function') {
      node.dispatch(type);
    }
  }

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

  // A card the server just printed, as a live element. Parsing inside a
  // template keeps the markup from running anything while it is detached.
  function parseItem(html) {
    const template = document.createElement('template');
    template.innerHTML = String(html).trim();
    return template.content.firstElementChild;
  }

  /* ---------- Jalali calendar arithmetic ----------
   * The same break table and the same integer arithmetic the server uses to
   * print jdate(), so a date picked here and a date printed there always agree.
   * Only Y-M-D crosses to the server; the Jalali form is display only. */
  const JAL_BREAKS = [-61, 9, 38, 199, 426, 686, 756, 818, 1111, 1181, 1210, 1635, 2060, 2097, 2192, 2262, 2324, 2394, 2456, 3178];
  const MONTHS = ['فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'];
  const WEEKDAYS = ['شنبه', 'یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه'];
  const div = (a, b) => Math.trunc(a / b);
  const mod = (a, b) => a - Math.floor(a / b) * b;

  function calendar(jy) {
    const bl = JAL_BREAKS.length;
    const gy = jy + 621;
    let leapJ = -14;
    let jp = JAL_BREAKS[0];
    let jump = 0;
    if (jy < jp || jy >= JAL_BREAKS[bl - 1]) throw new Error('year out of range');
    for (let i = 1; i < bl; i += 1) {
      const jm = JAL_BREAKS[i];
      jump = jm - jp;
      if (jy < jm) break;
      leapJ = leapJ + div(jump, 33) * 8 + div(mod(jump, 33), 4);
      jp = jm;
    }
    let n = jy - jp;
    leapJ = leapJ + div(n, 33) * 8 + div(mod(n, 33) + 3, 4);
    if (mod(jump, 33) === 4 && jump - n === 4) leapJ += 1;
    const leapG = div(gy, 4) - div((div(gy, 100) + 1) * 3, 4) - 150;
    const march = 20 + leapJ - leapG;
    if (jump - n < 6) n = n - jump + div(jump + 4, 33) * 33;
    let leap = mod(mod(n + 1, 33) - 1, 4);
    if (leap === -1) leap = 4;
    return { leap, gy, march };
  }

  function g2d(gy, gm, gd) {
    const d = div((gy + div(gm - 8, 6) + 100100) * 1461, 4) + div(153 * mod(gm + 9, 12) + 2, 5) + gd - 34840408;
    return d - div(div(gy + 100100 + div(gm - 8, 6), 100) * 3, 4) + 752;
  }

  function d2g(jdn) {
    let j = 4 * jdn + 139361631;
    j = j + div(div(4 * jdn + 183187720, 146097) * 3, 4) * 4 - 3908;
    const i = div(mod(j, 1461), 4) * 5 + 308;
    const gd = div(mod(i, 153), 5) + 1;
    const gm = mod(div(i, 153), 12) + 1;
    const gy = div(j, 1461) - 100100 + div(8 - gm, 6);
    return { gy, gm, gd };
  }

  function j2d(jy, jm, jd) {
    const c = calendar(jy);
    return g2d(c.gy, 3, c.march) + (jm - 1) * 31 - div(jm, 7) * (jm - 7) + jd - 1;
  }

  function d2j(jdn) {
    const gy = d2g(jdn).gy;
    let jy = gy - 621;
    const c = calendar(jy);
    let k = jdn - g2d(gy, 3, c.march);
    if (k >= 0) {
      if (k <= 185) return { jy, jm: 1 + div(k, 31), jd: mod(k, 31) + 1 };
      k -= 186;
    } else {
      jy -= 1;
      k += 179;
      if (c.leap === 1) k += 1;
    }
    return { jy, jm: 7 + div(k, 30), jd: mod(k, 30) + 1 };
  }

  const isLeap = jy => calendar(jy).leap === 0;
  const monthLength = (jy, jm) => (jm <= 6 ? 31 : (jm <= 11 ? 30 : (isLeap(jy) ? 30 : 29)));
  const isoFrom = g => `${g.gy}-${pad2(g.gm)}-${pad2(g.gd)}`;

  function isoParts(iso) {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso || '');
    return match ? { gy: Number(match[1]), gm: Number(match[2]), gd: Number(match[3]) } : null;
  }

  function todayG() {
    const now = new Date();
    return { gy: now.getFullYear(), gm: now.getMonth() + 1, gd: now.getDate() };
  }

  /* ---------- One popup layer ----------
   * Menus and the calendar live in a fixed layer at the end of the body: a card
   * never clips them, and the same code can flip them above the control when
   * there is no room below. */
  const layer = document.createElement('div');
  layer.className = 'pp-layer';
  (document.body || hub).append(layer);

  let openPopup = null;

  const isRtl = () => {
    const root = document.documentElement;
    return !root || !root.getAttribute || root.getAttribute('dir') !== 'ltr';
  };

  function place(node, anchor) {
    const rect = anchor.getBoundingClientRect ? anchor.getBoundingClientRect() : { top: 0, left: 0, width: 200, height: 38 };
    const bottom = typeof rect.bottom === 'number' ? rect.bottom : rect.top + (rect.height || 0);
    const right = typeof rect.right === 'number' ? rect.right : rect.left + (rect.width || 0);
    const vw = window.innerWidth || 360;
    const vh = window.innerHeight || 640;
    const edge = 8;
    // Measure the popup itself when the browser can: a calendar is wider than
    // the field that opened it, and both must stay inside the viewport.
    const own = node.offsetWidth || 0;
    const width = Math.min(Math.max(own || rect.width || 180, 180), vw - edge * 2);
    node.style.setProperty('min-width', `${Math.round(Math.min(width, vw - edge * 2))}px`);
    node.style.setProperty('max-width', `${Math.round(vw - edge * 2)}px`);
    const height = Math.min(node.scrollHeight || 280, vh - edge * 2);
    let top = bottom + 6;
    if (top + height > vh - edge) {
      node.classList.add('is-flipped');
      top = Math.max(edge, rect.top - 6 - height);
    } else {
      node.classList.remove('is-flipped');
    }
    node.style.setProperty('top', `${Math.round(top)}px`);
    if (isRtl()) {
      const offset = Math.min(Math.max(vw - right, edge), Math.max(edge, vw - edge - width));
      node.style.setProperty('right', `${Math.round(offset)}px`);
      node.style.setProperty('left', 'auto');
    } else {
      const offset = Math.min(Math.max(rect.left, edge), Math.max(edge, vw - edge - width));
      node.style.setProperty('left', `${Math.round(offset)}px`);
      node.style.setProperty('right', 'auto');
    }
  }

  function closePopup(returnFocus) {
    if (!openPopup) return;
    const current = openPopup;
    openPopup = null;
    if (current.anchor && current.anchor.setAttribute) current.anchor.setAttribute('aria-expanded', 'false');
    current.node.hidden = true;
    if (current.node.remove) current.node.remove();
    if (returnFocus && current.anchor && current.anchor.focus) current.anchor.focus();
  }

  function openWith(node, anchor) {
    closePopup(false);
    layer.append(node);
    node.hidden = false;
    anchor.setAttribute('aria-expanded', 'true');
    place(node, anchor);
    openPopup = { node, anchor };
  }

  if (typeof document.addEventListener === 'function') {
    document.addEventListener('pointerdown', event => {
      if (!openPopup) return;
      const inside = node => node && typeof node.contains === 'function' && node.contains(event.target);
      if (inside(openPopup.node) || inside(openPopup.anchor)) return;
      closePopup(false);
    }, true);
    document.addEventListener('keydown', event => {
      if (event.key === 'Escape' && openPopup) {
        event.preventDefault();
        closePopup(true);
      }
    });
  }
  if (typeof window.addEventListener === 'function') {
    const dismiss = () => closePopup(false);
    window.addEventListener('resize', dismiss);
    // A menu long enough to scroll is scrolled inside the popup itself; that
    // scroll must not be mistaken for the page moving and close the menu.
    window.addEventListener('scroll', event => {
      if (openPopup && openPopup.node && openPopup.node.contains(event.target)) return;
      dismiss();
    }, true);
  }

  const CHEVRON = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M14.5 6 8.5 12l6 6"/></svg>';

  /* ---------- Select menus ----------
   * The styled trigger ships in the markup; this only adds the menu, the
   * keyboard model and the value plumbing. The native select keeps the value
   * and stays the form field, so nothing about submission changes. */
  const selectWrappers = [];

  function syncSelect(wrapper) {
    const select = wrapper.querySelector('select');
    const value = wrapper.querySelector('[data-pp-select-value]');
    if (!select || !value) return;
    const options = Array.from(select.querySelectorAll('option'));
    const current = select.value;
    const option = options.find(item => item.getAttribute('value') === current) || options[0];
    value.textContent = option ? option.textContent : '';
    wrapper.classList.toggle('is-placeholder', current === '');
  }

  function refreshSelects() {
    for (let index = selectWrappers.length - 1; index >= 0; index -= 1) {
      const wrapper = selectWrappers[index];
      // A section the server replaced leaves its old wrappers detached; they
      // are dropped here so the list cannot grow without bound.
      if (!wrapper.isConnected) selectWrappers.splice(index, 1);
      else syncSelect(wrapper);
    }
  }

  function enhanceSelect(wrapper) {
    const select = wrapper.querySelector('select');
    const trigger = wrapper.querySelector('[data-pp-select-trigger]');
    if (!select || !trigger || wrapper.dataset.enhanced === '1') return;
    wrapper.dataset.enhanced = '1';
    selectWrappers.push(wrapper);
    // The trigger is now the keyboard face of this field; the native control
    // keeps the value and the submission but leaves the tab order.
    select.setAttribute('tabindex', '-1');
    select.setAttribute('aria-hidden', 'true');
    syncSelect(wrapper);

    const options = () => Array.from(select.querySelectorAll('option'));
    const optionValue = option => {
      const raw = option.getAttribute('value');
      return raw === null ? option.textContent : raw;
    };
    let active = 0;
    let menu = null;

    function focusItem(index) {
      if (!menu) return;
      const items = menu.querySelectorAll('[role="option"]');
      if (!items.length) return;
      active = Math.max(0, Math.min(index, items.length - 1));
      if (items[active] && typeof items[active].focus === 'function') items[active].focus();
    }

    function choose(index) {
      const option = options()[index];
      if (!option) return;
      select.value = optionValue(option);
      syncSelect(wrapper);
      closePopup(true);
      fire(select, 'change');
    }

    function open() {
      menu = document.createElement('div');
      menu.className = 'pp-select__menu';
      menu.setAttribute('role', 'listbox');
      const label = wrapper.querySelector('label');
      const name = label ? label.textContent : 'گزینه‌ها';
      menu.setAttribute('aria-label', name);
      options().forEach((option, index) => {
        const item = document.createElement('div');
        const selected = optionValue(option) === select.value;
        item.className = 'pp-select__option' + (selected ? ' is-selected' : '');
        item.setAttribute('role', 'option');
        item.setAttribute('id', `${select.id || 'pp-select'}-option-${index}`);
        item.setAttribute('aria-selected', selected ? 'true' : 'false');
        item.tabIndex = -1;
        item.textContent = option.textContent;
        item.addEventListener('click', () => choose(index));
        item.addEventListener('mouseenter', () => { active = index; });
        menu.append(item);
      });
      menu.addEventListener('keydown', event => {
        if (event.key === 'ArrowDown') { event.preventDefault(); focusItem(active + 1); }
        else if (event.key === 'ArrowUp') { event.preventDefault(); focusItem(active - 1); }
        else if (event.key === 'Home') { event.preventDefault(); focusItem(0); }
        else if (event.key === 'End') { event.preventDefault(); focusItem(options().length - 1); }
        else if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); choose(active); }
        else if (event.key === 'Tab') { closePopup(false); }
      });
      openWith(menu, trigger);
      const selectedIndex = options().findIndex(option => optionValue(option) === select.value);
      focusItem(selectedIndex < 0 ? 0 : selectedIndex);
    }

    trigger.addEventListener('click', event => {
      event.preventDefault();
      if (openPopup && openPopup.anchor === trigger) { closePopup(true); return; }
      open();
    });
    trigger.addEventListener('keydown', event => {
      if (event.key === 'ArrowDown' || event.key === 'ArrowUp') { event.preventDefault(); open(); }
    });
    // A change from anywhere else (a reset button, a server reply) still has to
    // reach the visible trigger.
    select.addEventListener('change', () => syncSelect(wrapper));
  }

  hub.querySelectorAll('[data-pp-select]').forEach(enhanceSelect);

  /* ---------- Date picker ----------
   * The native date field keeps the ISO value the server accepts; the trigger
   * and the calendar are the Persian face of it. */
  const dateWrappers = [];

  function dateLabel(iso) {
    const parts = isoParts(iso);
    if (!parts) return 'بدون مهلت';
    const jal = d2j(g2d(parts.gy, parts.gm, parts.gd));
    return `${toPersian(jal.jd)} ${MONTHS[jal.jm - 1]} ${toPersian(jal.jy)}`;
  }

  function syncDate(wrapper) {
    const input = wrapper.querySelector('input[type="date"]');
    const value = wrapper.querySelector('[data-pp-date-value]');
    if (!input || !value) return;
    value.textContent = dateLabel(input.value);
    wrapper.classList.toggle('is-empty', !input.value);
  }

  function refreshDates() {
    for (let index = dateWrappers.length - 1; index >= 0; index -= 1) {
      const wrapper = dateWrappers[index];
      if (!wrapper.isConnected) dateWrappers.splice(index, 1);
      else syncDate(wrapper);
    }
  }

  function enhanceDate(wrapper) {
    const input = wrapper.querySelector('input[type="date"]');
    const trigger = wrapper.querySelector('[data-pp-date-trigger]');
    if (!input || !trigger || wrapper.dataset.enhanced === '1') return;
    wrapper.dataset.enhanced = '1';
    dateWrappers.push(wrapper);
    input.setAttribute('tabindex', '-1');
    input.setAttribute('aria-hidden', 'true');
    syncDate(wrapper);

    const view = { jy: 0, jm: 1 };

    function choose(gy, gm, gd) {
      input.value = isoFrom({ gy, gm, gd });
      syncDate(wrapper);
      closePopup(true);
      fire(input, 'change');
    }

    function build() {
      const panel = document.createElement('div');
      panel.className = 'pp-datepicker';
      panel.setAttribute('role', 'dialog');
      panel.setAttribute('aria-modal', 'false');
      panel.setAttribute('aria-label', 'انتخاب تاریخ مهلت');

      const head = document.createElement('div');
      head.className = 'pp-datepicker__head';
      const previous = document.createElement('button');
      previous.type = 'button';
      previous.className = 'pp-datepicker__nav';
      previous.setAttribute('aria-label', 'ماه قبل');
      previous.innerHTML = CHEVRON;
      const title = document.createElement('span');
      title.className = 'pp-datepicker__month';
      title.setAttribute('aria-live', 'polite');
      const next = document.createElement('button');
      next.type = 'button';
      next.className = 'pp-datepicker__nav is-next';
      next.setAttribute('aria-label', 'ماه بعد');
      next.innerHTML = CHEVRON;
      head.append(previous, title, next);

      const weekdays = document.createElement('div');
      weekdays.className = 'pp-datepicker__weekdays';
      weekdays.setAttribute('aria-hidden', 'true');
      ['ش', 'ی', 'د', 'س', 'چ', 'پ', 'ج'].forEach(text => {
        const cell = document.createElement('span');
        cell.textContent = text;
        weekdays.append(cell);
      });

      const grid = document.createElement('div');
      grid.className = 'pp-datepicker__grid';
      grid.setAttribute('role', 'grid');
      grid.setAttribute('aria-label', 'روزهای ماه');

      const foot = document.createElement('div');
      foot.className = 'pp-datepicker__foot';
      const todayButton = document.createElement('button');
      todayButton.type = 'button';
      todayButton.className = 'pp-datepicker__quick';
      todayButton.textContent = 'امروز';
      const clearButton = document.createElement('button');
      clearButton.type = 'button';
      clearButton.className = 'pp-datepicker__quick';
      clearButton.textContent = 'بدون مهلت';
      foot.append(todayButton, clearButton);

      panel.append(head, weekdays, grid, foot);

      previous.addEventListener('click', () => {
        view.jm -= 1;
        if (view.jm < 1) { view.jm = 12; view.jy -= 1; }
        paint();
      });
      next.addEventListener('click', () => {
        view.jm += 1;
        if (view.jm > 12) { view.jm = 1; view.jy += 1; }
        paint();
      });
      todayButton.addEventListener('click', () => {
        const now = todayG();
        choose(now.gy, now.gm, now.gd);
      });
      clearButton.addEventListener('click', () => {
        input.value = '';
        syncDate(wrapper);
        closePopup(true);
        fire(input, 'change');
      });
      grid.addEventListener('keydown', event => {
        const days = Array.from(grid.querySelectorAll('button[data-day]'));
        const index = days.indexOf(event.target);
        if (index < 0) return;
        const moves = { ArrowRight: -1, ArrowLeft: 1, ArrowDown: 7, ArrowUp: -7, Home: -index, End: days.length - 1 - index };
        if (!(event.key in moves)) return;
        event.preventDefault();
        const target = days[index + moves[event.key]];
        if (target && target.focus) target.focus();
      });

      function paint() {
        title.textContent = `${MONTHS[view.jm - 1]} ${toPersian(view.jy)}`;
        grid.replaceChildren();
        const selectedParts = isoParts(input.value);
        const selectedJ = selectedParts ? d2j(g2d(selectedParts.gy, selectedParts.gm, selectedParts.gd)) : null;
        const now = todayG();
        const todayJ = d2j(g2d(now.gy, now.gm, now.gd));
        const first = j2d(view.jy, view.jm, 1);
        const firstG = d2g(first);
        const offset = (new Date(Date.UTC(firstG.gy, firstG.gm - 1, firstG.gd)).getUTCDay() + 1) % 7;
        const length = monthLength(view.jy, view.jm);
        let day = 1;
        for (let row = 0; row < 6; row += 1) {
          const tr = document.createElement('div');
          tr.className = 'pp-datepicker__row';
          tr.setAttribute('role', 'row');
          for (let column = 0; column < 7; column += 1) {
            const index = row * 7 + column;
            const cell = document.createElement('div');
            cell.className = 'pp-datepicker__cell';
            cell.setAttribute('role', 'gridcell');
            if (index >= offset && day <= length) {
              const date = { jy: view.jy, jm: view.jm, jd: day };
              const gregorian = d2g(j2d(date.jy, date.jm, date.jd));
              const iso = isoFrom(gregorian);
              const isSelected = selectedJ && selectedJ.jy === date.jy && selectedJ.jm === date.jm && selectedJ.jd === date.jd;
              const isToday = todayJ.jy === date.jy && todayJ.jm === date.jm && todayJ.jd === date.jd;
              const button = document.createElement('button');
              button.type = 'button';
              button.className = 'pp-datepicker__day'
                + (isSelected ? ' is-selected' : '')
                + (isToday ? ' is-today' : '')
                + (column === 6 ? ' is-rest' : '');
              button.dataset.day = String(day);
              button.setAttribute('aria-label', `${toPersian(date.jd)} ${MONTHS[date.jm - 1]} ${toPersian(date.jy)}${isToday ? '، امروز' : ''}${isSelected ? '، انتخاب‌شده' : ''}`);
              if (isSelected) button.setAttribute('aria-current', 'date');
              button.textContent = toPersian(date.jd);
              button.addEventListener('click', () => choose(gregorian.gy, gregorian.gm, gregorian.gd));
              cell.append(button);
              day += 1;
            }
            tr.append(cell);
          }
          grid.append(tr);
        }
      }

      paint();
      return panel;
    }

    function open() {
      const current = isoParts(input.value);
      if (current) {
        const jal = d2j(g2d(current.gy, current.gm, current.gd));
        view.jy = jal.jy;
        view.jm = jal.jm;
      } else {
        const jal = d2j(g2d(todayG().gy, todayG().gm, todayG().gd));
        view.jy = jal.jy;
        view.jm = jal.jm;
      }
      const panel = build();
      openWith(panel, trigger);
      const selected = panel.querySelector('.pp-datepicker__day.is-selected') || panel.querySelector('.pp-datepicker__day');
      if (selected && selected.focus) selected.focus();
    }

    trigger.addEventListener('click', event => {
      event.preventDefault();
      if (openPopup && openPopup.anchor === trigger) { closePopup(true); return; }
      open();
    });
    input.addEventListener('change', () => syncDate(wrapper));
  }

  hub.querySelectorAll('[data-pp-date]').forEach(enhanceDate);

  /* ---------- Sticky notes: autosave ---------- */
  const noteMessage = hub.querySelector('[data-pp-note-message]');

  const notesSection = hub.querySelector('[data-pp-notes]');
  const notesTally = hub.querySelector('[data-pp-notes-tally]');

  function paintTally(shown) {
    if (!notesTally || !notesSection) return;
    const total = Math.max(0, Number(notesSection.dataset.ppNotesTotal || 0));
    if (total === 0) { notesTally.textContent = 'بدون یادداشت'; return; }
    notesTally.textContent = total > shown
      ? `${toPersian(shown)} از ${toPersian(total)} یادداشت`
      : `${toPersian(total)} یادداشت`;
  }

  function noteCount() {
    const count = hub.querySelectorAll('[data-pp-note]').length;
    const label = hub.querySelector('[data-pp-note-count]');
    if (label) label.textContent = toPersian(count);
    const empty = hub.querySelector('[data-pp-notes-empty]');
    if (empty) empty.hidden = count > 0;
    paintTally(count);
    return count;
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
        const list = hub.querySelector('[data-pp-notes-list]');
        const node = payload.note && payload.note.html ? parseItem(payload.note.html) : null;
        if (!list || !node) {
          // Without the server's markup the only safe way to show the note is
          // the page that renders it.
          window.location.assign(`${projectHref}#note-${payload.note.id}`);
          return;
        }
        list.prepend(node);
        bindNote(node);
        noteCreate.reset();
        if (notesSection && notesSection.dataset.ppNotesTotal !== undefined) {
          notesSection.dataset.ppNotesTotal = String(Number(notesSection.dataset.ppNotesTotal || 0) + 1);
        }
        noteCount();
        announce(noteMessage, 'یادداشت اضافه شد.', false);
        if (typeof node.scrollIntoView === 'function') {
          node.scrollIntoView({ block: 'nearest', inline: 'center', behavior: reduceMotion ? 'auto' : 'smooth' });
        }
        const titleField = noteCreate.querySelector('input[name="title"]');
        if (titleField && typeof titleField.focus === 'function') titleField.focus();
      } catch (error) {
        announce(noteMessage, error.message, true);
      } finally {
        if (button) { button.disabled = false; button.textContent = button.dataset.label || 'افزودن یادداشت'; }
      }
    });
  }

  /* ---------- The rail: bring the note you just made into view ---------- */
  // The rail scrolls sideways, so a note arriving at either end has to be
  // walked to; the hash the server answers with is the note's own id.
  if (window.location && typeof window.location.hash === 'string' && window.location.hash.indexOf('#note-') === 0) {
    let target = null;
    try { target = document.querySelector(window.location.hash); } catch (error) { target = null; }
    if (target && typeof target.scrollIntoView === 'function') {
      target.scrollIntoView({ block: 'nearest', inline: 'center' });
    }
  }

  /* ---------- The notes popup ----------
   * Choose a note, see what it says now, write what it should say, apply. It
   * posts the same fields the inline form does — revision included — so an edit
   * made somewhere else is refused here exactly as it is there. */
  const notesModal = hub.querySelector('[data-pp-notes-modal]');
  // A browser has showModal(); the fallback keeps the same code path testable
  // and leaves the dialog usable where the method is missing.
  const openModal = () => {
    if (typeof notesModal.showModal === 'function') notesModal.showModal();
    else notesModal.setAttribute('open', '');
  };
  const closeModal = () => {
    if (typeof notesModal.close === 'function') notesModal.close();
    else notesModal.removeAttribute('open');
  };
  if (notesModal) {
    const dataNode = document.querySelector('[data-pp-notes-data]');
    let notesData = [];
    try { notesData = JSON.parse(dataNode ? dataNode.textContent : '[]') || []; } catch (error) { notesData = []; }
    const byId = new Map(notesData.map(note => [String(note.id), note]));

    const editor = notesModal.querySelector('[data-pp-notes-editor]');
    const picker = notesModal.querySelector('select[data-pp-notes-picker], [data-pp-notes-picker] select');
    const titleField = notesModal.querySelector('[data-pp-notes-editor-title]');
    const bodyField = notesModal.querySelector('[data-pp-notes-editor-body]');
    const idField = notesModal.querySelector('[data-pp-notes-editor-id]');
    const revisionField = notesModal.querySelector('[data-pp-notes-editor-revision]');
    const editorState = notesModal.querySelector('[data-pp-notes-editor-state]');
    const openButton = hub.querySelector('[data-pp-notes-edit]');

    function paintEditor(kind, text) {
      if (!editorState) return;
      editorState.dataset.state = kind;
      editorState.textContent = text;
    }

    function fill(id) {
      const note = byId.get(String(id)) || notesData[0];
      if (!note || !editor) return;
      if (idField) idField.value = String(note.id);
      if (revisionField) revisionField.value = String(note.revision);
      if (titleField) titleField.value = note.title || '';
      if (bodyField) bodyField.value = note.body || '';
      if (picker && picker.value !== String(note.id)) { picker.value = String(note.id); refreshSelects(); }
      paintEditor('idle', note.updated_label ? `آخرین ویرایش: ${note.updated_label}` : '');
    }

    function refreshCard(note) {
      const card = hub.querySelector(`[data-pp-note][data-id="${note.id}"]`);
      if (!card) return;
      const form = card.querySelector('[data-pp-note-form]');
      const title = card.querySelector('[data-pp-note-form] input[name="title"]');
      const body = card.querySelector('[data-pp-note-form] textarea[name="body"]');
      if (title && typeof note.title === 'string') title.value = note.title;
      if (body && typeof note.body === 'string') body.value = note.body;
      card.querySelectorAll('input[name="revision"]').forEach(field => { field.value = String(note.revision); });
      card.dataset.revision = String(note.revision);
      const stamp = card.querySelector('.pp-note__stamp');
      if (stamp && note.updated_label) stamp.textContent = note.updated_label;
      const state = card.querySelector('[data-pp-save-state]');
      if (state) {
        state.dataset.state = 'saved';
        state.textContent = note.updated_label ? `ذخیره شد · ${note.updated_label}` : 'ذخیره شد';
      }
      if (form) form.dataset.synced = '1';
    }

    if (openButton) {
      openButton.addEventListener('click', () => {
        fill(picker ? picker.value : (notesData[0] && notesData[0].id));
        openModal();
        if (bodyField && typeof bodyField.focus === 'function') bodyField.focus();
      });
    }

    notesModal.querySelectorAll('[data-pp-notes-close]').forEach(button => {
      button.addEventListener('click', () => closeModal());
    });

    picker?.addEventListener('change', () => {
      // Drop what has not been applied before loading the next note, so a
      // half-typed edit can never land on the wrong note.
      fill(picker.value);
    });

    editor?.addEventListener('submit', async event => {
      event.preventDefault();
      const button = editor.querySelector('button[type="submit"], .pp-btn--primary');
      if (button) { button.disabled = true; button.dataset.label = button.textContent; button.textContent = 'در حال اعمال…'; }
      paintEditor('saving', 'در حال ذخیره…');
      try {
        const payload = await post(editor.getAttribute('action'), formFields(editor));
        const note = payload.note || {};
        const known = byId.get(String(note.id));
        if (known) {
          known.revision = note.revision;
          known.title = note.title ?? known.title;
          known.body = note.body ?? known.body;
          known.updated_label = note.updated_label || known.updated_label;
        }
        if (revisionField) revisionField.value = String(note.revision);
        refreshCard(note);
        paintEditor('saved', note.updated_label ? `ذخیره شد · ${note.updated_label}` : 'ذخیره شد');
        announce(noteMessage, 'تغییرات یادداشت اعمال شد.', false);
        closeModal();
      } catch (error) {
        paintEditor('error', error.message);
        announce(noteMessage, error.message, true);
      } finally {
        if (button) { button.disabled = false; button.textContent = button.dataset.label || 'اعمال تغییرات'; }
      }
    });
  }

  /* ---------- Tasks ---------- */
  const taskMessage = hub.querySelector('[data-pp-task-message]');
  const STATUS_LABELS = { open: 'باز', in_progress: 'در حال انجام', done: 'انجام‌شده' };
  const PRIORITY_LABELS = { high: 'بالا', normal: 'معمولی', low: 'کم' };

  function taskCounts() {
    const rows = Array.from(hub.querySelectorAll('[data-pp-task]'));
    const open = rows.filter(row => row.dataset.status !== 'done').length;
    const done = rows.length - open;
    const label = hub.querySelector('[data-pp-task-count]');
    if (label) label.textContent = `${toPersian(open)} باز · ${toPersian(done)} انجام‌شده`;
    const empty = hub.querySelector('[data-pp-tasks-empty]');
    if (empty) empty.hidden = rows.length > 0;
  }

  function paintTask(task, row) {
    const title = task.querySelector('[data-pp-task-title]');
    if (title) title.textContent = row.title ?? title.textContent;
    const description = task.querySelector('[data-pp-task-desc]');
    if (description) {
      const text = String(row.description || '').trim();
      description.textContent = text;
      description.hidden = text === '';
    }
    const status = task.querySelector('[data-pp-task-status]');
    if (status) {
      status.textContent = STATUS_LABELS[row.status] || row.status;
      status.className = `pp-chip pp-chip--status pp-chip--${String(row.status).replace(/_/g, '-')}`;
    }
    const priority = task.querySelector('[data-pp-task-priority]');
    if (priority) {
      priority.className = `pp-chip pp-chip--priority pp-chip--${row.priority}`;
      const value = priority.querySelector('[data-pp-task-priority-value]');
      if (value) value.textContent = PRIORITY_LABELS[row.priority] || row.priority;
    }
    const due = task.querySelector('.pp-task__due');
    if (due) {
      due.className = `pp-task__due pp-task__due--${row.due_state}`;
      const label = due.querySelector('[data-pp-task-due-label]') || due;
      label.textContent = row.due_label || '';
      due.hidden = !row.due_label;
    }
    const stamp = task.querySelector('.pp-task__stamp');
    if (stamp && row.updated_label) stamp.textContent = `آخرین تغییر ${row.updated_label}`;
    task.dataset.search = `${row.title || ''} ${row.description || ''}`.trim();
  }

  // The task's edit form lives in a popup opened by the row's pencil; nothing
  // on the row itself changes the stored task except the done checkbox.
  function openTaskDialog(dialog) {
    if (!dialog) return;
    refreshSelects();
    refreshDates();
    if (typeof dialog.showModal === 'function') dialog.showModal();
    else dialog.setAttribute('open', '');
    const title = dialog.querySelector('input[name="title"]');
    if (title && typeof title.focus === 'function') title.focus();
  }

  function closeTaskDialog(dialog) {
    if (!dialog) return;
    if (typeof dialog.close === 'function') dialog.close();
    else dialog.removeAttribute('open');
  }

  function bindTask(task) {
    const form = task.querySelector('[data-pp-task-form]');
    if (!form) return;
    const state = task.querySelector('[data-pp-save-state]');
    const checkbox = task.querySelector('[data-pp-task-done]');
    const dialog = task.querySelector('[data-pp-task-modal]');
    const opener = task.querySelector('[data-pp-task-open]');
    let busy = false;

    const paint = (kind, text) => {
      if (!state) return;
      state.dataset.state = kind;
      state.textContent = text;
    };

    async function save(closeAfter = false) {
      if (busy) return;
      busy = true;
      paint('saving', 'در حال ذخیره…');
      try {
        const payload = await post('/workspace/tasks', formFields(form));
        const row = payload.task;
        form.querySelectorAll('input[name="revision"]').forEach(field => { field.value = String(row.revision); });
        task.dataset.revision = String(row.revision);
        task.dataset.status = row.status;
        task.dataset.priority = row.priority;
        task.dataset.due = row.due_state === 'overdue' ? 'overdue' : '';
        task.classList.toggle('is-done', row.status === 'done');
        task.classList.toggle('is-overdue', row.due_state === 'overdue');
        if (checkbox) checkbox.checked = row.status === 'done';
        paintTask(task, row);
        refreshSelects();
        refreshDates();
        paint('saved', 'ذخیره شد');
        taskCounts();
        applyTaskFilter();
        if (closeAfter) closeTaskDialog(dialog);
      } catch (error) {
        paint('error', error.message);
        announce(taskMessage, error.message, true);
      } finally {
        busy = false;
      }
    }

    form.addEventListener('submit', event => { event.preventDefault(); save(true); });
    task.querySelectorAll('[data-pp-task-save]').forEach(button => {
      button.addEventListener('click', event => { event.preventDefault(); save(true); });
    });
    if (opener) opener.addEventListener('click', () => openTaskDialog(dialog));
    task.querySelectorAll('[data-pp-task-close]').forEach(button => {
      button.addEventListener('click', () => closeTaskDialog(dialog));
    });
    if (dialog) {
      dialog.addEventListener('cancel', event => { event.preventDefault(); closeTaskDialog(dialog); });
      dialog.addEventListener('click', event => { if (event.target === dialog) closeTaskDialog(dialog); });
    }
    if (checkbox) {
      checkbox.addEventListener('change', () => {
        const status = form.elements.status;
        if (status) status.value = checkbox.checked ? 'done' : 'open';
        refreshSelects();
        save(false);
      });
    }
  }

  // Each task carries its own edit form inside a native disclosure: it opens
  // without a line of script, and the row above it stays a summary to read.
  hub.querySelectorAll('[data-pp-task]').forEach(bindTask);

  /* ---------- Destructive actions ask first ---------- */
  // The confirmation lives on the button, so it also covers the plain form post
  // when this file is not running. It asks before the submission, not after.
  // Delegated, because notes and tasks arrive after load without a reload.
  hub.addEventListener('click', event => {
    const button = event.target.closest('[data-confirm]');
    if (!button || event.defaultPrevented) return;
    if (!window.confirm(button.dataset.confirm)) event.preventDefault();
  });

  /* ---------- Delete: notes and tasks ---------- */
  // One delegated submit covers every card on the page, including the ones the
  // server printed after the last reload.
  hub.addEventListener('submit', async event => {
    const form = event.target.closest('[data-pp-form]');
    if (!form) return;
    const container = form.closest('[data-pp-note], [data-pp-task]');
    if (!container) return;
    if (form.dataset.busy === '1') return;
    event.preventDefault();
    form.dataset.busy = '1';
    const isNote = !!form.closest('[data-pp-note]');
    try {
      await post(form.getAttribute('action'), formFields(form));
      container.remove();
      if (isNote) {
        if (notesSection && notesSection.dataset.ppNotesTotal !== undefined) {
          notesSection.dataset.ppNotesTotal = String(Math.max(0, Number(notesSection.dataset.ppNotesTotal) - 1));
        }
        noteCount();
        announce(noteMessage, 'یادداشت حذف شد.', false);
      }
      else { taskCounts(); applyTaskFilter(); announce(taskMessage, 'کار حذف شد.', false); }
    } catch (error) {
      form.dataset.busy = '';
      announce(isNote ? noteMessage : taskMessage, error.message, true);
    }
  });

  /* ---------- Task create ---------- */
  const taskCreate = hub.querySelector('[data-pp-task-create]');
  if (taskCreate) {
    taskCreate.addEventListener('submit', async event => {
      event.preventDefault();
      // The first button in this form is a select trigger; the submit is the
      // only one without type="button".
      const button = taskCreate.querySelector('button[type="submit"], button:not([type])');
      const fields = formFields(taskCreate);
      if ((fields.title || '').trim() === '') {
        announce(taskMessage, 'عنوان کار را وارد کن.', true);
        taskCreate.querySelector('input[name="title"]')?.focus();
        return;
      }
      if (button) { button.disabled = true; button.dataset.label = button.textContent; button.textContent = 'در حال ذخیره…'; }
      try {
        const payload = await post('/workspace/tasks', fields);
        const list = hub.querySelector('[data-pp-tasks-list]');
        const node = payload.task && payload.task.html ? parseItem(payload.task.html) : null;
        if (!list || !node) {
          window.location.assign(`${projectHref}#task-${payload.task.id}`);
          return;
        }
        list.prepend(node);
        node.querySelectorAll('[data-pp-select]').forEach(enhanceSelect);
        node.querySelectorAll('[data-pp-date]').forEach(enhanceDate);
        bindTask(node);
        taskCreate.reset();
        refreshSelects();
        refreshDates();
        taskCounts();
        applyTaskFilter();
        announce(taskMessage, 'کار اضافه شد.', false);
        if (typeof node.scrollIntoView === 'function') {
          node.scrollIntoView({ block: 'nearest', behavior: reduceMotion ? 'auto' : 'smooth' });
        }
        const titleField = taskCreate.querySelector('input[name="title"]');
        if (titleField && typeof titleField.focus === 'function') titleField.focus();
      } catch (error) {
        announce(taskMessage, error.message, true);
      } finally {
        if (button) { button.disabled = false; button.textContent = button.dataset.label || 'افزودن'; }
      }
    });
  }

  /* ---------- Task filters ---------- */
  const search = hub.querySelector('[data-pp-task-search]');
  const searchClear = hub.querySelector('[data-pp-task-clear]');
  const statusFilter = hub.querySelector('[data-pp-task-filter="status"]');
  const priorityFilter = hub.querySelector('[data-pp-task-filter="priority"]');
  const reset = hub.querySelector('[data-pp-task-reset]');
  const none = hub.querySelector('[data-pp-tasks-none]');

  // The clear control is part of the search field, not a second one: it shows
  // only while there is something to clear and puts the caret back in the box.
  function syncSearchClear() {
    if (!search || !searchClear) return;
    searchClear.hidden = search.value === '';
  }

  function applyTaskFilter() {
    if (!search) return;
    syncSearchClear();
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
  searchClear?.addEventListener('click', () => {
    if (!search) return;
    search.value = '';
    applyTaskFilter();
    if (typeof search.focus === 'function') search.focus();
  });
  syncSearchClear();
  reset?.addEventListener('click', () => {
    if (search) search.value = '';
    if (statusFilter) statusFilter.value = '';
    if (priorityFilter) priorityFilter.value = '';
    refreshSelects();
    applyTaskFilter();
  });

  /* ---------- Tags: toggle, create, delete ---------- */
  // Tag chips, counts, the category select and the tags on the project's own
  // card are printed by the server together. After a tag action the server
  // sends that markup back, so the page updates in place and never reloads.
  function swapOrganize(payload) {
    if (!payload) return;
    const current = hub.querySelector('.pp-organize');
    if (current && typeof payload.organize === 'string' && payload.organize.trim() !== '') {
      const fresh = parseItem(payload.organize);
      if (fresh) {
        current.replaceWith(fresh);
        fresh.querySelectorAll('[data-pp-select]').forEach(enhanceSelect);
        fresh.querySelectorAll('[data-pp-date]').forEach(enhanceDate);
        refreshSelects();
        refreshDates();
      }
    }
    if (typeof payload.meta_tags === 'string' && payload.meta_tags.trim() !== '') {
      const tagsCard = hub.querySelector('[data-pp-meta-tags]');
      const fresh = parseItem(payload.meta_tags);
      if (tagsCard && fresh) tagsCard.replaceWith(fresh);
    }
  }

  hub.addEventListener('submit', async event => {
    const form = event.target.closest('.pp-organize [data-pp-form]');
    if (!form || !(form.getAttribute('action') || '').includes('/workspace/tags')) return;
    event.preventDefault();
    if (form.dataset.busy === '1') return;
    form.dataset.busy = '1';
    const button = form.querySelector('button');
    if (button) button.classList.add('is-busy');
    try {
      const payload = await post(form.getAttribute('action'), formFields(form));
      swapOrganize(payload);
    } catch (error) {
      form.dataset.busy = '';
      if (button) button.classList.remove('is-busy');
      if (!reduceMotion) form.classList.add('is-error');
      window.setTimeout(() => form.classList.remove('is-error'), 1200);
      window.alert(error.message);
    }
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

  /* ---------- Reveal the upgraded controls ----------
   * Only now, after every control has its behaviour, does the styled trigger
   * replace the native one. A failed script leaves the native controls. */
  if (document.body && document.body.classList) document.body.classList.add('pp-js');
})();
