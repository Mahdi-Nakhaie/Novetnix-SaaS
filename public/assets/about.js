(function () {
  "use strict";

  var root = document.querySelector(".ab");
  if (!root) return;

  var motion = window.matchMedia("(prefers-reduced-motion: reduce)");
  var fa = function (n) {
    return String(n).replace(/[0-9]/g, function (d) { return "۰۱۲۳۴۵۶۷۸۹"[+d]; });
  };

  // ---------------------------------------------------------------------
  // Metric counters. The server prints the real number, so the page is
  // correct without JavaScript; when motion is allowed we count up from 1
  // once the block scrolls into view.
  // ---------------------------------------------------------------------
  var counters = Array.prototype.slice.call(root.querySelectorAll("[data-count-to]"));
  if (counters.length && !motion.matches && "IntersectionObserver" in window) {
    var countObserver = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (!entry.isIntersecting) return;
        countObserver.unobserve(entry.target);
        countUp(entry.target);
      });
    }, { threshold: 0.4 });

    counters.forEach(function (el) { countObserver.observe(el); });
  }

  function countUp(el) {
    var target = parseInt(el.getAttribute("data-count-to"), 10);
    if (!isFinite(target) || target < 1) return;
    var duration = 1100;
    var start = null;

    function frame(now) {
      if (start === null) start = now;
      var progress = Math.min((now - start) / duration, 1);
      // Ease out so the last digits settle instead of snapping.
      var eased = 1 - Math.pow(1 - progress, 3);
      el.textContent = fa(Math.max(1, Math.round(eased * target)));
      if (progress < 1) window.requestAnimationFrame(frame);
      else el.textContent = fa(target);
    }

    el.textContent = fa(1);
    window.requestAnimationFrame(frame);
  }

  // ---------------------------------------------------------------------
  // Scroll reveal. Content is visible by default, so a missing observer or
  // reduced motion simply shows the finished page.
  // ---------------------------------------------------------------------
  if (motion.matches || !("IntersectionObserver" in window)) return;

  var targets = root.querySelectorAll(
    ".ab-hero__copy > *, .ab-head, .ab-belief, .ab-story__pull, .ab-story__body > p, .ab-gap li, .ab-principles li, .ab-flow__step, .ab-values li, .ab-vision__inner > *, .ab-metric, .ab-founder__portrait, .ab-founder__body"
  );
  if (!targets.length) return;

  root.classList.add("ab--motion");

  var observer = new IntersectionObserver(function (entries) {
    entries.forEach(function (entry) {
      if (!entry.isIntersecting) return;
      entry.target.classList.add("is-visible");
      observer.unobserve(entry.target);
    });
  }, { rootMargin: "0px 0px -8% 0px", threshold: 0.12 });

  targets.forEach(function (target, index) {
    target.setAttribute("data-ab-reveal", "");
    target.style.setProperty("--ab-delay", Math.min(index % 5, 4) * 60 + "ms");
    observer.observe(target);
  });
})();
