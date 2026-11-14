/* NOVENTIX — learning panel behaviour.
   Two small jobs: remember the collapsed sidebar, and let the progress ring
   animate from zero once the page is painted. Everything degrades to a static,
   fully readable page when JavaScript is unavailable. */
(function () {
  "use strict";

  var body = document.body;
  if (!body || !body.classList.contains("is-panel")) return;

  var STORE = "noventix-panel-collapsed";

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

  document.addEventListener("click", function (event) {
    var toggle = event.target.closest("[data-pn-collapse]");
    if (toggle) {
      body.classList.toggle("pn-collapsed");
      writeCollapsed(body.classList.contains("pn-collapsed"));
      syncCollapseButton();
      return;
    }

    /* On phones the sidebar is a drawer: choosing a destination closes it. */
    if (event.target.closest(".pn-nav__item") && window.innerWidth <= 1180) {
      body.classList.remove("nav-open");
      var menu = document.querySelector(".panel-menu");
      if (menu) menu.setAttribute("aria-expanded", "false");
    }
  });

  var rings = document.querySelectorAll("[data-pn-ring]");
  if (!rings.length) return;

  function paint() {
    for (var i = 0; i < rings.length; i++) {
      var value = parseFloat(rings[i].getAttribute("data-pn-ring"));
      if (isNaN(value)) value = 0;
      rings[i].style.setProperty("--p", String(Math.max(0, Math.min(100, value))));
    }
  }

  if (window.requestAnimationFrame) {
    window.requestAnimationFrame(function () {
      window.requestAnimationFrame(paint);
    });
  } else {
    paint();
  }
})();
