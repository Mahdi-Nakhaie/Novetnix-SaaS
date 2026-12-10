/* NOVENTIX — learning panel behaviour.
   Three jobs, all optional: remember the collapsed sidebar, animate the
   progress ring, and swap the content region in place so moving between
   dashboard sections does not reload the whole page.

   Everything degrades to ordinary server-rendered links: if this file fails to
   load, is blocked, or a request goes wrong, the browser simply follows the
   link and the full page arrives as before. */
(function () {
  "use strict";

  var body = document.body;
  if (!body || !body.classList.contains("is-panel")) return;

  var STORE = "noventix-panel-collapsed";
  var reduceMotion = window.matchMedia
    ? window.matchMedia("(prefers-reduced-motion: reduce)")
    : { matches: false };

  /* ------------------------------------------------------------------ *
   * Sidebar collapse
   * ------------------------------------------------------------------ */
  function readCollapsed() {
    try {
      return window.localStorage.getItem(STORE) === "1";
    } catch (error) {
      return false;
    }
  }

  function writeCollapsed(value) {
    try {
      window.localStorage.setItem(STORE, value ? "1" : "0");
    } catch (error) {
      /* Private mode: the choice simply does not persist. */
    }
  }

  function syncCollapseButton() {
    var button = document.querySelector("[data-pn-collapse]");
    if (!button) return;
    var collapsed = body.classList.contains("pn-collapsed");
    button.setAttribute("aria-expanded", String(!collapsed));
    button.setAttribute("aria-label", collapsed ? "باز کردن منو" : "جمع کردن منو");
  }

  if (readCollapsed()) body.classList.add("pn-collapsed");
  syncCollapseButton();

  /* ------------------------------------------------------------------ *
   * Progress ring
   * ------------------------------------------------------------------ */
  function paintRings(root) {
    var rings = (root || document).querySelectorAll("[data-pn-ring]");
    for (var i = 0; i < rings.length; i++) {
      var value = parseFloat(rings[i].getAttribute("data-pn-ring"));
      if (isNaN(value)) value = 0;
      rings[i].style.setProperty("--p", String(Math.max(0, Math.min(100, value))));
    }
  }

  function paintRingsSoon(root) {
    if (window.requestAnimationFrame) {
      window.requestAnimationFrame(function () {
        window.requestAnimationFrame(function () {
          paintRings(root);
        });
      });
    } else {
      paintRings(root);
    }
  }

  paintRingsSoon(document);

  /* ------------------------------------------------------------------ *
   * In-place navigation
   * ------------------------------------------------------------------ */
  var spaList = (body.getAttribute("data-pn-spa") || "").split(",");
  var content = document.querySelector(".panel-content");
  var crumb = document.querySelector(".pn-crumb strong");
  var progress = document.querySelector("[data-pn-progress]");
  var nav = document.querySelector(".pn-nav");

  /* Without a content region there is nothing to swap; keep plain links. */
  if (!content || !nav || !window.fetch || !window.history || !window.history.pushState) return;

  var controller = null;
  var pendingHref = null;
  var progressTimer = null;

  function sectionOf(pathname) {
    if (pathname === "/dashboard" || pathname === "/dashboard/") return "";
    if (pathname.indexOf("/dashboard/") !== 0) return null;
    return pathname.slice("/dashboard/".length).replace(/\/$/, "");
  }

  function isEligible(link, event) {
    if (event.defaultPrevented) return false;
    if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return false;
    if (link.target && link.target !== "_self") return false;
    if (link.hasAttribute("download") || link.hasAttribute("data-no-spa")) return false;
    if (link.getAttribute("aria-disabled") === "true") return false;
    var url;
    try {
      url = new URL(link.href, window.location.href);
    } catch (error) {
      return false;
    }
    if (url.origin !== window.location.origin) return false;
    if (url.pathname === window.location.pathname && url.search === window.location.search) return false;
    var section = sectionOf(url.pathname);
    if (section === null) return false;
    return spaList.indexOf(section) !== -1;
  }

  function showProgress() {
    if (!progress) return;
    window.clearTimeout(progressTimer);
    /* A short delay keeps fast responses from flashing a bar. */
    progressTimer = window.setTimeout(function () {
      progress.removeAttribute("hidden");
      progress.classList.add("is-running");
    }, 120);
  }

  function hideProgress() {
    if (!progress) return;
    window.clearTimeout(progressTimer);
    progress.setAttribute("hidden", "");
    progress.classList.remove("is-running");
  }

  function setActive(pathname) {
    var items = nav.querySelectorAll(".pn-nav__item");
    for (var i = 0; i < items.length; i++) {
      var item = items[i];
      var itemPath;
      try {
        itemPath = new URL(item.href, window.location.href).pathname;
      } catch (error) {
        continue;
      }
      var active = itemPath === pathname;
      item.classList.toggle("is-active", active);
      if (active) item.setAttribute("aria-current", "page");
      else item.removeAttribute("aria-current");
    }
  }

  function setCrumb(title) {
    if (!crumb || !title) return;
    var full = crumb.querySelector(".pn-crumb__full");
    var short = crumb.querySelector(".pn-crumb__short");
    if (full && short) {
      /* The phone bar shows the same shortened label the server renders. */
      full.textContent = title;
      short.textContent = title.length > 16 || title.indexOf(" و ") !== -1 ? title.split(" ")[0] : title;
      crumb.setAttribute("title", title);
      return;
    }
    crumb.textContent = title;
  }

  function setTitle(title) {
    if (title) document.title = title + " | Noventix";
  }

  function scrollTop() {
    window.scrollTo(0, 0);
  }

  function swap(html, title) {
    var holder = document.createElement("div");
    holder.innerHTML = html;
    var next = holder.querySelector(".panel-content");
    if (!next) return false;
    content.replaceWith(next);
    content = next;
    setActive(window.location.pathname);
    setCrumb(title);
    setTitle(title);
    paintRingsSoon(next);
    paintBarsSoon(next);
    initToasts(next);
    initActivityChart(next);
    initCommunityRows(next);
    return true;
  }

  function showError(message) {
    var box = document.createElement("div");
    box.className = "pn-nav-error";
    box.setAttribute("role", "alert");
    box.innerHTML =
      '<p></p><button type="button" class="pn-btn pn-btn--ghost">تلاش دوباره</button>';
    box.querySelector("p").textContent = message;
    box.querySelector("button").addEventListener("click", function () {
      box.remove();
      if (pendingHref) navigate(pendingHref, { push: false });
    });
    content.parentNode.insertBefore(box, content);
  }

  function navigate(href, options) {
    var settings = options || {};
    var url;
    try {
      url = new URL(href, window.location.href);
    } catch (error) {
      window.location.href = href;
      return;
    }

    if (controller) controller.abort();
    controller = window.AbortController ? new AbortController() : null;
    pendingHref = url.href;

    var previous = content;
    showProgress();
    if (!reduceMotion.matches) previous.classList.add("is-leaving");

    var request = { headers: { "X-Noventix-Partial": "1" }, credentials: "same-origin" };
    if (controller) request.signal = controller.signal;

    fetch(url.href, request)
      .then(function (response) {
        if (response.status === 401) {
          var login = response.headers.get("X-Noventix-Login");
          window.location.href = login ? decodeURIComponent(login) : "/login";
          return null;
        }
        if (response.status === 409) {
          var full = response.headers.get("X-Noventix-Location");
          window.location.href = full ? decodeURIComponent(full) : url.href;
          return null;
        }
        if (!response.ok) throw new Error("bad-status");
        var title = response.headers.get("X-Noventix-Title");
        return response.text().then(function (html) {
          return { html: html, title: title ? decodeURIComponent(title) : "" };
        });
      })
      .then(function (result) {
        if (!result) return;
        /* A newer navigation may have started while this one was in flight. */
        if (pendingHref !== url.href) return;
        previous.classList.remove("is-leaving");
        if (!swap(result.html, result.title)) {
          window.location.href = url.href;
          return;
        }
        if (settings.push !== false) {
          window.history.pushState({ pn: true, scroll: 0 }, "", url.href);
        }
        setActive(url.pathname);
        scrollTop();
        hideProgress();
        pendingHref = null;
      })
      .catch(function (error) {
        if (error && error.name === "AbortError") return;
        previous.classList.remove("is-leaving");
        hideProgress();
        showError("بارگذاری این بخش ممکن نشد. اتصال را بررسی کن و دوباره تلاش کن.");
      });
  }

  document.addEventListener("click", function (event) {
    var toggle = event.target.closest("[data-pn-collapse]");
    if (toggle) {
      body.classList.toggle("pn-collapsed");
      writeCollapsed(body.classList.contains("pn-collapsed"));
      syncCollapseButton();
      return;
    }

    var link = event.target.closest("a[href]");
    if (link && isEligible(link, event)) {
      event.preventDefault();
      /* On phones the drawer closes as soon as a destination is chosen. */
      if (window.innerWidth <= 1180) {
        body.classList.remove("nav-open");
        var menu = document.querySelector(".panel-menu");
        if (menu) menu.setAttribute("aria-expanded", "false");
      }
      navigate(link.href, { push: true });
      return;
    }

    /* On phones the sidebar is a drawer: choosing a destination closes it. */
    if (event.target.closest(".pn-nav__item") && window.innerWidth <= 1180) {
      body.classList.remove("nav-open");
      var menuButton = document.querySelector(".panel-menu");
      if (menuButton) menuButton.setAttribute("aria-expanded", "false");
    }
  });

  window.addEventListener("popstate", function (event) {
    var state = event.state || {};
    var target = window.location.pathname + window.location.search;
    var section = sectionOf(window.location.pathname);
    if (section === null || spaList.indexOf(section) === -1) {
      window.location.reload();
      return;
    }
    if (controller) controller.abort();
    controller = window.AbortController ? new AbortController() : null;
    pendingHref = target;
    showProgress();
    var request = { headers: { "X-Noventix-Partial": "1" }, credentials: "same-origin" };
    if (controller) request.signal = controller.signal;
    fetch(target, request)
      .then(function (response) {
        if (!response.ok) throw new Error("bad-status");
        var title = response.headers.get("X-Noventix-Title");
        return response.text().then(function (html) {
          return { html: html, title: title ? decodeURIComponent(title) : "" };
        });
      })
      .then(function (result) {
        if (pendingHref !== target) return;
        if (!swap(result.html, result.title)) {
          window.location.reload();
          return;
        }
        setActive(window.location.pathname);
        hideProgress();
        pendingHref = null;
        var y = typeof state.scroll === "number" ? state.scroll : 0;
        window.scrollTo(0, y);
      })
      .catch(function (error) {
        if (error && error.name === "AbortError") return;
        hideProgress();
        window.location.reload();
      });
  });

  /* Remember where the reader was, so Back can return them there. */
  window.addEventListener("scroll", function () {
    if (pendingHref) return;
    var state = window.history.state;
    if (!state || !state.pn) return;
    state.scroll = window.scrollY;
    window.history.replaceState(state, "", window.location.href);
  }, { passive: true });

  /* ------------------------------------------------------------------ *
   * Projects page (/dashboard/projects)
   * Three optional touches: the stacked layers in the hero lean towards the
   * pointer, the four figures count up to the numbers the server sent, and the
   * cards are given a stagger index and revealed once. Without this file the
   * page is complete — every figure and every card is already in the markup.
   * ------------------------------------------------------------------ */
  function initProjects() {
    var page = document.querySelector("[data-pn-projects]");
    if (!page) return;

    var cards = page.querySelectorAll(".pn-project");
    for (var c = 0; c < cards.length; c++) {
      if (!cards[c].style.getPropertyValue("--i")) {
        cards[c].style.setProperty("--i", String(Math.min(c, 12)));
      }
    }
    /* Two frames, so the starting state paints before the entrance runs. */
    window.requestAnimationFrame(function () {
      window.requestAnimationFrame(function () {
        page.classList.add("is-revealed");
      });
    });

    /* The figures run once from zero to the server's value. */
    var numbers = page.querySelectorAll("[data-count]");
    var fa = function (value) {
      return String(value).replace(/[0-9]/g, function (digit) {
        return "۰۱۲۳۴۵۶۷۸۹"[Number(digit)];
      });
    };
    for (var n = 0; n < numbers.length; n++) {
      (function (node) {
        var target = Number(node.getAttribute("data-count"));
        if (!isFinite(target) || target <= 0 || reduceMotion.matches) return;
        var started = 0;
        var span = 720;
        node.textContent = fa(0);
        var step = function () {
          if (!started) started = Date.now();
          var t = Math.min(1, (Date.now() - started) / span);
          node.textContent = fa(Math.round(target * (1 - Math.pow(1 - t, 3))));
          if (t < 1) window.requestAnimationFrame(step);
        };
        window.requestAnimationFrame(step);
      })(numbers[n]);
    }
  }
  initProjects();

  /* ------------------------------------------------------------------ *
   * Gamification
   * Four optional behaviours, each backed by plain server markup:
   *   - the bars and charts take their width/height from their data-value;
   *   - the bell opens the notification panel rendered by the server;
   *   - a notification is marked read through the same endpoint that writes
   *     the read state, and the badge follows the server's answer;
   *   - a completed achievement is collected by posting its key, and the card,
   *     the header figures and the notification list follow the response.
   * Without this file every achievement and every notification is still on
   * the page; only the shortcuts are missing.
   * ------------------------------------------------------------------ */
  function faNumbers(value) {
    return String(value).replace(/[0-9]/g, function (digit) {
      return "۰۱۲۳۴۵۶۷۸۹"[Number(digit)];
    });
  }

  function faInt(value) {
    var text;
    try {
      text = Number(value).toLocaleString("en-US");
    } catch (error) {
      text = String(value);
    }
    return faNumbers(text).replace(/,/g, "٬");
  }

  /* A chart column and a progress bar both describe a percentage, but one
     paints it as height and the other as width. The class decides which. */
  function paintBars(root) {
    var bars = (root || document).querySelectorAll("[data-gm-bar]");
    for (var i = 0; i < bars.length; i++) {
      var value = parseFloat(bars[i].getAttribute("data-value"));
      if (isNaN(value)) value = 0;
      value = Math.max(0, Math.min(100, value));
      if (bars[i].classList.contains("gm-chart__bar")) {
        bars[i].style.height = value + "%";
      } else {
        bars[i].style.width = value + "%";
      }
      var track = bars[i].parentNode;
      if (track && track.getAttribute) track.setAttribute("aria-valuenow", String(Math.round(value)));
    }
  }

  function paintBarsSoon(root) {
    if (window.requestAnimationFrame) {
      window.requestAnimationFrame(function () {
        window.requestAnimationFrame(function () {
          paintBars(root);
        });
      });
    } else {
      paintBars(root);
    }
  }

  /* ------------------------------------------------------------------ *
   * Toasts — one stack for the whole panel
   * ------------------------------------------------------------------ */
  var TOAST_MS = 4500;

  function dismissToast(item) {
    if (!item || item.dataset.leaving === "1") return;
    item.dataset.leaving = "1";
    item.classList.add("is-leaving");
    window.setTimeout(function () { item.remove(); }, reduceMotion.matches ? 0 : 190);
  }

  function armToast(item) {
    if (item.dataset.toastReady === "1") return;
    item.dataset.toastReady = "1";
    var timer = window.setTimeout(function () { dismissToast(item); }, TOAST_MS);
    function pause() { window.clearTimeout(timer); }
    function resume() {
      window.clearTimeout(timer);
      timer = window.setTimeout(function () { dismissToast(item); }, TOAST_MS);
    }
    item.addEventListener("mouseenter", pause);
    item.addEventListener("focusin", pause);
    item.addEventListener("mouseleave", resume);
    item.addEventListener("focusout", resume);
    var close = item.querySelector("[data-pn-toast-close]");
    if (close) {
      close.addEventListener("click", function () {
        window.clearTimeout(timer);
        dismissToast(item);
      });
    }
  }

  function initToasts(root) {
    (root || document).querySelectorAll("[data-pn-toast-item]").forEach(armToast);
  }

  /* The stack hangs below the top bar, whose height changes with the viewport;
     publishing the measured height keeps a real gap at every width. */
  function syncTopBarHeight() {
    var bar = document.querySelector(".panel-top");
    if (!bar) return;
    var height = Math.round(bar.getBoundingClientRect().height);
    if (height > 0) document.documentElement.style.setProperty("--pn-topbar-h", height + "px");
  }
  syncTopBarHeight();
  window.addEventListener("resize", syncTopBarHeight, { passive: true });

  function toastRegion() {
    var region = document.querySelector("[data-pn-toast-region]");
    if (region) return region;
    region = document.createElement("div");
    region.className = "pn-toast-region";
    region.setAttribute("data-pn-toast-region", "");
    region.setAttribute("aria-live", "polite");
    var anchor = document.querySelector(".panel-content");
    if (anchor && anchor.parentNode) anchor.parentNode.insertBefore(region, anchor);
    else document.body.appendChild(region);
    return region;
  }

  /* Used by the server flash and by client-side events (a failed request, an
     expired session). The message is always written as text, never as markup. */
  function showToast(message, kind) {
    kind = kind === "error" || kind === "info" ? kind : "success";
    var icons = { success: "✓", error: "!", info: "i" };
    var labels = { success: "انجام شد", error: "انجام نشد", info: "اطلاع" };
    var item = document.createElement("div");
    item.className = "pn-toast-item pn-toast-" + kind;
    item.setAttribute("role", "status");
    item.setAttribute("data-pn-toast-item", "");
    item.innerHTML =
      '<span class="pn-toast-icon" aria-hidden="true"></span><div class="pn-toast-body"><strong></strong><p></p></div><button class="pn-toast-close" type="button" data-pn-toast-close aria-label="بستن اعلان">×</button>';
    item.querySelector(".pn-toast-icon").textContent = icons[kind];
    item.querySelector("strong").textContent = labels[kind];
    item.querySelector("p").textContent = message;
    toastRegion().appendChild(item);
    armToast(item);
    return item;
  }

  window.pnToast = showToast;

  function toast(message, gold) {
    showToast(message, gold ? "success" : "error");
  }

  function levelUp(level) {
    var layer = document.createElement("div");
    layer.className = "pn-levelup";
    layer.setAttribute("role", "status");
    layer.innerHTML =
      '<div class="pn-levelup__card"><span>Noventix</span><strong></strong><small>به سطح تازه‌ای رسیدی؛ مسیر را همین‌طور ادامه بده.</small></div>';
    layer.querySelector("strong").textContent = "سطح " + faNumbers(level);
    document.body.appendChild(layer);
    window.setTimeout(function () {
      layer.remove();
    }, 2600);
    layer.addEventListener("click", function () {
      layer.remove();
    });
  }

  /* The bell: one open panel at a time, closed by Escape, by a click outside
     it, and by choosing a destination. */
  var bell = document.querySelector("[data-pn-bell]");
  var bellToggle = bell ? bell.querySelector("[data-pn-bell-toggle]") : null;
  var bellPanel = bell ? bell.querySelector(".pn-notif") : null;

  function setBell(open) {
    if (!bellToggle || !bellPanel) return;
    bellToggle.setAttribute("aria-expanded", String(open));
    if (open) bellPanel.removeAttribute("hidden");
    else bellPanel.setAttribute("hidden", "");
    if (open) paintBarsSoon(bellPanel);
  }

  if (bellToggle && bellPanel) {
    bellToggle.addEventListener("click", function (event) {
      event.stopPropagation();
      setBell(bellToggle.getAttribute("aria-expanded") !== "true");
    });
    document.addEventListener("click", function (event) {
      if (!bell || bellToggle.getAttribute("aria-expanded") !== "true") return;
      if (bell.contains(event.target)) return;
      setBell(false);
    });
    document.addEventListener("keydown", function (event) {
      if (event.key !== "Escape") return;
      if (bellToggle.getAttribute("aria-expanded") !== "true") return;
      setBell(false);
      bellToggle.focus();
    });
  }

  function currentUnread() {
    var holder = document.querySelector("[data-pn-bell]");
    var value = holder ? parseInt(holder.getAttribute("data-pn-unread"), 10) : 0;
    return isFinite(value) && value > 0 ? value : 0;
  }

  function paintUnread(count) {
    var holder = document.querySelector("[data-pn-bell]");
    if (holder) holder.setAttribute("data-pn-unread", String(Math.max(0, count)));
    var badge = document.querySelector("[data-pn-bell-count]");
    if (badge) {
      badge.textContent = count > 0 ? faNumbers(count) : "";
      if (count > 0) badge.removeAttribute("hidden");
      else badge.setAttribute("hidden", "");
    }
    var summary = document.querySelector("[data-pn-bell-summary]");
    if (summary) summary.textContent = count > 0 ? faNumbers(count) + " خوانده‌نشده" : "همه خوانده شده";
    var toggle = document.querySelector("[data-pn-bell-toggle]");
    if (toggle) toggle.setAttribute("aria-label", "اعلان‌ها" + (count > 0 ? " · " + faNumbers(count) + " خوانده‌نشده" : ""));
  }

  function postForm(endpoint, fields) {
    var body = new URLSearchParams();
    Object.keys(fields).forEach(function (key) {
      body.append(key, fields[key]);
    });
    return fetch(endpoint, {
      method: "POST",
      credentials: "same-origin",
      headers: { "Content-Type": "application/x-www-form-urlencoded;charset=UTF-8" },
      body: body.toString(),
    }).then(function (response) {
      return response.json().then(function (payload) {
        return { status: response.status, payload: payload };
      });
    });
  }

  function notifEndpoint() {
    var holder = document.querySelector("[data-pn-bell]");
    return holder ? holder.getAttribute("data-pn-endpoint") : "";
  }

  function markNotificationRead(node) {
    var endpoint = notifEndpoint();
    var parts = String(node.getAttribute("data-pn-notif") || "").split(":");
    if (!endpoint || parts.length !== 2) return Promise.resolve(null);
    return postForm(endpoint, { kind: parts[0], id: parts[1] }).then(function (result) {
      if (!result || !result.payload || !result.payload.ok) return null;
      node.classList.add("is-read");
      node.setAttribute("data-pn-read", "1");
      var button = node.querySelector("[data-pn-notif-read]");
      if (button) button.remove();
      paintUnread(Number(result.payload.unread) || 0);
      return result.payload;
    });
  }

  document.addEventListener("click", function (event) {
    var filterButton = event.target.closest("[data-gm-filter]");
    if (filterButton) {
      event.preventDefault();
      applyAchievementFilter(filterButton.getAttribute("data-gm-filter"));
      return;
    }
    if (event.target.closest("[data-gm-filter-reset]")) {
      event.preventDefault();
      applyAchievementFilter("all");
      return;
    }

    var readButton = event.target.closest("[data-pn-notif-read]");
    if (readButton) {
      event.preventDefault();
      event.stopPropagation();
      var item = readButton.closest("[data-pn-notif]");
      if (item) markNotificationRead(item);
      return;
    }

    var readAll = event.target.closest("[data-pn-bell-read-all]");
    if (readAll) {
      event.preventDefault();
      var endpoint = notifEndpoint();
      if (!endpoint) return;
      readAll.disabled = true;
      postForm(endpoint.replace(/read$/, "read-all"), {}).then(function (result) {
        readAll.disabled = false;
        if (!result || !result.payload || !result.payload.ok) return;
        var items = document.querySelectorAll("[data-pn-notif]");
        for (var i = 0; i < items.length; i++) {
          items[i].classList.add("is-read");
          var button = items[i].querySelector("[data-pn-notif-read]");
          if (button) button.remove();
        }
        readAll.remove();
        paintUnread(Number(result.payload.unread) || 0);
      });
      return;
    }

    /* Following a notification is what reads the message or the reply; the
       write is sent alongside the navigation, never instead of it. */
    var notifLink = event.target.closest(".pn-notif__link");
    if (notifLink) {
      var holder = notifLink.closest("[data-pn-notif]");
      if (holder && holder.getAttribute("data-pn-read") !== "1") markNotificationRead(holder);
    }
  });

  /* Achievement filters. The counts are the server's; the filter only hides
     cards, so nothing is recounted in the browser. The listener lives on the
     document because the panel swaps the whole region in place. */
  /* After a reward is collected the cards on screen are the truth: the filter
     counts and the ready banner are recounted from them, never from a guess. */
  function recountAchievements() {
    var cards = document.querySelectorAll("[data-gm-card]");
    var counts = { all: 0, claimable: 0, in_progress: 0, claimed: 0, locked: 0 };
    for (var i = 0; i < cards.length; i++) {
      counts.all++;
      var status = cards[i].getAttribute("data-status");
      if (counts[status] !== undefined) counts[status]++;
    }
    var buttons = document.querySelectorAll("[data-gm-filters] [data-gm-filter]");
    for (var b = 0; b < buttons.length; b++) {
      var span = buttons[b].querySelector("span");
      if (!span) continue;
      var key = buttons[b].getAttribute("data-gm-filter");
      span.textContent = faNumbers(counts[key] || 0);
    }
    var ready = document.querySelector(".gm-ready strong");
    if (ready && counts.claimable > 0) {
      ready.textContent = faNumbers(counts.claimable) + " دستاورد آمادهٔ دریافت است.";
    }
    return counts;
  }

  function applyAchievementFilter(status) {
    var grid = document.querySelector("[data-gm-grid]");
    var cards = grid ? grid.querySelectorAll("[data-gm-card]") : [];
    var shown = 0;
    for (var i = 0; i < cards.length; i++) {
      var match = status === "all" || cards[i].getAttribute("data-status") === status;
      cards[i].hidden = !match;
      if (match) shown++;
    }
    var buttons = document.querySelectorAll("[data-gm-filters] [data-gm-filter]");
    for (var b = 0; b < buttons.length; b++) {
      var active = buttons[b].getAttribute("data-gm-filter") === status;
      buttons[b].classList.toggle("is-active", active);
      buttons[b].setAttribute("aria-pressed", String(active));
    }
    var empty = document.querySelector("[data-gm-empty]");
    if (empty) empty.hidden = shown > 0;
  }

  /* Collecting a reward. The card is only updated from the server's answer,
     so a refused claim leaves the page exactly as the database describes it. */
  function applyProgress(payload) {
    if (!payload.level) return;
    var level = Number(payload.level.level) || 1;
    var total = Number(payload.total) || 0;
    var next = payload.level.next === null || payload.level.next === undefined ? null : Number(payload.level.next);
    var remaining = next === null ? 0 : Math.max(0, next - total);
    var percent = Number(payload.level.progress) || 0;

    var badge = document.querySelector("[data-pn-level-badge]");
    if (badge) badge.textContent = "سطح " + faNumbers(level);
    var xpFigure = document.querySelector("[data-pn-xp-value]");
    if (xpFigure) xpFigure.textContent = faInt(total);
    var levelFigure = document.querySelector("[data-gm-level-figure]");
    if (levelFigure) levelFigure.textContent = faNumbers(level);
    var summaryXp = document.querySelector("[data-gm-summary-xp]");
    if (summaryXp) summaryXp.textContent = faInt(total) + " XP";
    var summaryRemaining = document.querySelector("[data-gm-summary-remaining]");
    if (summaryRemaining) {
      summaryRemaining.textContent =
        next === null ? "" : faInt(remaining) + " XP تا سطح " + faNumbers(level + 1);
    }
    var summaryBar = document.querySelector(".gm-summary__meter [data-gm-bar]");
    if (summaryBar) {
      summaryBar.setAttribute("data-value", String(percent));
      paintBarsSoon(summaryBar.parentNode ? summaryBar.parentNode.parentNode : null);
    }
    var xpFigure = document.querySelector("[data-gm-xp-figure]");
    if (xpFigure) xpFigure.textContent = faInt(total);
    var achievementsFigure = document.querySelector("[data-gm-achievements-figure]");
    if (achievementsFigure && payload.achievements !== undefined && payload.achievements_total !== undefined) {
      achievementsFigure.textContent = faNumbers(payload.achievements) + " از " + faNumbers(payload.achievements_total);
    }
    var popLevel = document.querySelector("[data-gm-pop-level]");
    if (popLevel) popLevel.textContent = "سطح " + faNumbers(level);
    var popXp = document.querySelector("[data-gm-pop-xp]");
    if (popXp) popXp.textContent = faInt(total) + " XP";
    var popNext = document.querySelector("[data-gm-pop-next]");
    if (popNext) {
      popNext.textContent = next === null ? "بالاترین سطح" : "تا سطح " + faNumbers(level + 1) + " · " + faInt(remaining) + " XP باقی مانده";
    }
    var headerBar = document.querySelector(".pn-level__pop [data-gm-bar]");
    if (headerBar) {
      headerBar.setAttribute("data-value", String(percent));
      paintBarsSoon(document.querySelector(".pn-level__pop"));
    }
    var track = document.querySelector(".pn-level__pop .pn-bar");
    if (track) track.setAttribute("aria-valuenow", String(Math.round(percent)));
  }

  document.addEventListener("click", function (event) {
    var button = event.target.closest("[data-gm-claim]");
    if (!button || button.disabled) return;
    event.preventDefault();
    var page = button.closest("[data-gm-page]");
    if (!page) return;
    var endpoint = page.getAttribute("data-gm-endpoint");
    var token = page.getAttribute("data-gm-csrf");
    if (!endpoint || !token) return;
    var key = button.getAttribute("data-gm-claim");
    var label = button.textContent;
    button.classList.add("is-busy");
    button.disabled = true;
    button.textContent = "در حال دریافت…";
    postForm(endpoint, { key: key, csrf: token }).then(function (result) {
      var payload = result.payload || {};
      if (!result.payload || !result.payload.ok) {
        button.classList.remove("is-busy");
        button.disabled = false;
        button.textContent = label;
        toast(payload.error || "دریافت پاداش ممکن نشد؛ صفحه را دوباره بارگذاری کنید.", false);
        return;
      }
      var card = button.closest("[data-gm-card]");
      if (payload.already) {
        toast("این پاداش قبلاً دریافت شده است.", false);
        button.classList.remove("is-busy");
        button.textContent = label;
        button.disabled = false;
        return;
      }
      applyProgress(payload);

      if (card) {
        card.classList.remove("is-claimable", "is-in_progress", "is-locked");
        card.classList.add("is-claimed", "is-just-claimed");
        card.setAttribute("data-status", "claimed");
        var status = card.querySelector(".gm-card__status");
        if (status) status.textContent = "دریافت‌شده";
        button.outerHTML = '<span class="gm-card__done">دریافت‌شده</span>';
        var hint = card.querySelector(".gm-card__xp");
        if (hint) hint.classList.add("is-claimed");
      }
      var counts = recountAchievements();
      var ready = document.querySelector(".gm-ready");
      if (ready && counts.claimable === 0) ready.remove();
      var notif = document.querySelector('[data-pn-notif="achievement:' + key + '"]');
      if (notif) notif.remove();
      if (notif) paintUnread(currentUnread() - 1);

      toast("پاداش " + faInt(payload.xp) + " XP دریافت شد.", true);
      if (payload.level_up) levelUp(payload.level.level);
    }).catch(function () {
      button.classList.remove("is-busy");
      button.disabled = false;
      button.textContent = label;
      toast("ارتباط برقرار نشد؛ دوباره تلاش کنید.", false);
    });
  });

  paintBarsSoon(document);
  initToasts(document);
  initGamificationPage();
  initActivityChart(document);
  initCommunityRows(document);

  /* The activity chart. The tooltip is one page-level card, not a child of the
     column: the chart scrolls sideways and clips its overflow, which is exactly
     what made an in-flow tooltip vanish. The card is placed against the column's
     real rectangle, kept inside the screen, and flipped below when there is no
     room above. Hover and keyboard focus open it on a desktop; a tap opens it on
     a phone, where hover does not exist. */
  function initActivityChart(scope) {
    var root = scope || document;
    var plot = root.querySelector(".act-plot");
    var tip = root.querySelector("[data-act-tip]");
    if (!plot || !tip) return;
    if (tip.dataset.pnTip === "1") return;
    tip.dataset.pnTip = "1";

    var tipCount = tip.querySelector("[data-act-tip-count]");
    var tipDay = tip.querySelector("[data-act-tip-day]");
    var current = null;

    /* The card sits on the tip of the day's own bar, centred on it, and is
       pushed back inside the screen when a column is near an edge. All the
       numbers here are physical (left/top), matching the CSS: a logical inset
       resolves to the opposite edge under RTL and throws the card off. */
    function place(col) {
      var bar = col.querySelector(".act-col__bar") || col;
      var anchor = bar.getBoundingClientRect();
      var plotBox = plot.getBoundingClientRect();
      var width = tip.offsetWidth;
      var height = tip.offsetHeight;
      var gap = 10;
      var edge = 8;
      var center = anchor.left + anchor.width / 2;

      var left = center - width / 2;
      var maxLeft = Math.max(edge, window.innerWidth - width - edge);
      left = Math.min(Math.max(left, edge), maxLeft);

      var top = anchor.top - height - gap;
      var below = false;
      if (top < edge) {
        top = plotBox.top - height - gap;
      }
      if (top < edge) {
        below = true;
        top = anchor.bottom + gap;
      }

      tip.style.left = Math.round(left) + "px";
      tip.style.top = Math.round(top) + "px";
      tip.classList.toggle("is-below", below);
      var arrow = Math.min(Math.max(center - left, 14), width - 14);
      tip.style.setProperty("--act-arrow", Math.round(arrow) + "px");
    }

    function show(col) {
      if (current !== col) {
        if (current) current.classList.remove("is-open");
        current = col;
        tipCount.textContent = col.getAttribute("data-act-count") || "";
        tipDay.textContent = col.getAttribute("data-act-day") || "";
        col.classList.add("is-open");
        tip.classList.add("is-on");
        tip.setAttribute("aria-hidden", "false");
      }
      place(col);
    }

    function hide() {
      if (current) current.classList.remove("is-open");
      current = null;
      tip.classList.remove("is-on", "is-below");
      tip.setAttribute("aria-hidden", "true");
    }

    function columnOf(event) {
      return event.target.closest(".act-col");
    }

    plot.addEventListener("pointerover", function (event) {
      if (event.pointerType === "touch") return;
      var col = columnOf(event);
      if (col) show(col);
    });
    /* Touch has no hover, and a tap fires leave events too; only a real
       pointer leaving the chart closes the card. */
    plot.addEventListener("pointerleave", function (event) {
      if (event.pointerType === "touch") return;
      hide();
    });
    plot.addEventListener("focusin", function (event) {
      var col = columnOf(event);
      if (col) show(col);
    });
    plot.addEventListener("focusout", hide);
    /* A tap always opens the day it lands on. It never toggles the card off
       again, because the focus that a tap raises has already opened it. */
    plot.addEventListener("click", function (event) {
      var col = columnOf(event);
      if (col) show(col);
    });
    plot.addEventListener("keydown", function (event) {
      if (event.key === "Escape") hide();
    });
    document.addEventListener("pointerdown", function (event) {
      if (plot.contains(event.target) || tip.contains(event.target)) return;
      hide();
    });
    window.addEventListener("scroll", function () {
      if (current) place(current);
    }, true);
    window.addEventListener("resize", function () {
      if (current) place(current);
    });
  }

  /* The community table is a list of records: a click anywhere on a row opens
     the post, while every real link inside it keeps working on its own. */
  function initCommunityRows(scope) {
    (scope || document).querySelectorAll('.pn-table__row[data-href]').forEach(function (row) {
      if (row.dataset.pnRow === '1') return;
      row.dataset.pnRow = '1';
      row.addEventListener('click', function (event) {
        if (event.target.closest('a, button, input, select, textarea, label')) return;
        var href = row.getAttribute('data-href');
        if (href) window.location.assign(href);
      });
    });
  }

  /* The freshly swapped region carries new bars and figures; paint them. */
  function initGamificationPage() {
    var page = document.querySelector("[data-gm-page]");
    if (!page) return;
    paintBarsSoon(page);
  }

  /* Mark the current entry so Back knows it can restore a position. */
  if (!window.history.state || !window.history.state.pn) {
    window.history.replaceState({ pn: true, scroll: window.scrollY }, "", window.location.href);
  }
})();
