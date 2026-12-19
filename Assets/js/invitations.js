/* Pré-enregistrement : affichage des QR codes (qrcode-generator) et lecture par caméra (jsQR) */
(function () {
  'use strict';

  // 1. QR codes : <div data-qr="CODE"></div>
  document.querySelectorAll('[data-qr]').forEach(function (el) {
    if (typeof qrcode !== 'function') return;
    var q = qrcode(0, 'M');
    q.addData(el.getAttribute('data-qr'));
    q.make();
    el.innerHTML = q.createSvgTag({ cellSize: 6, margin: 2, scalable: true, alt: 'QR code ' + el.getAttribute('data-qr') });
  });

  // Copier un texte : <button data-copy="#id">
  document.querySelectorAll('[data-copy]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var src = document.querySelector(btn.getAttribute('data-copy'));
      if (!src) return;
      var text = src.value !== undefined ? src.value : src.textContent;
      var done = function () { var t = btn.innerHTML; btn.innerHTML = '<i class="bi bi-check2"></i> Copié'; setTimeout(function () { btn.innerHTML = t; }, 1600); };
      if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(text).then(done);
      } else {
        src.select && src.select();
        document.execCommand('copy');
        done();
      }
    });
  });

  // Impression : <button data-print>
  document.querySelectorAll('[data-print]').forEach(function (b) { b.addEventListener('click', function () { window.print(); }); });

  // 2. Lecture du QR code par la caméra du poste d'accueil
  var box = document.getElementById('qr-scan');
  if (!box) return;
  var video = box.querySelector('video');
  var canvas = document.createElement('canvas');
  var ctx = canvas.getContext('2d', { willReadFrequently: true });
  var form = document.getElementById('scan-form');
  var input = document.getElementById('scan-code');
  var status = document.getElementById('scan-status');
  var btn = document.getElementById('scan-start');
  var stream = null;

  function stop() {
    if (stream) stream.getTracks().forEach(function (t) { t.stop(); });
    stream = null;
    box.classList.add('d-none');
  }
  function tick() {
    if (!stream) return;
    if (video.readyState === video.HAVE_ENOUGH_DATA) {
      canvas.width = video.videoWidth;
      canvas.height = video.videoHeight;
      ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
      var img = ctx.getImageData(0, 0, canvas.width, canvas.height);
      var found = window.jsQR ? jsQR(img.data, img.width, img.height, { inversionAttempts: 'attemptBoth' }) : null;
      if (found && found.data) {
        stop();
        input.value = found.data;
        status.textContent = 'QR code lu : ' + found.data;
        form.submit();
        return;
      }
    }
    requestAnimationFrame(tick);
  }
  btn && btn.addEventListener('click', function () {
    if (stream) { stop(); return; }
    if (!window.isSecureContext || !navigator.mediaDevices) {
      status.innerHTML = 'Caméra indisponible : ouvrez l\'application en <strong>https://</strong> ou par <strong>http://localhost</strong>. Vous pouvez saisir le code ou utiliser une douchette.';
      status.className = 'small alert alert-warning py-2';
      return;
    }
    navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false }).then(function (s) {
      stream = s;
      video.srcObject = s;
      video.setAttribute('playsinline', '');
      video.play();
      box.classList.remove('d-none');
      status.textContent = 'Présentez le QR code du visiteur devant la caméra…';
      status.className = 'small text-muted';
      requestAnimationFrame(tick);
    }).catch(function (e) {
      status.textContent = 'Caméra inaccessible (' + e.name + '). Saisissez le code ou utilisez une douchette.';
      status.className = 'small alert alert-warning py-2';
    });
  });
})();
