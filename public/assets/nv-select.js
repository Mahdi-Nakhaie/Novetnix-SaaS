/* NOVENTIX — one dropdown, everywhere.
 *
 * The panel's native <select> elements are turned into the same menu the
 * project organisation screen uses: a NOVENTIX trigger, a listbox on a fixed
 * layer, keyboard navigation and a viewport-aware position. The native select
 * stays in the form, keeps its value and receives the same `change` event, so
 * every filter, form and script that already listens keeps working.
 *
 * Nothing here is required: with this file missing, every select is still a
 * real select the page styled itself. `body.nv-js` is added last, and only
 * then does the stylesheet hide the native control behind the trigger.
 */
(() => {
  const body = document.body;
  if (!body || !body.classList) return;
  // The panel always uses this menu. A public page opts in by marking the
  // block that owns its selects, so no other site form is touched.
  const optIn = document.querySelector('[data-nv-selects]');
  const panel = body.classList.contains('is-panel') && !body.classList.contains('is-admin');
  if (!panel && !optIn) return;
  const scope = panel ? document : optIn;

  const CARET = '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M6 9.5l6 6 6-6"/></svg>';

  const isRtl = () => {
    const root = document.documentElement;
    return !root || !root.getAttribute || root.getAttribute('dir') !== 'ltr';
  };

  /* ---------- The layer every menu is drawn on ---------- */
  let layer = document.querySelector('.nv-layer');
  if (!layer) {
    layer = document.createElement('div');
    layer.className = 'nv-layer';
    body.append(layer);
  }

  let openPopup = null;

  function place(node, anchor) {
    const rect = anchor.getBoundingClientRect ? anchor.getBoundingClientRect() : { top: 0, left: 0, width: 200, height: 46 };
    const bottom = typeof rect.bottom === 'number' ? rect.bottom : rect.top + (rect.height || 0);
    const right = typeof rect.right === 'number' ? rect.right : rect.left + (rect.width || 0);
    const vw = window.innerWidth || 360;
    const vh = window.innerHeight || 640;
    const edge = 8;
    const own = node.offsetWidth || 0;
    // A form column wants a 200px floor so a long label never wraps. A workbench
    // dropdown hangs off a 30px toolbar control and is cut to that control's own
    // width instead, so a two-item menu does not open as wide as a form field.
    const floor = node.classList.contains('ws-nv-menu') ? Math.min(rect.width || 0, 240) : 200;
    const width = Math.min(Math.max(own || rect.width || floor, floor), vw - edge * 2);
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
    // A modal <dialog> is drawn in the browser's top layer, above every
    // z-index, so a menu portalled to the shared body layer would open behind
    // it and could not be clicked. Inside a dialog the menu is drawn as part of
    // that dialog — still fixed to the viewport, still positioned from the
    // trigger — so it appears over the popup it belongs to.
    const dialog = anchor.closest && anchor.closest('dialog[open]');
    if (dialog) {
      node.style.position = 'fixed';
      node.style.zIndex = '3';
      node.style.pointerEvents = 'auto';
      dialog.append(node);
    } else {
      layer.append(node);
    }
    node.hidden = false;
    anchor.setAttribute('aria-expanded', 'true');
    place(node, anchor);
    openPopup = { node, anchor };
  }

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

  if (window.addEventListener) {
    const dismiss = () => closePopup(false);
    window.addEventListener('resize', dismiss);
    // A long list scrolls inside the menu, so a scroll that starts there must
    // not be read as the page moving under it and close the menu.
    window.addEventListener('scroll', event => {
      if (openPopup && openPopup.node && openPopup.node.contains(event.target)) return;
      dismiss();
    }, true);
  }

  /* ---------- The trigger and the menu ---------- */
  function fire(node, type) {
    if (!node) return;
    if (typeof Event === 'function' && typeof node.dispatchEvent === 'function') {
      node.dispatchEvent(new Event(type, { bubbles: true }));
    } else if (typeof node.dispatch === 'function') {
      node.dispatch(type);
    }
  }

  function optionValue(option) {
    const raw = option.getAttribute('value');
    return raw === null ? option.textContent : raw;
  }

  function labelFor(select, wrapper) {
    const explicit = select.getAttribute('aria-label');
    if (explicit) return explicit;
    const label = select.closest ? select.closest('label') : null;
    if (label) {
      // The visible caption is the label's own text, minus the control.
      const parts = label.childNodes ? Array.from(label.childNodes) : Array.from(label.children || []);
      const copy = parts
        .filter(node => node !== wrapper && !(node.querySelector && node.querySelector('select')))
        .map(node => (node.textContent || '').trim())
        .join(' ')
        .replace(/\s+/g, ' ')
        .trim();
      if (copy) return copy;
    }
    return select.getAttribute('title') || '';
  }

  function syncSelect(select, wrapper) {
    const value = wrapper.querySelector('[data-nv-select-value]');
    if (!value) return;
    const options = Array.from(select.options || select.querySelectorAll('option'));
    const current = select.value;
    const option = options.find(item => optionValue(item) === current) || options[0];
    value.textContent = option ? (option.textContent || '').trim() : '';
    wrapper.classList.toggle('is-placeholder', current === '');
    const trigger = wrapper.querySelector('[data-nv-select-trigger]');
    if (trigger) trigger.disabled = !!select.disabled;
  }

  const enhanced = [];

  function enhance(select) {
    if (!select || select.tagName !== 'SELECT') return;
    if (select.multiple || (select.size || 0) > 1) return;
    if (select.dataset.nvSelect === '1') return;
    // The organisation screen draws its own selects with the same look; two
    // enhancers must never claim the same control.
    if (select.closest && select.closest('[data-pp-select]')) return;
    if (select.dataset.nvNative === '1') return;
    select.dataset.nvSelect = '1';

    const wrapper = document.createElement('span');
    wrapper.className = 'nv-select';
    if (select.className) wrapper.className += ` ${select.className}`;
    if (select.parentNode) select.parentNode.insertBefore(wrapper, select);
    wrapper.append(select);

    const name = labelFor(select, wrapper);
    const trigger = document.createElement('button');
    trigger.type = 'button';
    trigger.className = 'nv-select__trigger';
    trigger.setAttribute('data-nv-select-trigger', '');
    trigger.setAttribute('aria-haspopup', 'listbox');
    trigger.setAttribute('aria-expanded', 'false');
    if (name) trigger.setAttribute('aria-label', name);
    const valueNode = document.createElement('span');
    valueNode.className = 'nv-select__value';
    valueNode.setAttribute('data-nv-select-value', '');
    const caretNode = document.createElement('span');
    caretNode.className = 'nv-select__caret';
    caretNode.setAttribute('aria-hidden', 'true');
    caretNode.innerHTML = CARET;
    trigger.append(valueNode, caretNode);
    wrapper.append(trigger);

    const options = () => Array.from(select.options || select.querySelectorAll('option'));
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
      syncSelect(select, wrapper);
      closePopup(true);
      fire(select, 'change');
    }

    function open() {
      if (select.disabled) return;
      menu = document.createElement('div');
      // The popup is drawn on the shared layer, outside the page it belongs to,
      // so a toolbar picker has to be named on the menu itself for the compact
      // scale to reach it.
      menu.className = 'nv-select__menu' + (select.closest && select.closest('.ws-toolbar') ? ' ws-nv-menu' : '');
      menu.setAttribute('role', 'listbox');
      if (name) menu.setAttribute('aria-label', name);
      const currentIndex = options().findIndex(option => optionValue(option) === select.value);
      options().forEach((option, index) => {
        const item = document.createElement('div');
        item.className = 'nv-select__option';
        item.setAttribute('role', 'option');
        item.setAttribute('aria-selected', index === currentIndex ? 'true' : 'false');
        item.tabIndex = -1;
        item.textContent = (option.textContent || '').trim();
        if (index === currentIndex) item.classList.add('is-selected');
        item.addEventListener('click', () => choose(index));
        item.addEventListener('pointerenter', () => { active = index; });
        menu.append(item);
      });
      openWith(menu, trigger);
      active = currentIndex < 0 ? 0 : currentIndex;
      focusItem(active);
    }

    trigger.addEventListener('click', event => {
      event.preventDefault();
      if (openPopup && openPopup.anchor === trigger) { closePopup(true); return; }
      open();
    });

    trigger.addEventListener('keydown', event => {
      if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        if (!openPopup) { open(); return; }
        focusItem(active + (event.key === 'ArrowDown' ? 1 : -1));
      } else if (event.key === 'Home' || event.key === 'End') {
        if (!openPopup) return;
        event.preventDefault();
        focusItem(event.key === 'Home' ? 0 : options().length - 1);
      }
    });

    // The native select still owns the value: a form reset, a script that sets
    // it, or the browser restoring it on back all have to show on the trigger.
    select.addEventListener('change', () => syncSelect(select, wrapper));
    syncSelect(select, wrapper);
    enhanced.push({ select, wrapper });
  }

  function refresh(root) {
    const scope = root && root.querySelectorAll ? root : document;
    Array.from(scope.querySelectorAll('select')).forEach(enhance);
    return enhanced.length;
  }

  refresh(scope);

  // A panel section can be swapped in place, so new selects arrive later.
  // Debounced, because a page that repaints often would otherwise walk its own
  // DOM on every mutation; and an open menu only closes if its trigger left.
  if (panel && typeof MutationObserver === 'function') {
    let queued = 0;
    const observer = new MutationObserver(() => {
      if (queued) return;
      queued = setTimeout(() => {
        queued = 0;
        if (openPopup) {
          const anchor = openPopup.anchor;
          const stillHere = !document.body || typeof document.body.contains !== 'function'
            || document.body.contains(anchor);
          if (!stillHere) closePopup(false);
        }
        refresh(document);
      }, 120);
    });
    observer.observe(document.body, { childList: true, subtree: true });
  }

  // Escape hatch for scripts that add a select and want it upgraded at once.
  window.nvSelectRefresh = refresh;

  // Last: the stylesheet only hides the native control once this class exists.
  if (enhanced.length) body.classList.add('nv-js');
})();
