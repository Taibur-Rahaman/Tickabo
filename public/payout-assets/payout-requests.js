/* Tickabo payout-request list (Task 13, OD-029). Vanilla JS, no build step.
 * PATCH-13: the sign-in is the shared panel session (/panel-assets/session.js): one sign-in survives reloads, other
 * panels and tabs (token AES-GCM encrypted in IndexedDB, never Web Storage, never a URL). This page is a login
 * shell until session.js mounts its signed-in markup with the token.
 * All data comes from the authenticated API; the page itself holds nothing.
 * Super Admin, or an Admin with a platform-wide payouts.manage grant, only: every other account gets 403 from the API.
 * The money is sent by hand, outside Tickabo. This page only records Pending -> Processing -> Sent.
 */
(function () {
    'use strict';
    const $ = (id) => document.getElementById(id);
    const meta = (n) => (document.querySelector('meta[name="' + n + '"]') || {}).content || '';
    const API = meta('tickabo-api');
    const LIST = '/admin/payout-requests';
    const S = { token: null, page: 1, lastPage: 1, organizers: {}, pollTimer: null };

    function stopSyncPoll() {
        if (S.pollTimer !== null) { clearInterval(S.pollTimer); S.pollTimer = null; }
    }

    // Admin–organizer sync (Phase 4, p4-4; MISMATCH-030): while signed in, the list re-fetches
    // every 30 s and whenever this tab becomes visible again, so an organizer's new request
    // appears without a reload. A tick never runs while a details/step row is open.
    function startSyncPoll() {
        stopSyncPoll();
        S.pollTimer = setInterval(() => {
            if (S.token && !document.hidden && !document.getElementById('stepRow')) loadList();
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
        if (r.status === 403) { banner('This account cannot see payout requests. Sign in as a Super Admin or an Admin with the payout grant.', 'bad'); return true; }
        if (r.status === 404) { banner('That payout request no longer exists.', 'warn'); return true; }
        if (r.status === 422) {
            const errs = (r.data && r.data.errors) || {}; const e = (errs.payout_request || errs.amount_minor || errs.note || [])[0];
            banner(e || (r.data && r.data.message) || 'This request cannot be moved to that status.', 'warn');
            return true;
        }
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

    function button(text, cls, onClick) {
        const b = document.createElement('button');
        b.className = 'btn small' + (cls ? ' ' + cls : '');
        b.type = 'button';
        b.textContent = text;
        b.addEventListener('click', onClick);
        return b;
    }

    function localTime(iso) {
        const d = new Date(iso);
        return isNaN(d) ? iso : d.toLocaleString();
    }

    function money(req) {
        return (req.currency || 'BDT') + ' ' + (req.amount_minor / 100).toFixed(2);
    }
    function moneyMinor(minor) { return 'BDT ' + ((minor || 0) / 100).toFixed(2); }

    function params() {
        const p = new URLSearchParams();
        const set = (k, v) => { if (v) p.set(k, v); };
        set('status', $('fStatus').value);
        set('organizer_id', $('fOrganizer').value);
        if ($('fSearch')) set('search', $('fSearch').value.trim());
        p.set('page', String(S.page));
        p.set('per_page', '25');
        return p.toString();
    }

    function rememberOrganizers(rows) {
        const sel = $('fOrganizer');
        const keep = sel.value;
        rows.forEach((r) => {
            if (r.organizer && !S.organizers[r.organizer.id]) {
                S.organizers[r.organizer.id] = r.organizer;
                const o = document.createElement('option');
                o.value = r.organizer.id;
                o.textContent = r.organizer.name;
                sel.appendChild(o);
            }
        });
        sel.value = keep;
    }

    async function loadList() {
        const r = await api(LIST + '?' + params());
        if (handleError(r)) return;
        banner('');
        const body = $('payoutBody');
        body.textContent = '';
        const rows = r.data.data || [];
        S.lastPage = (r.data.meta && r.data.meta.last_page) || 1;
        const total = (r.data.meta && r.data.meta.total) || 0;
        $('pageInfo').textContent = total ? ('Page ' + S.page + ' of ' + S.lastPage + ' · ' + total + ' requests, newest first') : 'No payout requests match these filters.';
        $('prevBtn').disabled = S.page <= 1;
        $('nextBtn').disabled = S.page >= S.lastPage;
        rememberOrganizers(rows);
        rows.forEach((req) => {
            const tr = body.insertRow();
            cell(tr, localTime(req.requested_at));
            cell(tr, req.organizer ? req.organizer.name : '');
            cell(tr, req.event ? (req.event.code + ' · ' + req.event.title) : 'All events');
            cell(tr, money(req), 'num');
            cell(tr, moneyMinor(req.disbursed_minor), 'num');
            cell(tr, moneyMinor(req.remaining_minor), 'num');
            cell(tr, req.method);
            const statusTd = cell(tr, req.status);
            statusTd.className = 'status-' + req.status;
            const actions = document.createElement('td');
            actions.append(button('Details', '', () => openStep(tr, req, null)));
            if (req.status === 'pending') {
                actions.append(' ', button('Mark processing', 'advance', () => openStep(tr, req, 'processing')));
            }
            if (['pending', 'processing', 'partial'].indexOf(req.status) >= 0) {
                actions.append(' ', button('Disburse', 'advance', () => openStep(tr, req, 'disburse')));
                actions.append(' ', button('Reject', '', () => openStep(tr, req, 'reject')));
            }
            tr.appendChild(actions);
        });
    }

    /* One inline row under the request: the payout details (read from the admin detail endpoint, the only response
     * that carries them) and, when `to` is set, the confirm button for that status move. */
    async function openStep(tr, req, to) {
        closeStep();
        const r = await api(LIST + '/' + req.id);
        if (handleError(r)) return;
        const full = r.data.data || {};
        banner('');

        const row = document.createElement('tr');
        row.id = 'stepRow';
        const td = document.createElement('td');
        td.colSpan = 9;
        td.className = 'step';

        const where = document.createElement('div');
        where.className = 'value';
        where.textContent = 'Send ' + money(full) + ' to ' + (full.organizer ? full.organizer.name : 'the organizer') + ' by: ' + (full.method || '')
            + (full.details ? '\nDetails: ' + full.details : '\nDetails: none given.');
        td.append(where);

        const times = ['Requested ' + localTime(full.requested_at),
            'Disbursed ' + moneyMinor(full.disbursed_minor) + ' · remaining ' + moneyMinor(full.remaining_minor)];
        if (full.processed_at) times.push('Processing since ' + localTime(full.processed_at) + (full.processed_by ? ' (' + full.processed_by.name + ')' : ''));
        if (full.sent_at) times.push('Fully sent ' + localTime(full.sent_at));
        if (full.rejected_at) times.push('Rejected ' + localTime(full.rejected_at));
        if (full.admin_note) times.push('Admin note: ' + full.admin_note);
        (full.disbursements || []).forEach((d) => times.push('Paid ' + moneyMinor(d.amount_minor) + ' on ' + localTime(d.disbursed_at) + (d.note ? ' — ' + d.note : '')));
        if (full.balance) times.push('Organizer balance: net ' + moneyMinor(full.balance.net_minor)
            + ' · disbursed ' + moneyMinor(full.balance.payouts_disbursed_minor)
            + ' · pending reserved ' + moneyMinor(full.balance.pending_reserved_minor)
            + ' · available ' + moneyMinor(full.balance.available_minor));
        const t = document.createElement('div');
        t.className = 'muted small';
        t.textContent = times.join('\n');
        td.append(t);

        const bar = document.createElement('div');
        if (to === 'processing' && full.status === 'pending') {
            bar.append(button('Confirm processing', 'primary', () => move(req, to)), ' ');
        } else if ((to === 'disburse' || to === 'reject') && ['pending', 'processing', 'partial'].indexOf(full.status) >= 0) {
            const amount = document.createElement('input');
            amount.type = 'number'; amount.min = '0.01'; amount.step = '0.01'; amount.className = 'input';
            amount.value = ((full.remaining_minor || 0) / 100).toFixed(2);
            amount.setAttribute('aria-label', 'Disburse amount in taka');
            const note = document.createElement('input');
            note.type = 'text'; note.className = 'input'; note.maxLength = 2000;
            note.placeholder = to === 'reject' ? 'Rejection note (required, organizer sees it)' : 'Note (organizer sees it)';
            if (to === 'disburse') bar.append(amount, ' ');
            bar.append(note, ' ');
            bar.append(button(to === 'reject' ? 'Confirm reject' : 'Confirm disburse', 'primary', async () => {
                const body = { note: note.value.trim() };
                if (to === 'disburse') body.amount_minor = Math.round(Number(amount.value) * 100);
                const r = await api(LIST + '/' + req.id + '/' + to, { method: 'POST', body });
                if (handleError(r)) return;
                closeStep(); await loadList();
                banner(to === 'reject' ? 'Payout request rejected.' : 'Disbursement recorded.', 'ok');
            }), ' ');
        }
        bar.append(button(to ? 'Cancel' : 'Close', '', closeStep));
        td.append(bar);
        row.appendChild(td);
        tr.after(row);
    }

    function closeStep() {
        const old = document.getElementById('stepRow');
        if (old) old.remove();
    }

    async function move(req, to) {
        const r = await api(LIST + '/' + req.id + '/' + to, { method: 'POST', body: {} });
        if (handleError(r)) { if (r.status === 422) { closeStep(); await loadListKeepingBanner(); } return; }
        closeStep();
        await loadList();
        banner('Payout request for ' + (req.organizer ? req.organizer.name : 'the organizer') + ' marked ' + to + '.', 'ok');
    }

    /* After a refused move the list is stale (someone else moved it): refresh it, but keep the explanation on screen. */
    async function loadListKeepingBanner() {
        const b = $('banner');
        const text = b.textContent;
        const cls = b.className;
        await loadList();
        b.textContent = text;
        b.className = cls;
        b.hidden = !text;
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
        document.body.classList.remove('console-on');
        $('view-login').hidden = false;
        $('view-queue').hidden = true;
        // Brief G item 16 (§J): the public header (with #logoutBtn / #who) is not rendered on the
        // /admin console pages — the console sidebar carries sign-out instead. Guard, so this
        // does not throw on a missing element there.
        const logoutBtn = $('logoutBtn'); if (logoutBtn) logoutBtn.hidden = true;
        const who = $('who'); if (who) who.textContent = '';
        const body = $('payoutBody'); // gone once the panel is unmounted
        if (body) body.textContent = '';
        banner(msg || '', msg ? 'warn' : '');
    }

    async function login(ev) {
        ev.preventDefault();
        const email = $('loginEmail').value.trim();
        const password = $('loginPassword').value;
        $('loginPassword').value = '';
        try {
            S.token = null;
            const r = await api('/auth/login', { method: 'POST', body: { email, password, portal: (window.TickaboSession && TickaboSession.portal ? TickaboSession.portal() : 'customer'), token_name: 'payout-requests' } });
            if (r.status !== 200) return banner(r.status === 429 ? 'Too many attempts. Wait a minute.' : (r.status === 403 && r.data && r.data.message ? r.data.message : 'Sign-in failed.'), 'bad');
            if (typeof TickaboSession === 'undefined') return banner('Sign-in could not load. Refresh the page and try again.', 'bad');
            const s = await TickaboSession.adopt(r.data);
            if (s.status !== 200) return signedOut(TickaboSession.refusal(s.status));
            await enter(s.token);
        } catch (e) { banner('No connection.', 'warn'); }
    }

    async function enter(token) {
        S.token = token;
        // Brief F point 14: this list belongs inside /admin. The old top-level page is kept for
        // bookmarks, and an admin who lands on it is moved to /admin/payout-requests once signed
        // in — the anonymous first load cannot know the role, so there is no server-side redirect.
        if (window.location.pathname === '/payout-requests') {
            window.location.replace('/admin/payout-requests');
            return;
        }
        try {
            const me = await api('/auth/me');
            const who = $('who'); if (who) who.textContent = me.ok ? (me.data.data.name || '') : ''; // Brief G item 16 (§J): no public header on the /admin console pages
            showWho(me.ok ? me.data.data : {});
            if ($('topSearch')) document.body.classList.add('console-on'); // only when the console sidebar rendered (an account outside this area gets the plain markup, never the sidebar)
            $('view-login').hidden = true;
            $('view-queue').hidden = false;
            const logoutBtn = $('logoutBtn'); if (logoutBtn) logoutBtn.hidden = false; // Brief G item 16 (§J): no public header on the /admin console pages
            banner('');
            S.page = 1;
            await loadList();
            startSyncPoll();
        } catch (e) { banner('No connection.', 'warn'); }
    }

    // Brief F point 14: the console top bar + sidebar identity (same as the admin dashboard).
    function showWho(me) {
        const name = (me && (me.name || me.email)) || '';
        const roles = ((me && me.roles) || []).map((a) => a.role);
        const role = roles.indexOf('super_admin') >= 0 ? 'Super Admin' : 'Admin';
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

    // The console search is orders-scoped on the dashboard; from this page it takes the admin to
    // the dashboard's Orders page. The typed query does not travel with it (the dashboard reads
    // its own search box, not the URL).
    function topSearch(ev) {
        ev.preventDefault();
        window.location.href = '/admin#orders';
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
        on('filters', 'submit', (ev) => { ev.preventDefault(); closeStep(); S.page = 1; loadList(); });
        on('prevBtn', 'click', () => { if (S.page > 1) { S.page--; loadList(); } });
        on('nextBtn', 'click', () => { if (S.page < S.lastPage) { S.page++; loadList(); } });
        const signOut = $('consoleSignOut'); if (signOut) signOut.addEventListener('click', logout);
        const bell = $('bellBtn'); if (bell) bell.addEventListener('click', toggleBell);
        const search = $('topSearch'); if (search) search.addEventListener('submit', topSearch);
    });

    document.addEventListener('DOMContentLoaded', () => {
        $('loginForm').addEventListener('submit', login);
        const logoutBtn = $('logoutBtn'); if (logoutBtn) logoutBtn.addEventListener('click', logout); // Brief G item 16 (§J): no public header on the /admin console pages
        if (typeof TickaboSession !== 'undefined') TickaboSession.start(enter, signedOut);
        document.addEventListener('visibilitychange', () => { if (!document.hidden && S.token) loadList(); });
    });
})();
