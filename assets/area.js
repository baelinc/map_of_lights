(function () {
  var el = document.getElementById('area-map');
  if (!el || typeof L === 'undefined') return;
  var cfg = JSON.parse(el.getAttribute('data-map'));
  var map = L.map(el).setView([cfg.lat, cfg.lng], cfg.zoom);
  L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' }).addTo(map);

  var pts = (cfg.poly || []).map(function (p) { return [p[0], p[1]]; });
  var sel = {};                       // chosen county/parish FIPS codes
  (cfg.counties || []).forEach(function (f) { sel[f] = true; });
  var index = [], names = {}, shapes = {}, loadedStates = {}, countyLayer = L.layerGroup().addTo(map);
  var shape = L.polygon(pts, { color: '#2a9d8f', weight: 3, fillOpacity: .15 }).addTo(map);
  var line = L.polyline([], { color: '#2a9d8f', weight: 3, dashArray: '6 6' }).addTo(map);
  var handles = [], dots = [];
  var field = document.getElementById('poly-field'), cfield = document.getElementById('counties-field'), summary = document.getElementById('area-summary');
  var stateSel = document.getElementById('co-state'), filter = document.getElementById('co-filter'), list = document.getElementById('co-list'), chosen = document.getElementById('co-chosen');

  /* ---------- point-in-shape helpers (approximate; the real county check happens on the server) ---------- */
  function ringHas(r, lat, lng) {
    var ins = false;
    for (var i = 0, j = r.length - 1; i < r.length; j = i++) {
      var yi = r[i][0], xi = r[i][1], yj = r[j][0], xj = r[j][1];
      if (((yi > lat) !== (yj > lat)) && (lng < (xj - xi) * (lat - yi) / ((yj - yi) || 1e-12) + xi)) ins = !ins;
    }
    return ins;
  }
  function inCounty(fips, lat, lng) {
    var polys = shapes[fips]; if (!polys) return false;
    for (var p = 0; p < polys.length; p++) {            // each polygon: outer ring + holes (even-odd)
      var n = 0; polys[p].forEach(function (r) { if (ringHas(r, lat, lng)) n++; });
      if (n % 2 === 1) return true;
    }
    return false;
  }
  function inside(lat, lng) {
    if (pts.length >= 3 && ringHas(pts, lat, lng)) return true;
    return Object.keys(sel).some(function (f) { return inCounty(f, lat, lng); });
  }
  function haveArea() { return pts.length >= 3 || Object.keys(sel).length > 0; }

  /* ---------- drawn shape ---------- */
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

  /* ---------- summary + dots ---------- */
  function sync() {
    field.value = JSON.stringify(pts.map(function (p) { return [+p[0].toFixed(5), +p[1].toFixed(5)]; }));
    cfield.value = JSON.stringify(Object.keys(sel));
    dots.forEach(function (d) { map.removeLayer(d); }); dots = [];
    var out = [], have = haveArea(), nSel = Object.keys(sel).length;
    cfg.displays.forEach(function (d) {
      var o = have && !inside(d.lat, d.lng);
      if (o) out.push(d.n);
      dots.push(L.circleMarker([d.lat, d.lng], { radius: 5, weight: 1, color: '#333', fillColor: o ? '#f4811f' : '#2e7d32', fillOpacity: .9 }).bindTooltip(d.n + (o ? ' (outside)' : '')).addTo(map));
    });
    if (cfg.test) dots.push(L.marker([cfg.test.lat, cfg.test.lng]).bindTooltip('Tested address: ' + cfg.test.res).addTo(map));
    var bits = [];
    if (nSel) bits.push(nSel + ' count' + (nSel === 1 ? 'y/parish' : 'ies/parishes') + ' chosen');
    if (pts.length >= 3) bits.push(pts.length + ' corner points in the drawn shape');
    else if (pts.length) bits.push(pts.length + ' point(s) so far, you need at least 3 for a shape');
    var txt = bits.length ? bits.join(', ') + '. ' : 'Nothing chosen yet. ';
    if (have && cfg.displays.length) txt += out.length ? out.length + ' of ' + cfg.displays.length + ' existing displays look outside (orange, approximate near edges): ' + out.slice(0, 8).join(', ') + (out.length > 8 ? '…' : '') : 'All ' + cfg.displays.length + ' existing displays look inside.';
    summary.textContent = txt;
  }

  /* ---------- counties / parishes ---------- */
  function stateOf(fips) { return fips.slice(0, 2); }
  function labelFor(s, c) { return c[1] + (s.a === 'LA' ? ' Parish' : (s.a === 'AK' || s.a === 'PR' || s.a === 'DC') ? '' : ' County'); }
  function loadShapes(st, cb) {
    if (loadedStates[st]) return cb();
    fetch('area.php?data=shape&shape=' + st, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
      Object.keys(j).forEach(function (k) { shapes[k] = j[k]; }); loadedStates[st] = true; cb();
    }).catch(function () { cb(); });
  }
  function drawCounties(refit) {
    countyLayer.clearLayers();
    var keys = Object.keys(sel), sts = {};
    keys.forEach(function (f) { sts[stateOf(f)] = true; });
    var need = Object.keys(sts).filter(function (s) { return !loadedStates[s]; }), left = need.length;
    function paint() {
      var grp = [];
      keys.forEach(function (f) {
        if (!shapes[f]) return;
        var lay = L.polygon(shapes[f], { color: '#e76f51', weight: 2, fillOpacity: .22 }).bindTooltip(names[f] || f);
        countyLayer.addLayer(lay); grp.push(lay);
      });
      if (refit && grp.length) map.fitBounds(L.featureGroup(grp).getBounds().pad(0.2));
      sync();
    }
    if (!left) return paint();
    need.forEach(function (s) { loadShapes(s, function () { if (--left === 0) paint(); }); });
  }
  function renderChosen() {
    var keys = Object.keys(sel).sort();
    chosen.innerHTML = '';
    if (!keys.length) { chosen.innerHTML = '<span class="muted">No counties or parishes chosen.</span>'; return; }
    keys.forEach(function (f) {
      var b = document.createElement('button'); b.type = 'button'; b.className = 'btn sm ghost'; b.style.margin = '2px';
      b.textContent = (names[f] || f) + ' ×'; b.title = 'Remove';
      b.onclick = function () { delete sel[f]; renderChosen(); renderList(); drawCounties(false); };
      chosen.appendChild(b);
    });
  }
  function currentState() { return index.filter(function (s) { return s.f === stateSel.value; })[0]; }
  function renderList() {
    var s = currentState(); list.innerHTML = '';
    if (!s) { list.innerHTML = '<span class="muted">Choose a state first.</span>'; return; }
    var q = filter.value.trim().toLowerCase();
    s.c.forEach(function (c) {
      var label = labelFor(s, c); if (q && label.toLowerCase().indexOf(q) === -1) return;
      var l = document.createElement('label'); l.style.cssText = 'display:flex;gap:6px;align-items:center;margin:0;font-weight:400';
      var cb = document.createElement('input'); cb.type = 'checkbox'; cb.style.width = 'auto'; cb.checked = !!sel[c[0]];
      cb.onchange = function () { if (cb.checked) sel[c[0]] = true; else delete sel[c[0]]; renderChosen(); drawCounties(cb.checked); };
      l.appendChild(cb); l.appendChild(document.createTextNode(label)); list.appendChild(l);
    });
  }
  function bulk(on) {
    var s = currentState(); if (!s) return;
    s.c.forEach(function (c) { if (on) sel[c[0]] = true; else delete sel[c[0]]; });
    renderChosen(); renderList(); drawCounties(on);
  }
  function listFail(why) {
    stateSel.innerHTML = '<option value="">Could not load the list</option>';
    list.innerHTML = '<span class="muted">The county list could not be loaded (' + why + '). Try reloading the page with Ctrl+F5 (Cmd+Shift+R on a Mac). If it keeps happening, the folder <code>includes/counties</code> may be missing from the server.</span>';
  }
  fetch('area.php?data=index', { credentials: 'same-origin' }).then(function (r) {
    if (!r.ok) throw new Error('server answered ' + r.status);
    return r.json();
  }).then(function (j) {
    if (!Array.isArray(j) || !j.length) throw new Error('the list file is empty or missing');
    index = j;
    index.forEach(function (s) { s.c.forEach(function (c) { names[c[0]] = labelFor(s, c) + ', ' + s.a; }); });
    stateSel.innerHTML = '<option value="">— choose a state —</option>' + index.map(function (s) { return '<option value="' + s.f + '">' + s.n + '</option>'; }).join('');
    var first = Object.keys(sel)[0]; if (first) stateSel.value = stateOf(first);
    renderChosen(); renderList(); drawCounties(Object.keys(sel).length > 0 && pts.length < 3);
  }).catch(function (err) { listFail(err && err.message ? err.message : 'unknown problem'); });
  stateSel.onchange = function () { filter.value = ''; renderList(); };
  filter.oninput = renderList;
  document.getElementById('co-all').onclick = function () { bulk(true); };
  document.getElementById('co-none').onclick = function () { bulk(false); };

  /* ---------- map buttons ---------- */
  map.on('click', function (e) { pts.push([e.latlng.lat, e.latlng.lng]); redraw(false); });
  document.getElementById('area-undo').onclick = function () { pts.pop(); redraw(false); };
  document.getElementById('area-clear').onclick = function () { if (!pts.length || confirm('Clear the whole shape?')) { pts = []; redraw(false); } };
  document.getElementById('area-starter').onclick = function () {
    if (pts.length && !confirm('Replace your shape with the Southwest Louisiana starter shape?')) return;
    pts = cfg.starter.map(function (p) { return [p[0], p[1]]; }); redraw(true);
  };
  redraw(pts.length >= 3);
})();
