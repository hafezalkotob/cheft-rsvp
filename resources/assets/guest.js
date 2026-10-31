(() => {
  const form = document.querySelector('[data-rsvp-reservation]');
  if (form) {
    const companions = form.querySelector('[data-rsvp-companions]');
    const update = () => form.querySelectorAll('[data-rsvp-slot]').forEach(label => {
      const full = Number(label.dataset.available) < 1 + Number(companions.value);
      const radio = label.querySelector('input'); radio.disabled = full;
      if (full) radio.checked = false;
      label.querySelector('[data-full-label]').hidden = !full;
    });
    companions.addEventListener('change', update); update();
  }
  document.querySelector('[data-rsvp-print]')?.addEventListener('click', () => window.print());
  document.querySelectorAll('[data-rsvp-confirm]').forEach(form => form.addEventListener('submit', e => {
    if (Number(form.dataset.rsvpCancelUntil) <= Date.now()) {
      e.preventDefault(); form.querySelector('button[type="submit"]').disabled = true; return;
    }
    if (!window.confirm(form.dataset.rsvpConfirm)) e.preventDefault();
  }));
  document.querySelectorAll('[data-rsvp-cancel-until]').forEach(form => {
    const until = Number(form.dataset.rsvpCancelUntil);
    if (!Number.isFinite(until)) return;
    const update = () => {
      const remaining = until - Date.now();
      if (remaining <= 0) { form.querySelector('button[type="submit"]').disabled = true; return; }
      window.setTimeout(update, Math.min(remaining, 60000));
    };
    update();
  });
})();
