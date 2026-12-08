/* Tickabo account ticket page (Task 24). Vanilla JS, no build step.
 * PATCH-13: the sign-in is the shared panel session (/panel-assets/session.js: token AES-GCM encrypted in IndexedDB,
 * never Web Storage, never a URL), so a ticket link opened from /account or an email needs no second sign-in.
 * After sign-in the themed ticket HTML comes from the holder-only GET /api/tickets/{code}/view and is
 * shown in a sandboxed iframe (no scripts inside); this page itself never sees the raw QR credential.
 */
(function () {
    'use strict';
    const $ = (id) => document.getElementById(id);
    const meta = (n) => (document.querySelector('meta[name="' + n + '"]') || {}).content || '';
    const API = meta('tickabo-api');
    const CODE = meta('tickabo-code');
    const S = { token: null };

    function banner(text, kind) {
        const b = $('banner');
        b.textContent = text || '';
        b.className = 'banner ' + (kind || '');
        b.hidden = !text;
    }

    function showLogin(msg) {
        S.token = null;
        $('view-ticket').hidden = true;
        $('view-login').hidden = false;
        $('logoutBtn').hidden = true;
        if (window.TickaboPanelNav) window.TickaboPanelNav.hide(); // Phase 3.6: the nav goes with the sign-in
        if (msg) banner(msg, 'warn');
    }

    async function loadTicket() {
        let res;
        try {
            res = await fetch(API + '/tickets/' + encodeURIComponent(CODE) + '/view', {
                headers: { Accept: 'text/html', Authorization: 'Bearer ' + S.token },
                credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
            });
        } catch (err) {
            banner('Could not reach Tickabo. Check your connection and try again.', 'bad');
            return;
        }
        if (res.status === 401) { TickaboSession.expired(S.token); showLogin(TickaboSession.refusal(401)); return; }
        if (res.status === 404) { banner('This ticket was not found on your account.', 'bad'); return; }
        if (!res.ok) { banner('Something went wrong (' + res.status + ').', 'bad'); return; }
        $('ticketFrame').srcdoc = await res.text();
        $('view-login').hidden = true;
        $('view-ticket').hidden = false;
        $('logoutBtn').hidden = false;
        // Phase 3.6 (OD-037): reveal the customer nav that is already in this page.
        if (window.TickaboPanelNav) window.TickaboPanelNav.show(S.token, logout);
        banner('');
    }

    async function enter(token) {
        S.token = token;
        await loadTicket();
    }

    $('loginForm').addEventListener('submit', async (e) => {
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
        let data = {};
        try { data = await res.json(); } catch (err) { /* empty */ }
        if (!res.ok || !data.token) { banner('Invalid credentials.', 'bad'); return; }
        $('loginPassword').value = '';
        const s = await TickaboSession.adopt(data);
        // 404: signed in, but this ticket is not on this account (the server says nothing more).
        if (s.status === 404) { showLogin(''); banner('This ticket was not found on your account.', 'bad'); return; }
        if (s.status !== 200) { showLogin(TickaboSession.refusal(s.status)); return; }
        await enter(s.token);
    });

    // Phase 3.6 / PATCH-13: same sign-out as every panel: revoke the token on the server (best effort), forget it
    // here and in the other tabs, and go back to this page's sign-in form.
    async function logout() {
        S.token = null;
        await TickaboSession.signOut();
        showLogin('');
    }

    $('logoutBtn').addEventListener('click', logout);
    TickaboSession.start(enter, (msg) => {
        if (msg === TickaboSession.refusal(404)) { showLogin(''); banner('This ticket was not found on your account.', 'bad'); return; }
        showLogin(msg);
    });
})();
