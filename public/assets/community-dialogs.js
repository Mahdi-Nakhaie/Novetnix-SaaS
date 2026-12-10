(function () {
  "use strict";

  // One handler for the community's dialogs. Every dialog here has a working
  // no-script path — the report form is repeated inside <noscript> and the
  // delete forms post normally — so this file only opens and closes the card.
  var openers = document.querySelectorAll("[data-cr-open]");
  if (!openers.length) return;

  function dialogFor(id) {
    return document.querySelector('[data-cr-dialog="' + id + '"]');
  }

  document.addEventListener("click", function (event) {
    var open = event.target.closest("[data-cr-open]");
    if (open) {
      var dialog = dialogFor(open.getAttribute("data-cr-open"));
      if (dialog && typeof dialog.showModal === "function") {
        event.preventDefault();
        dialog.showModal();
        var first = dialog.querySelector("select, textarea");
        if (first) first.focus();
      }
      return;
    }
    var cancel = event.target.closest("[data-cr-cancel]");
    if (cancel) {
      var card = cancel.closest("dialog");
      if (card) card.close();
    }
  });

  // A click on the backdrop closes the card, the same as Escape.
  document.querySelectorAll("[data-cr-dialog]").forEach(function (dialog) {
    dialog.addEventListener("click", function (event) {
      if (event.target === dialog) dialog.close();
    });
  });
})();
