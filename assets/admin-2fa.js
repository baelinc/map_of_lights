(function () {
  var c = document.getElementById('qr2fa');
  if (!c || typeof qrcode !== 'function') return;
  var qr = qrcode(0, 'M'); qr.addData(c.getAttribute('data-uri')); qr.make();
  var n = qr.getModuleCount(), s = 5, m = 0;
  c.width = c.height = n * s;
  var x = c.getContext('2d'); x.fillStyle = '#fff'; x.fillRect(0, 0, c.width, c.height); x.fillStyle = '#000';
  for (var r = 0; r < n; r++) for (var k = 0; k < n; k++) if (qr.isDark(r, k)) x.fillRect(k * s, r * s, s, s);
})();
