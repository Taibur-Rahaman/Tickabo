#!/usr/bin/env node
/* Brief K lane 1: drive the real guest.js in a stub DOM.
   1. Loaded while the document is still parsing (defer stripped by a host/CDN optimizer),
      it must wait for DOMContentLoaded instead of finding no form and leaving steppers dead.
   2. +/- steppers and typing update quantity, total and the Buy button. */
'use strict';
const fs = require('fs'); const path = require('path'); const vm = require('vm');
const jsPath = path.join(__dirname, '..', '..', 'public', 'marketplace-assets', 'guest.js');

function el(attrs) {
    return Object.assign({
        value: '0', textContent: '', hidden: false, disabled: false, className: '', children: [],
        _attrs: attrs || {}, _listeners: {},
        getAttribute(k) { return this._attrs[k] ?? null; },
        setAttribute(k, v) { this._attrs[k] = v; },
        removeAttribute(k) { delete this._attrs[k]; },
        addEventListener(t, fn) { (this._listeners[t] = this._listeners[t] || []).push(fn); },
        querySelector() { return null; }, querySelectorAll() { return []; },
        appendChild(c) { this.children.push(c); return c; }, focus() {},
    });
}
function row(id, price, max, name) {
    const input = el(); const minus = el({ 'data-step': '-1' }); const plus = el({ 'data-step': '1' });
    const nameEl = el(); nameEl.textContent = name;
    const r = el({ 'data-type': id, 'data-price': String(price), 'data-max': String(max) });
    r.querySelector = (s) => s === '.co-count' ? input : s === '.co-type-name' ? nameEl
        : s === '[data-step="-1"]' ? minus : s === '[data-step="1"]' ? plus : null;
    r.querySelectorAll = (s) => s === '.co-step' ? [minus, plus] : [];
    return { r, input, minus, plus };
}
const general = row('t1', 50000, 4, 'General'); const vip = row('t2', 125000, 2, 'VIP');
const byId = {};
['co-total', 'co-submit', 'co-subtotal', 'co-lines', 'co-alert', 'co-done'].forEach((id) => { byId[id] = el(); });
const form = el({ 'data-api': '/api' });
form.querySelectorAll = (s) => s === '[data-type]' ? [general.r, vip.r] : [];
form.elements = { name: el(), phone: el(), email: el() };
byId['co-form'] = form;

let domReady = null;
const sandbox = {
    console, JSON, Math, Promise, setTimeout,
    document: {
        readyState: 'loading',
        getElementById: (id) => byId[id] || null,
        createElement: () => el(),
        addEventListener: (t, fn) => { if (t === 'DOMContentLoaded') domReady = fn; },
    },
    localStorage: { getItem: () => null, setItem() {} },
    sessionStorage: { getItem: () => null, setItem() {} },
    fetch: () => Promise.reject(new Error('no fetch in this test')),
};
sandbox.window = sandbox; sandbox.globalThis = sandbox;
vm.createContext(sandbox);
vm.runInContext(fs.readFileSync(jsPath, 'utf8'), sandbox, { filename: jsPath });

let failures = 0;
const check = (name, cond, extra) => { console.log((cond ? 'ok   ' : 'FAIL ') + name + (cond ? '' : ' — ' + JSON.stringify(extra))); if (!cond) failures++; };
const fire = (e, t) => (e._listeners[t] || []).forEach((fn) => fn({ preventDefault() {} }));

check('waits for DOMContentLoaded when loaded during parsing', typeof domReady === 'function');
check('steppers not bound before DOM ready', (general.plus._listeners.click || []).length === 0);
domReady();
check('Buy disabled at quantity 0', byId['co-submit'].disabled === true);
fire(general.plus, 'click'); fire(general.plus, 'click'); fire(vip.plus, 'click');
check('steppers set quantities', general.input.value === 2 && vip.input.value === 1, [general.input.value, vip.input.value]);
check('total updates (2x500 + 1250)', byId['co-total'].textContent === '৳২,২৫০', byId['co-total'].textContent);
check('Buy enabled with tickets picked', byId['co-submit'].disabled === false);
general.input.value = '99'; fire(general.input, 'input');
check('typing clamps to max', general.input.value === 4, general.input.value);
fire(general.minus, 'click');
check('minus steps down', general.input.value === 3, general.input.value);

if (failures) { console.log(failures + ' assertion(s) failed'); process.exit(1); }
console.log('All guest checkout assertions passed.');
