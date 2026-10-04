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
    if (!window.confirm(form.dataset.rsvpConfirm)) e.preventDefault();
  }));
})();
