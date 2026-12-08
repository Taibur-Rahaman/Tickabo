/* Tickabo shared admin sign-in shell (Phase 3.5, OD-041). Vanilla JS, no build step.
 * PATCH-13 (MISMATCH-041): an admin signs in here ONCE. The token joins the shared panel session
 * (/panel-assets/session.js: AES-GCM encrypted in IndexedDB, never Web Storage, never a URL), so the ?next= page and
 * every other panel page open already signed in. A browser that already holds an admin sign-in skips the form.
 * This file calls three endpoints and nothing else: POST /auth/login, GET /auth/me (plus POST /auth/logout).
 * On a successful admin sign-in it goes to the ?next= destination the server validated (an /admin/* path only,
 * default /admin/payment-gateways). A customer, organizer or staff account that signs in HERE is signed straight
 * back out and never stored; a non-admin sign-in already stored from another page is left alone (only the form is
 * shown). This shell never grants anything — the admin APIs enforce Super Admin / Admin-with-grant on every call.
 */
(function () {
    'use strict';
    const $ = (id) => document.getElementById(id);
    const meta = (n) => (document.querySelector('meta[name="' + n + '"]') || {}).content || '';
    const API = meta('tickabo-api');
    const NEXT = meta('tickabo-next');
    const S = { token: null };

    function banner(text, kind) {
        const b = $('banner');
        b.textContent = text || '';
        b.className = 'banner ' + (kind || '');
        b.hidden = !text;
    }

    async function api(path, opts) {
        opts = opts || {};
        const headers = { Accept: 'application/json' };
        if (S.token) headers.Authorization = 'Bearer ' + S.token;
        if (opts.body) headers['Content-Type'] = 'application/json';
        const res = await fetch(API + path, {
            method: opts.method || 'GET', headers, body: opts.body ? JSON.stringify(opts.body) : undefined,
            credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
        });
        let data = null;
        try { data = await res.json(); } catch (e) { /* empty */ }
        return { status: res.status, ok: res.ok, data: data || {} };
    }

    function showDone(name) {
        $('who').textContent = name || '';
        $('view-login').hidden = true;
        $('view-done').hidden = false;
        $('logoutBtn').hidden = false;
        $('doneText').textContent = 'Signed in' + (name ? ' as ' + name : '') + '. Continuing to ' + NEXT + '…';
        banner('');
        window.location.assign(NEXT);
    }

    async function forbidden(fresh) {
        // A non-admin account that just signed in here is dropped at once (revoked, never stored). One that was
        // already signed in on this browser keeps its sign-in for its own pages: only the admin form is shown.
        try { if (fresh && S.token) await api('/auth/logout', { method: 'POST' }); } catch (e) { /* offline */ }
        S.token = null;
        $('who').textContent = '';
        $('view-login').hidden = false;
        $('view-done').hidden = true;
        $('logoutBtn').hidden = true;
        banner('This sign-in is for admins only. Sign in as a Super Admin or an Admin.', 'bad');
    }

    /** Reads the role behind S.token: 'admin', 'other', or 'expired' (401) / 'error'. */
    async function role() {
        const me = await api('/auth/me');
        if (me.status === 401) return { kind: 'expired' };
        if (!me.ok) return { kind: 'error' };
        const profile = me.data.data || {};
        const roles = Array.isArray(profile.roles) ? profile.roles : [];
        const isAdmin = roles.some((x) => x && (x.role === 'admin' || x.role === 'super_admin'));
        return { kind: isAdmin ? 'admin' : 'other', name: profile.name || '' };
    }

    async function login(ev) {
        ev.preventDefault();
        const email = $('loginEmail').value.trim();
        const password = $('loginPassword').value;
        $('loginPassword').value = '';
        try {
            S.token = null;
            const r = await api('/auth/login', { method: 'POST', body: { email, password, portal: 'admin', token_name: 'admin-login' } });
            if (r.status !== 200) return banner(r.status === 429 ? 'Too many attempts. Wait a minute.' : (r.status === 403 && r.data && r.data.message ? r.data.message : 'Sign-in failed.'), 'bad');
            S.token = r.data.token;
            const who = await role();
            if (who.kind !== 'admin') return await forbidden(true);
            // Admin confirmed: only now does the token join the shared session (stored for the ?next= page).
            await TickaboSession.adopt(r.data);
            showDone(who.name);
        } catch (e) { banner('No connection.', 'warn'); }
    }

    async function logout() {
        S.token = null;
        await TickaboSession.signOut(); // revokes the token on the server, forgets it, signs out the other tabs
        $('who').textContent = '';
        $('view-login').hidden = false;
        $('view-done').hidden = true;
        $('logoutBtn').hidden = true;
        banner('');
    }

    document.addEventListener('DOMContentLoaded', () => {
        $('loginForm').addEventListener('submit', login);
        $('logoutBtn').addEventListener('click', logout);
        resume();
    });

    /** Already signed in as an admin on this browser: no second sign-in, straight to ?next=. */
    async function resume() {
        const s = await TickaboSession.resume(); // this page has no panel part: nothing to mount
        if (!s.token) {
            $('view-login').hidden = false;
            if (s.status === 401) banner(TickaboSession.refusal(401), 'warn');
            return;
        }
        S.token = s.token;
        let who;
        try { who = await role(); } catch (e) { who = { kind: 'error' }; }
        if (who.kind === 'admin') return showDone(who.name);
        if (who.kind === 'expired') await TickaboSession.expired(s.token);
        S.token = null;
        $('view-login').hidden = false;
        if (who.kind === 'expired') banner(TickaboSession.refusal(401), 'warn');
        else if (who.kind === 'other') banner('You are signed in with an account that is not an admin. Sign in as a Super Admin or an Admin.', 'warn');
        else banner('No connection.', 'warn');
    }
})();
