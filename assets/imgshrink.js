/* Shrinks big photos in the browser before upload, so phone photos (3-10 MB) never hit server size limits. */
(function () {
  'use strict';
  var pending = 0, waiters = [];
  function done() { pending--; if (pending <= 0) { pending = 0; var w = waiters.splice(0); w.forEach(function (f) { f(); }); } }

  function load(file) {
    return new Promise(function (resolve, reject) {
      if (window.createImageBitmap) {
        createImageBitmap(file).then(resolve, function () { viaImg(); });
      } else viaImg();
      function viaImg() {
        var url = URL.createObjectURL(file), img = new Image();
        img.onload = function () { resolve(img); };
        img.onerror = function () { reject(new Error('decode')); };
        img.src = url;
      }
    });
  }
  function note(input, text) {
    var n = input.parentNode.querySelector('.shrink-note');
    if (!n) { n = document.createElement('small'); n.className = 'shrink-note muted'; input.parentNode.appendChild(n); }
    n.textContent = text;
  }
  function kb(n) { return n > 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.round(n / 1024) + ' KB'; }

  // Shrinks one File; resolves with the (possibly smaller) File. Never rejects.
  function shrinkOne(f, input) {
    if (!f || !/^image\/(jpeg|png|webp|gif|heic|heif)/i.test(f.type || 'image/jpeg')) return Promise.resolve(f);
    var max = parseInt(input.dataset.max, 10) || 1600;
    return load(f).then(function (img) {
      var w = img.width, h = img.height, scale = Math.min(1, max / Math.max(w, h));
      if (scale === 1 && f.size <= 1500 * 1024 && /^image\/(jpeg|png|webp|gif)$/i.test(f.type)) return f;
      var cw = Math.max(1, Math.round(w * scale)), ch = Math.max(1, Math.round(h * scale));
      var c = document.createElement('canvas'); c.width = cw; c.height = ch;
      var ctx = c.getContext('2d');
      var keepPng = input.dataset.png === '1' && /png|gif|webp/i.test(f.type);
      if (!keepPng) { ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, cw, ch); }
      ctx.drawImage(img, 0, 0, cw, ch);
      return new Promise(function (res) { c.toBlob(res, keepPng ? 'image/png' : 'image/jpeg', 0.86); }).then(function (blob) {
        if (!blob || blob.size >= f.size && scale === 1) return f;
        var name = (f.name || 'photo').replace(/\.[^.]+$/, '') + (keepPng ? '.png' : '.jpg');
        return new File([blob], name, { type: blob.type, lastModified: Date.now() });
      });
    }).catch(function () { return f; /* browser can't read it (e.g. HEIC on desktop): send as is */ });
  }

  function shrink(input) {
    var files = Array.prototype.slice.call(input.files || []);
    if (!files.length) return;
    pending++;
    Promise.all(files.map(function (f) { return shrinkOne(f, input); })).then(function (out) {
      var before = 0, after = 0, changed = false;
      files.forEach(function (f, i) { before += f.size; after += out[i].size; if (out[i] !== f) changed = true; });
      if (changed) {
        var dt = new DataTransfer(); out.forEach(function (f) { dt.items.add(f); }); input.files = dt.files;
        note(input, 'Resized for upload: ' + kb(before) + ' → ' + kb(after));
      } else note(input, '');
    }).then(done, done);
  }

  document.addEventListener('change', function (e) {
    var t = e.target;
    if (t && t.matches && t.matches('input[type=file][data-shrink]')) shrink(t);
  });
  // If someone presses Submit while a photo is still being resized, wait for it, then submit.
  document.addEventListener('submit', function (e) {
    if (pending > 0) {
      e.preventDefault(); e.stopImmediatePropagation();
      var form = e.target;
      waiters.push(function () { if (form.requestSubmit) form.requestSubmit(); else form.submit(); });
    }
  }, true);
})();
