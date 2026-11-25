// The course clip shows its own cover; the Aparat player is only built when the
// viewer presses it, so the page never loads a player just to render a cover.
(function () {
  'use strict';

  var covers = document.querySelectorAll('[data-aparat-video]');
  Array.prototype.forEach.call(covers, function (cover) {
    cover.addEventListener('click', function () {
      var source = cover.getAttribute('data-aparat-video');
      var box = cover.closest('.course-preview__frame');
      if (!source || !box) return;

      var frame = document.createElement('iframe');
      frame.src = source;
      frame.title = cover.getAttribute('aria-label') || 'ویدیوی معرفی دوره';
      frame.setAttribute('frameborder', '0');
      frame.setAttribute('allow', 'autoplay; fullscreen; picture-in-picture; encrypted-media');
      frame.setAttribute('allowfullscreen', '');
      frame.setAttribute('loading', 'eager');

      box.classList.remove('course-preview__frame--poster');
      box.replaceChildren(frame);
      frame.focus();
    }, { once: true });
  });
})();
