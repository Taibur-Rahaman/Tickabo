/*
 * Tickabo home page (OD-046). Everything the page shows is server-rendered from real data; this script only adds
 * behaviour: menu, search focus, featured slider, calendar dates, FAQ accordion, newsletter form, artwork upload,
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
            }
        }).catch(function () { /* no readable sign-in: the public page as it is */ });
    }

    /* ---------- Artwork upload (organizer: own events; admin: any event by EV code) ---------- */
    var up = $('[data-upload]');
    if (!up) { return; }
    var S = { token: null, role: 'organizer', current: null };
    var login = $('[data-up-login]', up);
    var signin = $('[data-up-signin]', up);
    var work = $('[data-up-work]', up);
    var status = $('[data-up-status]', up);
    var eventsSelect = $('[data-up-events]', up);
    var adminForm = $('[data-up-admin]', up);
    var slotsBox = $('[data-up-slots]', up);
    login.hidden = false; // JavaScript is on: the sign-in form can work.

    function say(el, text, kind) { el.textContent = text || ''; el.className = 'up-msg' + (kind ? ' ' + kind : ''); }

    function api(path, opts) {
        opts = opts || {};
        var headers = { 'Accept': 'application/json' };
        if (S.token && !opts.anonymous) { headers.Authorization = 'Bearer ' + S.token; }
        var body = opts.body;
        if (body && !(body instanceof FormData)) { headers['Content-Type'] = 'application/json'; body = JSON.stringify(body); }
        return fetch('/api' + path, { method: opts.method || 'GET', headers: headers, body: body }).then(function (res) {
            return res.json().catch(function () { return {}; }).then(function (data) { return { status: res.status, data: data }; });
        });
    }

    function firstError(r) {
        var errs = r.data && r.data.errors;
        if (errs) { for (var k in errs) { if (errs[k] && errs[k][0]) { return errs[k][0]; } } }
        return (r.data && r.data.message) || '';
    }

    function setRole(role) {
        S.role = role;
        $$('.role-toggle button', up).forEach(function (b) {
            var on = b.getAttribute('data-role') === role;
            b.classList.toggle('on', on);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        $$('[data-role-note]', up).forEach(function (n) { n.hidden = n.getAttribute('data-role-note') !== role; });
        $$('[data-pick]', up).forEach(function (p) { p.hidden = p.getAttribute('data-pick') !== role; });
        S.current = null;
        slotsBox.hidden = true;
        say(status, '');
        if (S.token && role === 'organizer' && !work.hidden) { loadOrganizerEvents(); }
    }
    $$('.role-toggle button', up).forEach(function (b) { b.addEventListener('click', function () { setRole(b.getAttribute('data-role')); }); });

    /* Phase 4 language: the header switch. Signed in here, the choice is also stored on the
       account (PUT /api/auth/me/locale) so it survives sign-in; signed out, the plain link sets
       the preference cookie server-side and this handler stays out of the way. */
    $$('[data-locale-switch]').forEach(function (a) {
        a.addEventListener('click', function (e) {
            var locale = a.getAttribute('data-locale-switch');
            if (!S.token || (locale !== 'en' && locale !== 'bn')) { return; }
            e.preventDefault();
            api('/auth/me/locale', { method: 'PUT', body: { locale: locale } }).then(function () {
                document.cookie = 'tickabo_locale=' + locale + '; path=/; max-age=31536000; SameSite=Lax';
                window.location.reload();
            }).catch(function () { window.location.href = a.href; });
        });
    });

    var loginMsg = $('[data-up-login-msg]', up);
    var fromThisForm = false; // the sign-in came from this panel's own form (not a stored one)

    /* Phase 5 / Brief C: the panel uses the page's one sign-in. An account that may upload (organizer, admin,
       super admin; the artwork APIs still decide per event) gets the work area. Any other account keeps the panel's
       sign-in prompt, so an organizer can sign in here instead; the server enforces every rule either way. */
    function enterUpload(token) {
        S.token = token;
        return api('/auth/me').then(function (me) {
            if (S.token !== token) { return; } // signed out meanwhile
            if (me.status === 401) { expired(token); return; }
            var p = me.data && me.data.data ? me.data.data : {};
            var asked = fromThisForm;
            fromThisForm = false;
            /* Phase 4 language: after a sign-in on this form, copy the account's stored language into the
               preference cookie, so the home page renders in the same language from now on. */
            if (asked && (p.locale === 'en' || p.locale === 'bn')) { document.cookie = 'tickabo_locale=' + p.locale + '; path=/; max-age=31536000; SameSite=Lax'; }
            var roles = (p.roles || []).map(function (r) { return r && r.role; });
            var mayUpload = ['organizer', 'admin', 'super_admin'].some(function (r) { return roles.indexOf(r) >= 0; });
            if (!mayUpload) {
                leaveUpload();
                if (asked) { say(loginMsg, T('upload.msg_no_events'), 'bad'); }
                return;
            }
            say(loginMsg, '');
            $('[data-up-who]', up).textContent = T('upload.msg_signed_in') + ' ' + (p.name || p.email || '');
            signin.hidden = true;
            work.hidden = false;
            setRole(S.role);
        }).catch(function () { say(loginMsg, T('upload.msg_offline'), 'bad'); });
    }

    function leaveUpload() {
        S.current = null;
        work.hidden = true; signin.hidden = false; slotsBox.hidden = true;
    }

    onSession(function (token) {
        if (token) { enterUpload(token); return; }
        S.token = null;
        leaveUpload();
    });

    login.addEventListener('submit', function (e) {
        e.preventDefault();
        say(loginMsg, T('upload.msg_signing_in'));
        api('/auth/login', { method: 'POST', anonymous: true, body: { email: login.email.value.trim(), password: login.password.value, token_name: 'homepage-artwork' } }).then(function (r) {
            login.password.value = '';
            if (r.status !== 200 || !r.data.token) {
                say(loginMsg, r.status === 429 ? T('upload.msg_too_many') : T('upload.msg_bad_login'), 'bad');
                return;
            }
            say(loginMsg, '');
            fromThisForm = true;
            // Kept as the page's (and every Tickabo page's) one sign-in; the header shows the profile menu.
            return adoptSignIn(r.data).then(function (token) {
                if (!token) { fromThisForm = false; say(loginMsg, T('upload.msg_bad_login'), 'bad'); }
            });
        }).catch(function () { say(loginMsg, T('upload.msg_offline'), 'bad'); });
    });

    // Signing out here signs out of the page (and of every Tickabo tab): the shared sign-out.
    $('[data-up-signout]', up).addEventListener('click', function () { signOut(); });

    function loadOrganizerEvents() {
        say(status, T('upload.msg_loading_events'));
        api('/organizer/events').then(function (r) {
            eventsSelect.length = 1;
            var list = (r.status === 200 && r.data.data) || [];
            list.forEach(function (ev) {
                var o = document.createElement('option');
                o.value = ev.id;
                o.textContent = ev.title + ' · ' + ev.public_code + (ev.status === 'published' ? '' : ' ' + (ev.status === 'draft' ? T('upload.msg_draft') : T('upload.msg_cancelled')));
                eventsSelect.appendChild(o);
            });
            say(status, list.length ? '' : T('upload.msg_no_events'), list.length ? '' : 'bad');
        }).catch(function () { say(status, T('upload.msg_offline'), 'bad'); });
    }

    eventsSelect.addEventListener('change', function () {
        if (!eventsSelect.value) { slotsBox.hidden = true; return; }
        say(status, T('upload.msg_loading'));
        api('/organizer/events/' + encodeURIComponent(eventsSelect.value) + '/artwork').then(function (r) {
            if (r.status === 200) { S.current = { base: '/organizer/events/' + encodeURIComponent(eventsSelect.value), data: r.data.data }; render(); say(status, ''); }
            else { say(status, r.status === 403 ? T('upload.msg_forbidden') : T('upload.msg_not_found'), 'bad'); slotsBox.hidden = true; }
        }).catch(function () { say(status, T('upload.msg_offline'), 'bad'); });
    });

    adminForm.addEventListener('submit', function (e) {
        e.preventDefault();
        var code = adminForm.code.value.trim().toUpperCase();
        say(status, T('upload.msg_searching'));
        api('/admin/events/' + encodeURIComponent(code) + '/artwork').then(function (r) {
            if (r.status === 200) { S.current = { base: '/admin/events/' + encodeURIComponent(code), data: r.data.data }; render(); say(status, ''); return; }
            slotsBox.hidden = true;
            say(status, r.status === 403 ? T('upload.msg_admin_forbidden') : (r.status === 404 ? T('upload.msg_code_not_found') : T('upload.msg_search_failed')), 'bad');
        }).catch(function () { say(status, T('upload.msg_offline'), 'bad'); });
    });

    function render() {
        var d = S.current.data;
        slotsBox.hidden = false;
        say(status, d.title + ' · ' + d.public_code + (d.published ? '' : ' — ' + T('upload.msg_unpublished')), d.published ? 'good' : '');
        $$('.slot', slotsBox).forEach(function (slot) {
            var name = slot.getAttribute('data-slot');
            var info = d.slots[name] || {};
            var preview = $('.dz-preview', slot), meta = $('[data-meta]', slot), rm = $('[data-remove]', slot);
            if (!slot._local) { preview.src = info.url || slot.getAttribute('data-default'); }
            rm.hidden = !info.has_upload;
            if (!slot._keepMeta) {
                meta.className = 'meta';
                meta.textContent = info.has_upload ? (info.url ? T('upload.msg_current_upload') : T('upload.msg_current_hidden')) : T('upload.msg_current_default');
            }
            slot._keepMeta = false;
        });
    }

    function refreshPageArt(slotName, url) {
        // The homepage shows the featured (soonest) event's artwork: update it live when that event changed.
        var featured = up.getAttribute('data-featured-code');
        if (!featured || !S.current || S.current.data.public_code !== featured) { return; }
        $$('[data-art-slot="' + slotName + '"]').forEach(function (img) { img.src = url || $('.slot[data-slot="' + slotName + '"]', slotsBox).getAttribute('data-default'); });
    }

    $$('.slot', slotsBox).forEach(function (slot) {
        var input = $('[data-upload-input]', slot);
        var preview = $('.dz-preview', slot), meta = $('[data-meta]', slot);
        var wantW = +slot.getAttribute('data-w'), wantH = +slot.getAttribute('data-h');
        var name = slot.getAttribute('data-slot');
        input.addEventListener('change', function () {
            var file = input.files && input.files[0];
            if (!file || !S.current) { return; }
            var url = URL.createObjectURL(file);
            var probe = new Image();
            probe.onload = function () {
                var w = probe.naturalWidth, h = probe.naturalHeight;
                var exact = w === wantW && h === wantH;
                var sizeMsg = exact
                    ? T('upload.msg_size_ok') + ' (' + num(w) + ' × ' + num(h) + ' px)' + fullStop
                    : T('upload.msg_size_is') + ' ' + num(w) + ' × ' + num(h) + ' px — ' + T('upload.msg_size_recommended') + ' ' + num(wantW) + ' × ' + num(wantH) + ' px' + fullStop + ' ' + T('upload.msg_size_any');
                preview.src = url;
                slot._local = true;
                meta.className = 'meta ' + (exact ? 'ok' : 'warn');
                meta.textContent = sizeMsg + ' ' + T('upload.msg_uploading');
                var fd = new FormData();
                fd.append('image', file);
                api(S.current.base + '/artwork/' + name, { method: 'POST', body: fd }).then(function (r) {
                    if (r.status === 201) {
                        S.current.data = r.data.data;
                        var stored = r.data.data.slots[name].url;
                        slot._local = !stored;
                        slot._keepMeta = true;
                        meta.textContent = sizeMsg + ' ' + T('upload.msg_uploaded');
                        render();
                        if (stored) { preview.src = stored; refreshPageArt(name, stored); }
                    } else {
                        slot._local = false;
                        slot._keepMeta = true;
                        render();
                        meta.className = 'meta bad';
                        meta.textContent = r.status === 403 ? T('upload.msg_forbidden') : (firstError(r) || T('upload.msg_upload_failed'));
                    }
                }).catch(function () { meta.className = 'meta bad'; meta.textContent = T('upload.msg_offline'); });
                input.value = '';
            };
            probe.onerror = function () {
                URL.revokeObjectURL(url);
                meta.className = 'meta bad';
                meta.textContent = T('upload.msg_not_image');
                input.value = '';
            };
            probe.src = url;
        });
        $('[data-remove]', slot).addEventListener('click', function () {
            if (!S.current) { return; }
            api(S.current.base + '/artwork/' + name, { method: 'DELETE' }).then(function (r) {
                if (r.status === 200) { S.current.data = r.data.data; slot._local = false; render(); refreshPageArt(name, null); }
                else { meta.className = 'meta bad'; meta.textContent = T('upload.msg_remove_failed'); }
            }).catch(function () { meta.className = 'meta bad'; meta.textContent = T('upload.msg_offline'); });
        });
    });
}());
