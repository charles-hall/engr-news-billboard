/* ==========================================================================
   NC State Billboard Featured Events Slide
   The next few events from a department's events page, shown large and bold.

   Events come from api/featured-events.php, which reads the same
   calendar.ncsu.edu widget the department page embeds.

   URL parameters (all optional):
     site=engr       key from config.php's featured_events array
     count=3         events to show, 1-4 (they share one row)
     refresh=900     seconds between data refreshes
     label=...       override the line above "Upcoming Events"

   Example:
     featured-events.html?site=engr&count=3
   ========================================================================== */

(function () {
  'use strict';

  var params = new URLSearchParams(window.location.search);

  var CONFIG = {
    site:    (params.get('site') || 'engr').toLowerCase().replace(/[^a-z0-9_-]/g, ''),
    count:   clamp(parseInt(params.get('count'), 10) || 3, 1, 4),
    refresh: clamp(parseInt(params.get('refresh'), 10) || 900, 120, 86400),
    label:   params.get('label') || ''
  };

  // AP style: abbreviate months of six or more letters when used with a date.
  var AP_MONTHS = ['Jan.', 'Feb.', 'March', 'April', 'May', 'June',
                   'July', 'Aug.', 'Sept.', 'Oct.', 'Nov.', 'Dec.'];
  var WEEKDAYS  = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

  var stage    = document.getElementById('stage');
  var grid     = document.getElementById('feGrid');
  var eyebrow  = document.getElementById('feEyebrow');
  var source   = document.getElementById('feSource');
  var template = document.getElementById('feCardTemplate');

  var lastGood = null;

  function clamp(n, lo, hi) {
    if (isNaN(n)) { return lo; }
    return Math.min(hi, Math.max(lo, n));
  }

  function scaleStage() {
    var s = Math.min(window.innerWidth / 1920, window.innerHeight / 1080);
    stage.style.transform = 'translate(-50%, -50%) scale(' + s + ')';
  }

  /** "2026-12-09" -> parts, read as a calendar date with no time zone shift. */
  function dateParts(iso) {
    var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || '');
    if (!m) { return null; }
    var y = +m[1], mo = +m[2], d = +m[3];
    var weekday = new Date(Date.UTC(y, mo - 1, d)).getUTCDay();
    return { day: String(d), month: AP_MONTHS[mo - 1], weekday: WEEKDAYS[weekday] };
  }

  /** Is the event still upcoming? Mirrors the server-side filter. */
  function notOver(e, now) {
    if (e.endISO) { return new Date(e.endISO).getTime() >= now; }
    var p = /^(\d{4})-(\d{2})-(\d{2})/.exec(e.dateISO || '');
    if (!p) { return true; }
    return new Date(+p[1], +p[2] - 1, +p[3], 23, 59, 59).getTime() >= now;
  }

  function status(text) {
    grid.innerHTML = '';
    var el = document.createElement('p');
    el.className = 'fe-status';
    el.textContent = text;
    grid.appendChild(el);
  }

  function render(data) {
    var now    = Date.now();
    var events = (data.events || []).filter(function (e) { return notOver(e, now); }).slice(0, CONFIG.count);
    var site   = data.site || {};

    eyebrow.textContent = CONFIG.label || site.label || 'NC State University';
    if (site.page) { source.textContent = 'See all events at ' + site.page; }

    if (!events.length) {
      status('Check back soon for upcoming events.');
      return;
    }

    grid.innerHTML = '';
    grid.style.gridTemplateColumns = 'repeat(' + events.length + ', minmax(0, ' + (events.length < 3 ? '560px' : '1fr') + '))';

    events.forEach(function (e) {
      var card = template.content.firstElementChild.cloneNode(true);
      var img  = card.querySelector('.fe-img');
      var p    = dateParts(e.dateISO);

      if (e.image) {
        img.src = e.image;
        img.alt = e.imageAlt || '';
        img.addEventListener('error', function () { card.classList.add('no-photo'); });
      } else {
        card.classList.add('no-photo');
      }

      if (p) {
        card.querySelector('.fe-day').textContent     = p.day;
        card.querySelector('.fe-weekday').textContent = p.weekday;
        card.querySelector('.fe-month').textContent   = p.month;
      }
      card.querySelector('.fe-name').textContent  = e.title || '';
      card.querySelector('.fe-when').textContent  = e.timeText || '';
      card.querySelector('.fe-where').textContent = e.venue || '';

      grid.appendChild(card);
    });
  }

  function load() {
    var q = new URLSearchParams({ site: CONFIG.site, count: String(CONFIG.count + 2) });
    q.set('_', String(Math.floor(Date.now() / 60000))); // 60s cache buster

    return fetch('api/featured-events.php?' + q.toString(), { cache: 'no-store' })
      .then(function (r) {
        return r.json().then(function (body) {
          if (!r.ok) { throw new Error(body.error || ('proxy ' + r.status)); }
          return body;
        });
      })
      .then(function (data) {
        lastGood = data;
        render(data);
      })
      .catch(function (err) {
        if (window.console) { console.warn('[featured-events]', err.message); }
        // Keep the last good list on the wall rather than an error card.
        if (lastGood) { render(lastGood); } else { status('Events are loading.'); }
      });
  }

  scaleStage();
  window.addEventListener('resize', scaleStage);
  load();
  setInterval(load, CONFIG.refresh * 1000);
  // Re-filter between refreshes so a finished event leaves on time.
  setInterval(function () { if (lastGood) { render(lastGood); } }, 60000);
})();
