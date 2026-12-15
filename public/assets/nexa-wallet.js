/* NOVENTIX — NEXA wallet details panel.
   Progressive enhancement only: every row is a link to the server-rendered
   details state and every figure is already on the page. This script opens the
   details panel in place, fetches one transaction from the read-only detail
   endpoint (GET /gamification/nexa/transaction/{id}), shows a skeleton while
   the request is in flight and a clear error state if it fails. Nothing here
   calculates a balance; all text is server data written with textContent. */
(function () {
  "use strict";

  var root = document.querySelector("[data-nexa-wallet]");
  if (!root) return;
  var endpoint = root.getAttribute("data-nexa-endpoint") || "/gamification/nexa/transaction";
  var workspace = root.querySelector(".nxw-workspace");
  var detail = root.querySelector("[data-nexa-detail]");
  if (!detail || !workspace || !window.fetch || !window.URL) return;

  var body = detail.querySelector("[data-nexa-detail-body]");
  var loading = detail.querySelector("[data-nexa-detail-loading]");
  var errorBox = detail.querySelector("[data-nexa-detail-error]");
  var missing = detail.querySelector("[data-nexa-detail-missing]");
  var closeLink = detail.querySelector("[data-nexa-close]");
  var requestToken = 0;

  function faDigits(value) {
    return String(value).replace(/[0-9]/g, function (digit) {
      return "۰۱۲۳۴۵۶۷۸۹"[Number(digit)];
    });
  }

  function formatAmount(amount) {
    var value = Number(amount) || 0;
    var digits = String(Math.abs(value)).replace(/\B(?=(\d{3})+(?!\d))/g, "٬");
    return (value >= 0 ? "+" : "−") + faDigits(digits);
  }

  function setField(selector, value) {
    var node = detail.querySelector(selector);
    if (node) node.textContent = value === null || value === undefined ? "" : String(value);
  }

  function highlight(id) {
    var rows = root.querySelectorAll("[data-nexa-entry]");
    for (var i = 0; i < rows.length; i += 1) {
      var match = rows[i].getAttribute("data-nexa-entry") === String(id);
      rows[i].classList.toggle("is-selected", match);
      if (match) rows[i].setAttribute("aria-current", "true");
      else rows[i].removeAttribute("aria-current");
    }
  }

  function clearHighlight() {
    var rows = root.querySelectorAll("[data-nexa-entry].is-selected");
    for (var i = 0; i < rows.length; i += 1) {
      rows[i].classList.remove("is-selected");
      rows[i].removeAttribute("aria-current");
    }
  }

  function syncUrl(entryId) {
    if (!window.history || !window.history.replaceState) return;
    try {
      var current = new URL(window.location.href);
      if (entryId) current.searchParams.set("entry", String(entryId));
      else current.searchParams.delete("entry");
      window.history.replaceState(window.history.state, "", current.pathname + current.search + current.hash);
    } catch (error) { /* the panel still works when the URL cannot be updated */ }
  }

  function showLoading() {
    detail.hidden = false;
    detail.classList.add("is-open");
    workspace.classList.add("has-detail");
    if (body) body.hidden = true;
    if (missing) missing.hidden = true;
    if (errorBox) errorBox.hidden = true;
    if (loading) loading.hidden = false;
  }

  function showError(message) {
    if (loading) loading.hidden = true;
    if (body) body.hidden = true;
    if (missing) missing.hidden = true;
    if (errorBox) {
      errorBox.textContent = message;
      errorBox.hidden = false;
    }
    detail.hidden = false;
    detail.classList.add("is-open");
    workspace.classList.add("has-detail");
  }

  function showEntry(entry, dateText) {
    if (loading) loading.hidden = true;
    if (errorBox) errorBox.hidden = true;
    if (missing) missing.hidden = true;
    var amountNode = detail.querySelector("[data-nexa-detail-amount]");
    if (amountNode) {
      amountNode.className = "nxw-detail__amount " + (entry.flow === "incoming" ? "is-incoming" : "is-outgoing");
      amountNode.textContent = formatAmount(entry.amount) + " ";
      var unit = document.createElement("small");
      unit.setAttribute("lang", "en");
      unit.setAttribute("dir", "ltr");
      unit.textContent = "NEXA";
      amountNode.appendChild(unit);
    }
    setField("[data-nexa-detail-flow]", entry.flow_label);
    setField("[data-nexa-detail-title]", entry.title || entry.reason);
    setField("[data-nexa-detail-category]", entry.category_label);
    setField("[data-nexa-detail-status]", entry.status_label);
    setField("[data-nexa-detail-date]", dateText || entry.created_at);
    setField("[data-nexa-detail-source]", entry.source);
    setField("[data-nexa-detail-reason]", entry.reason);
    setField("[data-nexa-detail-reference]", entry.reference);
    if (body) body.hidden = false;
    detail.hidden = false;
    detail.classList.add("is-open");
    workspace.classList.add("has-detail");
  }

  function openEntry(link) {
    var id = link.getAttribute("data-nexa-entry");
    if (!id) return;
    requestToken += 1;
    var token = requestToken;
    var dateNode = link.querySelector(".nxw-row__date");
    var dateText = dateNode ? dateNode.textContent : "";
    highlight(id);
    showLoading();
    syncUrl(id);
    fetch(endpoint.replace(/\/+$/, "") + "/" + encodeURIComponent(id), {
      headers: { "Accept": "application/json" },
      credentials: "same-origin"
    })
      .then(function (response) {
        return response.json().catch(function () { return null; }).then(function (payload) {
          return { status: response.status, payload: payload };
        });
      })
      .then(function (result) {
        if (token !== requestToken) return;
        if (result.status === 404) {
          showError("این تراکنش پیدا نشد یا به حساب تو تعلق ندارد.");
          return;
        }
        if (!result.payload || !result.payload.ok || !result.payload.data) {
          showError("اطلاعات این تراکنش در حال حاضر در دسترس نیست. دوباره تلاش کن.");
          return;
        }
        showEntry(result.payload.data, dateText);
      })
      .catch(function () {
        if (token !== requestToken) return;
        showError("ارتباط برقرار نشد؛ اطلاعات این تراکنش دریافت نشد. دوباره تلاش کن.");
      });
  }

  function closeDetail() {
    requestToken += 1;
    detail.hidden = true;
    detail.classList.remove("is-open");
    workspace.classList.remove("has-detail");
    if (loading) loading.hidden = true;
    if (errorBox) errorBox.hidden = true;
    if (missing) missing.hidden = true;
    if (body) body.hidden = true;
    clearHighlight();
    syncUrl(null);
  }

  root.addEventListener("click", function (event) {
    var close = event.target.closest ? event.target.closest("[data-nexa-close]") : null;
    if (close) {
      event.preventDefault();
      closeDetail();
      return;
    }
    var link = event.target.closest ? event.target.closest("[data-nexa-entry]") : null;
    if (!link) return;
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    openEntry(link);
  });

  document.addEventListener("keydown", function (event) {
    if ((event.key === "Escape" || event.key === "Esc") && !detail.hidden) closeDetail();
  });
})();
