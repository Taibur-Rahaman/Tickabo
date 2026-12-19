/* Tickabo organizer event-approval page (Phase 3.1, OD-037). Vanilla JS, no build step.
 * PATCH-13: the sign-in is the shared panel session (/panel-assets/session.js): one sign-in survives reloads, other
 * panels and tabs (token AES-GCM encrypted in IndexedDB, never Web Storage, never a URL). This page is a login
 * shell until session.js mounts its signed-in markup with the token.
 * All data comes from the authenticated API; the page itself holds nothing.
 */
(function () {
    'use strict';
    const $ = (id) => document.getElementById(id);
    const meta = (n) => (document.querySelector('meta[name="' + n + '"]') || {}).content || '';
    const API = meta('tickabo-api');
    const EVENT = meta('tickabo-event');
    const S = { token: null, pollTimer: null };

    function stopSyncPoll() {
        if (S.pollTimer !== null) { clearInterval(S.pollTimer); S.pollTimer = null; }
    }

    // Admin–organizer sync (Phase 4, p4-4; MISMATCH-030): while signed in, the approval status
    // re-fetches every 30 s and whenever this tab becomes visible again, so an admin's decision
    // appears without a reload.
    function startSyncPoll() {
        stopSyncPoll();
        S.pollTimer = setInterval(() => { if (S.token && !document.hidden) loadStatus(); }, 30000);
    }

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

    function handleError(r) {
        if (r.status === 401) { expiredOut(); return true; }
        if (r.status === 403) { banner('This account cannot see this event.', 'bad'); return true; }
        if (r.status === 422) { banner((r.data && r.data.message) || 'Check the request.', 'warn'); return true; }
        if (r.status === 429) { banner('Too many requests. Wait a minute.', 'warn'); return true; }
        if (!r.ok) { banner('Something went wrong (' + r.status + ').', 'bad'); return true; }
        return false;
    }

    function row(label, value) {
        const d = document.createElement('div');
        d.className = 'row';
        const b = document.createElement('b');
        b.textContent = label;
        const s = document.createElement('span');
        s.textContent = value === null || value === undefined || value === '' ? '—' : String(value);
        d.append(b, s);
        return d;
    }

    function localTime(iso) {
        const d = new Date(iso);
        return isNaN(d) ? iso : d.toLocaleString();
    }

    async function loadStatus() {
        const r = await api('/organizer/events/' + EVENT + '/approval-request');
        if (handleError(r)) return;
        banner('');
        const card = $('statusCard');
        card.textContent = '';
        const req = r.data.data;
        if (!req) {
            card.appendChild(row('Status', 'No request yet'));
            $('requestForm').hidden = false;
            return;
        }
        $('requestForm').hidden = req.status === 'pending';
        card.appendChild(row('Status', req.status));
        card.appendChild(row('Fee (BDT)', req.fee_amount_bdt));
        card.appendChild(row('Fee paid', req.fee_paid_at ? localTime(req.fee_paid_at) : 'Not yet'));
        card.appendChild(row('Payment note', req.fee_payment_note));
        card.appendChild(row('Review note', req.review_reason));
        card.appendChild(row('Requested', req.created_at ? localTime(req.created_at) : ''));
        if (req.status === 'approved') banner('Approved — you can now publish this event.', 'ok');
        if (req.status === 'rejected') banner('Rejected — you may request approval again.', 'warn');
    }

    async function requestApproval(ev) {
        ev.preventDefault();
        const r = await api('/organizer/events/' + EVENT + '/approval-request', { method: 'POST', body: {} });
        if (handleError(r)) return;
        if (r.status === 409) { banner('This event already has an open approval request.', 'warn'); return; }
        banner('Approval requested. The platform owner will contact you about the fee.', 'ok');
        await loadStatus();
    }

    // PATCH-13: the server answered 401, so this token is dead everywhere: drop it from the shared session too.
    function expiredOut() {
        TickaboSession.expired(S.token);
        signedOut(TickaboSession.refusal(401));
    }

    // Brief L (AD-02): no valid token (first visit, logout, expired) goes to the unified
    // /login instead of the embedded form; a wrong-role refusal message keeps the
    // shell so the account sees why. next= returns here after sign-in.
    function redirectToLogin() {
        location.replace('/login?next=' + encodeURIComponent(location.pathname));
    }

    function signedOut(msg) {
        if (!msg || (typeof TickaboSession !== 'undefined' && msg === TickaboSession.refusal(401))) return redirectToLogin();
        stopSyncPoll();
        S.token = null;
        $('view-login').hidden = false;
        $('view-status').hidden = true;
        $('logoutBtn').hidden = true;
        $('who').textContent = '';
        banner(msg || '', msg ? 'warn' : '');
    }

    async function login(ev) {
        ev.preventDefault();
        const email = $('loginEmail').value.trim();
        const password = $('loginPassword').value;
        $('loginPassword').value = '';
        try {
            S.token = null;
            const r = await api('/auth/login', { method: 'POST', body: { email, password, portal: (window.TickaboSession && TickaboSession.portal ? TickaboSession.portal() : 'customer'), token_name: 'event-approval' } });
            if (r.status !== 200) return banner(r.status === 429 ? 'Too many attempts. Wait a minute.' : (r.status === 403 && r.data && r.data.message ? r.data.message : 'Sign-in failed.'), 'bad');
            if (typeof TickaboSession === 'undefined') return banner('Sign-in could not load. Refresh the page and try again.', 'bad');
            const s = await TickaboSession.adopt(r.data);
            if (s.status !== 200) return signedOut(TickaboSession.refusal(s.status));
            await enter(s.token);
        } catch (e) { banner('No connection.', 'warn'); }
    }

    async function enter(token) {
        S.token = token;
        try {
            const me = await api('/auth/me');
            $('who').textContent = me.ok ? (me.data.data.name || '') : '';
            $('view-login').hidden = true;
            $('view-status').hidden = false;
            $('logoutBtn').hidden = false;
            banner('');
            await loadStatus();
            startSyncPoll();
        } catch (e) { banner('No connection.', 'warn'); }
    }

    async function logout() {
        S.token = null;
        await TickaboSession.signOut(); // revokes the token on the server, forgets it, signs out the other tabs
        signedOut();
    }

    // The panel's elements arrive with the mount (they are not in the login shell): wire them each time.
    // Brief K: bind by id, skipping a missing element instead of throwing — one absent
    // node used to abort this whole callback and leave every later button dead.
    function on(id, evName, fn) { const n = $(id); if (n) n.addEventListener(evName, fn); }

    if (typeof TickaboSession !== 'undefined') TickaboSession.onMount(() => {
        on('requestForm', 'submit', requestApproval);
    });

    document.addEventListener('DOMContentLoaded', () => {
        $('loginForm').addEventListener('submit', login);
        $('logoutBtn').addEventListener('click', logout);
        if (typeof TickaboSession !== 'undefined') TickaboSession.start(enter, signedOut);
        document.addEventListener('visibilitychange', () => { if (!document.hidden && S.token) loadStatus(); });
    });
})();
