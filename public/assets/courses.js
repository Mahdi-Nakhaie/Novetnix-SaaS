// Courses page: a light client-side pass over the already-rendered cards.
// The server rendered the full list for the current URL, so this only narrows
// what is on screen while the user types; submitting still goes to the server,
// which keeps the page working with JavaScript disabled.
(function () {
  const input = document.querySelector('[data-course-search]');
  const grid = document.querySelector('.cc-grid');
  const count = document.querySelector('.courses-count');
  if (!input || !grid) return;

  let empty = document.querySelector('.courses-empty--live');
  const cards = Array.from(grid.querySelectorAll('.cc'));

  function apply() {
    const q = input.value.trim().toLowerCase();
    let shown = 0;
    cards.forEach(card => {
      const text = card.textContent.toLowerCase();
      const hit = q === '' || text.includes(q);
      card.hidden = !hit;
      if (hit) shown++;
    });
    if (count) {
      count.textContent = shown.toLocaleString('fa-IR') + ' دوره';
    }
    if (!empty) {
      empty = document.createElement('div');
      empty.className = 'courses-empty courses-empty--live';
      empty.innerHTML = '<h3>دوره‌ای با این عبارت پیدا نشد</h3>' +
        '<p>عبارت دیگری را امتحان کن یا جست‌وجو را پاک کن.</p>' +
        '<button type="button" class="btn btn-outline" data-course-reset>پاک‌کردن جست‌وجو</button>';
      grid.after(empty);
      empty.querySelector('[data-course-reset]').addEventListener('click', () => {
        input.value = '';
        apply();
        input.focus();
      });
    }
    empty.hidden = shown !== 0;
    grid.hidden = shown === 0;
  }

  input.addEventListener('input', apply);
  // Escape clears the box, matching the browser's own search-field habit.
  input.addEventListener('keydown', e => {
    if (e.key === 'Escape' && input.value !== '') {
      e.preventDefault();
      input.value = '';
      apply();
    }
  });
})();
