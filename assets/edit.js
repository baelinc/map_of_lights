/* Owner edit page: address lookup + draggable pin */
(function () {
  'use strict';
  var $ = function (s) { return document.querySelector(s); };
  var hal = $('#f-hal');
  if (hal) hal.onchange = function () { $('#hal-notes').hidden = !hal.checked; };
  var box = $('#mini-map'), map = null, pin = null;
  function setPin(la, ln) { $('#f-lat').value = (+la).toFixed(6); $('#f-lng').value = (+ln).toFixed(6); }
  function show(la, ln, zoom) {
    box.hidden = false;
    if (!map) {
      map = L.map(box).setView([la, ln], zoom);
      L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' }).addTo(map);
      pin = L.marker([la, ln], { draggable: true }).addTo(map);
      pin.on('dragend', function () { var p = pin.getLatLng(); setPin(p.lat, p.lng); });
    } else { map.setView([la, ln], zoom); pin.setLatLng([la, ln]); }
    setTimeout(function () { map.invalidateSize(); }, 80);
  }
  if (box && box.dataset.lat !== '' && !box.hidden) show(+box.dataset.lat, +box.dataset.lng, 17);
  var btn = $('#btn-geocode'), st = $('#geo-status');
  if (btn) btn.onclick = function () {
    if (!$('#f-address').value.trim()) { st.textContent = ' Enter your street address first.'; return; }
    var qs = 'address=' + encodeURIComponent($('#f-address').value) + '&city=' + encodeURIComponent($('#f-city').value) +
      '&state=' + encodeURIComponent($('#f-state').value) + '&zip=' + encodeURIComponent($('#f-zip').value);
    st.textContent = ' Searching…';
    fetch('geocode.php?' + qs, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
      if (!j.ok) { st.textContent = " We couldn't find that address. Drag the pin on the map instead, or leave it and we'll place it for you."; return; }
      st.textContent = j.approx ? ' We found the road/area but not the exact house. Please drag the pin onto your home.' : ' Found: ' + j.label;
      setPin(j.lat, j.lng); show(+j.lat, +j.lng, j.approx ? 16 : 17);
    }).catch(function () { st.textContent = ' Lookup unavailable right now.'; });
  };
})();
