(() => {
    const form = document.querySelector('[data-rsvp-companion-form]');
    if (!form) return;
    const toggle = form.querySelector('[data-guest-switch]');
    const holder = form.querySelector('[data-guest-rows]');
    const template = form.querySelector('[data-guest-template]');
    const maximum = Math.max(0, Number(form.dataset.maximum) || 0);
    if (!toggle || !holder || !template) return;
    const rows = () => Array.from(holder.querySelectorAll('[data-guest-row]'));
    const update = () => {
        const enabled = toggle.checked && maximum > 0;
        holder.hidden = !enabled;
        rows().forEach((row, index) => {
            row.querySelectorAll('input').forEach(input => {
                input.disabled = !enabled;
                input.required = enabled;
                input.name = input.name.replace(/guests\[(?:\d+|__INDEX__)\]/, `guests[${index}]`);
            });
            row.querySelectorAll('[id], label[for]').forEach(element => {
                for (const attr of ['id', 'for']) {
                    const value = element.getAttribute(attr);
                    if (value) element.setAttribute(attr, value.replace(/rsvp-guest-(?:\d+|__INDEX__)-/, `rsvp-guest-${index}-`));
                }
            });
            row.querySelector('[data-guest-remove]').hidden = index === 0;
            row.querySelector('[data-guest-add]').disabled = !enabled || rows().length >= maximum;
        });
    };
    toggle.addEventListener('change', update);
    form.addEventListener('click', event => {
        const add = event.target.closest('[data-guest-add]');
        const remove = event.target.closest('[data-guest-remove]');
        if (add && toggle.checked && rows().length < maximum) {
            holder.appendChild(template.content.cloneNode(true));
            update();
            rows().at(-1)?.querySelector('input')?.focus();
        } else if (remove) {
            const row = remove.closest('[data-guest-row]');
            if (row && row !== rows()[0]) { row.remove(); update(); }
        }
    });
    update();
})();
