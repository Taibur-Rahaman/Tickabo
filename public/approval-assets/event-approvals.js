/* Tickabo event-approval queue (Phase 3.1, OD-037). Vanilla JS, no build step.
 * PATCH-13: the sign-in is the shared panel session (/panel-assets/session.js): one sign-in survives reloads, other
 * panels and tabs (token AES-GCM encrypted in IndexedDB, never Web Storage, never a URL). This page is a login
 * shell until session.js mounts its signed-in markup with the token.
 * All data comes from the authenticated API; the page itself holds nothing.
 * Super Admin (or an Admin with an events.approval grant) lists and decides requests.
 */
(function () {
    'use strict';
    const $ = (id) => document.getElementById(id);
    const meta = (n) => (document.querySelector('meta[name="' + n + '"]') || {}).content || '';
    const API = meta('tickabo-api');
    const S = { token: null, page: 1, lastPage: 1, pollTimer: null };

    function stopSyncPoll() {
        if (S.pollTimer !== null) { clearInterval(S.pollTimer); S.pollTimer = null; }
    }

    // Admin–organizer sync (Phase 4, p4-4; MISMATCH-030): while signed in, the queue re-fetches
    // every 30 s and whenever this tab becomes visible again, so an organizer's new request
    // appears without a reload. A tick never runs while a decision row is open.
    function startSyncPoll() {
        stopSyncPoll();
        S.pollTimer = setInterval(() => {
            if (S.token && !document.hidden && !document.getElementById('decisionRow') && !document.getElementById('detailsRow')) loadQueue();
        }, 30000);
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
        if (r.status === 403) { banner('This account cannot see event-approval requests.', 'bad'); return true; }
        if (r.status === 422) { banner((r.data && r.data.message) || 'Check the request.', 'warn'); return true; }
        if (r.status === 429) { banner('Too many requests. Wait a minute.', 'warn'); return true; }
        if (!r.ok) { banner('Something went wrong (' + r.status + ').', 'bad'); return true; }
        return false;
    }

    function cell(tr, text, cls) {
        const td = document.createElement('td');
        td.textContent = text === null || text === undefined ? '' : String(text);
        if (cls) td.className = cls;
        tr.appendChild(td);
        return td;
    }

    function localTime(iso) {
        const d = new Date(iso);
        return isNaN(d) ? iso : d.toLocaleString();
    }

    function params() {
        const p = new URLSearchParams();
        if ($('fStatus').value) p.set('status', $('fStatus').value);
        p.set('page', String(S.page));
        p.set('per_page', '25');
        return p.toString();
    }

    async function loadQueue() {
        const r = await api('/admin/event-approval-requests?' + params());
        if (handleError(r)) return;
        banner('');
        const body = $('queueBody');
        body.textContent = '';
        const rows = r.data.data || [];
        S.lastPage = (r.data.meta && r.data.meta.last_page) || 1;
        const total = (r.data.meta && r.data.meta.total) || 0;
        $('pageInfo').textContent = total ? ('Page ' + S.page + ' of ' + S.lastPage + ' · ' + total + ' requests, newest first') : 'No event-approval requests match these filters.';
        $('prevBtn').disabled = S.page <= 1;
        $('nextBtn').disabled = S.page >= S.lastPage;
        rows.forEach((req) => {
            const tr = body.insertRow();
            cell(tr, localTime(req.created_at));
            // Brief H item H-G: the event's UID (its public code, EV-XXXXXX), visible on
            // every row. The API already returns event.public_code; the queue just never
            // displayed it. Fall back to the request id when the event is gone.
            cell(tr, req.event && req.event.public_code ? req.event.public_code : (req.id || ''), 'uid');
            cell(tr, req.event ? (req.event.title || '') : '');
            cell(tr, req.organizer ? req.organizer.name : '');
            cell(tr, req.fee_amount_bdt, 'num');
            cell(tr, req.fee_paid_at ? localTime(req.fee_paid_at) : '—');
            cell(tr, req.fee_payment_note || '');
            const statusTd = cell(tr, req.status);
            statusTd.className = 'status-' + req.status;
            cell(tr, req.review_reason || '');
            const actions = document.createElement('td');
            // Brief H item H-G: Event Details sits beside Approve/Reject (and on decided
            // rows too, where there is nothing left to decide). It opens the event's
            // details inline, from the row data already fetched — no new endpoint, and no
            // link to the public event page, which 404s for a request that is still pending.
            const det = document.createElement('button');
            det.className = 'btn small';
            det.type = 'button';
            det.textContent = 'Details';
            det.addEventListener('click', () => toggleDetails(tr, req));
            actions.appendChild(det);
            if (req.status === 'pending') {
                const pay = document.createElement('button');
                pay.className = 'btn small';
                pay.type = 'button';
                pay.textContent = 'Record payment';
                pay.addEventListener('click', () => openDecision(tr, req, 'pay'));
                const ap = document.createElement('button');
                ap.className = 'btn small approve';
                ap.type = 'button';
                ap.textContent = 'Approve';
                ap.addEventListener('click', () => openDecision(tr, req, 'approve'));
                const rj = document.createElement('button');
                rj.className = 'btn small reject';
                rj.type = 'button';
                rj.textContent = 'Reject';
                rj.addEventListener('click', () => openDecision(tr, req, 'reject'));
                actions.append(' ', pay, ' ', ap, ' ', rj);
            }
            tr.appendChild(actions);
        });
    }

    function detailRow(card, label, value) {
        const row = document.createElement('div');
        row.className = 'row';
        const b = document.createElement('b');
        b.textContent = label;
        const span = document.createElement('span');
        span.textContent = value === null || value === undefined || value === '' ? '—' : String(value);
        row.append(b, span);
        card.appendChild(row);
    }

    // Brief H item H-G: Event Details, beside Approve/Reject. One click opens the event's
    // details as an inline row (same expansion pattern as the decision row); a second click
    // closes it again. Everything shown comes from the row data already fetched.
    function toggleDetails(tr, req) {
        const next = tr.nextElementSibling;
        if (next && next.id === 'detailsRow') { next.remove(); return; }
        closeDetails();
        closeDecision();
        const row = document.createElement('tr');
        row.id = 'detailsRow';
        const td = document.createElement('td');
        td.colSpan = 10;
        const card = document.createElement('div');
        card.className = 'card';
        detailRow(card, 'Event', req.event ? req.event.title : '');
        detailRow(card, 'Public code', req.event ? req.event.public_code : '');
        detailRow(card, 'Event UID', req.event ? req.event.id : '');
        detailRow(card, 'Request UID', req.id);
        detailRow(card, 'Organizer', req.organizer ? req.organizer.name : '');
        detailRow(card, 'Organizer UID', req.organizer ? req.organizer.id : '');
        detailRow(card, 'Fee (BDT)', req.fee_amount_bdt);
        detailRow(card, 'Fee paid', req.fee_paid_at ? localTime(req.fee_paid_at) : '');
        detailRow(card, 'Payment note', req.fee_payment_note);
        detailRow(card, 'Status', req.status);
        detailRow(card, 'Review reason', req.review_reason);
        detailRow(card, 'Requested', localTime(req.created_at));
        td.appendChild(card);
        row.appendChild(td);
        tr.after(row);
    }

    function closeDetails() {
        const old = document.getElementById('detailsRow');
        if (old) old.remove();
    }

    function openDecision(tr, req, kind) {
        closeDecision();
        closeDetails();
        const row = document.createElement('tr');
        row.id = 'decisionRow';
        const td = document.createElement('td');
        td.colSpan = 10;
        td.className = 'decision';
        const label = document.createElement('div');
        label.className = 'muted small';
        label.textContent = kind === 'pay'
            ? 'Record the manual fee payment for this event (bKash TrxID or "cash/manual"). The request stays pending until approved.'
            : kind === 'approve'
                ? 'Approve — the organizer can then publish the event. A fee above zero needs the payment recorded first. Reason is optional.'
                : 'Reject — the organizer may request again. A reason is required.';
        const input = document.createElement('input');
        input.className = 'input';
        input.type = 'text';
        input.maxLength = 500;
        input.placeholder = kind === 'pay' ? 'bKash TrxID or cash/manual' : kind === 'approve' ? 'Reason (optional)' : 'Why is this request rejected?';
        input.setAttribute('aria-label', 'Decision note');
        const confirm = document.createElement('button');
        confirm.className = 'btn primary small';
        confirm.type = 'button';
        confirm.textContent = 'Confirm ' + (kind === 'pay' ? 'record payment' : kind);
        const cancel = document.createElement('button');
        cancel.className = 'btn small';
        cancel.type = 'button';
        cancel.textContent = 'Cancel';
        cancel.addEventListener('click', closeDecision);
        confirm.addEventListener('click', () => decide(req, kind, input.value.trim()));
        td.append(label, input, ' ', confirm, ' ', cancel);
        row.appendChild(td);
        tr.after(row);
        input.focus();
    }

    function closeDecision() {
        const old = document.getElementById('decisionRow');
        if (old) old.remove();
    }

    async function decide(req, kind, note) {
        if (kind !== 'approve' && note.length < 3) { banner(kind === 'pay' ? 'A payment note is required.' : 'A reason is required to reject a request.', 'warn'); return; }
        const path = '/admin/event-approval-requests/' + req.id + '/' + (kind === 'pay' ? 'record-payment' : kind);
        const body = {};
        if (kind === 'pay') body.fee_payment_note = note;
        else if (note) body.reason = note;
        const r = await api(path, { method: 'POST', body });
        if (handleError(r)) return;
        if (r.status === 422) {
            const msg = (r.data && r.data.message) || 'This request can no longer be decided.';
            banner(msg, 'warn');
            return;
        }
        closeDecision();
        banner(kind === 'pay' ? 'Payment recorded.' : kind === 'approve' ? 'Request approved.' : 'Request rejected.', 'ok');
        await loadQueue();
    }

    // PATCH-13: the server answered 401, so this token is dead everywhere: drop it from the shared session too.
    function expiredOut() {
        if (window.TickaboSession) TickaboSession.expired(S.token);
        signedOut(window.TickaboSession ? TickaboSession.refusal(401) : 'Your sign-in expired. Please sign in again.');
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
        document.body.classList.remove('console-on'); // Brief O: back to the plain shell
        $('view-login').hidden = false;
        $('view-queue').hidden = true;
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
            const r = await api('/auth/login', { method: 'POST', body: { email, password, portal: (window.TickaboSession && TickaboSession.portal ? TickaboSession.portal() : 'admin'), token_name: 'event-approvals' } });
            if (r.status !== 200) return banner(r.status === 429 ? 'Too many attempts. Wait a minute.' : (r.status === 403 && r.data && r.data.message ? r.data.message : 'Sign-in failed.'), 'bad');
            if (!window.TickaboSession) {
                // Brief G item 33 (§N13): the sign-in button must never go dead because the shared session
                // script did not load — fall back to a direct mount with the fresh token.
                const m = await mountFallback(r.data.token);
                if (m) return enter(r.data.token);
                return banner('The sign-in session could not load. Reload the page and try again.', 'bad');
            }
            const s = await TickaboSession.adopt(r.data);
            if (s.status !== 200) return signedOut(TickaboSession.refusal(s.status));
            await enter(s.token);
        } catch (e) { banner('No connection.', 'warn'); }
    }

    // Minimal mount without session.js: fetch this page with the token and move the signed-in
    // sections into the shell, exactly as the session script's mount does.
    async function mountFallback(token) {
        try {
            const res = await fetch(location.pathname + location.search, {
                headers: { Accept: 'text/html', Authorization: 'Bearer ' + token },
                credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
            });
            if (!res.ok) return false;
            const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
            if (((doc.querySelector('meta[name="tickabo-session"]') || {}).content || '') !== 'signed-in') return false;
            document.querySelectorAll('[data-panel-part]').forEach((el) => {
                const src = el.id ? doc.getElementById(el.id) : null;
                if (src) el.replaceChildren(...Array.from(src.childNodes, (n) => document.importNode(n, true)));
            });
            wireQueue();
            return true;
        } catch (e) { return false; }
    }

    function wireQueue() {
        $('filters').addEventListener('submit', (ev) => { ev.preventDefault(); closeDecision(); S.page = 1; loadQueue(); });
        $('prevBtn').addEventListener('click', () => { if (S.page > 1) { S.page--; loadQueue(); } });
        $('nextBtn').addEventListener('click', () => { if (S.page < S.lastPage) { S.page++; loadQueue(); } });
    }

    async function enter(token) {
        S.token = token;
        try {
            const me = await api('/auth/me');
            $('who').textContent = me.ok ? (me.data.data.name || '') : '';
            // Brief O: the console takes the full width like /admin — .console-on hides the
            // public header (.bar) + role-nav strip and un-narrows .shell-main (console.css).
            // Only when the console sidebar/topbar rendered (admin area), as payment-gateways.
            if ($('topSearch')) document.body.classList.add('console-on');
            $('view-login').hidden = true;
            $('view-queue').hidden = false;
            $('logoutBtn').hidden = false;
            banner('');
            S.page = 1;
            await loadQueue();
            startSyncPoll();
        } catch (e) { banner('No connection.', 'warn'); }
    }

    async function logout() {
        S.token = null;
        if (window.TickaboSession) await TickaboSession.signOut(); // revokes the token on the server, forgets it, signs out the other tabs
        signedOut();
    }

    // The panel's elements arrive with the mount (they are not in the login shell): wire them each time.
    // Brief G item 33 (§N13): guard the session object — if session.js did not load, this script must
    // still wire the sign-in form below instead of dying on a ReferenceError (dead Sign-in button,
    // and the stored admin sign-in never mounts — the live §N13 defect).
    if (window.TickaboSession) {
        TickaboSession.onMount(wireQueue);
    }

    document.addEventListener('DOMContentLoaded', () => {
        $('loginForm').addEventListener('submit', login);
        $('logoutBtn').addEventListener('click', logout);
        if (typeof TickaboSession !== 'undefined') TickaboSession.start(enter, signedOut);
        else signedOut('');
        document.addEventListener('visibilitychange', () => { if (!document.hidden && S.token) loadQueue(); });
    });
})();
