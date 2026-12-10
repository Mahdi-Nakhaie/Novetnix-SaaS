(function () {
  "use strict";

  // Progressive enhancement for the profile pages. Every follow control here is
  // a real form that posts and redirects on its own; this file only makes it
  // happen in place, with the loading state, the restored state on failure and
  // one short confirmation.
  var page = document.querySelector(".profile-page, .pf-page, .cf-page, .cp-page");
  if (!page) return;

  var toast = page.querySelector("[data-pf-toast]");
  if (!toast) {
    toast = document.createElement("div");
    toast.className = "pf-toast";
    toast.setAttribute("role", "status");
    toast.setAttribute("aria-live", "polite");
    toast.hidden = true;
    document.body.appendChild(toast);
  }
  var toastTimer = null;

  function say(text, isError) {
    toast.textContent = text;
    toast.classList.toggle("is-error", !!isError);
    toast.hidden = false;
    window.clearTimeout(toastTimer);
    toastTimer = window.setTimeout(function () { toast.hidden = true; }, 3600);
  }

  function fa(n) {
    return String(n).replace(/[0-9]/g, function (d) { return "۰۱۲۳۴۵۶۷۸۹"[+d]; });
  }

  // Every control that shows this member's follower count, on the profile
  // header and on a list row, keeps the same number.
  function paintCounts(targetId, followers) {
    page.querySelectorAll('[data-follow-count-for="' + targetId + '"]').forEach(function (node) {
      node.textContent = fa(followers);
    });
  }

  page.addEventListener("submit", function (event) {
    var form = event.target.closest("form[data-follow-form]");
    if (!form) return;
    event.preventDefault();

    var button = form.querySelector("[data-follow-button]");
    var input = form.querySelector("input[name=active]");
    var label = form.querySelector("[data-follow-label]");
    var targetId = form.querySelector("input[name=user_id]").value;
    if (!button || !input) return;

    var wasFollowing = button.classList.contains("is-following");
    var wantsFollow = input.value === "1";
    var originalLabel = label ? label.textContent : "";

    // The click is answered immediately: the label says what is happening and
    // the button cannot be pressed again until the server answers.
    button.disabled = true;
    button.setAttribute("aria-busy", "true");
    if (label) label.textContent = wantsFollow ? "در حال دنبال کردن…" : "در حال لغو…";

    var data = {};
    new FormData(form).forEach(function (value, key) { data[key] = value; });

    fetch(form.action, {
      method: "POST",
      credentials: "same-origin",
      headers: { "X-Requested-With": "community-follow" },
      body: new URLSearchParams(data)
    })
      .then(function (response) {
        return response.json().catch(function () { return { ok: false }; })
          .then(function (json) {
            if (!response.ok || !json.ok) throw new Error(json.error || "عملیات انجام نشد.");
            return json;
          });
      })
      .then(function (json) {
        // The server's answer is the truth: the button and the hidden field
        // are set from it, not from what the click assumed.
        var following = json.following === true;
        button.classList.toggle("is-following", following);
        button.setAttribute("aria-pressed", following ? "true" : "false");
        input.value = following ? "0" : "1";
        if (label) label.textContent = following ? "دنبال می‌کنید" : "دنبال کردن";
        paintCounts(targetId, json.followers);
        say(following ? "دنبال شد؛ پست‌های این عضو در تب «دنبال‌شده‌ها» دیده می‌شود." : "دنبال کردن لغو شد.");
      })
      .catch(function (error) {
        // Nothing changed on the server, so the control returns to the state
        // it had before the click.
        button.classList.toggle("is-following", wasFollowing);
        button.setAttribute("aria-pressed", wasFollowing ? "true" : "false");
        input.value = wasFollowing ? "0" : "1";
        if (label) label.textContent = originalLabel;
        say(error.message || "عملیات انجام نشد؛ دوباره تلاش کنید.", true);
      })
      .then(function () {
        button.disabled = false;
        button.removeAttribute("aria-busy");
      });
  });
})();
