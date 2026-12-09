(function () {
  "use strict";

  // The composer's small behaviours. Every one of them is an improvement on a
  // form that already works: the limits are on the inputs, the form posts and
  // redirects without this file, and the server validates every field again.
  var forms = document.querySelectorAll("[data-cq-form]");
  if (!forms.length) return;

  function fa(n) {
    return String(n).replace(/[0-9]/g, function (d) { return "۰۱۲۳۴۵۶۷۸۹"[+d]; });
  }

  forms.forEach(function (form) {
    var title = form.querySelector("[data-cq-title]");
    var body = form.querySelector("[data-cq-body]");
    var submit = form.querySelector("[data-cq-submit]");
    var status = form.querySelector("[data-cq-status]");
    var image = form.querySelector("[data-cq-image]");
    var imageName = form.querySelector("[data-cq-image-name]");

    function paint(input, key) {
      var out = form.querySelector('[data-cq-count-for="' + key + '"]');
      if (out && input) out.textContent = fa(input.value.length);
    }

    if (title) {
      paint(title, "title");
      title.addEventListener("input", function () { paint(title, "title"); });
    }
    if (body) {
      paint(body, "body");
      body.addEventListener("input", function () { paint(body, "body"); });
    }

    // The chosen kind is painted on the label, because the radio itself is
    // visually hidden. Without this file the radio still posts correctly.
    form.querySelectorAll(".cq-kind input").forEach(function (radio) {
      radio.addEventListener("change", function () {
        form.querySelectorAll(".cq-kind").forEach(function (label) {
          label.classList.toggle("is-active", label.contains(radio) && radio.checked);
        });
      });
    });

    if (image && imageName) {
      image.addEventListener("change", function () {
        var file = image.files && image.files[0];
        imageName.textContent = file ? "· " + file.name : "";
      });
    }

    form.addEventListener("submit", function (event) {
      // A second submit is refused at the button, and the key the server holds
      // is what really prevents a duplicate row if the request is retried.
      if (form.getAttribute("data-sent") === "1") { event.preventDefault(); return; }
      form.setAttribute("data-sent", "1");
      if (submit) {
        submit.disabled = true;
        submit.setAttribute("aria-busy", "true");
        submit.textContent = "در حال انتشار…";
      }
      if (status) {
        status.hidden = false;
        status.textContent = "در حال ارسال به سرور…";
      }
    });
  });
})();
