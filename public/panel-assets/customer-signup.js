/* Tickabo customer sign-up (Brief L Lane A, HP-01/AC-01/OL-01). Vanilla JS, no build step,
 * no inline script (CSP). Posts name/email/phone/password plus customer_signup to
 * POST /api/auth/register: the server creates a Customer only — no organizer application
 * (that stays at /organizers) and no role grant. Phone is mandatory (owner rule) and is
 * checked here only to save a round trip; the server normalizes and decides. On 201 the
 * customer token in the reply is adopted through session.js (encrypted IndexedDB, never
 * Web Storage or a URL) and the new customer lands on /account, or a safe local ?next=.
 * Every word the visitor reads lives in the page markup (data attributes). */
(function () {
    'use strict';
    const API = (document.querySelector('meta[name="tickabo-api"]') || {}).content || '/api';
    const $ = (id) => document.getElementById(id);
    const form = $('signupForm');
    if (!form) return;
    const copy = form.dataset;
    const inputs = { name: $('signupName'), email: $('signupEmail'), phone: $('signupPhone'), password: $('signupPassword') };

    function say(text, kind) {
        const m = $('signupMsg');
        m.textContent = text || '';
        m.className = 'tk-login-msg' + (kind ? ' is-' + kind : '');
    }
    function fieldError(field, message) {
        const note = form.querySelector('[data-error-for="' + field + '"]');
        note.textContent = message;
        note.hidden = false;
        inputs[field].classList.add('is-invalid');
        inputs[field].setAttribute('aria-invalid', 'true');
    }
    function clearErrors() {
        say('');
        Object.keys(inputs).forEach((field) => {
            const note = form.querySelector('[data-error-for="' + field + '"]');
            note.hidden = true;
            note.textContent = '';
            inputs[field].classList.remove('is-invalid');
            inputs[field].removeAttribute('aria-invalid');
        });
    }
    function busy(on) {
        const btn = $('signupSubmit');
        btn.disabled = on;
        btn.classList.toggle('is-loading', on);
        btn.setAttribute('aria-busy', on ? 'true' : 'false');
    }
    /** A ?next= carried over from a customer page: a local path only, never an open redirect. */
    function safeNext() {
        const next = new URLSearchParams(location.search).get('next') || '';
        const seg = next.split('/')[1] || '';
        if (!next.startsWith('/') || next.startsWith('//') || next.includes('..') || next.includes('\\')) return null;
        return ['account', 'events', 'tickets', 'refund-request'].includes(seg) && /^\/[A-Za-z0-9/_\-.]+$/.test(next) ? next : null;
    }
    // Same Bangladeshi mobile rule as the server (BdMobile): +880…, 880… and 01712-345678
    // all count; anything else is refused here and again server-side.
    function phoneLooksValid(value) {
        const digits = value.replace(/[^0-9+]/g, '').replace(/^\+?88/, '');
        return /^01[3-9]\d{8}$/.test(digits);
    }
    // The server's password rule (12+ characters, upper and lower case, a number).
    function passwordLooksValid(value) {
        if (Array.from(value).length < 12) return false;
        try {
            return new RegExp('\\p{Ll}', 'u').test(value) && new RegExp('\\p{Lu}', 'u').test(value) && new RegExp('\\p{N}', 'u').test(value);
        } catch (e) {
            return true;
        }
    }
    function localProblems(data) {
        const problems = [];
        const nameLength = Array.from(data.name).length;
        if (nameLength < 2 || nameLength > 100) problems.push(['name', copy.msgName]);
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(data.email)) problems.push(['email', copy.msgEmail]);
        if (!phoneLooksValid(data.phone)) problems.push(['phone', copy.msgPhone]);
        if (!passwordLooksValid(data.password)) problems.push(['password', copy.msgPassword]);
        return problems;
    }
    function serverProblems(errors) {
        const problems = [];
        if (errors.name) problems.push(['name', copy.msgName]);
        if (errors.email) problems.push(['email', copy.msgEmail]);
        if (errors.phone) problems.push(['phone', copy.msgPhone]);
        if (errors.password) {
            const leaked = errors.password.join(' ').indexOf('data leak') !== -1;
            problems.push(['password', leaked ? copy.msgPasswordLeaked : copy.msgPassword]);
        }
        return problems;
    }

    async function submit(ev) {
        ev.preventDefault();
        clearErrors();
        const data = {
            name: inputs.name.value.trim(),
            email: inputs.email.value.trim(),
            phone: inputs.phone.value.trim(),
            password: inputs.password.value,
            customer_signup: true,
        };
        const problems = localProblems(data);
        if (problems.length) {
            problems.forEach((p) => fieldError(p[0], p[1]));
            inputs[problems[0][0]].focus();
            return;
        }
        busy(true);
        say(copy.msgCreating);
        let res;
        let json = {};
        try {
            res = await fetch(API + '/auth/register', {
                method: 'POST', credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify(data),
            });
            try { json = await res.json(); } catch (e) { json = {}; }
        } catch (e) {
            busy(false);
            return say(copy.msgNetwork, 'bad');
        }
        inputs.password.value = '';
        if (res.status === 201 && json.token) {
            // Signed in straight away: adopt the customer token, then land on the account.
            if (window.TickaboSession) await window.TickaboSession.adopt(json, { mount: false });
            say(copy.msgDone, 'good');
            return location.assign(safeNext() || '/account');
        }
        busy(false);
        if (res.status === 422 && json.errors) {
            const fields = serverProblems(json.errors);
            if (fields.length) {
                fields.forEach((p) => fieldError(p[0], p[1]));
                inputs[fields[0][0]].focus();
                return;
            }
        }
        // A 422 without field errors is a duplicate email: name it inline on the email
        // field, in the page's language, with the sign-in next step in the summary.
        if (res.status === 422) {
            fieldError('email', copy.msgDuplicate);
            say(copy.msgDuplicate, 'bad');
            inputs.email.focus();
            return;
        }
        if (res.status === 429) return say(copy.msgThrottled, 'bad');
        say(copy.msgServer, 'bad');
    }

    document.addEventListener('DOMContentLoaded', () => {
        form.addEventListener('submit', submit);
        $('showPasswordBtn').addEventListener('click', () => {
            const input = inputs.password;
            const show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            $('showPasswordBtn').setAttribute('aria-pressed', show ? 'true' : 'false');
            $('showPasswordBtn').setAttribute('aria-label', show ? copy.hideLabel : copy.showLabel);
            input.focus();
        });
        inputs.name.focus();
    });
})();
