/* Map of Lights service worker: lets the map open with no signal (last-seen displays, saved tour, shell). */
var V = 'mol-v2', PAGES = V + '-pages', DATA = V + '-data', STATIC = V + '-static', TILES = V + '-tiles';
var OFFLINE = '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Offline</title>' +
  '<body style="font-family:system-ui;background:#0a0f24;color:#fff;text-align:center;padding:15vh 24px"><div style="font-size:64px">🎄</div>' +
  '<h1>You are offline</h1><p>Open the map once with a connection and it will be saved for next time.</p><p><a style="color:#ffd166" href="./">Try again</a></p>';

self.addEventListener('install', function (e) { self.skipWaiting(); });
self.addEventListener('activate', function (e) {
  e.waitUntil(caches.keys().then(function (ks) {
    return Promise.all(ks.filter(function (k) { return k.indexOf(V) !== 0; }).map(function (k) { return caches.delete(k); }));
  }).then(function () { return self.clients.claim(); }));
});

function trim(name, max) {
  caches.open(name).then(function (c) { c.keys().then(function (ks) { if (ks.length > max) c.delete(ks[0]).then(function () { trim(name, max); }); }); });
}
function networkFirst(req, cacheName, fallbackHtml) {
  return fetch(req).then(function (res) {
    if (res && res.ok) { var copy = res.clone(); caches.open(cacheName).then(function (c) { c.put(req, copy); }); }
    return res;
  }).catch(function () {
    return caches.match(req).then(function (hit) {
      return hit || (fallbackHtml ? new Response(OFFLINE, { headers: { 'Content-Type': 'text/html; charset=utf-8' } }) : Response.error());
    });
  });
}
function staleWhileRevalidate(req, cacheName, max) {
  return caches.open(cacheName).then(function (c) {
    return c.match(req).then(function (hit) {
      var net = fetch(req).then(function (res) {
        if (res && (res.ok || res.type === 'opaque')) { c.put(req, res.clone()); if (max) trim(cacheName, max); }
        return res;
      }).catch(function () { return hit; });
      return hit || net;
    });
  });
}

self.addEventListener('fetch', function (e) {
  var req = e.request;
  if (req.method !== 'GET') return;
  var u = new URL(req.url);
  var same = u.origin === self.location.origin;
  var base = self.location.pathname.replace(/sw\.js$/, '');

  if (same) {
    var path = u.pathname.slice(base.length);
    if (req.mode === 'navigate') {
      // only the public map page is kept; forms, admin, owner pages always go to the network
      if (path === '' || path === 'index.php') {
        var key = new Request(base + 'index.php' + (u.searchParams.has('d') ? '?d=' + u.searchParams.get('d') : ''));
        e.respondWith(fetch(req).then(function (res) {
          if (res && res.ok) { var copy = res.clone(); caches.open(PAGES).then(function (c) { c.put(key, copy); }); }
          return res;
        }).catch(function () {
          return caches.match(key).then(function (h) { return h || caches.match(new Request(base + 'index.php')); })
            .then(function (h) { return h || new Response(OFFLINE, { headers: { 'Content-Type': 'text/html; charset=utf-8' } }); });
        }));
      }
      return;
    }
    if (path === 'api.php') { e.respondWith(networkFirst(req, DATA)); return; }
    if (/^assets\//.test(path)) { e.respondWith(networkFirst(req, STATIC)); return; } // always the newest copy when online; saved copy only when offline
    if (/^uploads\//.test(path)) { e.respondWith(staleWhileRevalidate(req, STATIC, 150)); return; }
    return;
  }
  // libraries, fonts and map tiles from other sites
  if (/(unpkg\.com|cdnjs\.cloudflare\.com|fonts\.googleapis\.com|fonts\.gstatic\.com)$/.test(u.hostname)) {
    e.respondWith(staleWhileRevalidate(req, STATIC)); return;
  }
  if (/tile\.openstreetmap\.org$|basemaps\.cartocdn\.com$/.test(u.hostname) || /\.png(\?|$)/.test(u.pathname) && /tile/.test(u.hostname)) {
    e.respondWith(staleWhileRevalidate(req, TILES, 400)); return;
  }
});
