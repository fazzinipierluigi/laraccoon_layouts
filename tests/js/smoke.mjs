// Behavioural smoke test of the rendered @raccoonLayoutsScripts JavaScript, without dependencies.
// Usage: node tests/js/smoke.mjs <rendered-script.js>
// Runs the script in a fake browser (window, document, fetch) and exits non-zero on the first failure.
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import assert from 'node:assert/strict';

const source = readFileSync(process.argv[2], 'utf8');

class FakeElement {
    constructor(id) {
        this.id = id;
        this.events = [];
    }
    // No data-rl hooks inside: the view binding finds nothing to bind.
    querySelector() { return null; }
    addEventListener() {}
    removeEventListener() {}
    dispatchEvent(event) {
        if (event.target === undefined) event.target = this;
        this.events.push(event);
        // Bubbling up to the fake document, as in a real browser (target stays this element).
        if (event.bubbles && this.ownerDocument) this.ownerDocument._deliver(event);
        return true;
    }
}

/**
 * A fresh fake browser. `responses` maps "METHOD url" to [status, body] (body: JSON value).
 */
function browser({ globals = {}, responses = {}, elements = {} } = {}) {
    const calls = [];
    const warnings = [];
    const docListeners = {};
    const docEvents = [];      // dispatched with target === document
    const docObserved = [];    // every event reaching document listeners (direct or bubbled)
    const pending = [];        // resolvers of responses declared as 'pending'

    const document = {
        readyState: 'loading',
        querySelectorAll() { return []; },
        querySelector(selector) {
            if (selector === 'meta[name="csrf-token"]') return { content: 'csrf-tok' };
            return elements[selector] || null;
        },
        getElementById(id) {
            return elements['#' + id] || null;
        },
        addEventListener(type, fn) {
            (docListeners[type] = docListeners[type] || []).push(fn);
        },
        dispatchEvent(event) {
            if (event.target === undefined) event.target = document;
            docEvents.push(event);
            document._deliver(event);
            return true;
        },
        _deliver(event) {
            docObserved.push(event);
            (docListeners[event.type] || []).forEach((fn) => fn(event));
        },
    };
    Object.values(elements).forEach((el) => { el.ownerDocument = document; });

    class CustomEvent {
        constructor(type, init = {}) {
            this.type = type;
            this.detail = init.detail;
            this.bubbles = !!init.bubbles;
            this.target = undefined;
        }
    }

    function fetch(url, opts = {}) {
        const method = opts.method || 'GET';
        calls.push({ url, method, headers: opts.headers || {}, body: opts.body ? JSON.parse(opts.body) : undefined, opts });
        const response = ([status, body]) => {
            const text = JSON.stringify(body);
            return {
                ok: status >= 200 && status < 300,
                status,
                json: () => Promise.resolve(JSON.parse(text)),
                text: () => Promise.resolve(text),
            };
        };
        const declared = responses[method + ' ' + url];
        if (declared === 'pending') {
            // Resolved later by the test: pending.shift()([status, body]).
            return new Promise((resolve) => pending.push((r) => resolve(response(r))));
        }
        return Promise.resolve(response(declared || [200, []]));
    }

    const sandbox = {
        document,
        CustomEvent,
        fetch,
        Promise,
        JSON,
        Object,
        Array,
        String,
        Error,
        encodeURIComponent,
        console: { warn: (...a) => warnings.push(a.join(' ')), error: () => {}, log: () => {} },
        prompt: () => null,
        confirm: () => false,
        alert: () => {},
        ...globals,
    };
    sandbox.window = sandbox;
    vm.createContext(sandbox);

    return {
        window: sandbox,
        calls,
        warnings,
        docEvents,
        docObserved,
        pending,
        run() {
            vm.runInContext(source, sandbox);
            return sandbox.RaccoonLayouts;
        },
        domContentLoaded() {
            (docListeners.DOMContentLoaded || []).forEach((fn) => fn({ type: 'DOMContentLoaded' }));
        },
    };
}

function grid(initial = { columns: [{ id: 'a' }] }) {
    const g = {
        current: initial,
        applied: [],
        getLayout() { return JSON.parse(JSON.stringify(this.current)); },
        setLayout(l) { this.applied.push(l); this.current = l; },
    };
    return g;
}

const flush = () => new Promise((resolve) => setImmediate(resolve));

const tests = {
    'attach requires a valid key'() {
        const b = browser();
        const rl = b.run();
        assert.throws(() => rl.attach(grid(), {}), /key/);
        assert.throws(() => rl.attach(grid(), { key: 'bad key!' }), /key/);
        assert.throws(() => rl.attach(grid(), { key: 'x'.repeat(41) }), /key/);
        assert.throws(() => rl.attach({}, { key: 'ok' }), /getLayout/);
    },

    async 'attach refreshes with the v2 header and the encoded key'() {
        const b = browser();
        const inst = b.run().attach(grid(), { key: 'clienti:esposizioni' });
        await flush();
        assert.equal(b.calls.length, 1);
        const call = b.calls[0];
        assert.equal(call.method, 'GET');
        assert.equal(call.url, '/raccoon-layouts/page/clienti%3Aesposizioni');
        assert.equal(call.headers['X-Raccoon-Layouts'], '2');
        assert.equal(call.headers['X-CSRF-TOKEN'], 'csrf-tok');
        assert.equal(call.opts.credentials, 'same-origin');
        assert.equal(inst.key, 'clienti:esposizioni');
    },

    async 'refresh stores layouts and can_publish, autoloads the own default'() {
        const data = [
            { id: 1, name: 'A', layout_data: { columns: [{ id: 'x' }] }, is_default: false, is_owner: true },
            { id: 2, name: 'B', layout_data: { columns: [{ id: 'y' }] }, is_default: true, is_owner: false },
            { id: 3, name: 'C', layout_data: { columns: [{ id: 'z' }] }, is_default: true, is_owner: true },
        ];
        const b = browser({ responses: { 'GET /raccoon-layouts/page/k': [200, { data, meta: { can_publish: true } }] } });
        const g = grid();
        const inst = b.run().attach(g, { key: 'k' });
        const events = [];
        inst.on('loaded', (d) => events.push(['loaded', d.data.length, d.key]));
        inst.on('selected', (d) => events.push(['selected', d.data.id]));
        await flush();
        assert.equal(inst.layouts.length, 3);
        assert.equal(inst.canPublish, true);
        assert.deepEqual(g.applied, [{ columns: [{ id: 'z' }] }]);
        assert.equal(inst.selectedId, '3');
        assert.deepEqual(events, [['loaded', 3, 'k'], ['selected', 3]]);

        // Only the first refresh autoloads.
        await inst.refresh();
        assert.equal(g.applied.length, 1);
    },

    async 'autoloadDefault false does not apply the default'() {
        const data = [{ id: 3, name: 'C', layout_data: { columns: [] }, is_default: true, is_owner: true }];
        const b = browser({ responses: { 'GET /raccoon-layouts/page/k': [200, { data, meta: { can_publish: false } }] } });
        const g = grid();
        const inst = b.run().attach(g, { key: 'k', autoloadDefault: false });
        await flush();
        assert.equal(g.applied.length, 0);
        assert.equal(inst.selectedId, null);
    },

    async 'load applies the layout, reset restores the initial one'() {
        const data = [{ id: 1, name: 'A', layout_data: { columns: [{ id: 'x' }] }, is_default: false, is_owner: true }];
        const b = browser({ responses: { 'GET /raccoon-layouts/page/k': [200, { data, meta: {} }] } });
        const g = grid({ columns: [{ id: 'initial' }] });
        const inst = b.run().attach(g, { key: 'k' });
        await flush();
        await inst.load(1);
        assert.deepEqual(g.current, { columns: [{ id: 'x' }] });
        assert.equal(inst.selectedId, '1');

        const selected = [];
        inst.on('selected', (d) => selected.push(d.data));
        await inst.reset();
        assert.deepEqual(g.current, { columns: [{ id: 'initial' }] });
        assert.equal(inst.selectedId, null);
        assert.deepEqual(selected, [null]);
    },

    async 'reset prefers grid.resetLayout'() {
        const b = browser();
        const g = grid();
        let resets = 0;
        g.resetLayout = () => { resets++; };
        const inst = b.run().attach(g, { key: 'k' });
        await inst.reset();
        assert.equal(resets, 1);
        assert.equal(g.applied.length, 0);
    },

    async 'saveAs posts to store with the key, events go to the container only'() {
        const container = new FakeElement('box');
        const b = browser({
            elements: { '#box': container },
            responses: { 'POST /raccoon-layouts/store': [201, { id: 9, name: 'N', is_owner: true }] },
        });
        const g = grid({ columns: [{ id: 'now' }] });
        const inst = b.run().attach(g, { key: 'k', container: '#box' });
        await flush();
        const layout = await inst.saveAs('N', true);
        assert.equal(layout.id, 9);
        const call = b.calls.find((c) => c.method === 'POST');
        assert.equal(call.url, '/raccoon-layouts/store');
        assert.equal(call.headers['X-Raccoon-Layouts'], '2');
        assert.deepEqual(call.body, { name: 'N', page_key: 'k', layout_data: { columns: [{ id: 'now' }] }, is_public: true });
        assert.equal(inst.selectedId, '9');

        const names = container.events.map((e) => e.type);
        assert.deepEqual(names, ['raccoon-layouts:loaded', 'raccoon-layouts:saved-as']);
        assert.ok(container.events.every((e) => e.bubbles));
        assert.equal(container.events[1].detail.instance, inst);
        assert.equal(container.events[1].detail.key, 'k');
        // Instance events bubble to document with the container as target, never dispatched on document.
        assert.equal(b.docEvents.length, 0, 'no instance event dispatched with target === document');
        assert.deepEqual(b.docObserved.map((e) => e.type), names);
        assert.ok(b.docObserved.every((e) => e.target === container && e.target !== b.window.document));
        assert.ok(b.docObserved.every((e) => e.detail.instance === inst));
    },

    async 'update actions hit the right URLs'() {
        const data = [
            { id: 1, name: 'A', layout_data: { columns: [] }, is_public: false, is_default: true, is_owner: true },
            { id: 2, name: 'B', layout_data: { columns: [] }, is_public: true, is_default: true, is_owner: false },
            { id: 5, name: 'E', layout_data: { columns: [] }, is_public: false, is_default: false, is_owner: true },
        ];
        const b = browser({
            responses: {
                'GET /raccoon-layouts/page/k': [200, { data, meta: { can_publish: true } }],
                'PUT /raccoon-layouts/5': [200, { id: 5, name: 'E2', is_public: true, is_default: false, is_owner: true }],
                'POST /raccoon-layouts/5/default': [200, { id: 5, name: 'E2', is_default: true, is_owner: true }],
                'POST /raccoon-layouts/5/copy': [201, { id: 6, name: 'Copy of E2', is_owner: true }],
                'DELETE /raccoon-layouts/6': [200, { message: 'Deleted' }],
            },
        });
        const inst = b.run().attach(grid(), { key: 'k', autoloadDefault: false });
        await flush();
        await inst.rename(5, 'E2');
        await inst.setPublic(5, true);
        assert.deepEqual(b.calls.filter((c) => c.method === 'PUT').map((c) => c.body), [{ name: 'E2' }, { is_public: true }]);
        await inst.setDefault(5);
        assert.equal(inst.layouts.find((l) => l.id === 1).is_default, false);
        assert.equal(inst.layouts.find((l) => l.id === 2).is_default, true, "others' layouts untouched");
        assert.equal(inst.layouts.find((l) => l.id === 5).is_default, true);
        await inst.copy(5);
        assert.equal(inst.layouts.length, 4);
        await inst.delete(6);
        assert.equal(inst.layouts.length, 3);
        assert.ok(b.calls.every((c) => c.headers['X-Raccoon-Layouts'] === '2'));
    },

    async '422 rejects with the first validation message through notify and error event'() {
        const b = browser({
            responses: {
                'POST /raccoon-layouts/store': [422, { message: 'The name has already been taken.', errors: { name: ['The name has already been taken.'] } }],
                'POST /raccoon-layouts/1/copy': [403, { message: 'Forbidden' }],
                'POST /raccoon-layouts/2/copy': [500, { message: 'Server Error' }],
            },
        });
        const rl = b.run();
        const notified = [];
        rl.configure({ ui: { notify: (o) => notified.push(['global', o.type, o.message, o.action]) } });
        const inst = rl.attach(grid(), { key: 'k' });
        const errors = [];
        inst.on('error', (d) => errors.push(d.data.message));
        await flush();

        await assert.rejects(inst.saveAs('dup'), /already been taken/);
        await assert.rejects(inst.copy(1), /Operation not allowed/);
        await assert.rejects(inst.copy(2), /Error copying: Server Error/);
        assert.deepEqual(notified, [
            ['global', 'error', 'The name has already been taken.', 'saveAs'],
            ['global', 'error', 'Operation not allowed', 'copy'],
            ['global', 'error', 'Error copying: Server Error', 'copy'],
        ]);
        assert.equal(errors.length, 3);
    },

    async 'ui priority: attach > configure > default; interactive methods'() {
        const b = browser({ responses: { 'POST /raccoon-layouts/store': [201, { id: 4, name: 'Mine' }] } });
        const rl = b.run();
        rl.configure({ ui: { prompt: () => 'from configure' } });
        const prompts = [];
        const inst = rl.attach(grid(), {
            key: 'k',
            ui: { prompt: (o) => { prompts.push(o); return Promise.resolve('  Mine  '); } },
        });
        await inst.promptSaveAs();
        assert.equal(prompts[0].title, 'Save as');
        assert.equal(prompts[0].label, 'New layout name:');
        assert.equal(b.calls.find((c) => c.method === 'POST').body.name, 'Mine');

        // Cancelled confirm: no request.
        const before = b.calls.length;
        assert.equal(await inst.confirmDelete(4), null);
        assert.equal(b.calls.length, before);
    },

    async 'configure i18n overrides instance texts'() {
        const b = browser();
        const rl = b.run();
        rl.configure({ i18n: { save: 'Salva!' } });
        const inst = rl.attach(grid(), { key: 'k' });
        assert.equal(inst.t('save'), 'Salva!');
        assert.equal(inst.t('rename'), 'Rename');
        assert.equal(inst.t('missing.key'), 'missing.key');
    },

    async 'detach removes listeners and runs teardown'() {
        const b = browser();
        const inst = b.run().attach(grid(), { key: 'k' });
        let torn = 0;
        inst._teardown.push(() => torn++);
        let loaded = 0;
        inst.on('loaded', () => loaded++);
        inst.detach();
        await flush();
        assert.equal(torn, 1);
        assert.equal(loaded, 0);
    },

    async 'detach while the index fetch is pending: no setLayout, no event, no notify'() {
        const container = new FakeElement('d');
        const b = browser({ elements: { '#d': container }, responses: { 'GET /raccoon-layouts/page/k': 'pending' } });
        const rl = b.run();
        const notified = [];
        rl.configure({ ui: { notify: (o) => notified.push(o) } });
        const g = grid();
        const inst = rl.attach(g, { key: 'k', container: '#d' });
        const events = [];
        ['loaded', 'selected', 'error'].forEach((n) => inst.on(n, () => events.push(n)));
        await flush();
        assert.equal(b.pending.length, 1);
        inst.detach();
        assert.equal(inst.container, null);

        const data = [{ id: 3, name: 'C', layout_data: { columns: [] }, is_default: true, is_owner: true }];
        b.pending.shift()([200, { data, meta: { can_publish: true } }]);
        await flush();
        await flush();
        assert.equal(g.applied.length, 0, 'no setLayout on a detached instance');
        assert.deepEqual(events, []);
        assert.equal(container.events.length, 0);
        assert.equal(b.docObserved.length, 0);
        assert.equal(notified.length, 0);

        // Failures after detach do not notify either.
        const b2 = browser({ responses: { 'GET /raccoon-layouts/page/k': 'pending' } });
        const rl2 = b2.run();
        const notified2 = [];
        rl2.configure({ ui: { notify: (o) => notified2.push(o) } });
        const inst2 = rl2.attach(grid(), { key: 'k' });
        await flush();
        inst2.detach();
        b2.pending.shift()([500, { message: 'boom' }]);
        await flush();
        await flush();
        assert.equal(notified2.length, 0);
    },

    async 'bindView hook is called with the container'() {
        const container = new FakeElement('c');
        const b = browser({ elements: { '#c': container } });
        const rl = b.run();
        const bound = [];
        rl._bindView = (inst, el) => bound.push([inst.key, el]);
        rl.attach(grid(), { key: 'k', container: '#c' });
        rl.attach(grid(), { key: 'k2', container });
        assert.deepEqual(bound.map((x) => x[0]), ['k', 'k2']);
        assert.ok(bound.every((x) => x[1] === container));
        assert.throws(() => rl.attach(grid(), { key: 'k', container: '#missing' }), /not found/);
    },

    async 'double evaluation does not redefine RaccoonLayouts'() {
        const b = browser();
        const first = b.run();
        first.marker = true;
        const second = b.run();
        assert.equal(second, first);
        assert.equal(b.window.RaccoonLayouts.marker, true);
    },

    async 'legacy: no fetch on pages without legacy markup or globals'() {
        const b = browser();
        b.run();
        b.domContentLoaded();
        await flush();
        assert.equal(b.calls.length, 0);
    },

    async 'legacy: _init with global getLayout, saveAs without v2 header, document events, one warning'() {
        const b = browser({
            globals: { getLayout: () => ({ columns: [{ id: 'legacy' }] }), setLayout() {} },
            responses: { 'POST /raccoon-layouts/store': [201, { id: 7, name: 'L' }] },
        });
        const rl = b.run();
        const key = rl._pageKey;
        assert.match(key, /^[0-9a-f]{40}$/);
        b.domContentLoaded();
        await flush();
        assert.equal(b.calls.length, 1);
        assert.equal(b.calls[0].url, '/raccoon-layouts/page/' + key);
        assert.equal(b.calls[0].headers['X-Raccoon-Layouts'], undefined);
        assert.equal(b.docEvents[0].type, 'raccoon-layouts:loaded');
        assert.deepEqual(b.docEvents[0].detail, []);
        assert.equal(b.warnings.length, 0, '_init does not warn');
        // The package's own legacy dropdown calls t() on every page: only data methods warn.
        rl.t('save');
        assert.equal(b.warnings.length, 0, 't() does not warn');

        const layout = await rl.saveAs('L');
        const call = b.calls[1];
        assert.equal(call.method, 'POST');
        assert.equal(call.url, '/raccoon-layouts/store');
        assert.equal(call.headers['X-Raccoon-Layouts'], undefined);
        assert.deepEqual(call.body, { name: 'L', page_key: key, layout_data: { columns: [{ id: 'legacy' }] }, is_public: false });
        assert.equal(b.docEvents[1].type, 'raccoon-layouts:saved-as');
        assert.deepEqual(b.docEvents[1].detail, layout);
        assert.equal(rl._layouts.length, 1);

        assert.deepEqual(b.warnings, ['[raccoon-layouts] The global API is deprecated: use RaccoonLayouts.attach()']);
    },

    async 'legacy: _init with the legacy select markup'() {
        const b = browser({ elements: { '#raccoon-layouts-select': new FakeElement('raccoon-layouts-select') } });
        b.run();
        b.domContentLoaded();
        await flush();
        assert.equal(b.calls.length, 1);
    },

    async 'legacy: RaccoonLayoutsConfig overrides and 1.0.x surface'() {
        const applied = [];
        const b = browser({
            globals: {
                RaccoonLayoutsConfig: {
                    pageKey: 'custom',
                    locale: 'it',
                    routes: { byPage: '/x/page/', copy: (id) => '/x/' + id + '/dup' },
                    i18n: { xx: { save: 'XX' } },
                },
                setLayout(l) { applied.push(l); },
            },
            responses: { 'GET /x/page/custom': [200, [{ id: 1, name: 'A', layout_data: { a: 1 } }]] },
        });
        const rl = b.run();
        assert.equal(rl._pageKey, 'custom');
        assert.equal(rl._locale, 'it');
        assert.equal(rl.t('save'), 'Salva');
        assert.deepEqual(Object.keys(rl._i18n).sort(), ['de', 'en', 'es', 'fr', 'it', 'xx']);
        rl.setLocale('xx');
        assert.equal(rl.t('save'), 'XX');
        assert.equal(b.docEvents[0].type, 'raccoon-layouts:locale-changed');
        assert.deepEqual(JSON.parse(JSON.stringify(b.docEvents[0].detail)), { locale: 'xx' });
        assert.equal(rl._serverDefaultLayout, null);
        for (const m of ['t', 'setLocale', 'load', 'save', 'saveAs', 'rename', 'delete', 'setDefault', 'copy', '_dispatchEvent', '_init']) {
            assert.equal(typeof rl[m], 'function', m);
        }

        b.domContentLoaded();
        await flush();
        assert.equal(b.calls[0].url, '/x/page/custom');
        await rl.load(1);
        assert.deepEqual(applied, [{ a: 1 }]);
        await rl.copy(1).catch(() => {});
        assert.equal(b.calls[1].url, '/x/1/dup');
        await rl.setDefault(1).catch(() => {});
        assert.equal(b.calls[2].url, '/raccoon-layouts/1/default');
        await rl.delete(1).catch(() => {});
        assert.equal(b.calls[3].url, '/raccoon-layouts/1');
        assert.equal(b.calls[3].method, 'DELETE');
    },
};

let failed = 0;
for (const [name, fn] of Object.entries(tests)) {
    try {
        await fn();
        console.log('ok - ' + name);
    } catch (e) {
        failed++;
        console.log('not ok - ' + name);
        console.log(e && e.stack ? e.stack : String(e));
    }
}
process.exit(failed ? 1 : 0);
