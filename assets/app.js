/* Map of Lights — public app */
(function () {
  'use strict';

  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var boot = JSON.parse($('#boot').textContent);

  /* ---- privacy-friendly stats: no cookies, no personal data; respects Do Not Track ---- */
  var trackOff = (navigator.doNotTrack === '1' || window.doNotTrack === '1' || navigator.globalPrivacyControl === true);
  // "returning" = this browser has visited on an earlier day. Only a yes/no goes to the server, never an ID.
  var trackReturning = false;
  try {
    var visitDay = new Date().toISOString().slice(0, 10), firstDay = localStorage.getItem('mol_first');
    if (!firstDay) localStorage.setItem('mol_first', visitDay); else trackReturning = firstDay !== visitDay;
  } catch (e) { trackReturning = false; }
  var trackSrc = '';
  try {
    trackSrc = new URLSearchParams(location.search).get('utm_source') || '';
    if (!trackSrc && document.referrer) trackSrc = new URL(document.referrer).hostname;
  } catch (e) { trackSrc = ''; }
  function track(t, d) {
    if (trackOff) return;
    try {
      var body = JSON.stringify({ t: t, d: d || 0, s: trackSrc, r: trackReturning ? 1 : 0 });
      if (navigator.sendBeacon) navigator.sendBeacon('track.php', new Blob([body], { type: 'text/plain' }));
      else fetch('track.php', { method: 'POST', body: body, keepalive: true });
    } catch (e) { /* never break the page for stats */ }
  }
  track('view');
  document.addEventListener('click', function (ev) {
    var a = ev.target.closest && ev.target.closest('#view-detail a[href]');
    if (!a) return;
    var m = location.search.match(/[?&]d=(\d+)/), id = m ? parseInt(m[1], 10) : 0;
    var href = a.getAttribute('href') || '';
    var t = a.classList.contains('rf') ? 'interactive' : a.classList.contains('vid') ? 'video' : /^tel:/i.test(href) ? 'call' : /google\.com\/maps|maps\.apple\.com/.test(href) ? 'directions' : a.classList.contains('soc') ? 'social' : /donate|heart|hand-holding/.test(a.innerHTML) ? 'donate' : 'website';
    track(t, id);
  });
  var esc = function (s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  };
  var safeUrl = function (u) { return /^https?:\/\//i.test(u || '') ? u : ''; };
  var store = {
    get: function (k, d) { try { var v = localStorage.getItem(k); return v === null ? d : v; } catch (e) { return d; } },
    set: function (k, v) { try { localStorage.setItem(k, v); } catch (e) { /* private mode */ } }
  };

  /* ---------------- State ---------------- */
  var DATA = { categories: [], displays: [] };
  var catById = {};
  var markers = {};            // id -> Leaflet marker
  var userLoc = null;          // {lat,lng}
  var selectedId = null;
  var filters = { q: '', cats: [], halloween: false, on: false, free: false, sort: 'featured' };
  var tour = [];
  try { tour = JSON.parse(store.get('mol_tour', '[]')) || []; } catch (e) { tour = []; }

  var SOCIALS = {
    website:   { icon: 'fa-solid fa-globe',          label: 'Website',   color: '#2a9d8f' },
    facebook:  { icon: 'fa-brands fa-facebook-f',    label: 'Facebook',  color: '#1877f2' },
    instagram: { icon: 'fa-brands fa-instagram',     label: 'Instagram', color: '#e1306c' },
    tiktok:    { icon: 'fa-brands fa-tiktok',        label: 'TikTok',    color: '#111111' },
    youtube:   { icon: 'fa-brands fa-youtube',       label: 'YouTube',   color: '#ff0000' },
    x:         { icon: 'fa-brands fa-x-twitter',     label: 'X',         color: '#000000' },
    other:     { icon: 'fa-solid fa-link',           label: 'More',      color: '#7c3aed' }
  };

  /* ---------------- Theme ---------------- */
  var theme = store.get('mol_theme', 'dark');
  function applyTheme(t) {
    theme = t;
    document.documentElement.setAttribute('data-theme', t);
    store.set('mol_theme', t);
    if (typeof setTiles === 'function') setTiles();
  }

  /* ---------------- Decorations: bulbs, countdown, snow ---------------- */
  function buildBulbs() {
    var wrap = $('#bulbs');
    wrap.innerHTML = '';
    var colors = ['#ff4d6d', '#ffd166', '#2ecc71', '#4cc9f0', '#ff9f1c', '#b388ff'];
    var n = Math.ceil(window.innerWidth / 34);
    for (var i = 0; i < n; i++) {
      var b = document.createElement('i');
      b.style.setProperty('--b', colors[i % colors.length]);
      b.style.setProperty('--d', (1.2 + Math.random() * 1.8).toFixed(2) + 's');
      b.style.setProperty('--delay', (-Math.random() * 3).toFixed(2) + 's');
      wrap.appendChild(b);
    }
  }

  function countdown() {
    var el = $('#countdown');
    var now = new Date();
    var y = now.getFullYear();
    var xmas = new Date(y, 11, 25);
    var today = new Date(y, now.getMonth(), now.getDate());
    var days = Math.round((xmas - today) / 86400000);
    if (days > 1) el.textContent = '🎁 ' + days + ' days until Christmas';
    else if (days === 1) el.textContent = '🎅 Christmas Eve is tomorrow… er, today! Almost there';
    else if (days === 0) el.textContent = '🎄 Merry Christmas!';
    else {
      var next = Math.round((new Date(y + 1, 11, 25) - today) / 86400000);
      el.textContent = now.getMonth() === 11 ? '✨ Happy Holidays!' : '🎁 ' + next + ' days until Christmas';
    }
  }

  var snowOn = false, snowRAF = 0;
  function snow(on) {
    snowOn = on;
    $('#btn-snow').setAttribute('aria-pressed', on ? 'true' : 'false');
    store.set('mol_snow', on ? '1' : '0');
    var c = $('#snow'), ctx = c.getContext('2d');
    cancelAnimationFrame(snowRAF);
    if (!on) { ctx.clearRect(0, 0, c.width, c.height); return; }
    var W, H, flakes = [];
    function size() { W = c.width = window.innerWidth; H = c.height = window.innerHeight; }
    size();
    window.addEventListener('resize', size);
    var count = Math.min(110, Math.floor(window.innerWidth / 12));
    for (var i = 0; i < count; i++) flakes.push({ x: Math.random() * W, y: Math.random() * H, r: Math.random() * 2.6 + 0.8, s: Math.random() * 0.8 + 0.4, d: Math.random() * Math.PI * 2 });
    (function tick() {
      if (!snowOn) return;
      ctx.clearRect(0, 0, W, H);
      ctx.fillStyle = 'rgba(255,255,255,.85)';
      ctx.beginPath();
      for (var j = 0; j < flakes.length; j++) {
        var f = flakes[j];
        f.d += 0.01; f.y += f.s; f.x += Math.sin(f.d) * 0.5;
        if (f.y > H + 5) { f.y = -5; f.x = Math.random() * W; }
        ctx.moveTo(f.x, f.y);
        ctx.arc(f.x, f.y, f.r, 0, Math.PI * 2);
      }
      ctx.fill();
      snowRAF = requestAnimationFrame(tick);
    })();
  }

  /* ---------------- Map ---------------- */
  var map = L.map('map', { zoomControl: false, zoomSnap: 0.5 }).setView([boot.lat, boot.lng], boot.zoom);
  L.control.zoom({ position: 'bottomright' }).addTo(map);
  var tileLayer = null;
  var TILES = {
    dark:  'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
    light: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png'
  };
  function setTiles() {
    if (tileLayer) map.removeLayer(tileLayer);
    tileLayer = L.tileLayer(TILES[theme === 'light' ? 'light' : 'dark'], {
      maxZoom: 19,
      attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
    }).addTo(map);
  }
  setTiles();

  var cluster = L.markerClusterGroup({
    showCoverageOnHover: false, maxClusterRadius: 48, spiderfyOnMaxZoom: true,
    iconCreateFunction: function (c) {
      var n = c.getChildCount();
      var cls = n < 10 ? '' : n < 30 ? ' m' : ' l';
      return L.divIcon({ html: '<div class="cluster' + cls + '">' + n + '</div>', className: 'pin', iconSize: [46, 46] });
    }
  });
  map.addLayer(cluster);
  var tourLine = L.polyline([], { color: '#ffd166', weight: 4, opacity: 0.85, dashArray: '2 10', lineCap: 'round' });
  var meMarker = null;

  function firstCat(d) { return d.cats.length ? catById[d.cats[0]] : null; }

  function iconFor(d, sel) {
    var c = firstCat(d);
    var color = c ? c.color : '#ffd166';
    var emoji = c ? c.emoji : '🎄';
    var size = d.featured ? 46 : 40;
    return L.divIcon({
      className: 'pin',
      html: '<div class="pin-body' + (d.featured ? ' featured' : '') + (sel ? ' sel' : '') + '" style="--c:' + esc(color) + '"><span>' + esc(emoji) + '</span></div>',
      iconSize: [size, size + 6], iconAnchor: [size / 2, size + 4], tooltipAnchor: [0, -size]
    });
  }

  /* ---------------- Helpers ---------------- */
  function todayStr() {
    var n = new Date();
    return n.getFullYear() + '-' + ('0' + (n.getMonth() + 1)).slice(-2) + '-' + ('0' + n.getDate()).slice(-2);
  }
  function isOn(d) {
    if (!d.start && !d.end) return false;
    var t = todayStr();
    return (!d.start || t >= d.start) && (!d.end || t <= d.end);
  }
  function fmtDate(s) {
    if (!s) return '';
    var p = s.split('-');
    return new Date(+p[0], +p[1] - 1, +p[2]).toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
  }
  function miles(a, b) {
    var R = 3958.8, rad = Math.PI / 180;
    var dLat = (b.lat - a.lat) * rad, dLng = (b.lng - a.lng) * rad;
    var h = Math.sin(dLat / 2) * Math.sin(dLat / 2) + Math.cos(a.lat * rad) * Math.cos(b.lat * rad) * Math.sin(dLng / 2) * Math.sin(dLng / 2);
    return 2 * R * Math.asin(Math.sqrt(h));
  }
  function dist(d) { return userLoc ? miles(userLoc, d) : null; }
  function fullAddr(d) { return [d.address, [d.city, d.state].filter(Boolean).join(', '), d.zip].filter(Boolean).join(' '); }
  function byId(id) { return DATA.displays.filter(function (d) { return d.id === id; })[0]; }
  function catEmojis(d) { return d.cats.map(function (i) { return catById[i] ? catById[i].emoji : ''; }).join(' ') + (d.halloween ? ' 🎃' : ''); }

  /* ---------------- Filtering + list ---------------- */
  function matches(d) {
    if (filters.q) {
      var hay = (d.name + ' ' + d.address + ' ' + d.city + ' ' + d.description + ' ' + d.other + ' ' + d.hnotes).toLowerCase();
      var parts = filters.q.toLowerCase().split(/\s+/).filter(Boolean);
      for (var i = 0; i < parts.length; i++) if (hay.indexOf(parts[i]) === -1) return false;
    }
    if (filters.cats.length) {
      var any = filters.cats.some(function (c) { return d.cats.indexOf(c) !== -1; });
      if (!any) return false;
    }
    if (filters.halloween && !d.halloween) return false;
    if (filters.on && !isOn(d)) return false;
    if (filters.free && !/free/i.test(d.admission)) return false;
    return true;
  }

  function sorted(list) {
    var l = list.slice();
    if (filters.sort === 'name') l.sort(function (a, b) { return a.name.localeCompare(b.name); });
    else if (filters.sort === 'new') l.sort(function (a, b) { return b.id - a.id; });
    else if (filters.sort === 'loved') l.sort(function (a, b) { return (b.votes || 0) - (a.votes || 0) || a.name.localeCompare(b.name); });
    else if (filters.sort === 'near' && userLoc) l.sort(function (a, b) { return dist(a) - dist(b); });
    else l.sort(function (a, b) { return (b.featured - a.featured) || a.name.localeCompare(b.name); });
    return l;
  }

  function tipHtml(d) {
    var c = firstCat(d);
    var img = d.photo || d.logo;
    var thumb = img ? '<img class="tip-img' + (d.photo ? '' : ' logo') + '" src="' + esc(img) + '" alt="">' : '';
    var cats = d.cats.map(function (i) { return catById[i] ? catById[i].emoji + ' ' + esc(catById[i].label) : ''; }).filter(Boolean).join(' · ');
    if (d.halloween) cats += (cats ? ' · ' : '') + '🎃 Halloween too';
    var desc = (d.description || '').replace(/\s+/g, ' ').trim();
    if (desc.length > 110) desc = desc.slice(0, 107).replace(/\s+\S*$/, '') + '…';
    var rows = '';
    if (d.hours) rows += '<div class="tip-row"><i class="fa-regular fa-clock"></i> ' + esc(d.hours) + '</div>';
    if (d.admission) rows += '<div class="tip-row"><i class="fa-solid fa-ticket"></i> ' + esc(d.admission) + '</div>';
    return thumb + '<div class="tip-body"><div class="tip-name">' + (isOn(d) ? '<span class="dot-on"></span>' : '') + esc(d.name) + '</div>' +
      '<div class="tip-sub">' + esc([d.address, d.city].filter(Boolean).join(', ')) + '</div>' +
      (cats ? '<div class="tip-cats">' + cats + '</div>' : '') + rows +
      (desc ? '<div class="tip-desc">' + esc(desc) + '</div>' : '') +
      '<div class="tip-more">Click for details →</div></div>';
  }

  function cardHtml(d, opts) {
    opts = opts || {};
    var c = firstCat(d);
    var av = d.logo ? '<img src="' + esc(d.logo) + '" alt="" loading="lazy">' : esc(c ? c.emoji : '🎄');
    var dm = dist(d);
    var sub = [d.address, d.city].filter(Boolean).join(', ');
    var left = opts.num ? '<div class="num">' + opts.num + '</div>' : '<div class="avatar" style="--c:' + esc(c ? c.color : '#ffd166') + '">' + av + '</div>';
    return '<div class="card' + (d.featured ? ' featured' : '') + (d.id === selectedId ? ' active' : '') + '" data-id="' + d.id + '" tabindex="0" role="button">' +
      left +
      '<div><h3>' + (isOn(d) ? '<span class="dot-on" title="Lights are on"></span>' : '') + esc(d.name) + '</h3>' +
      '<div class="sub">' + esc(sub) + '</div>' +
      '<div class="emo">' + esc(catEmojis(d)) + '</div>' +
      (dm != null ? '<div class="dist">' + dm.toFixed(1) + ' mi away</div>' : '') + '</div>' +
      '<button class="heart ' + (tour.indexOf(d.id) !== -1 ? 'on' : '') + '" data-heart="' + d.id + '" title="Add to My Tour" aria-label="Toggle My Tour">' +
      '<i class="' + (tour.indexOf(d.id) !== -1 ? 'fa-solid' : 'fa-regular') + ' fa-heart"></i></button></div>';
  }

  function render() {
    var list = sorted(DATA.displays.filter(matches));
    $('#list').innerHTML = list.map(function (d) { return cardHtml(d); }).join('');
    $('#empty').hidden = list.length > 0;
    $('#result-count').textContent = list.length + (list.length === 1 ? ' display' : ' displays');
    $('#count-pill').textContent = DATA.displays.length;
    cluster.clearLayers();
    cluster.addLayers(list.map(function (d) { return markers[d.id]; }));
    var active = filters.q || filters.cats.length || filters.halloween || filters.on || filters.free;
    $('#btn-clear').hidden = !active;
    $$('#chips .chip').forEach(function (b) { b.classList.toggle('on', filters.cats.indexOf(+b.dataset.cat) !== -1); });
    $('#f-halloween').classList.toggle('on', filters.halloween);
    $('#f-on').classList.toggle('on', filters.on);
    $('#f-free').classList.toggle('on', filters.free);
    return list;
  }

  function clearFilters() {
    filters.q = ''; filters.cats = []; filters.halloween = filters.on = filters.free = false;
    $('#q').value = '';
    render();
  }

  /* ---------------- Detail view ---------------- */
  function directionsUrl(d) { return 'https://www.google.com/maps/dir/?api=1&destination=' + d.lat + ',' + d.lng; }

  function detailHtml(d) {
    var cats = d.cats.map(function (i) {
      var c = catById[i]; return c ? '<span class="badge" style="--c:' + esc(c.color) + '">' + esc(c.emoji) + ' ' + esc(c.label) + '</span>' : '';
    }).join('');
    var badges = cats;
    badges += d.halloween ? '<span class="badge hal">🎃 Also decorates for Halloween</span>' : '<span class="badge" style="--c:#2ecc71">🎄 Christmas-only</span>';
    if (isOn(d)) badges += '<span class="badge on">🔆 Lights on now</span>';
    if (d.accessible) badges += '<span class="badge" style="--c:#4cc9f0">♿ Accessible</span>';
    if (d.other) badges += '<span class="badge" style="--c:#b388ff">🎉 Also: ' + esc(d.other) + '</span>';

    var info = '';
    info += '<li><i class="fa-solid fa-location-dot"></i><span>' + esc(fullAddr(d)) + '</span></li>';
    if (d.hours) info += '<li><i class="fa-regular fa-clock"></i><span>' + esc(d.hours) + '</span></li>';
    if (d.start || d.end) info += '<li><i class="fa-regular fa-calendar"></i><span>' + (d.start ? fmtDate(d.start) : 'Now') + ' – ' + (d.end ? fmtDate(d.end) : 'New Year') + '</span></li>';
    if (d.station) info += '<li><i class="fa-solid fa-radio"></i><span>Tune in: <b>' + esc(d.station) + '</b></span></li>';
    if (d.admission) info += '<li><i class="fa-solid fa-ticket"></i><span>' + esc(d.admission) + '</span></li>';
    if (d.parking) info += '<li><i class="fa-solid fa-square-parking"></i><span>' + esc(d.parking) + '</span></li>';
    if (d.halloween && d.hnotes) info += '<li><i class="fa-solid fa-ghost"></i><span>' + esc(d.hnotes) + '</span></li>';
    var dm = dist(d);
    if (dm != null) info += '<li><i class="fa-solid fa-person-walking"></i><span>' + dm.toFixed(1) + ' miles from you</span></li>';

    var socials = Object.keys(SOCIALS).map(function (k) {
      var u = safeUrl(d.links && d.links[k]);
      return u ? '<a class="soc" style="--c:' + SOCIALS[k].color + '" href="' + esc(u) + '" target="_blank" rel="noopener noreferrer" title="' + SOCIALS[k].label + '" aria-label="' + SOCIALS[k].label + '"><i class="' + SOCIALS[k].icon + '"></i></a>' : '';
    }).join('');

    var inTour = tour.indexOf(d.id) !== -1;
    var photos = [d.photo].concat(d.gallery || []).filter(Boolean);
    var logo = d.logo ? '<img src="' + esc(d.logo) + '" alt="' + esc(d.name) + ' logo">' : esc(firstCat(d) ? firstCat(d).emoji : '🎄');
    return '<button class="btn small back" id="d-back" type="button"><i class="fa-solid fa-arrow-left"></i> All displays</button>' +
      '<div class="d-hero">' + (photos[0] ? '<img class="d-photo" src="' + esc(photos[0]) + '" alt="Photo of ' + esc(d.name) + '">' : '') +
      '<div class="d-top"><div class="d-logo">' + logo + '</div><div><h2>' + esc(d.name) + '</h2><div class="muted">' + esc([d.city, d.state].filter(Boolean).join(', ')) + '</div></div></div></div>' +
      (photos.length > 1 ? '<div class="d-thumbs">' + photos.map(function (p, i) { return '<button type="button" class="d-thumb' + (i === 0 ? ' on' : '') + '" data-src="' + esc(p) + '" aria-label="Show photo ' + (i + 1) + '"><img src="' + esc(p) + '" alt=""></button>'; }).join('') + '</div>' : '') +
      '<div class="badges">' + badges + '</div>' +
      (d.description ? '<p class="d-desc">' + esc(d.description) + '</p>' : '') +
      '<ul class="info">' + info + '</ul>' +
      (socials ? '<div class="socials">' + socials + '</div>' : '') +
      '<div class="actions">' +
      '<a class="btn primary" target="_blank" rel="noopener" href="' + esc(directionsUrl(d)) + '"><i class="fa-solid fa-diamond-turn-right"></i> Directions</a>' +
      (safeUrl(d.rf) ? '<a class="btn show rf" target="_blank" rel="noopener noreferrer" href="' + esc(d.rf) + '"><i class="fa-solid fa-hand-pointer"></i> Pick the songs <small>(Remote Falcon)</small></a>' : '') +
      (safeUrl(d.pm) ? '<a class="btn show rf" target="_blank" rel="noopener noreferrer" href="' + esc(d.pm) + '"><i class="fa-solid fa-headphones"></i> Listen on your phone <small>(PulseMesh)</small></a>' : '') +
      (safeUrl(d.video) ? '<a class="btn vid" target="_blank" rel="noopener noreferrer" href="' + esc(d.video) + '"><i class="fa-solid fa-circle-play"></i> Watch the show</a>' : '') +
      '<a class="btn" target="_blank" rel="noopener" href="https://maps.apple.com/?daddr=' + d.lat + ',' + d.lng + '"><i class="fa-brands fa-apple"></i> Apple Maps</a>' +
      (DATA.voting ? '<button class="btn' + (voted.indexOf(d.id) !== -1 ? ' primary' : '') + '" id="d-vote" type="button" title="Vote for your favorite display"><i class="' + (voted.indexOf(d.id) !== -1 ? 'fa-solid' : 'fa-regular') + ' fa-star"></i> ' + (voted.indexOf(d.id) !== -1 ? 'Voted' : 'Vote') + (d.votes ? ' · ' + d.votes : '') + '</button>' : '') +
      '<button class="btn" id="d-tour" type="button"><i class="' + (inTour ? 'fa-solid' : 'fa-regular') + ' fa-heart"></i> ' + (inTour ? 'In My Tour' : 'Add to My Tour') + '</button>' +
      '<button class="btn ghost" id="d-share" type="button"><i class="fa-solid fa-share-nodes"></i> Share</button>' +
      (safeUrl(d.donate) ? '<a class="btn" target="_blank" rel="noopener noreferrer" href="' + esc(d.donate) + '"><i class="fa-solid fa-hand-holding-heart"></i> Donate</a>' : '') +
      '</div>';
  }

  function openDetail(id, fly) {
    var d = byId(id);
    if (!d) return;
    setSelected(id);
    track('open', id);
    showView('detail');
    var v = $('#view-detail');
    v.innerHTML = detailHtml(d);
    v.scrollTop = 0;
    if (fly !== false) map.flyTo([d.lat, d.lng], Math.max(map.getZoom(), 15), { duration: 0.8 });
    try { history.replaceState(null, '', '?d=' + id); } catch (e) { /* ignore */ }
    if (window.innerWidth <= 880) $('#panel').scrollIntoView({ behavior: 'smooth', block: 'start' });
    $('#d-back').onclick = closeDetail;
    $('#d-tour').onclick = function () { toggleTour(id); v.innerHTML = detailHtml(d); bindDetail(d); $('#d-back').onclick = closeDetail; };
    bindDetail(d);
  }
  var pageStart = Date.now();
  var voted = [];
  try { voted = JSON.parse(store.get('mol_voted_' + new Date().getFullYear(), '[]')) || []; } catch (e) { voted = []; }
  function castVote(d) {
    var btn = $('#d-vote'); if (!btn || btn.disabled) return;
    var undo = voted.indexOf(d.id) !== -1;
    btn.disabled = true;
    // the server ignores votes in the first few seconds after a page loads (bot protection), so wait quietly if needed
    var wait = Math.max(0, 7500 - (Date.now() - pageStart));
    if (wait) btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Counting…';
    setTimeout(function () { sendVote(d, undo, btn); }, wait);
  }
  function sendVote(d, undo, btn) {
    fetch('vote.php', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': boot.csrf }, body: JSON.stringify({ d: d.id, a: undo ? 'unvote' : 'vote', ft: boot.ft }) })
      .then(function (r) { return r.json().then(function (j) { return { s: r.status, j: j }; }); })
      .then(function (x) {
        if (x.j && x.j.ok) {
          d.votes = x.j.count;
          if (x.j.voted) { if (voted.indexOf(d.id) === -1) voted.push(d.id); } else voted = voted.filter(function (v) { return v !== d.id; });
          store.set('mol_voted_' + new Date().getFullYear(), JSON.stringify(voted));
          $('#view-detail').innerHTML = detailHtml(d); bindDetail(d); $('#d-back').onclick = closeDetail;
        } else {
          btn.disabled = false;
          alert((x.j && x.j.msg) || 'Sorry, your vote could not be counted. Please try again.');
        }
      }).catch(function () { btn.disabled = false; alert('Sorry, your vote could not be counted. Please try again.'); });
  }
  function bindDetail(d) {
    $$('#view-detail .d-thumb').forEach(function (t) {
      t.onclick = function () {
        var hero = $('#view-detail .d-photo'); if (hero) hero.src = t.getAttribute('data-src');
        $$('#view-detail .d-thumb').forEach(function (x) { x.classList.toggle('on', x === t); });
      };
    });
    var vb = $('#d-vote'); if (vb) vb.onclick = function () { castVote(d); };
    var s = $('#d-share');
    if (s) s.onclick = function () {
      var url = location.origin + location.pathname + '?d=' + d.id;
      track('share', d.id);
      if (window.MOL_SHARE) { MOL_SHARE.open({ title: d.name + ' · Christmas lights', text: 'Check out ' + d.name + ' on the light map:', url: url }); return; }
      if (navigator.share) { navigator.share({ title: d.name, url: url }).catch(function () {}); return; }
      if (navigator.clipboard) navigator.clipboard.writeText(url).then(function () { s.innerHTML = '<i class="fa-solid fa-check"></i> Link copied'; });
    };
    var t = $('#d-tour');
    if (t) t.onclick = function () { toggleTour(d.id); $('#view-detail').innerHTML = detailHtml(d); bindDetail(d); $('#d-back').onclick = closeDetail; };
  }
  function closeDetail() {
    setSelected(null);
    showView(currentTab === 'tour' ? 'tour' : 'list');
    if (currentTab !== 'tour') showAllVisible();
    try { history.replaceState(null, '', location.pathname); } catch (e) { /* ignore */ }
  }
  function setSelected(id) {
    if (selectedId && markers[selectedId]) {
      var old = markers[selectedId].getElement();
      if (old) { var ob = old.querySelector('.pin-body'); if (ob) ob.classList.remove('sel'); }
    }
    selectedId = id;
    if (id && markers[id]) {
      var el = markers[id].getElement();
      if (el) { var nb = el.querySelector('.pin-body'); if (nb) nb.classList.add('sel'); }
    }
    $$('.card.active').forEach(function (c) { c.classList.remove('active'); });
    if (id) $$('.card[data-id="' + id + '"]').forEach(function (c) { c.classList.add('active'); });
  }

  /* ---------------- Tabs + tour ---------------- */
  var currentTab = 'explore';
  function showView(name) {
    ['list', 'detail', 'tour'].forEach(function (n) { $('#view-' + n).hidden = n !== name; });
    $('#tab-explore').classList.toggle('active', name !== 'tour');
    $('#tab-tour').classList.toggle('active', name === 'tour');
    if (name === 'tour') { currentTab = 'tour'; renderTour(); tourLine.addTo(map); }
    else { if (name === 'list') currentTab = 'explore'; map.removeLayer(tourLine); }
  }

  function saveTour() { store.set('mol_tour', JSON.stringify(tour)); $('#tour-pill').textContent = tour.length; }
  function toggleTour(id) {
    var i = tour.indexOf(id);
    if (i === -1) { tour.push(id); track('tour_add', id); } else tour.splice(i, 1);
    saveTour();
    $$('[data-heart="' + id + '"]').forEach(function (h) {
      var on = tour.indexOf(id) !== -1;
      h.classList.toggle('on', on);
      h.innerHTML = '<i class="' + (on ? 'fa-solid' : 'fa-regular') + ' fa-heart"></i>';
    });
    if (currentTab === 'tour') renderTour();
  }

  function tourStops() { return tour.map(byId).filter(Boolean); }
  var LEG = 10; // Google Maps takes about 10 stops per link, so longer tours open in parts
  function renderTour() {
    var stops = tourStops();
    $('#tour-list').innerHTML = stops.length ? stops.map(function (d, i) { return cardHtml(d, { num: i + 1 }); }).join('') :
      '<div class="empty"><div class="empty-emoji">🛷</div><p>Your tour is empty. Tap the heart on displays you want to visit.</p></div>';
    $('#tour-actions').hidden = !stops.length;
    tourLine.setLatLngs(stops.map(function (d) { return [d.lat, d.lng]; }));
    var more = $('#tour-more'), dist = $('#tour-dist');
    more.innerHTML = '';
    dist.hidden = !stops.length;
    if (stops.length) {
      var total = 0, prev = userLoc;
      stops.forEach(function (s) { if (prev) total += miles(prev, s); prev = s; });
      dist.textContent = stops.length + ' stop' + (stops.length === 1 ? '' : 's') + (total ? ' · about ' + total.toFixed(1) + ' miles of driving between them' : '');
      var legs = Math.ceil(stops.length / LEG);
      $('#tour-go').href = legUrl(stops, 0);
      $('#tour-go').innerHTML = '<i class="fa-solid fa-diamond-turn-right"></i> ' + (legs > 1 ? 'Open part 1 of ' + legs : 'Open route');
      for (var i = 1; i < legs; i++) {
        var from = i * LEG + 1, to = Math.min(stops.length, (i + 1) * LEG);
        more.insertAdjacentHTML('beforeend', '<a class="btn small" target="_blank" rel="noopener" href="' + esc(legUrl(stops, i)) + '"><i class="fa-solid fa-diamond-turn-right"></i> Part ' + (i + 1) + ' (stops ' + from + '-' + to + ')</a>');
      }
    }
    $('#tour-note').hidden = stops.length <= LEG;
    if (stops.length > 1) map.fitBounds(tourLine.getBounds().pad(0.2));
  }
  // one Google Maps link for stops [leg*10 .. leg*10+9]; each part starts where the previous one ended
  function legUrl(stops, leg) {
    var part = stops.slice(leg * LEG, leg * LEG + LEG), dest = part[part.length - 1];
    var wp = part.slice(0, -1).map(function (x) { return x.lat + ',' + x.lng; }).join('|');
    var u = 'https://www.google.com/maps/dir/?api=1&travelmode=driving&destination=' + dest.lat + ',' + dest.lng;
    if (wp) u += '&waypoints=' + encodeURIComponent(wp);
    var origin = leg > 0 ? stops[leg * LEG - 1] : userLoc;
    if (origin) u += '&origin=' + origin.lat + ',' + origin.lng;
    return u;
  }
  function pathLen(list, start) {
    var t = 0, prev = start;
    list.forEach(function (s) { if (prev) t += miles(prev, s); prev = s; });
    return t;
  }
  function optimizeTour() {
    var stops = tourStops();
    if (stops.length < 3) return;
    // 1) nearest-neighbour starting from the visitor (or the first stop), 2) 2-opt clean-up to remove zig-zags
    var cur = userLoc || stops[0], left = stops.slice(), out = [];
    if (!userLoc) { out.push(left.shift()); }
    while (left.length) {
      var best = 0, bd = Infinity;
      left.forEach(function (s, i) { var m = miles(cur, s); if (m < bd) { bd = m; best = i; } });
      cur = left.splice(best, 1)[0];
      out.push(cur);
    }
    var improved = true, guard = 0, start = userLoc || null;
    while (improved && guard++ < 50) {
      improved = false;
      for (var i = start ? 0 : 1; i < out.length - 1; i++) {
        for (var j = i + 1; j < out.length; j++) {
          var cand = out.slice(0, i).concat(out.slice(i, j + 1).reverse(), out.slice(j + 1));
          if (pathLen(cand, start) + 1e-9 < pathLen(out, start)) { out = cand; improved = true; }
        }
      }
    }
    tour = out.map(function (d) { return d.id; });
    saveTour();
    renderTour();
  }
  function shareTour() {
    var url = location.origin + location.pathname + '?tour=' + tour.join(',');
    var b = $('#tour-share');
    if (window.MOL_SHARE) { MOL_SHARE.open({ title: 'My light tour', text: 'Check out my Christmas light tour:', url: url, onshare: function () { track('share', 0); } }); return; }
    if (navigator.share) { navigator.share({ title: 'My light tour', text: 'Check out my Christmas light tour:', url: url }).catch(function () {}); return; }
    if (navigator.clipboard) navigator.clipboard.writeText(url).then(function () { var o = b.innerHTML; b.innerHTML = '<i class="fa-solid fa-check"></i> Link copied'; setTimeout(function () { b.innerHTML = o; }, 1800); });
    else window.prompt('Copy this link:', url);
  }

  /* ---------------- Locate ---------------- */
  function locate(thenSort) {
    if (!navigator.geolocation) { alert('Location is not available in this browser.'); return; }
    navigator.geolocation.getCurrentPosition(function (p) {
      userLoc = { lat: p.coords.latitude, lng: p.coords.longitude };
      if (meMarker) map.removeLayer(meMarker);
      meMarker = L.marker([userLoc.lat, userLoc.lng], { icon: L.divIcon({ className: 'pin', html: '<div class="me-dot"></div>', iconSize: [18, 18] }), interactive: false, zIndexOffset: -100 }).addTo(map);
      if (thenSort) { filters.sort = 'near'; $('#sort').value = 'near'; }
      var list = render();
      var near = sorted(list.length ? list : DATA.displays).slice(0, 5).map(function (d) { return [d.lat, d.lng]; });
      near.push([userLoc.lat, userLoc.lng]);
      map.fitBounds(L.latLngBounds(near).pad(0.25), { maxZoom: 15 });
      if (currentTab === 'tour') renderTour();
    }, function () {
      alert('We could not get your location. You can still browse the map and search by street.');
    }, { enableHighAccuracy: false, timeout: 10000, maximumAge: 300000 });
  }
  function showAllVisible() {
    var pts = DATA.displays.filter(matches).map(function (d) { return [d.lat, d.lng]; });
    if (!pts.length) pts = DATA.displays.map(function (d) { return [d.lat, d.lng]; });
    if (pts.length > 1) map.flyToBounds(pts, { padding: [50, 50], maxZoom: 15, duration: 0.8 });
    else if (pts.length === 1) map.flyTo(pts[0], 14, { duration: 0.8 });
  }
  function fitAll() {
    var pts = DATA.displays.map(function (d) { return [d.lat, d.lng]; });
    if (pts.length > 1) map.fitBounds(pts, { padding: [50, 50], maxZoom: 15 });
    else if (pts.length === 1) map.setView(pts[0], 14);
  }

  /* ---------------- Wire up UI ---------------- */
  $('#tab-explore').onclick = function () { var wasDetail = !$('#view-detail').hidden; currentTab = 'explore'; setSelected(null); showView('list'); if (wasDetail) showAllVisible(); try { history.replaceState(null, '', location.pathname); } catch (e) {} };
  $('#tab-tour').onclick = function () { showView('tour'); };
  $('#btn-theme').onclick = function () { applyTheme(theme === 'dark' ? 'light' : 'dark'); };
  $('#btn-snow').onclick = function () { snow(!snowOn); };
  $('#btn-locate').onclick = function () { locate(true); };
  $('#btn-fit').onclick = fitAll;
  $('#btn-filters').onclick = function () {
    var f = $('#filters'), open = !f.classList.contains('open');
    f.classList.toggle('open', open);
    this.setAttribute('aria-expanded', open ? 'true' : 'false');
  };
  $('#btn-clear').onclick = clearFilters;
  $('#btn-clear2').onclick = clearFilters;
  $('#tour-optimize').onclick = optimizeTour;
  $('#tour-share').onclick = shareTour;
  var shareBtn = $('#btn-share');
  if (shareBtn) shareBtn.onclick = function () {
    var home = location.origin + location.pathname;
    var t = (document.querySelector('meta[property="og:site_name"]') || {}).content || document.title;
    if (window.MOL_SHARE) MOL_SHARE.open({ title: t, text: 'Find Christmas light displays near you on ' + t + ':', url: home, onshare: function () { track('share', 0); } });
  };
  $('#tour-clear').onclick = function () { tour = []; saveTour(); renderTour(); render(); };
  var qTimer;
  $('#q').addEventListener('input', function (e) { clearTimeout(qTimer); var v = e.target.value.trim(); qTimer = setTimeout(function () { filters.q = v; render(); }, 150); });
  $('#sort').onchange = function (e) {
    filters.sort = e.target.value;
    if (filters.sort === 'near' && !userLoc) { locate(true); return; }
    render();
  };
  $('#chips').addEventListener('click', function (e) {
    var b = e.target.closest('.chip'); if (!b) return;
    var id = +b.dataset.cat, i = filters.cats.indexOf(id);
    if (i === -1) filters.cats.push(id); else filters.cats.splice(i, 1);
    render();
  });
  $('#f-halloween').onclick = function () { filters.halloween = !filters.halloween; render(); };
  $('#f-on').onclick = function () { filters.on = !filters.on; render(); };
  $('#f-free').onclick = function () { filters.free = !filters.free; render(); };

  function listClick(e) {
    var h = e.target.closest('[data-heart]');
    if (h) { e.stopPropagation(); toggleTour(+h.dataset.heart); return; }
    var c = e.target.closest('.card');
    if (c) openDetail(+c.dataset.id);
  }
  $('#list').addEventListener('click', listClick);
  $('#tour-list').addEventListener('click', listClick);
  [$('#list'), $('#tour-list')].forEach(function (el) {
    el.addEventListener('keydown', function (e) {
      if ((e.key === 'Enter' || e.key === ' ') && e.target.classList.contains('card')) { e.preventDefault(); openDetail(+e.target.dataset.id); }
    });
  });
  map.on('click', function () { /* keep panel as is */ });

  /* ---------------- Load data ---------------- */
  function load() {
    fetch('api.php', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
      DATA = j;
      catById = {};
      DATA.categories.forEach(function (c) { catById[c.id] = c; });
      DATA.displays.forEach(function (d) {
        var m = L.marker([d.lat, d.lng], { icon: iconFor(d), title: d.name, riseOnHover: true });
        m.bindTooltip(tipHtml(d), { direction: 'top', offset: [0, -4], className: 'rich-tip', opacity: 1 });
        m.on('mouseover', function () {
          // open below the pin when there is not enough room above it
          var t = m.getTooltip(), pt = map.latLngToContainerPoint(m.getLatLng());
          var dir = pt.y < 270 ? 'bottom' : 'top';
          if (t.options.direction !== dir) { t.options.direction = dir; t.options.offset = dir === 'bottom' ? [0, 40] : [0, -4]; m.closeTooltip(); m.openTooltip(); }
        });
        m.on('click', function () { openDetail(d.id, true); });
        markers[d.id] = m;
      });
      saveTour();
      render();
      fitAll();
      $('#loading').classList.add('done');
      var m = /[?&]d=(\d+)/.exec(location.search);
      if (m && byId(+m[1])) openDetail(+m[1]);
      // a shared tour link: ?tour=3,7,12
      var tm = /[?&]tour=([\d,]+)/.exec(location.search);
      if (tm) {
        var ids = tm[1].split(',').map(Number).filter(function (x, i, arr) { return byId(x) && arr.indexOf(x) === i; }).slice(0, 40);
        if (ids.length && (!tour.length || window.confirm('Replace your current tour with the ' + ids.length + ' stops in this shared link?'))) {
          tour = ids; saveTour(); render();
        }
        if (ids.length) showView('tour');
        try { history.replaceState(null, '', location.pathname); } catch (e) { /* ignore */ }
      }
    }).catch(function () {
      $('#loading').innerHTML = 'Could not load the map data. Please refresh.';
    });
  }

  /* ---------------- Submission form ---------------- */
  var modal = $('#modal');
  if (modal) {
    var form = $('#sub-form'), miniMap = null, miniPin = null, tsId = null, capMode = 'image';

    // service area: warn early if the pin is outside the area the site owner drew (the server checks again)
    var inArea = function (lat, lng, poly) {
      var inside = false;
      for (var i = 0, j = poly.length - 1; i < poly.length; j = i++) {
        var yi = poly[i][0], xi = poly[i][1], yj = poly[j][0], xj = poly[j][1];
        if (((yi > lat) !== (yj > lat)) && (lng < (xj - xi) * (lat - yi) / ((yj - yi) || 1e-12) + xi)) inside = !inside;
      }
      return inside;
    };
    var areaWarn = function (lat, lng) {
      var w = $('#area-warn'); if (!w || !boot.area) return;
      var show = function (out) { w.hidden = !out; if (out) w.querySelector('span').textContent = boot.area.msg; };
      if (!boot.area.counties) { show(!inArea(lat, lng, boot.area.poly)); return; }
      // counties/parishes: the server knows exactly which county this spot is in
      fetch('geocode.php?check=1&lat=' + lat + '&lng=' + lng, { credentials: 'same-origin' })
        .then(function (r) { return r.json(); }).then(function (j) { show(j.status === 'outside'); }).catch(function () {});
    };
    var setPin = function (lat, lng) {
      $('#f-lat').value = lat.toFixed(6);
      $('#f-lng').value = lng.toFixed(6);
      areaWarn(lat, lng);
    };
    var showError = function (msg) {
      var el = $('#form-error'); el.textContent = msg; el.hidden = false;
      modal.scrollTo({ top: 0, behavior: 'smooth' });
    };
    var getTokens = function () {
      return fetch('submit.php?action=token', { credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (j) {
        $('#f-csrf').value = j.csrf; $('#f-token').value = j.token;
        capMode = j.captcha;
        $('#captcha-image').hidden = j.captcha !== 'image';
        $('#turnstile-box').hidden = j.captcha !== 'turnstile';
        if (j.captcha === 'image') { refreshCaptcha(); }
        else initTurnstile(j.sitekey);
        return j;
      });
    };
    var refreshCaptcha = function () {
      $('#captcha-img').src = 'captcha.php?r=' + Date.now();
      $('#f-captcha').value = '';
    };
    var initTurnstile = function (key) {
      var render = function () {
        if (tsId !== null && window.turnstile) { window.turnstile.reset(tsId); return; }
        tsId = window.turnstile.render('#turnstile-box', { sitekey: key, theme: theme === 'light' ? 'light' : 'dark' });
      };
      if (window.turnstile) { render(); return; }
      var s = document.createElement('script');
      s.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
      s.async = true; s.onload = render;
      document.head.appendChild(s);
    };
    var openModal = function () {
      $('#form-done').hidden = true; $('#form-wrap').hidden = false; $('#form-error').hidden = true;
      modal.hidden = false; document.body.style.overflow = 'hidden';
      getTokens().then(function (j) {
        if (!j.open) showError('New submissions are currently closed.');
      }).catch(function () { showError('Could not start the form. Please refresh the page.'); });
    };
    var closeModal = function () { modal.hidden = true; document.body.style.overflow = ''; };

    ['#btn-add', '#btn-add2'].forEach(function (s) { var b = $(s); if (b) b.onclick = openModal; });
    $('#modal-x').onclick = closeModal; $('#sub-cancel').onclick = closeModal; $('#done-close').onclick = function () { closeModal(); form.reset(); };
    modal.addEventListener('mousedown', function (e) { if (e.target === modal) closeModal(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !modal.hidden) closeModal(); });
    $('#captcha-refresh').onclick = refreshCaptcha;
    $('#f-hal').onchange = function (e) { $('#hal-notes').hidden = !e.target.checked; };
    $('#f-logo').onchange = function (e) {
      var f = e.target.files[0], pv = $('#logo-preview');
      if (f && f.type.indexOf('image/') === 0) { pv.src = URL.createObjectURL(f); pv.hidden = false; } else pv.hidden = true;
    };

    $('#btn-geocode').onclick = function () {
      var st = $('#geo-status');
      if (!$('#f-address').value.trim()) { st.textContent = ' Enter your street address first.'; return; }
      var qs = 'address=' + encodeURIComponent($('#f-address').value) + '&city=' + encodeURIComponent($('#f-city').value) +
        '&state=' + encodeURIComponent($('#f-state').value) + '&zip=' + encodeURIComponent($('#f-zip').value);
      st.textContent = ' Searching…';
      fetch('geocode.php?' + qs, { credentials: 'same-origin' })
        .then(function (r) { return r.json(); }).then(function (j) {
          if (!j.ok) { st.textContent = " We couldn't find that address. Adding the city, state and ZIP usually helps. You can also leave it and we'll place the pin during review."; return; }
          var lat = +j.lat, lng = +j.lng;
          st.textContent = j.approx ? " We found the road/area but not the exact house. Please drag the pin onto your home." : ' Found: ' + j.label;
          setPin(lat, lng);
          $('#mini-map').hidden = false; $('#mini-hint').hidden = false;
          if (!miniMap) {
            miniMap = L.map('mini-map').setView([lat, lng], j.approx ? 16 : 17);
            L.tileLayer(TILES.light, { maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' }).addTo(miniMap);
            miniPin = L.marker([lat, lng], { draggable: true }).addTo(miniMap);
            miniPin.on('dragend', function () { var p = miniPin.getLatLng(); setPin(p.lat, p.lng); });
          } else { miniMap.setView([lat, lng], j.approx ? 16 : 17); miniPin.setLatLng([lat, lng]); }
          setTimeout(function () { miniMap.invalidateSize(); }, 80);
        }).catch(function () { st.textContent = ' Lookup unavailable right now. We will place the pin during review.'; });
    };

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      $('#form-error').hidden = true;
      var btn = $('#sub-btn');
      if (!form.reportValidity()) return;
      if (!$$('input[name="categories[]"]:checked', form).length) { showError('Please choose at least one display type.'); return; }
      var fd = new FormData(form);
      if (capMode === 'turnstile' && window.turnstile && tsId !== null) fd.set('cf-turnstile-response', window.turnstile.getResponse(tsId) || '');
      btn.disabled = true; btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Sending…';
      fetch('submit.php', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Unexpected server response.' }; }); })
        .then(function (j) {
          if (j.ok) {
            $('#done-msg').textContent = j.message; $('#form-wrap').hidden = true; $('#form-done').hidden = false;
            modal.scrollTo({ top: 0 });
            return;
          }
          showError(j.error || 'Something went wrong.');
          // tokens and captchas are single use: always fetch fresh ones after a failure
          getTokens();
        })
        .catch(function () { showError('Network problem. Please check your connection and try again.'); })
        .then(function () { btn.disabled = false; btn.innerHTML = '<i class="fa-solid fa-paper-plane"></i> Submit for approval'; });
    });
  }

  /* ---------------- Pop-up notices ---------------- */
  (function notices() {
    var list = (boot.notices || []).filter(function (n) {
      var key = 'mol_notice_' + n.id + '_' + n.v, today = todayStr();
      try {
        if (n.freq === 'once') return !localStorage.getItem(key);
        if (n.freq === 'daily') return localStorage.getItem(key) !== today;
        if (n.freq === 'session') return !sessionStorage.getItem(key);
      } catch (e) { /* storage blocked: just show it */ }
      return true;
    });
    if (!list.length) return;
    var root = document.createElement('div');
    root.className = 'notice-wrap'; root.hidden = true;
    document.body.appendChild(root);
    var idx = 0, lastFocus = null;
    function remember(n) {
      var key = 'mol_notice_' + n.id + '_' + n.v;
      try {
        if (n.freq === 'once') localStorage.setItem(key, '1');
        else if (n.freq === 'daily') localStorage.setItem(key, todayStr());
        else if (n.freq === 'session') sessionStorage.setItem(key, '1');
      } catch (e) { /* ignore */ }
    }
    function close() {
      remember(list[idx]); idx++;
      root.hidden = true; document.removeEventListener('keydown', onKey);
      if (lastFocus && lastFocus.focus) lastFocus.focus();
      if (idx < list.length) setTimeout(show, 350);
    }
    function onKey(e) { if (e.key === 'Escape') close(); }
    function show() {
      var n = list[idx];
      var style = ['holiday', 'info', 'urgent', 'success'].indexOf(n.style) !== -1 ? n.style : 'holiday';
      root.innerHTML = '';
      var card = document.createElement('div');
      card.className = 'notice-card ' + style;
      card.setAttribute('role', 'dialog'); card.setAttribute('aria-modal', 'true');
      var x = document.createElement('button'); x.type = 'button'; x.className = 'notice-x'; x.setAttribute('aria-label', 'Close'); x.textContent = '×';
      var em = document.createElement('div'); em.className = 'notice-emoji'; em.textContent = n.emoji || '🎄';
      card.appendChild(x); card.appendChild(em);
      if (n.title) { var h = document.createElement('h2'); h.textContent = n.title; card.appendChild(h); card.setAttribute('aria-label', n.title); }
      if (n.message) { var p = document.createElement('p'); p.textContent = n.message; card.appendChild(p); }
      var row = document.createElement('div'); row.className = 'notice-actions';
      if (n.btn && /^https?:\/\//i.test(n.url)) {
        var a = document.createElement('a'); a.className = 'btn primary'; a.href = n.url; a.target = '_blank'; a.rel = 'noopener noreferrer'; a.textContent = n.btn;
        a.addEventListener('click', function () { setTimeout(close, 50); });
        row.appendChild(a);
      }
      var inst = window.MOL_INSTALL;
      if (n.install && inst) {
        var ib = document.createElement('button'); ib.type = 'button'; ib.className = 'btn primary'; ib.hidden = !inst.can();
        ib.innerHTML = '<i class="fa-solid fa-mobile-screen-button"></i> Install the app';
        var tip = document.createElement('p'); tip.className = 'notice-tip'; tip.hidden = true; tip.textContent = inst.iosHelp;
        inst.onchange(function () { ib.hidden = !inst.can(); }); // Android only announces "installable" a moment after load
        ib.addEventListener('click', function () {
          if (inst.ios()) { tip.hidden = false; return; }
          inst.prompt().then(function (ok) { if (ok) close(); });
        });
        row.appendChild(ib); card.appendChild(tip);
      }
      var ok = document.createElement('button'); ok.type = 'button'; ok.className = 'btn'; ok.textContent = (n.btn || n.install) ? 'Close' : 'Got it!';
      row.appendChild(ok); card.insertBefore(row, card.querySelector('.notice-tip')); root.appendChild(card);
      x.onclick = close; ok.onclick = close;
      root.onmousedown = function (e) { if (e.target === root) close(); };
      lastFocus = document.activeElement;
      root.hidden = false; document.addEventListener('keydown', onKey); ok.focus();
    }
    setTimeout(show, 900);
  })();

  /* ---------------- Start ---------------- */
  applyTheme(theme);
  buildBulbs();
  window.addEventListener('resize', function () { clearTimeout(window.__bt); window.__bt = setTimeout(buildBulbs, 250); });
  countdown();
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  snow(store.get('mol_snow', boot.snow && !reduce ? '1' : '0') === '1');
  $('#tour-pill').textContent = tour.length;
  load();
})();
