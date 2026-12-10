/* NOVENTIX Help Center. Every behaviour here is an enhancement: the pages are
   complete and usable without this file. Copy uses the clipboard API and says
   so honestly when the browser refuses; the table of contents marks the section
   being read; guide links keep the page's scroll position on return. */
(() => {
  const root = document.querySelector('[data-hlp-root]');
  if (!root) return;
  const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  // --- Copy a code block ---------------------------------------------------
  const flash = (button, text, ok) => {
    const original = button.dataset.label || button.textContent;
    button.dataset.label = original;
    button.textContent = text;
    button.classList.toggle('is-done', ok);
    clearTimeout(button._hlpTimer);
    button._hlpTimer = setTimeout(() => {
      button.textContent = original;
      button.classList.remove('is-done');
    }, 2000);
  };
  root.querySelectorAll('[data-hlp-copy]').forEach(button => {
    button.addEventListener('click', async () => {
      const block = button.closest('.hlp-code');
      const code = block && block.querySelector('pre code');
      if (!code) return;
      const text = code.textContent;
      try {
        if (!navigator.clipboard || !window.isSecureContext) throw new Error('unavailable');
        await navigator.clipboard.writeText(text);
        flash(button, 'کپی شد', true);
      } catch (error) {
        // Selection is the fallback the reader can still act on; the button
        // reports the real outcome instead of pretending it copied.
        const range = document.createRange();
        range.selectNodeContents(code);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        flash(button, 'دستی انتخاب شد', false);
      }
    });
  });

  // --- The category rail ---------------------------------------------------
  // The strip scrolls by touch on a phone; on a desktop the arrows step it and
  // hide themselves the moment every category fits. Both are optional: without
  // this code the strip is still a plain, scrollable row of links.
  const rail = root.querySelector('[data-hlp-rail]');
  const track = root.querySelector('[data-hlp-rail-track]');
  if (rail && track) {
    const prev = rail.querySelector('[data-hlp-rail-prev]');
    const next = rail.querySelector('[data-hlp-rail-next]');
    const step = () => Math.max(180, Math.round(track.clientWidth * 0.7));
    const update = () => {
      // A one-pixel tolerance absorbs sub-pixel rounding in right-to-left
      // layouts, where scrollLeft runs negative in some engines.
      const max = track.scrollWidth - track.clientWidth;
      const overflow = max > 1;
      if (prev) {
        prev.hidden = !overflow;
        prev.disabled = !overflow || Math.abs(track.scrollLeft) < 1;
      }
      if (next) {
        next.hidden = !overflow;
        next.disabled = !overflow || Math.abs(track.scrollLeft) + track.clientWidth >= track.scrollWidth - 1;
      }
    };
    const scrollBy = direction => {
      track.scrollBy({ left: direction * step(), behavior: reduce ? 'auto' : 'smooth' });
    };
    if (prev) prev.addEventListener('click', () => scrollBy(1));
    if (next) next.addEventListener('click', () => scrollBy(-1));
    track.addEventListener('scroll', update, { passive: true });
    window.addEventListener('resize', update, { passive: true });
    // A category that is off the strip is still reachable: bringing it into
    // view when it is focused keeps keyboard use honest.
    track.addEventListener('focusin', event => {
      const link = event.target.closest('a');
      if (link) link.scrollIntoView({ inline: 'nearest', block: 'nearest', behavior: reduce ? 'auto' : 'smooth' });
    });
    update();

    // Clicking a category scrolls the page to its chapter and marks it current.
    track.addEventListener('click', event => {
      const link = event.target.closest('a[href^="#"]');
      if (!link) return;
      const target = document.getElementById(decodeURIComponent(link.getAttribute('href').slice(1)));
      if (!target) return;
      event.preventDefault();
      target.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'start' });
      history.replaceState(null, '', link.getAttribute('href'));
      track.querySelectorAll('.hlp-cat').forEach(item => item.classList.remove('is-active'));
      link.classList.add('is-active');
    });
  }

  // --- Reveal sections as they arrive --------------------------------------
  // Purely decorative: a section that never intersects (or a browser without
  // IntersectionObserver) simply stays visible, because the class is only ever
  // added, never required for display.
  const sections = [...root.querySelectorAll('.hlp-section')];
  if (sections.length && 'IntersectionObserver' in window && !reduce) {
    const reveal = new IntersectionObserver(entries => {
      entries.forEach(entry => {
        if (!entry.isIntersecting) return;
        entry.target.classList.add('is-in');
        reveal.unobserve(entry.target);
      });
    }, { rootMargin: '0px 0px -12% 0px', threshold: 0.06 });
    sections.forEach((section, index) => {
      section.classList.add('hlp-reveal');
      // A short stagger per section reads as the page settling, not as a
      // slideshow; anything longer delays the reader for no gain.
      section.style.transitionDelay = Math.min(index * 40, 160) + 'ms';
      reveal.observe(section);
    });
    // Print and find-in-page must not meet a hidden section.
    window.addEventListener('beforeprint', () => sections.forEach(section => section.classList.add('is-in')));
  }

  // --- Active section in the table of contents ----------------------------
  const toc = root.querySelector('[data-hlp-toc]');
  const prose = root.querySelector('[data-hlp-prose]');
  if (toc && prose && 'IntersectionObserver' in window) {
    const links = new Map();
    toc.querySelectorAll('a[href^="#"]').forEach(link => {
      const id = decodeURIComponent(link.getAttribute('href').slice(1));
      if (id) links.set(id, link.closest('li'));
    });
    const headings = [...prose.querySelectorAll('h2[id], h3[id]')].filter(heading => links.has(heading.id));
    let current = null;
    const mark = id => {
      if (current === id) return;
      current = id;
      links.forEach((item, key) => item.classList.toggle('is-active', key === id));
    };
    if (headings.length) {
      const observer = new IntersectionObserver(entries => {
        const visible = entries.filter(entry => entry.isIntersecting).sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top);
        if (visible.length) mark(visible[0].target.id);
      }, { rootMargin: '-72px 0px -65% 0px', threshold: 0 });
      headings.forEach(heading => observer.observe(heading));
      mark(headings[0].id);
    }
    // In-page links are handled here so the sticky panel header does not cover
    // the heading they jump to, and so the URL still records the section.
    toc.addEventListener('click', event => {
      const link = event.target.closest('a[href^="#"]');
      if (!link) return;
      const target = document.getElementById(decodeURIComponent(link.getAttribute('href').slice(1)));
      if (!target) return;
      event.preventDefault();
      target.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'start' });
      history.replaceState(null, '', link.getAttribute('href'));
      mark(target.id);
    });
  }
})();
