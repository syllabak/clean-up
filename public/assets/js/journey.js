/* Suivi du parcours client. Une seule fonction publique : CuTrack(étape, données).
   1) mesure interne (première partie, anonyme) : POST /api/journey ;
   2) pixel Meta et Google Analytics, via CuAds (défini par marketing.js, seulement après accord du visiteur). */
(function () {
  'use strict';
  var BASE = (document.querySelector('meta[name="base-path"]') || {}).content || '';
  var CSRF = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
  var sent = {};
  function post(step, serviceId) {
    if (!CSRF) return;
    var fd = new FormData(); fd.append('step', step); if (serviceId) fd.append('service', serviceId);
    try { fetch(BASE + '/api/journey', { method: 'POST', body: fd, headers: { 'X-CSRF-Token': CSRF }, keepalive: true, credentials: 'same-origin' }).catch(function () {}); } catch (e) { /* mesure facultative */ }
  }
  window.CuTrack = function (step, data) {
    data = data || {};
    if (!sent[step]) { sent[step] = 1; post(step, data.id); }                  // une étape par page vue
    if (window.CuAds && typeof window.CuAds.track === 'function') window.CuAds.track(step, data);
  };

  // Étapes déclarées dans le HTML : data-track="service_view" (au chargement), data-track-click="payment_click" (au clic).
  document.querySelectorAll('[data-track]').forEach(function (el) { window.CuTrack(el.dataset.track, { id: +el.dataset.service || 0, name: el.dataset.name || '' }); });
  document.addEventListener('click', function (e) {
    var t = e.target.closest && e.target.closest('[data-track-click]');
    if (t) window.CuTrack(t.dataset.trackClick, { id: +t.dataset.service || 0, name: t.dataset.name || '' });
    var a = e.target.closest && e.target.closest('a.wa-float, a[href^="tel:"], a[href*="wa.me/"]');
    if (a) window.CuTrack('whatsapp_click', { name: a.className.indexOf('wa-float') >= 0 ? 'bouton flottant' : 'lien' });
  });
})();
