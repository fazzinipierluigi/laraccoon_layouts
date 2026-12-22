// Behavioural smoke test of rendered pages (scripts + dropdown views), without dependencies.
// Usage: node tests/js/view-smoke.mjs <multi-page.html> <mixed-page.html>
//   multi-page: scripts + keyed dropdowns a (gridA), b (gridB), m (id "manual", no grid), z (missing grid)
//   mixed-page: scripts + legacy dropdown + keyed dropdown n (gridN)
// A tiny HTML parser builds a fake DOM; inline <script> blocks run as they are parsed.
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import assert from 'node:assert/strict';

const MULTI = readFileSync(process.argv[2], 'utf8');
const MIXED = readFileSync(process.argv[3], 'utf8');

// ── Fake DOM ─────────────────────────────────────────────────────────────────

class Text {
    constructor(data) { this.data = data; this.parentNode = null; }
    get textContent() { return this.data; }
}

class Event {
    constructor(type, init = {}) {
        this.type = type;
        this.bubbles = !!init.bubbles;
        this.detail = init.detail;
        this.key = init.key;
        this.target = undefined;
        this.defaultPrevented = false;
        this._stopped = false;
    }
    stopPropagation() { this._stopped = true; }
    preventDefault() { this.defaultPrevented = true; }
}
class CustomEvent extends Event {}

function deliver(listeners, event, errors) {
    (listeners[event.type] || []).slice().forEach((fn) => {
        // As in a browser: a throwing listener is reported, it does not break the dispatcher.
        try { fn.call(event.currentTarget, event); } catch (e) { errors.push(e); }
    });
}

function matches(el, selector) {
    const re = /^([a-zA-Z][a-zA-Z0-9-]*)?((?:[#.][\w-]+|\[[\w-]+(?:="[^"]*")?\])*)$/;
    const m = selector.trim().match(re);
    if (!m) throw new Error('unsupported selector ' + selector);
    if (m[1] && el.tagName !== m[1].toUpperCase()) return false;
    const parts = m[2].match(/[#.][\w-]+|\[[\w-]+(?:="[^"]*")?\]/g) || [];
    return parts.every((p) => {
        if (p[0] === '#') return el.getAttribute('id') === p.slice(1);
        if (p[0] === '.') return (el.getAttribute('class') || '').split(/\s+/).includes(p.slice(1));
        const a = p.match(/^\[([\w-]+)(?:="([^"]*)")?\]$/);
        return a[2] === undefined ? el.hasAttribute(a[1]) : el.getAttribute(a[1]) === a[2];
    });
}

class Element {
    constructor(doc, tag) {
        this.ownerDocument = doc;
        this.tagName = tag.toUpperCase();
        this.attributes = {};
        this.childNodes = [];
        this.parentNode = null;
        this.listeners = {};
        this.style = {};
        this.dataset = {};
    }
    get children() { return this.childNodes.filter((n) => n instanceof Element); }
    getAttribute(n) { return Object.prototype.hasOwnProperty.call(this.attributes, n) ? this.attributes[n] : null; }
    setAttribute(n, v) { this.attributes[n] = String(v); }
    removeAttribute(n) { delete this.attributes[n]; }
    hasAttribute(n) { return Object.prototype.hasOwnProperty.call(this.attributes, n); }
    get id() { return this.getAttribute('id') || ''; }
    set id(v) { this.setAttribute('id', v); }
    get className() { return this.getAttribute('class') || ''; }
    set className(v) { this.setAttribute('class', v); }
    get hidden() { return this.hasAttribute('hidden'); }
    set hidden(v) { if (v) this.setAttribute('hidden', ''); else this.removeAttribute('hidden'); }
    get textContent() { return this.childNodes.map((n) => n.textContent).join(''); }
    set textContent(v) { this.childNodes = [new Text(String(v))]; }
    appendChild(child) {
        if (child.parentNode) child.parentNode.childNodes.splice(child.parentNode.childNodes.indexOf(child), 1);
        child.parentNode = this;
        this.childNodes.push(child);
        return child;
    }
    remove(index) {
        if (typeof index === 'number') {
            const opt = this.options[index];
            if (opt) opt.remove();
            return;
        }
        if (this.parentNode) {
            this.parentNode.childNodes.splice(this.parentNode.childNodes.indexOf(this), 1);
            this.parentNode = null;
        }
    }
    get options() { return this.querySelectorAll('option'); }
    get value() {
        if (this.tagName === 'SELECT') {
            const opts = this.options;
            if (this._selected === null) return '';
            const sel = this._selected && opts.includes(this._selected) ? this._selected : opts[0];
            return sel ? sel.value : '';
        }
        if (this.tagName === 'OPTION') return this.hasAttribute('value') ? this.getAttribute('value') : this.textContent;
        return this._value === undefined ? '' : this._value;
    }
    set value(v) {
        if (this.tagName === 'SELECT') {
            this._selected = this.options.find((o) => o.value === String(v)) || null;
        } else if (this.tagName === 'OPTION') {
            this.setAttribute('value', v);
        } else {
            this._value = String(v);
        }
    }
    addEventListener(type, fn) { (this.listeners[type] = this.listeners[type] || []).push(fn); }
    removeEventListener(type, fn) {
        if (this.listeners[type]) this.listeners[type] = this.listeners[type].filter((f) => f !== fn);
    }
    dispatchEvent(event) {
        if (event.target === undefined) event.target = this;
        for (let node = this; node; node = node.parentNode) {
            event.currentTarget = node;
            deliver(node.listeners, event, this.ownerDocument.errors);
            if (event._stopped || !event.bubbles) return true;
        }
        this.ownerDocument._deliver(event);
        return true;
    }
    click() { this.dispatchEvent(new Event('click', { bubbles: true })); }
    contains(other) {
        for (let n = other; n; n = n.parentNode) if (n === this) return true;
        return false;
    }
    _descendants(out = []) {
        this.children.forEach((c) => { out.push(c); c._descendants(out); });
        return out;
    }
    querySelectorAll(selector) { return this._descendants().filter((el) => matches(el, selector)); }
    querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
}

const VOID = new Set(['meta', 'input', 'br', 'img', 'hr', 'link']);

function decode(s) {
    return s.replace(/&(#x[0-9a-f]+|#\d+|quot|amp|lt|gt|apos);/gi, (all, e) => {
        if (e[0] === '#') return String.fromCodePoint(e[1] === 'x' || e[1] === 'X' ? parseInt(e.slice(2), 16) : parseInt(e.slice(1), 10));
        return { quot: '"', amp: '&', lt: '<', gt: '>', apos: "'" }[e.toLowerCase()];
    });
}

/**
 * A fresh fake browser running `html`. `respond(method, url, body)` returns [status, body] or 'pending'.
 */
function browser(html, { globals = {}, respond = () => [200, []] } = {}) {
    const calls = [];
    const warnings = [];
    const errors = [];
    const docListeners = {};

    const document = {
        readyState: 'loading',
        errors,
        createElement(tag) { return new Element(document, tag); },
        getElementById(id) { return document.body.querySelector('#' + id); },
        querySelector(selector) {
            if (selector === 'meta[name="csrf-token"]') return { content: 'csrf-tok' };
            return document.body.querySelector(selector);
        },
        querySelectorAll(selector) { return document.body.querySelectorAll(selector); },
        addEventListener(type, fn) { (docListeners[type] = docListeners[type] || []).push(fn); },
        removeEventListener(type, fn) {
            if (docListeners[type]) docListeners[type] = docListeners[type].filter((f) => f !== fn);
        },
        dispatchEvent(event) {
            if (event.target === undefined) event.target = document;
            document._deliver(event);
            return true;
        },
        _deliver(event) {
            event.currentTarget = document;
            deliver(docListeners, event, errors);
        },
    };
    document.body = new Element(document, 'body');

    function fetch(url, opts = {}) {
        const method = opts.method || 'GET';
        const body = opts.body ? JSON.parse(opts.body) : undefined;
        calls.push({ url, method, headers: opts.headers || {}, body });
        const declared = respond(method, url, body);
        const response = ([status, data]) => {
            const text = JSON.stringify(data);
            return {
                ok: status >= 200 && status < 300,
                status,
                json: () => Promise.resolve(JSON.parse(text)),
                text: () => Promise.resolve(text),
            };
        };
        return Promise.resolve(response(declared || [200, []]));
    }

    const sandbox = {
        document,
        Event,
        CustomEvent,
        fetch,
        Promise,
        JSON,
        Object,
        Array,
        String,
        Error,
        encodeURIComponent,
        console: { warn: (...a) => warnings.push(a.join(' ')), error: (e) => errors.push(e), log: () => {} },
        prompt: () => null,
        confirm: () => false,
        alert: () => {},
        ...globals,
    };
    sandbox.window = sandbox;
    vm.createContext(sandbox);

    // Parse: build elements, run scripts in document order.
    const token = /<!--[\s\S]*?-->|<script[^>]*>([\s\S]*?)<\/script>|<(\/?)([a-zA-Z][a-zA-Z0-9-]*)((?:\s+[^\s=>\/]+(?:\s*=\s*(?:"[^"]*"|'[^']*'|[^\s>]+))?)*)\s*\/?>|([^<]+)/g;
    let current = document.body;
    let m;
    while ((m = token.exec(html))) {
        if (m[1] !== undefined) {
            vm.runInContext(m[1], sandbox);
        } else if (m[3]) {
            const tag = m[3].toLowerCase();
            if (m[2]) {
                while (current !== document.body && current.tagName !== tag.toUpperCase()) current = current.parentNode;
                if (current !== document.body) current = current.parentNode;
            } else {
                const el = document.createElement(tag);
                const attr = /([^\s=]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>]+)))?/g;
                let a;
                while ((a = attr.exec(m[4] || ''))) {
                    el.setAttribute(a[1], decode(a[2] ?? a[3] ?? a[4] ?? ''));
                }
                current.appendChild(el);
                if (!VOID.has(tag)) current = el;
            }
        } else if (m[5] !== undefined && m[5].trim() !== '') {
            current.appendChild(new Text(decode(m[5])));
        }
    }

    return {
        window: sandbox,
        document,
        rl: sandbox.RaccoonLayouts,
        calls,
        warnings,
        errors,
        domContentLoaded() {
            document.readyState = 'interactive';
            document.dispatchEvent(new Event('DOMContentLoaded'));
        },
        wrapper(key) { return document.querySelector('[data-raccoon-layouts-key="' + key + '"]'); },
        hook(key, name) { return this.wrapper(key).querySelector('[data-rl="' + name + '"]'); },
    };
}

function grid(initial = { columns: [{ id: 'initial' }] }) {
    return {
        current: initial,
        applied: [],
        getLayout() { return JSON.parse(JSON.stringify(this.current)); },
        setLayout(l) { this.applied.push(l); this.current = l; },
    };
}

const flush = async () => {
    for (let i = 0; i < 5; i++) await new Promise((resolve) => setImmediate(resolve));
};

const change = (el) => el.dispatchEvent(new Event('change', { bubbles: true }));
const optionValues = (select) => select.options.map((o) => o.value);
const optionTexts = (select) => select.options.map((o) => o.textContent);
const disabled = (b, key, names) => names.map((n) => b.hook(key, n).getAttribute('aria-disabled'));
const OWNER_ITEMS = ['item-save', 'item-rename', 'item-set-default', 'item-toggle-public', 'item-delete'];

const L = (id, name, extra = {}) => ({
    id, name, layout_data: { columns: [{ id: name }] }, is_public: false, is_default: false, is_owner: true, ...extra,
});

function multiPage(extra = {}) {
    const state = {
        a: [L(1, 'A1'), L(2, 'A2', { is_public: true, is_owner: false })],
        b: [L(3, 'B1', { is_default: true })],
    };
    let nextId = 4;
    const gridA = grid();
    const gridB = grid();
    const b = browser(MULTI, {
        globals: { gridA, gridB, ...(extra.globals || {}) },
        respond(method, url, body) {
            if (method === 'GET' && url === '/raccoon-layouts/page/a') return [200, { data: state.a, meta: { can_publish: false } }];
            if (method === 'GET' && url === '/raccoon-layouts/page/b') return [200, { data: state.b, meta: { can_publish: true } }];
            if (method === 'GET') return [200, { data: [], meta: { can_publish: false } }];
            if (method === 'POST' && url === '/raccoon-layouts/store') return [201, L(nextId++, body.name, { is_public: body.is_public })];
            let m = url.match(/^\/raccoon-layouts\/(\d+)$/);
            if (m && method === 'PUT') return [200, { ...L(+m[1], body.name || 'B1'), ...body }];
            if (m && method === 'DELETE') return [200, { message: 'Deleted' }];
            m = url.match(/^\/raccoon-layouts\/(\d+)\/(copy|default)$/);
            if (m && m[2] === 'copy') return [201, L(nextId++, 'Copy of B1')];
            if (m) return [200, L(+m[1], 'B1', { is_default: true })];
            return [500, { message: 'unexpected ' + method + ' ' + url }];
        },
    });
    return { b, gridA, gridB };
}

const tests = {
    async 'new dropdown: no script of its own, no fetch before DOMContentLoaded'() {
        const { b } = multiPage();
        await flush();
        assert.equal(b.calls.length, 0);
        assert.equal(b.wrapper('a').__raccoonLayouts, undefined);
        assert.equal(b.hook('a', 'menu').hidden, true);
    },

    async 'auto-attach binds each dropdown to its own grid'() {
        const { b, gridA, gridB } = multiPage();
        b.domContentLoaded();
        await flush();
        assert.deepEqual(b.calls.map((c) => c.method + ' ' + c.url), ['GET /raccoon-layouts/page/a', 'GET /raccoon-layouts/page/b']);
        assert.ok(b.warnings.some((w) => w.includes('missingGrid')), b.warnings.join('\n'));

        const selA = b.hook('a', 'select');
        assert.deepEqual(optionValues(selA), ['', '1', '2']);
        assert.deepEqual(optionTexts(selA), ['— Standard Layout —', 'A1', 'A2']);
        assert.equal(selA.value, '');
        assert.equal(b.wrapper('a').__raccoonLayouts.key, 'a');

        // B autoloads its own default, A is untouched.
        assert.deepEqual(gridB.applied, [{ columns: [{ id: 'B1' }] }]);
        assert.equal(b.hook('b', 'select').value, '3');
        assert.equal(gridA.applied.length, 0);
        assert.deepEqual(b.errors, []);
    },

    async 'auto-attach skips containers already attached'() {
        const { b, gridA } = multiPage();
        const inst = b.rl.attach(gridA, { key: 'a', container: b.wrapper('a') });
        b.domContentLoaded();
        await flush();
        assert.equal(b.calls.filter((c) => c.url === '/raccoon-layouts/page/a').length, 1);
        assert.equal(b.wrapper('a').__raccoonLayouts, inst);
    },

    async 'manual attach with a selector on a dropdown without grid'() {
        const { b } = multiPage();
        const g = grid();
        const inst = b.rl.attach(g, { key: 'm', container: '#manual' });
        await flush();
        assert.equal(b.wrapper('m').__raccoonLayouts, inst);
        assert.deepEqual(optionValues(b.hook('m', 'select')), ['']);
    },

    async 'select change loads or resets, only on its own grid'() {
        const { b, gridA, gridB } = multiPage();
        b.domContentLoaded();
        await flush();
        const instA = b.wrapper('a').__raccoonLayouts;
        const selA = b.hook('a', 'select');
        const events = [];
        b.wrapper('b').addEventListener('raccoon-layouts:selected', () => events.push('b'));
        b.wrapper('a').addEventListener('raccoon-layouts:selected', () => events.push('a'));

        selA.value = '1';
        change(selA);
        await flush();
        assert.deepEqual(gridA.current, { columns: [{ id: 'A1' }] });
        assert.equal(instA.selectedId, '1');
        assert.equal(gridB.applied.length, 1);

        selA.value = '';
        change(selA);
        await flush();
        assert.deepEqual(gridA.current, { columns: [{ id: 'initial' }] });
        assert.equal(instA.selectedId, null);
        assert.deepEqual(events, ['a', 'a']);
    },

    async 'item state follows selection, ownership and can_publish'() {
        const { b } = multiPage();
        b.domContentLoaded();
        await flush();
        const instA = b.wrapper('a').__raccoonLayouts;
        const toggleA = b.hook('a', 'item-toggle-public');

        assert.deepEqual(disabled(b, 'a', OWNER_ITEMS), ['true', 'true', 'true', 'true', 'true']);
        assert.equal(b.hook('a', 'item-copy').getAttribute('aria-disabled'), 'true');
        assert.equal(toggleA.hidden, true, 'no publish right, nothing selected');

        await instA.load(1);
        assert.equal(b.hook('a', 'select').value, '1');
        assert.deepEqual(disabled(b, 'a', OWNER_ITEMS), ['false', 'false', 'false', 'false', 'false']);
        assert.equal(b.hook('a', 'item-copy').getAttribute('aria-disabled'), 'false');
        assert.equal(toggleA.hidden, true, 'own private layout, no publish right');

        await instA.load(2);
        assert.deepEqual(disabled(b, 'a', OWNER_ITEMS), ['true', 'true', 'true', 'true', 'true']);
        assert.equal(b.hook('a', 'item-copy').getAttribute('aria-disabled'), 'false');
        assert.equal(toggleA.hidden, false, 'public layout stays visible');
        assert.equal(toggleA.textContent.trim(), 'Make private');

        const toggleB = b.hook('b', 'item-toggle-public');
        assert.equal(toggleB.hidden, false);
        assert.equal(toggleB.textContent.trim(), 'Make public');
        assert.equal(toggleB.getAttribute('aria-disabled'), 'false');
    },

    async 'menu items run actions through the instance and close the menu'() {
        const { b } = multiPage();
        b.domContentLoaded();
        await flush();
        const answers = ['New B', 'Renamed'];
        b.rl.configure({ ui: { prompt: () => answers.shift(), confirm: () => true } });
        const menu = b.hook('b', 'menu');
        const trigger = b.hook('b', 'menu-trigger');
        const last = () => b.calls[b.calls.length - 1];

        trigger.click();
        assert.equal(menu.hidden, false);
        assert.equal(trigger.getAttribute('aria-expanded'), 'true');
        b.hook('b', 'item-toggle-public').click();
        assert.equal(menu.hidden, true);
        assert.equal(trigger.getAttribute('aria-expanded'), 'false');
        await flush();
        assert.equal(last().method + ' ' + last().url, 'PUT /raccoon-layouts/3');
        assert.deepEqual(last().body, { is_public: true });
        assert.equal(b.hook('b', 'item-toggle-public').textContent.trim(), 'Make private');

        b.hook('b', 'item-copy').click();
        await flush();
        assert.equal(last().method + ' ' + last().url, 'POST /raccoon-layouts/3/copy');
        assert.ok(optionValues(b.hook('b', 'select')).includes('4'));

        b.hook('b', 'item-set-default').click();
        await flush();
        assert.equal(last().method + ' ' + last().url, 'POST /raccoon-layouts/3/default');

        b.hook('b', 'item-save-as').click();
        await flush();
        assert.equal(last().method + ' ' + last().url, 'POST /raccoon-layouts/store');
        assert.equal(last().body.name, 'New B');
        assert.equal(last().body.page_key, 'b');
        assert.equal(b.hook('b', 'select').value, '5');

        b.hook('b', 'item-save').click();
        await flush();
        assert.equal(last().method + ' ' + last().url, 'PUT /raccoon-layouts/5');
        assert.ok(last().body.layout_data);

        b.hook('b', 'item-rename').click();
        await flush();
        assert.deepEqual(last().body, { name: 'Renamed' });
        assert.ok(optionTexts(b.hook('b', 'select')).includes('Renamed'));

        b.hook('b', 'item-delete').click();
        await flush();
        assert.equal(last().method + ' ' + last().url, 'DELETE /raccoon-layouts/5');
        assert.equal(b.hook('b', 'select').value, '');
        assert.ok(!optionValues(b.hook('b', 'select')).includes('5'));

        // Disabled items do nothing.
        const before = b.calls.length;
        b.hook('b', 'item-save').click();
        b.hook('b', 'item-delete').click();
        await flush();
        assert.equal(b.calls.length, before);
        assert.deepEqual(b.errors, []);
    },

    async 'menus: independent, closed by an outside click and by Escape'() {
        const { b } = multiPage();
        b.domContentLoaded();
        await flush();
        const menuA = b.hook('a', 'menu');
        const menuB = b.hook('b', 'menu');

        b.hook('a', 'menu-trigger').click();
        assert.equal(menuA.hidden, false);
        assert.equal(menuB.hidden, true);

        b.hook('b', 'menu-trigger').click();
        assert.equal(menuA.hidden, true, 'a click in another dropdown closes the menu');
        assert.equal(menuB.hidden, false);

        b.hook('b', 'menu-trigger').click();
        assert.equal(menuB.hidden, true, 'the trigger toggles');

        b.hook('b', 'menu-trigger').click();
        b.document.dispatchEvent(new Event('keydown', { key: 'Escape' }));
        assert.equal(menuB.hidden, true);

        b.hook('a', 'menu-trigger').click();
        b.document.body.click();
        assert.equal(menuA.hidden, true);
    },

    async 'detach runs the view teardown'() {
        const { b, gridA } = multiPage();
        b.domContentLoaded();
        await flush();
        const instA = b.wrapper('a').__raccoonLayouts;
        instA.detach();
        assert.equal(b.wrapper('a').__raccoonLayouts, undefined);

        const selA = b.hook('a', 'select');
        selA.value = '1';
        change(selA);
        b.hook('a', 'menu-trigger').click();
        await flush();
        assert.equal(gridA.applied.length, 0);
        assert.equal(b.hook('a', 'menu').hidden, true);
        assert.deepEqual(b.errors, []);
    },

    async 'legacy dropdown next to an attached instance: instance events do not touch the legacy select'() {
        const gridN = grid();
        const b = browser(MIXED, {
            globals: { gridN },
            respond(method, url) {
                if (method === 'GET' && /^\/raccoon-layouts\/page\/[0-9a-f]{40}$/.test(url)) {
                    return [200, [{ id: 10, name: 'Legacy 1', layout_data: { a: 1 }, is_public: false, is_default: false }]];
                }
                if (method === 'GET' && url === '/raccoon-layouts/page/n') {
                    return [200, { data: [L(20, 'N1', { is_default: true })], meta: { can_publish: true } }];
                }
                if (method === 'POST' && url === '/raccoon-layouts/store') return [201, L(21, 'N2')];
                if (method === 'POST' && url === '/raccoon-layouts/20/copy') return [201, L(22, 'Copy of N1')];
                if (method === 'POST' && url === '/raccoon-layouts/20/default') return [200, L(20, 'N1', { is_default: true })];
                if (method === 'PUT') return [200, L(20, 'N1 bis')];
                if (method === 'DELETE') return [200, { message: 'Deleted' }];
                return [500, { message: 'unexpected' }];
            },
        });
        b.domContentLoaded();
        await flush();

        const legacySelect = b.document.getElementById('raccoon-layouts-select');
        assert.deepEqual(optionValues(legacySelect), ['', '10']);
        assert.deepEqual(optionValues(b.hook('n', 'select')), ['', '20']);
        assert.equal(b.hook('n', 'select').value, '20');
        const legacyOptions = legacySelect.options.slice();

        const inst = b.wrapper('n').__raccoonLayouts;
        const seen = [];
        b.document.addEventListener('raccoon-layouts:copied', (e) => seen.push(e.target === b.document));
        await inst.saveAs('N2');
        await inst.copy(20);
        await inst.setDefault(20);
        await inst.rename(20, 'N1 bis');
        await inst.delete(21);
        await inst.load(20);
        await flush();

        assert.deepEqual(seen, [false], 'instance events reach document with the container as target');
        assert.deepEqual(b.errors, [], 'no legacy listener crashed');
        assert.equal(legacySelect.options.length, legacyOptions.length);
        assert.ok(legacySelect.options.every((o, i) => o === legacyOptions[i]), 'legacy select not rebuilt');

        // The legacy menu state is scoped to the legacy markup.
        legacySelect.value = '';
        change(legacySelect);
        assert.equal(b.hook('n', 'item-save').getAttribute('aria-disabled'), 'false');

        // The legacy dropdown still reacts to the legacy (document) events.
        b.rl.setLocale('it');
        assert.equal(b.document.getElementById('raccoon-layouts-item-save').textContent, 'Salva');
        assert.deepEqual(b.errors, []);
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
