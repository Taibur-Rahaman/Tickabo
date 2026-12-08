/* Tickabo "Admin / Organizer Login" (Brief E §4–§5). Vanilla JS, no build step, no inline script (CSP).
 * Each side posts POST /api/auth/login with its own portal. The server checks the account's role for that portal:
 * an account without it gets 403 and no token. On success the token joins that portal's stored sign-in
 * (/panel-assets/session.js) and the browser goes to the start page the server named in the answer (`home`), so
 * this page and this file carry no panel address. */
(function () {
    'use strict';
    const API = (document.querySelector('meta[name="tickabo-api"]') || {}).content || '/api';

    function say(form, text, kind) {
        const m = form.querySelector('[data-msg]');
        m.textContent = text || '';
        m.className = 'tk-form-msg small' + (kind ? ' is-' + kind : '');
    }

    async function submit(ev) {
        ev.preventDefault();
        const form = ev.currentTarget;
        const portal = form.dataset.portal;
        const btn = form.querySelector('button[type="submit"]');
        const email = form.email.value.trim();
        const password = form.password.value;
        form.password.value = '';
        btn.disabled = true;
        say(form, 'Signing in…');
        let res;
        let data = {};
        try {
            res = await fetch(API + '/auth/login', {
                method: 'POST', credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({ email, password, portal, token_name: portal + '-login' }),
            });
            try { data = await res.json(); } catch (e) { data = {}; }
        } catch (e) {
            btn.disabled = false;
            return say(form, 'No connection. Check the network and try again.', 'bad');
        }
        btn.disabled = false;
        if (res.status === 429) return say(form, 'Too many tries. Wait a minute and try again.', 'bad');
        if (res.status === 403) return say(form, data.message || 'This account cannot sign in here.', 'bad');
        if (res.status !== 200 || !data.token) return say(form, 'Wrong email or password.', 'bad');
        await window.TickaboSession.adopt(data); // stored for this portal only
        say(form, 'Signed in. Opening your panel…', 'good');
        if (typeof data.home === 'string' && /^\/[a-z]+$/.test(data.home)) location.assign(data.home);
    }

    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('form[data-portal]').forEach((f) => f.addEventListener('submit', submit));
        const picked = document.querySelector('.tk-side.is-picked input[name="email"]');
        if (picked) picked.focus();
    });
})();
