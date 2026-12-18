/* Tickabo organizer application (Phase 3.2, OD-037). Vanilla JS, no build step.
 * PATCH-13: the sign-in is the shared panel session (/panel-assets/session.js): one sign-in survives reloads, other
 * panels and tabs (token AES-GCM encrypted in IndexedDB, never Web Storage, never a URL). This page is a login
 * shell until session.js mounts its signed-in markup with the token.
 * The applicant signs in, sees their own latest application (or none), and submits ID proof when they have no
 * pending application. A rejected application may be re-submitted; an approved one cannot be (the account is
 * already an organizer). All data comes from the authenticated API; the page itself holds nothing.
 */
(function () {
    'use strict';
    const $ = (id) => document.getElementById(id);
    const meta = (n) => (document.querySelector('meta[name="' + n + '"]') || {}).content || '';
    const API = meta('tickabo-api');
    const S = { token: null };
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
        const isForm = opts.form instanceof FormData;
        if (opts.body) headers['Content-Type'] = 'application/json';
        const res = await fetch(API + path, {
            method: opts.method || 'GET', headers,
            body: isForm ? opts.form : (opts.body ? JSON.stringify(opts.body) : undefined),
            credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
        });
        let data = null;
        try { data = await res.json(); } catch (e) { /* empty */ }
        return { status: res.status, ok: res.ok, data: data || {} };
    }

    function handleError(r) {
        if (r.status === 401) { expiredOut(); return true; }
        if (r.status === 403) { banner('This account cannot apply to be an organizer.', 'bad'); return true; }
        if (r.status === 429) { banner('Too many requests. Wait a minute.', 'warn'); return true; }
        if (!r.ok) { banner('Something went wrong (' + r.status + ').', 'bad'); return true; }
        return false;
    }

    function localTime(iso) {
        const d = new Date(iso);
        return isNaN(d) ? iso : d.toLocaleString();
    }

    function showStatus(app) {
        const box = $('statusBox');
        const none = $('noApplication');
        const form = $('uploadForm');
        if (!app) {
            box.hidden = true;
            none.hidden = false;
            $('openOrganizerBtn').hidden = true;
            form.hidden = false;
            return;
        }
        none.hidden = true;
        box.hidden = false;
        $('statusType').textContent = TYPE_LABELS[app.document_type] || app.document_type;
        const pill = $('statusPill');
        pill.textContent = app.status;
        pill.className = 'status-' + app.status;
        $('statusSubmitted').textContent = localTime(app.submitted_at);
        const reasonRow = $('statusReasonRow');
        if (app.review_reason) {
            reasonRow.hidden = false;
            $('statusReason').textContent = app.review_reason;
        } else {
            reasonRow.hidden = true;
        }
        if (app.status === 'approved') {
            $('statusNote').textContent = 'Approved — your account is now an organizer. Open the organizer dashboard below — no need to sign in again.';
            $('openOrganizerBtn').hidden = false;
            form.hidden = true;
        } else if (app.status === 'pending') {
            $('openOrganizerBtn').hidden = true;
            // A signup-filed request has no ID proof yet: the form stays open so the applicant
            // can attach it; the admin queue shows the same request either way.
            if (app.document_type === 'not_submitted') {
                $('statusNote').textContent = 'Your organizer request is waiting for the Tickabo team. Attach your ID proof below so they can check it.';
                form.hidden = false;
            } else {
                // Brief F point 10b: say the re-submit rule in the UI instead of silently hiding
                // the form — a pending application with proof already sent cannot be sent again.
                $('statusNote').textContent = 'Submitted — your application is waiting for the Tickabo team to check it. They will contact you. You have already submitted your ID proof; it cannot be sent again while this application is waiting.';
                form.hidden = true;
            }
        } else {
            $('openOrganizerBtn').hidden = true;
            $('statusNote').textContent = 'This application was not approved. You may submit ID proof again below.';
            form.hidden = false;
        }
    }

    // Brief H H-F2: an approved applicant opens the organizer panel with the sign-in they
    // already have — no fresh Organizer-side sign-in. The existing (customer) token is swapped
    // for an organizer-portal token; the role is re-resolved fresh on the server, so the
    // approval that just landed takes effect. The organizer token is stored by the shared
    // session (one sign-in per portal), then the browser navigates to /organizer.
    async function openOrganizer() {
        const btn = $('openOrganizerBtn');
        btn.disabled = true;
        try {
            const r = await api('/auth/portal', { method: 'POST', body: { portal: 'organizer' } });
            if (r.status === 401) { expiredOut(); return; }
            if (r.status === 403) {
                banner('Your organizer access is not ready yet. The Tickabo team may still be reviewing your application.', 'warn');
                btn.disabled = false;
                return;
            }
            if (!r.ok || !r.data.token) {
                banner('Something went wrong (' + r.status + ').', 'bad');
                btn.disabled = false;
                return;
            }
            if (window.TickaboSession) {
                const s = await TickaboSession.adopt(r.data);
                if (s.status !== 200) {
                    banner(TickaboSession.refusal(s.status), 'warn');
                    btn.disabled = false;
                    return;
                }
            }
            location.href = '/organizer';
        } catch (e) {
            banner('No connection.', 'warn');
            btn.disabled = false;
        }
    }

    async function loadMine() {
        const r = await api('/organizer-applications/mine');
        if (handleError(r)) return;
        banner('');
        showStatus(r.data.data || null);
    }

    async function submit(ev) {
        ev.preventDefault();
        const file = $('docFile').files[0];
        if (!file) { banner('Choose the file that proves who you are.', 'warn'); return; }
        const form = new FormData();
        form.append('document_type', $('docType').value);
        form.append('document', file);
        const r = await api('/organizer-applications', { method: 'POST', form });
        if (r.status === 409) {
            banner('You already have a pending application.', 'warn');
            await loadMine();
            return;
        }
        if (r.status === 422) {
            const errs = r.data.errors || {};
            const first = Object.values(errs)[0];
            banner((first && first[0]) || (r.data.message || 'Check the form.'), 'warn');
            return;
        }
        if (handleError(r)) return;
        $('uploadForm').reset();
        banner('Application sent. The Tickabo team will check it and contact you.', 'ok');
        await loadMine();
    }

    // PATCH-13: the server answered 401, so this token is dead everywhere: drop it from the shared session too.
    function expiredOut() {
        if (window.TickaboSession) TickaboSession.expired(S.token);
        signedOut(window.TickaboSession ? TickaboSession.refusal(401) : 'Your sign-in expired. Please sign in again.');
    }

    function signedOut(msg) {
        S.token = null;
        $('view-login').hidden = false;
        $('view-application').hidden = true;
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
            const r = await api('/auth/login', { method: 'POST', body: { email, password, portal: (window.TickaboSession && TickaboSession.portal ? TickaboSession.portal() : 'customer'), token_name: 'organizer-application' } });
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
            const form = $('uploadForm');
            if (form) form.addEventListener('submit', submit);
            return true;
        } catch (e) { return false; }
    }

    async function enter(token) {
        S.token = token;
        try {
            const me = await api('/auth/me');
            $('who').textContent = me.ok ? (me.data.data.name || '') : '';
            $('view-login').hidden = true;
            $('view-application').hidden = false;
            $('logoutBtn').hidden = false;
            banner('');
            await loadMine();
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
        TickaboSession.onMount(() => {
            $('uploadForm').addEventListener('submit', submit);
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        $('loginForm').addEventListener('submit', login);
        $('logoutBtn').addEventListener('click', logout);
        $('openOrganizerBtn').addEventListener('click', openOrganizer);
        if (typeof TickaboSession !== 'undefined') TickaboSession.start(enter, signedOut);
        else signedOut('');
    });
})();
