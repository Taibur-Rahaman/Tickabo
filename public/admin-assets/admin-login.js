/* Tickabo shared admin sign-in shell (Phase 3.5, OD-041). Vanilla JS, no build step.
 * The bearer token lives in memory only (never Web Storage, never a URL): leaving this page asks to sign in again.
 * This file calls three endpoints and nothing else: POST /auth/login, GET /auth/me (plus POST /auth/logout).
 * On a successful admin sign-in it goes to the ?next= destination the server validated (an /admin/* path only,
 * default /admin/payment-gateways). A customer, organizer or staff account is signed straight back out: this
 * shell never grants anything — the admin APIs enforce Super Admin / Admin-with-grant on every call.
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

    async function forbidden() {
        // Drop the token at once: a non-admin account keeps no session on this page.
        try { if (S.token) await api('/auth/logout', { method: 'POST' }); } catch (e) { /* offline */ }
        S.token = null;
        $('who').textContent = '';
        $('view-login').hidden = false;
        $('view-done').hidden = true;
        $('logoutBtn').hidden = true;
        banner('This sign-in is for admins only. Sign in as a Super Admin or an Admin.', 'bad');
    }

    async function login(ev) {
        ev.preventDefault();
        const email = $('loginEmail').value.trim();
        const password = $('loginPassword').value;
        $('loginPassword').value = '';
        try {
            S.token = null;
            const r = await api('/auth/login', { method: 'POST', body: { email, password, token_name: 'admin-login' } });
            if (r.status !== 200) return banner(r.status === 429 ? 'Too many attempts. Wait a minute.' : 'Sign-in failed.', 'bad');
            S.token = r.data.token;
            const me = await api('/auth/me');
            if (!me.ok) return forbidden();
            const profile = me.data.data || {};
            const roles = Array.isArray(profile.roles) ? profile.roles : [];
            const isAdmin = roles.some((x) => x && (x.role === 'admin' || x.role === 'super_admin'));
            if (!isAdmin) return await forbidden();
            showDone(profile.name || '');
        } catch (e) { banner('No connection.', 'warn'); }
    }

    async function logout() {
        try { if (S.token) await api('/auth/logout', { method: 'POST' }); } catch (e) { /* offline */ }
        S.token = null;
        $('who').textContent = '';
        $('view-login').hidden = false;
        $('view-done').hidden = true;
        $('logoutBtn').hidden = true;
        banner('');
    }

    document.addEventListener('DOMContentLoaded', () => {
        $('loginForm').addEventListener('submit', login);
        $('logoutBtn').addEventListener('click', logout);
    });
})();
