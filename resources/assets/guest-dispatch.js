/* Module-owned progressive guest loading and sequential, retryable dispatch. */
(() => {
    'use strict';

    // State advances only after a complete, validated response. Replaying an unacknowledged
    // request is safe: the server locks each invitation and never launches it twice.
    async function processBatches(state, request, progress) {
        while (state.cursor < state.total) {
            const items = state.run ? null : state.items.slice(state.cursor, state.cursor + 100);
            const payload = state.run ? {run: state.run, cursor: state.cursor} : {
                invitation_ids: items.map(item => item.id),
                methods: Object.fromEntries(items.map(item => [item.id, item.methods])),
                addresses: Object.fromEntries(items.map(item => [item.id, item.address || null])),
            };
            const result = await request({...payload, confirmed: true});
            const expected = Math.min(100, state.total - state.cursor);
            if (result.processed !== expected || result.cursor !== (state.run ? state.cursor + expected : expected)
                || !Number.isInteger(result.ready) || result.ready < 0 || result.ready > expected
                || !Array.isArray(result.failures) || result.ready + result.failures.length !== expected
                || result.failures.some(item => !Number.isInteger(item.id) || typeof item.name !== 'string' || typeof item.reason !== 'string')
                || result.more !== (Boolean(state.run) && state.cursor + expected < state.total)) {
                throw new Error('Invalid batch response');
            }
            state.cursor += result.processed;
            state.ready += result.ready;
            state.failures.push(...result.failures);
            progress(state);
        }
    }
    if (typeof module !== 'undefined' && module.exports) module.exports = {processBatches};
    if (typeof document === 'undefined') return;

    let cleanup = () => {};
    const locale = document.documentElement.lang.replaceAll('_', '-') || undefined;
    const format = (template, values) => Object.entries(values).reduce((text, [key, value]) => text.replaceAll(':' + key, Number(value).toLocaleString(locale)), template);

    function mount() {
        cleanup();
        const form = document.getElementById('rsvp-dispatch');
        const table = document.getElementById('rsvp-invitation-table');
        if (!form || !table || !window.fetch) return;
        const area = form.closest('#rsvp-invitation-results');
        const config = form.querySelector('[data-rsvp-autoload]');
        const more = form.querySelector('[data-rsvp-load-more]');
        const body = table.tBodies[0];
        const all = form.querySelector('#all-pending');
        const header = form.querySelector('#rsvp-select-loaded');
        const confirm = form.querySelector('#launch-confirmation');
        const launch = form.querySelector('[data-rsvp-launch]');
        const count = form.querySelector('[data-rsvp-dispatch-count]');
        const status = form.querySelector('[data-rsvp-dispatch-progress]');
        const bar = form.querySelector('[data-rsvp-progress-bar]');
        const error = form.querySelector('[data-rsvp-dispatch-error]');
        const failures = form.querySelector('[data-rsvp-failures]');
        const retry = form.querySelector('[data-rsvp-retry]');
        const refresh = form.querySelector('[data-rsvp-refresh]');
        const loadController = new AbortController();
        let observer;
        let next = config.dataset.next;
        let loading = false;
        let loadFailed = false;
        let running = false;
        let state = null;
        let started = false;
        let disposed = false;
        const recipients = () => [...form.querySelectorAll('input[name="invitation_ids[]"]')];
        const selected = () => recipients().filter(input => input.checked);
        const update = () => {
            const options = recipients();
            const size = selected().length;
            count.textContent = all.checked ? all.labels[0].textContent.trim() : format(form.dataset.selectedLabel, {count: size});
            header.checked = options.length > 0 && options.length === size;
            header.indeterminate = size > 0 && size < options.length;
            header.disabled = all.checked || !options.length || started;
            launch.disabled = started || form.dataset.available !== '1' || !confirm.checked || (!all.checked && !size);
            recipients().forEach(input => { input.disabled = all.checked || started; });
            form.querySelectorAll('[name^="methods["], [name^="addresses["]').forEach(input => { input.disabled = all.checked || started; });
        };
        header.addEventListener('change', () => { recipients().forEach(input => { input.checked = header.checked; }); update(); });
        form.addEventListener('change', update);
        const loaded = () => {
            config.querySelector('[data-rsvp-loaded]').textContent = format(config.dataset.label, {
                loaded: body.querySelectorAll('[data-rsvp-invitation-id]').length, total: config.dataset.total,
            });
        };
        async function load() {
            if (loading || !next || disposed || started || area.getAttribute('aria-busy') === 'true') return;
            const url = new URL(next, location.href);
            if (url.origin !== location.origin || url.pathname !== location.pathname) return;
            url.searchParams.set('guests_fragment', '1');
            loading = true;
            config.querySelector('[data-rsvp-load-error]').hidden = true;
            more.setAttribute('aria-disabled', 'true');
            more.textContent = config.dataset.loading;
            try {
                const response = await fetch(url.href, {credentials: 'same-origin', redirect: 'error', signal: loadController.signal, headers: {Accept: 'application/json'}});
                if (!response.ok) throw new Error('Guest loading failed');
                const result = await response.json();
                if (typeof result.rows !== 'string' || !(result.next === null || typeof result.next === 'string') || !Number.isInteger(result.total)) throw new Error('Invalid guest response');
                if (disposed || started) return;
                const parsed = new DOMParser().parseFromString('<table><tbody>' + result.rows + '</tbody></table>', 'text/html');
                const rows = [...parsed.querySelectorAll('tr[data-rsvp-invitation-id]')];
                const known = new Set([...body.querySelectorAll('[data-rsvp-invitation-id]')].map(row => row.dataset.rsvpInvitationId));
                let appended = 0;
                rows.forEach(row => {
                    if (!known.has(row.dataset.rsvpInvitationId)) {
                        known.add(row.dataset.rsvpInvitationId);
                        body.appendChild(document.importNode(row, true));
                        appended++;
                    }
                });
                if (result.next && (!appended || result.next === next)) throw new Error('Guest pagination did not advance');
                next = result.next;
                config.dataset.total = result.total;
                more.hidden = !next;
                if (!next) observer?.disconnect();
                else { observer?.unobserve(more); observer?.observe(more); }
                loadFailed = false;
                loaded();
                update();
                window.CheftMobileLists?.refresh();
            } catch (exception) {
                if (exception.name !== 'AbortError') { loadFailed = true; config.querySelector('[data-rsvp-load-error]').hidden = false; }
            } finally {
                loading = false;
                more.removeAttribute('aria-disabled');
                more.textContent = config.dataset.retry;
            }
        }
        more?.addEventListener('click', event => { event.preventDefault(); loadFailed = false; load(); });
        if (more && window.IntersectionObserver) {
            observer = new IntersectionObserver(entries => {
                if (!loadFailed && entries.some(entry => entry.isIntersecting)) load();
            }, {rootMargin: '240px'});
            observer.observe(more);
        }
        const request = async (url, payload) => {
            const response = await fetch(url, {
                method: 'POST', credentials: 'same-origin', redirect: 'error',
                headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': form.elements._token.value},
                body: JSON.stringify(payload),
            });
            if (!response.ok) {
                const result = await response.json().catch(() => null);
                const message = result?.errors ? Object.values(result.errors).flat().join(' ') : '';
                throw new Error(message || form.dataset.errorLabel);
            }
            return response.json();
        };
        const progress = () => {
            status.hidden = false;
            bar.hidden = false;
            bar.max = state.total;
            bar.value = state.cursor;
            status.textContent = format(form.dataset.progressLabel, {done: state.cursor, total: state.total});
            failures.hidden = !state.failures.length;
            failures.querySelector('ul').replaceChildren(...state.failures.map(item => {
                const li = document.createElement('li');
                li.textContent = item.name + ': ' + item.reason;
                return li;
            }));
        };
        const lock = () => {
            started = true;
            observer?.disconnect();
            loadController.abort();
            more?.setAttribute('hidden', '');
            form.querySelectorAll('input, select, button[type="submit"]').forEach(input => { input.disabled = true; });
            document.querySelectorAll('.rsvp-guests-toolbar input, .rsvp-guests-toolbar select, .rsvp-guests-toolbar button').forEach(input => { input.disabled = true; });
        };
        async function send() {
            if (running || disposed) return;
            running = true;
            retry.hidden = true;
            error.hidden = true;
            refresh.hidden = true;
            status.hidden = false;
            status.textContent = format(form.dataset.progressLabel, {done: state.cursor, total: state.total});
            try {
                if (state.all && !state.run) {
                    const snapshot = await request(form.dataset.startUrl, {confirmed: true});
                    if (typeof snapshot.run !== 'string' || snapshot.run.length !== 64 || !Number.isInteger(snapshot.total) || snapshot.total < 1) throw new Error(form.dataset.errorLabel);
                    state.run = snapshot.run;
                    state.total = snapshot.total;
                }
                progress();
                await processBatches(state, payload => request(form.dataset.batchUrl, payload), progress);
                status.textContent = format(form.dataset.completeLabel, {done: state.cursor, ready: state.ready, failed: state.failures.length});
                refresh.hidden = false;
            } catch (exception) {
                error.textContent = exception.message || form.dataset.errorLabel;
                error.hidden = false;
                retry.hidden = false;
                refresh.hidden = false;
            } finally {
                running = false;
            }
        }
        form.addEventListener('submit', event => {
            event.preventDefault();
            if (started || area.getAttribute('aria-busy') === 'true') return;
            if (!confirm.checked || (!all.checked && !selected().length)) { update(); return; }
            const items = selected().map(input => ({
                id: Number(input.value),
                methods: [...form.querySelectorAll('input[name="methods[' + input.value + '][]"]:checked')].map(option => option.value),
                address: form.querySelector('select[name="addresses[' + input.value + ']"]')?.value || null,
            }));
            state = {all: all.checked, run: null, items, total: items.length, cursor: 0, ready: 0, failures: []};
            lock();
            send();
        });
        retry.addEventListener('click', send);
        const preventNavigation = event => {
            if (started && event.target.closest('#rsvp-invitation-results .ui-page-tab, .rsvp-guests-toolbar a')) { event.preventDefault(); event.stopImmediatePropagation(); }
        };
        const unload = event => {
            if (running || (state && state.cursor < state.total)) { event.preventDefault(); event.returnValue = ''; }
        };
        document.addEventListener('click', preventNavigation, true);
        window.addEventListener('beforeunload', unload);
        cleanup = () => { disposed = true; observer?.disconnect(); loadController.abort(); document.removeEventListener('click', preventNavigation, true); window.removeEventListener('beforeunload', unload); };
        loaded();
        update();
    }
    document.addEventListener('cheft:filter-before-replace', event => { if (event.target.id === 'rsvp-invitation-results') cleanup(); });
    document.addEventListener('cheft:filter-results', event => { if (event.target.id === 'rsvp-invitation-results') mount(); });
    mount();
})();
