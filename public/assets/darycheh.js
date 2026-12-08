/* NOVENTIX — دریچه form behaviour.
 *
 * Three jobs only: stop a double submission, explain an invalid selection as a
 * timed alert over the page, and drop that alert the moment the learner changes
 * the answer. The server repeats every check; this file exists to give an
 * answer before a round trip, never instead of one.
 */
(function () {
  "use strict";
  var page = document.querySelector(".dr-page");
  if (!page) return;
  var status = document.getElementById("dr-save-status");
  var edits = document.getElementById("dr-edit-status");
  var pending = false;
  var buttons = [];

  function fa(value) {
    return Number(value).toLocaleString("fa-IR");
  }

  /* The reason an answer is not accepted is an alert, not a block of copy in
     the form: it appears over the page, stays a few seconds and leaves. */
  function announce(message) {
    if (typeof window.pnToast === "function") window.pnToast(message, "error");
  }

  function clearError() {
    page.querySelectorAll("[data-dr-kind][aria-invalid]").forEach(function (group) {
      group.removeAttribute("aria-invalid");
    });
  }

  function reset() {
    pending = false;
    page.querySelectorAll("form.dr-form").forEach(function (form) {
      form.removeAttribute("aria-busy");
    });
    if (status) status.hidden = true;
    buttons.forEach(function (item) {
      item.button.disabled = item.disabled;
    });
    buttons = [];
  }

  function invalidField(form) {
    var groups = form.querySelectorAll("[data-dr-kind]");
    for (var i = 0; i < groups.length; i++) {
      var group = groups[i];
      var kind = group.dataset.drKind;
      if (kind === "single") continue;
      var controls = Array.from(group.querySelectorAll(kind === "order" ? "select" : "input:checked"));
      var values = controls
        .map(function (control) {
          return control.value;
        })
        .filter(Boolean);
      var min = Number(group.dataset.drMin);
      var max = Number(group.dataset.drMax);
      var message = "";
      if (kind === "order" && new Set(values).size !== values.length) {
        message = "این گزینه قبلاً انتخاب شده است. هر کارت را فقط یک‌بار در ترتیب گام‌ها بگذار و کارت تکراری را با گزینهٔ دیگری عوض کن.";
      } else if (values.length < min || values.length > max) {
        message =
          min === max
            ? "تعداد گزینه‌های انتخاب‌شده باید " + fa(min) + " باشد. یکی از انتخاب‌ها را بردار یا گزینهٔ دیگری اضافه کن."
            : "تعداد گام‌ها باید بین " + fa(min) + " و " + fa(max) + " باشد. یک گام را بردار یا گام دیگری اضافه کن.";
      }
      if (message) {
        group.setAttribute("aria-invalid", "true");
        return { group: group, control: group.querySelector("input, select"), message: message };
      }
      group.removeAttribute("aria-invalid");
    }
    return null;
  }

  page.addEventListener("change", function (event) {
    if (!event.target.closest("form.dr-form")) return;
    var group = event.target.closest("[data-dr-kind]");
    if (group) group.removeAttribute("aria-invalid");
    clearError();
    if (edits) edits.textContent = "انتخاب‌ها تغییر کرده‌اند؛ برای ذخیره، دکمهٔ ثبت این مرحله را بزن.";
  });

  page.addEventListener("submit", function (event) {
    var form = event.target;
    if (!form.matches("form.dr-form") || event.defaultPrevented) return;
    if (pending) {
      event.preventDefault();
      return;
    }
    var invalid = invalidField(form);
    if (invalid) {
      event.preventDefault();
      announce(invalid.message);
      if (invalid.control) invalid.control.focus();
      return;
    }
    pending = true;
    clearError();
    if (status) status.hidden = false;
    form.setAttribute("aria-busy", "true");
    page.querySelectorAll('form.dr-form button[type="submit"]').forEach(function (button) {
      buttons.push({ button: button, disabled: button.disabled });
      button.disabled = true;
    });
  });

  window.addEventListener("pageshow", reset);
  window.addEventListener("pagehide", reset);
})();
