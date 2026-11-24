// Courses page behaviour. Every piece here is an enhancement: with scripting
// off the page still searches, filters and expands its FAQ through the server
// and the native <details> element.
(function () {
  "use strict";
  const root = document.querySelector(".courses-page");
  if (!root) return;

  const reduceMotion = window.matchMedia("(prefers-reduced-motion: reduce)");

  // ---- reveal on scroll -------------------------------------------------
  // Cards are visible by default in CSS; motion is added only here, after we
  // know IntersectionObserver exists and the visitor has not asked for less.
  if (!reduceMotion.matches && "IntersectionObserver" in window) {
    const targets = Array.from(root.querySelectorAll(".lp-rise"));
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
  const grid = root.querySelector("[data-course-grid]");
  const count = root.querySelector("[data-course-count]");
  if (!form || !input || !grid) return;

  const DEBOUNCE = 180;
  const MIN_QUERY = 2;
  let timer = 0;
  let controller = null;
  let lastQuery = null;
  let activeIndex = -1;
  let items = [];

  if (clear) {
    // Without script this is a link that reloads the page with the query
    // cleared; with script it clears the field in place.
    clear.addEventListener("click", function (event) {
      event.preventDefault();
      input.value = "";
      toggleClear();
      closeSuggest();
      load();
      input.focus();
    });
  }

  function toggleClear() {
    if (!clear) return;
    clear.hidden = input.value.trim() === "";
  }

  function closeSuggest() {
    if (!suggest) return;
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
    if (!suggest) return;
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
    if (!items.length) return;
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
    const open = suggest && !suggest.hidden;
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

  if (suggest) {
    suggest.addEventListener("click", function () {
      // Navigation is the browser's job; just close the panel.
      window.setTimeout(closeSuggest, 0);
    });
  }

  document.addEventListener("click", function (event) {
    if (!suggest || suggest.hidden) return;
    if (form.contains(event.target)) return;
    closeSuggest();
  });

  // ---- results without a reload -----------------------------------------
  // Filter changes swap the grid in place and keep the URL shareable. Any
  // failure falls back to a normal navigation.
  function collect() {
    const query = new URLSearchParams();
    const q = input.value.trim();
    if (q !== "") query.set("q", q);
    form.querySelectorAll("select[name]").forEach(function (select) {
      if (select.value !== "") query.set(select.name, select.value);
    });
    const active = form.querySelector(".cf__seg-item.is-active");
    const access = active ? active.dataset.access : "all";
    if (access && access !== "all") query.set("access", access);
    return query;
  }

  let resultsController = null;
  function load() {
    if (resultsController) resultsController.abort();
    resultsController = new AbortController();
    const query = collect();
    fetch("/api/courses/results?" + query.toString(), {
      signal: resultsController.signal,
      headers: { Accept: "application/json" }
    })
      .then(function (response) {
        if (!response.ok) throw new Error("bad status");
        return response.json();
      })
      .then(function (data) {
        if (!data || typeof data.html !== "string") return;
        grid.innerHTML = data.html;
        if (count && data.count) count.textContent = data.count;
        Array.prototype.forEach.call(grid.querySelectorAll(".lp-rise"), function (el) {
          el.classList.add("is-visible");
        });
        root.classList.remove("lp--motion");
        syncHistory();
      })
      .catch(function (error) {
        if (error && error.name === "AbortError") return;
        // Leave the server-rendered grid in place: it still shows the page the
        // visitor asked for, just without the in-place update.
      });
  }

  function syncHistory() {
    const next = collect().toString();
    window.history.replaceState({}, "", "/courses" + (next ? "?" + next : ""));
  }

  form.addEventListener("change", function (event) {
    const target = event.target;
    if (!target || !target.matches("[data-course-filter]")) return;
    load();
  });

  // An access chip is a real link, so it works without script; with script it
  // filters in place instead of reloading the page.
  form.addEventListener("click", function (event) {
    const chip = event.target.closest ? event.target.closest(".cf__seg-item") : null;
    if (!chip || !form.contains(chip)) return;
    if (event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0) return;
    event.preventDefault();
    form.querySelectorAll(".cf__seg-item").forEach(function (el) {
      el.classList.toggle("is-active", el === chip);
      if (el === chip) el.setAttribute("aria-current", "page");
      else el.removeAttribute("aria-current");
    });
    const hidden = form.querySelector("input[type=hidden][name=access]");
    if (hidden) hidden.value = chip.dataset.access || "all";
    load();
  });

  form.addEventListener("submit", function (event) {
    event.preventDefault();
    closeSuggest();
    load();
  });

  toggleClear();
})();
