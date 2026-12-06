(function () {
  if ('serviceWorker' in navigator) {
    window.addEventListener('load', function () {
      navigator.serviceWorker.register('sw.js').catch(function () {});
    });
  }
  // Small install helper shared by the footer link and pop-up notices.
  var standalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone;
  var ios = (/iphone|ipad|ipod/i.test(navigator.userAgent) || (/macintosh/i.test(navigator.userAgent) && navigator.maxTouchPoints > 1)) && !window.MSStream;
  var mobile = ios || /android|mobile/i.test(navigator.userAgent);
  var deferred = null, listeners = [];
  function changed() { listeners.forEach(function (f) { try { f(); } catch (e) { /* ignore */ } }); }
  window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); deferred = e; changed(); });
  window.addEventListener('appinstalled', function () { deferred = null; standalone = true; changed(); });
  window.MOL_INSTALL = {
    can: function () { return !standalone && (!!deferred || ios); },
    ios: function () { return ios && !deferred; },
    iosHelp: 'To install: tap the Share button in Safari, then “Add to Home Screen”.',
    androidHelp: 'To install: tap your browser’s menu (the ⋮ or ≡ button), then choose “Install app” or “Add to Home screen”. If you already installed it, look for it on your home screen or app list.',
    mobile: function () { return !standalone && mobile; },
    prompt: function () {
      if (!deferred) return Promise.resolve(false);
      var d = deferred; deferred = null;
      d.prompt();
      return d.userChoice.then(function (c) { changed(); return c && c.outcome === 'accepted'; });
    },
    onchange: function (f) { listeners.push(f); }
  };
  // Shows the manual steps in a small box (used when the browser has no one-tap install).
  function help(text) {
    var old = document.getElementById('install-help'); if (old) old.remove();
    var w = document.createElement('div'); w.id = 'install-help'; w.className = 'install-help';
    var box = document.createElement('div'); box.className = 'install-help-box';
    var h = document.createElement('b'); h.textContent = 'Install this as an app';
    var p = document.createElement('p'); p.textContent = text;
    var ok = document.createElement('button'); ok.type = 'button'; ok.className = 'btn'; ok.textContent = 'Got it';
    box.appendChild(h); box.appendChild(p); box.appendChild(ok); w.appendChild(box);
    function close() { w.remove(); }
    ok.addEventListener('click', close); w.addEventListener('click', function (e) { if (e.target === w) close(); });
    document.body.appendChild(w);
  }
  function go(ev) {
    ev.preventDefault();
    var m = window.MOL_INSTALL;
    if (m.ios()) { help(m.iosHelp); return; }
    if (!m.can()) { help(m.androidHelp); return; }
    m.prompt();
  }
  var btn = document.getElementById('install-app');
  if (btn) {
    var sync = function () { btn.hidden = !window.MOL_INSTALL.can(); };
    window.MOL_INSTALL.onchange(sync); sync();
    btn.addEventListener('click', go);
  }
  // floating side tab; hidden for two weeks once dismissed
  var fab = document.getElementById('install-fab');
  if (fab) {
    var KEY = 'mol_fab_hide';
    var hiddenUntil = 0;
    try { hiddenUntil = parseInt(localStorage.getItem(KEY) || '0', 10) || 0; } catch (e) { /* storage blocked */ }
    var dismissed = hiddenUntil > Date.now();
    // phones always get the tab (with manual steps if the browser offers no one-tap install)
    var syncFab = function () { fab.hidden = dismissed || !(window.MOL_INSTALL.can() || window.MOL_INSTALL.mobile()); };
    window.MOL_INSTALL.onchange(syncFab); syncFab();
    document.getElementById('install-fab-go').addEventListener('click', go);
    document.getElementById('install-fab-x').addEventListener('click', function () {
      dismissed = true; syncFab();
      try { localStorage.setItem(KEY, String(Date.now() + 14 * 86400000)); } catch (e) { /* ignore */ }
    });
  }
})();
