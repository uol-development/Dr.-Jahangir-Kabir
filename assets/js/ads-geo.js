/*
 * Google AdSense loader with a location check.
 *
 * Asks /api/geo-ads.php whether this visitor may see ads, and only then adds
 * the AdSense script. Visitors located in Dhaka Division never load it.
 * The answer is remembered for the browser session.
 */
(function () {
  'use strict';

  var CLIENT = 'ca-pub-5583761392566128';
  var ENDPOINT = '/api/geo-ads.php';
  var KEY = 'jkag_v5';

  if (window.location.protocol === 'file:') return;
  if (window.location.search.indexOf('cms_visual_editor=1') !== -1) return;

  function loadAds() {
    var s = document.createElement('script');
    s.async = true;
    s.crossOrigin = 'anonymous';
    s.src = 'https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=' + CLIENT;
    document.head.appendChild(s);
  }

  var seen = null;
  try { seen = window.sessionStorage.getItem(KEY); } catch (e) { /* storage blocked */ }

  if (seen === '1') { loadAds(); return; }
  if (seen === '0') { return; }

  if (typeof window.fetch !== 'function') return;

  window.fetch(ENDPOINT + '?t=' + Date.now(), { credentials: 'omit', cache: 'no-store' })
    .then(function (r) { return r.json(); })
    .then(function (d) {
      var v = (d && d.ads === true) ? '1' : '0';
      try { window.sessionStorage.setItem(KEY, v); } catch (e) { /* storage blocked */ }
      if (v === '1') loadAds();
    })
    .catch(function () { /* unknown location: no ads */ });
})();
