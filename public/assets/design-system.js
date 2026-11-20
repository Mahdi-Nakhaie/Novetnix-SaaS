/* Behaviour for the design-system specimen page only. Product pages never load
   this file; it exists so the components can be exercised without a browser
   automation tool, and so a keyboard user can check focus order by hand. */
(() => {
  'use strict';
  const root = document.querySelector('[data-ds-page]');
  if (!root) return;

  // Theme preview: scoped to this page, never persisted, so a reviewer cannot
  // leave the whole panel in a state the product does not support yet.
  document.querySelectorAll('[data-ds-theme]').forEach(button => {
    button.addEventListener('click', () => {
      const value = button.dataset.themeValue;
      if (value === 'dark') document.documentElement.dataset.theme = 'dark';
      else delete document.documentElement.dataset.theme;
      document.querySelectorAll('[data-ds-theme]').forEach(other => {
        other.setAttribute('aria-pressed', String(other.dataset.themeValue === value));
      });
    });
  });

  const dialog = root.querySelector('[data-ds-modal]');
  if (dialog) {
    const open = root.querySelector('[data-ds-modal-open]');
    if (open) open.addEventListener('click', () => {
      if (typeof dialog.showModal === 'function') dialog.showModal();
      else dialog.setAttribute('open', '');
    });
    root.querySelectorAll('[data-ds-modal-close]').forEach(button => {
      button.addEventListener('click', () => {
        if (typeof dialog.close === 'function') dialog.close();
        else dialog.removeAttribute('open');
      });
    });
  }

  // The specimen is a catalogue, so it carries its own outline built from the
  // sections actually rendered rather than a hand-kept list that can drift.
  const nav = root.querySelector('[data-ds-outline]');
  if (nav) {
    for (const section of root.querySelectorAll('section[id]')) {
      const title = section.querySelector('.nv-card__title');
      if (!title) continue;
      const link = document.createElement('a');
      link.setAttribute('href', '#' + section.id);
      link.textContent = title.textContent;
      nav.append(link);
    }
  }
})();
