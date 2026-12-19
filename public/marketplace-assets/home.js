/*
 * Tickabo home page (OD-046). Everything the page shows is server-rendered from real data; this script only adds
 * behaviour: menu, search focus, featured slider, calendar dates, FAQ accordion, newsletter form,
 * and the signed-in header (Phase 5 / Brief C).
 * One sign-in for the whole page and every other Tickabo page: the PATCH-13 panel session (/panel-assets/session.js)
 * keeps the bearer token AES-GCM encrypted in IndexedDB — never Web Storage, never a URL, never a cookie — so a
 * customer signed in at /account sees their profile menu here, and a sign-in in the upload panel is the same one.
 * Every message shown here comes from the page (body[data-texts]), where an admin can edit it; none is typed in
 * this file. The profile menu's words come with the menu itself (GET /account/menu renders them server-side).
 */
(function () {
    'use strict';

    var $ = function (sel, root) { return (root || document).querySelector(sel); };
    var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };
    var bnDigits = ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'];
    /* Phase 4 language: numbers and the sentence stop in messages follow the page language
       (Bengali digits and । only when the page is Bengali; Latin digits and . in English). */
    var pageLang = document.documentElement.lang || 'en';
    var num = function (n) { return pageLang === 'bn' ? String(n).replace(/[0-9]/g, function (d) { return bnDigits[+d]; }) : String(n); };
    var fullStop = pageLang === 'bn' ? '।' : '.';
    var TEXTS = {};
    try { TEXTS = JSON.parse(document.body.getAttribute('data-texts') || '{}') || {}; } catch (e) { TEXTS = {}; }
    var T = function (key) { return typeof TEXTS[key] === 'string' ? TEXTS[key] : ''; };

    /* ---------- Menu (a native <details>; close it on navigation, Escape, outside click) ---------- */
    var menu = $('[data-menu]');
    if (menu) {
        $$('a', menu).forEach(function (a) { a.addEventListener('click', function () { menu.open = false; }); });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && menu.open) { menu.open = false; $('summary', menu).focus(); } });
        document.addEventListener('click', function (e) { if (menu.open && !menu.contains(e.target)) { menu.open = false; } });
    }

    /* ---------- Search focus (header icon, bottom-nav button) ---------- */
    function focusSearch(e) {
        var input = $('#searchInput');
        if (!input) { return; }
        if (e) { e.preventDefault(); }
        if (menu) { menu.open = false; }
        window.scrollTo({ top: 0, behavior: 'smooth' });
        setTimeout(function () { input.focus({ preventScroll: true }); }, 350);
    }
    $$('[data-focus-search]').forEach(function (el) { el.addEventListener('click', focusSearch); });

    /* ---------- Category row: hide the fade once scrolled to the end ---------- */
    $$('[data-cats]').forEach(function (box) {
        var row = $('.cats-row', box);
        var update = function () { box.classList.toggle('at-end', row.scrollLeft + row.clientWidth >= row.scrollWidth - 4); };
        row.addEventListener('scroll', update, { passive: true });
        window.addEventListener('resize', update);
        update();
    });

    /* ---------- Featured slider (no auto-advance) ---------- */
    $$('[data-slider]').forEach(function (box) {
        var slides = $$('[data-slide]', box);
        var dots = $$('[data-slide-dot]');
        var idx = 0;
        function show(i) {
            idx = (i + slides.length) % slides.length;
            slides.forEach(function (s, j) { s.hidden = j !== idx; });
            dots.forEach(function (d, j) { d.classList.toggle('on', j === idx); d.setAttribute('aria-current', j === idx ? 'true' : 'false'); });
        }
        var prev = $('[data-slide-prev]', box), next = $('[data-slide-next]', box);
        if (prev) { prev.addEventListener('click', function () { show(idx - 1); }); }
        if (next) { next.addEventListener('click', function () { show(idx + 1); }); }
        dots.forEach(function (d) { d.addEventListener('click', function () { show(+d.getAttribute('data-slide-dot')); }); });
    });

    /* ---------- Calendar ---------- */
    var cal = $('[data-calendar]');
    if (cal) {
        var months = $$('[data-month]', cal);
        var empty = $('[data-panel-empty]', cal);
        $$('[data-step]', cal).forEach(function (b) {
            b.addEventListener('click', function () {
                var cur = months.findIndex(function (m) { return !m.hidden; });
                var to = cur + (+b.getAttribute('data-step'));
                if (to < 0 || to >= months.length) { return; }
                months[cur].hidden = true;
                months[to].hidden = false;
                var same = $('[data-step="' + b.getAttribute('data-step') + '"]', months[to]);
                if (same && !same.disabled) { same.focus(); }
            });
        });
        $$('[data-day]', cal).forEach(function (b) {
            b.addEventListener('click', function () {
                var key = b.getAttribute('data-day');
                $$('[data-day]', cal).forEach(function (o) {
                    var on = o.getAttribute('data-day') === key;
                    o.classList.toggle('sel', on);
                    o.setAttribute('aria-pressed', on ? 'true' : 'false');
                });
                var found = false;
                $$('[data-panel]', cal).forEach(function (p) {
                    var on = p.getAttribute('data-panel') === key;
                    p.hidden = !on;
                    if (on) { found = true; }
                });
                if (empty) {
                    empty.hidden = found;
                    if (!found) {
                        $('[data-empty-title]', empty).textContent = (b.getAttribute('data-day-label') || '').split(':')[0];
                        /* Brief L (HP-08): name the next day that has an event, instead of a blank panel. */
                        var nextLine = $('[data-empty-next]', empty);
                        if (nextLine) {
                            var nextPanel = $$('[data-panel]', cal).find(function (p) { return p.getAttribute('data-panel') > key; });
                            var link = nextPanel ? $('.card-link', nextPanel) : null;
                            var head = nextPanel ? $('h3', nextPanel) : null;
                            nextLine.textContent = '';
                            if (nextPanel && link) {
                                nextLine.appendChild(document.createTextNode((empty.getAttribute('data-next-prefix') || 'Next:') + ' ' + (head ? head.textContent.trim() : '') + ' — '));
                                var a = document.createElement('a');
                                a.href = link.getAttribute('href');
                                a.textContent = link.textContent;
                                nextLine.appendChild(a);
                                nextLine.hidden = false;
                            } else {
                                nextLine.hidden = true;
                            }
                        }
                    }
                }
            });
        });
    }

    /* ---------- FAQ accordion (one open at a time; answers stay visible without JavaScript) ---------- */
    var faqItems = $$('[data-faq] .faq-item');
    function setFaq(item, open) {
        var q = $('.faq-q', item), a = $('.faq-a', item);
        item.classList.toggle('open', open);
        q.setAttribute('aria-expanded', open ? 'true' : 'false');
        a.hidden = !open;
    }
    faqItems.forEach(function (item) {
        setFaq(item, false);
        $('.faq-q', item).addEventListener('click', function () {
            var open = !item.classList.contains('open');
            faqItems.forEach(function (o) { setFaq(o, o === item ? open : false); });
        });
    });

    /* ---------- Newsletter (real endpoint: POST /api/newsletter/subscribe) ---------- */
    var news = $('[data-newsletter]');
    var newsNote = $('[data-newsletter-note]');
    function note(text, kind) {
        newsNote.textContent = text;
        newsNote.className = 'news-note' + (kind ? ' ' + kind : '');
    }
    if (news) {
        news.addEventListener('submit', function (e) {
            e.preventDefault();
            var email = news.email.value.trim();
            if (!email) { note(T('footer.news_empty'), 'bad'); news.email.focus(); return; }
            var btn = $('button', news);
            btn.disabled = true;
            fetch(news.getAttribute('action'), {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'Content-Type': 'application/json' },
                body: JSON.stringify({ email: email }),
            }).then(function (res) {
                return res.json().catch(function () { return {}; }).then(function (data) {
                    if (res.status === 201) { note(data.message || T('footer.news_ok'), 'good'); news.reset(); }
                    else if (res.status === 200) { note(data.message || T('footer.news_already'), 'good'); news.reset(); }
                    else if (res.status === 422) { note(T('footer.news_invalid'), 'bad'); }
                    else if (res.status === 429) { note(T('footer.news_busy'), 'bad'); }
                    else { note(T('footer.news_failed'), 'bad'); }
                });
            }).catch(function () {
                note(T('footer.news_offline'), 'bad');
            }).then(function () { btn.disabled = false; });
        });
    }
    $$('[data-focus-newsletter]').forEach(function (a) {
        a.addEventListener('click', function (e) {
            var input = $('#newsEmail');
            if (!input) { return; }
            e.preventDefault();
            $('#newsletter').scrollIntoView({ behavior: 'smooth', block: 'center' });
            setTimeout(function () { input.focus({ preventScroll: true }); }, 350);
        });
    });

    /* ---------- Signed-in header (Phase 5 / Brief C, owner correction 2026-11-29) ----------
       The page is the same public page for everyone. session.js reads this browser's own stored sign-in and mounts
       the profile menu (Profile / My tickets / Order history / Sign out) from GET /account/menu, which answers it only
       to a valid bearer token of an active account; for anything else it answers an empty slot and session.js drops
       the stored token. Signed in, the menu takes the place of "log in" / "create account". */
    var Session = window.TickaboSession || null;
    var accountSlot = $('#accountMenu');
    var authOut = $$('[data-auth-out]');
    var session = { token: null, listeners: [] };

    /* fn(token) on every change of who is signed in on this page; fn(null) on sign-out. */
    function onSession(fn) {
        session.listeners.push(fn);
        if (session.token) { fn(session.token); }
    }
    function setSession(token) {
        session.token = token || null;
        session.listeners.forEach(function (fn) { try { fn(session.token); } catch (e) { /* one part must not stop the others */ } });
    }
    function accountMenu() { return accountSlot ? $('[data-account-menu]', accountSlot) : null; }

    function showHeader(signedIn) {
        document.documentElement.setAttribute('data-auth-ready', '1'); // Brief K: end the auth flicker guard
        authOut.forEach(function (el) { el.hidden = signedIn; });
        if (accountSlot) { accountSlot.hidden = !signedIn; }
        var m = accountMenu();
        if (!signedIn || !m || m.getAttribute('data-wired') === '1') { return; }
        m.setAttribute('data-wired', '1');
        $$('a', m).forEach(function (a) { a.addEventListener('click', function () { m.open = false; }); });
        var out = $('[data-account-signout]', m);
        if (out) { out.addEventListener('click', function () { m.open = false; signOut(); }); }
    }
    /* The menu is a native disclosure like the hamburger: close it on Escape and on a click outside it. */
    document.addEventListener('keydown', function (e) {
        var m = accountMenu();
        if (e.key === 'Escape' && m && m.open) { m.open = false; $('summary', m).focus(); }
    });
    document.addEventListener('click', function (e) {
        var m = accountMenu();
        if (m && m.open && !m.contains(e.target)) { m.open = false; }
    });

    /* A sign-in made on this page (the upload panel's form): kept for every page, and the header shows the menu.
       Resolves the token, or null when the server refused it at once. */
    function adoptSignIn(data) {
        if (!Session) { setSession(data.token); return Promise.resolve(data.token); }
        return Session.adopt(data).then(function (s) {
            if (!s.token) { return null; }
            showHeader(s.status === 200 && !!accountMenu());
            setSession(s.token);
            return s.token;
        });
    }

    /* Sign-out from the profile menu or the upload panel: revoked on the server, forgotten here and in other tabs. */
    function signOut() {
        var token = session.token;
        var done = function () { showHeader(false); setSession(null); };
        if (Session) { return Session.signOut().then(done, done); }
        if (token) { fetch('/api/auth/logout', { method: 'POST', headers: { Accept: 'application/json', Authorization: 'Bearer ' + token } }).catch(function () {}); }
        done();
        return Promise.resolve();
    }

    /* An API call answered 401 for this token: drop it (session.js only drops it while it is still the stored one). */
    function expired(token) {
        var done = function () { showHeader(false); setSession(null); };
        if (Session) { return Session.expired(token).then(done, done); }
        done();
        return Promise.resolve();
    }

    /* "Log in" from this page brings the customer back here once signed in (account.js accepts next=/ only).
       Without JavaScript the link stays the plain /account sign-in, as before. */
    $$('[data-auth-out] a[href="/account"]').forEach(function (a) { a.setAttribute('href', '/account?next=%2F'); });

    /* Page load: a stored sign-in that the server still accepts shows the menu. No stored sign-in, an expired one
       or no connection: the public header stays as it is (an expired one is dropped by session.js). */
    if (Session && accountSlot) {
        Session.resume().then(function (s) {
            if (s.token && s.status === 200 && accountMenu()) {
                showHeader(true);
                setSession(s.token);
            } else {
                document.documentElement.setAttribute('data-auth-ready', '1');
            }
        }).catch(function () { document.documentElement.setAttribute('data-auth-ready', '1'); });
    }

    /* Brief E §4: the artwork-upload panel that used to sit on this page is gone (sign-in for admins and
       organizers is the header's unified Log in; event pictures are uploaded in the organizer panel). */
}());
