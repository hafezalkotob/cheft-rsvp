document.querySelector('[data-rsvp-select-all]')?.addEventListener('change', event => {
    document.querySelectorAll('input[form="rsvp-bulk"][name="user_ids[]"]').forEach(input => { if (!input.disabled) input.checked = event.target.checked; });
});
