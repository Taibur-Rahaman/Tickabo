/* Test-only harness (PATCH-13): runs public/panel-assets/session.js exactly as shipped, in Node, across several
 * simulated page loads that share ONE fake IndexedDB (the browser's storage survives a reload, a navigation to
 * another panel and a second tab; JS memory does not). Every page load is a fresh copy of the script.
 *
 * stdin  JSON { script, api, login: { token, expires_at }, pages: [{ path, shell, signed }], forbidden: path|null }
 *        shell/signed are the REAL server answers for that path (anonymous / with the bearer token).
 * stdout JSON { steps: [...], calls: [{ method, url, auth, mount }], storage: [Web Storage accesses], cookie: bool }
 *
 * The fake fetch answers a page GET with the signed-in HTML only for "Authorization: Bearer <the token>" while the
 * token is not revoked; POST {api}/auth/logout revokes it. No dependency: Node's standard library only.
 */
'use strict';
const input = JSON.parse(require('fs').readFileSync(0, 'utf8'));

// ------------------------------------------------------------------ fake IndexedDB (persists across page loads)
const databases = {};
function fakeIndexedDB() {
    return {
        open(name) {
            const req = {};
            setTimeout(() => {
                const fresh = !databases[name];
                if (fresh) databases[name] = {};
                const stores = databases[name];
                const db = {
                    createObjectStore(n, opts) { stores[n] = { keyPath: opts.keyPath, rows: new Map() }; },
                    transaction(names, mode) {
                        let pending = 0;
                        const t = {};
                        const settle = () => setTimeout(() => { if (pending === 0 && t.oncomplete) t.oncomplete(); }, 0);
                        const request = (work) => {
                            pending++;
                            const r = {};
                            setTimeout(() => { r.result = work(); pending--; if (r.onsuccess) r.onsuccess(); settle(); }, 0);
                            return r;
                        };
                        t.objectStore = (n) => {
                            const st = stores[n];
                            return {
                                get: (k) => request(() => st.rows.get(k)),
                                put: (v) => { if (mode !== 'readwrite') throw new Error('readonly'); return request(() => st.rows.set(v[st.keyPath], v)); },
                                delete: (k) => { if (mode !== 'readwrite') throw new Error('readonly'); return request(() => st.rows.delete(k)); },
                            };
                        };
                        settle();
                        return t;
                    },
                };
                req.result = db;
                if (fresh && req.onupgradeneeded) req.onupgradeneeded();
                if (req.onsuccess) req.onsuccess();
            }, 0);
            return req;
        },
    };
}
const row = (k) => { const db = databases['tickabo-session']; const r = db && db.kv ? db.kv.rows.get(k) : undefined; return r ? r.v : undefined; };

// ------------------------------------------------------------------ fake server
const calls = [];
let revoked = false;
let shellOnce = false; // Brief K: the next mount answers with the anonymous shell although the token is valid
const validTokens = new Set([input.login.token]);
let forbiddenPath = input.forbidden || null;
function pageFor(path) { return input.pages.find((p) => p.path === path); }
const bearer = (auth) => (auth.startsWith('Bearer ') ? auth.slice(7) : '');

global.fetch = async (url, opts) => {
    opts = opts || {};
    const headers = opts.headers || {};
    const method = opts.method || 'GET';
    const auth = headers.Authorization || '';
    calls.push({ method, url: String(url), auth: auth ? auth.replace(/^Bearer .+$/, 'Bearer <token>') : '', bearerOk: validTokens.has(bearer(auth)), mount: headers['X-Tickabo-Panel'] === 'mount', credentials: opts.credentials || null });
    if (method === 'POST' && url === input.api + '/auth/logout') {
        if (bearer(auth) === input.login.token) revoked = true;
        validTokens.delete(bearer(auth));
        return { status: 200, ok: true, text: async () => '{}', json: async () => ({}) };
    }
    // Brief K: the token check behind a shell mount answer, and the sliding-expiry refresh.
    if (method === 'GET' && url === input.api + '/auth/me') {
        const ok = validTokens.has(bearer(auth));
        return { status: ok ? 200 : 401, ok, text: async () => '{}', json: async () => ({}) };
    }
    if (method === 'POST' && url === input.api + '/auth/portal') {
        if (!validTokens.has(bearer(auth))) return { status: 401, ok: false, text: async () => '{}', json: async () => ({}) };
        validTokens.add('refreshed-token');
        const body = JSON.parse(opts.body || '{}');
        const data = { token: 'refreshed-token', expires_at: new Date(Date.now() + 12 * 3600 * 1000).toISOString(), portal: body.portal };
        return { status: 200, ok: true, text: async () => JSON.stringify(data), json: async () => data };
    }
    const page = pageFor(String(url).replace(/^https?:\/\/[^/]+/, '')); // same-origin absolute URL = its path
    if (!page) return { status: 404, ok: false, text: async () => '' };
    if (forbiddenPath === page.path && auth) return { status: 403, ok: false, text: async () => '{"message":"Forbidden."}' };
    if (shellOnce && auth) { shellOnce = false; return { status: 200, ok: true, text: async () => page.shell }; }
    const valid = validTokens.has(bearer(auth));
    return { status: 200, ok: true, text: async () => (valid ? page.signed : page.shell) };
};

// ------------------------------------------------------------------ fake DOM, from the real HTML
function parse(html) {
    const metas = {};
    html.replace(/<meta name="([^"]+)" content="([^"]*)">/g, (_, n, c) => { metas[n] = c; return ''; });
    const parts = {};
    // A [data-panel-part] element's inner HTML, matched by tag (sections nest, so count depth).
    const open = /<(section|div|dialog) id="([^"]+)" data-panel-part[^>]*>/g;
    let m;
    while ((m = open.exec(html))) {
        const tag = m[1]; let depth = 1; let i = open.lastIndex;
        const re = new RegExp('<(/?)' + tag + '\\b[^>]*>', 'g'); re.lastIndex = i;
        let n;
        while (depth && (n = re.exec(html))) { depth += n[1] ? -1 : 1; if (!depth) parts[m[2]] = html.slice(i, n.index); }
    }
    return { metas, parts };
}
function node(id, inner) {
    return {
        id, hidden: false,
        childNodes: inner && inner.trim() ? [{ html: inner }] : [],
        replaceChildren(...kids) { this.childNodes = kids; },
        get inner() { return this.childNodes.map((k) => k.html).join(''); },
    };
}
function docFrom(html) {
    const p = parse(html);
    const els = {};
    Object.keys(p.parts).forEach((id) => { els[id] = node(id, p.parts[id]); });
    return {
        querySelector(sel) { const m = /^meta\[name="([^"]+)"\]$/.exec(sel); return m && p.metas[m[1]] !== undefined ? { content: p.metas[m[1]] } : null; },
        getElementById(id) { return els[id] || null; },
        querySelectorAll(sel) { return sel === '[data-panel-part]' ? Object.values(els) : []; },
        importNode(n) { return { html: n.html }; },
        els,
    };
}

const storage = [];
const trap = (name) => new Proxy({}, { get(_, k) { storage.push(name + '.' + String(k)); return () => null; }, set(_, k) { storage.push(name + '.' + String(k)); return true; } });
let cookieTouched = false;

// One "page load": a fresh document from the real anonymous shell, a fresh copy of session.js, same storage.
function load(path) {
    const page = pageFor(path);
    const doc = docFrom(page.shell);
    doc.els['view-login'] = node('view-login', 'form');
    global.document = {
        querySelector: doc.querySelector, querySelectorAll: doc.querySelectorAll, importNode: doc.importNode,
        getElementById: (id) => doc.getElementById(id),
        get cookie() { cookieTouched = true; return ''; }, set cookie(v) { cookieTouched = true; },
    };
    global.window = { indexedDB: fakeIndexedDB() };
    global.indexedDB = global.window.indexedDB;
    global.location = { pathname: path, search: '', reload() {} };
    global.DOMParser = class { parseFromString(html) { return docFrom(html); } };
    global.localStorage = trap('localStorage');
    global.sessionStorage = trap('sessionStorage');
    delete require.cache[require.resolve(input.script)];
    require(input.script);
    return { S: global.window.TickaboSession, doc };
}
const filled = (doc) => Object.values(doc.els).filter((e) => e.id !== 'view-login' && e.inner.trim() !== '').map((e) => e.id);
const empty = (doc) => Object.values(doc.els).filter((e) => e.id !== 'view-login').every((e) => e.inner.trim() === '');

// Brief E §5: session.js keeps one sign-in per portal under 'token:<portal>'.
const TK = input.tokenKey || 'token';

(async () => {
    const steps = [];
    const [first, ...others] = input.pages.map((p) => p.path);

    // 1. First visit, nobody signed in: the login shell, no request at all.
    let page = load(first);
    let r = await page.S.resume();
    steps.push({ step: 'first-visit', token: r.token, calls: calls.length, empty: empty(page.doc), loginShown: !page.doc.els['view-login'].hidden });

    // 2. Sign-in on that page: the login response is handed to adopt(); the panel mounts.
    r = await page.S.adopt(input.login);
    const box = row(TK);
    const key = row('key');
    const ct = box ? Buffer.from(box.ct).toString('latin1') : '';
    steps.push({
        step: 'sign-in', status: r.status, sameToken: r.token === input.login.token, filled: filled(page.doc),
        stored: !!box, plaintextStored: ct.includes(input.login.token) || JSON.stringify(box || {}).includes(input.login.token),
        keyExtractable: key ? key.extractable : null, keyAlgorithm: key ? key.algorithm.name : null, exp: box ? box.exp : null,
    });

    // 3. Reload the same page: still signed in, no second sign-in.
    page = load(first);
    r = await page.S.resume();
    steps.push({ step: 'reload', path: first, status: r.status, sameToken: r.token === input.login.token, filled: filled(page.doc), loginHidden: page.doc.els['view-login'].hidden });

    // 4. Navigate to every other panel page (and a second tab is just another load): signed in everywhere.
    for (const path of others) {
        page = load(path);
        r = await page.S.resume();
        steps.push({ step: 'navigate', path, status: r.status, sameToken: r.token === input.login.token, filled: filled(page.doc) });
    }

    // 5. A page that refuses this account (403) keeps the sign-in for the others.
    if (input.forbidden) {
        page = load(input.forbidden);
        r = await page.S.resume();
        steps.push({ step: 'forbidden', status: r.status, kept: !!row(TK), empty: empty(page.doc) });
        forbiddenPath = null;
    }

    // 5b. Brief E §5: a page of ANOTHER portal does not use this sign-in at all — it shows its own login shell
    //     and asks the server nothing.
    if (input.otherPortal) {
        const n0 = calls.length;
        page = load(input.otherPortal);
        r = await page.S.resume();
        steps.push({ step: 'other-portal', token: r.token, calls: calls.length - n0, kept: !!row(TK), loginShown: !page.doc.els['view-login'].hidden });
    }

    // 6. Sign-out: revoked on the server, gone from storage, panel removed.
    page = load(first);
    await page.S.resume();
    await page.S.signOut();
    steps.push({ step: 'sign-out', revoked, stored: !!row(TK), empty: empty(page.doc), token: page.S.token() });

    // 7. The next load is the login shell again, with no request.
    const before = calls.length;
    page = load(others[0] || first);
    r = await page.S.resume();
    steps.push({ step: 'after-sign-out', token: r.token, calls: calls.length - before, empty: empty(page.doc) });

    // 8. A token the server no longer accepts (here: the revoked one) is dropped, not retried forever.
    page = load(first);
    r = await page.S.adopt(input.login); // the server answers the shell for a revoked token
    steps.push({ step: 'rejected-token', status: r.status, token: r.token, stored: !!row(TK), empty: empty(page.doc) });

    // 9. An expired sign-in is dropped at load without asking the server.
    revoked = false;
    validTokens.add(input.login.token);
    page = load(first);
    await page.S.adopt({ token: input.login.token, expires_at: '2000-01-01T00:00:00+00:00', portal: input.login.portal });
    const n = calls.length;
    page = load(first);
    r = await page.S.resume();
    steps.push({ step: 'expired', token: r.token, calls: calls.length - n, stored: !!row(TK) });

    // 10. Brief K: a mount answered with the anonymous shell (a cache/proxy served it without the
    //     Authorization header) must NOT delete a sign-in the API still accepts.
    page = load(first);
    await page.S.adopt(input.login);
    shellOnce = true;
    page = load(first);
    r = await page.S.resume();
    steps.push({ step: 'shell-answer', status: r.status, sameToken: r.token === input.login.token, stored: !!row(TK) });
    page = load(first);
    r = await page.S.resume();
    steps.push({ step: 'shell-answer-retry', status: r.status, sameToken: r.token === input.login.token, filled: filled(page.doc) });

    // 11. Brief K: a sign-in with less than half its life left is refreshed on resume (same portal),
    //     the old token revoked, and the panel mounts on the fresh token.
    page = load(first);
    await page.S.adopt({ token: input.login.token, expires_at: new Date(Date.now() + 3600 * 1000).toISOString(), portal: input.login.portal });
    page = load(first);
    r = await page.S.resume();
    steps.push({ step: 'refresh', status: r.status, refreshed: r.token === 'refreshed-token', stored: !!row(TK), exp: row(TK) ? row(TK).exp : null, oldRevoked: !validTokens.has(input.login.token), filled: filled(page.doc) });

    process.stdout.write(JSON.stringify({ steps, calls, storage, cookie: cookieTouched }));
})().catch((e) => { process.stderr.write(String((e && e.stack) || e)); process.exit(1); });
