/* Capture photographique via l'API MediaDevices (module 6) */
(function () {
  'use strict';
  const box = document.getElementById('camera');
  if (!box) return;
  const video = box.querySelector('video');
  const preview = document.getElementById('photo-preview');
  const canvas = document.createElement('canvas');
  const dataInput = document.getElementById('photo_data');
  const btnStart = document.getElementById('cam-start');
  const btnShot = document.getElementById('cam-shot');
  const btnRetake = document.getElementById('cam-retake');
  const btnSave = document.getElementById('cam-save');
  const status = document.getElementById('cam-status');
  let stream = null;

  function setState(s) {
    btnShot.disabled = s !== 'live';
    btnRetake.classList.toggle('d-none', s !== 'captured');
    btnSave.disabled = s !== 'captured';
    video.classList.toggle('d-none', s === 'captured');
    preview.classList.toggle('d-none', s !== 'captured');
  }
  const fileInput = document.getElementById('cam-file');

  function warn(html) {
    status.innerHTML = html;
    status.className = 'small alert alert-warning py-2 mb-2';
  }
  const insecureMsg = 'La caméra est bloquée par le navigateur car l\'adresse <strong>' + location.origin.replace(/[<>&"]/g, '') + '</strong> n\'est pas sécurisée. '
    + 'Ouvrez l\'application en <strong>https://</strong> (Laragon : Menu → Apache → SSL → Enabled) ou par <strong>http://localhost/…</strong>. '
    + 'En attendant, utilisez « Importer une photo ».';

  async function start() {
    if (!window.isSecureContext) { warn(insecureMsg); return; }
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      warn('Ce navigateur ne permet pas l\'accès à la caméra. Utilisez « Importer une photo » ou un navigateur récent (Chrome, Edge, Firefox).');
      return;
    }
    try {
      stream = await navigator.mediaDevices.getUserMedia({ video: { width: { ideal: 1280 }, height: { ideal: 960 }, facingMode: 'user' }, audio: false });
      video.srcObject = stream;
      await video.play();
      status.className = 'small text-muted mb-2';
      status.textContent = 'Caméra active. Cadrez le visage dans le repère puis capturez.';
      setState('live');
    } catch (err) {
      const reasons = {
        NotAllowedError: 'l\'accès a été refusé. Cliquez sur l\'icône de caméra (ou du cadenas) dans la barre d\'adresse, autorisez la caméra pour ce site, puis rechargez la page.',
        NotFoundError: 'aucune caméra n\'est détectée sur ce poste. Vérifiez le branchement de la webcam.',
        NotReadableError: 'la caméra est déjà utilisée par une autre application (Teams, Zoom, appareil photo…). Fermez-la puis réessayez.',
        OverconstrainedError: 'la caméra ne prend pas en charge la résolution demandée.',
        SecurityError: 'l\'accès est bloqué par la configuration de sécurité du navigateur.'
      };
      if (err.name === 'OverconstrainedError') {
        try {
          stream = await navigator.mediaDevices.getUserMedia({ video: true, audio: false });
          video.srcObject = stream; await video.play(); setState('live');
          status.className = 'small text-muted mb-2';
          status.textContent = 'Caméra active.';
          return;
        } catch (e2) { err = e2; }
      }
      warn('Caméra indisponible : ' + (reasons[err.name] || (err.name + ' – ' + err.message)) + ' Vous pouvez aussi utiliser « Importer une photo ».');
    }
  }

  // Alternative : photo choisie dans un fichier (ou prise avec l'appareil sur tablette / téléphone)
  if (fileInput) {
    fileInput.addEventListener('change', () => {
      const f = fileInput.files && fileInput.files[0];
      if (!f) return;
      if (!/^image\/(jpeg|png|webp)$/.test(f.type)) { warn('Format non accepté : choisissez une image JPEG, PNG ou WebP.'); return; }
      const img = new Image();
      const url = URL.createObjectURL(f);
      img.onload = () => {
        const w = Math.min(640, img.naturalWidth), h = Math.round(w * img.naturalHeight / img.naturalWidth);
        canvas.width = w; canvas.height = h;
        canvas.getContext('2d').drawImage(img, 0, 0, w, h);
        URL.revokeObjectURL(url);
        stop();
        const data = canvas.toDataURL('image/jpeg', 0.85);
        preview.src = data; dataInput.value = data;
        status.className = 'small text-muted mb-2';
        status.textContent = 'Photo importée : vérifiez-la puis validez.';
        setState('captured');
        btnRetake.classList.add('d-none');
      };
      img.onerror = () => { URL.revokeObjectURL(url); warn('Image illisible.'); };
      img.src = url;
    });
  }
  function stop() { if (stream) { stream.getTracks().forEach(t => t.stop()); stream = null; } }
  function shot() {
    const w = 640, h = Math.round(640 * (video.videoHeight / video.videoWidth || 0.75));
    canvas.width = w; canvas.height = h;
    canvas.getContext('2d').drawImage(video, 0, 0, w, h);
    const data = canvas.toDataURL('image/jpeg', 0.85);
    preview.src = data; dataInput.value = data;
    status.textContent = 'Prévisualisation : validez ou reprenez la photographie.';
    setState('captured');
  }
  btnStart.addEventListener('click', start);
  btnShot.addEventListener('click', shot);
  btnRetake.addEventListener('click', () => { dataInput.value = ''; setState('live'); status.textContent = 'Caméra active.'; });
  window.addEventListener('beforeunload', stop);
  document.getElementById('photo-form')?.addEventListener('submit', stop);
  setState('idle');
  if (!window.isSecureContext) { warn(insecureMsg); btnStart.disabled = true; }
})();
