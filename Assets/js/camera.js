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
  const esc = t => String(t).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  const httpsUrl = 'https://' + location.hostname + location.pathname + location.search;
  const insecureMsg = 'La caméra est bloquée par le navigateur car l\'adresse <strong>' + esc(location.origin) + '</strong> n\'est pas sécurisée (http). '
    + '<a href="' + esc(httpsUrl) + '" class="alert-link">Ouvrir cette page en HTTPS</a> '
    + '(Laragon : Menu → Apache → SSL → Enabled). En attendant, utilisez « Importer une photo ».';

  // Informations techniques affichées en cas d'échec, pour le diagnostic à distance
  async function techInfo(err) {
    const parts = ['adresse ' + location.protocol + '//' + location.host, 'contexte sécurisé : ' + (window.isSecureContext ? 'oui' : 'non')];
    parts.push('API caméra : ' + (navigator.mediaDevices && navigator.mediaDevices.getUserMedia ? 'oui' : 'non'));
    try {
      if (navigator.permissions) { parts.push('autorisation : ' + (await navigator.permissions.query({ name: 'camera' })).state); }
    } catch (e) { /* navigateur sans cette API */ }
    try {
      if (navigator.mediaDevices && navigator.mediaDevices.enumerateDevices) {
        parts.push('caméras détectées : ' + (await navigator.mediaDevices.enumerateDevices()).filter(d => d.kind === 'videoinput').length);
      }
    } catch (e) { /* ignoré */ }
    if (err) parts.push('erreur : ' + err.name + (err.message ? ' – ' + err.message : ''));
    return '<div class="mt-1 text-body-secondary" style="font-size:.75rem">Détails techniques : ' + esc(parts.join(' · ')) + '</div>';
  }

  let deviceId = null;
  let blackTimer = null;

  // Image presque entièrement noire : cache de confidentialité fermé, touche « caméra » désactivée,
  // caméra coupée par Windows (le pilote envoie alors une image noire, parfois avec une caméra barrée).
  function frameIsBlack() {
    if (!video.videoWidth) return false;
    const c = document.createElement('canvas'); c.width = 64; c.height = 48;
    const ctx = c.getContext('2d', { willReadFrequently: true });
    ctx.drawImage(video, 0, 0, 64, 48);
    const d = ctx.getImageData(0, 0, 64, 48).data;
    let dark = 0;
    for (let i = 0; i < d.length; i += 4) { if (0.299 * d[i] + 0.587 * d[i + 1] + 0.114 * d[i + 2] < 35) dark++; }
    return dark / (d.length / 4) > 0.8;
  }
  const blackMsg = 'La caméra est active mais envoie une <strong>image noire</strong> : elle est coupée au niveau du matériel ou de Windows. '
    + 'Vérifiez : <strong>1.</strong> le cache de confidentialité de la webcam (petit volet au-dessus de l\'écran) ; '
    + '<strong>2.</strong> la touche « caméra » du clavier (souvent F8 ou F10, icône de caméra barrée) ; '
    + '<strong>3.</strong> Windows : Paramètres → Confidentialité et sécurité → Caméra (accès activé). '
    + 'Si le poste a plusieurs caméras, choisissez-en une autre dans la liste.';
  function watchBlack() {
    clearTimeout(blackTimer);
    blackTimer = setTimeout(() => {
      if (stream && frameIsBlack()) { warn(blackMsg); }
    }, 1500);
  }

  // Liste des caméras du poste (affichée s'il y en a plusieurs)
  async function fillCameraList() {
    if (!navigator.mediaDevices.enumerateDevices) return;
    const cams = (await navigator.mediaDevices.enumerateDevices()).filter(d => d.kind === 'videoinput');
    let sel = document.getElementById('cam-select');
    if (cams.length < 2) { if (sel) sel.remove(); return; }
    if (!sel) {
      sel = document.createElement('select');
      sel.id = 'cam-select';
      sel.className = 'form-select form-select-sm mb-2';
      sel.title = 'Caméra utilisée';
      status.after(sel);
      sel.addEventListener('change', () => { deviceId = sel.value; stop(); start(); });
    }
    const active = stream && stream.getVideoTracks()[0] ? stream.getVideoTracks()[0].getSettings().deviceId : deviceId;
    sel.innerHTML = '';
    cams.forEach((c, i) => {
      const o = document.createElement('option');
      o.value = c.deviceId; o.textContent = c.label || ('Caméra ' + (i + 1));
      if (c.deviceId === active) o.selected = true;
      sel.appendChild(o);
    });
  }

  async function start() {
    if (!window.isSecureContext) { warn(insecureMsg + await techInfo()); return; }
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      warn('Ce navigateur ne permet pas l\'accès à la caméra. Utilisez « Importer une photo » ou un navigateur récent (Chrome, Edge, Firefox).' + await techInfo());
      return;
    }
    btnStart.disabled = true;
    status.className = 'small alert alert-info py-2 mb-2';
    status.textContent = 'Demande d\'accès à la caméra… Si le navigateur affiche une fenêtre « Autoriser la caméra », cliquez sur « Autoriser ».';
    try {
      try {
        const v = { width: { ideal: 1280 }, height: { ideal: 960 } };
        if (deviceId) v.deviceId = { exact: deviceId };
        stream = await navigator.mediaDevices.getUserMedia({ video: v, audio: false });
      } catch (first) {
        if (first.name !== 'OverconstrainedError' && first.name !== 'NotReadableError') throw first;
        stream = await navigator.mediaDevices.getUserMedia({ video: deviceId ? { deviceId: { exact: deviceId } } : true, audio: false }); // réglages minimaux
      }
      video.srcObject = stream;
      await video.play();
      status.className = 'small text-muted mb-2';
      status.textContent = 'Caméra active. Cadrez le visage dans le repère puis cliquez sur « Capturer ».';
      setState('live');
      fillCameraList().catch(() => {});
      watchBlack();
    } catch (err) {
      const reasons = {
        NotAllowedError: 'l\'accès a été refusé. Cliquez sur l\'icône du cadenas (ou de caméra) à gauche de l\'adresse, mettez « Caméra » sur « Autoriser », puis rechargez la page. Sous Windows, vérifiez aussi Paramètres → Confidentialité → Caméra (accès autorisé aux applications de bureau).',
        NotFoundError: 'aucune caméra n\'est détectée sur ce poste. Vérifiez le branchement de la webcam.',
        NotReadableError: 'la caméra est déjà utilisée par une autre application (Teams, Zoom, Appareil photo…) ou bloquée par Windows. Fermez ces applications puis réessayez.',
        OverconstrainedError: 'la caméra ne prend pas en charge les réglages demandés.',
        SecurityError: 'l\'accès est bloqué par la configuration de sécurité du navigateur (certificat HTTPS non approuvé ?).',
        AbortError: 'la caméra n\'a pas pu démarrer.',
        NotSupportedError: 'l\'accès à la caméra est désactivé pour ce site ou par le navigateur. Vérifiez les autorisations du site (icône du cadenas → Caméra → Autoriser).'
      };
      warn('Caméra indisponible : ' + (reasons[err.name] || 'erreur inattendue.') + ' Vous pouvez utiliser « Importer une photo ».' + await techInfo(err));
    } finally {
      btnStart.disabled = false;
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
  function stop() { clearTimeout(blackTimer); if (stream) { stream.getTracks().forEach(t => t.stop()); stream = null; } }
  function shot() {
    if (frameIsBlack()) { warn(blackMsg + ' <br>La capture a été annulée pour ne pas enregistrer une photo inutilisable.'); return; }
    const w = 640, h = Math.round(640 * (video.videoHeight / video.videoWidth || 0.75));
    canvas.width = w; canvas.height = h;
    canvas.getContext('2d').drawImage(video, 0, 0, w, h);
    const data = canvas.toDataURL('image/jpeg', 0.85);
    preview.src = data; dataInput.value = data;
    status.className = 'small text-muted mb-2';
    status.textContent = 'Prévisualisation : validez ou reprenez la photographie.';
    setState('captured');
  }
  btnStart.addEventListener('click', start);
  btnShot.addEventListener('click', shot);
  btnRetake.addEventListener('click', () => {
    dataInput.value = '';
    if (!stream) { setState('idle'); start(); return; } // photo importée : relancer la caméra
    setState('live'); status.className = 'small text-muted mb-2'; status.textContent = 'Caméra active.'; watchBlack();
  });
  window.addEventListener('beforeunload', stop);
  document.getElementById('photo-form')?.addEventListener('submit', stop);
  setState('idle');
  if (!window.isSecureContext) { warn(insecureMsg); }
})();
