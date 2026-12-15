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
  async function start() {
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      status.textContent = 'Ce navigateur ne permet pas l\'accès à la caméra (HTTPS ou localhost requis).';
      return;
    }
    try {
      stream = await navigator.mediaDevices.getUserMedia({ video: { width: { ideal: 1280 }, height: { ideal: 960 }, facingMode: 'user' }, audio: false });
      video.srcObject = stream;
      await video.play();
      status.textContent = 'Caméra active. Cadrez le visage dans le repère puis capturez.';
      setState('live');
    } catch (err) {
      status.textContent = 'Accès à la caméra refusé ou indisponible : ' + err.message;
    }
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
})();
