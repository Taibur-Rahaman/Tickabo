/* Test-only harness (Brief G item 9, §H2): runs public/admin-assets/admin-dashboard.js exactly as
 * shipped, in Node, against a permissive fake DOM and a fake fetch, then drives the Balance filter
 * twice — once back to Lifetime with stale custom dates in the fields, once as a custom range —
 * and reports the From/To field values after each apply.
 *
 * stdin  JSON { script, api }
 * stdout JSON { lifetime: { from, to, call }, custom: { from, to, call } }
 *          `call` is the last GET /admin/balance path the script requested in that scenario.
 *
 * The fake DOM auto-creates any id the script asks for (the full console has hundreds); the
 * PHP test separately asserts the real shell actually carries the balance ids. No dependency:
 * Node's standard library only.
 */
'use strict';
const input = JSON.parse(require('fs').readFileSync(0, 'utf8'));

class El {
    constructor(tag, id) {
        this.tagName = String(tag).toUpperCase();
        this.id = id || '';
        this.children = [];
        this.own = '';
        this.className = '';
        this.hidden = false;
        this.disabled = false;
        this.value = '';
        this.checked = false;
        this.dataset = {};
        this.listeners = {};
        this.classList = {
            add: () => {},
            remove: () => {},
            contains: () => false,
            toggle: () => {},
        };
    }
    get textContent() { return this.own + this.children.map((c) => c.textContent).join(' '); }
    set textContent(v) { this.children = []; this.own = v === null || v === undefined ? '' : String(v); }
    append(...nodes) { nodes.forEach((n) => this.children.push(n)); return this; }
    appendChild(c) { this.children.push(c); return c; }
    addEventListener(type, fn) { (this.listeners[type] = this.listeners[type] || []).push(fn); }
    removeEventListener() {}
    setAttribute() {}
    removeAttribute() {}
    getAttribute() { return null; }
    insertRow() { const tr = new El('tr'); this.children.push(tr); return tr; }
    fire(type, ev) { return Promise.all((this.listeners[type] || []).map((fn) => fn(ev || {}))); }
}

const byId = {};
const calls = [];
const ready = [];
const mountCbs = [];

global.document = {
    getElementById(id) { return (byId[id] = byId[id] || new El('div', id)); },
    querySelector(sel) {
        if (sel === 'meta[name="tickabo-api"]') return { content: input.api };
        return null;
    },
    querySelectorAll() { return []; },
    createElement(tag) { return new El(tag); },
    addEventListener(type, fn) { if (type === 'DOMContentLoaded') ready.push(fn); },
    hidden: false,
    body: new El('body'),
};
global.window = {
    location: { hash: '', assign() {} },
    addEventListener() {},
    scrollTo() {},
};
global.location = global.window.location;
global.setInterval = () => 0;
global.clearInterval = () => {};
global.TickaboSession = {
    onMount(cb) { mountCbs.push(cb); },
    start(enter) { mountCbs.forEach((cb) => cb()); enter('test-token'); },
    adopt: async () => ({ status: 200 }),
    expired: () => {},
    refusal: () => '',
    signOut: async () => {},
    portal: () => 'admin',
};

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

global.fetch = async (url, opts) => {
    opts = opts || {};
    const method = opts.method || 'GET';
    const path = String(url).startsWith(input.api) ? String(url).slice(input.api.length) : String(url);
    calls.push({ method, path });
    let body = { data: {} };
    if (path === '/auth/me') {
        body = { data: { name: 'Test Admin', email: 'admin@test', roles: [{ role: 'super_admin' }] } };
    } else if (path.startsWith('/admin/balance')) {
        const q = new URLSearchParams(path.split('?')[1] || '');
        body = {
            data: {
                range: q.get('range') || 'lifetime',
                totals: { gross_minor: 0, commission_minor: 0, net_minor: 0, balance_minor: 0, payouts_sent_minor: 0, orders_paid: 0, tickets_sold: 0 },
                organizers: [],
            },
        };
    }
    return { status: 200, ok: true, json: async () => body };
};

const lastBalanceCall = () => {
    const found = calls.filter((c) => c.path.startsWith('/admin/balance')).pop();
    return found ? found.path : null;
};

(async () => {
    require(input.script);
    ready.forEach((fn) => fn());
    await sleep(300); // let enter() and its list loads settle (errors land in its catch)

    const form = document.getElementById('balanceFilter');
    const range = document.getElementById('fBalanceRange');
    const from = document.getElementById('fBalanceFrom');
    const to = document.getElementById('fBalanceTo');

    // Scenario 1 — the §H2 defect: custom dates typed, range returned to Lifetime, Show applied.
    range.value = 'lifetime';
    from.value = '2026-11-01';
    to.value = '2026-11-30';
    await form.fire('submit', { preventDefault() {} });
    await sleep(50);
    const lifetime = { from: from.value, to: to.value, call: lastBalanceCall() };

    // Scenario 2 — custom range must keep its dates (the fix must not clear those).
    range.value = 'custom';
    from.value = '2026-11-01';
    to.value = '2026-11-30';
    await form.fire('submit', { preventDefault() {} });
    await sleep(50);
    const custom = { from: from.value, to: to.value, call: lastBalanceCall() };

    process.stdout.write(JSON.stringify({ lifetime, custom }));
})().catch((e) => { process.stderr.write(String((e && e.stack) || e)); process.exit(1); });
