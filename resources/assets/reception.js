(() => {
  const video = document.getElementById('rsvp-video');
  const canvas = document.getElementById('rsvp-canvas');
  const status = document.getElementById('rsvp-camera-status');
  const start = document.getElementById('rsvp-camera-start');
  const stopButton = document.getElementById('rsvp-camera-stop');
  const identifier = document.getElementById('identifier');
  let stream, frame, running = false, last = 0, generation = 0;
  const stop = () => {
    generation++; running = false; cancelAnimationFrame(frame);
    stream?.getTracks().forEach(track => track.stop()); stream = null;
    video.srcObject = null; video.hidden = true; start.hidden = false; start.disabled = false; stopButton.hidden = true;
  };
  const scan = time => {
    if (!running) return;
    if (time - last > 180 && video.readyState >= 2) {
      last = time;
      const scale = Math.min(1, 640 / video.videoWidth);
      canvas.width = Math.round(video.videoWidth * scale); canvas.height = Math.round(video.videoHeight * scale);
      const context = canvas.getContext('2d', {willReadFrequently: true});
      context.drawImage(video, 0, 0, canvas.width, canvas.height);
      const pixels = context.getImageData(0, 0, canvas.width, canvas.height);
      const result = window.jsQR(pixels.data, canvas.width, canvas.height, {inversionAttempts: 'attemptBoth'});
      if (result && /^CHEFT-RSVP:[A-Za-z0-9]{64}$/.test(result.data)) {
        identifier.value = result.data; stop(); status.textContent = status.dataset.found;
        identifier.focus(); return;
      }
    }
    frame = requestAnimationFrame(scan);
  };
  start?.addEventListener('click', async () => {
    start.disabled = true; status.textContent = status.dataset.loading;
    const thisGeneration = ++generation;
    try {
      if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia || !window.jsQR) throw new Error('Unavailable');
      const next = await navigator.mediaDevices.getUserMedia({video: {facingMode: {ideal: 'environment'}}, audio: false});
      if (thisGeneration !== generation) { next.getTracks().forEach(track => track.stop()); return; }
      stream = next; video.srcObject = stream; video.hidden = false; await video.play();
      running = true; start.hidden = true; stopButton.hidden = false; status.textContent = status.dataset.ready;
      frame = requestAnimationFrame(scan);
    } catch (_) { stop(); status.textContent = status.dataset.error; }
  });
  stopButton?.addEventListener('click', stop);
  window.addEventListener('pagehide', stop);
  document.addEventListener('visibilitychange', () => { if (document.hidden) stop(); });
  document.getElementById('rsvp-lookup')?.addEventListener('submit', stop);
})();
