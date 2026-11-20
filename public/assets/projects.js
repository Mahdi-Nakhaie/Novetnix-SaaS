// Projects catalogue: client-side filtering over the cards the server already
// rendered, plus the small motion that makes the page feel finished. Without
// this file the page is still complete — every card is in the markup.
(() => {
  const page = document.querySelector('.projects-page');
  if (!page) return;

  const root = page.querySelector('[data-projects]');
  const grid = page.querySelector('#projects-grid');
  if (!root || !grid) return;

  const cards = Array.from(grid.querySelectorAll('.project-card'));
  const chips = Array.from(root.querySelectorAll('[data-filter]'));
  const input = root.querySelector('#projects-search');
  const status = root.querySelector('[data-projects-status]');
  const empty = root.querySelector('[data-projects-empty]');
  const reset = root.querySelector('[data-projects-reset]');

  const state = {topic: '', level: '', query: ''};

  // Persian digits, the same mapping the server uses, so a number never flips
  // script between the first paint and the first interaction.
  const fa = value => String(value).replace(/\d/g, d => '۰۱۲۳۴۵۶۷۸۹'[d]);

  const total = cards.length;
  const normalise = text => text.replace(/[يى]/g, 'ی').replace(/ك/g, 'ک').toLowerCase().trim();

  function matches(card) {
    if (state.topic && card.dataset.topic !== state.topic) return false;
    if (state.level && card.dataset.level !== state.level) return false;
    if (state.query && !normalise(card.dataset.search || '').includes(normalise(state.query))) return false;
    return true;
  }

  function apply() {
    let shown = 0;
    for (const card of cards) {
      const visible = matches(card);
      card.hidden = !visible;
      if (visible) shown++;
    }
    if (empty) empty.hidden = shown !== 0;
    if (status) {
      status.textContent = shown === total
        ? fa(total) + ' پروژه در کاتالوگ.'
        : fa(shown) + ' پروژه از ' + fa(total) + ' با این فیلتر نمایش داده می‌شود.';
    }
    for (const chip of chips) {
      const active = (state[chip.dataset.filter] || '') === chip.dataset.value;
      chip.classList.toggle('is-active', active);
      chip.setAttribute('aria-pressed', active ? 'true' : 'false');
    }
  }

  for (const chip of chips) {
    // Without this script the chip is a submit button that filters on the
    // server; with it, the same click filters in place.
    chip.addEventListener('click', event => {
      event.preventDefault();
      state[chip.dataset.filter] = chip.dataset.value;
      apply();
    });
  }

  if (input) {
    // Typing filters immediately; the submit button still works for anyone who
    // prefers it and keeps the query in the URL.
    input.addEventListener('input', () => { state.query = input.value; apply(); });
    const form = input.closest('form');
    if (form) form.addEventListener('submit', event => {
      event.preventDefault();
      state.query = input.value;
      apply();
      grid.scrollIntoView({behavior: 'smooth', block: 'start'});
    });
    const initial = new URLSearchParams(location.search).get('q');
    if (initial) { input.value = initial; state.query = initial; }
  }

  if (reset) reset.addEventListener('click', event => {
    event.preventDefault();
    state.topic = state.level = state.query = '';
    if (input) input.value = '';
    apply();
    if (input) input.focus();
  });

  apply();

  // Counters run once from zero to the real server value.
  const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  for (const value of page.querySelectorAll('[data-count]')) {
    const target = Number(value.dataset.count);
    if (!Number.isFinite(target) || reduced || target === 0) continue;
    const duration = 700;
    const start = performance.now();
    // performance.now() is read inside the callback rather than taken from the
    // frame timestamp, which some environments do not pass.
    const step = () => {
      const progress = Math.min(1, (performance.now() - start) / duration);
      const eased = 1 - Math.pow(1 - progress, 3);
      value.textContent = fa(Math.round(target * eased));
      if (progress < 1) requestAnimationFrame(step);
    };
    value.textContent = fa(0);
    requestAnimationFrame(step);
  }

  // Staggered entrance: --i is the card's place in the grid, capped so a long
  // catalogue never delays the last row noticeably.
  cards.forEach((card, index) => card.style.setProperty('--i', String(Math.min(index, 12))));
  requestAnimationFrame(() => {
    page.classList.add('is-ready');
    page.classList.add('is-entered');
  });
})();
