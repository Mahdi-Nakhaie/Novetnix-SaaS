(function () {
  "use strict";

  var root = document.querySelector(".ab");
  if (!root) return;

  var motion = window.matchMedia("(prefers-reduced-motion: reduce)");
  if (motion.matches || !("IntersectionObserver" in window)) return;

  // Reveal the section heads and the lists that carry the story. Content is
  // visible by default, so a missing observer or reduced motion simply shows
  // the finished page.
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
