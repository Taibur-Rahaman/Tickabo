#!/usr/bin/env node
/**
 * Brief G item 18 (§K2) — misleading "Per-event fee discount saved." toast.
 *
 * Drives the REAL public/admin-assets/admin-dashboard.js in a stubbed DOM
 * (no browser needed) and asserts the toast fires ONLY on an actual save:
 *
 *   1. Changing the event selector (GET only) never PUTs and never toasts "saved".
 *   2. Submitting the form with the just-loaded values is a no-op: no PUT,
 *      no green "saved" toast — a neutral "Nothing to save" note instead.
 *   3. Submitting with changed values PUTs once and shows the green "saved" toast.
 *   4. After a save / clear, submitting the unchanged values is again a no-op.
 *
 * Run:  node tests/js/fee-discount-toast.test.js
 *        ADMIN_DASHBOARD_JS=<path> node tests/js/fee-discount-toast.test.js
 * Exit code 0 = all assertions pass, 1 = failure. No dependencies.
 */
'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const jsPath = process.env.ADMIN_DASHBOARD_JS
    || path.join(__dirname, '..', '..', 'public', 'admin-assets', 'admin-dashboard.js');

// ---------------------------------------------------------------- stubs

function makeElement(id) {
    const el = {
        id,
        value: '',
        textContent: '',
        hidden: false,
        className: '',
        dataset: {},
        style: {},
        _listeners: {},
        addEventListener(type, fn) { (this._listeners[type] = this._listeners[type] || []).push(fn); },
        removeEventListener() {},
        appendChild() { return el; },
        setAttribute() {},
        getAttribute() { return null; },
        querySelectorAll() { return []; },
        querySelector() { return null; },
        closest() { return null; },
        classList: { add() {}, remove() {}, toggle() {}, contains() { return false; } },
    };
    return el;
}

const elements = {};
const sandbox = {
    console,
    JSON,
    Math,
    Number,
    Object,
    Array,
    String,
    Promise,
    setTimeout,
    clearTimeout,
    setInterval,
    clearInterval,
    location: { hash: '', reload() {} },
    document: {
        hidden: false,
        querySelector() { return null; },
        querySelectorAll() { return []; },
        createElement() { return makeElement('option'); },
        getElementById(id) { return (elements[id] = elements[id] || makeElement(id)); },
        addEventListener() {},
    },
    TickaboSession: {
        _mount: null,
        onMount(fn) { this._mount = fn; },
        start() {},
        portal() { return 'admin'; },
    },
};
sandbox.window = sandbox;
sandbox.globalThis = sandbox;

// ---------------------------------------------------------------- fake API

// Server-side discount state per event id (what GET returns / PUT updates).
const serverState = {
    'ev-v96mc6': { event_code: 'EV-V96MC6', event_title: 'Michal Jackson Live', platform_fee_percent_override: 2, platform_fee_discount_amount_minor: null },
    'ev-zamrna': { event_code: 'EV-ZAMRNA', event_title: 'Dhaka Winter Music Night', platform_fee_percent_override: null, platform_fee_discount_amount_minor: null },
};
const fetchLog = []; // { method, path, body }

function presenter(id) {
    const s = serverState[id];
    return {
        event_id: id,
        event_code: s.event_code,
        event_title: s.event_title,
        organizer_id: 'org-1',
        default_fee_percent: 10,
        platform_fee_percent_override: s.platform_fee_percent_override,
        platform_fee_discount_amount_minor: s.platform_fee_discount_amount_minor,
        effective_fee_percent: s.platform_fee_percent_override ?? 10,
        has_discount: s.platform_fee_percent_override !== null || s.platform_fee_discount_amount_minor !== null,
    };
}

sandbox.fetch = async (url, opts) => {
    const method = (opts && opts.method) || 'GET';
    const body = opts && opts.body ? JSON.parse(opts.body) : undefined;
    fetchLog.push({ method, path: url, body });
    const m = url.match(/^\/admin\/events\/([^/]+)\/platform-fee$/);
    if (m && serverState[m[1]]) {
        if (method === 'GET') {
            return { status: 200, ok: true, json: async () => ({ data: presenter(m[1]) }) };
        }
        if (method === 'PUT') {
            serverState[m[1]].platform_fee_percent_override = body.platform_fee_percent_override ?? null;
            serverState[m[1]].platform_fee_discount_amount_minor = body.platform_fee_discount_amount_minor ?? null;
            return { status: 200, ok: true, json: async () => ({ data: presenter(m[1]) }) };
        }
    }
    return { status: 404, ok: false, json: async () => ({}) };
};

// ---------------------------------------------------------------- load the real file

vm.createContext(sandbox);
vm.runInContext(fs.readFileSync(jsPath, 'utf8'), sandbox, { filename: jsPath });
if (typeof sandbox.TickaboSession._mount !== 'function') {
    console.error('FAIL: admin-dashboard.js did not register TickaboSession.onMount');
    process.exit(1);
}
sandbox.TickaboSession._mount();

// ---------------------------------------------------------------- helpers

let failures = 0;
function check(name, cond, extra) {
    if (cond) { console.log('ok   ' + name); }
    else { failures++; console.log('FAIL ' + name + (extra !== undefined ? ' — ' + JSON.stringify(extra) : '')); }
}

const $ = (id) => (elements[id] = elements[id] || makeElement(id));
const puts = () => fetchLog.filter((c) => c.method === 'PUT');
const bannerText = () => $('banner').textContent;
const bannerKind = () => $('banner').className;

async function fire(el, type, ev) {
    const fns = el._listeners[type] || [];
    for (const fn of fns) await fn(ev || { preventDefault() {} });
}

(async () => {
    const select = $('eventFeeSelect');
    const percent = $('eventFeePercent');
    const amount = $('eventFeeAmount');
    const form = $('eventFeeForm');
    const clearBtn = $('eventFeeClear');

    // 1. Merely changing the selector to the discounted event: GET only, no toast.
    select.value = 'ev-v96mc6';
    await fire(select, 'change');
    check('selector change loads 2% into the field', percent.value === 2 || percent.value === '2', percent.value);
    check('selector change fires no PUT', puts().length === 0, fetchLog);
    check('selector change shows no "saved" toast', !bannerText().includes('saved'), bannerText());

    // 2. Submitting the just-loaded values: no PUT, no green "saved" toast.
    await fire(form, 'submit');
    check('unchanged submit fires no PUT', puts().length === 0, fetchLog);
    check('unchanged submit shows no "saved" toast', !bannerText().includes('saved'), bannerText());
    check('unchanged submit says nothing to save', bannerText().includes('Nothing to save'), bannerText());
    check('unchanged submit toast is neutral, not green', !bannerKind().includes('ok'), bannerKind());

    // 3. A real change saves once and toasts green.
    percent.value = '5';
    await fire(form, 'submit');
    check('changed submit fires exactly one PUT', puts().length === 1, fetchLog);
    check('changed submit PUTs the new percent', puts()[0].body.platform_fee_percent_override === 5, puts()[0].body);
    check('changed submit toasts "saved"', bannerText() === 'Per-event fee discount saved.', bannerText());
    check('changed submit toast is green', bannerKind().includes('ok'), bannerKind());

    // 4. Submitting the just-saved values again is a no-op.
    await fire(form, 'submit');
    check('re-submit of saved values fires no second PUT', puts().length === 1, fetchLog);
    check('re-submit shows no "saved" toast', !bannerText().includes('saved'), bannerText());

    // 5. Switching to an undiscounted event, then submitting empty fields: no-op.
    select.value = 'ev-zamrna';
    await fire(select, 'change');
    check('switching events fires no PUT', puts().length === 1, fetchLog);
    check('undiscounted event loads empty fields', percent.value === '' && amount.value === '', { percent: percent.value, amount: amount.value });
    await fire(form, 'submit');
    check('empty submit on undiscounted event fires no PUT', puts().length === 1, fetchLog);
    check('empty submit shows no "saved" toast', !bannerText().includes('saved'), bannerText());

    // 6. A fixed-amount change saves, then Clear clears — both real saves toast.
    amount.value = '150';
    await fire(form, 'submit');
    check('fixed-amount submit PUTs 15000 minor', puts().length === 2 && puts()[1].body.platform_fee_discount_amount_minor === 15000, puts()[1] && puts()[1].body);
    check('fixed-amount submit toasts "saved"', bannerText() === 'Per-event fee discount saved.', bannerText());
    await fire(clearBtn, 'click', { preventDefault() {} });
    check('clear PUTs nulls', puts().length === 3 && puts()[2].body.platform_fee_percent_override === null && puts()[2].body.platform_fee_discount_amount_minor === null, puts()[2] && puts()[2].body);
    check('clear toasts cleared, not "saved"', bannerText().includes('Discount cleared'), bannerText());
    await fire(form, 'submit');
    check('submit after clear fires no PUT', puts().length === 3, fetchLog);
    check('submit after clear shows no "saved" toast', !bannerText().includes('saved'), bannerText());

    // 7. A stale green toast must not survive a selector change: save for real,
    // then merely switch events — the "saved" toast goes away with the old event.
    select.value = 'ev-v96mc6';
    await fire(select, 'change');
    percent.value = '3';
    await fire(form, 'submit');
    check('setup save toasts "saved"', bannerText() === 'Per-event fee discount saved.', bannerText());
    const putsBeforeSwitch = puts().length;
    select.value = 'ev-zamrna';
    await fire(select, 'change');
    check('selector change after a save fires no PUT', puts().length === putsBeforeSwitch, fetchLog);
    check('selector change clears the stale "saved" toast', bannerText() === '', bannerText());
    check('selector change hides the banner', $('banner').hidden === true, $('banner').hidden);

    if (failures) { console.log(failures + ' assertion(s) failed'); process.exit(1); }
    console.log('All fee-discount toast assertions passed.');
})().catch((e) => { console.error('FAIL harness error:', e); process.exit(1); });
