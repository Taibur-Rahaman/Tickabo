/* Tickabo post-purchase page (Brief J). Plain JS, no libraries, no build step.
   The browser that placed a guest order kept the order's checkout token in sessionStorage (guest.js). This page
   sends it in a POST body to /api/checkout/orders/{code}/tickets and shows each ticket with a direct PDF download
   (signed, short-lived links) and one ZIP for several tickets. No order-code entry and no email check.
   While the payment is still being confirmed it asks again every few seconds. The token never goes in a URL. */
(function () {
    'use strict';

    var STORE = 'tickabo.checkout.';
    var POLL_MS = 4000, POLL_MAX = 45; // about three minutes of "payment being confirmed"

    /* Brief K: same DOM-ready guard as guest.js — never depend on `defer` surviving the host/CDN. */
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { start(); });
        return;
    }
    start();

    function start() {
    var panel = document.getElementById('oc-panel');
    if (!panel) { return; }
    var api = panel.getAttribute('data-api'), code = panel.getAttribute('data-code');
    var title = document.getElementById('oc-title'), text = document.getElementById('oc-text');
    var eventLine = document.getElementById('oc-event'), list = document.getElementById('oc-tickets');
    var all = document.getElementById('oc-all'), zip = document.getElementById('oc-zip');
    var note = document.getElementById('oc-note'), alertBox = document.getElementById('oc-alert');
    var polls = 0;

    function show(el, value) { if (value !== undefined) { el.textContent = value; } el.hidden = false; }
    function hide(el) { el.hidden = true; }

    function token() {
        try { return sessionStorage.getItem(STORE + code) || ''; } catch (e) { return ''; }
    }

    var STATUS_TEXT = {
        consumed: 'Already used at the gate', refunded: 'Refunded', cancelled: 'Cancelled', revoked: 'Cancelled'
    };

    function noAccess() {
        title.textContent = 'Your tickets are in your email';
        text.textContent = 'This browser did not place order ' + code + ', so it cannot show the downloads here. '
            + 'The ticket email has every ticket attached as a PDF.';
        hide(list); hide(all); hide(note);
    }

    function when(iso, tz) {
        try {
            return new Intl.DateTimeFormat('en-GB', { timeZone: tz || 'Asia/Dhaka', weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' }).format(new Date(iso));
        } catch (e) { return ''; }
    }

    function link(cls, href, label, download) {
        var a = document.createElement('a');
        a.className = cls; a.href = href; a.rel = 'noopener'; a.textContent = label;
        if (download) { a.setAttribute('download', ''); }
        return a;
    }

    function renderTickets(tickets) {
        list.textContent = '';
        tickets.forEach(function (t) {
            var li = document.createElement('li'), info = document.createElement('div');
            var c = document.createElement('span'), type = document.createElement('span');
            info.className = 'co-ticket-info'; c.className = 'co-ticket-code'; type.className = 'co-ticket-type';
            c.textContent = t.public_code; type.textContent = t.ticket_type;
            info.appendChild(c); info.appendChild(type); li.appendChild(info);
            if (t.pdf_url) {
                li.appendChild(link('btn btn--buy', t.pdf_url, 'Download ticket PDF', true));
            } else {
                var s = document.createElement('span');
                s.className = 'co-ticket-type'; s.textContent = STATUS_TEXT[t.status] || 'Not available';
                li.appendChild(s);
            }
            list.appendChild(li);
        });
        list.hidden = tickets.length === 0;
    }

    function render(order) {
        if (order.event) {
            show(eventLine, [order.event.title, when(order.event.starts_at, order.event.timezone), order.event.venue].filter(Boolean).join(' · '));
        }
        if (order.status === 'paid') {
            var usable = (order.tickets || []).filter(function (t) { return t.pdf_url; }).length;
            title.textContent = usable === 1 ? 'Your ticket is ready' : 'Your tickets are ready';
            text.textContent = usable
                ? 'Download ' + (usable === 1 ? 'your ticket' : 'each ticket') + ' now. Show the QR code at the gate: each QR admits one person, once. Don\u2019t share it.'
                : 'This order has no ticket left to download.';
            renderTickets(order.tickets || []);
            if (order.zip_url) { zip.href = order.zip_url; show(all); } else { hide(all); }
            show(note, 'The same PDFs are attached to your ticket email. These download buttons work for a while; reopen this page for fresh ones.');
            return;
        }
        hide(list); hide(all); hide(note);
        if (order.status === 'pending_payment') {
            title.textContent = 'Confirming your payment';
            text.textContent = 'Your tickets appear here as soon as the payment is confirmed. Keep this page open.';
            if (polls < POLL_MAX) { polls++; window.setTimeout(load, POLL_MS); return; }
            text.textContent = 'The payment has not been confirmed yet. Don\u2019t pay again: reload this page in a few minutes, or watch for the ticket email.';
            return;
        }
        if (order.status === 'payment_review' || panel.getAttribute('data-payment') === 'review') {
            title.textContent = 'Your payment is being checked';
            text.textContent = 'The payment is being reviewed by hand. Don\u2019t pay again. Your tickets arrive by email once it is approved.';
            return;
        }
        var other = {
            payment_failed: 'The payment did not go through, so no ticket was issued.',
            expired: 'The order expired before the payment arrived, so no ticket was issued.',
            cancelled: 'This order was cancelled.',
            refunded: 'This order was refunded; its tickets no longer work.'
        };
        title.textContent = 'No tickets for this order';
        text.textContent = other[order.status] || ('Order status: ' + order.status);
    }

    function load() {
        var t = token();
        if (!t) { noAccess(); return; }
        fetch(api + '/checkout/orders/' + encodeURIComponent(code) + '/tickets', {
            method: 'POST', credentials: 'omit', cache: 'no-store',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify({ token: t })
        }).then(function (res) {
            return res.json().catch(function () { return {}; }).then(function (json) { return { status: res.status, json: json }; });
        }).then(function (res) {
            hide(alertBox);
            if (res.status === 200 && res.json.data) { render(res.json.data); return; }
            if (res.status === 404) { noAccess(); return; }
            if (res.status === 429) { show(alertBox, 'Too many requests. Wait a minute and reload this page.'); return; }
            show(alertBox, 'Something went wrong. Reload this page to try again.');
        }).catch(function () {
            show(alertBox, 'No connection. Check the internet and reload this page.');
        });
    }

    load();
    }
})();
