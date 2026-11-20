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
    if (crumb && title) crumb.textContent = title;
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

    var stage = page.querySelector("[data-pn-stage]");
    var hero = page.querySelector(".pn-projects__hero");
    if (stage && hero && !reduceMotion.matches && window.PointerEvent) {
      var frame = 0;
      var tilt = { x: 12, y: -16 };
      var paint = function () {
        frame = 0;
        stage.style.setProperty("--pn-tilt-x", tilt.x.toFixed(2) + "deg");
        stage.style.setProperty("--pn-tilt-y", tilt.y.toFixed(2) + "deg");
      };
      var schedule = function () {
        if (!frame) frame = window.requestAnimationFrame(paint);
      };
      hero.addEventListener("pointermove", function (event) {
        var box = hero.getBoundingClientRect();
        if (!box.width || !box.height) return;
        var dx = (event.clientX - (box.left + box.width / 2)) / (box.width / 2);
        var dy = (event.clientY - (box.top + box.height / 2)) / (box.height / 2);
        /* A few degrees either way: enough to read as depth, not enough to
           move the text the object sits beside. */
        tilt.x = Math.max(-4, Math.min(20, 12 - dy * 8));
        tilt.y = Math.max(-26, Math.min(-6, -16 - dx * 10));
        schedule();
      });
      hero.addEventListener("pointerleave", function () {
        tilt.x = 12;
        tilt.y = -16;
        schedule();
      });
    }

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

  /* Mark the current entry so Back knows it can restore a position. */
  if (!window.history.state || !window.history.state.pn) {
    window.history.replaceState({ pn: true, scroll: window.scrollY }, "", window.location.href);
  }
})();
