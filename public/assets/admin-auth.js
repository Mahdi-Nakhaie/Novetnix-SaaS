/*
 * Admin gate behaviour: password visibility, one submit per form, and moving
 * focus to the error box after a failed round-trip.
 *
 * No validation lives here. The server rejects everything it must reject on its
 * own; this script only keeps the browser from sending the same form twice and
 * makes the fields easier to use.
 */
(function () {
  'use strict';

  var page = document.querySelector('.nv-admin');
  if (!page) return;

  // Show/hide a password. The button owns the state so the input keeps its
  // native value and autocomplete behaviour.
  page.addEventListener('click', function (event) {
    var toggle = event.target.closest('[data-password-toggle]');
    if (!toggle) return;
    var input = document.getElementById(toggle.getAttribute('data-password-toggle'));
    if (!input) return;
    var show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    toggle.classList.toggle('is-visible', show);
    toggle.setAttribute('aria-pressed', show ? 'true' : 'false');
    toggle.setAttribute('aria-label', show ? 'مخفی‌کردن رمز' : 'نمایش رمز');
    toggle.setAttribute('title', show ? 'مخفی‌کردن رمز' : 'نمایش رمز');
    // Keep the caret where the person was typing.
    try { input.focus({ preventScroll: true }); input.setSelectionRange(input.value.length, input.value.length); } catch (e) {}
  });

  // One submission per form. A second click, a double Enter or a re-submit after
  // the browser starts navigating is ignored, and the button shows a spinner
  // with its label unchanged so the layout does not jump.
  page.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form.matches || !form.matches('[data-admin-form]')) return;
    if (form.dataset.submitting === '1') {
      event.preventDefault();
      return;
    }
    form.dataset.submitting = '1';
    var button = form.querySelector('[data-admin-submit]');
    if (button) {
      button.setAttribute('aria-busy', 'true');
      button.setAttribute('disabled', 'disabled');
      button.disabled = true;
    }
  });

  // A failed round-trip re-renders the page with the alert already in place;
  // put the keyboard and screen-reader cursor on it so the reason is not missed.
  var alert = page.querySelector('[data-admin-alert]');
  if (alert) {
    window.requestAnimationFrame(function () {
      try { alert.focus({ preventScroll: false }); } catch (e) { alert.focus(); }
    });
  }
})();
