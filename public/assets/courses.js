// Courses page scripts: type-to-narrow over the rendered cards, and a scroll
// reveal that never hides content unless it is safe to do so.
(function () {
  "use strict";
  const root = document.querySelector(".courses-page");
  if (!root) return;

  // ---- reveal on scroll -------------------------------------------------
  // Cards are visible by default in CSS; motion is applied only here, after we
  // know IntersectionObserver exists and the visitor has not asked for less.
  const motion = window.matchMedia("(prefers-reduced-motion: reduce)");
  if (!motion.matches && "IntersectionObserver" in window) {
    const targets = root.querySelectorAll(".cc, .courses-faq__item");
    if (targets.length) {
      root.classList.add("lp--motion");
      const observer = new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
          if (!entry.isIntersecting) return;
          entry.target.classList.add("is-visible");
          observer.unobserve(entry.target);
        });
      }, { rootMargin: "0px 0px -8% 0px", threshold: 0.08 });
      targets.forEach(function (el) { observer.observe(el); });
    }
  }

  // ---- live search over the cards already on the page --------------------
  const input = document.querySelector("[data-course-search]");
  const grid = document.querySelector(".cc-grid");
  const count = document.querySelector(".courses-count");
  if (!input || !grid) return;

  const cards = Array.from(grid.querySelectorAll(".cc"));
  let empty = null;

  function apply() {
    const q = input.value.trim().toLowerCase();
    let shown = 0;
    cards.forEach(function (card) {
      const hit = q === "" || card.textContent.toLowerCase().includes(q);
      card.hidden = !hit;
      if (hit) shown++;
    });
    if (count) count.textContent = shown.toLocaleString("fa-IR") + " دوره";

    if (!empty) {
      empty = document.createElement("div");
      empty.className = "courses-empty courses-empty--live";
      empty.innerHTML = "<h3>دوره‌ای با این عبارت پیدا نشد</h3>" +
        "<p>عبارت دیگری را امتحان کن یا جست‌وجو را پاک کن.</p>" +
        "<button type=\"button\" class=\"lp__btn lp__btn--ghost lp__btn--sm\" data-course-reset>پاک‌کردن جست‌وجو</button>";
      grid.parentNode.insertBefore(empty, grid.nextSibling);
      empty.querySelector("[data-course-reset]").addEventListener("click", function () {
        input.value = "";
        apply();
        input.focus();
      });
    }
    empty.hidden = shown !== 0;
    grid.hidden = shown === 0;
  }

  input.addEventListener("input", apply);
  input.addEventListener("keydown", function (e) {
    if (e.key === "Escape" && input.value !== "") {
      e.preventDefault();
      input.value = "";
      apply();
    }
  });
})();
