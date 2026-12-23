/* Tickabo payment-gateway panel (Task 27, OD-034). Vanilla JS, no build step.
 * PATCH-13: the sign-in is the shared panel session (/panel-assets/session.js): one sign-in survives reloads, other
 * panels and tabs (token AES-GCM encrypted in IndexedDB, never Web Storage, never a URL). This page is a login
 * shell until session.js mounts its signed-in markup with the token.
 * full merchant id: it renders "••••••••" from the API's password_configured boolean, plus the last four
 * characters of the stored merchant id (merchant_id_hint, "…0183") so the masked password can be recognised.
 * The only credential it ever holds is what the Super Admin is typing, which is sent once and the field is cleared.
 */
(function () {
    'use strict';
    const $ = (id) => document.getElementById(id);
    const API = (document.querySelector('meta[name="tickabo-api"]') || {}).content || '';
    const S = { token: null, current: null };

    function banner(text, kind) {
        const b = $('banner');
        b.textContent = text || '';
        b.className = 'banner ' + (kind || '');
        b.hidden = !text;
    }

    // Audit #3: in-flight GET deduplication. Concurrent callers of the same GET share one fetch;
    // the key is cleared when the request settles, so a later call always fetches fresh. POSTs and
    // PUTs are never deduped — each save/test carries its own payload.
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
        if (r.status === 403) { signedOut('Only a Super Admin can manage payment gateways.'); return true; }
        if (r.status === 422) { banner((r.data && r.data.message) || 'Check the form.', 'warn'); return true; }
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

    const STATE = { configured: 'Configured', not_configured: 'Not configured', needs_reentry: 'Password needs re-entry' };

    function pwLabel(g) {
        const base = g.password_needs_reentry ? 'needs re-entry'
            : (g.password_configured ? '•••••••• (' + g.password_source + ')' : 'not set');
        // Brief G item 20(c): which merchant id the masked password belongs to — last 4 only, never the full id.
        return g.merchant_id_hint ? base + ' · merchant ' + g.merchant_id_hint : base;
    }

    async function loadList() {
        const r = await api('/admin/payment-gateways');
        if (handleError(r)) return;
        const body = $('listBody');
        body.textContent = '';
        (r.data.data || []).forEach((g) => {
            const tr = document.createElement('tr');
            cell(tr, g.display_name + (g.kind === 'demo' ? ' (demo)' : ''));
            cell(tr, STATE[g.state] || g.state, 'state-' + g.state);
            cell(tr, g.enabled ? 'Yes' : 'No');
            cell(tr, g.mode || '');
            // Brief G item 20(b): the password and sandbox-test cells never wrap, so the long note in the
            // last column cannot squeeze them.
            cell(tr, g.kind === 'demo' ? '' : pwLabel(g), 'nowrap');
            cell(tr, g.sandbox_test_passed_at ? new Date(g.sandbox_test_passed_at).toLocaleString() : (g.test_available ? 'not yet' : 'not available'), 'nowrap');
            const td = cell(tr, '');
            if (g.editable) {
                const b = document.createElement('button');
                b.className = 'btn'; b.type = 'button'; b.textContent = 'Edit';
                b.addEventListener('click', () => openGateway(g.key));
                td.appendChild(b);
            } else if (g.note) {
                // Brief G item 20(b): the note text sits in an inner span so its 420px cap actually binds
                // (a max-width on the <td> is ignored under the table's auto layout).
                const span = document.createElement('span');
                span.className = 'note-text';
                span.textContent = g.note;
                td.appendChild(span);
                td.className = 'muted small note';
            }
            body.appendChild(tr);
        });
        $('view-list').hidden = false;
        $('view-edit').hidden = true;
    }

    function credState(m, prefix) {
        $(prefix + 'IdState').textContent = m.merchant_id_configured ? '(set, ' + m.merchant_id_source + ')' : '(not set)';
        $(prefix + 'PwState').textContent = m.password_needs_reentry ? 'needs re-entry'
            : (m.password_configured ? '•••••••• (' + m.password_source + ')' : 'not set');
    }

    function fill(g) {
        S.current = g;
        $('editTitle').textContent = g.display_name;
        $('editNote').textContent = (g.credentials_per_mode === false ? 'One credential set for both modes. ' : '')
            + 'Hosts are fixed: sandbox ' + (g.sandbox_host || '?') + ', live ' + (g.live_host || '?') + '.';
        // Brief G item 20(a): the last passing sandbox test is its own short line now, not the tail of the
        // long hosts sentence — it can no longer run off the right edge of the edit header.
        $('editTestNote').textContent = g.sandbox_tested_merchant_id_hint
            ? 'Last passing sandbox test: merchant ' + g.sandbox_tested_merchant_id_hint + '.' : '';
        const labels = g.credential_labels || {};
        ['Sandbox', 'Live'].forEach((p) => {
            $('lbl' + p + 'Id').textContent = labels.merchant_id || 'Merchant ID';
            $('lbl' + p + 'Pw').textContent = labels.password || 'Password';
        });
        $('sandboxHost').textContent = g.sandbox_host || '';
        $('liveHost').textContent = g.live_host || '';
        credState(g.modes.sandbox, 'sandbox');
        credState(g.modes.live, 'live');
        ['sandboxMerchant', 'sandboxPassword', 'liveMerchant', 'livePassword'].forEach((id) => { $(id).value = ''; });
        $('mode').value = g.mode || 'sandbox';
        $('enabled').checked = !!g.enabled;
        $('chargePercent').value = g.charge_percent === null || g.charge_percent === undefined ? '' : g.charge_percent;
        $('timeoutSeconds').value = g.timeout_seconds || '';
        $('phoneFallback').value = g.customer_phone_fallback || '';
        $('customerPaysCharge').checked = !!g.customer_pays_charge;
        $('testBtn').disabled = !g.test_available;
        $('testLiveBtn').disabled = !g.test_available || !(g.modes.live && g.modes.live.password_configured && g.modes.live.merchant_id_configured);
        $('testResult').textContent = g.sandbox_test_passed_at
            ? 'Sandbox test passed ' + new Date(g.sandbox_test_passed_at).toLocaleString() + ' (reachability + merchant id; the password is not checked by this call).'
            : (g.test_available ? 'No passing sandbox test yet. Live mode stays locked until one passes.' : 'No verified sandbox test for this gateway.');
        // Brief F 17(b): the live test is the same read-only check, against the live host. It never charges.
        $('liveTestResult').textContent = g.live_test_passed_at
            ? 'Live test passed ' + new Date(g.live_test_passed_at).toLocaleString() + ' (reachability + live merchant id; the password is not checked by this call).'
            : (g.test_available ? 'No passing live test yet. Run it before going live — it checks the live merchant id without charging anything.' : 'No verified live test for this gateway.');
        // Brief F 17(a): the placeholder used to say "required to go live" even when a live password was
        // already stored ("•••••••• (db)"). It now says that only while no live password is stored.
        $('livePassword').placeholder = g.modes.live.password_configured ? 're-enter to change' : 'required to go live';
        $('sandboxPassword').placeholder = g.modes.sandbox.password_configured ? 're-enter to change' : 'enter the sandbox password';
    }

    async function openGateway(key) {
        const r = await api('/admin/payment-gateways/' + encodeURIComponent(key));
        if (handleError(r)) return;
        banner('');
        fill(r.data.data);
        $('view-list').hidden = true;
        $('view-edit').hidden = false;
    }

    async function save(ev) {
        ev.preventDefault();
        const g = S.current;
        if (!g) return;
        const body = {
            mode: $('mode').value,
            enabled: $('enabled').checked,
            charge_percent: $('chargePercent').value === '' ? null : Number($('chargePercent').value),
            timeout_seconds: $('timeoutSeconds').value === '' ? null : Number($('timeoutSeconds').value),
            customer_phone_fallback: $('phoneFallback').value.trim() || null,
            customer_pays_charge: $('customerPaysCharge').checked,
        };
        // Credentials are sent only when typed. Empty = keep what is stored.
        [['sandboxMerchant', 'sandbox_merchant_id'], ['liveMerchant', 'live_merchant_id']].forEach(([id, k]) => {
            const v = $(id).value.trim();
            if (v) body[k] = v;
        });
        const typedLivePassword = !!$('livePassword').value;
        [['sandboxPassword', 'sandbox_password'], ['livePassword', 'live_password']].forEach(([id, k]) => {
            const v = $(id).value;
            if (v) body[k] = v;
            $(id).value = '';
        });
        try {
            const r = await api('/admin/payment-gateways/' + encodeURIComponent(g.key), { method: 'PUT', body });
            if (handleError(r)) return;
            fill(r.data.data);
            // Brief F 17(a): saving live credentials flips the mode to Live when the sandbox test has passed.
            // When it stays Sandbox, say why instead of a bare "Saved." — the reason comes from the API.
            if (typedLivePassword && r.data.data.mode === 'sandbox' && r.data.data.live_blocked_reason) {
                const why = {
                    live_requires_sandbox_test: 'Live credentials saved, but the mode stays Sandbox: run Test connection (sandbox) first — live mode needs a passing sandbox test.',
                    live_credentials_missing: 'Live credentials saved, but the mode stays Sandbox: the live merchant id and live password must both be set.',
                }[r.data.data.live_blocked_reason] || 'Live credentials saved, but the mode stays Sandbox.';
                banner(why, 'warn');
                return;
            }
            if (typedLivePassword && r.data.data.mode === 'live') { banner('Saved. Live credentials accepted — the gateway is now in Live mode.', ''); return; }
            banner('Saved.', '');
        } catch (e) { banner('No connection.', 'warn'); }
    }

    async function test() {
        const g = S.current;
        if (!g) return;
        $('testResult').textContent = 'Testing against the sandbox…';
        try {
            const r = await api('/admin/payment-gateways/' + encodeURIComponent(g.key) + '/test-connection', { method: 'POST' });
            if (r.status === 422 && r.data && r.data.data) {
                $('testResult').textContent = 'Test failed: provider code ' + r.data.data.provider_code + (r.data.data.provider_message ? ' (' + r.data.data.provider_message + ')' : '') + '.';
                return;
            }
            if (handleError(r)) { $('testResult').textContent = ''; return; }
            $('testResult').textContent = 'Test passed (provider code ' + r.data.data.provider_code + '). Reachability and merchant id confirmed; the password is not checked by this call.';
            await openGateway(g.key);
        } catch (e) { banner('No connection.', 'warn'); }
    }

    async function testLive() {
        const g = S.current;
        if (!g) return;
        $('liveTestResult').textContent = 'Testing against the live host…';
        try {
            const r = await api('/admin/payment-gateways/' + encodeURIComponent(g.key) + '/test-connection-live', { method: 'POST' });
            if (r.status === 422 && r.data && r.data.data) {
                $('liveTestResult').textContent = 'Live test failed: provider code ' + r.data.data.provider_code + (r.data.data.provider_message ? ' (' + r.data.data.provider_message + ')' : '') + '.';
                return;
            }
            if (handleError(r)) { $('liveTestResult').textContent = ''; return; }
            $('liveTestResult').textContent = 'Live test passed (provider code ' + r.data.data.provider_code + '). Reachability and live merchant id confirmed; the password is not checked by this call, and nothing was charged.';
            await openGateway(g.key);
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
        S.current = null;
        document.body.classList.remove('console-on');
        $('view-login').hidden = false;
        $('view-panel').hidden = true;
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
            const r = await api('/auth/login', { method: 'POST', body: { email, password, portal: (window.TickaboSession && TickaboSession.portal ? TickaboSession.portal() : 'customer'), token_name: 'payment-gateways' } });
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
            // Brief N item 7: the console shell (same sidebar + top bar as /admin) takes the
            // full width; the public header and role-nav strip hide under .console-on.
            if ($('topSearch')) document.body.classList.add('console-on');
            $('view-login').hidden = true;
            $('view-panel').hidden = false;
            $('logoutBtn').hidden = false;
            // Phase 3.6 (OD-037): the server answers with this account's own area nav (or none).
            if (window.TickaboPanelNav) window.TickaboPanelNav.show(S.token, logout);
            banner('');
            await loadList();
        } catch (e) { banner('No connection.', 'warn'); }
    }

    // Brief N item 7: the console top bar + sidebar identity (same as the admin dashboard).
    // For an account outside the admin area these elements do not exist; every set is guarded.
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

    // The console search is orders-scoped on the dashboard; from this page it takes the
    // admin to the dashboard's Orders page (same as the refund/payout console pages).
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
        on('editForm', 'submit', save);
        on('testBtn', 'click', test);
        on('testLiveBtn', 'click', testLive);
        on('backBtn', 'click', () => { banner(''); loadList(); });
        on('consoleSignOut', 'click', logout);
        on('bellBtn', 'click', toggleBell);
        on('topSearch', 'submit', topSearch);
    });

    document.addEventListener('DOMContentLoaded', () => {
        $('loginForm').addEventListener('submit', login);
        $('logoutBtn').addEventListener('click', logout);
        if (typeof TickaboSession !== 'undefined') TickaboSession.start(enter, signedOut);
    });
})();
