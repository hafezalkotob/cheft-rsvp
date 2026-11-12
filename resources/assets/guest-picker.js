(() => {
    const form = document.getElementById('rsvp-bulk');
    const count = form?.querySelector('[data-rsvp-selected-count]');
    const warning = form?.querySelector('[data-rsvp-selection-limit-message]');
    const status = form?.querySelector('[data-rsvp-match-status]');
    const submit = form?.querySelector('button[type="submit"]');
    const limit = Number(form?.dataset.rsvpSelectionLimit);
    if (!form || !count || !warning || !status || !submit || !limit) return;

    const field = 'guest_ids[]';
    const locale = document.documentElement.lang.replaceAll('_', '-') || undefined;
    let running = false;
    let added = 0;
    let run = null;
    const selected = () => form.querySelectorAll('input[name="guest_ids[]"]:checked:not(:disabled)').length;
    const update = () => {
        const size = selected();
        const matching = form.dataset.rsvpMatchAll === '1';
        count.textContent = count.dataset.label.replace(':count', size.toLocaleString(locale));
        count.hidden = matching || size === 0;
        warning.hidden = matching || size <= limit;
    };
    form.addEventListener('change', update);
    form.addEventListener('submit', event => {
        if (form.dataset.rsvpMatchAll === '1' && window.fetch) {
            event.preventDefault();
            if (!running) addMatching();
        } else if (selected() > limit) {
            event.preventDefault();
            update();
        }
    });
    form.addEventListener('formdata', ({formData}) => {
        const ids = formData.getAll(field);
        if (!ids.length) return;
        formData.delete(field);
        formData.set('guest_selection', ids.join(','));
    });

    async function addMatching() {
        running = true;
        submit.disabled = true;
        status.hidden = false;
        const show = key => {
            status.textContent = form.dataset[key].replace(':count', added.toLocaleString(locale));
        };
        show('rsvpMatchRunning');
        try {
            while (true) {
                const body = run ? {run} : {q: form.dataset.rsvpMatchQuery || null, club_level_id: form.dataset.rsvpMatchLevel || null};
                const response = await fetch(form.dataset.rsvpMatchUrl, {
                    method: 'POST', credentials: 'same-origin', redirect: 'error',
                    headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': form.elements._token.value},
                    body: JSON.stringify(body),
                });
                if (!response.ok) throw new Error('Batch failed');
                const result = await response.json();
                if (!Number.isInteger(result.added) || result.added < 0 || result.added > limit
                    || typeof result.more !== 'boolean' || (result.more && (!result.added || typeof result.run !== 'string' || !result.run))) {
                    throw new Error('Invalid batch response');
                }
                added += result.added;
                run = result.run;
                if (!result.more) {
                    show('rsvpMatchComplete');
                    window.location.assign(form.dataset.rsvpReturnUrl);
                    return;
                }
                show('rsvpMatchRunning');
            }
        } catch {
            run = null;
            show('rsvpMatchFailed');
        } finally {
            running = false;
            submit.disabled = false;
        }
    }
    update();
})();

(() => {
    const table = document.getElementById('rsvp-guest-candidates');
    const pagination = document.getElementById('rsvp-picker-pagination');
    const config = document.querySelector('[data-rsvp-lazy-config]');
    if (!table || !pagination || !config || !window.fetch || !window.IntersectionObserver) return;
    const wrap = table.closest('[data-ui-table-scroll]');
    const body = table.tBodies[0];
    let next = pagination.querySelector('a[rel="next"]')?.href;
    if (!wrap || !body || !next) return;
    const more = document.createElement('button');
    more.type = 'button';
    more.className = 'button button-secondary';
    more.textContent = config.dataset.retry;
    wrap.appendChild(more);
    pagination.hidden = true;
    let busy = false;
    let failed = false;
    const observer = new IntersectionObserver(entries => {
        if (!failed && entries.some(entry => entry.isIntersecting)) load();
    }, {root: wrap, rootMargin: '160px'});
    async function load() {
        if (busy || !next) return;
        const url = new URL(next, location.href);
        if (url.origin !== location.origin || url.pathname !== location.pathname) return;
        busy = true;
        more.disabled = true;
        more.textContent = config.dataset.loading;
        try {
            const response = await fetch(url.href, {credentials: 'same-origin', headers: {'Accept': 'text/html'}});
            if (!response.ok || new URL(response.url).pathname !== location.pathname) throw new Error('Request failed');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const rows = page.querySelectorAll('#rsvp-guest-candidates tbody tr');
            if (!rows.length) throw new Error('Missing results');
            const loaded = new Set(Array.from(body.querySelectorAll('input[name="guest_ids[]"]'), input => input.value));
            rows.forEach(row => {
                const checkbox = row.querySelector('input[name="guest_ids[]"]');
                if (checkbox && !loaded.has(checkbox.value)) {
                    loaded.add(checkbox.value);
                    body.appendChild(document.importNode(row, true));
                }
            });
            next = page.querySelector('#rsvp-picker-pagination a[rel="next"]')?.href;
            if (document.getElementById('rsvp-bulk')?.dataset.rsvpMatchAll === '1') {
                body.querySelectorAll('input[name="guest_ids[]"]').forEach(input => { input.checked = true; });
            }
            table.dispatchEvent(new Event('change', {bubbles: true}));
            failed = false;
            if (!next) { observer.disconnect(); more.remove(); }
            else { observer.unobserve(more); observer.observe(more); }
        } catch {
            failed = true;
        } finally {
            busy = false;
            more.disabled = false;
            more.textContent = config.dataset.retry;
        }
    }
    more.addEventListener('click', () => { failed = false; load(); });
    observer.observe(more);
})();
