/* Tickabo organizer-application review queue (Phase 3.2, OD-037). Vanilla JS, no build step.
 * PATCH-13: the sign-in is the shared panel session (/panel-assets/session.js): one sign-in survives reloads, other
 * panels and tabs (token AES-GCM encrypted in IndexedDB, never Web Storage, never a URL). This page is a login
 * shell until session.js mounts its signed-in markup with the token.
 * An admin with the organizer.applications.review grant lists applications, pending first, downloads the ID
 * proof (a token-authenticated fetch, saved as a file — no public URL ever reaches it), and approves or rejects.
 * Approving creates the organizer and grants the organizer role; rejecting needs a reason. A Super Admin
 * approves directly; an Admin who only holds the review grant is refused at approve time (the role grant
 * itself needs the roles grant) and sees the server's message.
 */
(function () {
    'use strict';
    const $ = (id) => document.getElementById(id);
    const meta = (n) => (document.querySelector('meta[name="' + n + '"]') || {}).content || '';
    const API = meta('tickabo-api');
    const S = { token: null, page: 1, lastPage: 1 };
    const TYPE_LABELS = { nid: 'National ID (NID)', trade_licence: 'Trade licence', other: 'Other document', not_submitted: 'ID proof not submitted yet' };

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
        return { status: res.status, ok: res.ok, data: data || {}, res };
    }

    // H-I3: a 422's `message` is Laravel's generic "The given data was invalid." — the clear
    // reason (e.g. "ID proof required before approval.") lives in `errors`, so show its first
    // entry; that also names the already-decided case instead of the generic text.
    function firstError(data) {
        const errors = data && data.errors;
        if (!errors) return null;
        for (const key of Object.keys(errors)) {
            const list = errors[key];
            if (Array.isArray(list) && list.length) return list[0];
        }
        return null;
    }

    function handleError(r) {
        if (r.status === 401) { expiredOut(); return true; }
        if (r.status === 403) { banner((r.data && r.data.message) || 'This account cannot review organizer applications.', 'bad'); return true; }
        if (r.status === 422) { banner(firstError(r.data) || (r.data && r.data.message) || 'Check the request.', 'warn'); return true; }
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
        const status = $('fStatus').value;
        if (status) p.set('status', status);
        p.set('page', String(S.page));
        p.set('per_page', '25');
        return p.toString();
    }

    async function loadQueue() {
        const r = await api('/admin/organizer-applications?' + params());
        if (handleError(r)) return;
        banner('');
        const body = $('queueBody');
        body.textContent = '';
        const rows = r.data.data || [];
        S.lastPage = (r.data.meta && r.data.meta.last_page) || 1;
        const total = (r.data.meta && r.data.meta.total) || 0;
        $('pageInfo').textContent = total ? ('Page ' + S.page + ' of ' + S.lastPage + ' · ' + total + ' applications, pending first') : 'No applications match these filters.';
        $('prevBtn').disabled = S.page <= 1;
        $('nextBtn').disabled = S.page >= S.lastPage;
        rows.forEach((app) => {
            const tr = body.insertRow();
            cell(tr, localTime(app.submitted_at));
            cell(tr, app.applicant ? (app.applicant.name + ' · ' + app.applicant.email) : '');
            // Brief H item H-G: the applicant's account UID, visible on every row. The API
            // already returns applicant.id; the queue just never displayed it.
            cell(tr, app.applicant ? (app.applicant.id || '') : (app.id || ''), 'uid');
            cell(tr, TYPE_LABELS[app.document_type] || app.document_type);
            const statusTd = cell(tr, app.status);
            statusTd.className = 'status-' + app.status;
            cell(tr, app.review_reason || '');
            const actions = document.createElement('td');
            // A signup-filed application has no ID file yet: there is nothing to download.
            if (app.document_type !== 'not_submitted') {
                const dl = document.createElement('button');
                dl.className = 'btn small';
                dl.type = 'button';
                dl.textContent = 'Download ID proof';
                dl.addEventListener('click', () => downloadDocument(app));
                actions.appendChild(dl);
            }
            if (app.status === 'pending') {
                const ap = document.createElement('button');
                ap.className = 'btn small approve';
                ap.type = 'button';
                ap.textContent = 'Approve';
                ap.addEventListener('click', () => openDecision(tr, app, true));
                const rj = document.createElement('button');
                rj.className = 'btn small reject';
                rj.type = 'button';
                rj.textContent = 'Reject';
                rj.addEventListener('click', () => openDecision(tr, app, false));
                actions.append(ap, ' ', rj);
            }
            tr.appendChild(actions);
        });
    }

    async function downloadDocument(app) {
        try {
            const res = await fetch(API + '/admin/organizer-applications/' + app.id + '/document', {
                headers: { Authorization: 'Bearer ' + S.token, Accept: '*/*' },
                credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
            });
            if (res.status === 401) { expiredOut(); return; }
            if (!res.ok) { banner('The ID file could not be downloaded (' + res.status + ').', 'bad'); return; }
            const blob = await res.blob();
            const disp = res.headers.get('Content-Disposition') || '';
            const m = /filename="?([^";]+)"?/.exec(disp);
            const a = document.createElement('a');
            a.href = URL.createObjectURL(blob);
            a.download = m ? m[1] : 'id-proof';
            document.body.appendChild(a);
            a.click();
            a.remove();
            setTimeout(() => URL.revokeObjectURL(a.href), 5000);
        } catch (e) { banner('No connection.', 'warn'); }
    }

    function openDecision(tr, app, approve) {
        closeDecision();
        const row = document.createElement('tr');
        row.id = 'decisionRow';
        const td = document.createElement('td');
        td.colSpan = 7;
        td.className = 'decision';
        const label = document.createElement('div');
        label.className = 'muted small';
        label.textContent = approve
            ? 'Approve — creates an organizer account for ' + (app.applicant ? app.applicant.name : 'this applicant') + ' and grants the organizer role. Reason is optional.'
            : 'Reject — no organizer account is created. A reason is required.';
        const input = document.createElement('input');
        input.className = 'input';
        input.type = 'text';
        input.maxLength = 500;
        input.placeholder = approve ? 'Reason (optional)' : 'Why is this application rejected?';
        input.setAttribute('aria-label', 'Decision reason');
        const confirm = document.createElement('button');
        confirm.className = 'btn primary small';
        confirm.type = 'button';
        confirm.textContent = 'Confirm ' + (approve ? 'approve' : 'reject');
        const cancel = document.createElement('button');
        cancel.className = 'btn small';
        cancel.type = 'button';
        cancel.textContent = 'Cancel';
        cancel.addEventListener('click', closeDecision);
        confirm.addEventListener('click', () => decide(app, approve, input.value.trim()));
        td.append(label, input, ' ', confirm, ' ', cancel);
        row.appendChild(td);
        tr.after(row);
        input.focus();
    }

    function closeDecision() {
        const old = document.getElementById('decisionRow');
        if (old) old.remove();
    }

    async function decide(app, approve, reason) {
        if (!approve && reason.length < 3) { banner('A reason is required to reject an application.', 'warn'); return; }
        const body = {};
        if (reason) body.reason = reason;
        const r = await api('/admin/organizer-applications/' + app.id + '/' + (approve ? 'approve' : 'reject'), { method: 'POST', body });
        if (handleError(r)) return;
        if (r.status === 422) {
            banner((r.data && r.data.message) || 'This application has already been decided.', 'warn');
            return;
        }
        closeDecision();
        banner(approve ? 'Application approved. The organizer account is created.' : 'Application rejected.', 'ok');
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
            const r = await api('/auth/login', { method: 'POST', body: { email, password, portal: (window.TickaboSession && TickaboSession.portal ? TickaboSession.portal() : 'admin'), token_name: 'organizer-application-queue' } });
            if (r.status !== 200) return banner(r.status === 429 ? 'Too many attempts. Wait a minute.' : (r.status === 403 && r.data && r.data.message ? r.data.message : 'Sign-in failed.'), 'bad');
            if (!window.TickaboSession) {
                // Brief F point 10f: the sign-in button must never go dead because the shared session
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
        } catch (e) { banner('No connection.', 'warn'); }
    }

    async function logout() {
        S.token = null;
        if (window.TickaboSession) await TickaboSession.signOut(); // revokes the token on the server, forgets it, signs out the other tabs
        signedOut();
    }

    // The panel's elements arrive with the mount (they are not in the login shell): wire them each time.
    // Brief F point 10f: guard the session object — if session.js did not load, this script must
    // still wire the sign-in form below instead of dying on a ReferenceError (dead Sign-in button).
    if (window.TickaboSession) {
        TickaboSession.onMount(wireQueue);
    }

    document.addEventListener('DOMContentLoaded', () => {
        $('loginForm').addEventListener('submit', login);
        $('logoutBtn').addEventListener('click', logout);
        if (typeof TickaboSession !== 'undefined') TickaboSession.start(enter, signedOut);
        else signedOut('');
    });
})();
