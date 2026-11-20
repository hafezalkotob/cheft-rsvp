const {test} = require('node:test');
const assert = require('node:assert/strict');
const {processBatches} = require('../../resources/assets/guest-dispatch.js');
const selected = total => ({items: Array.from({length: total}, (_, index) => ({id: index + 1, methods: ['sms'], address: null})), total, cursor: 0, ready: 0, failures: [], run: null});
const result = (payload, ready) => { const size = payload.invitation_ids.length; return {processed: size, cursor: size, ready: ready ?? size, failures: [], more: false}; };

test('1001 selected invitations are sent sequentially as ten hundreds and one, using only each batch fields', async () => {
    const state = selected(1001), requests = [];
    let concurrent = 0;
    await processBatches(state, async payload => {
        assert.equal(++concurrent, 1);
        requests.push(payload);
        await Promise.resolve();
        concurrent--;
        assert.equal(Object.keys(payload.methods).length, payload.invitation_ids.length);
        return result(payload);
    }, () => {});
    assert.deepEqual(requests.map(item => item.invitation_ids.length), [...Array(10).fill(100), 1]);
    assert.equal(state.ready, 1001);
    assert.equal(state.cursor, 1001);
});

test('a failed request retains its cursor so retry resumes exactly that batch', async () => {
    const state = selected(201), requests = [];
    await assert.rejects(processBatches(state, async payload => {
        requests.push(payload.invitation_ids[0]);
        if (requests.length === 2) throw Error('Disconnected');
        return result(payload);
    }, () => {}));
    assert.equal(state.cursor, 100);
    await processBatches(state, async payload => { requests.push(payload.invitation_ids[0]); return result(payload); }, () => {});
    assert.deepEqual(requests, [1, 101, 101, 201]);
    assert.equal(state.ready, 201);
});

test('an all-pending snapshot advances the server cursor without posting all invitation IDs', async () => {
    const state = {...selected(201), items: [], run: 'snapshot'}, cursors = [];
    await processBatches(state, async payload => {
        assert.equal(payload.invitation_ids, undefined);
        cursors.push(payload.cursor);
        const size = Math.min(100, 201 - payload.cursor);
        return {processed: size, cursor: payload.cursor + size, ready: size, failures: [], more: payload.cursor + size < 201};
    }, () => {});
    assert.deepEqual(cursors, [0, 100, 200]);
});

test('individual failures remain available while subsequent batches continue', async () => {
    const state = selected(101);
    await processBatches(state, async payload => {
        const response = result(payload);
        if (payload.invitation_ids[0] === 1) { response.ready--; response.failures = [{id: 2, name: 'Guest', reason: 'Address required'}]; }
        return response;
    }, () => {});
    assert.equal(state.ready, 100);
    assert.equal(state.failures.length, 1);
    assert.equal(state.cursor, 101);
});

test('malformed responses never advance the cursor or schedule a subsequent batch', async () => {
    for (const bad of [{}, {processed: 0}, {processed: 100, cursor: 100, ready: 100, failures: [], more: true}]) {
        const state = selected(101);
        let calls = 0;
        await assert.rejects(processBatches(state, async () => { calls++; return bad; }, () => {}));
        assert.equal(state.cursor, 0);
        assert.equal(calls, 1);
    }
});

const vm = require('node:vm');
const fs = require('node:fs');
const source = fs.readFileSync(require('node:path').join(__dirname, '../../resources/assets/guest-dispatch.js'), 'utf8');
const tick = () => new Promise(resolve => setImmediate(resolve));
function pageHarness(fetch) {
    const element = (extra = {}) => ({dataset: {}, hidden: false, disabled: false, listeners: {}, attrs: {},
        addEventListener(name, fn) { this.listeners[name] = fn; },
        removeEventListener(name) { delete this.listeners[name]; },
        setAttribute(name, value) { this.attrs[name] = value; },
        getAttribute(name) { return this.attrs[name]; },
        removeAttribute(name) { delete this.attrs[name]; }, ...extra});
    const row = id => ({dataset: {rsvpInvitationId: String(id)}});
    const body = element({rows: [row(1)], querySelectorAll() { return this.rows; }, appendChild(item) { this.rows.push(item); }});
    const elements = Object.fromEntries(['#all-pending', '#rsvp-select-loaded', '#launch-confirmation', '[data-rsvp-launch]', '[data-rsvp-dispatch-count]', '[data-rsvp-dispatch-progress]', '[data-rsvp-progress-bar]', '[data-rsvp-dispatch-error]', '[data-rsvp-failures]', '[data-rsvp-retry]', '[data-rsvp-refresh]', '[data-rsvp-loaded]', '[data-rsvp-load-error]', '[data-rsvp-load-more]'].map(key => [key, element()]));
    const config = element({dataset: {next: '/panel/rsvp/events/1/guests?page=2&state=pending', total: '3', label: ':loaded/:total', loading: 'Loading', retry: 'More'}, querySelector: key => elements[key]});
    elements['[data-rsvp-autoload]'] = config;
    const area = element({id: 'rsvp-invitation-results'});
    const recipients = [];
    elements['#all-pending'].labels = [{textContent: 'All pending'}];
    const form = element({dataset: {available: '1', selectedLabel: ':count'}, elements: {_token: {value: 'test'}},
        querySelector: key => elements[key], querySelectorAll: key => key === 'input[name="invitation_ids[]"]' ? recipients : [], closest: () => area});
    const listeners = {}, observers = [];
    const document = {documentElement: {lang: 'en'}, getElementById: key => key === 'rsvp-dispatch' ? form : {tBodies: [body]},
        addEventListener: (name, fn) => { listeners[name] = fn; }, removeEventListener: () => {}, querySelectorAll: () => [], importNode: value => value};
    const Observer = class {
        constructor(callback) { this.callback = callback; this.disconnected = false; observers.push(this); }
        observe() {} unobserve() {} disconnect() { this.disconnected = true; }
    };
    const window = {fetch, IntersectionObserver: Observer, addEventListener() {}, removeEventListener() {}, CheftMobileLists: {refresh() {}}};
    vm.runInNewContext(source, {document, window, fetch, location: {href: 'https://panel.test/panel/rsvp/events/1/guests', origin: 'https://panel.test', pathname: '/panel/rsvp/events/1/guests'}, URL, AbortController,
        IntersectionObserver: Observer, DOMParser: class { parseFromString(html) { return {querySelectorAll: () => [...html.matchAll(/row:(\d+)/g)].map(match => row(match[1]))}; } }});
    return {body, elements, listeners, observers, area, config, form, recipients};
}

test('autoload appends unique rows, keeps the current origin and filters, and disconnects at the end', async () => {
    const calls = [];
    const harness = pageHarness(async url => {
        calls.push(new URL(url));
        return {ok: true, json: async () => ({rows: calls.length === 1 ? 'row:1 row:2' : 'row:3', total: 3, next: calls.length === 1 ? '/panel/rsvp/events/1/guests?page=3&state=pending' : null})};
    });
    harness.observers[0].callback([{isIntersecting: true}]);
    await tick();
    harness.observers[0].callback([{isIntersecting: true}]);
    await tick();
    assert.deepEqual(harness.body.rows.map(row => row.dataset.rsvpInvitationId), ['1', '2', '3']);
    assert.equal(calls[0].origin, 'https://panel.test');
    assert.equal(calls[0].searchParams.get('state'), 'pending');
    assert.equal(calls[0].searchParams.get('guests_fragment'), '1');
    assert.equal(harness.observers[0].disconnected, true);
    assert.equal(harness.elements['[data-rsvp-load-more]'].hidden, true);
});

test('a failed autoload stops automatic retries and allows an explicit retry', async () => {
    let calls = 0;
    const harness = pageHarness(async () => {
        if (++calls === 1) throw Error('Network failure');
        return {ok: true, json: async () => ({rows: 'row:2', total: 2, next: null})};
    });
    harness.observers[0].callback([{isIntersecting: true}]); await tick();
    harness.observers[0].callback([{isIntersecting: true}]); await tick();
    assert.equal(calls, 1);
    assert.equal(harness.elements['[data-rsvp-load-error]'].hidden, false);
    harness.elements['[data-rsvp-load-more]'].listeners.click({preventDefault() {}}); await tick();
    assert.equal(calls, 2);
    assert.equal(harness.body.rows.length, 2);
});

test('filter replacement aborts an old autoload and ignores its late response', async () => {
    let resolve, signal;
    const harness = pageHarness((_url, options) => { signal = options.signal; return new Promise(done => { resolve = done; }); });
    harness.observers[0].callback([{isIntersecting: true}]);
    harness.listeners['cheft:filter-before-replace']({target: harness.area});
    assert.equal(signal.aborted, true);
    resolve({ok: true, json: async () => ({rows: 'row:2', total: 2, next: null})});
    await tick();
    assert.equal(harness.body.rows.length, 1);
    assert.equal(harness.observers[0].disconnected, true);
});

test('launch enables only after an explicit selection and confirmation, including all pending', () => {
    const harness = pageHarness(() => { throw Error('No request expected'); });
    const launch = harness.elements['[data-rsvp-launch]'];
    assert.equal(launch.disabled, true);
    harness.recipients.push({checked: true, disabled: false});
    harness.form.listeners.change();
    assert.equal(launch.disabled, true);
    harness.elements['#launch-confirmation'].checked = true;
    harness.form.listeners.change();
    assert.equal(launch.disabled, false);
    harness.recipients[0].checked = false;
    harness.form.listeners.change();
    assert.equal(launch.disabled, true);
    harness.elements['#all-pending'].checked = true;
    harness.form.listeners.change();
    assert.equal(launch.disabled, false);
    assert.equal(harness.recipients[0].disabled, true);
});
