/* NOVENTIX — gamification overview motion.
   Progressive enhancement only: every figure, bar and card is already in the
   server-rendered markup. This script adds the staggered reveal and the soft
   pointer tilt on the dark hero. Bars are still painted by panel.js through
   the existing [data-gm-bar] hook. With reduced motion, or without this
   script, the page is complete and static. */
(function () {
  "use strict";

  var page = document.querySelector("[data-gmv-page]");
  if (!page) return;

  var reduced = window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)");
  var hoverable = window.matchMedia && window.matchMedia("(hover: hover)");

  var revealNodes = page.querySelectorAll("[data-gmv-reveal]");
  for (var index = 0; index < revealNodes.length; index += 1) {
    revealNodes[index].style.setProperty("--gmv-i", String(Math.min(index, 8)));
  }

  if (reduced && reduced.matches) return;

  page.classList.add("gmv-motion");

  function showAll() {
    for (var i = 0; i < revealNodes.length; i += 1) revealNodes[i].classList.add("is-inview");
  }

  if ("IntersectionObserver" in window) {
    var observer = new IntersectionObserver(function (entries) {
      for (var i = 0; i < entries.length; i += 1) {
        if (!entries[i].isIntersecting) continue;
        entries[i].target.classList.add("is-inview");
        observer.unobserve(entries[i].target);
      }
    }, { threshold: 0.08, rootMargin: "0px 0px -6% 0px" });
    for (var j = 0; j < revealNodes.length; j += 1) observer.observe(revealNodes[j]);
  } else {
    showAll();
  }

  var hero = page.querySelector("[data-gmv-hero]");
  if (!hero || !hoverable || !hoverable.matches || !window.requestAnimationFrame) return;

  var frame = null;
  var target = { x: 0, y: 0 };
  var current = { x: 0, y: 0 };

  function paint() {
    frame = null;
    current.x += (target.x - current.x) * 0.12;
    current.y += (target.y - current.y) * 0.12;
    hero.style.setProperty("--gmv-ty", (current.x * 1.6).toFixed(2) + "deg");
    hero.style.setProperty("--gmv-tx", (-current.y * 1.2).toFixed(2) + "deg");
    if (Math.abs(target.x - current.x) > 0.002 || Math.abs(target.y - current.y) > 0.002) schedule();
  }

  function schedule() {
    if (frame === null) frame = window.requestAnimationFrame(paint);
  }

  hero.addEventListener("pointermove", function (event) {
    if (event.pointerType === "touch") return;
    var rect = hero.getBoundingClientRect();
    if (!rect.width || !rect.height) return;
    target.x = (event.clientX - rect.left) / rect.width - 0.5;
    target.y = (event.clientY - rect.top) / rect.height - 0.5;
    schedule();
  }, { passive: true });

  hero.addEventListener("pointerleave", function () {
    target.x = 0;
    target.y = 0;
    schedule();
  });
})();
