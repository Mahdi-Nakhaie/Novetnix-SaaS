(function () {
  "use strict";

  var root = document.querySelector(".ct");
  if (!root) return;

  var motion = window.matchMedia("(prefers-reduced-motion: reduce)");
  var fa = function (n) {
    return String(n).replace(/[0-9]/g, function (d) { return "۰۱۲۳۴۵۶۷۸۹"[+d]; });
  };

  // ---------------------------------------------------------------------
  // Support form. The server validates everything again; this pass only makes
  // mistakes visible before the round-trip, and never blocks a submit that the
  // server would accept.
  // ---------------------------------------------------------------------
  var form = root.querySelector("[data-contact-form]");
  if (form) {
    var labels = {
      name: "نام و نام خانوادگی را کامل وارد کن.",
      phone: "شمارهٔ موبایل باید ۱۱ رقم و با ۰۹ شروع شود.",
      email: "اگر ایمیل می‌نویسی، باید شکل درستی داشته باشد.",
      category: "دستهٔ درخواست را انتخاب کن.",
      subject: "موضوع را در یک خط بنویس.",
      message: "متن پیام باید دست‌کم ۱۰ کاراکتر باشد.",
    };
    var counter = form.querySelector("#ct-message-count");
    var messageWrap = form.querySelector("#ct-message");
    var submitted = false;

    function wrapOf(field) {
      return field.closest(".ct-field");
    }

    function errorOf(field) {
      var wrap = wrapOf(field);
      return wrap ? wrap.querySelector(".ct-field__err") : null;
    }

    function phoneDigits(value) {
      return (value || "")
        .replace(/[۰-۹]/g, function (d) { return String("۰۱۲۳۴۵۶۷۸۹".indexOf(d)); })
        .replace(/[٠-٩]/g, function (d) { return String("٠١٢٣٤٥٦٧٨٩".indexOf(d)); })
        .replace(/\D+/g, "");
    }

    function validate(field, show) {
      var name = field.getAttribute("name");
      var value = (field.value || "").trim();
      var message = "";

      if (name === "phone") {
        var digits = phoneDigits(value);
        if (digits.length === 12 && digits.indexOf("98") === 0) digits = "0" + digits.slice(2);
        if (digits.length === 10 && digits.charAt(0) === "9") digits = "0" + digits;
        if (!(digits.length === 11 && digits.indexOf("09") === 0)) message = labels.phone;
      } else if (name === "email") {
        if (value !== "" && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value)) message = labels.email;
      } else if (name === "name") {
        if (value.length < 2 || value.length > 100) message = labels.name;
      } else if (name === "category") {
        if (!value) message = labels.category;
      } else if (name === "subject") {
        if (value.length < 3 || value.length > 180) message = labels.subject;
      } else if (name === "message") {
        if (value.length < 10 || value.length > 3000) message = labels.message;
      }

      if (show) {
        var wrap = wrapOf(field);
        var slot = errorOf(field);
        if (slot) slot.textContent = message;
        if (wrap) wrap.classList.toggle("is-invalid", message !== "");
        field.setAttribute("aria-invalid", message !== "" ? "true" : "false");
      }
      return message === "";
    }

    function fields() {
      return Array.prototype.slice.call(
        form.querySelectorAll("input[name], select[name], textarea[name]")
      ).filter(function (el) { return el.name !== "csrf"; });
    }

    fields().forEach(function (field) {
      // Validate on blur the first time, then live once it has been touched.
      field.addEventListener("blur", function () { validate(field, true); });
      field.addEventListener("input", function () {
        if (submitted || wrapOf(field).classList.contains("is-invalid")) validate(field, true);
        if (field === messageWrap) updateCount();
      });
      field.addEventListener("change", function () {
        if (field.tagName === "SELECT") validate(field, true);
      });
    });

    function updateCount() {
      if (!counter || !messageWrap) return;
      var length = (messageWrap.value || "").length;
      counter.textContent = fa(length) + " / " + fa(3000);
    }

    updateCount();

    form.addEventListener("submit", function (event) {
      submitted = true;
      var firstInvalid = null;
      fields().forEach(function (field) {
        if (!validate(field, true) && !firstInvalid) firstInvalid = field;
      });
      if (firstInvalid) {
        event.preventDefault();
        firstInvalid.focus();
        return;
      }
      // Guard against a double click while the response is on its way.
      var button = form.querySelector("button[type=submit]");
      if (button) {
        button.disabled = true;
        button.textContent = "در حال ارسال…";
        window.setTimeout(function () {
          button.disabled = false;
          button.textContent = button.getAttribute("data-submit-label") || "ثبت پیام";
        }, 6000);
      }
    });
  }

  // ---------------------------------------------------------------------
  // Scroll reveal. Content is visible by default, so a missing observer or
  // reduced motion simply shows the finished page.
  // ---------------------------------------------------------------------
  if (motion.matches || !("IntersectionObserver" in window)) return;

  var targets = root.querySelectorAll(
    ".ct-hero__copy > *, .ct-head, .ct-channel, .ct-social, .ct-support__intro > *, .ct-form-card, .ct-faq__item, .ct-close > *"
  );
  if (!targets.length) return;

  root.classList.add("ct--motion");

  var observer = new IntersectionObserver(function (entries) {
    entries.forEach(function (entry) {
      if (!entry.isIntersecting) return;
      entry.target.classList.add("is-visible");
      observer.unobserve(entry.target);
    });
  }, { rootMargin: "0px 0px -8% 0px", threshold: 0.12 });

  targets.forEach(function (target, index) {
    target.setAttribute("data-ct-reveal", "");
    target.style.setProperty("--ct-delay", Math.min(index % 5, 4) * 60 + "ms");
    observer.observe(target);
  });
})();
