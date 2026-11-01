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
    more.className = 'button button--secondary';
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
            rows.forEach(row => {
                const checkbox = row.querySelector('input[name="guest_ids[]"]');
                if (!checkbox || !Array.from(body.querySelectorAll('input[name="guest_ids[]"]')).some(input => input.value === checkbox.value)) {
                    body.appendChild(document.importNode(row, true));
                }
            });
            next = page.querySelector('#rsvp-picker-pagination a[rel="next"]')?.href;
            const selectAll = document.querySelector('[data-rsvp-select-all]');
            if (selectAll) selectAll.checked = false;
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
