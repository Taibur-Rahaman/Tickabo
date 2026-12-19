/* Tickabo organizer history page (Task 17). Vanilla JS, no build step.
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
    const CSV = meta('tickabo-csv');
    const S = { token: null, page: 1, lastPage: 1, summary: [] };

    // Brief F point 7: the table's columns are read from the live table, not once at load. The panel
    // sections arrive with the sign-in mount, so at script load the signed-in table is not in the
    // shell yet and a load-time read came back empty — every row then rendered with zero cells
    // (the header still showed the entry count, so the page looked like "63 entries, no rows").
    function cols() {
        return Array.from(document.querySelectorAll('#historyTable thead th')).map((th) => th.dataset.col);
    }

    function banner(text, kind) {
        const b = $('banner');
        b.textContent = text || '';
        b.className = 'banner ' + (kind || '');
        b.hidden = !text;
    }

    // Audit #3: in-flight GET deduplication. Concurrent callers of the same GET share one fetch;
    // the key is cleared when the request settles, so a later call always fetches fresh. POSTs are
    // never deduped, and raw responses (the CSV download) bypass it — a Response body is single-use.
    const inflight = new Map();
    let inflightCreds = null; // token the map's entries were fetched with
    async function api(path, opts) {
        opts = opts || {};
        const method = opts.method || 'GET';
        if (method !== 'GET' || opts.raw) return doApi(path, opts);
        const creds = S.token || '';
        if (creds !== inflightCreds) { inflight.clear(); inflightCreds = creds; }
        const key = method + ' ' + (opts.absolute ? '' : API) + path;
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
        const res = await fetch((opts.absolute ? '' : API) + path, {
            method: opts.method || 'GET', headers, body: opts.body ? JSON.stringify(opts.body) : undefined,
            credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
        });
        if (opts.raw) return res;
        let data = null;
        try { data = await res.json(); } catch (e) { /* empty */ }
        return { status: res.status, ok: res.ok, data: data || {} };
    }

    function handleError(r) {
        if (r.status === 401) { expiredOut(); return true; }
        if (r.status === 403) { banner('This account cannot see organizer history.', 'bad'); return true; }
        if (r.status === 422) { banner((r.data && r.data.message) || 'Check the filters.', 'warn'); return true; }
        if (r.status === 429) { banner('Too many requests. Wait a minute.', 'warn'); return true; }
        if (!r.ok) { banner('Something went wrong (' + r.status + ').', 'bad'); return true; }
        return false;
    }

    function params(extra) {
        const p = new URLSearchParams();
        const set = (k, v) => { if (v) p.set(k, v); };
        set('event_id', $('fEvent').value);
        set('group', $('fGroup').value);
        set('from', $('fFrom').value);
        set('to', $('fTo').value);
        Object.keys(extra || {}).forEach((k) => set(k, String(extra[k])));
        return p.toString();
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

    async function loadSummary() {
        const r = await api('/organizer/history/scan-summary');
        if (handleError(r)) return;
        S.summary = r.data.data || [];
        const sel = $('fEvent');
        const keep = sel.value;
        sel.length = 1;
        S.summary.forEach((e) => {
            const o = document.createElement('option');
            o.value = e.event_id;
            o.textContent = e.event_code + ' · ' + e.title;
            sel.appendChild(o);
        });
        sel.value = keep;
        renderSummary();
    }

    function renderSummary() {
        const body = $('summaryBody');
        body.textContent = '';
        const ev = $('fEvent').value;
        const rows = S.summary.filter((e) => !ev || e.event_id === ev);
        if (!rows.length) {
            const tr = body.insertRow();
            cell(tr, 'No events yet.', 'muted').colSpan = 6;
            return;
        }
        rows.forEach((e) => {
            const tr = body.insertRow();
            cell(tr, e.event_code + ' · ' + e.title);
            cell(tr, e.status);
            cell(tr, e.tickets_sold, 'num');
            cell(tr, e.tickets_validated, 'num');
            cell(tr, e.tickets_unused, 'num');
            cell(tr, e.total_scans, 'num');
        });
    }

    async function loadHistory() {
        const r = await api('/organizer/history?' + params({ page: S.page, per_page: 25 }));
        if (handleError(r)) return;
        banner('');
        const body = $('historyBody');
        body.textContent = '';
        const entries = r.data.data || [];
        S.lastPage = (r.data.meta && r.data.meta.last_page) || 1;
        const total = (r.data.meta && r.data.meta.total) || 0;
        $('pageInfo').textContent = total ? ('Page ' + S.page + ' of ' + S.lastPage + ' · ' + total + ' entries, newest first') : 'Nothing matches these filters.';
        $('prevBtn').disabled = S.page <= 1;
        $('nextBtn').disabled = S.page >= S.lastPage;
        entries.forEach((e) => {
            const tr = body.insertRow();
            if (e.is_approval) tr.className = 'approval';
            const values = {
                when: localTime(e.created_at),
                event: e.event ? (e.event.code + (e.event.title ? ' · ' + e.event.title : '')) : '',
                type: e.type,
                summary: e.summary,
                actor: e.actor,
                approved_by: e.approved_by || '',
                amount: e.amount || '',
                status: e.status,
                change: e.change || '',
            };
            cols().forEach((c) => {
                const td = cell(tr, values[c], c === 'amount' ? 'num' : '');
                if (c === 'when') td.title = e.created_at;
            });
        });
    }

    async function downloadCsv() {
        try {
            const res = await api(CSV + '?' + params(), { raw: true, absolute: true });
            if (!res.ok) {
                let data = {};
                try { data = await res.json(); } catch (e) { /* not json */ }
                handleError({ status: res.status, ok: false, data });
                return;
            }
            const blob = await res.blob();
            const name = ((res.headers.get('Content-Disposition') || '').match(/filename="([^"]+)"/) || [])[1] || 'tickabo-history.csv';
            const a = document.createElement('a');
            a.href = URL.createObjectURL(blob);
            a.download = name;
            document.body.appendChild(a);
            a.click();
            setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
            if (res.headers.get('X-Tickabo-Truncated') === '1') banner('The CSV holds the newest 10,000 entries. Narrow the filters to export the rest.', 'warn');
        } catch (e) { banner('No connection.', 'warn'); }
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
        $('view-login').hidden = false;
        $('view-history').hidden = true;
        $('logoutBtn').hidden = true;
        if (window.TickaboPanelNav) window.TickaboPanelNav.hide(); // Phase 3.6: the nav goes with the sign-in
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
            const r = await api('/auth/login', { method: 'POST', body: { email, password, portal: (window.TickaboSession && TickaboSession.portal ? TickaboSession.portal() : 'customer'), token_name: 'history' } });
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
            showWho(me.ok ? me.data.data : {});
            if ($('topSearch')) document.body.classList.add('console-on'); // only when the console sidebar rendered (an account outside this area gets the plain markup, never the sidebar)
            $('view-login').hidden = true;
            $('view-history').hidden = false;
            $('logoutBtn').hidden = false;
            // Phase 3.6 (OD-037): the server answers with this account's own area nav (or none).
            if (window.TickaboPanelNav) window.TickaboPanelNav.show(S.token, logout);
            banner('');
            S.page = 1;
            await loadSummary();
            await loadHistory();
        } catch (e) { banner('No connection.', 'warn'); }
    }

    // Brief F point 7: the console top bar + sidebar identity (same as the organizer dashboard).
    function showWho(me) {
        const name = (me && (me.name || me.email)) || '';
        const initials = name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0].toUpperCase()).join('') || 'O';
        ['topName', 'sideName'].forEach((id) => { const n = $(id); if (n) n.textContent = name; });
        ['topAvatar', 'sideAvatar'].forEach((id) => { const n = $(id); if (n) n.textContent = initials; });
    }

    function toggleBell() {
        const open = $('bellPanel').hidden;
        $('bellPanel').hidden = !open;
        $('bellBtn').setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    // The console search is orders-scoped on the dashboard; from this page it takes the organizer
    // to the dashboard's Orders page. The typed query does not travel with it (the dashboard reads
    // its own search box, not the URL) — the page's own filters are the way to narrow history.
    function topSearch(ev) {
        ev.preventDefault();
        window.location.href = '/organizer#orders';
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
        on('filters', 'submit', (ev) => { ev.preventDefault(); S.page = 1; renderSummary(); loadHistory(); });
        on('csvBtn', 'click', downloadCsv);
        on('prevBtn', 'click', () => { if (S.page > 1) { S.page--; loadHistory(); } });
        on('nextBtn', 'click', () => { if (S.page < S.lastPage) { S.page++; loadHistory(); } });
        const signOut = $('consoleSignOut'); if (signOut) signOut.addEventListener('click', logout);
        const bell = $('bellBtn'); if (bell) bell.addEventListener('click', toggleBell);
        const search = $('topSearch'); if (search) search.addEventListener('submit', topSearch);
    });

    document.addEventListener('DOMContentLoaded', () => {
        $('loginForm').addEventListener('submit', login);
        $('logoutBtn').addEventListener('click', logout);
        if (typeof TickaboSession !== 'undefined') TickaboSession.start(enter, signedOut);
    });
})();
