/* Test-only harness (OD-041): runs public/admin-assets/admin-login.js exactly as shipped, in Node,
 * against a small fake DOM and a fake fetch, then signs in once and reports what the page did.
 *
 * stdin  JSON { script, ids: [every id="" in the rendered shell], api, next, responses: { "GET /auth/me": { status, body } } }
 * stdout JSON { views: { id: hidden }, text: { id: textContent }, calls: [{ method, path, bearer }],
 *               created: [tag names the script created], storage: [Web Storage accesses],
 *               navigated: [URLs the script asked window.location to go to] }
 *
 * PATCH-13: public/panel-assets/session.js is loaded first, as the shell's <head> does. Node has no IndexedDB, so the
 * session keeps its token in memory here (its documented fallback); run-panel-session.js covers the stored path.
 *
 * The fake DOM knows only the ids the real shell has: asking for any other id throws, so a script/shell mismatch
 * fails the test. No dependency: Node's standard library only.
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
        this.listeners = {};
    }
    get textContent() { return this.own + this.children.map((c) => c.textContent).join(' '); }
    set textContent(v) { this.children = []; this.own = v === null || v === undefined ? '' : String(v); }
    appendChild(c) { this.children.push(c); return c; }
    addEventListener(type, fn) { (this.listeners[type] = this.listeners[type] || []).push(fn); }
    fire(type, ev) { return Promise.all((this.listeners[type] || []).map((fn) => fn(ev || {}))); }
    describe() { return { tag: this.tagName, cls: this.className, text: this.own, children: this.children.map((c) => c.describe()) }; }
}

const known = new Set(input.ids);
const byId = {};
const created = [];
const storage = [];
const calls = [];
const navigated = [];
const ready = [];

global.document = {
    getElementById(id) {
        if (!known.has(id)) throw new Error('The script asked for #' + id + ', which the shell does not have.');
        return (byId[id] = byId[id] || new El('div', id));
    },
    querySelector(sel) {
        if (sel === 'meta[name="tickabo-api"]') return { content: input.api };
        if (sel === 'meta[name="tickabo-next"]') return { content: input.next };
        return null;
    },
    querySelectorAll() { return []; }, // the admin sign-in shell has no [data-panel-part]
    createElement(tag) { created.push(String(tag).toLowerCase()); return new El(tag); },
    addEventListener(type, fn) { if (type === 'DOMContentLoaded') ready.push(fn); },
};
global.window = { location: { assign(u) { navigated.push(String(u)); } } };
const trap = (name) => new Proxy({}, { get(_, k) { storage.push(name + '.' + String(k)); return () => null; }, set(_, k) { storage.push(name + '.' + String(k)); return true; } });
global.localStorage = trap('localStorage');
global.sessionStorage = trap('sessionStorage');
global.fetch = async (url, opts) => {
    opts = opts || {};
    const method = opts.method || 'GET';
    const path = String(url).startsWith(input.api) ? String(url).slice(input.api.length) : String(url);
    calls.push({ method, path, bearer: /^Bearer \S+/.test((opts.headers || {}).Authorization || ''), credentials: opts.credentials || null });
    const r = input.responses[method + ' ' + path] || { status: 404, body: {} };
    return { status: r.status, ok: r.status >= 200 && r.status < 300, json: async () => r.body };
};

(async () => {
    require(require('path').resolve(__dirname, '../../../public/panel-assets/session.js'));
    global.TickaboSession = global.window.TickaboSession; // in a browser, window IS the global object
    require(input.script);
    ready.forEach((fn) => fn());
    document.getElementById('view-done').hidden = true; // as in the shell's HTML
    document.getElementById('logoutBtn').hidden = true;
    document.getElementById('loginEmail').value = 'someone@example.test';
    document.getElementById('loginPassword').value = 'not-a-real-password';
    await document.getElementById('loginForm').fire('submit', { preventDefault() {} });

    const views = {};
    const text = {};
    Object.keys(byId).forEach((id) => { views[id] = byId[id].hidden; text[id] = byId[id].textContent; });
    process.stdout.write(JSON.stringify({ views, text, calls, created, storage, navigated }));
})().catch((e) => { process.stderr.write(String((e && e.stack) || e)); process.exit(1); });
