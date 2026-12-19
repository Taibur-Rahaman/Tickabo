/* Tickabo refund-request page (Task 26). Vanilla JS, no build step.
 * Posts the form to POST /api/refund-requests. A request is only a Pending record — no money moves here.
 */
(function () {
    'use strict';
    const $ = (id) => document.getElementById(id);
    const meta = (n) => (document.querySelector('meta[name="' + n + '"]') || {}).content || '';
    const API = meta('tickabo-api');

    function banner(text, kind) {
        const b = $('banner');
        b.textContent = text || '';
        b.className = 'banner ' + (kind || '');
        b.hidden = !text;
    }

    function firstError(data) {
        if (data && data.message) return data.message;
        if (data && data.errors) {
            const k = Object.keys(data.errors)[0];
            if (k && data.errors[k] && data.errors[k][0]) return data.errors[k][0];
        }
        return 'Check the form and try again.';
    }

    const form = $('refundForm');
    if (!form) return;
    // Brief L (TE-03): account/ticket refund links arrive as /refund-request?order=OR-…;
    // prefill only a well-shaped order code, never arbitrary query text.
    const prefill = new URLSearchParams(location.search).get('order') || '';
    if (/^OR-[A-Z0-9]{10}$/.test(prefill)) $('fOrder').value = prefill;
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        banner('');
        let res;
        try {
            res = await fetch(API + '/refund-requests', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({
                    order_code: $('fOrder').value.trim(),
                    name: $('fName').value.trim(),
                    mobile: $('fMobile').value.trim(),
                    event: $('fEvent').value.trim(),
                    ticket_price: $('fPrice').value.trim(),
                    bkash_trxid: $('fTrxid').value.trim(),
                    reason: $('fReason').value.trim(),
                }),
                credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
            });
        } catch (err) {
            banner('Could not reach Tickabo. Check your connection and try again.', 'bad');
            return;
        }
        let data = {};
        try { data = await res.json(); } catch (err) { /* empty */ }
        if (res.ok || res.status === 200) {
            $('view-form').hidden = true;
            $('doneText').textContent = (data.data && data.data.message) || 'Refund request received. Status: Pending.';
            $('view-done').hidden = false;
            return;
        }
        banner(firstError(data), res.status === 422 ? 'warn' : 'bad');
    });
})();
