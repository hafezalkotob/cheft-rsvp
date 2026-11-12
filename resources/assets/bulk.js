(() => {
    const form = document.getElementById('rsvp-bulk');
    const selectAll = form?.querySelector('[data-rsvp-select-all]');
    if (!form || !selectAll) return;

    const guests = () => Array.from(form.querySelectorAll('input[form="rsvp-bulk"][name="guest_ids[]"]:not(:disabled)'));
    const update = () => {
        const options = guests();
        const checked = options.filter(input => input.checked).length;
        selectAll.checked = options.length > 0 && checked === options.length;
        selectAll.indeterminate = checked > 0 && checked < options.length;
        selectAll.disabled = options.length === 0;
    };
    selectAll.addEventListener('change', () => {
        form.dataset.rsvpMatchAll = selectAll.checked ? '1' : '0';
        guests().forEach(input => { input.checked = selectAll.checked; });
        form.dispatchEvent(new Event('change'));
    });
    form.addEventListener('change', event => {
        if (event.target.matches('input[name="guest_ids[]"]')) form.dataset.rsvpMatchAll = '0';
        update();
    });
    update();
})();
