/* Tickabo panel session (PATCH-13: MISMATCH-049, -041, -045). Vanilla JS, no build step.
 *
 * One sign-in for every panel page (admin, organizer, theme, customer), surviving reloads, navigation and tabs.
 *
 * The handoff, end to end:
 *  1. Sign-in is the existing POST /api/auth/login (JSON body in, JSON body out). The token arrives in that
 *     response body only: never in a URL, never in HTML, never in a cookie.
 *  2. adopt() stores it here, AES-GCM encrypted with a non-extractable key, in IndexedDB — the same scheme the
 *     scanner PWA uses for its tokens (scanner-assets/app.js), in a separate database ('tickabo-session') so the
 *     scanner's own store is never touched. Its expiry (expires_at, 720 min by default) is kept beside it.
 *  3. Every panel page is a login shell for a plain navigation. On load, resume() reads the token back and
 *     asks the server for the same page with "Authorization: Bearer …" (mount). The server answers the panel
 *     markup only for a valid token of an active account (PanelShell middleware); that markup is moved into
 *     the shell's [data-panel-part] slots. The token is only ever sent in the Authorization header.
 *  4. signOut() revokes the token on the server (POST /api/auth/logout), deletes it here and tells the other
 *     open tabs, which reload to their login shell.
 *  5. Brief K: resume() refreshes a token with less than half its life left (same portal, role re-checked
 *     server-side), and a mount that answers with the anonymous shell no longer deletes the sign-in until
 *     the API itself refuses the token — a cached shell must not sign an admin out.
 *
 * What this does not protect against: script running on this origin (XSS) can still use the stored key, as it
 * can on the scanner. The panels' CSP (script-src 'self', no inline script) is the defence there.
 * If IndexedDB or Web Crypto is unavailable (some private modes), the token falls back to memory only:
 * the page still works and reload asks to sign in again, as before this patch.
 */
(function () {
    'use strict';

    /* Brief G item 39 (§O): "Collapse sidebar" — one toggle for every sidebar: the console sidebars
     * (admin/organizer) and the panel-nav sidebar (customer account, admin payment gateways). This
     * file is the toggle's home because panel.session loads it in the head of every panel page, so
     * no page needs a new script tag and the console shells keep not loading nav.js.
     * Collapsed form: ICON-ONLY RAIL, not hide-fully — the rail keeps the control itself on screen
     * so the same button expands the sidebar back (see panel/sidebar-collapse.blade.php). The choice
     * lasts for this page only, kept in memory and written nowhere: a fresh navigation opens the
     * sidebar expanded again. That is deliberate — the panel scripts must never persist anything
     * beside the token (PanelLoginShellTest AC3), so no remembered-across-pages state lives here.
     * The stylesheets widen the content area while keeping the shell's side padding (console.css,
     * /css/tickabo-ui.css). Delegated clicks cover buttons the shell swaps in later (the nav is
     * fetched after sign-in); every button on the page is re-synced on each click. */
    let sidebarCollapsed = false;

    function syncCollapseButtons() {
        document.body.classList.toggle('sidebar-collapsed', sidebarCollapsed);
        document.querySelectorAll('[data-sidebar-collapse]').forEach(function (btn) {
            const text = sidebarCollapsed ? 'Expand sidebar' : 'Collapse sidebar';
            btn.setAttribute('aria-expanded', sidebarCollapsed ? 'false' : 'true');
            btn.setAttribute('title', text);
            const label = btn.querySelector('[data-collapse-label]');
            if (label) label.textContent = text;
        });
    }

    /* The node panel-session harness stubs document without addEventListener, and this file is
     * required at load time there; only wire the delegated toggle where a real DOM exists
     * (every browser has it), so the harness keeps loading the session logic. */
    if (typeof document.addEventListener === 'function') {
        document.addEventListener('click', function (ev) {
            const btn = ev.target && ev.target.closest ? ev.target.closest('[data-sidebar-collapse]') : null;
            if (btn) {
                sidebarCollapsed = !sidebarCollapsed;
                syncCollapseButtons();
                return;
            }
            // Brief K: the notifications popover closes on an outside click (it used to
            // stay open over the page, covering the buttons under it).
            const panel = document.getElementById('bellPanel');
            if (panel && !panel.hidden && !(ev.target.closest && ev.target.closest('.bell-wrap'))) {
                panel.hidden = true;
                const bell = document.getElementById('bellBtn');
                if (bell) bell.setAttribute('aria-expanded', 'false');
            }
            // Brief K: the EN/বাংলা toggle in every panel top bar. Signed in, the choice
            // is stored on the account (PUT /auth/me/locale, which also sets the cookie);
            // signed out, the guest switch sets the cookie. Either way the page reloads
            // in the new language. English is the default.
            const lang = ev.target && ev.target.closest ? ev.target.closest('[data-lang-toggle]') : null;
            if (lang) {
                ev.preventDefault();
                const next = (document.documentElement.lang || 'en').toLowerCase().indexOf('bn') === 0 ? 'en' : 'bn';
                if (current) {
                    fetch(meta('tickabo-api') + '/auth/me/locale', {
                        method: 'PUT',
                        headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: 'Bearer ' + current },
                        body: JSON.stringify({ locale: next }), credentials: 'same-origin', cache: 'no-store', referrerPolicy: 'no-referrer',
                    }).then(function () { location.reload(); }, function () { location.reload(); });
                } else {
                    location.href = '/locale/' + next + '?next=' + encodeURIComponent(location.pathname + location.hash);
                }
            }
        });
        document.addEventListener('keydown', function (ev) {
            if (ev.key !== 'Escape') return;
            const panel = document.getElementById('bellPanel');
            if (panel && !panel.hidden) {
                panel.hidden = true;
                const bell = document.getElementById('bellBtn');
                if (bell) { bell.setAttribute('aria-expanded', 'false'); bell.focus(); }
            }
        });
    }
    const safe = (p, fallback) => p.catch(() => fallback);
    const DB_NAME = 'tickabo-session';
    const STORE = 'kv';
    const CHANNEL = 'tickabo-session';
    const meta = (n, doc) => ((doc || document).querySelector('meta[name="' + n + '"]') || {}).content || '';

    let current = null;          // the token this page uses (memory copy of the stored one)
    let currentPortal = null;    // Brief E §5: which portal that token is for
    let mounted = false;
    const onMount = [];
    let channel = null;

    // ------------------------------------------------------------------ IndexedDB (same helpers as the scanner)
    let dbPromise = null;
    function db() {
        if (!dbPromise) {
            dbPromise = new Promise((resolve, reject) => {
                if (!window.indexedDB) { reject(new Error('no IndexedDB')); return; }
                const r = indexedDB.open(DB_NAME, 1);
                r.onupgradeneeded = () => { r.result.createObjectStore(STORE, { keyPath: 'k' }); };
                r.onsuccess = () => resolve(r.result);
                r.onerror = () => reject(r.error);
                r.onblocked = () => reject(new Error('IndexedDB blocked'));
            });
            dbPromise.catch(() => { dbPromise = null; });
        }
        return dbPromise;
    }
    async function tx(mode, fn) {
        const d = await db();
        return new Promise((resolve, reject) => {
            const t = d.transaction([STORE], mode);
            let out;
            Promise.resolve(fn(t.objectStore(STORE))).then((v) => { out = v; }, reject);
            t.oncomplete = () => resolve(out);
            t.onerror = () => reject(t.error);
            t.onabort = () => reject(t.error);
        });
    }
    const req2p = (r) => new Promise((res, rej) => { r.onsuccess = () => res(r.result); r.onerror = () => rej(r.error); });
    const kvGet = (k) => tx('readonly', (s) => req2p(s.get(k))).then((row) => (row || {}).v);
    const kvSet = (k, v) => tx('readwrite', (s) => { s.put({ k, v }); });
    const kvDel = (k) => tx('readwrite', (s) => { s.delete(k); });

    async function cryptoKey() {
        let key = await kvGet('key');
        if (!key) {
            key = await crypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
            await kvSet('key', key);
            // Brief K: two tabs first used at once can both generate a key; the last write wins in the store, so
            // re-read and use the stored one — encrypting with a key that was just overwritten would make the
            // token unreadable on the next page and sign the account out.
            key = (await kvGet('key')) || key;
        }
        return key;
    }

    // Brief E §5: one stored sign-in PER PORTAL (admin, organizer, customer, scanner), so an account that holds
    // several roles signs in to each portal separately and an admin sign-in never opens the organizer panel.
    // A page names its portal(s) in <meta name="tickabo-portal" content="admin"> (a shared page lists several,
    // first match wins); a page without one is a customer page.
    const PORTALS = ['admin', 'organizer', 'customer', 'scanner', 'staff']; // Brief M staff tab
    function pagePortals() {
        const list = meta('tickabo-portal').split(/\s+/).filter((p) => PORTALS.indexOf(p) !== -1);
        return list.length ? list : ['customer'];
    }
    const keyFor = (portal) => 'token:' + portal;

    // Brief J (addendum, Studio sign-in): Web Crypto exists only in a secure context (HTTPS or localhost). Where it
    // is missing, the sign-in used to fall back to memory only, so the admin console worked but every navigation
    // (Open the Studio) asked for a separate sign-in. The token is then kept in the same IndexedDB store without the
    // AES layer: still IndexedDB only (never Web Storage or a cookie), still this origin only.
    const hasCrypto = () => typeof crypto !== 'undefined' && !!crypto.subtle && typeof crypto.getRandomValues === 'function';
    let persisted = false; // true once this page's sign-in is in IndexedDB (it survives a navigation)
    let adoptions = 0;     // sign-ins made on this page (start() must not show the shell over one)

    async function store(token, expiresAt, portal) {
        if (!hasCrypto()) {
            await kvSet(keyFor(portal), { plain: token, exp: expiresAt || null });
            persisted = true;
            return;
        }
        const iv = crypto.getRandomValues(new Uint8Array(12));
        const ct = await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, await cryptoKey(), new TextEncoder().encode(token));
        await kvSet(keyFor(portal), { iv, ct, exp: expiresAt || null });
        persisted = true;
    }

    /** The stored sign-in for one portal: { token, exp } or null. */
    async function storedEntry(portal) {
        const box = await kvGet(keyFor(portal));
        if (!box) return null;
        if (box.exp && !(Date.parse(box.exp) > Date.now())) { await kvDel(keyFor(portal)); return null; }
        if (typeof box.plain === 'string') return { token: box.plain, exp: box.exp || null };
        // Brief K: an encrypted sign-in read where Web Crypto is missing (an insecure context) cannot be
        // decrypted HERE, but it is still good on the secure origin that stored it. Keep it — deleting it
        // here signed the account out everywhere for one insecure visit.
        if (!hasCrypto()) return null;
        try {
            const token = new TextDecoder().decode(await crypto.subtle.decrypt({ name: 'AES-GCM', iv: box.iv }, await cryptoKey(), box.ct));
            return { token, exp: box.exp || null };
        } catch (e) {
            await kvDel(keyFor(portal));
            return null;
        }
    }

    async function storedFor(portal) {
        const entry = await storedEntry(portal);
        return entry ? entry.token : null;
    }

    /** The first stored sign-in among this page's portals: { token, portal, exp } or null. */
    async function stored() {
        // The single pre-portal sign-in (before Brief E) was not tied to a portal: it is dropped, not reused.
        await safe(kvDel('token'), null);
        const list = pagePortals();
        for (let i = 0; i < list.length; i++) {
            const entry = await safe(storedEntry(list[i]), null);
            if (entry) return { token: entry.token, portal: list[i], exp: entry.exp };
        }
        return null;
    }


    // ------------------------------------------------------------------ other tabs
    function tell(what) {
        try { if (channel) channel.postMessage(what); } catch (e) { /* closed */ }
    }
    try {
        if (window.BroadcastChannel) {
            channel = new BroadcastChannel(CHANNEL);
            channel.onmessage = async (m) => {
                const d = m.data || {};
                if (pagePortals().indexOf(d.portal) === -1) return; // another portal's sign-in: not ours
                if (d.what === 'signed-out') {
                    if (current && currentPortal === d.portal) location.reload();
                } else if (d.what === 'need-token') {
                    // Brief J: another page of this portal opened with nothing stored (IndexedDB unavailable, e.g.
                    // some private modes): hand it this page's live sign-in, same origin only.
                    if (current && currentPortal === d.portal) tell({ what: 'token', id: d.id, portal: currentPortal, token: current });
                } else if (d.what === 'signed-in') {
                    const s = await safe(stored(), null);
                    if (s && s.token !== current) location.reload();
                }
            };
        }
    } catch (e) { channel = null; }

    /**
     * Brief J: nothing stored for this panel page. If another open tab of the same portal holds a live sign-in in
     * memory (its IndexedDB write failed), ask it over the same-origin BroadcastChannel. Panels only (admin,
     * organizer): a customer page never waits for this. Resolves { token, portal } or null within 400 ms.
     */
    function handoff() {
        const list = pagePortals().filter((p) => p === 'admin' || p === 'organizer');
        if (!channel || !list.length) return Promise.resolve(null);
        const id = Math.random().toString(36).slice(2) + Date.now().toString(36);
        return new Promise((resolve) => {
            let done = false;
            const listener = (m) => {
                const d = m.data || {};
                if (done || d.what !== 'token' || d.id !== id || list.indexOf(d.portal) === -1 || typeof d.token !== 'string') return;
                done = true;
                channel.removeEventListener('message', listener);
                resolve({ token: d.token, portal: d.portal });
            };
            channel.addEventListener('message', listener);
            list.forEach((portal) => tell({ what: 'need-token', id, portal }));
            setTimeout(() => { if (!done) { done = true; channel.removeEventListener('message', listener); resolve(null); } }, 400);
        });
    }

    // ------------------------------------------------------------------ mount
    const parts = () => Array.from(document.querySelectorAll('[data-panel-part]'));

    function unmount() {
        mounted = false;
        parts().forEach((el) => { el.replaceChildren(); });
    }

    /**
     * Asks the server for this page with the token and moves the panel sections into the shell.
     * Resolves { status: 200, doc } on success; { status: 401 } when the server did not accept the token;
     * the HTTP status (403, 404, …) when the page refused this account; { status: 0 } when offline.
     */
    async function mount(token) {
        const slots = parts();
        if (!slots.length) return { status: 200, doc: null }; // nothing to mount; the page's own API calls validate
        const url = meta('tickabo-mount') || (location.pathname + location.search);
        let res;
        try {
            res = await fetch(url, {
                headers: { Accept: 'text/html', Authorization: 'Bearer ' + token, 'X-Tickabo-Panel': 'mount' },
                credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
            });
        } catch (e) { return { status: 0 }; }
        if (!res.ok) return { status: res.status };
        let doc;
        try { doc = new DOMParser().parseFromString(await res.text(), 'text/html'); } catch (e) { return { status: 0 }; }
        if (meta('tickabo-session', doc) !== 'signed-in') return { status: 401 };
        slots.forEach((el) => {
            const src = el.id ? doc.getElementById(el.id) : null;
            el.replaceChildren(...(src ? Array.from(src.childNodes, (n) => document.importNode(n, true)) : []));
        });
        mounted = true;
        onMount.forEach((fn) => { try { fn(doc); } catch (e) { /* one page's wiring must not stop the others */ } });
        return { status: 200, doc };
    }

    async function revoke(token) {
        try {
            await fetch(meta('tickabo-api') + '/auth/logout', {
                method: 'POST', headers: { Accept: 'application/json', Authorization: 'Bearer ' + token },
                credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
            });
        } catch (e) { /* offline: the token still expires on the server at expires_at */ }
    }

    /** Forget a token the server no longer accepts (only while it is still the stored one). */
    async function forget(token) {
        const t = token || current;
        if (t && current === t) { current = null; currentPortal = null; }
        const now = await safe(stored(), null);
        if (now && now.token === t) { await safe(kvDel(keyFor(now.portal)), null); tell({ what: 'signed-out', portal: now.portal }); }
        unmount();
    }

    /**
     * Brief K: sliding expiry. A token lives 720 minutes from sign-in with no refresh, so an admin who
     * signed in in the morning was signed out mid-evening however active the console was. When less than
     * half of that life is left, swap the sign-in for a fresh token of the SAME portal (POST /api/auth/portal
     * re-checks the role server-side, Brief H) and revoke the old one. An idle sign-in still expires on
     * schedule; only a browser that comes back while the token is alive is kept signed in. Any failure
     * (offline, refused) keeps the old token and lets the mount decide.
     */
    async function refresh(s) {
        const api = meta('tickabo-api');
        if (!api || !s || !s.exp) return s;
        const left = Date.parse(s.exp) - Date.now();
        if (!(left > 0) || left > 6 * 3600 * 1000) return s;
        try {
            const res = await fetch(api + '/auth/portal', {
                method: 'POST', credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: 'Bearer ' + s.token },
                body: JSON.stringify({ portal: s.portal, token_name: 'session-refresh' }),
            });
            if (!res.ok) return s;
            const data = await res.json();
            if (!data || !data.token || data.token === s.token) return s;
            await safe(store(data.token, data.expires_at, s.portal), null);
            await revoke(s.token);
            tell({ what: 'signed-in', portal: s.portal });
            return { token: data.token, portal: s.portal, exp: data.expires_at || null };
        } catch (e) { return s; }
    }

    /** Is this token still accepted by the API? HTTP status, or 0 when the network is down. */
    async function verify(token) {
        const api = meta('tickabo-api');
        if (!api) return 0;
        try {
            const res = await fetch(api + '/auth/me', {
                headers: { Accept: 'application/json', Authorization: 'Bearer ' + token },
                credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
            });
            return res.status;
        } catch (e) { return 0; }
    }

    /**
     * Brief K: mount, but never destroy a sign-in on a shell answer alone. The panel pages answer a mount
     * with the login shell (200, no signed-in marker) both for a dead token AND when a cache or proxy
     * served the anonymous shell without the Authorization header reaching the app — the old code treated
     * both as "expired" and deleted the stored token, signing the admin out for good. Now: a newer stored
     * sign-in (another tab signed in or refreshed while this page loaded) is tried first; otherwise the
     * token is checked against the API and only a real 401/403 forgets it. A token the API still accepts
     * is kept and the page shows the retry message (status 0) instead of a fresh sign-in.
     */
    async function mountChecked(token) {
        let r = await mount(token);
        if (r.status !== 401) return Object.assign({ token }, r);
        const newer = await safe(stored(), null);
        if (newer && newer.token !== token) {
            current = newer.token;
            currentPortal = newer.portal;
            r = await mount(newer.token);
            if (r.status !== 401) return Object.assign({ token: newer.token }, r);
            token = newer.token;
        }
        const v = await verify(token);
        if (v === 401 || v === 403) { await forget(token); return { token: null, status: 401 }; }
        return { token, status: 0 };
    }

    // ------------------------------------------------------------------ public API
    window.TickaboSession = {
        /** fn(doc) runs after every successful mount: wire the panel's freshly mounted elements here. */
        onMount(fn) { onMount.push(fn); },

        /** The token this page is using, or null. */
        token() { return current; },

        /** Brief E §5: the portal a sign-in on this page is for (sent as `portal` to POST /api/auth/login). */
        portal() { return pagePortals()[0]; },

        isMounted() { return mounted; },

        /** Brief J: false when this page's sign-in lives in memory only (a navigation would lose it). */
        persistent() { return persisted; },

        /**
         * Page load: picks up the stored sign-in, if any.
         * { token: null } — nobody is signed in on this browser: show the login shell.
         * { token, status: 200, doc } — signed in and the panel is mounted.
         * { token: null, status: 401 } — the stored token is no longer valid (expired, revoked, account suspended).
         * { token, status: 403|404|0 } — signed in, but this page refused this account (or the network is down).
         */
        async resume() {
            let s = await safe(stored(), null);
            if (s) persisted = true;
            if (s) s = await refresh(s);
            if (!s) s = await handoff();
            if (!s) return { token: null };
            const token = s.token;
            current = token;
            currentPortal = s.portal;
            // A stored sign-in exists: keep the sign-in form out of sight while it is checked (no flash on reload).
            // The page shows the form again itself if the check fails.
            const form = document.getElementById('view-login');
            if (form) form.hidden = true;
            return mountChecked(token);
        },

        /**
         * After a successful POST /api/auth/login (or register): keep the token and mount the panel.
         * data is the login response body: { token, expires_at }. Same result shape as resume().
         */
        /** Brief K unified login: which portal is already signed in on this browser, or null (no token exposed). */
        async storedSignIn() {
            const s = await safe(stored(), null);
            return s ? { portal: s.portal } : null;
        },

        async adopt(data, options) {
            const token = data && data.token;
            if (!token) return { token: null, status: 401 };
            adoptions++;
            // The login answer says which portal the token is for; the page's own portal otherwise.
            const portal = PORTALS.indexOf(data.portal) !== -1 ? data.portal : pagePortals()[0];
            const previous = (currentPortal === portal ? current : null) || await safe(storedFor(portal), null);
            current = token;
            currentPortal = portal;
            await safe(store(token, data.expires_at, portal), null);
            // The browser holds one sign-in per portal. A new sign-in to the same portal replaces it, and the
            // replaced token is revoked so it does not stay valid on the server until it expires.
            if (previous && previous !== token) await revoke(previous);
            tell({ what: 'signed-in', portal: portal });
            // Brief K unified login seeds the other portals' sign-ins without mounting each one.
            if (options && options.mount === false) return { token, status: 200 };
            return mountChecked(token);
        },

        /** Sign-out: revoke on the server, forget here, and sign out the other tabs too. */
        async signOut() {
            const s = current ? { token: current, portal: currentPortal } : await safe(stored(), null);
            current = null;
            currentPortal = null;
            if (s && s.token) await revoke(s.token);
            if (s && s.portal) { await safe(kvDel(keyFor(s.portal)), null); tell({ what: 'signed-out', portal: s.portal }); }
            unmount();
        },

        /**
         * The server answered 401 for this token: forget it (only if it is still the stored one, so a stale tab
         * cannot wipe a newer sign-in) and remove the panel.
         */
        async expired(token) {
            await forget(token);
        },

        /**
         * The usual page start: enter(token) when a stored sign-in mounts, otherwise shell(message) shows the
         * page's sign-in form (message is '' for a first visit).
         */
        async start(enter, shell) {
            const before = adoptions;
            const s = await this.resume();
            if (s.token && s.status === 200) return enter(s.token);
            // A sign-in was made on this page while resume() was still looking (Brief J hand-over wait): that
            // sign-in's own handler enters the panel; showing the shell now would undo it.
            if (adoptions !== before) return undefined;
            return shell(s.token || s.status === 401 ? this.refusal(s.status) : '');
        },

        /** The message for a mount/sign-in that did not open the panel. */
        refusal(status) {
            if (status === 401) return 'Your sign-in expired. Please sign in again.';
            if (status === 403) return 'This sign-in cannot open this page. Sign in with an account that can.';
            if (status === 404) return 'This page was not found for this account.';
            if (status === 0 || status === undefined) return 'No connection. Check the network and try again.';
            return 'Something went wrong (' + status + ').';
        },

        /** Re-mounts with the current token (e.g. after the page changed its own URL). */
        async remount() { return current ? mount(current) : { status: 401 }; },
    };

})();
