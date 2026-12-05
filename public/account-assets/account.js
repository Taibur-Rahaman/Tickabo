/* Tickabo customer account page (P1, minimal). Vanilla JS, no build step.
 * PATCH-13: the sign-in is the shared panel session (/panel-assets/session.js: token AES-GCM encrypted in
 * IndexedDB, never Web Storage, never a URL). The page is a login shell for a visitor; for a signed-in customer
 * session.js mounts the list the server renders for a request that carries the token. Ticket codes and states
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

    // PATCH-13: the list itself is the server's: session.js mounts the signed-in /account page, which renders this
    // customer's orders and tickets (same fields as GET /api/orders + /api/tickets, plus the signed PDF link from
    // PATCH-04). So a reload, a link from another page or a second tab shows the list with no second sign-in.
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
        $('view-login').hidden = true;
        $('view-account').hidden = false;
        $('logoutBtn').hidden = false;
        if (window.TickaboPanelNav) window.TickaboPanelNav.show(S.token, logout);
        banner('');
    }

    async function login(e) {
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
        $('loginPassword').value = '';
        let data = {};
        try { data = await res.json(); } catch (err) { /* empty */ }
        if (!res.ok || !data.token) { banner('Invalid credentials.', 'bad'); return; }
        const s = await TickaboSession.adopt(data);
        if (s.status !== 200) { showLogin(TickaboSession.refusal(s.status)); return; }
        // Phase 4 language: copy the account's stored language into the preference cookie, so
        // the home page renders in the same language after sign-in. A failure here never
        // blocks sign-in: the account page itself needs no locale.
        fetch(API + '/auth/me', {
            headers: { Accept: 'application/json', Authorization: 'Bearer ' + s.token },
            credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
        }).then((r) => (r.ok ? r.json() : null)).then((me) => {
            const locale = me && me.data && me.data.locale;
            if (locale === 'en' || locale === 'bn') { document.cookie = 'tickabo_locale=' + locale + '; path=/; max-age=31536000; SameSite=Lax'; }
        }).catch(() => {});
        enter(s.token);
    }

    // Sign-out revokes the token on the server (it used to only hide the list), forgets it here and in the other tabs.
    async function logout() {
        S.token = null;
        await TickaboSession.signOut();
        showLogin('');
    }

    document.addEventListener('DOMContentLoaded', () => {
        $('loginForm').addEventListener('submit', login);
        $('logoutBtn').addEventListener('click', logout);
        TickaboSession.start(enter, showLogin);
    });
})();
