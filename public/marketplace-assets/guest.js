/* Tickabo guest checkout and ticket lookup (Task 28, OD-035). Plain JS, no libraries, no build step.
   1. Checkout (#co-form): quantity steppers, live total, POST /api/guest/orders, then the payment redirect.
   2. Lookup (#lk-form): order code + email, POST /api/guest/orders/lookup, ticket list with PDF links.
   The server is the authority on prices, stock, limits and totals; this file only shows them and reports errors.
   The buyer's name, phone and email live in the form fields and the request body only: never in a URL or in storage.
   Brief J: the order's checkout token (not personal data) is kept in sessionStorage for the post-purchase page. */
(function () {
    'use strict';

    /* Brief K lane 5: messages follow the page language (<html lang>, English by default,
       বাংলা after the switch) instead of always rendering Bengali on an English page. */
    var BN = document.documentElement.lang === 'bn';
    function t(en, bnText) { return BN ? bnText : en; }

    var DIGITS = ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'];
    var LAST_ORDER = 'tickabo.guest.lastOrder'; // the public order code only, to prefill the lookup page

    function bn(value) { return BN ? String(value).replace(/[0-9]/g, function (d) { return DIGITS[+d]; }) : String(value); }

    /* Same output as App\Modules\Marketplace\Support\Bangla::taka (Bangladeshi grouping, paisa only when present). */
    function taka(minor) {
        var whole = String(Math.floor(minor / 100)), paisa = minor % 100;
        if (whole.length > 3) { whole = whole.slice(0, -3).replace(/\B(?=(\d{2})+$)/g, ',') + ',' + whole.slice(-3); }
        if (paisa > 0) { whole += '.' + (paisa < 10 ? '0' : '') + paisa; }
        return '৳' + bn(whole);
    }

    function show(el, text) { if (text !== undefined) { el.textContent = text; } el.hidden = false; }
    function hide(el) { el.hidden = true; }

    function post(url, body, headers) {
        var all = { 'Content-Type': 'application/json', 'Accept': 'application/json' };
        Object.keys(headers || {}).forEach(function (k) { all[k] = headers[k]; });
        return fetch(url, { method: 'POST', headers: all, body: JSON.stringify(body), credentials: 'omit', cache: 'no-store' })
            .then(function (res) {
                return res.json().catch(function () { return {}; }).then(function (json) { return { status: res.status, json: json }; });
            });
    }

    function newKey() {
        if (window.crypto && crypto.randomUUID) { return crypto.randomUUID(); }
        var bytes = new Uint8Array(16), out = '';
        (window.crypto || window.msCrypto).getRandomValues(bytes);
        for (var i = 0; i < bytes.length; i++) { out += (bytes[i] < 16 ? '0' : '') + bytes[i].toString(16); }
        return out;
    }

    function remember(code) { try { localStorage.setItem(LAST_ORDER, code); } catch (e) { /* private mode: the code is on screen anyway */ } }
    function recall() { try { return localStorage.getItem(LAST_ORDER) || ''; } catch (e) { return ''; } }
    /* Brief J: read back by complete.js on /orders/{code}/complete. This tab only; gone when the tab closes. */
    function keepToken(code, token) { if (!token) { return; } try { sessionStorage.setItem('tickabo.checkout.' + code, token); } catch (e) { /* private mode: the ticket email has the PDFs */ } }

    function clearErrors(form, alertBox) {
        hide(alertBox); alertBox.textContent = '';
        form.querySelectorAll('[data-error]').forEach(function (el) { hide(el); el.textContent = ''; });
        form.querySelectorAll('[aria-invalid]').forEach(function (el) { el.removeAttribute('aria-invalid'); });
    }

    function fieldError(form, key, text) {
        var slot = form.querySelector('[data-error="' + key + '"]');
        if (!slot) { return false; }
        show(slot, text);
        var input = slot.parentNode.querySelector('input');
        if (input) { input.setAttribute('aria-invalid', 'true'); }
        return true;
    }

    var TICKET_STATUS = BN
        ? { consumed: 'ব্যবহার হয়ে গেছে', refunded: 'টাকা ফেরত দেওয়া হয়েছে', cancelled: 'বাতিল', revoked: 'বাতিল' }
        : { consumed: 'Used', refunded: 'Refunded', cancelled: 'Cancelled', revoked: 'Cancelled' };

    /* One row per ticket: public code, ticket type, and a PDF link when the server issued one. Text only via textContent. */
    function renderTickets(list, tickets) {
        list.textContent = '';
        tickets.forEach(function (t) {
            var li = document.createElement('li'), info = document.createElement('div');
            var code = document.createElement('span'), type = document.createElement('span');
            info.className = 'co-ticket-info'; code.className = 'co-ticket-code'; type.className = 'co-ticket-type';
            code.textContent = t.public_code; type.textContent = t.ticket_type;
            info.appendChild(code); info.appendChild(type); li.appendChild(info);
            if (t.pdf_url) {
                var a = document.createElement('a');
                a.className = 'btn btn--buy'; a.href = t.pdf_url; a.rel = 'noopener'; a.textContent = t('Download ticket PDF', 'PDF টিকিট নামান');
                li.appendChild(a);
            } else if (TICKET_STATUS[t.status]) {
                var note = document.createElement('span');
                note.className = 'co-ticket-type'; note.textContent = TICKET_STATUS[t.status];
                li.appendChild(note);
            }
            list.appendChild(li);
        });
        list.hidden = tickets.length === 0;
    }

    /* ---------- 1. Checkout ---------- */
    function checkout(form) {
        var api = form.getAttribute('data-api');
        var rows = Array.prototype.slice.call(form.querySelectorAll('[data-type]'));
        var totalEl = document.getElementById('co-total'), submit = document.getElementById('co-submit');
        var subtotalEl = document.getElementById('co-subtotal'), linesEl = document.getElementById('co-lines');
        var alertBox = document.getElementById('co-alert'), done = document.getElementById('co-done');
        var key = null, keyFor = null, busy = false;

        function count(row) { var input = row.querySelector('.co-count'); return input ? Math.max(0, parseInt(input.value, 10) || 0) : 0; }
        function lines() {
            return rows.map(function (row) { return { ticket_type_id: row.getAttribute('data-type'), quantity: count(row) }; })
                .filter(function (l) { return l.quantity > 0; });
        }
        // Brief F point 22(c): the breakdown — one line per picked category (name × qty = line
        // total), then the subtotal. The total is the ticket total; nothing is added on top.
        function renderBreakdown() {
            if (!linesEl) return;
            var total = 0;
            linesEl.textContent = '';
            rows.forEach(function (row) {
                var n = count(row);
                if (n <= 0) return;
                var price = parseInt(row.getAttribute('data-price'), 10) || 0;
                var name = (row.querySelector('.co-type-name') || {}).textContent || '';
                total += n * price;
                var li = document.createElement('li');
                li.className = 'co-line';
                var label = document.createElement('span');
                label.textContent = name + ' × ' + bn(n);
                var amount = document.createElement('strong');
                amount.textContent = taka(n * price);
                li.appendChild(label); li.appendChild(amount);
                linesEl.appendChild(li);
            });
            if (!linesEl.children.length) {
                // Brief L CO-09: keep the server-rendered empty state when nothing is picked.
                var empty = document.createElement('li');
                empty.className = 'co-line co-line--empty'; empty.id = 'co-empty';
                empty.textContent = t('No tickets picked yet', 'এখনো কোনো টিকিট বাছা হয়নি');
                linesEl.appendChild(empty);
            }
            if (subtotalEl) subtotalEl.textContent = taka(total);
            return total;
        }
        function refresh() {
            var total = 0, any = false;
            rows.forEach(function (row) {
                var input = row.querySelector('.co-count');
                if (!input) { return; }
                var max = parseInt(row.getAttribute('data-max'), 10) || 0, n = Math.min(count(row), max);
                if (String(n) !== input.value) { input.value = n; }
                var minus = row.querySelector('[data-step="-1"]'), plus = row.querySelector('[data-step="1"]');
                if (minus) { minus.disabled = n <= 0; }
                if (plus) { plus.disabled = n >= max; }
                total += n * (parseInt(row.getAttribute('data-price'), 10) || 0);
                any = any || n > 0;
            });
            renderBreakdown();
            totalEl.textContent = taka(total);
            submit.disabled = busy || !any;
            // Brief L FB-03/FB-04: a free picked order gets tickets; anything paid
            // continues to payment. Labels come from the server-rendered button.
            if (!busy) {
                var paidPicked = rows.some(function (row) { return count(row) > 0 && (parseInt(row.getAttribute('data-price'), 10) || 0) > 0; });
                var anyPaidType = rows.some(function (row) { return (parseInt(row.getAttribute('data-price'), 10) || 0) > 0; });
                submit.textContent = (paidPicked || (!any && anyPaidType))
                    ? (submit.getAttribute('data-label-pay') || t('Continue to payment', 'পেমেন্টে যান'))
                    : (submit.getAttribute('data-label-free') || t('Get tickets', 'টিকিট নিন'));
            }
        }

        rows.forEach(function (row) {
            var input = row.querySelector('.co-count');
            if (!input) { return; }
            row.querySelectorAll('.co-step').forEach(function (btn) {
                btn.addEventListener('click', function () { input.value = count(row) + parseInt(btn.getAttribute('data-step'), 10); refresh(); });
            });
            input.addEventListener('input', refresh);
            input.addEventListener('blur', refresh);
        });
        // One buyable type: start at one ticket, so the usual purchase is name, phone, email, buy.
        var pickable = rows.filter(function (row) { return row.querySelector('.co-count') && (parseInt(row.getAttribute('data-max'), 10) || 0) > 0; });
        if (pickable.length === 1) { pickable[0].querySelector('.co-count').value = 1; }
        refresh();

        /* Brief N item 5: incomplete-checkout draft lead. As the buyer types (debounced 800 ms
           after typing stops, and on blur), the entered fields ONLY — name, phone, email, event
           id, category/qty, locale — are posted to the rate-limited draft endpoint, so a
           half-filled checkout can be followed back. Card/payment data is never on this page
           (payment is on the gateway's page) and is never sent. Fire-and-forget: a failed draft
           post must never disturb checkout. The session token lives in sessionStorage (this tab). */
        var draftToken = null;
        try {
            draftToken = sessionStorage.getItem('tickabo.checkoutDraftSession');
            if (!draftToken) { draftToken = newKey(); sessionStorage.setItem('tickabo.checkoutDraftSession', draftToken); }
        } catch (e) { draftToken = newKey(); }
        var draftTimer = null;
        function sendDraft() {
            var name = form.elements.name.value.trim(), phone = form.elements.phone.value.trim(),
                email = form.elements.email.value.trim();
            if (!name && !phone && !email) { return; } // nothing entered yet: no lead to store
            var body = {
                session_token: draftToken,
                event_id: form.getAttribute('data-event-id'),
                name: name || null, phone: phone || null, email: email || null,
                locale: BN ? 'bn' : 'en',
                items: lines()
            };
            try {
                fetch(api + '/checkout-drafts', {
                    method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify(body), credentials: 'omit', cache: 'no-store', keepalive: true
                }).catch(function () { /* draft capture is best-effort */ });
            } catch (e) { /* never block checkout */ }
        }
        function scheduleDraft() {
            if (draftTimer) { window.clearTimeout(draftTimer); }
            draftTimer = window.setTimeout(sendDraft, 800);
        }
        ['name', 'phone', 'email'].forEach(function (field) {
            var input = form.elements[field];
            if (!input) { return; }
            input.addEventListener('input', scheduleDraft);
            input.addEventListener('change', scheduleDraft); // browser autofill
            input.addEventListener('blur', function () {
                if (draftTimer) { window.clearTimeout(draftTimer); }
                sendDraft();
            });
        });
        rows.forEach(function (row) {
            var input = row.querySelector('.co-count');
            if (input) { input.addEventListener('input', scheduleDraft); input.addEventListener('change', scheduleDraft); }
            row.querySelectorAll('.co-step').forEach(function (btn) { btn.addEventListener('click', scheduleDraft); });
        });
        scheduleDraft(); // autofilled/prefilled details count as entered, too

        function fail(res) {
            var errors = (res.json && res.json.errors) || {}, shown = false;
            if (errors['buyer.name']) { shown = fieldError(form, 'buyer.name', t('Enter your name (at least two characters).', 'আপনার নাম লিখুন (অন্তত দুই অক্ষর)।')) || shown; }
            if (errors['buyer.phone']) { shown = fieldError(form, 'buyer.phone', t('Enter a valid mobile number, e.g. 01712345678.', 'সঠিক মোবাইল নম্বর লিখুন, যেমন 01712345678।')) || shown; }
            if (errors['buyer.email']) { shown = fieldError(form, 'buyer.email', t('Enter a valid email address.', 'সঠিক ইমেইল ঠিকানা লিখুন।')) || shown; }
            var text = '';
            if (res.status === 409) {
                text = t('That many tickets are no longer available, or the price or rules just changed. Reload the page and try again.', 'এতগুলো টিকিট আর নেই, অথবা টিকিটের দাম বা নিয়ম এইমাত্র বদলেছে। পাতাটি নতুন করে খুলে আবার চেষ্টা করুন।');
            } else if (res.status === 429) {
                text = t('Too many attempts in a short time. Try again in a minute.', 'অল্প সময়ে অনেকবার চেষ্টা হয়েছে। এক মিনিট পরে আবার চেষ্টা করুন।');
            } else if (res.status === 503) {
                text = t('The payment service is not responding right now. Try again shortly.', 'পেমেন্ট সেবা এখন সাড়া দিচ্ছে না। একটু পরে আবার চেষ্টা করুন।');
            } else if (errors.gateway) {
                text = t('Online payment cannot be taken for this event right now.', 'এই ইভেন্টে এখন অনলাইন পেমেন্ট নেওয়া যাচ্ছে না।');
            } else if (errors.items || errors.idempotency_key || !shown) {
                text = t('The order could not be placed. Check the ticket quantities and try again.', 'অর্ডারটি নেওয়া গেল না। টিকিটের সংখ্যা দেখে আবার চেষ্টা করুন।');
            }
            if (text) {
                show(alertBox, text);
                // The server's own sentence (limit reached, not on sale, ...) is more specific than ours.
                var detail = (errors.items && errors.items[0]) || (errors.gateway && errors.gateway[0]);
                if (detail && res.status !== 409) {
                    var span = document.createElement('span');
                    span.lang = 'en'; span.textContent = ' ' + detail;
                    alertBox.appendChild(span);
                }
            }
        }

        function finish(order) {
            var title = document.getElementById('co-done-title'), text = document.getElementById('co-done-text');
            var pay = document.getElementById('co-done-pay');
            var redirect = order.payment && order.payment.redirect_url;
            // Brief J: the order's checkout token stays in THIS tab only (sessionStorage, never a URL), so the
            // post-purchase page can hand this browser the ticket PDFs straight away: no code, no email check.
            keepToken(order.public_code, order.checkout_token);
            remember(order.public_code);
            document.getElementById('co-done-code').textContent = order.public_code;
            hide(form); show(done);
            if (redirect) {
                title.textContent = t('Order created', 'অর্ডার তৈরি হয়েছে');
                text.textContent = t('Taking you to the payment page. Once payment is confirmed you can download the ticket PDFs directly; they also go to your email.', 'আপনাকে পেমেন্টের পাতায় নেওয়া হচ্ছে। পেমেন্ট নিশ্চিত হলেই টিকিটের PDF সরাসরি নামাতে পারবেন, ইমেইলেও যাবে।');
                pay.href = redirect; show(pay);
                window.setTimeout(function () { window.location.assign(redirect); }, 2500);
            } else if (order.complete_url) {
                // A free order is already paid; any other order without a payment redirect is confirmed by the
                // server. Either way the post-purchase page shows the tickets (and waits while it is confirmed).
                title.textContent = order.status === 'paid' ? t('Tickets confirmed', 'টিকিট নিশ্চিত হয়েছে') : t('Order created', 'অর্ডার তৈরি হয়েছে');
                text.textContent = t('Opening your tickets page.', 'আপনার টিকিটের পাতা খোলা হচ্ছে।');
                window.location.assign(order.complete_url);
            } else {
                title.textContent = t('Order created', 'অর্ডার তৈরি হয়েছে');
                text.textContent = t('Once payment is confirmed, the tickets and QR codes will go to your email.', 'পেমেন্ট নিশ্চিত হলে টিকিট আর QR কোড আপনার ইমেইলে যাবে।');
            }
            done.focus();
        }

        form.addEventListener('submit', function (e) {
            e.preventDefault();
            if (busy) { return; }
            clearErrors(form, alertBox);
            var items = lines(), email = form.elements.email.value.trim();
            var body = { items: items, buyer: { name: form.elements.name.value.trim(), phone: form.elements.phone.value.trim(), email: email }, checkout_session_token: draftToken };
            var gateway = form.querySelector('input[name="gateway"]:checked, input[type="hidden"][name="gateway"]');
            var paid = rows.some(function (row) { return count(row) > 0 && (parseInt(row.getAttribute('data-price'), 10) || 0) > 0; });
            if (gateway && paid) { body.gateway = gateway.value; }
            if (items.length === 0) { return; }

            // A retry of the SAME request (same tickets, same email) reuses its key, so a double tap or a lost
            // connection can never create a second order. Any change to the request gets a new key.
            var signature = JSON.stringify([items, email.toLowerCase()]);
            if (signature !== keyFor) { key = newKey(); keyFor = signature; }

            busy = true; submit.disabled = true; submit.textContent = t('Placing order…', 'অর্ডার হচ্ছে');
            post(api + '/guest/orders', body, { 'Idempotency-Key': key }).then(function (res) {
                if (res.status === 201 && res.json.data) { finish(res.json.data); return; }
                fail(res);
            }).catch(function () {
                show(alertBox, t('No connection. Check your internet and press again: the same order will not be created twice.', 'সংযোগ পাওয়া যায়নি। ইন্টারনেট দেখে আবার চাপ দিন: একই অর্ডার দুবার হবে না।'));
            }).then(function () {
                busy = false; refresh(); // refresh() restores the Continue/Get label
            });
        });
    }

    /* ---------- 2. Lookup ---------- */
    var ORDER_STATUS = BN ? {
        pending_payment: ['পেমেন্টের অপেক্ষায়', 'later', 'পেমেন্ট নিশ্চিত হলে টিকিট এখানে আর আপনার ইমেইলে আসবে।'],
        paid: ['পেমেন্ট সম্পন্ন', 'on-sale', 'আপনার টিকিট তৈরি আছে। প্রতিটি টিকিটের PDF নামিয়ে রাখুন; গেটে QR কোড দেখালেই হবে।'],
        payment_failed: ['পেমেন্ট হয়নি', 'sold-out', 'এই অর্ডারের পেমেন্ট সম্পন্ন হয়নি, তাই টিকিট তৈরি হয়নি। আবার কিনতে ইভেন্টের পাতায় যান।'],
        expired: ['সময় পেরিয়ে গেছে', 'closed', 'সময়মতো পেমেন্ট না হওয়ায় অর্ডারটি বাতিল হয়েছে। আবার কিনতে ইভেন্টের পাতায় যান।'],
        payment_review: ['পেমেন্ট যাচাই চলছে', 'later', 'আপনার পেমেন্ট হাতে যাচাই করা হচ্ছে। আয়োজকের সঙ্গে যোগাযোগ করুন, অর্ডার কোডটি সঙ্গে রাখুন।'],
        cancelled: ['বাতিল', 'closed', 'এই অর্ডারটি বাতিল করা হয়েছে।'],
        refunded: ['টাকা ফেরত দেওয়া হয়েছে', 'closed', 'এই অর্ডারের টাকা ফেরত দেওয়া হয়েছে; টিকিটগুলো আর চলবে না।']
    } : {
        pending_payment: ['Awaiting payment', 'later', 'Once payment is confirmed, the tickets will appear here and in your email.'],
        paid: ['Payment complete', 'on-sale', 'Your tickets are ready. Download each ticket PDF; show the QR code at the gate.'],
        payment_failed: ['Payment failed', 'sold-out', 'Payment for this order did not complete, so no ticket was created. Go to the event page to buy again.'],
        expired: ['Expired', 'closed', 'The order was cancelled because payment was not made in time. Go to the event page to buy again.'],
        payment_review: ['Payment being verified', 'later', 'Your payment is being verified by hand. Contact the organizer and keep the order code with you.'],
        cancelled: ['Cancelled', 'closed', 'This order has been cancelled.'],
        refunded: ['Refunded', 'closed', 'This order has been refunded; the tickets will no longer work.']
    };

    var MONTHS = ['জানুয়ারি', 'ফেব্রুয়ারি', 'মার্চ', 'এপ্রিল', 'মে', 'জুন', 'জুলাই', 'আগস্ট', 'সেপ্টেম্বর', 'অক্টোবর', 'নভেম্বর', 'ডিসেম্বর'];
    var WEEKDAYS = { Sun: 'রবিবার', Mon: 'সোমবার', Tue: 'মঙ্গলবার', Wed: 'বুধবার', Thu: 'বৃহস্পতিবার', Fri: 'শুক্রবার', Sat: 'শনিবার' };

    /* "২৯ নভেম্বর, রবিবার, সন্ধ্যা ৬:৩০" in the event's timezone: the same wording the server prints (Bangla::dayMonth/weekday/time). */
    function when(iso, timeZone) {
        try {
            var parts = {};
            new Intl.DateTimeFormat('en-GB', { timeZone: timeZone || 'Asia/Dhaka', weekday: 'short', day: 'numeric', month: 'numeric', hour: 'numeric', minute: '2-digit', hourCycle: 'h23' })
                .formatToParts(new Date(iso)).forEach(function (p) { parts[p.type] = p.value; });
            var h = parseInt(parts.hour, 10) % 24;
            if (!BN) {
                var monthsEn = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
                var weekdaysEn = { Sun: 'Sunday', Mon: 'Monday', Tue: 'Tuesday', Wed: 'Wednesday', Thu: 'Thursday', Fri: 'Friday', Sat: 'Saturday' };
                return parseInt(parts.day, 10) + ' ' + monthsEn[parseInt(parts.month, 10) - 1] + ', ' + weekdaysEn[parts.weekday] + ', '
                    + (h % 12 === 0 ? 12 : h % 12) + ':' + parts.minute + ' ' + (h < 12 ? 'AM' : 'PM');
            }
            var part = h >= 4 && h < 6 ? 'ভোর' : h >= 6 && h < 12 ? 'সকাল' : h >= 12 && h < 15 ? 'দুপুর' : h >= 15 && h < 18 ? 'বিকাল' : h >= 18 && h < 20 ? 'সন্ধ্যা' : 'রাত';
            return bn(parseInt(parts.day, 10)) + ' ' + MONTHS[parseInt(parts.month, 10) - 1] + ', ' + WEEKDAYS[parts.weekday] + ', ' + part + ' ' + bn((h % 12 === 0 ? 12 : h % 12) + ':' + parts.minute);
        } catch (e) { return ''; }
    }

    function lookup(form) {
        var EN = form.getAttribute('data-lang') !== 'bn'; // Brief K: English default, toggle on the page
        var api = form.getAttribute('data-api'), alertBox = document.getElementById('lk-alert');
        var submit = document.getElementById('lk-submit'), result = document.getElementById('lk-result');
        var codeInput = document.getElementById('lk-code'), busy = false;
        if (!codeInput.value) { codeInput.value = recall(); }

        form.addEventListener('submit', function (e) {
            e.preventDefault();
            if (busy) { return; }
            clearErrors(form, alertBox); hide(result);
            var body = { public_code: codeInput.value.trim().toUpperCase(), email: form.elements.email.value.trim() };
            busy = true; submit.disabled = true;
            post(api + '/guest/orders/lookup', body).then(function (res) {
                var errors = (res.json && res.json.errors) || {};
                if (res.status === 200 && res.json.data) { render(res.json.data); return; }
                if (res.status === 422) {
                    if (errors.public_code) { fieldError(form, 'public_code', t('Enter the order code, e.g. OR-AB12CD34EF (OR- plus 10 characters).', 'অর্ডার কোড লিখুন, যেমন OR-XXXXXXXXXX।')); }
                    if (errors.email) { fieldError(form, 'email', t('Enter a valid email address.', 'সঠিক ইমেইল ঠিকানা লিখুন।')); }
                    return;
                }
                show(alertBox, res.status === 429
                    ? t('Too many tries. Wait a minute and try again.', 'অল্প সময়ে অনেকবার চেষ্টা হয়েছে। এক মিনিট পরে আবার চেষ্টা করুন।')
                    : t('No order found for this code and email. Check the code and the email you used at checkout.', 'এই কোড আর ইমেইলে কোনো অর্ডার পাওয়া যায়নি। কোডটা আর কেনার সময় দেওয়া ইমেইল মিলিয়ে দেখুন।'));
            }).catch(function () {
                show(alertBox, t('No connection. Check the internet and try again.', 'সংযোগ পাওয়া যায়নি। ইন্টারনেট দেখে আবার চেষ্টা করুন।'));
            }).then(function () { busy = false; submit.disabled = false; });
        });

        function render(order) {
            var status = ORDER_STATUS[order.status] || [order.status, 'closed', ''];
            var badge = document.getElementById('lk-status'), expiry = document.getElementById('lk-expiry');
            document.getElementById('lk-event').textContent = order.event.title;
            document.getElementById('lk-when').textContent = [when(order.event.starts_at, order.event.timezone), order.event.venue].filter(Boolean).join(', ');
            document.getElementById('lk-order').textContent = order.public_code;
            badge.className = 'badge badge--' + status[1]; badge.textContent = status[0];
            document.getElementById('lk-text').textContent = status[2];
            renderTickets(document.getElementById('lk-tickets'), order.tickets || []);
            if (order.pdf_links_expire_at) {
                show(expiry, BN
                    ? 'ডাউনলোডের লিংকগুলো ' + when(order.pdf_links_expire_at, order.event.timezone)
                        + ' পর্যন্ত কাজ করবে; পরে লাগলে আবার খুঁজে নতুন লিংক নিন। QR কোড কাউকে দেবেন না: যে আগে স্ক্যান করাবে, সে-ই ঢুকবে।'
                    : 'The download links work until ' + when(order.pdf_links_expire_at, order.event.timezone)
                        + '; look the order up again later for fresh links. Do not share the QR code: whoever scans first gets in.');
            } else { hide(expiry); }
            remember(order.public_code);
            show(result); result.focus();
        }
    }

    /* Brief K lane 5: signed-in buyer prefill. session.js (loaded on the checkout page) reads
       this browser's stored customer sign-in; with one, name/email come from the account's own
       profile and fill only fields the buyer has not typed in. Signed out: nothing changes. */
    function prefill(form) {
        var Session = window.TickaboSession;
        if (!Session || !form) return;
        Session.resume().then(function (s) {
            if (!s.token) return;
            return fetch(form.getAttribute('data-api') + '/auth/me', {
                headers: { Accept: 'application/json', Authorization: 'Bearer ' + s.token },
                credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer'
            }).then(function (res) { return res.ok ? res.json() : null; }).then(function (json) {
                var me = json && json.data;
                if (!me) return;
                var name = document.getElementById('co-name'), email = document.getElementById('co-email');
                if (name && !name.value && me.name) name.value = me.name;
                if (email && !email.value && me.email) email.value = me.email;
                // Brief N item 5: prefilled details are entered details — let draft capture see them.
                [name, email].forEach(function (input) {
                    if (input && input.value) input.dispatchEvent(new Event('input', { bubbles: true }));
                });
            });
        }).catch(function () { /* signed out or offline: guest checkout as before */ });
    }

    /* Brief K: do not depend on `defer` surviving the host/CDN. If this file is ever moved into
       <head> without defer (JS optimizers do this), running immediately finds no form and every
       stepper stays dead; wait for the DOM instead. */
    function init() {
        var coForm = document.getElementById('co-form'); if (coForm) { checkout(coForm); prefill(coForm); }
        var lkForm = document.getElementById('lk-form'); if (lkForm) { lookup(lkForm); }
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
})();
