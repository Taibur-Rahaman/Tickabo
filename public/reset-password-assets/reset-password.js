/* Tickabo reset-password page (Task 23). Vanilla JS, no build step.
 * The token is read from the query string at submit time only; it is never stored, never logged,
 * and never placed in any other URL. The reset itself is the existing POST /api/auth/password/reset.
 */
(function () {
    'use strict';
    const $ = (id) => document.getElementById(id);
    const meta = (n) => (document.querySelector('meta[name="' + n + '"]') || {}).content || '';
    const API = meta('tickabo-api');

    function banner(text, kind) {
        const b = $('banner');
        if (!b) return;
        b.textContent = text || '';
        b.className = 'banner ' + (kind || '');
        b.hidden = !text;
    }

    const form = $('resetForm');
    // Brief F point 11: the bare-link state has its own form — email + "send a new reset link"
    // (the standard forgot-password flow) — so the page is never a dead end.
    const forgot = $('forgotForm');
    if (forgot) {
        forgot.addEventListener('submit', async (e) => {
            e.preventDefault();
            banner('');
            const email = $('forgotEmail').value.trim();
            let res;
            try {
                res = await fetch(API + '/auth/password/forgot', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                    body: JSON.stringify({ email: email }),
                    credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
                });
            } catch (err) {
                banner('Could not reach Tickabo. Check your connection and try again.', 'bad');
                return;
            }
            let data = {};
            try { data = await res.json(); } catch (err) { /* empty */ }
            if (res.ok) {
                $('view-error').hidden = true;
                $('doneText').textContent = (data && data.message) || 'If an account exists for that email, a password reset link has been sent.';
                $('view-done').hidden = false;
                return;
            }
            banner((data && data.message) || 'Could not send a reset link. Check the email and try again.', 'bad');
        });
        return;
    }
    if (!form) return; // neither state: nothing to wire
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        banner('');
        const email = $('resetEmail').value.trim();
        const password = $('resetPassword').value;
        if (password !== $('resetConfirm').value) {
            banner('The two passwords do not match.', 'warn');
            return;
        }
        const token = new URLSearchParams(window.location.search).get('token') || '';
        let res;
        try {
            res = await fetch(API + '/auth/password/reset', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({ email: email, token: token, password: password }),
                credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
            });
        } catch (err) {
            banner('Could not reach Tickabo. Check your connection and try again.', 'bad');
            return;
        }
        let data = {};
        try { data = await res.json(); } catch (err) { /* empty */ }
        if (res.ok) {
            $('view-form').hidden = true;
            // No sign-in page exists in the repo yet, so this is plain text by design (Task 23).
            $('doneText').textContent = (data && data.message) || 'Password has been reset. Please sign in.';
            $('view-done').hidden = false;
            return;
        }
        banner((data && data.message) || 'This password reset link is invalid or has expired.', res.status === 422 ? 'warn' : 'bad');
    });
})();
