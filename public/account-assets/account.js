/* Tickabo customer account page (P1, minimal). Vanilla JS, no build step.
 * The bearer token lives in memory only (never Web Storage, never a URL), like the other
 * account pages. After sign-in the list comes from GET /api/orders + GET /api/tickets — the same
 * fields the server renders for a request that already carries a token. Ticket codes and states
 * only; this page never sees a QR credential (the ticket itself lives at /account/tickets/{code}).
 */
(function () {
    'use strict';
    const $ = (id) => document.getElementById(id);
    const meta = (n) => (document.querySelector('meta[name="' + n + '"]') || {}).content || '';
    const API = meta('tickabo-api');
    const S = { token: null };

    function banner(text, kind) {
        const b = $('banner');
        b.textContent = text || '';
        b.className = 'banner ' + (kind || '');
        b.hidden = !text;
    }

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }

    function money(minor, currency) {
        return (minor / 100).toFixed(2) + ' ' + currency;
    }

    async function api(path) {
        const res = await fetch(API + path, {
            headers: { Accept: 'application/json', Authorization: 'Bearer ' + S.token },
            credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
        });
        if (res.status === 401) { showLogin('Your sign-in expired. Please sign in again.'); throw new Error('unauthorized'); }
        if (!res.ok) { throw new Error('request failed: ' + res.status); }
        return res.json();
    }

    function showLogin(msg) {
        S.token = null;
        if (window.TickaboPanelNav) window.TickaboPanelNav.hide(); // the nav goes with the sign-in
        $('view-account').hidden = true;
        $('view-login').hidden = false;
        $('logoutBtn').hidden = true;
        if (msg) banner(msg, 'warn');
    }

    function render(orders, tickets) {
        const byOrder = {};
        tickets.forEach((t) => { (byOrder[t.order_code] = byOrder[t.order_code] || []).push(t); });
        if (!orders.length) {
            $('orderList').innerHTML = '<p class="muted">No orders yet.</p>';
        } else {
            $('orderList').innerHTML = orders.map((o) => {
                const ts = byOrder[o.public_code] || [];
                const eventTitle = ts.length ? ts[0].event.title : '—';
                const items = ts.map((t) => '<li><a href="/account/tickets/' + esc(t.code) + '">' + esc(t.code) + '</a> — ' + esc(t.ticket_type) + ' — ' + esc(t.status) + '</li>').join('');
                return '<article class="card" data-order="' + esc(o.public_code) + '">'
                    + '<div class="order-head"><strong>' + esc(o.public_code) + '</strong> <span class="tag">' + esc(o.status) + '</span></div>'
                    + '<p class="muted">' + esc(eventTitle) + ' · ' + ts.length + ' ticket(s) · ' + esc(money(o.total_minor, o.currency)) + '</p>'
                    + '<p class="small muted">' + esc(o.created_at || '') + '</p>'
                    // Portal QA #10: the signed PDF link from GET /api/orders. A plain anchor to the
                    // bearer-token endpoint 401s — the browser sends no Authorization header.
                    + (o.pdf_url ? '<p><a href="' + esc(o.pdf_url) + '">Download tickets (PDF)</a></p>' : '')
                    + '<ul>' + items + '</ul></article>';
            }).join('');
        }
        $('view-login').hidden = true;
        $('view-account').hidden = false;
        $('logoutBtn').hidden = false;
        if (window.TickaboPanelNav) window.TickaboPanelNav.show(S.token, () => showLogin(''));
        banner('');
    }

    async function loadAccount() {
        try {
            const [ordersRes, ticketsRes] = await Promise.all([api('/orders'), api('/tickets')]);
            render(ordersRes.data || [], ticketsRes.data || []);
        } catch (err) {
            if (err.message !== 'unauthorized') {
                banner('Could not load your orders. Check your connection and try again.', 'bad');
                // The skeleton cards were shown on sign-in (see the login handler); hide
                // them again so the sign-in form — not a stuck loading state — is what
                // the customer sees. The token stays in memory, so signing in again retries.
                $('view-account').hidden = true;
                $('view-login').hidden = false;
                $('logoutBtn').hidden = true;
            }
        }
    }

    $('loginForm').addEventListener('submit', async (e) => {
        e.preventDefault();
        banner('');
        let res;
        try {
            res = await fetch(API + '/auth/login', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({ email: $('loginEmail').value.trim(), password: $('loginPassword').value }),
                credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
            });
        } catch (err) {
            banner('Could not reach Tickabo. Check your connection and try again.', 'bad');
            return;
        }
        let data = {};
        try { data = await res.json(); } catch (err) { /* empty */ }
        if (!res.ok || !data.token) { banner('Invalid credentials.', 'bad'); return; }
        S.token = data.token;
        // Phase 4 language: copy the account's stored language into the preference cookie, so
        // the home page renders in the same language after sign-in. A failure here never
        // blocks sign-in: the account page itself needs no locale.
        fetch(API + '/auth/me', {
            headers: { Accept: 'application/json', Authorization: 'Bearer ' + data.token },
            credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
        }).then((r) => (r.ok ? r.json() : null)).then((me) => {
            const locale = me && me.data && me.data.locale;
            if (locale === 'en' || locale === 'bn') { document.cookie = 'tickabo_locale=' + locale + '; path=/; max-age=31536000; SameSite=Lax'; }
        }).catch(() => {});
        // Skeleton (audit #1): show the placeholder cards already in #orderList while the
        // first fetch resolves; render() replaces #orderList wholesale, which removes them.
        $('view-login').hidden = true;
        $('view-account').hidden = false;
        $('logoutBtn').hidden = false;
        await loadAccount();
    });

    // Portal QA #14: sign-out revokes the server token (best effort), like the other panel
    // shells — the in-memory token is forgotten either way.
    async function logout() {
        if (S.token) {
            try {
                await fetch(API + '/auth/logout', {
                    method: 'POST',
                    headers: { Accept: 'application/json', Authorization: 'Bearer ' + S.token },
                    credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
                });
            } catch (err) { /* offline — the token is forgotten below anyway */ }
        }
        showLogin('');
    }

    $('logoutBtn').addEventListener('click', logout);
})();
