// Course page behaviour that a stylesheet cannot express:
//   1. the clip shows its own cover and builds the Aparat player on press;
//   2. the introduction expands and collapses with a real height transition;
//   3. the bottom bar appears only once the sidebar purchase panel is off
//      screen, so two price-and-buy blocks are never visible at the same time.
(function () {
  'use strict';

  // ---- Video ------------------------------------------------------------
  var covers = document.querySelectorAll('[data-aparat-video]');
  Array.prototype.forEach.call(covers, function (cover) {
    cover.addEventListener('click', function () {
      var source = cover.getAttribute('data-aparat-video');
      var box = cover.closest('.course-preview__frame');
      if (!source || !box) return;

      var frame = document.createElement('iframe');
      frame.src = source;
      frame.title = cover.getAttribute('aria-label') || 'ویدیوی معرفی دوره';
      frame.setAttribute('frameborder', '0');
      frame.setAttribute('allow', 'autoplay; fullscreen; picture-in-picture; encrypted-media');
      frame.setAttribute('allowfullscreen', '');
      frame.setAttribute('loading', 'eager');

      box.classList.remove('course-preview__frame--poster');
      box.replaceChildren(frame);
      frame.focus();
    }, { once: true });
  });

  // ---- Expandable introduction ------------------------------------------
  var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  function setExpanded(panel, toggle, open) {
    var startHeight = panel.getBoundingClientRect().height;

    if (open) panel.hidden = false;
    var endHeight = open ? panel.scrollHeight : 0;

    toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    toggle.textContent = open ? 'نمایش کمتر' : 'مشاهده بیشتر';

    if (reduceMotion) {
      panel.hidden = !open;
      return;
    }

    // Animate from the measured height to the target one, then hand the box
    // back to the layout so later reflows are not pinned to a stale value.
    panel.style.overflow = 'hidden';
    panel.style.height = startHeight + 'px';
    panel.getBoundingClientRect();

    panel.style.transition = 'height 260ms cubic-bezier(0.22, 0.61, 0.36, 1), opacity 180ms ease';
    panel.style.opacity = open ? '1' : '0';
    panel.style.height = endHeight + 'px';

    var done = function () {
      panel.style.transition = '';
      panel.style.height = '';
      panel.style.overflow = '';
      panel.style.opacity = '';
      if (!open) panel.hidden = true;
      panel.removeEventListener('transitionend', done);
    };
    panel.addEventListener('transitionend', done);

    // A tab switch or an interrupted click can drop the transition event, so
    // the end state is also applied after the longest expected duration.
    window.setTimeout(function () {
      if (panel.style.height === '') return;
      done();
    }, 340);
  }

  var toggles = document.querySelectorAll('.cp-reveal__toggle');
  Array.prototype.forEach.call(toggles, function (toggle) {
    var panel = document.getElementById(toggle.getAttribute('aria-controls') || '');
    if (!panel) return;
    panel.style.opacity = '0';
    toggle.addEventListener('click', function () {
      var open = toggle.getAttribute('aria-expanded') !== 'true';
      if (!open) panel.style.opacity = '1';
      setExpanded(panel, toggle, open);
    });
  });

  // ---- FAQ accordion ----------------------------------------------------
  // A <details> element snaps shut and cannot be animated, so the panel is a
  // plain div whose height is transitioned. Multiple answers may stay open;
  // closing one never moves the others.
  function animatePanel(panel, open) {
    if (reduceMotion) {
      panel.hidden = !open;
      return;
    }
    var start = panel.getBoundingClientRect().height;
    if (open) panel.hidden = false;
    var target = open ? panel.scrollHeight : 0;

    panel.style.overflow = 'hidden';
    panel.style.height = start + 'px';
    panel.getBoundingClientRect();
    panel.style.transition = 'height 240ms cubic-bezier(0.22, 0.61, 0.36, 1), opacity 160ms ease';
    panel.style.opacity = open ? '1' : '0';
    panel.style.height = target + 'px';

    var done = function () {
      panel.style.transition = '';
      panel.style.height = '';
      panel.style.overflow = '';
      panel.style.opacity = '';
      if (!open) panel.hidden = true;
      panel.removeEventListener('transitionend', done);
    };
    panel.addEventListener('transitionend', done);
    window.setTimeout(function () { if (panel.style.height !== '') done(); }, 320);
  }

  var triggers = document.querySelectorAll('.cp-faq__trigger');
  Array.prototype.forEach.call(triggers, function (trigger) {
    var panel = document.getElementById(trigger.getAttribute('aria-controls') || '');
    if (!panel) return;
    trigger.addEventListener('click', function () {
      var open = trigger.getAttribute('aria-expanded') !== 'true';
      trigger.setAttribute('aria-expanded', open ? 'true' : 'false');
      var item = trigger.closest('.cp-faq__item');
      if (item) item.classList.toggle('is-open', open);
      animatePanel(panel, open);
    });
  });

  // ---- Scroll reveal ----------------------------------------------------
  // Cards and sections rise a few pixels as they enter the viewport, once
  // each. Without IntersectionObserver, or with reduced motion, everything is
  // simply visible — the page never depends on the animation to show content.
  var revealTargets = document.querySelectorAll(
    '.cpv-lesson, .cpv-facts, .cp-outcomes li, .cp-faq__item, .cp-instructor__card, .crv-item'
  );
  if (!reduceMotion && 'IntersectionObserver' in window && revealTargets.length) {
    var revealObserver = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (!entry.isIntersecting) return;
        entry.target.classList.add('is-revealed');
        revealObserver.unobserve(entry.target);
      });
    }, { rootMargin: '0px 0px -8% 0px', threshold: 0.05 });
    Array.prototype.forEach.call(revealTargets, function (el, i) {
      el.classList.add('cp-reveal-item');
      el.style.transitionDelay = Math.min(i % 6, 5) * 40 + 'ms';
      revealObserver.observe(el);
    });
  }

  // ---- Sticky bottom bar ------------------------------------------------
  // The facts card is the panel that carries the price, so it is what the bar
  // watches: once the card has scrolled past the top edge, the bar takes over.
  var bar = document.querySelector('.cp-bar');
  var buy = document.querySelector('.cpv-facts');
  if (!bar || !buy || !('IntersectionObserver' in window)) return;

  var visible = false;
  var observer = new IntersectionObserver(function (entries) {
    var entry = entries[0];
    // Only after the sidebar has scrolled up out of view; never while the panel
    // is still on screen, so there are never two price blocks at once.
    var shouldShow = !entry.isIntersecting && entry.boundingClientRect.top < 0;
    if (shouldShow === visible) return;
    visible = shouldShow;
    if (shouldShow) {
      bar.hidden = false;
      if (reduceMotion) { bar.classList.add('is-visible'); return; }
      window.requestAnimationFrame(function () { bar.classList.add('is-visible'); });
    } else if (reduceMotion) {
      bar.classList.remove('is-visible');
      bar.hidden = true;
    } else {
      bar.classList.remove('is-visible');
      window.setTimeout(function () { if (!visible) bar.hidden = true; }, 220);
    }
  }, { threshold: 0 });

  observer.observe(buy);
})();
