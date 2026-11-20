(() => {
    if (!document.querySelector('[data-rsvp-followup-reopen]')) return;
    const dialog = document.getElementById('rsvp-followup');
    if (!dialog?.showModal || dialog.open) return;
    dialog.showModal();
    document.documentElement.classList.add('ui-dialog-open');
    window.CheftDateTime?.prepareDialog(dialog);
    dialog.querySelector('[aria-invalid="true"]')?.focus();
})();
