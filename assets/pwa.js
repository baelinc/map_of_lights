(function () {
  if ('serviceWorker' in navigator) {
    window.addEventListener('load', function () {
      navigator.serviceWorker.register('sw.js').catch(function () {});
    });
  }
  // Small install helper shared by the footer link and pop-up notices.
  var standalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone;
  var ios = /iphone|ipad|ipod/i.test(navigator.userAgent) && !window.MSStream;
  var deferred = null, listeners = [];
  function changed() { listeners.forEach(function (f) { try { f(); } catch (e) { /* ignore */ } }); }
  window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); deferred = e; changed(); });
  window.addEventListener('appinstalled', function () { deferred = null; standalone = true; changed(); });
  window.MOL_INSTALL = {
    can: function () { return !standalone && (!!deferred || ios); },
    ios: function () { return ios && !deferred; },
    iosHelp: 'To install: tap the Share button in Safari, then “Add to Home Screen”.',
    prompt: function () {
      if (!deferred) return Promise.resolve(false);
      var d = deferred; deferred = null;
      d.prompt();
      return d.userChoice.then(function (c) { changed(); return c && c.outcome === 'accepted'; });
    },
    onchange: function (f) { listeners.push(f); }
  };
  var btn = document.getElementById('install-app');
  if (!btn) return;
  function sync() { btn.hidden = !window.MOL_INSTALL.can(); }
  window.MOL_INSTALL.onchange(sync); sync();
  btn.addEventListener('click', function (ev) {
    ev.preventDefault();
    if (window.MOL_INSTALL.ios()) alert(window.MOL_INSTALL.iosHelp); else window.MOL_INSTALL.prompt();
  });
})();
