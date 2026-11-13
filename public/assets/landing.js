(function () {
  "use strict";

  var root = document.querySelector(".lp");
  if (!root) return;

  var motion = window.matchMedia("(prefers-reduced-motion: reduce)");

  // ---------------------------------------------------------------------
  // Copy-to-clipboard for the hero code block. Falls back silently when the
  // Clipboard API is unavailable (insecure origin or older browser).
  // ---------------------------------------------------------------------
  function copyCode(button) {
    var block = button.closest(".lp-code");
    var code = block && block.querySelector("code");
    if (!code) return;
    var text = code.textContent || "";
    var done = function () {
      var original = button.textContent;
      button.textContent = "کپی شد";
      window.setTimeout(function () { button.textContent = original; }, 1600);
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(done, function () {});
      return;
    }
    var area = document.createElement("textarea");
    area.value = text;
    area.setAttribute("readonly", "");
    area.style.position = "fixed";
    area.style.opacity = "0";
    document.body.appendChild(area);
    area.select();
    try { document.execCommand("copy"); done(); } catch (error) {}
    document.body.removeChild(area);
  }

  root.querySelectorAll("[data-copy-code]").forEach(function (button) {
    button.addEventListener("click", function () { copyCode(button); });
  });

  // ---------------------------------------------------------------------
  // Hero: type the code out over time, once, when the block is on screen.
  // The full code is in the DOM from the start, so no-JS and reduced-motion
  // users simply see finished code. Lines keep their highlighted markup:
  // each line is clipped to the characters typed so far, the caret rides
  // along at the edge, so syntax colors never flicker back to plain text.
  // ---------------------------------------------------------------------
  function typeCode() {
    var body = root.querySelector("[data-type-code]");
    if (!body || motion.matches) return;

    var lines = body.querySelectorAll(".lp-code__line");
    if (!lines.length) return;

    var lengths = [];
    lines.forEach(function (line) {
      lengths.push((line.textContent || "").length);
      line.style.clipPath = "inset(-6px 100% -6px -6px)";
      // Keep the layout width, so the block never resizes while typing.
      line.style.setProperty("--lp-ch", "0");
    });
    body.classList.add("is-typing");

    var caret = document.createElement("span");
    caret.className = "lp-code__caret";
    caret.setAttribute("aria-hidden", "true");
    lines[0].appendChild(caret);

    var lineIndex = 0;
    var charIndex = 0;
    var speed = 14; // ms per character
    var current = lines[0];

    function paint() {
      // 1ch in a monospace body is one character; inset() clips from the left.
      current.style.clipPath = "inset(-6px " + (100 - charIndex / Math.max(lengths[lineIndex], 1) * 100) + "% -6px -6px)";
    }

    function step() {
      if (lineIndex >= lines.length) {
        caret.remove();
        body.classList.remove("is-typing");
        return;
      }
      var target = lengths[lineIndex];
      if (target === 0) {
        // Empty line: drop the clip and move on quickly.
        current.style.clipPath = "none";
        lineIndex += 1;
        if (lines[lineIndex]) { current = lines[lineIndex]; current.appendChild(caret); }
        window.setTimeout(step, 120);
        return;
      }
      charIndex += 1;
      paint();
      if (charIndex >= target) {
        current.style.clipPath = "none";
        lineIndex += 1;
        charIndex = 0;
        if (lines[lineIndex]) {
          current = lines[lineIndex];
          current.appendChild(caret);
        }
        window.setTimeout(step, 140);
        return;
      }
      window.setTimeout(step, speed);
    }

    window.setTimeout(function () { charIndex = 0; step(); }, 380);
  }

  var codeBlock = root.querySelector(".lp-code");
  if (codeBlock && "IntersectionObserver" in window) {
    var codeObserver = new IntersectionObserver(function (entries) {
      if (!entries[0].isIntersecting) return;
      codeObserver.disconnect();
      typeCode();
    }, { threshold: 0.35 });
    codeObserver.observe(codeBlock);
  }

  // ---------------------------------------------------------------------
  // Brand rails (features, testimonials): arrows page by one card, and the
  // track drifts on its own. Drift pauses on hover, focus, off-screen and
  // prefers-reduced-motion; the toggle button stops it for good.
  // ---------------------------------------------------------------------
  var railDrift = (function () {
    var rate = 34; // px per second
    var active = [];
    var last = 0;

    function tick(now) {
      var dt = last ? Math.min((now - last) / 1000, 0.05) : 0;
      last = now;
      active.forEach(function (rail) {
        if (!rail.running()) return;
        var viewport = rail.viewport;
        var max = viewport.scrollWidth - viewport.clientWidth;
        if (max < 4) return;
        // RTL scrollLeft runs negative; step one pixel per frame so we can
        // wrap at the ends instead of bouncing.
        var dir = viewport.dir === "rtl" || getComputedStyle(viewport).direction === "rtl" ? -1 : 1;
        var next = viewport.scrollLeft + dir * rate * dt;
        var atEnd = dir < 0 ? Math.abs(next) >= max - 1 : next >= max - 1;
        if (atEnd) next = dir < 0 ? -1 : 1;
        viewport.scrollLeft = next;
      });
      window.requestAnimationFrame(tick);
    }

    return {
      add: function (rail) {
        rail.hovering = false;
        rail.focused = false;
        rail.visible = false;
        rail.paused = false;
        rail.running = function () {
          return rail.visible && !rail.hovering && !rail.focused && !rail.paused;
        };
        active.push(rail);
      },
      start: function () {
        if (motion.matches || !active.length) return;
        window.requestAnimationFrame(tick);
      }
    };
  })();

  root.querySelectorAll("[data-rail]").forEach(function (rail) {
    var viewport = rail.querySelector(".lp-rail__viewport");
    if (!viewport) return;

    var step = function () {
      var card = viewport.querySelector(".lp-disc");
      return card ? card.getBoundingClientRect().width + 20 : viewport.clientWidth * 0.8;
    };
    var prev = rail.querySelector("[data-rail-prev]");
    var next = rail.querySelector("[data-rail-next]");
    var toggle = rail.querySelector("[data-rail-toggle]");

    // In RTL, scrollLeft is negative, so the visual directions are mirrored.
    if (prev) prev.addEventListener("click", function () { viewport.scrollBy({ left: step(), behavior: "smooth" }); });
    if (next) next.addEventListener("click", function () { viewport.scrollBy({ left: -step(), behavior: "smooth" }); });

    var sync = function () {
      var max = viewport.scrollWidth - viewport.clientWidth;
      var pos = Math.abs(viewport.scrollLeft);
      if (prev) prev.disabled = pos < 4;
      if (next) next.disabled = pos > max - 4;
    };
    viewport.addEventListener("scroll", sync, { passive: true });
    window.addEventListener("resize", sync, { passive: true });
    sync();

    // Keyboard paging, so the rail is usable without a mouse or touch.
    viewport.addEventListener("keydown", function (event) {
      if (event.key === "ArrowRight" || event.key === "ArrowDown") {
        event.preventDefault();
        viewport.scrollBy({ left: -step(), behavior: "smooth" });
      } else if (event.key === "ArrowLeft" || event.key === "ArrowUp") {
        event.preventDefault();
        viewport.scrollBy({ left: step(), behavior: "smooth" });
      }
    });

    if (motion.matches) {
      if (toggle) toggle.hidden = true;
      return;
    }

    var entry = { viewport: viewport, running: null, hovering: false, focused: false, visible: false, paused: false };
    railDrift.add(entry);

    viewport.addEventListener("pointerenter", function () { entry.hovering = true; });
    viewport.addEventListener("pointerleave", function () { entry.hovering = false; });
    viewport.addEventListener("focusin", function () { entry.focused = true; });
    viewport.addEventListener("focusout", function (event) {
      if (!viewport.contains(event.relatedTarget)) entry.focused = false;
    });
    // A manual swipe means the reader is steering; let them.
    viewport.addEventListener("pointerdown", function () { entry.hovering = true; });
    viewport.addEventListener("pointerup", function (event) {
      if (!viewport.contains(event.relatedTarget)) entry.hovering = false;
    });

    if (toggle) {
      toggle.addEventListener("click", function () {
        entry.paused = !entry.paused;
        toggle.setAttribute("aria-pressed", entry.paused ? "true" : "false");
        toggle.setAttribute("aria-label", entry.paused ? "شروع جابه‌جایی خودکار" : "توقف جابه‌جایی خودکار");
        toggle.querySelector("[aria-hidden]").textContent = entry.paused ? "▶" : "❙❙";
      });
    }

    if ("IntersectionObserver" in window) {
      var visibility = new IntersectionObserver(function (entries) {
        entry.visible = entries[0].isIntersecting;
      }, { threshold: 0.2 });
      visibility.observe(viewport);
    } else {
      entry.visible = true;
    }
  });

  railDrift.start();

  // ---------------------------------------------------------------------
  // Testimonials: a single large card at a time. Both arrows step through
  // the list, the status line and dots follow, and arrow keys work while
  // focus is inside the slider.
  // ---------------------------------------------------------------------
  root.querySelectorAll("[data-quotes]").forEach(function (slider) {
    var slides = Array.prototype.slice.call(slider.querySelectorAll("[data-quote]"));
    if (slides.length < 2) return;

    var prev = slider.querySelector("[data-quote-prev]");
    var next = slider.querySelector("[data-quote-next]");
    var status = slider.querySelector(".lp-quotes__status");
    var dots = Array.prototype.slice.call(slider.querySelectorAll("[data-quote-dots] span"));
    var index = 0;

    function show(target) {
      index = (target + slides.length) % slides.length;
      slides.forEach(function (slide, i) { slide.hidden = i !== index; });
      dots.forEach(function (dot, i) { dot.classList.toggle("is-active", i === index); });
      // Keep the numbers in Persian digits, like the rest of the page; this
      // script only has to map 0-9, the labels never reach 10 here.
      var fa = function (n) { return String(n).replace(/[0-9]/g, function (d) { return "۰۱۲۳۴۵۶۷۸۹"[+d]; }); };
      if (status) status.textContent = fa(index + 1) + " / " + fa(slides.length);
    }

    // In RTL the arrow on the right is "previous"; keep the glyphs matching
    // the direction the reader expects.
    if (prev) prev.addEventListener("click", function () { show(index - 1); });
    if (next) next.addEventListener("click", function () { show(index + 1); });

    slider.addEventListener("keydown", function (event) {
      if (event.key === "ArrowLeft") { event.preventDefault(); show(index + 1); }
      if (event.key === "ArrowRight") { event.preventDefault(); show(index - 1); }
    });

    show(0);
  });

  // ---------------------------------------------------------------------
  // Scroll reveal. Content is visible by default (no JS = fully readable);
  // we only hide-then-reveal when the feature is actually supported.
  // ---------------------------------------------------------------------
  if (motion.matches || !("IntersectionObserver" in window)) return;

  var targets = root.querySelectorAll(
    ".lp-disc, .lp-step, .lp-plan, .lp-faq__item, .lp-diff__row, .lp-trust__item, .lp__head"
  );
  if (!targets.length) return;

  root.classList.add("lp--motion");

  var observer = new IntersectionObserver(function (entries) {
    entries.forEach(function (entry) {
      if (!entry.isIntersecting) return;
      entry.target.classList.add("is-visible");
      observer.unobserve(entry.target);
    });
  }, { rootMargin: "0px 0px -8% 0px", threshold: 0.12 });

  targets.forEach(function (target, index) {
    target.style.setProperty("--lp-delay", Math.min(index % 6, 5) * 60 + "ms");
    observer.observe(target);
  });
})();
