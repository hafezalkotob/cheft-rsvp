(() => {
    const holder = document.querySelector('[data-rsvp-slot-reopen], [data-rsvp-event-reopen], [data-rsvp-guest-reopen]');
    if (!holder) return;
    const isGuest = holder.hasAttribute('data-rsvp-guest-reopen');
    const isEvent = holder.hasAttribute('data-rsvp-event-reopen');
    const key = isEvent ? holder.dataset.rsvpEventReopen : holder.dataset.rsvpSlotReopen;
    if (!isGuest && key !== 'new' && !/^edit-[0-9]+$/.test(key)) return;
    const dialog = document.getElementById(isGuest ? 'rsvp-guest-picker' : `rsvp-${isEvent ? 'event' : 'slot'}-${key}`);
    if (!dialog?.showModal) return;
    dialog.showModal();
    document.documentElement.classList.add('ui-dialog-open');
    window.CheftDateTime?.prepareDialog(dialog);
    dialog.querySelector('[aria-invalid="true"]')?.focus();
})();
