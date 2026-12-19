/* Tickabo unified login (Brief K, owner add-on 2026-12-19). Vanilla JS, no build step, no inline script (CSP).
 * One form for customer, organizer and admin: POST /api/auth/login with portal "unified"; the server detects
 * the role, issues a token for the highest portal the account may enter, and names where to land (`home`)
 * plus every portal the account may enter (`portals`). This page seeds the other portals' sign-ins through
 * POST /api/auth/portal (role re-checked server-side) so the panels and Studio share the one sign-in and
 * never ask again. No panel address is written in this file: destinations come from the server answer, or
 * are built from the portal name of an already-stored sign-in. */
(function () {
    'use strict';
    const API = (document.querySelector('meta[name="tickabo-api"]') || {}).content || '/api';
    const $ = (id) => document.getElementById(id);

    function say(text, kind) {
        const m = $('loginMsg');
        m.textContent = text || '';
        m.className = 'tk-login-msg' + (kind ? ' is-' + kind : '');
        // Inline red errors: a refused sign-in marks both fields until the next try.
        const bad = kind === 'bad';
        ['loginEmail', 'loginPassword'].forEach((id) => {
            $(id).classList.toggle('is-invalid', bad);
            if (bad) $(id).setAttribute('aria-invalid', 'true'); else $(id).removeAttribute('aria-invalid');
        });
    }

    function busy(on) {
        const btn = $('loginSubmit');
        btn.disabled = on;
        btn.classList.toggle('is-loading', on);
        btn.setAttribute('aria-busy', on ? 'true' : 'false');
    }

    /** A ?next= the old sign-in pages carried over: a local panel path only, never an open redirect. */
    function safeNext() {
        const next = new URLSearchParams(location.search).get('next') || '';
        const seg = next.split('/')[1] || '';
        if (!next.startsWith('/') || next.startsWith('//') || next.includes('..') || next.includes('\\')) return null;
        return ['admin', 'organizer', 'account', 'refund-requests', 'payout-requests'].includes(seg) && /^\/[A-Za-z0-9/_.\-]+$/.test(next) ? next : null;
    }

    /** Where an already-stored sign-in continues (built from the portal name; no address in this file). */
    function homeFor(portal) {
        return portal === 'customer' ? '/account' : '/' + portal;
    }

    async function seedOtherPortals(data) {
        const others = (data.portals || []).filter((p) => p !== data.portal);
        for (const portal of others) {
            try {
                const res = await fetch(API + '/auth/portal', {
                    method: 'POST', credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: 'Bearer ' + data.token },
                    body: JSON.stringify({ portal, token_name: 'unified-login' }),
                });
                if (res.ok) await window.TickaboSession.adopt(await res.json(), { mount: false });
            } catch (e) { /* that panel will ask on its own; the main sign-in still stands */ }
        }
    }

    async function submit(ev) {
        ev.preventDefault();
        const email = $('loginEmail').value.trim();
        const password = $('loginPassword').value;
        $('loginPassword').value = '';
        if (!email || !password) return say('Enter your email and password.', 'bad');
        busy(true);
        say('Signing in…');
        let res;
        let data = {};
        try {
            res = await fetch(API + '/auth/login', {
                method: 'POST', credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({ email, password, portal: 'unified', token_name: 'unified-login' }),
            });
            try { data = await res.json(); } catch (e) { data = {}; }
        } catch (e) {
            busy(false);
            return say('No connection. Check the network and try again.', 'bad');
        }
        busy(false);
        if (res.status === 429) return say('Too many tries. Wait a minute and try again.', 'bad');
        if (res.status !== 200 || !data.token) return say('Wrong email or password.', 'bad');
        await window.TickaboSession.adopt(data, { mount: false });
        await seedOtherPortals(data);
        say('Signed in. Opening your panel…', 'good');
        const next = safeNext();
        if (next) return location.assign(next);
        if (typeof data.home === 'string' && /^\/[a-z]+$/.test(data.home)) location.assign(data.home);
    }

    document.addEventListener('DOMContentLoaded', async () => {
        $('loginForm').addEventListener('submit', submit);
        $('showPasswordBtn').addEventListener('click', () => {
            const input = $('loginPassword');
            const show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            $('showPasswordBtn').setAttribute('aria-pressed', show ? 'true' : 'false');
            $('showPasswordBtn').setAttribute('aria-label', show ? 'Hide password' : 'Show password');
            input.focus();
        });
        // Already signed in on this browser: offer Continue instead of asking again.
        const stored = window.TickaboSession ? await window.TickaboSession.storedSignIn() : null;
        if (stored && stored.portal) {
            $('signedInText').textContent = 'You are already signed in on this browser.';
            $('signedInBox').hidden = false;
            $('loginForm').hidden = true;
            $('continueBtn').addEventListener('click', () => location.assign(safeNext() || homeFor(stored.portal)));
            $('switchAccountBtn').addEventListener('click', () => {
                $('signedInBox').hidden = true;
                $('loginForm').hidden = false;
                $('loginEmail').focus();
            });
        } else {
            $('loginEmail').focus();
        }
    });
})();
