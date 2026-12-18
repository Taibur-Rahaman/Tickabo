/* Tickabo customer account page (Phase 5 / Brief C: the account as an e-commerce profile). Vanilla JS, no build step.
 * PATCH-13: the sign-in is the shared panel session (/panel-assets/session.js: token AES-GCM encrypted in
 * IndexedDB, never Web Storage, never a URL). The page is a login shell for a visitor; for a signed-in customer
 * session.js mounts the three read-only views the server renders for a request that carries the token: Profile,
 * My Tickets, Order History. This script only shows one view at a time (from the URL hash, so the home page's
 * profile menu can link straight to each) and narrows My Tickets to one order. Ticket codes and states only; this
 * page never sees a QR credential (the ticket itself lives at /account/tickets/{code}).
 */
(function () {
    'use strict';
    const $ = (id) => document.getElementById(id);
    const meta = (n) => (document.querySelector('meta[name="' + n + '"]') || {}).content || '';
    const API = meta('tickabo-api');
    const S = { token: null };
    const VIEWS = ['profile', 'tickets', 'orders'];
    const ORDER_CODE = /^OR-[A-Z0-9]{10}$/;
    // Phase 5 / Brief C (owner correction 2026-11-29): the home page's "Log in" adds ?next=/ — after signing in here
    // the customer goes back to the marketplace home page, which now shows their profile menu. Only "/" is accepted.
    const backHome = new URLSearchParams(location.search).get('next') === '/';

    function banner(text, kind) {
        const b = $('banner');
        b.textContent = text || '';
        b.className = 'banner ' + (kind || '');
        b.hidden = !text;
    }

    // One view at a time: #profile, #tickets, #orders; #tickets/OR-XXXXXXXXXX shows that order's tickets only.
    function route() {
        const parts = location.hash.replace(/^#/, '').split('/');
        const view = VIEWS.indexOf(parts[0]) >= 0 ? parts[0] : 'profile';
        document.querySelectorAll('[data-tab]').forEach((el) => { el.hidden = el.getAttribute('data-tab') !== view; });
        document.querySelectorAll('[data-tab-link]').forEach((a) => {
            if (a.getAttribute('data-tab-link') === view) a.setAttribute('aria-current', 'page');
            else a.removeAttribute('aria-current');
        });
        filterOrder(view === 'tickets' && ORDER_CODE.test(parts[1] || '') ? parts[1] : null);
    }

    function filterOrder(code) {
        const bar = document.querySelector('[data-order-filter]');
        if (!bar) return;
        bar.hidden = !code;
        const label = bar.querySelector('[data-order-filter-code]');
        if (label) label.textContent = code || '';
        document.querySelectorAll('[data-ticket-group]').forEach((group) => {
            const cards = Array.from(group.querySelectorAll('article[data-order]'));
            cards.forEach((card) => { card.hidden = !!code && card.getAttribute('data-order') !== code; });
            group.querySelectorAll('[data-order-head]').forEach((h) => { h.hidden = !!code && h.getAttribute('data-order-head') !== code; });
            // Filtered: "none in this order" replaces the group's usual empty line when nothing of the order is left.
            const none = group.querySelector('[data-filter-empty]');
            if (none) none.hidden = !code || cards.some((card) => !card.hidden);
            const empty = group.querySelector('[data-group-empty]');
            if (empty) empty.hidden = !!code;
        });
    }

    // PATCH-13: the views themselves are the server's: session.js mounts the signed-in /account page, which renders
    // this customer's profile, tickets and orders (plus the signed PDF link from PATCH-04). So a reload, a link from
    // another page or a second tab shows them with no second sign-in.
    function showLogin(msg) {
        S.token = null;
        if (window.TickaboPanelNav) window.TickaboPanelNav.hide(); // the nav goes with the sign-in
        $('view-account').hidden = true;
        $('view-login').hidden = false;
        $('logoutBtn').hidden = true;
        banner(msg || '', msg ? 'warn' : '');
    }

    function enter(token) {
        S.token = token;
        route();
        $('view-login').hidden = true;
        $('view-account').hidden = false;
        $('logoutBtn').hidden = false;
        if (window.TickaboPanelNav) window.TickaboPanelNav.show(S.token, logout);
        banner('');
    }

    // Phase 4 language: copy the account's stored language into the preference cookie, so the home page renders in
    // the same language after sign-in. A failure here never blocks sign-in: the account page itself needs no locale.
    function copyLocale(token) {
        return fetch(API + '/auth/me', {
            headers: { Accept: 'application/json', Authorization: 'Bearer ' + token },
            credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
        }).then((r) => (r.ok ? r.json() : null)).then((me) => {
            const locale = me && me.data && me.data.locale;
            if (locale === 'en' || locale === 'bn') { document.cookie = 'tickabo_locale=' + locale + '; path=/; max-age=31536000; SameSite=Lax'; }
        }).catch(() => {});
    }

    async function login(e) {
        e.preventDefault();
        banner('');
        let res;
        try {
            res = await fetch(API + '/auth/login', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({ email: $('loginEmail').value.trim(), password: $('loginPassword').value, portal: 'customer' }),
                credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
            });
        } catch (err) {
            banner('Could not reach Tickabo. Check your connection and try again.', 'bad');
            return;
        }
        $('loginPassword').value = '';
        let data = {};
        try { data = await res.json(); } catch (err) { /* empty */ }
        if (!res.ok || !data.token) { banner('Invalid credentials.', 'bad'); return; }
        const s = await TickaboSession.adopt(data);
        if (s.status !== 200) { showLogin(TickaboSession.refusal(s.status)); return; }
        const synced = copyLocale(s.token);
        if (backHome) {
            // Back to the marketplace: the home page picks the stored sign-in up and shows the profile menu.
            await synced;
            location.assign('/');
            return;
        }
        enter(s.token);
    }

    // Sign-out revokes the token on the server (it used to only hide the list), forgets it here and in the other tabs.
    async function logout() {
        S.token = null;
        await TickaboSession.signOut();
        showLogin('');
    }

    // Brief K: copy buttons for order/ticket codes (delegated: cards arrive with the mount).
    document.addEventListener('click', async (ev) => {
        const btn = ev.target.closest ? ev.target.closest('[data-copy]') : null;
        if (btn) {
            try { await navigator.clipboard.writeText(btn.getAttribute('data-copy')); btn.textContent = 'Copied'; }
            catch (e) { banner('Could not copy. Select the code and copy it by hand.', 'warn'); }
            return;
        }
        // Brief K: "Not verified" had no way to act — resend the verification email.
        if (ev.target.id === 'verifyEmailBtn' && S.token) {
            ev.target.disabled = true;
            try {
                const r = await fetch(API + '/auth/email/verification-notification', {
                    method: 'POST', headers: { Accept: 'application/json', Authorization: 'Bearer ' + S.token },
                    credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
                });
                banner(r.ok ? 'Verification email sent. Check your inbox.' : 'Could not send it just now. Try again in a minute.', r.ok ? 'ok' : 'warn');
            } catch (e) { banner('No connection. Check the network and try again.', 'warn'); }
            ev.target.disabled = false;
        }
    });

    document.addEventListener('DOMContentLoaded', () => {
        $('loginForm').addEventListener('submit', login);
        $('logoutBtn').addEventListener('click', logout);
        window.addEventListener('hashchange', () => { if (S.token) route(); });
        TickaboSession.start(enter, showLogin);
    });
})();
