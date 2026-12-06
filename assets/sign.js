/* Yard sign: draws the QR code and wires the print button (no inline scripts, for the CSP). */
(function () {
  'use strict';
  var box = document.getElementById('qr');
  if (box && window.qrcode) {
    var qr = qrcode(0, 'M');
    qr.addData(box.getAttribute('data-url'));
    qr.make();
    box.innerHTML = qr.createSvgTag({ cellSize: 10, margin: 0, scalable: true });
    var svg = box.querySelector('svg');
    if (svg) { svg.setAttribute('width', '100%'); svg.setAttribute('height', '100%'); svg.setAttribute('role', 'img'); }
  }
  var p = document.getElementById('print');
  if (p) p.onclick = function () { window.print(); };
})();
