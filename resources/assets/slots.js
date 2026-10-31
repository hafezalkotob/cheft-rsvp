(() => {
    const holder = document.querySelector('[data-rsvp-slot-reopen], [data-rsvp-event-reopen], [data-rsvp-user-reopen]');
    if (!holder) return;
    const isUser = holder.hasAttribute('data-rsvp-user-reopen');
    const isEvent = holder.hasAttribute('data-rsvp-event-reopen');
    const key = isEvent ? holder.dataset.rsvpEventReopen : holder.dataset.rsvpSlotReopen;
    if (!isUser && key !== 'new' && !/^edit-[0-9]+$/.test(key)) return;
    const dialog = document.getElementById(isUser ? 'rsvp-user-picker' : `rsvp-${isEvent ? 'event' : 'slot'}-${key}`);
    if (!dialog?.showModal) return;
    dialog.showModal();
    document.documentElement.classList.add('ui-dialog-open');
    window.CheftDateTime?.prepareDialog(dialog);
    dialog.querySelector('[aria-invalid="true"]')?.focus();
})();
