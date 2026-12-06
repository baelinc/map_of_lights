(function () {
  var el = document.getElementById('area-map');
  if (!el || typeof L === 'undefined') return;
  var cfg = JSON.parse(el.getAttribute('data-map'));
  var map = L.map(el).setView([cfg.lat, cfg.lng], cfg.zoom);
  L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' }).addTo(map);

  var pts = (cfg.poly || []).map(function (p) { return [p[0], p[1]]; });
  var shape = L.polygon(pts, { color: '#2a9d8f', weight: 3, fillOpacity: .15 }).addTo(map);
  var line = L.polyline([], { color: '#2a9d8f', weight: 3, dashArray: '6 6' }).addTo(map);
  var handles = [], dots = [];
  var field = document.getElementById('poly-field'), summary = document.getElementById('area-summary');

  function inside(lat, lng) {
    var ins = false;
    for (var i = 0, j = pts.length - 1; i < pts.length; j = i++) {
      var yi = pts[i][0], xi = pts[i][1], yj = pts[j][0], xj = pts[j][1];
      if (((yi > lat) !== (yj > lat)) && (lng < (xj - xi) * (lat - yi) / ((yj - yi) || 1e-12) + xi)) ins = !ins;
    }
    return ins;
  }
  function redraw(refit) {
    handles.forEach(function (h) { map.removeLayer(h); }); handles = [];
    shape.setLatLngs(pts.length >= 3 ? pts : []);
    line.setLatLngs(pts.length && pts.length < 3 ? pts : []);
    pts.forEach(function (p, i) {
      var h = L.marker(p, { draggable: true, icon: L.divIcon({ className: '', html: '<div style="width:16px;height:16px;border-radius:50%;background:#fff;border:3px solid #2a9d8f;box-shadow:0 1px 4px #0006"></div>', iconSize: [16, 16] }) }).addTo(map);
      h.on('drag', function () { var ll = h.getLatLng(); pts[i] = [ll.lat, ll.lng]; shape.setLatLngs(pts.length >= 3 ? pts : []); });
      h.on('dragend', function () { sync(); });
      h.on('click', function (e) { L.DomEvent.stopPropagation(e); });
      handles.push(h);
    });
    if (refit && pts.length >= 3) map.fitBounds(shape.getBounds().pad(0.15));
    sync();
  }
  function sync() {
    field.value = JSON.stringify(pts.map(function (p) { return [+p[0].toFixed(5), +p[1].toFixed(5)]; }));
    dots.forEach(function (d) { map.removeLayer(d); }); dots = [];
    var out = [], have = pts.length >= 3;
    cfg.displays.forEach(function (d) {
      var o = have && !inside(d.lat, d.lng);
      if (o) out.push(d.n);
      dots.push(L.circleMarker([d.lat, d.lng], { radius: 5, weight: 1, color: '#333', fillColor: o ? '#f4811f' : '#2e7d32', fillOpacity: .9 }).bindTooltip(d.n + (o ? ' (outside)' : '')).addTo(map));
    });
    if (cfg.test) {
      dots.push(L.marker([cfg.test.lat, cfg.test.lng]).bindTooltip('Tested address: ' + cfg.test.res).addTo(map));
    }
    summary.textContent = !pts.length ? 'No shape yet. Click the map to start.' :
      pts.length < 3 ? pts.length + ' point(s). You need at least 3.' :
      pts.length + ' corner points. ' + (cfg.displays.length ? (out.length ? out.length + ' of ' + cfg.displays.length + ' existing displays are outside (orange): ' + out.slice(0, 8).join(', ') + (out.length > 8 ? '…' : '') : 'All ' + cfg.displays.length + ' existing displays are inside.') : '');
  }
  map.on('click', function (e) { pts.push([e.latlng.lat, e.latlng.lng]); redraw(false); });
  document.getElementById('area-undo').onclick = function () { pts.pop(); redraw(false); };
  document.getElementById('area-clear').onclick = function () { if (!pts.length || confirm('Clear the whole shape?')) { pts = []; redraw(false); } };
  document.getElementById('area-starter').onclick = function () {
    if (pts.length && !confirm('Replace your shape with the Southwest Louisiana starter shape?')) return;
    pts = cfg.starter.map(function (p) { return [p[0], p[1]]; }); redraw(true);
  };
  redraw(pts.length >= 3);
})();
