/* ==========================================================================
   NC State Billboard Photo of the Week
   Shows the newest photo from the Photo of the Week Drive folder, read through
   api/photo-week.php.

   URL parameters (all optional):
     refresh=1800   seconds between checks for a new photo

   Example:
     photo-week.html
   ========================================================================== */

(function () {
  'use strict';

  var params  = new URLSearchParams(window.location.search);
  var refresh = Math.min(86400, Math.max(300, parseInt(params.get('refresh'), 10) || 1800));

  var stage   = document.getElementById('stage');
  var img     = document.getElementById('pwImg');
  var caption = document.getElementById('pwCaption');
  var credit  = document.getElementById('pwCredit');

  var current = '';

  function scaleStage() {
    var s = Math.min(window.innerWidth / 1920, window.innerHeight / 1080);
    stage.style.transform = 'translate(-50%, -50%) scale(' + s + ')';
  }

  function render(data) {
    caption.textContent = data.caption || '';
    credit.textContent  = data.credit ? 'Photo by ' + data.credit : '';

    if (data.image && data.image !== current) {
      current = data.image;
      var next = new Image();
      next.onload = function () {
        img.classList.remove('is-loaded');
        img.classList.toggle('is-portrait', next.naturalHeight > next.naturalWidth);
        img.src = next.src;
        img.alt = data.caption || '';
        requestAnimationFrame(function () { img.classList.add('is-loaded'); });
      };
      next.src = data.image;
    }
  }

  function load() {
    fetch('api/photo-week.php?_=' + Math.floor(Date.now() / 60000), { cache: 'no-store' })
      .then(function (r) {
        return r.json().then(function (body) {
          if (!r.ok) { throw new Error(body.error || ('proxy ' + r.status)); }
          return body;
        });
      })
      .then(render)
      .catch(function (err) {
        // Keep whatever is already on screen.
        if (window.console) { console.warn('[photo-week]', err.message); }
      });
  }

  scaleStage();
  window.addEventListener('resize', scaleStage);
  load();
  setInterval(load, refresh * 1000);
})();
