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

    /* Brief M login switch: User | Organizer | Admin | Staff over ONE form. The switch
     * only changes which login this is; the server refuses a correct password on the
     * wrong tab. ?tab=organizer|admin|staff|user picks the starting tab. */
    const TABS = ['user', 'organizer', 'admin', 'staff'];
    let activeTab = 'user';
    const bn = () => ($('loginForm').dataset.locale === 'bn');
    const COPY = {
        user: { title: ['Welcome back.', 'আবার স্বাগতম।'], lead: ['Sign in to continue to Tickabo.', 'Tickabo-তে চালিয়ে যেতে সাইন ইন করুন।'], submit: ['Sign in', 'সাইন ইন করুন'] },
        organizer: { title: ['Organizer login', 'আয়োজক লগইন'], lead: ['Sign in to your organizer dashboard.', 'আপনার আয়োজক ড্যাশবোর্ডে সাইন ইন করুন।'], submit: ['Sign in as Organizer', 'আয়োজক হিসেবে সাইন ইন করুন'] },
        admin: { title: ['Admin login', 'অ্যাডমিন লগইন'], lead: ['Sign in to the Tickabo admin panel.', 'Tickabo অ্যাডমিন প্যানেলে সাইন ইন করুন।'], submit: ['Sign in as Admin', 'অ্যাডমিন হিসেবে সাইন ইন করুন'] },
        staff: { title: ['Staff login', 'স্টাফ লগইন'], lead: ['Sign in to open the gate scanner.', 'গেট স্ক্যানার খুলতে সাইন ইন করুন।'], submit: ['Sign in as Staff', 'স্টাফ হিসেবে সাইন ইন করুন'] },
    };
    function setTab(tab, focus) {
        if (!TABS.includes(tab)) tab = 'user';
        activeTab = tab;
        $('loginTabs').dataset.active = tab;
        document.querySelectorAll('[data-login-tab]').forEach((btn) => {
            const on = btn.dataset.loginTab === tab;
            btn.setAttribute('aria-selected', on ? 'true' : 'false');
            btn.tabIndex = on ? 0 : -1;
            if (on && focus) btn.focus();
        });
        const i = bn() ? 1 : 0;
        $('loginTitle').textContent = COPY[tab].title[i];
        $('loginLead').textContent = COPY[tab].lead[i];
        document.querySelector('.tk-login-submit-text').textContent = COPY[tab].submit[i];
        $('footSignup').hidden = tab !== 'user';
        $('footApply').hidden = tab !== 'organizer';
        say('');
        const url = new URL(location.href);
        if (tab === 'user') url.searchParams.delete('tab'); else url.searchParams.set('tab', tab);
        history.replaceState(null, '', url);
    }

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
        return ['admin', 'organizer', 'account', 'scanner', 'refund-requests', 'payout-requests'].includes(seg) && /^\/[A-Za-z0-9/_.\-]+$/.test(next) ? next : null;
    }

    /** Where an already-stored sign-in continues (built from the portal name; no address in this file). */
    /** Which portal a ?next= panel needs, or null when any sign-in may open it. */
    function portalForNext(next) {
        const seg = (next || '').split('/')[1] || '';
        return { admin: 'admin', organizer: 'organizer', scanner: 'staff' }[seg] || null;
    }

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
                body: JSON.stringify({ email, password, portal: activeTab, token_name: 'login-' + activeTab }),
            });
            try { data = await res.json(); } catch (e) { data = {}; }
        } catch (e) {
            busy(false);
            return say('No connection. Check the network and try again.', 'bad');
        }
        busy(false);
        if (res.status === 429) return say('Too many tries. Wait a minute and try again.', 'bad');
        // Wrong tab / frozen staff: the server says plainly what to do; no session was made.
        if (res.status === 403 && data.message) return say(data.message, 'bad');
        if (res.status !== 200 || !data.token) return say('Wrong email or password.', 'bad');
        await window.TickaboSession.adopt(data, { mount: false });
        // Brief M2: non-sensitive flag so the server serves the scanner shell
        // only after a completed staff sign-in (shell holds no data; the app
        // itself still needs the staff bearer <redacted>).
        if (activeTab === 'staff') document.cookie = 'tickabo_staff_shell=1; Path=/scanner; Max-Age=2592000; SameSite=Lax';
        await seedOtherPortals(data);
        say('Signed in. Opening your panel…', 'good');
        const next = safeNext();
        // Brief N2 D: never send a session to a panel its portal cannot open (loop).
        if (next && portalForNext(next) === data.portal) return location.assign(next);
        if (typeof data.home === 'string' && /^\/[a-z]+$/.test(data.home)) location.assign(data.home);
    }

    document.addEventListener('DOMContentLoaded', async () => {
        $('loginForm').addEventListener('submit', submit);
        document.querySelectorAll('[data-login-tab]').forEach((btn) => {
            btn.addEventListener('click', () => setTab(btn.dataset.loginTab));
            btn.addEventListener('keydown', (ev) => {
                const i = TABS.indexOf(activeTab);
                if (ev.key === 'ArrowRight') setTab(TABS[(i + 1) % TABS.length], true);
                if (ev.key === 'ArrowLeft') setTab(TABS[(i + TABS.length - 1) % TABS.length], true);
            });
        });
        // Swipe left/right on the switch (or the form) moves between tabs.
        let touchX = null;
        const swipeZone = $('loginTabs');
        swipeZone.addEventListener('touchstart', (ev) => { touchX = ev.touches[0].clientX; }, { passive: true });
        swipeZone.addEventListener('touchend', (ev) => {
            if (touchX === null) return;
            const dx = ev.changedTouches[0].clientX - touchX;
            touchX = null;
            if (Math.abs(dx) < 40) return;
            const i = TABS.indexOf(activeTab);
            setTab(TABS[dx < 0 ? Math.min(i + 1, TABS.length - 1) : Math.max(i - 1, 0)]);
        }, { passive: true });
        setTab(new URLSearchParams(location.search).get('tab') || 'user');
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
            // Brief N2 D: signed in as one role, ?next= needs another (e.g. organizer
            // session, admin page). Continue to that next would bounce straight back here.
            // Say so plainly, preselect the needed tab, keep the form open to switch.
            const needed = portalForNext(safeNext());
            const mismatch = needed && needed !== stored.portal;
            const label = (p) => ({ admin: 'Admin', organizer: 'Organizer', staff: 'Staff', customer: 'User' }[p] || p);
            $('signedInText').textContent = mismatch
                ? 'You are signed in as ' + label(stored.portal) + ', but that page needs an ' + label(needed) + ' account. Sign in on the ' + label(needed) + ' tab below, or continue to your ' + label(stored.portal) + ' panel.'
                : 'You are already signed in on this browser.';
            if (mismatch) setTab(needed === 'customer' ? 'user' : needed);
            $('signedInBox').hidden = false;
            $('loginForm').hidden = !mismatch;
            $('continueBtn').addEventListener('click', () => {
                if (stored.portal === 'staff') document.cookie = 'tickabo_staff_shell=1; Path=/scanner; Max-Age=2592000; SameSite=Lax';
                location.assign(mismatch ? homeFor(stored.portal) : (safeNext() || homeFor(stored.portal)));
            });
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
