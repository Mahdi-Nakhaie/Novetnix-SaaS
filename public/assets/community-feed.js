(function () {
  "use strict";

  // Progressive enhancement for the community feed. The page is complete
  // without this file: "more posts" is a real link to the next page. With it,
  // the next page is fetched and appended, the existing posts stay in place,
  // and a failed request offers a retry instead of replacing what is already
  // on screen.
  var link = document.querySelector("[data-cf-more]");
  if (!link) return;

  var list = document.querySelector("[data-cf-list]");
  var status = document.querySelector("[data-cf-status]");
  if (!list) return;

  var busy = false;

  function say(text, isError) {
    if (!status) return;
    status.textContent = text || "";
    status.classList.toggle("is-error", !!isError);
  }

  function clearStatus() {
    if (!status) return;
    while (status.firstChild) status.removeChild(status.firstChild);
    status.classList.remove("is-error");
  }

  function skeletons(count) {
    var nodes = [];
    for (var i = 0; i < count; i += 1) {
      var row = document.createElement("div");
      row.className = "cf-skeleton";
      row.setAttribute("aria-hidden", "true");
      row.innerHTML = '<span class="cf-skeleton__avatar"></span><span class="cf-skeleton__bubble"></span>';
      list.appendChild(row);
      nodes.push(row);
    }
    return nodes;
  }

  function remove(nodes) {
    nodes.forEach(function (node) {
      if (node.parentNode) node.parentNode.removeChild(node);
    });
  }

  function retry() {
    clearStatus();
    var button = document.createElement("button");
    button.type = "button";
    button.className = "cf-more__retry";
    button.textContent = "تلاش مجدد";
    button.addEventListener("click", function () {
      clearStatus();
      load();
    });
    if (status) status.appendChild(button);
  }

  function load() {
    if (busy) return;
    busy = true;
    link.classList.add("is-loading");
    link.setAttribute("aria-disabled", "true");
    say("در حال دریافت پست‌های بیشتر…", false);
    var placeholders = skeletons(2);

    fetch(link.href, {
      headers: { "X-Requested-With": "community-feed" },
      credentials: "same-origin"
    })
      .then(function (response) {
        return response.json().then(function (data) {
          if (!response.ok || !data || data.ok !== true) {
            throw new Error((data && data.error) || "bad-response");
          }
          return data;
        });
      })
      .then(function (data) {
        remove(placeholders);
        if (data.html) list.insertAdjacentHTML("beforeend", data.html);
        if (data.next) {
          link.href = data.next;
          link.setAttribute("data-cursor", "");
          say("", false);
        } else {
          link.parentNode.removeChild(link);
          say(data.count ? "به انتهای فید رسیدید." : "پست بیشتری برای نمایش نیست.", false);
        }
      })
      .catch(function () {
        remove(placeholders);
        say("دریافت صفحهٔ بعد ممکن نشد؛ پست‌های فعلی حفظ شده‌اند.", true);
        retry();
      })
      .then(function () {
        busy = false;
        link.classList.remove("is-loading");
        link.removeAttribute("aria-disabled");
      });
  }

  link.addEventListener("click", function (event) {
    if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) return;
    event.preventDefault();
    load();
  });
})();
