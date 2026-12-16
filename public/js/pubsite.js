// The "Find us" map on a pub's website (craic.online/{slug}). Leaflet is loaded just before this file.
(function () {
  var el = document.getElementById('ps-map');
  if (!el || !window.L) return;
  var lat = parseFloat(el.dataset.lat), lon = parseFloat(el.dataset.lon);
  if (!isFinite(lat) || !isFinite(lon)) { el.remove(); return; }
  var map = L.map(el, { scrollWheelZoom: false, attributionControl: true }).setView([lat, lon], 16);
  L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 19, attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
  }).addTo(map);
  var main = getComputedStyle(document.body).getPropertyValue('--ps-main').trim() || '#0b3d2e';
  L.circleMarker([lat, lon], { radius: 10, color: '#fff', weight: 3, fillColor: main, fillOpacity: 1 })
    .addTo(map).bindTooltip(el.dataset.name || '');
})();
