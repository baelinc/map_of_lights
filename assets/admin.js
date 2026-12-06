/* Map of Lights — admin helpers (CSP-safe, no inline scripts) */
(function () {
  'use strict';

  // Confirm before destructive actions
  document.addEventListener('submit', function (e) {
    var msg = (e.submitter && e.submitter.getAttribute('data-confirm')) || (e.target.getAttribute && e.target.getAttribute('data-confirm'));
    if (msg && !window.confirm(msg)) e.preventDefault();
  });

  // Copy buttons: <button data-copy="inputId">
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-copy]');
    if (!b) return;
    var el = document.getElementById(b.getAttribute('data-copy'));
    if (!el) return;
    el.select();
    var done = function () { var o = b.innerHTML; b.innerHTML = '<i class="fa-solid fa-check"></i> Copied'; setTimeout(function () { b.innerHTML = o; }, 1500); };
    if (navigator.clipboard) navigator.clipboard.writeText(el.value).then(done); else { document.execCommand('copy'); done(); }
  });
  // close an open envelope menu when clicking elsewhere
  document.addEventListener('click', function (e) {
    document.querySelectorAll('details.menu[open]').forEach(function (d) { if (!d.contains(e.target)) d.removeAttribute('open'); });
  });

  // Map pin picker on the edit page
  var picker = document.getElementById('picker');
  if (picker && window.L) {
    var lat = parseFloat(picker.dataset.lat), lng = parseFloat(picker.dataset.lng);
    var has = picker.dataset.has === '1';
    var map = L.map(picker).setView([lat, lng], parseInt(picker.dataset.zoom, 10) || 5);
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
      maxZoom: 19, attribution: '&copy; OpenStreetMap contributors'
    }).addTo(map);
    var latI = document.getElementById('a-lat'), lngI = document.getElementById('a-lng');
    var pin = null;
    var place = function (la, ln, zoom) {
      latI.value = la.toFixed(6); lngI.value = ln.toFixed(6);
      if (!pin) {
        pin = L.marker([la, ln], { draggable: true }).addTo(map);
        pin.on('dragend', function () { var p = pin.getLatLng(); latI.value = p.lat.toFixed(6); lngI.value = p.lng.toFixed(6); });
      } else pin.setLatLng([la, ln]);
      if (zoom) map.setView([la, ln], zoom);
    };
    if (has) place(lat, lng);
    map.on('click', function (e) { place(e.latlng.lat, e.latlng.lng); });
    var syncFromInputs = function () {
      var a = parseFloat(latI.value), b = parseFloat(lngI.value);
      if (!isNaN(a) && !isNaN(b)) place(a, b, 17);
    };
    latI.addEventListener('change', syncFromInputs);
    lngI.addEventListener('change', syncFromInputs);

    var btn = document.getElementById('a-geocode'), st = document.getElementById('a-geo-status');
    btn.addEventListener('click', function () {
      var v = function (i) { return encodeURIComponent(document.getElementById(i).value); };
      if (!document.getElementById('a-address').value.trim()) { st.textContent = ' Enter an address first.'; return; }
      st.textContent = ' Searching…';
      fetch('../geocode.php?address=' + v('a-address') + '&city=' + v('a-city') + '&state=' + v('a-state') + '&zip=' + v('a-zip'))
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (!j.ok) { st.textContent = ' Not found. Click the map to place the pin yourself.'; return; }
          place(+j.lat, +j.lng, j.approx ? 16 : 18);
          st.textContent = j.approx ? ' Only the road/area was found. Drag the pin to the exact house.' : ' Found: ' + j.label;
        })
        .catch(function () { st.textContent = ' Lookup failed. Click the map to place the pin.'; });
    });
    setTimeout(function () { map.invalidateSize(); }, 200);
  }
})();
