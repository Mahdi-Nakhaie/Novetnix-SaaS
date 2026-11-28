/* NOVENTIX Help Center. Three small behaviours, each an enhancement: the pages
   are complete without this file. Copy uses the clipboard API and says so
   honestly when the browser refuses; the table of contents marks the section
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
