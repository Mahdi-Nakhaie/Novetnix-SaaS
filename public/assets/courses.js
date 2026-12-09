// Courses page behaviour. Every piece here is an enhancement: with scripting
// off the page still searches, filters, paginates and expands its FAQ through
// the server and native links.
(function () {
  "use strict";
  const root = document.querySelector(".courses-page");
  if (!root) return;

  const reduceMotion = window.matchMedia("(prefers-reduced-motion: reduce)");

  // ---- reveal on scroll -------------------------------------------------
  // Cards are visible by default in CSS; motion is added only here, after we
  // know IntersectionObserver exists and the visitor has not asked for less.
  if (!reduceMotion.matches && "IntersectionObserver" in window) {
    // The stylesheet hides every block this page reveals, not only the cards:
    // the section heads and the FAQ items share the same rule. Observing just
    // `.lp-rise` left the FAQ at opacity 0 forever.
    const targets = Array.from(root.querySelectorAll(
      ".lp-rise, .lp-faq__item, .lp-step, .lp-plan, .lp-diff__row"
    ));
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

  // ---- learning path: highlight follows the pointer ----------------------
  // The rail runs down the middle and is drawn once; as the pointer travels
  // down the section, each segment between two circles fills toward the next
  // stage. The rail sits beside the copy, never under it, so no text is
  // covered and nothing in the layout moves. Touch screens keep the full rail
  // from CSS.
  const pathway = root.querySelector("[data-pathway]");
  if (pathway) {
    const steps = Array.from(pathway.querySelectorAll(".pathway__step"));
    if (steps.length > 1) {
      const paint = function (clientY) {
        steps.forEach(function (step, index) {
          const next = steps[index + 1];
          if (!next) return;
          const node = step.querySelector(".pathway__node");
          const radius = node ? node.offsetHeight / 2 : 0;
          const start = step.getBoundingClientRect().top + radius;
          const end = next.getBoundingClientRect().top;
          const fill = end > start ? Math.min(1, Math.max(0, (clientY - start) / (end - start))) : 0;
          step.style.setProperty("--pw-fill", String(fill));
        });
      };
      pathway.addEventListener("pointermove", function (event) {
        if (reduceMotion.matches) return;
        paint(event.clientY);
      });
      pathway.addEventListener("pointerleave", function () {
        steps.forEach(function (step) { step.style.removeProperty("--pw-fill"); });
      });
    }
  }

  // ---- exclusive FAQ ----------------------------------------------------
  // One shared value holds whichever question is open. Opening a question
  // closes the previous one; opening the open question closes it.
  const faq = root.querySelector("[data-faq]");
  if (faq) {
    const items = Array.from(faq.querySelectorAll("[data-faq-item]"));
    let openItem = items.find(function (el) { return el.open; }) || null;
    items.forEach(function (item) {
      const summary = item.querySelector("summary");
      if (!summary) return;
      summary.setAttribute("aria-expanded", item.open ? "true" : "false");
      // The shared value is the single source of truth: a toggle that opens an
      // item first closes whatever was open before.
      item.addEventListener("toggle", function () {
        if (item.open) {
          if (openItem && openItem !== item) openItem.open = false;
          openItem = item;
        } else if (openItem === item) {
          openItem = null;
        }
        items.forEach(function (el) {
          const head = el.querySelector("summary");
          if (head) head.setAttribute("aria-expanded", el.open ? "true" : "false");
        });
      });
    });
  }

  // ---- search: suggestions and in-place results -------------------------
  const form = root.querySelector("form.cf");
  const input = root.querySelector("[data-course-search]");
  const suggest = root.querySelector("[data-course-suggest]");
  const clear = root.querySelector("[data-course-clear]");

  const DEBOUNCE = 180;
  const MIN_QUERY = 2;
  let timer = 0;
  let controller = null;
  let lastQuery = null;
  let activeIndex = -1;
  let items = [];

  function toggleClear() {
    if (!clear || !input) return;
    clear.hidden = input.value.trim() === "";
  }

  function closeSuggest() {
    if (!suggest || !input) return;
    suggest.hidden = true;
    suggest.innerHTML = "";
    input.setAttribute("aria-expanded", "false");
    input.removeAttribute("aria-activedescendant");
    activeIndex = -1;
    items = [];
  }

  function highlight(text, needle) {
    if (!needle) return document.createTextNode(text);
    const lower = text.toLowerCase();
    const at = lower.indexOf(needle.toLowerCase());
    if (at < 0) return document.createTextNode(text);
    const frag = document.createDocumentFragment();
    frag.appendChild(document.createTextNode(text.slice(0, at)));
    const mark = document.createElement("mark");
    mark.textContent = text.slice(at, at + needle.length);
    frag.appendChild(mark);
    frag.appendChild(document.createTextNode(text.slice(at + needle.length)));
    return frag;
  }

  function renderSuggest(list, query, state) {
    if (!suggest || !input) return;
    suggest.innerHTML = "";

    if (state) {
      const line = document.createElement("div");
      line.className = "cf__suggest-state";
      line.textContent = state;
      suggest.appendChild(line);
      suggest.hidden = false;
      input.setAttribute("aria-expanded", "true");
      return;
    }

    items = list;
    if (!list.length) {
      const line = document.createElement("div");
      line.className = "cf__suggest-state";
      line.textContent = "دوره‌ای با این عبارت پیدا نشد.";
      suggest.appendChild(line);
      suggest.hidden = false;
      input.setAttribute("aria-expanded", "true");
      return;
    }

    list.forEach(function (entry, index) {
      const row = document.createElement("a");
      row.className = "cf__suggest-item";
      row.id = "course-suggest-" + index;
      row.href = entry.url;
      row.setAttribute("role", "option");
      row.setAttribute("aria-selected", "false");
      row.dataset.index = String(index);
      const title = document.createElement("span");
      title.className = "cf__suggest-title";
      title.appendChild(highlight(entry.title, query));
      const meta = document.createElement("span");
      meta.className = "cf__suggest-meta";
      meta.textContent = entry.meta;
      row.appendChild(title);
      row.appendChild(meta);
      suggest.appendChild(row);
    });
    suggest.hidden = false;
    input.setAttribute("aria-expanded", "true");
  }

  function move(delta) {
    if (!items.length || !suggest || !input) return;
    activeIndex = (activeIndex + delta + items.length) % items.length;
    Array.prototype.forEach.call(suggest.children, function (row, index) {
      const selected = index === activeIndex;
      row.setAttribute("aria-selected", selected ? "true" : "false");
      if (selected) {
        input.setAttribute("aria-activedescendant", row.id);
        row.scrollIntoView({ block: "nearest" });
      }
    });
  }

  function fetchSuggest(query) {
    if (!suggest) return;
    if (query === lastQuery) return;
    lastQuery = query;
    if (controller) controller.abort();
    controller = new AbortController();
    const url = "/api/courses/suggest?q=" + encodeURIComponent(query);
    fetch(url, { signal: controller.signal, headers: { Accept: "application/json" } })
      .then(function (response) {
        if (!response.ok) throw new Error("bad status");
        return response.json();
      })
      .then(function (data) {
        if (query !== lastQuery) return;
        renderSuggest((data && data.suggestions) || [], query, null);
      })
      .catch(function (error) {
        if (error && error.name === "AbortError") return;
        if (query !== lastQuery) return;
        renderSuggest([], query, "پیشنهادها موقتاً در دسترس نیست؛ با Enter جست‌وجو کن.");
      });
  }

  if (input && suggest) {
    input.addEventListener("input", function () {
      toggleClear();
      const query = input.value.trim();
      window.clearTimeout(timer);
      if (query.length < MIN_QUERY) {
        lastQuery = null;
        closeSuggest();
        return;
      }
      timer = window.setTimeout(function () { fetchSuggest(query); }, DEBOUNCE);
    });

    input.addEventListener("keydown", function (event) {
      const open = !suggest.hidden;
      if (event.key === "ArrowDown") {
        if (!open) return;
        event.preventDefault();
        move(1);
        return;
      }
      if (event.key === "ArrowUp") {
        if (!open) return;
        event.preventDefault();
        move(-1);
        return;
      }
      if (event.key === "Enter") {
        // Enter on an active suggestion follows it; otherwise the form submits
        // to the server exactly as it does without script.
        if (open && activeIndex >= 0 && items[activeIndex]) {
          event.preventDefault();
          window.location.assign(items[activeIndex].url);
        }
        return;
      }
      if (event.key === "Escape") {
        if (open) {
          event.preventDefault();
          closeSuggest();
          return;
        }
        if (input.value !== "") {
          event.preventDefault();
          input.value = "";
          toggleClear();
          lastQuery = null;
        }
      }
    });

    suggest.addEventListener("click", function () {
      // Navigation is the browser's job; just close the panel.
      window.setTimeout(closeSuggest, 0);
    });

    document.addEventListener("click", function (event) {
      if (suggest.hidden || !form) return;
      if (form.contains(event.target)) return;
      closeSuggest();
    });
  }

  if (clear && input) {
    // Without script this is a link that reloads the page with the query
    // cleared; with script it clears the field in place.
    clear.addEventListener("click", function (event) {
      event.preventDefault();
      input.value = "";
      toggleClear();
      closeSuggest();
      input.focus();
      if (root.querySelector("[data-catalog-results]")) {
        catalogNavigate("/courses/all", true, true);
      }
    });
  }

  // ---- featured track: horizontal, controlled, touch friendly ------------
  // The track scrolls sideways inside its own section. The buttons step one
  // card at a time; on touch screens the track itself is the control and the
  // buttons are hidden by CSS.
  const track = root.querySelector("[data-featured-track]");
  if (track) {
    const cards = Array.from(track.querySelectorAll(".cc"));
    const nav = root.querySelector("[data-featured-nav]");
    const prev = root.querySelector("[data-featured-prev]");
    const next = root.querySelector("[data-featured-next]");
    let index = 0;

    const overflowing = function () { return track.scrollWidth - track.clientWidth > 4; };

    const sync = function () {
      if (nav) nav.hidden = !overflowing();
      if (prev) prev.disabled = index <= 0;
      if (next) next.disabled = index >= cards.length - 1;
    };

    const go = function (target) {
      index = Math.max(0, Math.min(cards.length - 1, target));
      const card = cards[index];
      if (!card) return;
      card.scrollIntoView({ block: "nearest", inline: "start", behavior: reduceMotion.matches ? "auto" : "smooth" });
      sync();
    };

    if (prev) prev.addEventListener("click", function () { go(index - 1); });
    if (next) next.addEventListener("click", function () { go(index + 1); });

    let frame = 0;
    track.addEventListener("scroll", function () {
      if (frame) return;
      frame = window.requestAnimationFrame(function () {
        frame = 0;
        const origin = track.getBoundingClientRect().left;
        let best = 0;
        let bestGap = Infinity;
        cards.forEach(function (card, i) {
          const gap = Math.abs(card.getBoundingClientRect().left - origin);
          if (gap < bestGap) { bestGap = gap; best = i; }
        });
        index = best;
        sync();
      });
    }, { passive: true });

    sync();
    window.addEventListener("resize", sync);
  }

  // ---- catalogue: swap the results without a reload ----------------------
  // Every filter, sort option and page control is a real link. With script the
  // link's own URL is fetched as a fragment, the grid and pager are replaced,
  // and the URL is pushed so refresh, back and forward all keep working. Any
  // failure falls back to a normal navigation.
  const results = root.querySelector("[data-catalog-results]");
  const catalogForm = root.querySelector("[data-catalog-form]");
  let resultsController = null;

  function apiFor(url) {
    const parsed = new URL(url, window.location.origin);
    const query = parsed.searchParams.toString();
    return "/api/courses/results" + (query ? "?" + query : "");
  }

  function applyResults(data) {
    const grid = results.querySelector("[data-course-grid]");
    const count = results.querySelector("[data-catalog-count]");
    const indicator = results.querySelector("[data-catalog-page-indicator]");
    const pager = results.querySelector("[data-catalog-pagination]");
    if (grid && typeof data.html === "string") grid.innerHTML = data.html;
    if (count && typeof data.count === "string") count.textContent = data.count;
    if (indicator) {
      indicator.textContent = data.indicator || "";
      indicator.hidden = !data.indicator;
    }
    if (pager) pager.innerHTML = data.pagination || "";
    if (grid) {
      Array.prototype.forEach.call(grid.querySelectorAll(".lp-rise"), function (el) {
        el.classList.add("is-visible");
      });
    }
    root.classList.remove("lp--motion");
  }

  function syncChips() {
    const params = new URLSearchParams(window.location.search);
    const state = { access: params.get("access") || "all", sort: params.get("sort") || "newest" };
    Array.prototype.forEach.call(root.querySelectorAll("[data-facet]"), function (chip) {
      const active = state[chip.dataset.facet] === chip.dataset.value;
      chip.classList.toggle("is-active", active);
      if (active) chip.setAttribute("aria-current", "page");
      else chip.removeAttribute("aria-current");
    });
    if (!catalogForm) return;
    const access = catalogForm.querySelector('input[type="hidden"][name="access"]');
    if (access) access.value = state.access;
    const sort = catalogForm.querySelector('input[type="hidden"][name="sort"]');
    if (sort) sort.value = state.sort;
  }

  function catalogNavigate(url, push, scroll) {
    if (!results) return;
    if (resultsController) resultsController.abort();
    resultsController = new AbortController();
    results.classList.add("is-loading");
    results.setAttribute("aria-busy", "true");
    fetch(apiFor(url), { signal: resultsController.signal, headers: { Accept: "application/json" } })
      .then(function (response) {
        if (!response.ok) throw new Error("bad status");
        return response.json();
      })
      .then(function (data) {
        if (!data || typeof data.html !== "string") throw new Error("bad payload");
        applyResults(data);
        if (push) window.history.pushState({}, "", url);
        syncChips();
        if (scroll) results.scrollIntoView({ block: "start", behavior: reduceMotion.matches ? "auto" : "smooth" });
      })
      .catch(function (error) {
        if (error && error.name === "AbortError") return;
        // The server-rendered view is the fallback: a normal navigation works.
        window.location.assign(url);
      })
      .finally(function () {
        results.classList.remove("is-loading");
        results.removeAttribute("aria-busy");
      });
  }

  if (results) {
    root.addEventListener("click", function (event) {
      const link = event.target.closest ? event.target.closest("a[data-catalog-link]") : null;
      if (!link || !root.contains(link)) return;
      if (event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0) return;
      event.preventDefault();
      catalogNavigate(link.getAttribute("href"), true, link.hasAttribute("data-page"));
    });

    if (catalogForm) {
      catalogForm.addEventListener("submit", function (event) {
        event.preventDefault();
        closeSuggest();
        const query = new URLSearchParams();
        new FormData(catalogForm).forEach(function (value, key) {
          const text = String(value).trim();
          if (text === "") return;
          if (key === "access" && text === "all") return;
          if (key === "sort" && text === "newest") return;
          query.set(key, text);
        });
        const qs = query.toString();
        catalogNavigate("/courses/all" + (qs ? "?" + qs : ""), true, true);
      });

      catalogForm.addEventListener("change", function (event) {
        const target = event.target;
        if (target && target.matches && target.matches("[data-catalog-filter]")) {
          if (catalogForm.requestSubmit) catalogForm.requestSubmit();
        }
      });
    }

    window.addEventListener("popstate", function () {
      if (window.location.pathname !== "/courses/all") {
        window.location.reload();
        return;
      }
      catalogNavigate(window.location.pathname + window.location.search, false, false);
    });
  }

  toggleClear();
})();
