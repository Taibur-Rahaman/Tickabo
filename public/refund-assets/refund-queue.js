/* Tickabo refund-request queue (panels audit §5 finding 2, §10 #2). Vanilla JS, no build step.
 * PATCH-13: the sign-in is the shared panel session (/panel-assets/session.js): one sign-in survives reloads, other
 * panels and tabs (token encrypted in IndexedDB, never Web Storage, never a URL). The page is a login shell until
 * session.js mounts the signed-in queue markup.
 * All data comes from the authenticated API; the page itself holds nothing.
 * Super Admin (or an Admin with a platform-wide orders.refund grant) uses the admin list; everyone else
 * uses the organizer list, which only shows their own events' requests.
 */
(function () {
    'use strict';
    const $ = (id) => document.getElementById(id);
    const meta = (n) => (document.querySelector('meta[name="' + n + '"]') || {}).content || '';
    const API = meta('tickabo-api');
    const S = { token: null, page: 1, lastPage: 1, listPath: null, events: {}, pollTimer: null };

    function stopSyncPoll() {
        if (S.pollTimer !== null) { clearInterval(S.pollTimer); S.pollTimer = null; }
    }

    // Admin–organizer sync (Phase 4, p4-4; MISMATCH-030): while signed in, the queue re-fetches
    // every 30 s and whenever this tab becomes visible again, so a decision made in the other
    // role's view appears without a reload. A tick never runs while a decision row is open.
    function startSyncPoll() {
        stopSyncPoll();
        S.pollTimer = setInterval(() => {
            if (S.token && !document.hidden && !document.getElementById('decisionRow')) loadQueue();
        }, 30000);
    }

    function banner(text, kind) {
        const b = $('banner');
        b.textContent = text || '';
        b.className = 'banner ' + (kind || '');
        b.hidden = !text;
    }

    // Audit #3: in-flight GET deduplication. Concurrent callers of the same GET share one fetch;
    // the key is cleared when the request settles, so a later call always fetches fresh. POSTs are
    // never deduped — each decision carries its own payload.
    const inflight = new Map();
    let inflightCreds = null; // token the map's entries were fetched with
    async function api(path, opts) {
        opts = opts || {};
        const method = opts.method || 'GET';
        if (method !== 'GET') return doApi(path, opts);
        const creds = S.token || '';
        if (creds !== inflightCreds) { inflight.clear(); inflightCreds = creds; }
        const key = method + ' ' + API + path;
        const existing = inflight.get(key);
        if (existing) return existing;
        const p = doApi(path, opts).finally(() => { if (inflight.get(key) === p) inflight.delete(key); });
        inflight.set(key, p);
        return p;
    }

    async function doApi(path, opts) {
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
        if (r.status === 403) { banner('This account cannot see refund requests.', 'bad'); return true; }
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

    function money(minor) {
        return 'BDT ' + (minor / 100).toFixed(2);
    }

    function params() {
        const p = new URLSearchParams();
        const set = (k, v) => { if (v) p.set(k, v); };
        set('status', $('fStatus').value);
        set('event_id', $('fEvent').value);
        p.set('page', String(S.page));
        p.set('per_page', '25');
        return p.toString();
    }

    function rememberEvents(rows) {
        const sel = $('fEvent');
        const keep = sel.value;
        rows.forEach((r) => {
            if (r.event && !S.events[r.event.id]) {
                S.events[r.event.id] = r.event;
                const o = document.createElement('option');
                o.value = r.event.id;
                o.textContent = r.event.code + ' · ' + r.event.title;
                sel.appendChild(o);
            }
        });
        sel.value = keep;
    }

    async function loadQueue() {
        const r = await api(S.listPath + '?' + params());
        if (handleError(r)) return;
        banner('');
        const body = $('queueBody');
        body.textContent = '';
        const rows = r.data.data || [];
        S.lastPage = (r.data.meta && r.data.meta.last_page) || 1;
        const total = (r.data.meta && r.data.meta.total) || 0;
        $('pageInfo').textContent = total ? ('Page ' + S.page + ' of ' + S.lastPage + ' · ' + total + ' requests, newest first') : 'No refund requests match these filters.';
        $('prevBtn').disabled = S.page <= 1;
        $('nextBtn').disabled = S.page >= S.lastPage;
        rememberEvents(rows);
        rows.forEach((req) => {
            const tr = body.insertRow();
            cell(tr, localTime(req.requested_at));
            cell(tr, req.order_code + (req.order_status !== 'paid' ? ' (' + req.order_status + ')' : ''));
            cell(tr, req.event ? (req.event.code + ' · ' + req.event.title) : '');
            cell(tr, req.requester_name);
            cell(tr, req.mobile);
            cell(tr, money(req.ticket_price_minor), 'num');
            cell(tr, req.bkash_trxid);
            cell(tr, req.reason);
            const statusTd = cell(tr, req.status);
            statusTd.className = 'status-' + req.status;
            const actions = document.createElement('td');
            if (req.status === 'pending') {
                const ap = document.createElement('button');
                ap.className = 'btn small approve';
                ap.type = 'button';
                ap.textContent = 'Approve';
                ap.addEventListener('click', () => openDecision(tr, req, true));
                const rj = document.createElement('button');
                rj.className = 'btn small reject';
                rj.type = 'button';
                rj.textContent = 'Reject';
                rj.addEventListener('click', () => openDecision(tr, req, false));
                actions.append(ap, ' ', rj);
            }
            tr.appendChild(actions);
        });
    }

    function openDecision(tr, req, approve) {
        closeDecision();
        const row = document.createElement('tr');
        row.id = 'decisionRow';
        const td = document.createElement('td');
        td.colSpan = 10;
        td.className = 'decision';
        const label = document.createElement('div');
        label.className = 'muted small';
        label.textContent = (approve ? 'Approve — refunds order ' + req.order_code + '. Reason is optional; without one the customer’s reason is used.'
            : 'Reject — order ' + req.order_code + ' stays paid. A reason is required.');
        const input = document.createElement('input');
        input.className = 'input';
        input.type = 'text';
        input.maxLength = 500;
        input.placeholder = approve ? 'Reason (optional)' : 'Why is this request rejected?';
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
        confirm.addEventListener('click', () => decide(tr, req, approve, input.value.trim()));
        td.append(label, input, ' ', confirm, ' ', cancel);
        row.appendChild(td);
        tr.after(row);
        input.focus();
    }

    function closeDecision() {
        const old = document.getElementById('decisionRow');
        if (old) old.remove();
    }

    async function decide(tr, req, approve, reason) {
        if (!approve && reason.length < 3) { banner('A reason is required to reject a request.', 'warn'); return; }
        const body = {};
        if (reason) body.reason = reason;
        // Audit §13 optimistic UI: flip the row to the expected decision at once; the
        // decision is provisional until the server confirms it — every failure path
        // below rolls it back, and the success path re-reads the queue from the server.
        const statusTd = tr.querySelector('td[class^="status-"]');
        const prevStatus = statusTd ? statusTd.textContent : '';
        const prevClass = statusTd ? statusTd.className : '';
        const decisionRow = document.getElementById('decisionRow');
        const rowBtns = Array.from(tr.querySelectorAll('button')).concat(decisionRow ? Array.from(decisionRow.querySelectorAll('button')) : []);
        if (statusTd) { statusTd.textContent = approve ? 'approved' : 'rejected'; statusTd.className = 'status-' + (approve ? 'approved' : 'rejected'); }
        rowBtns.forEach((b) => { b.disabled = true; });
        const rollback = () => {
            if (statusTd) { statusTd.textContent = prevStatus; statusTd.className = prevClass; }
            rowBtns.forEach((b) => { b.disabled = false; });
        };
        let r;
        try {
            r = await api(S.listPath + '/' + req.id + '/' + (approve ? 'approve' : 'reject'), { method: 'POST', body });
        } catch (e) { rollback(); banner('No connection.', 'warn'); return; }
        if (handleError(r)) { rollback(); return; }
        if (r.status === 422) {
            rollback();
            const msg = (r.data && r.data.message) || (r.data && r.data.errors && r.data.errors.refund_request && r.data.errors.refund_request[0]) || 'This request can no longer be decided.';
            banner(msg, 'warn');
            return;
        }
        closeDecision();
        banner((approve ? 'Refund approved for order ' + req.order_code + '.' : 'Request rejected for order ' + req.order_code + '.'), 'ok');
        await loadQueue();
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
        S.token = null;
        document.body.classList.remove('console-on');
        stopSyncPoll();
        S.listPath = null;
        $('view-login').hidden = false;
        $('view-queue').hidden = true;
        // Brief G item 16 (§J): the public header (with #logoutBtn / #who) is not rendered on the
        // /admin console pages — the console sidebar carries sign-out instead. Guard, so this
        // does not throw on a missing element there.
        const logoutBtn = $('logoutBtn'); if (logoutBtn) logoutBtn.hidden = true;
        if (window.TickaboPanelNav) window.TickaboPanelNav.hide(); // Phase 3.6: the nav goes with the sign-in
        const who = $('who'); if (who) who.textContent = '';
        banner(msg || '', msg ? 'warn' : '');
    }

    async function login(ev) {
        ev.preventDefault();
        const email = $('loginEmail').value.trim();
        const password = $('loginPassword').value;
        $('loginPassword').value = '';
        try {
            S.token = null;
            // Brief E §5: this one page serves admins and organizers. Sign in as admin; an organizer account is
            // refused there (403), so it signs in on the organizer side instead.
            let r = await api('/auth/login', { method: 'POST', body: { email, password, portal: 'admin', token_name: 'refund-queue' } });
            if (r.status === 403) r = await api('/auth/login', { method: 'POST', body: { email, password, portal: 'organizer', token_name: 'refund-queue' } });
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
            if (me.status === 401) return expiredOut();
            const who = $('who'); if (who) who.textContent = me.ok ? (me.data.data.name || '') : ''; // Brief G item 16 (§J): no public header on the /admin console pages
            const roles = (me.ok && me.data.data.roles) || [];
            // Brief E §5: the sign-in's portal decides the list (an admin sign-in never reads the organizer list).
            const portal = me.ok ? me.data.data.portal : null;
            const isAdmin = portal ? portal === 'admin' : roles.some((a) => a.role === 'super_admin' || (a.role === 'admin' && a.scope_type === null));
            S.listPath = isAdmin ? '/admin/refund-requests' : '/organizer/refund-requests';
            S.isAdmin = isAdmin;
            // Brief F point 14: an admin belongs inside /admin. This shared page is the organizer's
            // entry point too, so the move happens here, after sign-in, once the role is known —
            // the anonymous first load cannot know the role, so there is no server-side redirect.
            if (isAdmin && window.location.pathname === '/refund-requests') {
                window.location.replace('/admin/refund-requests');
                return;
            }
            showWho(me.ok ? me.data.data : {}, isAdmin);
            // Brief N item 2: this shared page's header logo goes to the signed-in account's
            // dashboard home (the anonymous shell cannot know the role, so it starts at '/').
            document.querySelectorAll('a.tk-brand').forEach((a) => { a.href = isAdmin ? '/admin' : '/organizer'; });
            if ($('topSearch')) document.body.classList.add('console-on'); // only when the console sidebar rendered (an account outside this area gets the plain markup, never the sidebar)
            $('view-login').hidden = true;
            $('view-queue').hidden = false;
            const logoutBtn = $('logoutBtn'); if (logoutBtn) logoutBtn.hidden = false; // Brief G item 16 (§J): no public header on the /admin console pages
            // Phase 3.6 (OD-037): the server answers with this account's own area nav (or none).
            if (window.TickaboPanelNav) window.TickaboPanelNav.show(S.token, logout);
            banner('');
            S.page = 1;
            await loadQueue();
            startSyncPoll();
        } catch (e) { banner('No connection.', 'warn'); }
    }

    // Brief F point 14: the console top bar + sidebar identity (same as the admin dashboard).
    // On the old shared shell these elements do not exist; every set is guarded.
    function showWho(me, isAdmin) {
        const name = (me && (me.name || me.email)) || '';
        const roles = ((me && me.roles) || []).map((a) => a.role);
        const role = isAdmin ? (roles.indexOf('super_admin') >= 0 ? 'Super Admin' : 'Admin') : 'Organizer account';
        const initials = name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0].toUpperCase()).join('') || 'A';
        ['topName', 'sideName'].forEach((id) => { const n = $(id); if (n) n.textContent = name; });
        ['topRole', 'sideRole'].forEach((id) => { const n = $(id); if (n) n.textContent = role; });
        ['topAvatar', 'sideAvatar'].forEach((id) => { const n = $(id); if (n) n.textContent = initials; });
    }

    function toggleBell() {
        const open = $('bellPanel').hidden;
        $('bellPanel').hidden = !open;
        $('bellBtn').setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    // The console search is orders-scoped on the dashboards; from this page it takes the user to
    // their dashboard's Orders page. The typed query does not travel with it (the dashboard reads
    // its own search box, not the URL).
    function topSearch(ev) {
        ev.preventDefault();
        window.location.href = S.isAdmin ? '/admin#orders' : '/organizer#orders';
    }

    async function logout() {
        S.token = null;
        await TickaboSession.signOut(); // revokes the token on the server, forgets it, signs out the other tabs
        signedOut();
    }

    // The queue's elements arrive with the mount (they are not in the login shell): wire them each time.
    // Brief K: bind by id, skipping a missing element instead of throwing — one absent
    // node used to abort this whole callback and leave every later button dead.
    function on(id, evName, fn) { const n = $(id); if (n) n.addEventListener(evName, fn); }

    if (typeof TickaboSession !== 'undefined') TickaboSession.onMount(() => {
        on('filters', 'submit', (ev) => { ev.preventDefault(); closeDecision(); S.page = 1; loadQueue(); });
        on('prevBtn', 'click', () => { if (S.page > 1) { S.page--; loadQueue(); } });
        on('nextBtn', 'click', () => { if (S.page < S.lastPage) { S.page++; loadQueue(); } });
        const signOut = $('consoleSignOut'); if (signOut) signOut.addEventListener('click', logout);
        const bell = $('bellBtn'); if (bell) bell.addEventListener('click', toggleBell);
        const search = $('topSearch'); if (search) search.addEventListener('submit', topSearch);
    });

    document.addEventListener('DOMContentLoaded', () => {
        $('loginForm').addEventListener('submit', login);
        const logoutBtn = $('logoutBtn'); if (logoutBtn) logoutBtn.addEventListener('click', logout); // Brief G item 16 (§J): no public header on the /admin console pages
        if (typeof TickaboSession !== 'undefined') TickaboSession.start(enter, signedOut);
        document.addEventListener('visibilitychange', () => { if (!document.hidden && S.token) loadQueue(); });
    });
})();
