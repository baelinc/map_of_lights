/* Share panel: window.MOL_SHARE.open({ title, text, url, id }) */
(function () {
  function enc(s) { return encodeURIComponent(s); }
  function close() { var o = document.getElementById('share-pop'); if (o) o.remove(); document.removeEventListener('keydown', onKey); }
  function onKey(e) { if (e.key === 'Escape') close(); }
  function a(cls, href, icon, label, ext) {
    var el = document.createElement('a');
    el.className = 'share-item ' + cls; el.href = href; el.setAttribute('aria-label', label);
    if (ext) { el.target = '_blank'; el.rel = 'noopener noreferrer'; }
    el.innerHTML = '<i class="' + icon + '"></i><span>' + label + '</span>';
    return el;
  }
  function open(o) {
    close();
    var url = o.url || (location.origin + location.pathname);
    var title = o.title || document.title;
    var text = o.text || title;
    var both = text + ' ' + url;
    try { if (typeof o.onshare === 'function') o.onshare(); } catch (e) { /* stats must never break sharing */ }

    var wrap = document.createElement('div'); wrap.id = 'share-pop'; wrap.className = 'share-pop';
    wrap.setAttribute('role', 'dialog'); wrap.setAttribute('aria-modal', 'true'); wrap.setAttribute('aria-label', 'Share');
    var box = document.createElement('div'); box.className = 'share-box';
    var h = document.createElement('b'); h.textContent = 'Share this'; box.appendChild(h);
    var sub = document.createElement('p'); sub.className = 'share-sub'; sub.textContent = title; box.appendChild(sub);

    if (navigator.share) {
      var nb = document.createElement('button'); nb.type = 'button'; nb.className = 'btn primary share-native';
      nb.innerHTML = '<i class="fa-solid fa-share-from-square"></i> Share using your phone…';
      nb.addEventListener('click', function () { navigator.share({ title: title, text: text, url: url }).then(close).catch(function () {}); });
      box.appendChild(nb);
    }
    var grid = document.createElement('div'); grid.className = 'share-grid';
    grid.appendChild(a('fb', 'https://www.facebook.com/sharer/sharer.php?u=' + enc(url) + '&quote=' + enc(text), 'fa-brands fa-facebook-f', 'Facebook', true));
    grid.appendChild(a('x', 'https://twitter.com/intent/tweet?text=' + enc(text) + '&url=' + enc(url), 'fa-brands fa-x-twitter', 'X', true));
    grid.appendChild(a('th', 'https://www.threads.net/intent/post?text=' + enc(both), 'fa-brands fa-threads', 'Threads', true));
    grid.appendChild(a('bs', 'https://bsky.app/intent/compose?text=' + enc(both), 'fa-brands fa-bluesky', 'Bluesky', true));
    grid.appendChild(a('wa', 'https://wa.me/?text=' + enc(both), 'fa-brands fa-whatsapp', 'WhatsApp', true));
    grid.appendChild(a('sms', 'sms:?&body=' + enc(both), 'fa-solid fa-comment-sms', 'Text', false));
    grid.appendChild(a('em', 'mailto:?subject=' + enc(title) + '&body=' + enc(both), 'fa-regular fa-envelope', 'Email', false));
    var cp = document.createElement('button'); cp.type = 'button'; cp.className = 'share-item cp';
    cp.innerHTML = '<i class="fa-regular fa-copy"></i><span>Copy link</span>';
    cp.addEventListener('click', function () {
      function done() { cp.innerHTML = '<i class="fa-solid fa-check"></i><span>Copied!</span>'; }
      if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(url).then(done, function () { window.prompt('Copy this link:', url); });
      else window.prompt('Copy this link:', url);
    });
    grid.appendChild(cp);
    box.appendChild(grid);
    var link = document.createElement('input'); link.type = 'text'; link.readOnly = true; link.value = url; link.className = 'share-link'; link.setAttribute('aria-label', 'Link');
    link.addEventListener('focus', function () { link.select(); });
    box.appendChild(link);
    var x = document.createElement('button'); x.type = 'button'; x.className = 'btn ghost share-close'; x.textContent = 'Close';
    x.addEventListener('click', close); box.appendChild(x);
    wrap.appendChild(box);
    wrap.addEventListener('click', function (e) { if (e.target === wrap) close(); });
    document.addEventListener('keydown', onKey);
    document.body.appendChild(wrap);
  }
  window.MOL_SHARE = { open: open, close: close };
})();
