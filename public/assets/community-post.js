(function () {
  "use strict";

  // Progressive enhancement for the post page. Everything here has a working
  // no-JavaScript path: the forms post and redirect, and "more" is a real
  // request. This file only makes those actions happen in place.
  var page = document.querySelector(".cp-page");
  if (!page) return;

  var thread = page.querySelector("[data-cp-thread]");
  var toast = page.querySelector("[data-cp-toast]");
  var toastTimer = null;
  var MAX = 2000;

  function say(text, isError) {
    if (!toast) return;
    toast.textContent = text;
    toast.classList.toggle("is-error", !!isError);
    toast.hidden = false;
    window.clearTimeout(toastTimer);
    toastTimer = window.setTimeout(function () { toast.hidden = true; }, 4200);
  }

  function post(url, data) {
    return fetch(url, {
      method: "POST",
      credentials: "same-origin",
      headers: { "X-Requested-With": "community-thread" },
      body: new URLSearchParams(data)
    }).then(function (response) {
      return response.json().catch(function () { return { ok: false, error: "پاسخ سرور خوانده نشد." }; })
        .then(function (json) {
          if (!response.ok || !json.ok) throw new Error(json.error || "عملیات انجام نشد.");
          return json;
        });
    });
  }

  function fieldError(form, message) {
    var slot = form.querySelector("[data-cp-error]");
    if (slot) slot.textContent = message || "";
  }

  function setBusy(form, busy) {
    var button = form.querySelector("button[type=submit]");
    if (!button) return;
    if (busy) {
      button.dataset.label = button.textContent;
      button.textContent = "در حال ارسال…";
      button.disabled = true;
    } else {
      if (button.dataset.label) button.textContent = button.dataset.label;
      button.disabled = false;
    }
  }

  function bodyWithBreaks(text) {
    var fragment = document.createDocumentFragment();
    text.split(/\r?\n/).forEach(function (line, index) {
      if (index) fragment.appendChild(document.createElement("br"));
      fragment.appendChild(document.createTextNode(line));
    });
    return fragment;
  }

  // ---------------------------------------------------------------------
  // Character counter on every textarea the page owns.
  // ---------------------------------------------------------------------
  function fa(n) {
    return String(n).replace(/[0-9]/g, function (d) { return "۰۱۲۳۴۵۶۷۸۹"[+d]; });
  }

  page.querySelectorAll("textarea[maxlength]").forEach(function (area) {
    var form = area.closest("form");
    var counter = form ? form.querySelector("[data-cp-counter]") : null;
    if (!counter) return;
    var limit = parseInt(area.getAttribute("maxlength"), 10) || MAX;
    function update() {
      counter.textContent = fa(area.value.length) + " / " + fa(limit);
    }
    area.addEventListener("input", update);
    update();
  });

  // ---------------------------------------------------------------------
  // Comment and reply forms: post, append the new bubble, clear the field.
  // The text stays in the box when the request fails.
  // ---------------------------------------------------------------------
  page.addEventListener("submit", function (event) {
    var form = event.target.closest("form[data-cp-form=comment]");
    if (!form) return;
    event.preventDefault();
    fieldError(form, "");
    var area = form.querySelector("textarea[name=body]");
    var value = area ? area.value.trim() : "";
    if (value.length < 2) {
      fieldError(form, "متن نظر را بنویسید.");
      if (area) area.focus();
      return;
    }
    var data = {};
    new FormData(form).forEach(function (v, k) { data[k] = v; });
    setBusy(form, true);
    post(form.action, data)
      .then(function (json) {
        var parentId = json.parent_id;
        if (parentId) {
          var list = page.querySelector('[data-cp-replies="' + parentId + '"]');
          if (list) {
            list.hidden = false;
            list.insertAdjacentHTML("beforeend", json.html);
          }
          var details = form.closest("details");
          if (details) details.open = false;
          say("پاسخ شما ثبت شد.");
        } else {
          if (thread) thread.insertAdjacentHTML("beforeend", json.html);
          var empty = page.querySelector("[data-cp-empty]");
          if (empty) empty.remove();
          say("نظر شما ثبت شد.");
        }
        form.reset();
        var counter = form.querySelector("[data-cp-counter]");
        if (counter) counter.textContent = "۰ / " + fa(MAX);
        var total = page.querySelector("[data-cp-total]");
        var numeric = thread ? thread.querySelectorAll("[data-cp-comment]").length : 0;
        if (total) total.textContent = fa(numeric) + " نظر";
        var headerCount = page.querySelector("[data-cp-comment-count]");
        if (headerCount) headerCount.textContent = fa(numeric);
        if (thread) thread.setAttribute("data-cp-total-count", String(numeric));
      })
      .catch(function (error) {
        fieldError(form, error.message);
        if (area) area.focus();
      })
      .then(function () { setBusy(form, false); });
  });

  // ---------------------------------------------------------------------
  // Edit: open the form under the comment, save in place, keep the branch.
  // ---------------------------------------------------------------------
  page.addEventListener("click", function (event) {
    var toggle = event.target.closest("[data-cp-edit-toggle]");
    if (toggle) {
      var id = toggle.getAttribute("data-cp-edit-toggle");
      var form = page.querySelector("#cp-edit-" + id);
      if (!form) return;
      form.hidden = !form.hidden;
      toggle.setAttribute("aria-expanded", form.hidden ? "false" : "true");
      if (!form.hidden) {
        var area = form.querySelector("textarea");
        if (area) { area.focus(); area.setSelectionRange(area.value.length, area.value.length); }
      }
      return;
    }
    var cancel = event.target.closest("[data-cp-edit-cancel]");
    if (cancel) {
      var cancelId = cancel.getAttribute("data-cp-edit-cancel");
      var cancelForm = page.querySelector("#cp-edit-" + cancelId);
      if (cancelForm) cancelForm.hidden = true;
      var opener = page.querySelector('[data-cp-edit-toggle="' + cancelId + '"]');
      if (opener) opener.setAttribute("aria-expanded", "false");
      return;
    }
    var closer = event.target.closest("[data-cp-close-details]");
    if (closer) {
      var details = closer.closest("details");
      if (details) details.open = false;
    }
  });

  page.addEventListener("submit", function (event) {
    var form = event.target.closest("form[data-cp-form=edit]");
    if (!form) return;
    event.preventDefault();
    fieldError(form, "");
    var area = form.querySelector("textarea");
    var value = area ? area.value.trim() : "";
    if (value.length < 2) {
      fieldError(form, "متن نظر را بنویسید.");
      return;
    }
    var data = {};
    new FormData(form).forEach(function (v, k) { data[k] = v; });
    setBusy(form, true);
    post(form.action, data)
      .then(function (json) {
        var target = page.querySelector('[data-cp-body-text="' + json.id + '"]');
        if (target) {
          while (target.firstChild) target.removeChild(target.firstChild);
          target.appendChild(bodyWithBreaks(json.body));
        } else {
          var replyBody = page.querySelector('[data-cp-reply="' + json.id + '"] .cp-reply__body');
          if (replyBody) {
            while (replyBody.firstChild) replyBody.removeChild(replyBody.firstChild);
            replyBody.appendChild(bodyWithBreaks(json.body));
          }
        }
        var meta = page.querySelector('[data-cp-comment="' + json.id + '"] .cp-comment__meta')
          || page.querySelector('[data-cp-reply="' + json.id + '"] .cp-reply__meta');
        if (meta && !meta.querySelector(".cp-edited")) {
          var badge = document.createElement("span");
          badge.className = "cp-edited";
          badge.textContent = "ویرایش‌شده";
          meta.appendChild(badge);
        }
        form.hidden = true;
        var opener = page.querySelector('[data-cp-edit-toggle="' + json.id + '"]');
        if (opener) opener.setAttribute("aria-expanded", "false");
        say("نظر شما ویرایش شد.");
      })
      .catch(function (error) { fieldError(form, error.message); })
      .then(function () { setBusy(form, false); });
  });

  // ---------------------------------------------------------------------
  // Delete: the server decides whether the row goes or becomes a marker;
  // the page only applies that decision to the node already on screen.
  // ---------------------------------------------------------------------
  page.addEventListener("submit", function (event) {
    var form = event.target.closest("form[data-cp-form=delete]");
    if (!form) return;
    event.preventDefault();
    fieldError(form, "");
    var data = {};
    new FormData(form).forEach(function (v, k) { data[k] = v; });
    setBusy(form, true);
    post(form.action, data)
      .then(function (json) {
        var comment = page.querySelector('[data-cp-comment="' + json.id + '"]');
        if (json.mode === "placeholder" && comment) {
          var bodyText = comment.querySelector('[data-cp-body-text="' + json.id + '"]');
          if (bodyText) {
            var marker = document.createElement("p");
            marker.className = "cp-comment__deleted";
            marker.textContent = "این نظر حذف شده است.";
            bodyText.parentNode.replaceChild(marker, bodyText);
          }
          var actions = comment.querySelector('[data-cp-body="' + json.id + '"]');
          if (actions) actions.remove();
          var editForm = comment.querySelector("#cp-edit-" + json.id);
          if (editForm) editForm.remove();
          comment.classList.add("is-deleted");
          say("نظر حذف شد؛ پاسخ‌های زیر آن باقی می‌مانند.");
        } else {
          var reply = page.querySelector('[data-cp-reply="' + json.id + '"]');
          var node = reply || comment;
          if (node) {
            var list = node.parentNode;
            node.remove();
            if (list && list.matches("[data-cp-replies]") && !list.querySelector("[data-cp-reply]")) list.hidden = true;
          }
          say("نظر حذف شد.");
        }
        var numeric = thread ? thread.querySelectorAll("[data-cp-comment]").length : 0;
        var total = page.querySelector("[data-cp-total]");
        if (total) total.textContent = fa(numeric) + " نظر";
        if (commentDialog && commentDialog.open) commentDialog.close();
      })
      .catch(function (error) { fieldError(form, error.message); })
      .then(function () { setBusy(form, false); });
  });

  // ---------------------------------------------------------------------
  // More comments / more replies: append the next page, then swap the control
  // for the one that closes it. A failure leaves what is already on screen.
  // ---------------------------------------------------------------------
  function showLoading(on) {
    var loading = page.querySelector("[data-cp-loading]");
    if (loading) loading.hidden = !on;
  }

  function showError(message) {
    var slot = page.querySelector("[data-cp-thread-error]");
    if (!slot) return;
    slot.textContent = message || "";
    slot.hidden = !message;
  }

  function moreComments(button) {
    var after = button.getAttribute("data-after");
    var url = "/community/post/" + button.getAttribute("data-post") + "/comments" + (after ? "?after=" + encodeURIComponent(after) : "");
    button.disabled = true;
    showError("");
    showLoading(true);
    fetch(url, { credentials: "same-origin" })
      .then(function (r) { return r.json(); })
      .then(function (json) {
        if (!json.ok) throw new Error(json.error || "دریافت کامنت‌ها ممکن نشد.");
        if (thread && json.html) thread.insertAdjacentHTML("beforeend", json.html);
        if (json.next) {
          button.setAttribute("data-after", json.next);
          var remaining = parseInt(button.getAttribute("data-remaining"), 10) || 0;
          remaining = Math.max(0, remaining - (json.count || 0));
          button.setAttribute("data-remaining", String(remaining));
          button.textContent = "مشاهدهٔ بقیهٔ کامنت‌ها (" + fa(remaining) + ")";
        } else {
          button.textContent = "بستن کامنت‌های اضافی";
          button.removeAttribute("data-cp-more-comments");
          button.setAttribute("data-cp-close-comments", "");
        }
      })
      .catch(function (error) { showError(error.message); })
      .then(function () { button.disabled = false; showLoading(false); });
  }

  function moreReplies(button) {
    var commentId = button.getAttribute("data-cp-more-replies");
    var after = button.getAttribute("data-after");
    var url = "/community/post/" + button.getAttribute("data-post") + "/replies?comment=" + encodeURIComponent(commentId)
      + (after ? "&after=" + encodeURIComponent(after) : "");
    var list = page.querySelector('[data-cp-replies="' + commentId + '"]');
    button.disabled = true;
    fetch(url, { credentials: "same-origin" })
      .then(function (r) { return r.json(); })
      .then(function (json) {
        if (!json.ok) throw new Error(json.error || "دریافت پاسخ‌ها ممکن نشد.");
        if (list) {
          list.hidden = false;
          if (json.html) list.insertAdjacentHTML("beforeend", json.html);
        }
        if (json.next) {
          button.setAttribute("data-after", json.next);
          var total = parseInt(list ? list.getAttribute("data-cp-reply-total") : "0", 10) || 0;
          var shown = list ? list.querySelectorAll("[data-cp-reply]").length : 0;
          button.textContent = "مشاهدهٔ پاسخ‌های بیشتر (" + fa(Math.max(0, total - shown)) + ")";
        } else {
          button.textContent = "بستن پاسخ‌های اضافی";
          button.removeAttribute("data-cp-more-replies");
          button.setAttribute("data-cp-close-replies", commentId);
        }
      })
      .catch(function (error) { showError(error.message); })
      .then(function () { button.disabled = false; });
  }

  function closeExtraComments() {
    if (!thread) return;
    var initial = parseInt(thread.getAttribute("data-cp-initial-count") || "4", 10) || 4;
    var nodes = thread.querySelectorAll("[data-cp-comment]");
    var total = nodes.length;
    for (var i = total - 1; i >= initial; i -= 1) nodes[i].remove();
    var wrap = page.querySelector("[data-cp-more-wrap]");
    if (!wrap) return;
    var button = document.createElement("button");
    button.type = "button";
    button.className = "cp-more cp-more--block";
    button.setAttribute("data-cp-more-comments", "");
    button.setAttribute("data-post", thread.getAttribute("data-cp-post") || "");
    button.setAttribute("data-remaining", String(Math.max(0, total - initial)));
    button.textContent = "مشاهدهٔ بقیهٔ کامنت‌ها (" + fa(Math.max(0, total - initial)) + ")";
    wrap.replaceChildren(button);
    page.querySelector("#cp-comments").scrollIntoView({ behavior: "smooth", block: "start" });
  }

  function closeExtraReplies(button) {
    var commentId = button.getAttribute("data-cp-close-replies");
    var list = page.querySelector('[data-cp-replies="' + commentId + '"]');
    if (!list) return;
    var replies = list.querySelectorAll("[data-cp-reply]");
    for (var i = replies.length - 1; i >= 3; i -= 1) replies[i].remove();
    var total = parseInt(list.getAttribute("data-cp-reply-total") || "0", 10) || 0;
    var shown = list.querySelectorAll("[data-cp-reply]").length;
    var controls = page.querySelector('[data-cp-reply-controls="' + commentId + '"]');
    if (!controls) return;
    var replacement = document.createElement("button");
    replacement.type = "button";
    replacement.className = "cp-more";
    replacement.setAttribute("data-cp-more-replies", commentId);
    replacement.setAttribute("data-post", thread ? (thread.getAttribute("data-cp-post") || "") : "");
    var afterNode = list.querySelector("[data-cp-reply]:last-child");
    if (afterNode) replacement.setAttribute("data-after", afterNode.getAttribute("data-cp-reply"));
    replacement.textContent = "مشاهدهٔ پاسخ‌های بیشتر (" + fa(Math.max(0, total - shown)) + ")";
    controls.replaceChildren(replacement);
  }

  page.addEventListener("click", function (event) {
    var more = event.target.closest("[data-cp-more-comments]");
    if (more) { moreComments(more); return; }
    var closeComments = event.target.closest("[data-cp-close-comments]");
    if (closeComments) { closeExtraComments(); return; }
    var moreRepliesButton = event.target.closest("[data-cp-more-replies]");
    if (moreRepliesButton) { moreReplies(moreRepliesButton); return; }
    var closeReplies = event.target.closest("[data-cp-close-replies]");
    if (closeReplies) { closeExtraReplies(closeReplies); }
  });

  // ---------------------------------------------------------------------
  // Like: the same endpoint the server posts to, answered as a redirect for
  // a plain form. Here the count changes in place and nothing reloads.
  // ---------------------------------------------------------------------
  page.addEventListener("submit", function (event) {
    var form = event.target.closest("form[data-cp-form=like]");
    if (!form) return;
    event.preventDefault();
    var button = form.querySelector("button");
    var count = form.querySelector("[data-cp-like-count]");
    var data = {};
    new FormData(form).forEach(function (v, k) { data[k] = v; });
    var liked = data.active === "0";
    post(form.action, data)
      .then(function (json) {
        // The server answers the relationship and the real count, so the
        // button never drifts from the stored row.
        var nowLiked = typeof json.active === "boolean" ? json.active : liked;
        if (button) {
          button.classList.toggle("is-liked", nowLiked);
          button.setAttribute("aria-pressed", nowLiked ? "true" : "false");
        }
        var input = form.querySelector("input[name=active]");
        if (input) input.value = nowLiked ? "0" : "1";
        if (count && typeof json.count === "number") count.textContent = fa(json.count);
        say(nowLiked ? "پست را پسندیدید." : "پسند برداشته شد.");
      })
      .catch(function (error) { say(error.message, true); });
  });

  // ---------------------------------------------------------------------
  // The author's own post: the edit form in place and the delete dialog.
  // Both have a no-script path — the edit link opens a real page and the
  // delete link opens a real confirmation page.
  // ---------------------------------------------------------------------
  var editForm = page.querySelector('form[data-cp-form="post-edit"]');
  var deleteDialog = page.querySelector("[data-cp-delete-dialog]");
  var commentDialog = page.querySelector("[data-cp-comment-dialog]");

  function editCounts() {
    if (!editForm) return;
    [["[data-cq-title]", "title"], ["[data-cq-body]", "body"]].forEach(function (pair) {
      var input = editForm.querySelector(pair[0]);
      var out = editForm.querySelector('[data-cq-count-for="' + pair[1] + '"]');
      if (input && out) out.textContent = fa(input.value.length);
    });
  }

  if (editForm) {
    editCounts();
    editForm.addEventListener("input", editCounts);
    var imageInput = editForm.querySelector("[data-cq-image]");
    var imagePreview = editForm.querySelector("[data-cq-image-preview]");
    var imageName = editForm.querySelector("[data-cq-image-name]");
    var imageSize = editForm.querySelector("[data-cq-image-size]");
    var imageClear = editForm.querySelector("[data-cq-image-clear]");
    var imageMax = imageInput ? parseInt(imageInput.getAttribute("data-cq-max") || "1048576", 10) : 1048576;
    function showEditImage() {
      var file = imageInput && imageInput.files && imageInput.files[0];
      if (!imagePreview) return;
      if (!file) {
        imagePreview.hidden = true;
        return;
      }
      imagePreview.hidden = false;
      if (imageName) imageName.textContent = file.name;
      if (imageSize) imageSize.textContent = fa(Math.max(1, Math.round(file.size / 1024))) + " کیلوبایت";
    }
    if (imageInput) {
      imageInput.addEventListener("change", function () {
        var file = imageInput.files && imageInput.files[0];
        if (file && file.size > imageMax) {
          imageInput.value = "";
          if (imagePreview) imagePreview.hidden = true;
          fieldError(editForm, "حجم تصویر باید حداکثر ۱ مگابایت باشد.");
          return;
        }
        fieldError(editForm, "");
        showEditImage();
      });
    }
    if (imageClear && imageInput) {
      imageClear.addEventListener("click", function () {
        imageInput.value = "";
        if (imagePreview) imagePreview.hidden = true;
      });
    }
    editForm.querySelectorAll(".cq-kind input").forEach(function (radio) {
      radio.addEventListener("change", function () {
        editForm.querySelectorAll(".cq-kind").forEach(function (label) {
          label.classList.toggle("is-active", label.contains(radio) && radio.checked);
        });
      });
    });
  }

  page.addEventListener("click", function (event) {
    var editToggle = event.target.closest("[data-cp-edit-toggle]");
    if (editToggle) {
      // No form means this page is not the author's view: follow the link.
      if (!editForm) return;
      event.preventDefault();
      editForm.hidden = false;
      var first = editForm.querySelector("[data-cq-title]");
      if (first) first.focus();
      editForm.scrollIntoView({ behavior: "smooth", block: "center" });
      return;
    }
    var cancelEdit = event.target.closest("[data-cp-edit-cancel]");
    if (cancelEdit) {
      if (editForm) { editForm.hidden = true; fieldError(editForm, ""); }
      return;
    }
    var openDelete = event.target.closest("[data-cp-delete-open]");
    if (openDelete && deleteDialog && typeof deleteDialog.showModal === "function") {
      event.preventDefault();
      deleteDialog.showModal();
      return;
    }
    var cancelDelete = event.target.closest("[data-cp-delete-cancel]");
    if (cancelDelete && deleteDialog) deleteDialog.close();
    var deleteComment = event.target.closest("[data-cp-delete-comment]");
    if (deleteComment && commentDialog) {
      event.preventDefault();
      var idField = commentDialog.querySelector("input[name=comment_id]");
      if (idField) idField.value = deleteComment.getAttribute("data-cp-delete-comment") || "";
      commentDialog.showModal();
      return;
    }
    var cancelComment = event.target.closest("[data-cp-comment-cancel]");
    if (cancelComment && commentDialog) commentDialog.close();
  });

  if (editForm) {
    editForm.addEventListener("submit", function (event) {
      event.preventDefault();
      if (editForm.getAttribute("data-sent") === "1") return;
      editForm.setAttribute("data-sent", "1");
      setBusy(editForm, true);
      fieldError(editForm, "");
      fetch(editForm.action, {
        method: "POST",
        credentials: "same-origin",
        headers: { "X-Requested-With": "community-post-edit" },
        body: new FormData(editForm)
      })
        .then(function (response) {
          return response.json().catch(function () { return { ok: false, error: "پاسخ سرور خوانده نشد." }; })
            .then(function (json) {
              if (!response.ok || !json.ok) throw new Error(json.error || "ذخیره انجام نشد.");
              return json;
            });
        })
        .then(function (json) {
          var title = page.querySelector(".cp-post__title");
          if (title) title.textContent = json.title;
          var body = page.querySelector(".cp-post__body");
          if (body) body.innerHTML = json.body_html;
          var kind = page.querySelector(".cp-post__kind");
          if (kind) { kind.textContent = json.kind_label; kind.classList.toggle("is-question", !!json.is_question); }
          var category = page.querySelector(".cp-post__category");
          if (category) category.textContent = json.category_label;
          var facts = page.querySelector(".cp-post__facts");
          var stamp = facts ? facts.querySelector(".cp-post__edited") : null;
          if (json.updated_label) {
            if (!stamp && facts) {
              stamp = document.createElement("span");
              stamp.className = "cp-post__edited";
              facts.insertBefore(stamp, facts.children[1] || null);
            }
            if (stamp) { stamp.textContent = json.updated_label; stamp.title = json.updated_title; }
          }
          var oldFigure = page.querySelector(".cp-post__figure");
          if (oldFigure) oldFigure.remove();
          if (json.image_html) {
            var holder = document.createElement("div");
            holder.innerHTML = json.image_html;
            var figure = holder.firstElementChild;
            var bodyNode = page.querySelector(".cp-post__body");
            if (figure && bodyNode && bodyNode.parentNode) bodyNode.parentNode.insertBefore(figure, bodyNode.nextSibling);
          }
          editForm.hidden = true;
          editForm.removeAttribute("data-sent");
          setBusy(editForm, false);
          say("تغییرات پست ذخیره شد.");
        })
        .catch(function (error) {
          editForm.removeAttribute("data-sent");
          setBusy(editForm, false);
          fieldError(editForm, error.message);
          say(error.message, true);
        });
    });
  }
})();
