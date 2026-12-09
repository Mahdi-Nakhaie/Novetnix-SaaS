(function () {
  "use strict";

  // The composer's small behaviours. Every one of them improves a form that
  // already works: the limits are on the inputs, the form posts and redirects
  // without this file, and the server validates every field again.
  // The standalone composer only. The post page's inline edit form carries its
  // own script, which owns its submit and its preview.
  var forms = document.querySelectorAll("[data-cq-form]:not([data-cp-form])");
  if (!forms.length) return;

  function fa(n) {
    return String(n).replace(/[0-9]/g, function (d) { return "۰۱۲۳۴۵۶۷۸۹"[+d]; });
  }

  function bytes(n) {
    if (n >= 1048576) return fa((Math.round(n / 104857.6) / 10).toFixed(1)).replace(".", "٫") + " مگابایت";
    return fa(Math.max(1, Math.round(n / 1024))) + " کیلوبایت";
  }

  forms.forEach(function (form) {
    var title = form.querySelector("[data-cq-title]");
    var body = form.querySelector("[data-cq-body]");
    var submit = form.querySelector("[data-cq-submit]");
    var status = form.querySelector("[data-cq-status]");
    var image = form.querySelector("[data-cq-image]");
    var drop = form.querySelector(".cq-upload__drop");
    var preview = form.querySelector("[data-cq-image-preview]");
    var thumb = form.querySelector("[data-cq-image-thumb]");
    var nameOut = form.querySelector("[data-cq-image-name]");
    var sizeOut = form.querySelector("[data-cq-image-size]");
    var clear = form.querySelector("[data-cq-image-clear]");
    var max = image ? parseInt(image.getAttribute("data-cq-max") || "1048576", 10) : 1048576;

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

    // The file field: the same input, with a real preview and the server's
    // limits checked before the request leaves the page.
    function resetPreview() {
      if (preview) preview.hidden = true;
      if (thumb) thumb.removeAttribute("src");
      if (nameOut) nameOut.textContent = "";
      if (sizeOut) sizeOut.textContent = "";
    }

    function showFile(file) {
      if (!file) { resetPreview(); return; }
      if (preview) preview.hidden = false;
      if (nameOut) nameOut.textContent = file.name;
      if (sizeOut) sizeOut.textContent = bytes(file.size);
      if (thumb) {
        if (thumb.dataset.url) URL.revokeObjectURL(thumb.dataset.url);
        var url = URL.createObjectURL(file);
        thumb.dataset.url = url;
        thumb.src = url;
      }
    }

    if (image) {
      image.addEventListener("change", function () {
        var file = image.files && image.files[0];
        if (file && file.size > max) {
          // The server would refuse it; say so now and keep the field empty so
          // the author is not surprised after the request.
          image.value = "";
          resetPreview();
          if (status) {
            status.hidden = false;
            status.classList.add("is-error");
            status.textContent = "حجم تصویر باید حداکثر " + bytes(max) + " باشد.";
          }
          return;
        }
        if (status) { status.hidden = true; status.classList.remove("is-error"); }
        showFile(file);
      });
    }

    if (clear) {
      clear.addEventListener("click", function () {
        if (image) image.value = "";
        resetPreview();
      });
    }

    // A dropped file is handed to the same input, so the form stays the only
    // source of truth and the server receives a normal upload.
    if (drop && image) {
      ["dragenter", "dragover"].forEach(function (type) {
        drop.addEventListener(type, function (event) {
          event.preventDefault();
          drop.classList.add("is-dragging");
        });
      });
      ["dragleave", "dragend"].forEach(function (type) {
        drop.addEventListener(type, function () { drop.classList.remove("is-dragging"); });
      });
      drop.addEventListener("drop", function (event) {
        event.preventDefault();
        drop.classList.remove("is-dragging");
        var file = event.dataTransfer && event.dataTransfer.files && event.dataTransfer.files[0];
        if (!file) return;
        var transfer = new DataTransfer();
        transfer.items.add(file);
        image.files = transfer.files;
        image.dispatchEvent(new Event("change", { bubbles: true }));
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
        status.classList.remove("is-error");
        status.textContent = "در حال ارسال به سرور…";
      }
    });
  });
})();
