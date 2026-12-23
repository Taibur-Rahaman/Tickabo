/* Tickabo organizer dashboard (Phase 4 wholesale panel, Brief B §3B; first built in Phase 3.3). Vanilla JS, no build step.
 *
 * Phase 4: the new console from the approved organizer sample — sidebar pages (#hash on /organizer), top bar, KPI
 * cards, 30-day sales + ticket categories, events, recent orders, gate scan activity, the 5-step Create Event wizard,
 * an Artwork & media tab, and a Staff Connection Requests inbox that answers requests (same records as the admin
 * console). Every number is a live read from /api/organizer/*; nothing is sample data.
 *
 * One script serves both pages, /organizer and /organizer/events/{EV code}. Moving between them is done with
 * history.pushState. PATCH-13: the sign-in is the shared panel session (/panel-assets/session.js: token AES-GCM
 * encrypted in IndexedDB, never Web Storage, never a URL), so a reload, another panel or another tab stays signed in.
 * The page is a login shell until session.js mounts the panel markup (from /organizer, see tickabo-mount).
 *
 * After sign-in the page asks the server for its own URL with the token. That request is the panel check
 * (organizer role, own event) and, on an event page, it brings back the event's id. Everything shown after
 * that comes from the existing /api/organizer/* endpoints; this page holds no data of its own.
 */
(function () {
    'use strict';

    const $ = (id) => document.getElementById(id);
    // Brief K: one missing element must never kill the rest of the wiring (the Studio lesson of
    // 2026-12-09) — every panel listener goes through on(), so Orders View/PDF, event/category
    // edit and the rest stay bound even if an earlier section is absent from the mounted markup.
    const on = (id, evName, fn) => { const n = $(id); if (n) n.addEventListener(evName, fn); };
    const meta = (n, doc) => ((doc || document).querySelector('meta[name="' + n + '"]') || {}).content || '';
    const API = meta('tickabo-api');
    const PANEL = new URL(meta('tickabo-panel'), location.href).pathname.replace(/\/+$/, '');
    const EVENT_CODE = /^EV-[A-HJKMNP-Z2-9]{6}$/;
    const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
    const TABS = ['types', 'gates', 'codes', 'staff', 'orders', 'scans', 'artwork', 'theme', 'gateways'];
    const PAGES = ['dashboard', 'analytics', 'events', 'create', 'types', 'studio', 'seating', 'orders', 'attendees', 'checkin', 'coupons', 'promotions', 'revenue', 'team', 'settings'];
    // The 5-step Create Event wizard: steps 1-4 are the create form; step 5 is Review & publish on the event page.
    // Brief E §10: the Create Event steps after step 1 (basic info), in this order. Pictures, ticket design and staff
    // are not steps: they sit under Advanced settings on the event page.
    const WIZARD = ['types', 'gates', 'gateways', 'publish'];

    const S = {
        token: null, me: null, organizer: false, events: [],
        ev: null,            // { id, code, data }
        tab: 'types',
        gates: [], types: [], editingType: null, editingGate: null,
        staffPage: 1, ordersPage: 1, ticketsPage: 1, scansPage: 1,
        connectCode: '',     // OD-047: the code typed to find a connect request; sent again with the answer
        inboxCode: '',       // Phase 4: the same code, for the dashboard inbox across all own events
        page: 'dashboard', allOrdersPage: 1, allOrdersLast: 1, wizard: null,
        analyticsView: 'day', analyticsDays: 30, analyticsEvent: '', // Brief F point 1: day-wise / event-wise
        eventFilter: { status: 'all', date: '' }, // Brief F point 4: Events list filters
        catalogue: null,
        connectTimer: null,  // Admin–organizer sync (Phase 4, p4-4): the staff-tab poll; null when it is not running
        themeData: null,     // J1: the last GET …/ticket-theme body (classes + class_designs)
        themeClass: '',      // J1: the category the theme tab is saving for; kept across reloads
    };

    // ------------------------------------------------------------------ small helpers

    function banner(text, kind) {
        const b = $('banner');
        b.textContent = text || '';
        b.className = 'banner ' + (kind || '');
        b.hidden = !text;
    }

    function el(tag, props, children) {
        const node = document.createElement(tag);
        Object.keys(props || {}).forEach((k) => {
            if (k === 'class') node.className = props[k];
            else if (k === 'text') node.textContent = props[k];
            else if (k === 'on') Object.keys(props.on).forEach((ev) => node.addEventListener(ev, props.on[ev]));
            else if (k === 'data') Object.keys(props.data).forEach((d) => { node.dataset[d] = props.data[d]; });
            else node.setAttribute(k, props[k]);
        });
        (children || []).forEach((c) => { if (c !== null && c !== undefined) node.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
        return node;
    }

    function pill(text, kind) { return el('span', { class: 'pill ' + (kind || ''), text }); }

    function cell(tr, content, cls) {
        const td = document.createElement('td');
        if (cls) td.className = cls;
        if (content instanceof Node) td.appendChild(content);
        else td.textContent = content === null || content === undefined ? '' : String(content);
        tr.appendChild(td);
        return td;
    }

    /** Fills a table body; shows one "nothing here" row when the list is empty. */
    function rows(tbodyId, items, emptyText, draw) {
        const body = $(tbodyId);
        body.textContent = '';
        if (!items.length) {
            const tr = body.insertRow();
            const td = cell(tr, emptyText, 'none');
            td.colSpan = body.parentNode.querySelectorAll('thead th').length;
            return;
        }
        items.forEach((item) => draw(body.insertRow(), item));
    }

    function options(selectId, items, placeholder) {
        const sel = $(selectId);
        const keep = sel.value;
        sel.textContent = '';
        if (placeholder !== undefined) sel.appendChild(el('option', { value: '', text: placeholder }));
        items.forEach((i) => sel.appendChild(el('option', { value: i.value, text: i.label })));
        if (Array.from(sel.options).some((o) => o.value === keep)) sel.value = keep;
    }

    const dateFmt = { day: 'numeric', month: 'short', year: 'numeric' };
    const timeFmt = { hour: 'numeric', minute: '2-digit' };

    function when(iso) {
        if (!iso) return '';
        const d = new Date(iso);
        return isNaN(d) ? String(iso) : d.toLocaleDateString(undefined, dateFmt) + ', ' + d.toLocaleTimeString(undefined, timeFmt);
    }

    function range(startIso, endIso) {
        const a = new Date(startIso);
        const b = new Date(endIso);
        if (isNaN(a) || isNaN(b)) return when(startIso);
        const sameDay = a.toDateString() === b.toDateString();
        return when(startIso) + ' to ' + (sameDay ? b.toLocaleTimeString(undefined, timeFmt) : when(endIso));
    }

    /** <input type="datetime-local"> value (this device's time zone) -> ISO 8601 in UTC, or null. */
    function toIso(value) {
        if (!value) return null;
        const d = new Date(value);
        return isNaN(d) ? null : d.toISOString();
    }

    /** ISO 8601 -> value for <input type="datetime-local">, in this device's time zone. */
    function toLocalInput(iso) {
        if (!iso) return '';
        const d = new Date(iso);
        if (isNaN(d)) return '';
        const p = (n) => String(n).padStart(2, '0');
        return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + 'T' + p(d.getHours()) + ':' + p(d.getMinutes());
    }

    function money(minor) {
        const n = Number(minor) || 0;
        return '৳' + (n / 100).toLocaleString(undefined, { minimumFractionDigits: n % 100 ? 2 : 0, maximumFractionDigits: 2 });
    }

    function label(value) {
        const s = String(value || '').replace(/_/g, ' ');
        return s.charAt(0).toUpperCase() + s.slice(1);
    }

    // ------------------------------------------------------------------ API

    async function api(path, opts) {
        opts = opts || {};
        const headers = { Accept: opts.html ? 'text/html' : 'application/json' };
        if (S.token) headers.Authorization = 'Bearer ' + S.token;
        let body;
        if (opts.form) body = opts.form;
        else if (opts.body) { headers['Content-Type'] = 'application/json'; body = JSON.stringify(opts.body); }
        let res;
        try {
            res = await fetch((opts.absolute ? '' : API) + path, {
                method: opts.method || 'GET', headers, body,
                credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
            });
        } catch (e) {
            return { status: 0, ok: false, data: {}, text: '' };
        }
        if (opts.html) return { status: res.status, ok: res.ok, data: {}, text: res.ok ? await res.text() : '' };
        let data = null;
        try { data = await res.json(); } catch (e) { /* empty body */ }
        return { status: res.status, ok: res.ok, data: data || {}, text: '' };
    }

    /** True when the response was an error (and it has been shown). */
    function fail(r) {
        if (r.ok) return false;
        if (r.status === 0) banner('No connection. Check the network and try again.', 'warn');
        else if (r.status === 401) expiredOut();
        else if (r.status === 403) banner('This account is not allowed to do that.', 'bad');
        else if (r.status === 404) banner('That was not found. It may have been removed.', 'bad');
        else if (r.status === 422) banner(firstError(r.data) || 'Check what you entered.', 'warn');
        else if (r.status === 429) banner('Too many requests. Wait a minute and try again.', 'warn');
        else banner('Something went wrong (' + r.status + ').', 'bad');
        return true;
    }

    function firstError(data) {
        const errors = data && data.errors;
        if (errors) {
            const key = Object.keys(errors)[0];
            if (key && errors[key] && errors[key][0]) return String(errors[key][0]);
        }
        return data && data.message ? String(data.message) : '';
    }

    /** Runs fn with the form's buttons disabled, so a double click cannot send twice. */
    async function busy(form, fn) {
        const buttons = Array.from(form.querySelectorAll('button'));
        const was = buttons.map((b) => b.disabled);
        buttons.forEach((b) => { b.disabled = true; });
        try { await fn(); } finally { buttons.forEach((b, i) => { b.disabled = was[i]; }); }
    }

    function eventApi(path) { return '/organizer/events/' + S.ev.id + (path || ''); }

    // ------------------------------------------------------------------ sign-in, routing

    function show(view) {
        // The console (sidebar + top bar) holds both the dashboard pages and the event page; after a sign-out its
        // markup is unmounted, so every element is looked up defensively.
        const set = (id, hidden) => { const n = $(id); if (n) n.hidden = hidden; };
        set('view-login', view !== 'login');
        set('view-console', view === 'login');
        set('view-dashboard', view !== 'dashboard');
        set('view-event', view !== 'event');
        $('logoutBtn').hidden = view === 'login';
        document.body.classList.toggle('console-on', view !== 'login');
        document.querySelectorAll('.side-link').forEach((a) => {
            if (view === 'dashboard' && a.dataset.page === S.page) a.setAttribute('aria-current', 'page');
            else if (view === 'event' && a.dataset.page === 'events') a.setAttribute('aria-current', 'page');
            else a.removeAttribute('aria-current');
        });
    }

    // PATCH-13: the server answered 401, so this token is dead everywhere: drop it from the shared session too.
    function expiredOut() {
        TickaboSession.expired(S.token);
        signedOut(TickaboSession.refusal(401));
    }

    // Brief K2: no valid token (first visit, logout, expired) goes to the unified
    // /login instead of the embedded form; keep=true is the wrong-role gate denial,
    // which stays so the account sees its application state. next= returns here.
    function redirectToLogin() {
        location.replace('/login?next=' + encodeURIComponent(location.pathname));
    }

    function signedOut(msg, keep) {
        if (!keep && (!msg || (typeof TickaboSession !== 'undefined' && msg === TickaboSession.refusal(401)))) return redirectToLogin();
        stopConnectPoll();
        S.token = null; S.me = null; S.organizer = false; S.events = []; S.ev = null;
        $('who').textContent = '';
        show('login');
        const become = $('becomeOrganizer');
        if (become) become.hidden = true;
        if (window.TickaboPanelNav) window.TickaboPanelNav.hide(); // Phase 4: the shared nav goes with the sign-in
        banner(msg || '', msg ? 'warn' : '');
    }

    // Brief F point 8: a signed-in user who is not an organizer yet gets a visible way forward
    // instead of only a refusal — the organizer sign-up entry, linking to /organizer-application.
    // The text names the pending state when the account has a pending application.
    // Brief H item H-I2: a rejected application names its reason, so the applicant can tell
    // their state instead of reading generic gate text; the card links to /organizer-application
    // (the re-apply path) in every state.
    function showBecomeOrganizer(status, reason) {
        const card = $('becomeOrganizer');
        if (!card) return;
        $('becomeOrganizerText').textContent = status === 'pending'
            ? 'Your organizer application is still pending review. You can see its status on the application page.'
            : (status === 'rejected'
                ? 'Your organizer application was not approved.' + (reason ? ' Reason: ' + reason : '') + ' You can apply again on the application page.'
                : 'This account is not an organizer account yet. Apply to become an organizer — send your ID proof and the Tickabo team will check it.');
        card.hidden = false;
    }

    // Brief H item H-I2: the application-aware banner for a refused organizer panel, in the
    // same words the login API 403 already carries — pending, rejected (with reason), or no
    // application (with the apply path). Never the generic gate text.
    function applicationStatusMessage(status, reason) {
        if (status === 'pending') return 'Your organizer application is still pending review. The Tickabo team will check your ID proof and contact you. You can see the status on the organizer application page.';
        if (status === 'rejected') return 'Your organizer application was not approved.' + (reason ? ' Reason: ' + reason : '') + ' You can apply again on the organizer application page.';
        return 'This account is not an organizer account yet. Apply to become an organizer on the organizer application page.';
    }

    // Brief H item H-I2: the caller's own application (latest), via the existing
    // GET /api/organizer-applications/mine — readable with the customer token the panel gate
    // just refused, so a stored sign-in that cannot open the panel can still be told its state.
    // Returns { status, review_reason } or null when the call fails.
    async function loadApplicationStatus(token) {
        if (!token) return null;
        let res;
        try {
            res = await fetch(API + '/organizer-applications/mine', {
                headers: { Accept: 'application/json', Authorization: 'Bearer ' + token },
                credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
            });
        } catch (e) { return null; }
        if (!res.ok) return null;
        let data = null;
        try { data = await res.json(); } catch (e) { /* empty body */ }
        const app = data && data.data;
        if (!app) return { status: null, review_reason: null };
        return { status: app.status || null, review_reason: app.review_reason || null };
    }

    // Brief H item H-I2: a refused panel shows the application-aware message and the
    // become-an-organizer card for this account's own state, instead of generic gate text.
    // The caller signs out first (signedOut hides the card), so this renders after it.
    async function showGateDenial(token) {
        const app = await loadApplicationStatus(token);
        const status = app ? app.status : null;
        const reason = app ? app.review_reason : null;
        signedOut(null, true);
        banner(applicationStatusMessage(status, reason), 'bad');
        showBecomeOrganizer(status, reason);
    }

    function route() {
        const path = location.pathname.replace(/\/+$/, '');
        const prefix = PANEL + '/events/';
        if (path.indexOf(prefix) === 0) {
            const code = decodeURIComponent(path.slice(prefix.length));
            if (EVENT_CODE.test(code)) return { name: 'event', code };
        }
        return { name: 'dashboard' };
    }

    /**
     * The panel check: asks the server for a panel URL with the bearer token.
     * Returns { ok, eventId } | { denied } | { missing } | { expired } | { error }.
     */
    async function gate(path) {
        const r = await api(path, { absolute: true, html: true });
        if (r.status === 403) return { denied: true };
        if (r.status === 404) return { missing: true };
        if (!r.ok) return { error: r };
        const doc = new DOMParser().parseFromString(r.text, 'text/html');
        if (!meta('tickabo-signed-in', doc)) return { expired: true };
        return { ok: true, eventId: meta('tickabo-event-id', doc) };
    }

    async function render() {
        if (!S.token) { redirectToLogin(); return; }
        const where = route();
        const g = await gate(where.name === 'event' ? PANEL + '/events/' + where.code : PANEL);
        if (g.error) { fail(g.error); return; }
        if (g.expired) { expiredOut(); return; }
        if (g.missing) {
            history.replaceState({}, '', PANEL);
            await openDashboard();
            banner('There is no event with that code.', 'warn');
            return;
        }
        if (g.denied) {
            // On an event page a refusal means either "not an organizer" or "someone else's event".
            const panel = where.name === 'event' && !S.organizer ? await gate(PANEL) : null;
            if (where.name === 'event' && (S.organizer || (panel && panel.ok))) {
                S.organizer = true;
                history.replaceState({}, '', PANEL);
                await openDashboard();
                banner('That event belongs to another organizer.', 'bad');
                return;
            }
            // PATCH-13: refuse the panel but keep the browser's shared sign-in (this account may use /account).
            // H-I2: the refusal names this account's application state (pending / rejected + reason /
            // no application + apply path) instead of generic gate text.
            await showGateDenial(S.token);
            return;
        }
        S.organizer = true;
        if (where.name === 'event' && UUID.test(g.eventId)) await openEvent(where.code, g.eventId);
        else await openDashboard();
    }

    async function go(path) {
        if (location.pathname !== path) history.pushState({}, '', path);
        banner('');
        await render();
        window.scrollTo(0, 0);
    }

    async function login(ev) {
        ev.preventDefault();
        const email = $('loginEmail').value.trim();
        const password = $('loginPassword').value;
        $('loginPassword').value = '';
        await busy($('loginForm'), async () => {
            S.token = null;
            const r = await api('/auth/login', { method: 'POST', body: { email, password, portal: (window.TickaboSession && TickaboSession.portal ? TickaboSession.portal() : 'customer'), token_name: 'organizer-dashboard' } });
            if (r.status === 0) { banner('No connection. Check the network and try again.', 'warn'); return; }
            if (r.status !== 200 || !r.data.token) {
                banner(r.status === 429 ? 'Too many attempts. Wait a minute and try again.' : (r.status === 403 && r.data && r.data.message ? r.data.message : 'Sign-in failed. Check the email and password.'), 'bad');
                // Brief F point 8: a 403 here means "not an organizer account" — show the sign-up
                // entry (or the pending-application status) instead of leaving a dead end.
                // H-I2: the rejected reason travels in the 403 body too (review_reason).
                if (r.status === 403) showBecomeOrganizer(r.data && r.data.application_status ? r.data.application_status : null, r.data && r.data.review_reason ? r.data.review_reason : null);
                return;
            }
            if (typeof TickaboSession === 'undefined') return banner('Sign-in could not load. Refresh the page and try again.', 'bad');
            const s = await TickaboSession.adopt(r.data);
            if (s.status === 403) {
                // H-I2: the panel mount refused this sign-in — name its application state.
                await showGateDenial(r.data.token);
                return;
            }
            if (s.status !== 200) { signedOut(TickaboSession.refusal(s.status)); return; }
            await enter(s.token);
        });
    }

    async function enter(token) {
        S.token = token;
        const become = $('becomeOrganizer');
        if (become) become.hidden = true;
        banner('');
        await render();
        // Phase 4 (shared nav): render() signs the account out again when the panel refuses it, so only
        // show the nav when the sign-in survived — the server answers with this account's own area nav.
        if (S.token && S.organizer && window.TickaboPanelNav) window.TickaboPanelNav.show(S.token, logout);
    }

    async function logout() {
        S.token = null;
        await TickaboSession.signOut(); // revokes the token on the server, forgets it, signs out the other tabs
        signedOut();
    }

    // ------------------------------------------------------------------ dashboard

    async function openDashboard() {
        S.page = pageFromHash();
        show('dashboard');
        showPage(S.page);
        if (!S.me) {
            const me = await api('/auth/me');
            if (fail(me)) return;
            S.me = me.data.data || {};
            showWho(S.me);
            const orgs = (S.me.organizer_memberships || []).filter((o) => o.status === 'active');
            options('createOrg', orgs.map((o) => ({ value: o.id, label: o.name })));
            $('createOrgRow').hidden = orgs.length < 2;
            Array.from($('createForm').elements).forEach((f) => { f.disabled = orgs.length === 0; });
        }
        const loaded = await loadEvents();
        // Brief K: each loader is isolated — one failing read must not leave every
        // later section empty and its buttons looking dead.
        if (loaded) {
            for (const load of [loadKpiStats, loadSales, loadRecentOrders, loadRecentScans, loadPayouts, loadInbox]) {
                try { await load(); } catch (e) { /* that section keeps its empty state */ }
            }
            try { await loadPageData(S.page); } catch (e) { /* page data retries on next open */ }
        }
        if (loaded && !(S.me.organizer_memberships || []).some((o) => o.status === 'active')) {
            banner('Your organizer profile is not active, so new events cannot be created here.', 'warn');
        }
    }

    function statusTags(e) {
        const tags = [];
        if (e.status === 'published') tags.push(pill('Published', 'good'));
        else if (e.status === 'cancelled') tags.push(pill('Cancelled', 'bad'));
        else tags.push(pill('Draft', 'quiet'));
        const now = Date.now();
        const starts = new Date(e.starts_at).getTime();
        const ends = new Date(e.ends_at).getTime();
        if (e.status !== 'cancelled' && ends < now) tags.push(pill('Ended', 'quiet'));
        else if (e.status === 'published' && starts <= now && now <= ends) tags.push(pill('On now', 'warn'));
        return tags;
    }

    // Phase 4 first slice: KPI cards from GET /api/organizer/stats — real counts only.
    // A failed read leaves the "—" placeholders in place (never a made-up number, never
    // a blocking banner: the event list below is the page, the cards are a summary).
    // The check-in rate stays "—" while no ticket is sold (the API returns null then).
    // Named loadKpiStats (not loadStats): the scans tab already has a per-event
    // loadStats() for validation stats, and a second declaration would shadow it.
    async function loadKpiStats() {
        // The KPI tiles live on the dashboard home only; the event manage page reuses
        // the same publish controls, so there is nothing to fill there.
        if (!$('kpiRevenue')) return true;
        const r = await api('/organizer/stats');
        if (!r.ok) return false;
        const s = r.data.data || {};
        $('kpiRevenue').textContent = money(s.revenue_paid_minor || 0);
        $('kpiSold').textContent = String(s.tickets_sold || 0);
        $('kpiUpcoming').textContent = String(s.events_upcoming || 0);
        $('kpiOrders').textContent = String(s.orders_paid || 0);
        $('kpiAdmitted').textContent = String(s.tickets_admitted || 0);
        $('kpiCheckin').textContent = (s.check_in_rate === null || s.check_in_rate === undefined)
            ? '—' : Math.round(s.check_in_rate * 100) + '%';
        $('revGross').textContent = money(s.revenue_paid_minor || 0);
        $('anOrders').textContent = String(s.orders_paid || 0);
        $('anRevenue').textContent = money(s.revenue_paid_minor || 0);
        $('anSold').textContent = String(s.tickets_sold || 0);
        $('anAdmitted').textContent = String(s.tickets_admitted || 0);
        $('anEvents').textContent = (s.events_published || 0) + ' · ' + (s.events_draft || 0) + ' · ' + (s.events_total || 0);
        // Brief F point 6c: the badge counts ALL orders (the Orders page header count), not paid ones.
        sideCount('navOrders', s.orders_total || 0);
        return true;
    }

    async function loadEvents() {
        const r = await api('/organizer/events');
        if (fail(r)) return false;
        S.events = r.data.data || [];
        renderEvents();
        return true;
    }

    /** Brief F point 4: status (Published / Draft) + date filters at the top of the Events list. */
    function eventMatchesFilters(e) {
        if (S.eventFilter.status !== 'all' && e.status !== S.eventFilter.status) return false;
        if (S.eventFilter.date) {
            const d = new Date(e.starts_at);
            if (isNaN(d)) return false;
            const local = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
            if (local !== S.eventFilter.date) return false;
        }
        return true;
    }

    // Brief F point 2: the thumb is the event's cover image where one exists, else a
    // proper placeholder tile (one initial) — never the full title text again, so the
    // title no longer appears twice on a card. Shared by the Events list and the
    // overview's newest-events list.
    function eventThumb(e) {
        return e.artwork_header_url
            ? el('span', { class: 'event-thumb event-thumb--img', 'aria-hidden': 'true' }, [
                el('img', { src: e.artwork_header_url, alt: '' }),
            ])
            : el('span', { class: 'event-thumb event-thumb--none', 'aria-hidden': 'true', text: (e.title || '?').trim().charAt(0).toUpperCase() });
    }

    function renderEvents() {
        const list = $('eventList');
        list.textContent = '';
        const shown = S.events.filter(eventMatchesFilters);
        shown.forEach((e) => {
            const href = PANEL + '/events/' + e.public_code;
            const manage = el('a', { class: 'btn', href, text: 'Manage', 'aria-label': 'Manage ' + e.title, on: { click: (ev) => { ev.preventDefault(); go(href); } } });
            // MISMATCH-047: the publish controls live on the card, next to Manage, and call the
            // existing publish / approval-request endpoints (no new endpoint). Every control
            // shown here is wired; a draft with no request offers the submit control.
            const actions = el('div', { class: 'event-actions actions' }, publishButtons(e, loadEvents));
            actions.appendChild(el('a', { class: 'btn', href: PANEL + '/events/' + e.id + '/theme', text: 'Theme', 'aria-label': 'Ticket design for ' + e.title }));
            actions.appendChild(manage);
            const thumb = eventThumb(e);
            // Brief F point 2: ticket info on the card — price range, ticket types, capacity,
            // tickets sold — from the list response, no extra request.
            const summary = e.ticket_summary || {};
            const types = summary.types || [];
            const tickets = types.length === 0
                ? 'No ticket types yet.'
                : (summary.price_min_minor === summary.price_max_minor
                    ? money(summary.price_min_minor)
                    : money(summary.price_min_minor) + ' – ' + money(summary.price_max_minor))
                    + ' · ' + types.join(', ')
                    + ' · ' + (summary.capacity || 0) + ' seats · ' + (summary.sold || 0) + ' sold';
            list.appendChild(el('li', { class: 'event' }, [
                thumb,
                el('div', { class: 'event-main' }, [
                    el('h2', { class: 'event-title', text: e.title }),
                    el('div', { class: 'tags' }, [pill(e.public_code, 'mono')].concat(statusTags(e))),
                    el('p', { class: 'event-meta muted small', text: range(e.starts_at, e.ends_at) + (e.venue ? ', ' + e.venue : '') }),
                    el('p', { class: 'event-meta muted small', text: tickets }),
                ]),
                actions,
            ]));
        });
        $('eventsEmpty').hidden = S.events.length > 0;
        renderEventPages();
        options('payoutEvent', S.events.map((e) => ({ value: e.id, label: e.title })), 'Any event');
        const n = S.events.length;
        $('eventsInfo').textContent = n === 0 ? 'Nothing here yet.'
            : (shown.length === n
                ? (n >= 100 ? 'Your 100 newest events.' : n + (n === 1 ? ' event' : ' events') + ', newest first.')
                : shown.length + ' of ' + n + ' events, newest first.');
    }

    async function createEvent(ev) {
        ev.preventDefault();
        const starts = toIso($('createStarts').value);
        const ends = toIso($('createEnds').value);
        if (!starts || !ends || new Date(ends) <= new Date(starts)) { banner('The event must end after it starts.', 'warn'); return; }
        await busy($('createForm'), async () => {
            const r = await api('/organizer/events', { method: 'POST', body: {
                organizer_id: $('createOrg').value,
                title: $('createTitle').value.trim(),
                // Brief H, H-F1b: the description the public page renders; blank stays null.
                description: $('createDescription').value.trim() || null,
                venue: $('createVenue').value.trim() || null,
                starts_at: starts, ends_at: ends,
                category: $('createCategory').value || null,
            } });
            if (fail(r)) return;
            $('createForm').reset();
            // MISMATCH-047: creating the draft files its approval request automatically,
            // so the banner says so (the create response carries the filed request).
            const filed = r.data.data.approval_request && r.data.data.approval_request.status === 'pending';
            const code = r.data.data.public_code;
            // Brief E §10: step 1 is done; step 2 (tickets) continues on the new event's page.
            await go(PANEL + '/events/' + code + '?wizard=types');
            banner('Saved as a draft: ' + code + '. '
                + (filed ? 'We sent it for approval. ' : '')
                + 'Step 2: add your tickets.', 'ok');
        });
    }

    // ------------------------------------------------------------------ publishing (MISMATCH-047)

    /** The latest approval request status of an event, from the event list's own data. */
    function approvalStatus(e) { return (e.approval_request && e.approval_request.status) || null; }

    /**
     * The publish controls for one event's state. Draft + approved, or draft + admin-created -> Publish; draft +
     * pending -> a status pill + a link to the approval page; draft + rejected (or no
     * request yet, e.g. a draft from before auto-filing) -> Submit for approval; published
     * -> Unpublish; cancelled -> nothing. `onDone` re-reads the list or the event page.
     */
    function publishButtons(e, onDone) {
        const buttons = [];
        if (e.status === 'cancelled') return buttons;
        if (e.status === 'published') {
            buttons.push(el('button', { class: 'btn', type: 'button', text: 'Unpublish', on: { click: (ev) => unpublishEvent(e, onDone, ev.currentTarget) } }));
            return buttons;
        }
        const approval = approvalStatus(e);
        if (approval === 'approved' || e.admin_created) {
            buttons.push(el('button', { class: 'btn primary', type: 'button', text: 'Publish', on: { click: (ev) => publishEvent(e, onDone, ev.currentTarget) } }));
        } else if (approval === 'pending') {
            buttons.push(el('span', { class: 'pill', text: 'Approval pending' }));
            buttons.push(el('a', { class: 'btn', href: '/organizer/events/' + e.id + '/approval', text: 'View approval' }));
        } else {
            if (approval === 'rejected') buttons.push(el('span', { class: 'pill', text: 'Approval rejected' }));
            buttons.push(el('button', { class: 'btn', type: 'button', text: 'Submit for approval', on: { click: () => submitApproval(e, onDone) } }));
        }
        return buttons;
    }

    async function submitApproval(e, onDone) {
        const r = await api('/organizer/events/' + e.id + '/approval-request', { method: 'POST', body: {} });
        if (r.status === 409) { banner('This event already has an open approval request.', 'warn'); if (onDone) await onDone(); return; }
        if (fail(r)) return;
        banner('Approval requested. It will appear in the admin queue.', 'ok');
        if (onDone) await onDone();
    }

    /**
     * Audit §13 optimistic UI: flip the clicked publish control and the event's status
     * chip to the expected state at once; the change is provisional until the server
     * confirms it. Works on the event card (list page) and on the event page, where the
     * chip is the header status and the line is the Publishing card's status text.
     * Returns a rollback that restores the button, the chip and the line. The success
     * path never calls it: onDone() re-reads the event from the server and re-renders.
     */
    function optimisticPublish(btn, publishing) {
        const label = btn.textContent;
        btn.disabled = true;
        btn.textContent = publishing ? 'Publishing…' : 'Unpublishing…';
        const card = btn.closest('li.event');
        const chip = card
            ? Array.from(card.querySelectorAll('.tags .pill')).find((p) => ['Draft', 'Published', 'Cancelled'].includes(p.textContent))
            : document.getElementById('evStatus');
        const chipText = chip && chip.textContent;
        const chipClass = chip && chip.className;
        const statusLine = document.getElementById('publishStatus');
        const statusText = statusLine && statusLine.textContent;
        if (chip) { chip.textContent = publishing ? 'Published' : 'Draft'; chip.className = 'pill ' + (publishing ? 'good' : 'quiet'); }
        if (statusLine) statusLine.textContent = publishing
            ? 'Published — buyers can see this event on the public home page.'
            : 'Approved — publish it when the ticket types and gates are ready.';
        return () => {
            btn.disabled = false;
            btn.textContent = label;
            if (chip) { chip.textContent = chipText; chip.className = chipClass; }
            if (statusLine) statusLine.textContent = statusText;
        };
    }

    async function publishEvent(e, onDone, btn) {
        const rollback = btn ? optimisticPublish(btn, true) : null;
        const r = await api('/organizer/events/' + e.id + '/publish', { method: 'POST', body: {} });
        if (fail(r)) { if (rollback) rollback(); return; }
        banner('Published: ' + e.title + '. It now appears on the public home page.', 'ok');
        if (onDone) await onDone();
        await loadKpiStats(); // publishing changes the published/upcoming counts
    }

    async function unpublishEvent(e, onDone, btn) {
        const rollback = btn ? optimisticPublish(btn, false) : null;
        const r = await api('/organizer/events/' + e.id + '/unpublish', { method: 'POST', body: {} });
        if (fail(r)) { if (rollback) rollback(); return; }
        banner('Unpublished: ' + e.title + '. It no longer appears on the public home page.', 'ok');
        if (onDone) await onDone();
        await loadKpiStats(); // unpublishing changes the published/upcoming counts
    }

    // ------------------------------------------------------------------ payouts

    /** The organizer's own payout requests, newest first (GET /api/organizer/payout-requests). */
    async function loadPayouts() {
        const r = await api('/organizer/payout-requests');
        if (fail(r)) return;
        const items = r.data.data || [];
        const list = $('payoutList');
        list.textContent = '';
        items.forEach((p) => {
            const lines = [
                el('span', { class: 'payout-amount', text: money(p.amount_minor) }),
                el('span', { class: 'muted small', text: (p.method || '') + (p.event && p.event.title ? ' · ' + p.event.title : '') }),
                el('span', { class: 'muted small', text: 'Requested ' + when(p.requested_at) + ' · paid out ' + money(p.disbursed_minor || 0) + ' · remaining ' + money(p.remaining_minor || 0) }),
            ];
            (p.disbursements || []).forEach((d) => {
                lines.push(el('span', { class: 'muted small', text: 'Paid ' + money(d.amount_minor) + ' on ' + when(d.disbursed_at) + (d.note ? ' — ' + d.note : '') }));
            });
            if (p.status === 'rejected') lines.push(el('span', { class: 'muted small', text: 'Rejected ' + when(p.rejected_at) + (p.admin_note ? ' — ' + p.admin_note : '') }));
            else if (p.admin_note) lines.push(el('span', { class: 'muted small', text: 'Admin note: ' + p.admin_note }));
            list.appendChild(el('li', { class: 'payout' }, [
                el('div', { class: 'payout-main' }, lines),
                pill(label(p.status), p.status === 'sent' ? 'good' : (p.status === 'rejected' ? 'bad' : ((p.status === 'processing' || p.status === 'partial') ? 'warn' : 'quiet'))),
            ]));
        });
        $('payoutsEmpty').hidden = items.length > 0;
    }

    /** Asks for a payout (POST /api/organizer/payout-requests). The amount is typed in taka and sent as minor units. */
    async function requestPayout(ev) {
        ev.preventDefault();
        const raw = $('payoutAmount').value.trim();
        const taka = Number(raw);
        if (!raw || isNaN(taka) || taka <= 0) { banner('Enter an amount above ৳0.', 'warn'); return; }
        const minor = Math.round(taka * 100);
        if (minor < 1) { banner('Enter an amount above ৳0.', 'warn'); return; }
        const method = $('payoutMethod').value.trim();
        if (!method) { banner('Enter how the payout should be sent.', 'warn'); return; }
        const body = { amount_minor: minor, method };
        const details = $('payoutDetails').value.trim();
        if (details) body.details = details;
        const eventId = $('payoutEvent').value;
        if (eventId) body.event_id = eventId;
        await busy($('payoutForm'), async () => {
            const r = await api('/organizer/payout-requests', { method: 'POST', body });
            if (fail(r)) return;
            $('payoutForm').reset();
            await loadPayouts();
            await loadBalance();
            banner('Payout requested.', 'ok');
        });
    }

    // ------------------------------------------------------------------ balance (Brief F point 25, Group E)
    // The organizer's Balance inside Payments: total after Tickabo's share
    // (GET /api/organizer/balance), plus the per-event breakdown — per event
    // how much came in, how much Tickabo's share was, what goes to them,
    // and per category how many tickets sold. Own events only.
    // Owner rule (2026-11-26): this panel never carries pricing-terms
    // wording — the API answers in the same vocabulary
    // (platform_share_minor), and this file follows it.

    async function loadBalance() {
        const r = await api('/organizer/balance');
        if (fail(r)) return;
        const d = r.data.data || {};
        const t = d.totals || {};
        $('balTotal').textContent = money(t.available_minor !== undefined ? t.available_minor : t.balance_minor);
        $('balGross2').textContent = money(t.gross_minor);
        $('balShare2').textContent = money(t.platform_share_minor);
        if ($('balNet2')) $('balNet2').textContent = money(t.net_minor);
        $('balPayouts2').textContent = money(t.payouts_disbursed_minor !== undefined ? t.payouts_disbursed_minor : t.payouts_sent_minor);
        if ($('balReserved2')) $('balReserved2').textContent = money(t.pending_reserved_minor || 0);
        if ($('payoutAvailable')) $('payoutAvailable').textContent = money(t.available_minor !== undefined ? t.available_minor : t.balance_minor);
        if ($('payoutDisbursed')) $('payoutDisbursed').textContent = money(t.payouts_disbursed_minor || 0);
        if ($('payoutReserved')) $('payoutReserved').textContent = money(t.pending_reserved_minor || 0);
        rows('balEventsBody', d.events || [], 'No paid orders yet — nothing held.', (tr, ev) => {
            cell(tr, el('span', {}, [ev.event.title, el('span', { class: 'sub mono', text: ev.event.code })]));
            cell(tr, ev.tickets_sold, 'num');
            cell(tr, money(ev.gross_minor), 'num');
            cell(tr, money(ev.platform_share_minor), 'num');
            cell(tr, money(ev.net_minor), 'num');
            cell(tr, (ev.categories || []).map((c) => (c.ticket_type ? c.ticket_type.name : '') + ' × ' + c.tickets_sold).join(' · ') || '—');
        });
    }

    // ------------------------------------------------------------------ one event

    async function openEvent(code, id) {
        show('event');
        S.ev = { id, code, data: null };
        S.staffPage = S.ordersPage = S.ticketsPage = S.scansPage = 1;
        S.editingType = S.editingGate = null;
        S.connectCode = '';
        $('connectCode').value = '';
        $('typeEditForm').hidden = true;
        $('codeReveal').hidden = true;
        $('evTitle').textContent = code;
        $('evCode').textContent = code;
        $('evStatus').hidden = true;
        $('evMeta').textContent = '';
        if (!S.me) {
            const me = await api('/auth/me');
            if (me.ok) { S.me = me.data.data || {}; showWho(S.me); }
        }
        const r = await api(eventApi());
        if (fail(r)) return;
        const e = S.ev.data = r.data.data;
        $('evTitle').textContent = e.title;
        const tags = statusTags(e);
        const status = $('evStatus');
        status.textContent = tags[0].textContent;
        status.className = tags[0].className;
        status.hidden = false;
        $('evMeta').textContent = range(e.starts_at, e.ends_at) + (e.venue ? ', ' + e.venue : '');
        $('evCategory').value = e.category || '';
        // Brief H, H-F1b: prefill the description edit field from the stored description.
        $('evDescription').value = e.description || '';
        refreshDescriptionCounts();
        fillEventEdit(e);
        renderPublishCard();
        S.wizard = WIZARD.indexOf(new URLSearchParams(location.search).get('wizard')) >= 0 ? new URLSearchParams(location.search).get('wizard') : null;
        if (S.wizard) await wizardStep(S.wizard);
        else { $('wizard').hidden = true; await selectTab(S.tab); }
    }

    /** Re-reads the open event (status + approval request) and re-renders its header + publish card. */
    async function refreshEvent() {
        if (!S.ev) return false;
        const r = await api(eventApi());
        if (fail(r)) return false;
        const e = S.ev.data = r.data.data;
        $('evTitle').textContent = e.title;
        const tags = statusTags(e);
        const status = $('evStatus');
        status.textContent = tags[0].textContent;
        status.className = tags[0].className;
        status.hidden = false;
        $('evMeta').textContent = range(e.starts_at, e.ends_at) + (e.venue ? ', ' + e.venue : '');
        $('evCategory').value = e.category || '';
        // Brief H, H-F1b: keep the description edit field in step with the stored description.
        $('evDescription').value = e.description || '';
        refreshDescriptionCounts();
        renderPublishCard();
        // Step 5 of the wizard: keep the checklist in step with the event (e.g. after publishing).
        if (S.wizard === 'publish') await renderPublishChecklist();
        return true;
    }

    /** The Manage page's Publishing card: one line of status + the same controls as the event card. */
    function renderPublishCard() {
        const e = S.ev && S.ev.data;
        const status = $('publishStatus');
        const actions = $('publishActions');
        actions.textContent = '';
        if (!e) { status.textContent = ''; return; }
        const approval = approvalStatus(e);
        if (e.status === 'published') status.textContent = 'Published — buyers can see this event on the public home page.';
        else if (e.status === 'cancelled') status.textContent = 'Cancelled — this event can never be published again.';
        else if (e.admin_created) status.textContent = 'Admin-created — no approval needed.';
        else if (approval === 'approved') status.textContent = 'Approved — publish it when the ticket types and gates are ready.';
        else if (approval === 'pending') status.textContent = 'Approval requested — the platform team reviews it before this event can go on sale.';
        else if (approval === 'rejected') status.textContent = 'Approval was rejected — check the approval page, then submit it again.';
        else status.textContent = 'No approval request yet — submit one to start the review.';
        publishButtons(e, refreshEvent).forEach((b) => actions.appendChild(b));
    }

    /**
     * Brief E follow-up item 8: step 5 (Review & publish) as a checklist a beginner can read — tickets,
     * gates, payment, approval. Each row shows what is ready, or exactly what is still missing and which
     * step fixes it. Reads the same sources the wizard steps write: ticket types (step 2), gates +
     * ticket-to-gate bindings (step 3), chosen payment gateways (step 4), and the approval request.
     */
    async function renderPublishChecklist() {
        const list = $('publishChecklist');
        const e = S.ev && S.ev.data;
        if (!list || !e) return;
        await loadTypes();
        await loadGatesTab();
        const gw = await api(eventApi('/payment-gateways'));
        const selected = !fail(gw) ? (((gw.data || {}).data || {}).selected || []) : [];
        const types = S.types || [];
        const onSale = types.filter((t) => t.status === 'on_sale');
        const paid = types.some((t) => !t.is_complimentary && (t.price_minor || 0) > 0);
        const openGates = (S.gates || []).filter((g) => g.status === 'active');
        const bindings = S.bindings || [];
        const uncovered = bindings.filter((b) => !(b.gates || []).some((g) => openGates.some((o) => o.id === g.id)));
        const approval = approvalStatus(e);
        const items = [
            { key: 'tickets', done: onSale.length > 0,
              ok: onSale.length + ' ticket type' + (onSale.length === 1 ? '' : 's') + ' on sale.',
              missing: types.length
                  ? 'No ticket type is on sale yet — put one on sale in step 2.'
                  : 'No ticket types yet — add one in step 2.' },
            { key: 'gates', done: types.length > 0 && openGates.length > 0 && uncovered.length === 0,
              ok: 'Every ticket category has an open gate.',
              missing: !types.length
                  ? 'Add a ticket type first (step 2).'
                  : (!openGates.length
                      ? 'No gate yet — add one in step 3.'
                      : uncovered.length + ' ticket categor' + (uncovered.length === 1 ? 'y' : 'ies') + ' still need' + (uncovered.length === 1 ? 's' : '') + ' a gate — tick one in step 3.') },
            { key: 'payment', done: !paid || selected.length > 0,
              ok: paid
                  ? 'Buyers can pay with: ' + selected.map((g) => g.name || g.key).join(', ') + '.'
                  : 'Free event — no payment method needed.',
              missing: 'Paid tickets need at least one payment method — choose one in step 4.' },
            { key: 'approval', done: approval === 'approved' || !!e.admin_created,
              ok: e.admin_created ? 'Admin-created — no approval needed.' : 'Approved by the Tickabo team.',
              missing: approval === 'pending'
                  ? 'Waiting for the Tickabo team to approve this event.'
                  : (approval === 'rejected'
                      ? 'Approval was rejected — check the approval page, then submit it again.'
                      : 'No approval request yet — submit one so the Tickabo team can review it.') },
        ];
        list.hidden = false;
        items.forEach((item) => {
            const li = list.querySelector('[data-check="' + item.key + '"]');
            if (!li) return;
            li.classList.toggle('done', item.done);
            li.classList.toggle('missing', !item.done);
            li.querySelector('.mark').textContent = item.done ? '✓' : '✗';
            li.querySelector('.check-state').textContent = item.done ? item.ok : item.missing;
        });
    }

    /** Brief K: fill the Edit event form from the stored event (title, venue, dates). */
    function fillEventEdit(e) {
        if (!$('evEditTitle')) return;
        $('evEditTitle').value = e.title || '';
        $('evEditVenue').value = e.venue || '';
        $('evEditStarts').value = toLocalInput(e.starts_at);
        $('evEditEnds').value = toLocalInput(e.ends_at);
    }

    /** Brief K: save the Edit event form — only what changed, through the existing PATCH endpoint. */
    async function saveEventEdit(ev) {
        ev.preventDefault();
        if (!S.ev || !S.ev.data) return;
        const e = S.ev.data;
        const body = {};
        const title = $('evEditTitle').value.trim();
        const venue = $('evEditVenue').value.trim();
        if (!title) { banner('Enter the event name.', 'warn'); return; }
        if (title !== e.title) body.title = title;
        if (venue !== (e.venue || '')) body.venue = venue || null;
        if ($('evEditStarts').value !== toLocalInput(e.starts_at)) body.starts_at = toIso($('evEditStarts').value);
        if ($('evEditEnds').value !== toLocalInput(e.ends_at)) body.ends_at = toIso($('evEditEnds').value);
        if (!Object.keys(body).length) { banner('Nothing changed.', 'ok'); return; }
        await busy($('eventEditForm'), async () => {
            const r = await api(eventApi(), { method: 'PATCH', body });
            if (fail(r)) return;
            S.ev.data = Object.assign({}, e, r.data.data || {});
            fillEventEdit(S.ev.data);
            $('evTitle').textContent = S.ev.data.title;
            $('evMeta').textContent = range(S.ev.data.starts_at, S.ev.data.ends_at) + (S.ev.data.venue ? ', ' + S.ev.data.venue : '');
            banner('Event saved.', 'ok');
        });
    }

    /** OD-046: the event's home page category, through the existing event update endpoint. */
    async function saveCategory(ev) {
        ev.preventDefault();
        if (!S.ev || !S.ev.data) return;
        await busy($('categoryForm'), async () => {
            const r = await api(eventApi(), { method: 'PATCH', body: { category: $('evCategory').value || null } });
            if (fail(r)) { $('evCategory').value = S.ev.data.category || ''; return; }
            S.ev.data.category = r.data.data.category || null;
            banner(S.ev.data.category ? 'Category saved.' : 'Category removed.', 'ok');
        });
    }

    /** Brief H, H-F1b: the event description, through the same existing event update endpoint.
        H-F1b v2 (F1b-1): on failure leave the textarea exactly as the organizer typed it —
        fail() already shows the error banner. Resetting to the stored text would wipe their
        work (e.g. on a weak mobile connection). Only overwrite on success (prefill below). */
    async function saveDescription(ev) {
        ev.preventDefault();
        if (!S.ev || !S.ev.data) return;
        await busy($('descriptionForm'), async () => {
            const r = await api(eventApi(), { method: 'PATCH', body: { description: $('evDescription').value.trim() || null } });
            if (fail(r)) return;
            S.ev.data.description = r.data.data.description || null;
            banner(S.ev.data.description ? 'Description saved.' : 'Description removed.', 'ok');
        });
    }

    /** Brief H, H-F1b v2 (F1b-5): "1,240 / 5,000" counter under a description field. */
    function refreshDescriptionCounts() {
        [['createDescription', 'createDescriptionCount'], ['evDescription', 'evDescriptionCount']].forEach(([ta, out]) => {
            const t = $(ta); const o = $(out);
            if (t && o) o.textContent = t.value.length.toLocaleString('en-US') + ' / 5,000';
        });
    }

    function bindDescriptionCounts() {
        ['createDescription', 'evDescription'].forEach((id) => { const t = $(id); if (t) t.addEventListener('input', refreshDescriptionCounts); });
        refreshDescriptionCounts();
    }

    const loaders = {
        types: loadTypes, gates: loadGatesTab, codes: loadCodes, staff: loadStaff,
        orders: loadOrdersTab, scans: loadScansTab, artwork: loadArtwork, theme: loadTheme, gateways: loadGateways,
    };

    async function selectTab(name) {
        S.tab = TABS.indexOf(name) >= 0 ? name : 'types';
        document.querySelectorAll('#view-event .tab[data-tab]').forEach((t) => {
            if (t.dataset.tab === S.tab) t.setAttribute('aria-current', 'true'); else t.removeAttribute('aria-current');
        });
        // A tab under Advanced settings opens that fold, so the picked section is never hidden inside it.
        if (['staff', 'artwork', 'theme'].indexOf(S.tab) >= 0) $('advancedSettings').open = true;
        TABS.forEach((t) => { $('panel-' + t).hidden = t !== S.tab; });
        await loaders[S.tab]();
        // Admin–organizer sync (Phase 4, p4-4; MISMATCH-030): the staff tab re-fetches on open, and
        // while it stays open it polls every 30 s, so an admin's answer appears without a reload.
        // Any other tab stops the poll. A tick never runs while the reason dialog is open.
        stopConnectPoll();
        if (S.tab === 'staff') {
            S.connectTimer = setInterval(() => {
                if (S.token && !document.hidden && !document.querySelector('dialog[open]')) loadConnect();
            }, 30000);
        }
    }

    function stopConnectPoll() {
        if (S.connectTimer !== null) { clearInterval(S.connectTimer); S.connectTimer = null; }
    }

    /** Every gate of the event (active and closed); several tabs need the names. */
    async function fetchGates() {
        const r = await api(eventApi('/gates'));
        if (fail(r)) return false;
        S.gates = r.data.data || [];
        return true;
    }

    function gateName(id) {
        const g = S.gates.find((x) => x.id === id);
        return g ? g.name : 'Unknown gate';
    }

    function activeGateOptions() {
        return S.gates.filter((g) => g.status === 'active').map((g) => ({ value: g.id, label: g.name }));
    }

    function pager(prefix, page, lastPage, total, info) {
        $(prefix + 'Prev').disabled = page <= 1;
        $(prefix + 'Next').disabled = page >= lastPage;
        if (info) $(prefix + 'Info').textContent = total ? ('Page ' + page + ' of ' + lastPage + ', ' + total + ' in total.') : '';
    }

    // ---- ticket types

    function saleWindow(t) {
        if (!t.sale_starts_at && !t.sale_ends_at) return 'No sale dates';
        return (t.sale_starts_at ? when(t.sale_starts_at) : 'Now') + ' to ' + (t.sale_ends_at ? when(t.sale_ends_at) : 'no end');
    }

    async function loadTypes() {
        const r = await api(eventApi('/inventory'));
        if (fail(r)) return false;
        S.types = r.data.data || [];
        const t = r.data.totals || {};
        $('typesTotals').textContent = S.types.length
            ? (t.total + ' tickets in total: ' + t.sold + ' sold, ' + t.reserved + ' held for payment, ' + t.available + ' left.')
            : '';
        rows('typesBody', S.types, 'No ticket types yet. Add the first one with the form on this page.', (tr, type) => {
            cell(tr, type.name);
            cell(tr, type.status === 'on_sale' ? pill('On sale', 'good') : pill('Inactive', 'quiet'));
            cell(tr, type.is_complimentary ? 'Free' : money(type.price_minor), 'num');
            cell(tr, type.total_quantity, 'num');
            cell(tr, type.sold_quantity, 'num');
            cell(tr, type.reserved_quantity, 'num');
            cell(tr, type.available, 'num');
            cell(tr, type.max_per_order, 'num');
            cell(tr, saleWindow(type), 'small');
            const actions = cell(tr, '', 'actions-cell');
            actions.appendChild(el('button', { class: 'btn small', type: 'button', text: 'Edit', 'aria-label': 'Edit ' + type.name, on: { click: () => editType(type) } }));
            if (type.status === 'on_sale') {
                actions.appendChild(el('button', { class: 'btn small danger', type: 'button', text: 'Deactivate', 'aria-label': 'Deactivate ' + type.name, on: { click: () => deactivateType(type) } }));
            }
        });
        return true;
    }

    function editType(type) {
        S.editingType = type;
        $('typeEditTitle').textContent = 'Edit ' + type.name;
        $('typeEditName').value = type.name;
        $('typeEditPrice').value = (type.price_minor / 100).toString();
        $('typeEditTotal').value = type.total_quantity;
        $('typeEditMax').value = type.max_per_order;
        $('typeEditStarts').value = toLocalInput(type.sale_starts_at);
        $('typeEditEnds').value = toLocalInput(type.sale_ends_at);
        $('typeEditForm').hidden = false;
        $('typeEditName').focus();
    }

    async function saveType(ev) {
        ev.preventDefault();
        const type = S.editingType;
        if (!type) return;
        // Only what changed is sent: the API refuses a price or sale-date change once tickets are sold or held.
        const body = {};
        const name = $('typeEditName').value.trim();
        const price = Math.round(parseFloat($('typeEditPrice').value) * 100);
        const total = parseInt($('typeEditTotal').value, 10);
        const max = parseInt($('typeEditMax').value, 10);
        if (!name) { banner('Enter a name for this ticket type.', 'warn'); return; }
        if (name !== type.name) body.name = name;
        if (price !== type.price_minor) body.price_minor = price;
        if (total !== type.total_quantity) body.total_quantity = total;
        if (max !== type.max_per_order) body.max_per_order = max;
        if ($('typeEditStarts').value !== toLocalInput(type.sale_starts_at)) body.sale_starts_at = toIso($('typeEditStarts').value);
        if ($('typeEditEnds').value !== toLocalInput(type.sale_ends_at)) body.sale_ends_at = toIso($('typeEditEnds').value);
        if ([price, total, max].some((n) => !Number.isFinite(n))) { banner('Enter whole numbers for quantity and a valid price.', 'warn'); return; }
        if (!Object.keys(body).length) { $('typeEditForm').hidden = true; S.editingType = null; return; }
        await busy($('typeEditForm'), async () => {
            const r = await api(eventApi('/ticket-types/' + type.id), { method: 'PATCH', body });
            if (fail(r)) return;
            $('typeEditForm').hidden = true;
            S.editingType = null;
            if (await loadTypes()) banner('Saved ' + (body.name || type.name) + '.', 'ok');
        });
    }

    async function deactivateType(type) {
        if (!window.confirm('Deactivate "' + type.name + '"? It stops being sold. This only works while nothing is sold or held.')) return;
        const r = await api(eventApi('/ticket-types/' + type.id + '/deactivate'), { method: 'POST' });
        if (fail(r)) return;
        if (await loadTypes()) banner('Deactivated ' + type.name + '.', 'ok');
    }

    async function addType(ev) {
        ev.preventDefault();
        const body = {
            name: $('typeName').value.trim(),
            price_minor: Math.round(parseFloat($('typePrice').value) * 100),
            total_quantity: parseInt($('typeTotal').value, 10),
        };
        if (!Number.isFinite(body.price_minor) || !Number.isFinite(body.total_quantity)) { banner('Enter a valid price and a whole-number quantity.', 'warn'); return; }
        if ($('typeMax').value) body.max_per_order = parseInt($('typeMax').value, 10);
        if ($('typeStarts').value) body.sale_starts_at = toIso($('typeStarts').value);
        if ($('typeEnds').value) body.sale_ends_at = toIso($('typeEnds').value);
        // Brief E §10: a beginner leaves the sale dates (Advanced settings) empty — sell from now until the event
        // starts, so the event can be published without a second trip to this form.
        const evStart = S.ev && S.ev.data && S.ev.data.starts_at;
        if (!body.sale_starts_at && evStart && new Date(evStart) > new Date()) body.sale_starts_at = new Date().toISOString();
        if (!body.sale_ends_at && evStart && new Date(evStart) > new Date()) body.sale_ends_at = new Date(evStart).toISOString();
        await busy($('typeForm'), async () => {
            const r = await api(eventApi('/ticket-types'), { method: 'POST', body });
            if (fail(r)) return;
            $('typeForm').reset();
            if (await loadTypes()) banner('Added ' + body.name + '.', 'ok');
        });
    }

    // ---- gates

    // ---- Brief E §6 / OD-049: which gate lets in which ticket category (GET/PUT …/ticket-type-gates)

    async function loadBindings() {
        const r = await api(eventApi('/ticket-type-gates'));
        const grid = $('assignGrid');
        grid.textContent = '';
        $('assignAllBtn').hidden = true;
        if (!r.ok) { $('bindingsInfo').textContent = 'Gate assignment could not be loaded.'; return; }
        S.bindings = r.data.data || [];
        const open = S.gates.filter((g) => g.status === 'active');
        if (!S.bindings.length) { grid.appendChild(el('p', { class: 'muted small', text: 'No ticket categories yet. Add them on the Tickets tab first.' })); }
        else if (!open.length) { grid.appendChild(el('p', { class: 'muted small', text: 'Add a gate above first, then tick which tickets use it.' })); }
        else {
            S.bindings.forEach((b) => {
                const chosen = b.gates.map((g) => g.id);
                const row = el('div', { class: 'assign-row' + (chosen.length ? '' : ' is-missing'), 'data-type': b.ticket_type.id }, [el('b', { text: b.ticket_type.name })]);
                open.forEach((g) => {
                    const box = el('input', { type: 'checkbox', value: g.id, 'aria-label': b.ticket_type.name + ' uses ' + g.name });
                    box.checked = chosen.indexOf(g.id) >= 0;
                    row.appendChild(el('label', {}, [box, g.name]));
                });
                grid.appendChild(row);
            });
            // A quick way for the usual case: one gate for every ticket category.
            if (open.length === 1) {
                $('assignAllBtn').textContent = 'Use ' + open[0].name + ' for all tickets';
                $('assignAllBtn').dataset.gate = open[0].id;
                $('assignAllBtn').hidden = false;
            }
        }
        const missing = S.bindings.filter((b) => !b.gates.length).map((b) => b.ticket_type.name);
        $('bindingsInfo').textContent = missing.length
            ? 'Still needs a gate: ' + missing.join(', ') + '. The event cannot be published until every ticket category has a gate.'
            : (S.bindings.length ? 'Every ticket category has a gate.' : '');
    }

    function bindingsFromGrid() {
        return Array.from(document.querySelectorAll('#assignGrid .assign-row')).map((row) => ({
            ticket_type_id: row.dataset.type,
            gate_ids: Array.from(row.querySelectorAll('input[type="checkbox"]:checked')).map((i) => i.value),
        }));
    }

    async function saveBindings(ev) {
        if (ev) ev.preventDefault();
        const bindings = bindingsFromGrid();
        if (!bindings.length) { banner('Add a ticket category and a gate first.', 'warn'); return; }
        // OD-049: one gate for several categories is allowed — ticking it is the organizer's permission for that
        // gate's staff to scan all of them. Say so before saving, in plain words.
        const perGate = {};
        bindings.forEach((b) => b.gate_ids.forEach((g) => { perGate[g] = (perGate[g] || 0) + 1; }));
        const shared = Object.keys(perGate).filter((g) => perGate[g] > 1).map(gateName);
        await busy($('assignForm'), async () => {
            const r = await api(eventApi('/ticket-type-gates'), { method: 'PUT', body: { bindings } });
            if (fail(r)) return;
            await loadBindings();
            const missing = (S.bindings || []).filter((b) => !b.gates.length).length;
            banner('Gates saved.' + (shared.length ? ' Staff at ' + shared.join(', ') + ' can scan all the ticket categories ticked for it.' : '')
                + (missing ? '' : ' Every ticket category has a gate now.'), missing ? 'warn' : 'ok');
        });
    }

    async function assignAllToOneGate() {
        const gateId = $('assignAllBtn').dataset.gate;
        document.querySelectorAll('#assignGrid .assign-row input[type="checkbox"]').forEach((i) => { i.checked = i.value === gateId; });
        await saveBindings();
    }

    async function loadGatesTab() {
        if (!(await fetchGates())) return false;
        await loadBindings();
        rows('gatesBody', S.gates, 'No gates yet. Add one for each entrance.', (tr, g) => {
            if (S.editingGate === g.id) {
                const input = el('input', { class: 'input', type: 'text', maxlength: '100', value: g.name, 'aria-label': 'Gate name' });
                const save = () => renameGate(g, input.value.trim());
                input.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); save(); } });
                cell(tr, input);
                cell(tr, g.status === 'active' ? pill('Open', 'good') : pill('Closed', 'quiet'));
                const a = cell(tr, '', 'actions-cell');
                a.appendChild(el('button', { class: 'btn small primary', type: 'button', text: 'Save', on: { click: save } }));
                a.appendChild(el('button', { class: 'btn small ghost', type: 'button', text: 'Cancel', on: { click: () => { S.editingGate = null; loadGatesTab(); } } }));
                setTimeout(() => input.focus(), 0);
                return;
            }
            cell(tr, g.name);
            cell(tr, g.status === 'active' ? pill('Open', 'good') : pill('Closed', 'quiet'));
            const a = cell(tr, '', 'actions-cell');
            a.appendChild(el('button', { class: 'btn small', type: 'button', text: 'Rename', 'aria-label': 'Rename ' + g.name, on: { click: () => { S.editingGate = g.id; loadGatesTab(); } } }));
            if (g.status === 'active') {
                a.appendChild(el('button', { class: 'btn small danger', type: 'button', text: 'Deactivate', 'aria-label': 'Deactivate ' + g.name, on: { click: () => deactivateGate(g) } }));
            }
        });
        return true;
    }

    async function addGate(ev) {
        ev.preventDefault();
        const name = $('gateName').value.trim();
        await busy($('gateForm'), async () => {
            const r = await api(eventApi('/gates'), { method: 'POST', body: { name } });
            if (fail(r)) return;
            $('gateForm').reset();
            if (await loadGatesTab()) banner('Added gate ' + name + '.', 'ok');
        });
    }

    async function renameGate(g, name) {
        if (!name || name === g.name) { S.editingGate = null; await loadGatesTab(); return; }
        const r = await api(eventApi('/gates/' + g.id), { method: 'PATCH', body: { name } });
        if (fail(r)) return;
        S.editingGate = null;
        if (await loadGatesTab()) banner('Renamed the gate to ' + name + '.', 'ok');
    }

    async function deactivateGate(g) {
        if (!window.confirm('Deactivate "' + g.name + '"? Nobody can scan at a closed gate, and it cannot be opened again from here.')) return;
        const r = await api(eventApi('/gates/' + g.id + '/deactivate'), { method: 'POST' });
        if (fail(r)) return;
        if (await loadGatesTab()) banner('Deactivated ' + g.name + '.', 'ok');
    }

    // ---- gate codes

    const codeKinds = { active: 'good', revoked: 'bad', expired: 'quiet', replaced: 'quiet' };

    async function loadCodes() {
        if (!(await fetchGates())) return false;
        options('codeGate', activeGateOptions(), S.gates.length ? 'Choose a gate' : 'Add a gate first');
        const r = await api(eventApi('/gate-codes'));
        if (fail(r)) return false;
        rows('codesBody', r.data.data || [], 'No gate codes yet.', (tr, c) => {
            cell(tr, gateName(c.gate_id));
            // Brief E §7: an active code is always shown, with a copy button.
            if (c.code) {
                cell(tr, el('span', { class: 'code-cell' }, [
                    el('span', { class: 'mono', text: c.code }),
                    el('button', { class: 'btn small', type: 'button', text: 'Copy', 'aria-label': 'Copy the code for ' + gateName(c.gate_id), on: { click: () => copyText(c.code, 'Code copied.') } }),
                ]));
            } else {
                cell(tr, c.status === 'active' ? 'Issue a new code to see it here' : '—', 'muted small');
            }
            cell(tr, pill(label(c.status), codeKinds[c.status] || 'quiet'));
            cell(tr, when(c.expires_at));
            cell(tr, c.join_count, 'num');
            cell(tr, when(c.created_at));
            const a = cell(tr, '', 'actions-cell');
            if (c.status !== 'revoked') {
                a.appendChild(el('button', { class: 'btn small danger', type: 'button', text: 'Revoke', 'aria-label': 'Revoke the code for ' + gateName(c.gate_id), on: { click: () => revokeCode(c) } }));
            }
        });
        return true;
    }

    async function copyText(text, done) {
        try { await navigator.clipboard.writeText(text); banner(done, 'ok'); }
        catch (e) { banner('Could not copy. Select the code and copy it by hand.', 'warn'); }
    }

    async function issueCode(ev) {
        ev.preventDefault();
        const gateId = $('codeGate').value;
        if (!gateId) { banner('Choose a gate for the code.', 'warn'); return; }
        const body = { gate_id: gateId };
        if ($('codeExpires').value) body.expires_at = toIso($('codeExpires').value);
        await busy($('codeForm'), async () => {
            const r = await api(eventApi('/gate-codes'), { method: 'POST', body });
            if (fail(r)) return;
            const c = r.data.data;
            $('codeForm').reset();
            await loadCodes();
            banner('');
            $('codeRevealGate').textContent = gateName(c.gate_id);
            $('codeRevealCode').textContent = c.code;
            $('codeRevealUrl').textContent = c.scanner_url || '';
            $('codeReveal').hidden = false;
            $('codeReveal').scrollIntoView({ block: 'nearest' });
        });
    }

    async function revokeCode(c) {
        const reason = await askReason('Revoke this Gate Code?', 'The code stops working, and everyone who joined ' + gateName(c.gate_id) + ' with it stops scanning straight away.');
        if (!reason) return;
        const r = await api(eventApi('/gate-codes/' + c.id + '/revoke'), { method: 'POST', body: { reason } });
        if (fail(r)) return;
        const removed = r.data.data.assignments_revoked || 0;
        if (await loadCodes()) banner('Code revoked. ' + removed + (removed === 1 ? ' person was' : ' people were') + ' removed from the gate.', 'ok');
    }

    // ---- staff connect requests (OD-047)

    /** People who tapped "connect as staff" in the scanner app. S.connectCode keeps a code-found request in the list. */
    async function loadConnect() {
        const r = await api(eventApi('/connect-requests' + (S.connectCode ? '?code=' + encodeURIComponent(S.connectCode) : '')));
        if (fail(r)) return false;
        const meta = r.data.meta || {};
        $('connectLink').textContent = meta.staff_link || '';
        const gates = activeGateOptions();
        rows('connectBody', r.data.data || [], 'No connect requests are waiting.', (tr, c) => {
            cell(tr, el('span', {}, [c.user.name || 'Unknown', el('span', { class: 'sub', text: c.user.email || '' })]));
            cell(tr, c.device_name || 'Phone');
            cell(tr, c.code, 'mono');
            cell(tr, when(c.created_at), 'small');
            const actions = document.createElement('td');
            actions.className = 'actions-cell';
            if (c.status === 'approved') {
                cell(tr, el('span', {}, [(c.gate && c.gate.name) || '', el('span', { class: 'sub', text: 'Approved. Waiting for the phone.' })]));
                actions.appendChild(el('button', { class: 'btn small danger', type: 'button', text: 'Take back', 'aria-label': 'Take back the yes for ' + (c.user.name || 'this person'), on: { click: () => declineConnect(c, true) } }));
            } else {
                const pick = el('select', { class: 'input', 'aria-label': 'Gate for ' + (c.user.name || 'this person') });
                pick.appendChild(el('option', { value: '', text: gates.length ? 'Choose a gate' : 'Add a gate first' }));
                gates.forEach((g) => pick.appendChild(el('option', { value: g.value, text: g.label })));
                if (gates.length === 1) pick.value = gates[0].value;
                cell(tr, pick);
                actions.appendChild(el('button', { class: 'btn small primary', type: 'button', text: 'Approve', 'aria-label': 'Approve ' + (c.user.name || 'this person'), on: { click: () => approveConnect(c, pick.value) } }));
                actions.appendChild(document.createTextNode(' '));
                actions.appendChild(el('button', { class: 'btn small danger', type: 'button', text: 'Decline', 'aria-label': 'Decline ' + (c.user.name || 'this person'), on: { click: () => declineConnect(c, false) } }));
            }
            tr.appendChild(actions);
        });
        if (S.connectCode && meta.code_found === false) banner('No waiting request has that code. Check it on the person\'s phone.', 'warn');
        return true;
    }

    async function approveConnect(c, gateId) {
        if (!gateId) { banner('Choose the gate this person will scan at.', 'warn'); return; }
        const body = { gate_id: gateId };
        if (S.connectCode) body.code = S.connectCode;
        const r = await api(eventApi('/connect-requests/' + c.id + '/approve'), { method: 'POST', body });
        if (fail(r)) return;
        S.connectCode = '';
        $('connectCode').value = '';
        if (await loadConnect()) banner('Approved ' + (c.user.name || 'the request') + ' for ' + gateName(gateId) + '. Their phone finishes the setup by itself; they then appear in the staff list.', 'ok');
    }

    async function declineConnect(c, takeBack) {
        const who = c.user.name || 'this person';
        const reason = await askReason(takeBack ? 'Take back the yes for ' + who + '?' : 'Decline ' + who + '?',
            takeBack ? 'Their phone has not finished the setup yet, so nothing was granted. They can ask again.' : 'They are told the request was declined (not your reason) and can ask again.');
        if (!reason) return;
        const body = { reason };
        if (S.connectCode) body.code = S.connectCode;
        const r = await api(eventApi('/connect-requests/' + c.id + '/decline'), { method: 'POST', body });
        if (fail(r)) return;
        S.connectCode = '';
        $('connectCode').value = '';
        if (await loadConnect()) banner(takeBack ? 'Taken back. Nothing was granted.' : 'Request declined.', 'ok');
    }

    async function findConnect(ev) {
        ev.preventDefault();
        S.connectCode = $('connectCode').value.trim();
        banner('');
        await busy($('connectFind'), loadConnect);
    }

    // ---- staff connection requests inbox (Phase 4, Brief B §3B)

    /** The same visible rows as the per-event Staff tab and the admin console, across all of the organizer's own
        events. Re-read on every open and on Refresh, so a request answered in the admin console (or another tab) does
        not sit stale here. Brief H H-D1: a first-timer's request from plain /scanner (no event named) is listed here
        as "No event yet" — pick one of your events + a gate to approve it. Approve / Decline call the existing
        per-event endpoints — the one shared record. */
    async function loadInbox() {
        const r = await api('/organizer/connect-requests' + (S.inboxCode ? '?code=' + encodeURIComponent(S.inboxCode) : ''));
        if (fail(r)) return false;
        const meta = r.data.meta || {};
        const list = r.data.data || [];
        const own = S.events.filter((e) => e.status !== 'cancelled');
        rows('inboxBody', list, 'No connect requests are waiting.', (tr, c) => {
            cell(tr, el('span', {}, [c.user.name || 'Unknown', el('span', { class: 'sub', text: c.user.email || '' })]));
            const ev = c.requested_event || c.event;
            cell(tr, ev ? el('span', {}, [ev.title, el('span', { class: 'sub', text: ev.code })]) : 'No event yet', 'small');
            cell(tr, c.device_name || 'Phone');
            cell(tr, c.code, 'mono');
            cell(tr, when(c.created_at), 'small');
            cell(tr, c.status === 'approved' ? 'Approved — waiting for the phone' : 'Waiting', 'small');
            const actions = el('td', { class: 'actions-cell' });
            if (c.status === 'approved') {
                cell(tr, (c.gate && c.gate.name) || '', 'small');
                const target = c.event || c.requested_event;
                if (target) actions.appendChild(el('button', { class: 'btn small danger', type: 'button', text: 'Take back', on: { click: () => inboxDecline(c, target.id, true) } }));
            } else {
                // Gate picker: this event's active gates; a request with no event yet first needs one of your events.
                const evPick = el('select', { class: 'input', 'aria-label': 'Event for ' + (c.user.name || 'this person') });
                const gatePick = el('select', { class: 'input', 'aria-label': 'Gate for ' + (c.user.name || 'this person') });
                const fillGates = async (eventId) => {
                    gatePick.textContent = '';
                    gatePick.appendChild(el('option', { value: '', text: eventId ? 'Loading gates…' : 'Pick an event' }));
                    if (!eventId) return;
                    const g = await api('/organizer/events/' + eventId + '/gates');
                    const gates = g.ok ? (g.data.data || []).filter((x) => x.status === 'active') : [];
                    gatePick.textContent = '';
                    gatePick.appendChild(el('option', { value: '', text: gates.length ? 'Choose a gate' : 'Add a gate first' }));
                    gates.forEach((x) => gatePick.appendChild(el('option', { value: x.id, text: x.name })));
                    if (gates.length === 1) gatePick.value = gates[0].id;
                };
                const box = el('span', {});
                if (!ev) {
                    evPick.appendChild(el('option', { value: '', text: own.length ? 'Choose an event' : 'No events yet' }));
                    own.forEach((e) => evPick.appendChild(el('option', { value: e.id, text: e.title })));
                    evPick.addEventListener('change', () => fillGates(evPick.value));
                    box.appendChild(evPick);
                }
                box.appendChild(gatePick);
                cell(tr, box);
                fillGates(ev ? ev.id : '');
                const eventId = () => (ev ? ev.id : evPick.value);
                actions.appendChild(el('button', { class: 'btn small primary', type: 'button', text: 'Approve', 'aria-label': 'Approve ' + (c.user.name || 'this person'), on: { click: () => inboxApprove(c, eventId(), gatePick.value) } }));
                actions.appendChild(document.createTextNode(' '));
                actions.appendChild(el('button', { class: 'btn small danger', type: 'button', text: 'Decline', 'aria-label': 'Decline ' + (c.user.name || 'this person'), on: { click: () => inboxDecline(c, eventId(), false) } }));
            }
            tr.appendChild(actions);
        });
        const waiting = list.filter((c) => c.status !== 'approved').length;
        sideCount('navInbox', waiting);
        $('inboxInfo').textContent = list.length === 0 ? '' : list.length + (list.length === 1 ? ' request' : ' requests') + ' across your events.';
        if (S.inboxCode && meta.code_found === false) banner('No waiting request has that code. Check it on the person\'s phone.', 'warn');
        return true;
    }

    async function inboxApprove(c, eventId, gateId) {
        if (!eventId) { banner('Pick the event this person will work at.', 'warn'); return; }
        if (!gateId) { banner('Choose the gate this person will scan at.', 'warn'); return; }
        const body = { gate_id: gateId };
        if (S.inboxCode) body.code = S.inboxCode;
        const r = await api('/organizer/events/' + eventId + '/connect-requests/' + c.id + '/approve', { method: 'POST', body });
        if (fail(r)) return;
        S.inboxCode = '';
        $('inboxCode').value = '';
        if (await loadInbox()) banner('Approved ' + (c.user.name || 'the request') + '. Their phone finishes the setup by itself; the admin console shows the same answer.', 'ok');
    }

    async function inboxDecline(c, eventId, takeBack) {
        if (!eventId) { banner('Pick the event this request is about first.', 'warn'); return; }
        const who = c.user.name || 'this person';
        const reason = await askReason(takeBack ? 'Take back the yes for ' + who + '?' : 'Decline ' + who + '?',
            takeBack ? 'Their phone has not finished the setup yet, so nothing was granted. They can ask again.' : 'They are told the request was declined (not your reason) and can ask again.');
        if (!reason) return;
        const body = { reason };
        if (S.inboxCode) body.code = S.inboxCode;
        const r = await api('/organizer/events/' + eventId + '/connect-requests/' + c.id + '/decline', { method: 'POST', body });
        if (fail(r)) return;
        S.inboxCode = '';
        $('inboxCode').value = '';
        if (await loadInbox()) banner(takeBack ? 'Taken back. Nothing was granted.' : 'Request declined.', 'ok');
    }

    async function findInbox(ev) {
        ev.preventDefault();
        S.inboxCode = $('inboxCode').value.trim();
        banner('');
        await busy($('inboxFind'), loadInbox);
    }

    // ---- staff

    async function loadStaff() {
        if (!(await fetchGates())) return false;
        options('staffGate', activeGateOptions(), S.gates.length ? 'Choose a gate' : 'Add a gate first');
        options('teamGate', activeGateOptions(), S.gates.length ? 'Choose a gate' : 'Add a gate first');
        await loadTeam();
        if (!(await loadConnect())) return false;
        const r = await api(eventApi('/staff?per_page=50&page=' + S.staffPage));
        if (fail(r)) return false;
        const list = r.data.data || [];
        const m = r.data.meta || {};
        pager('staff', m.current_page || 1, m.last_page || 1, m.total || 0, true);
        rows('staffBody', list, 'Nobody is assigned to scan at this event yet.', (tr, a) => {
            cell(tr, el('span', {}, [a.user.name, el('span', { class: 'sub', text: a.user.email })]));
            cell(tr, a.gate.name);
            cell(tr, a.device ? a.device.name : 'Phone not connected yet');
            cell(tr, a.status === 'active' ? pill('Active', 'good') : pill('Removed', 'quiet'));
            cell(tr, a.starts_at || a.ends_at ? ((a.starts_at ? when(a.starts_at) : 'Any time') + ' to ' + (a.ends_at ? when(a.ends_at) : 'no end')) : 'Any time', 'small');
            const c = cell(tr, '', 'actions-cell');
            if (a.status === 'active') {
                c.appendChild(el('button', { class: 'btn small danger', type: 'button', text: 'Remove', 'aria-label': 'Remove ' + a.user.name, on: { click: () => revokeStaff(a) } }));
            }
        });
        const people = {};
        list.forEach((a) => { people[a.user.id] = a.user.name + ' (' + a.user.email + ')'; });
        options('staffUser', Object.keys(people).map((id) => ({ value: id, label: people[id] })), 'Choose a person');

        // Approved devices of this organizer. Read through the existing device list, which an organizer may use for own devices.
        const d = await api('/admin/devices?status=approved&per_page=100');
        const devices = d.ok ? (d.data.data || []).filter((x) => !x.organizer_id || x.organizer_id === S.ev.data.organizer_id) : [];
        options('staffDevice', devices.map((x) => ({ value: x.id, label: x.name })), devices.length ? 'Choose a device' : 'No approved device yet');
        return true;
    }


    // ---- Brief N item 11: Organizer Team (create staff + slips; self-register accept/reject)
    function showSlips(slips) {
        const list = $('teamSlipList');
        list.textContent = '';
        slips.forEach((slip) => {
            const box = el('div', { class: 'staff-slip' });
            box.appendChild(el('h4', { text: slip.event.title + ' (' + slip.event.code + ') — ' + slip.gate.name }));
            box.appendChild(el('p', { text: 'Staff: ' + slip.name }));
            box.appendChild(el('p', {}, ['Login ID: ', el('span', { class: 'mono', text: slip.login_id })]));
            box.appendChild(el('p', {}, ['Password: ', el('span', { class: 'mono', text: slip.password })]));
            box.appendChild(el('p', {}, ['Sign in (Staff tab): ', el('span', { class: 'mono', text: slip.login_url })]));
            list.appendChild(box);
        });
        $('teamSlips').hidden = !slips.length;
    }
    // Brief N2 C: Team-page create-staff (event + gate pickers, slips shown once).
    async function loadTeamPage() {
        if (!S.events || !S.events.length) await loadEvents();
        options('tpEvent', (S.events || []).map((e) => ({ value: e.id, label: e.title + ' (' + (e.public_code || e.code || '') + ')' })), (S.events || []).length ? 'Choose an event' : 'No events yet');
        await loadTeamPageGates();
    }
    async function loadTeamPageGates() {
        const id = $('tpEvent').value;
        if (!id) { options('tpGate', [], 'Choose an event first'); return; }
        const r = await api('/organizer/events/' + id + '/gates');
        const gates = r.ok ? (r.data.data || []).filter((g) => g.status === 'active' || !g.status) : [];
        options('tpGate', gates.map((g) => ({ value: g.id, label: g.name })), gates.length ? 'Choose a gate' : 'Add a gate on the event page first');
    }
    async function createTeamPageStaff(ev) {
        ev.preventDefault();
        if (!$('tpEvent').value) { banner('Choose an event.', 'warn'); return; }
        if (!$('tpGate').value) { banner('Choose a gate.', 'warn'); return; }
        const body = { gate_id: $('tpGate').value, count: Number($('tpCount').value || 1) };
        if ($('tpName').value.trim()) body.name = $('tpName').value.trim();
        await busy($('teamPageForm'), async () => {
            const r = await api('/organizer/events/' + $('tpEvent').value + '/team', { method: 'POST', body });
            if (fail(r)) return;
            const slips = (r.data.data && r.data.data.slips) || r.data.slips || [];
            const list = $('tpSlipList'); list.textContent = '';
            slips.forEach((slip) => {
                const box = el('div', { class: 'staff-slip' });
                box.appendChild(el('h4', { text: slip.event.title + ' (' + slip.event.code + ') — ' + slip.gate.name }));
                box.appendChild(el('p', { text: 'Staff: ' + slip.name }));
                box.appendChild(el('p', {}, ['Login ID: ', el('span', { class: 'mono', text: slip.login_id })]));
                box.appendChild(el('p', {}, ['Password: ', el('span', { class: 'mono', text: slip.password })]));
                box.appendChild(el('p', {}, ['Sign in (Staff tab): ', el('span', { class: 'mono', text: slip.login_url })]));
                list.appendChild(box);
            });
            $('tpSlips').hidden = !slips.length;
            banner(slips.length ? 'Staff created. Print the slips now — passwords are shown once.' : 'Staff created.', 'ok');
        });
    }
    async function loadTeam() {
        const r = await api(eventApi('/team'));
        if (!r.ok) return false;
        $('teamEventCode').textContent = (r.data.meta && r.data.meta.event_code) || '';
        const gates = activeGateOptions();
        rows('teamBody', r.data.data || [], 'No team staff yet. Create staff above, or staff can self-register with the event code.', (tr, m) => {
            cell(tr, el('span', {}, [m.user.name, el('span', { class: 'sub', text: m.user.email + (m.user.phone ? ' · ' + m.user.phone : '') })]));
            cell(tr, m.source === 'organizer_created' ? 'Created by you' : 'Self-registered', 'small');
            cell(tr, m.staff_frozen ? pill('Frozen', 'bad') : (m.status === 'active' ? pill('Active', 'good') : (m.status === 'pending' ? pill('Pending', 'warn') : pill('Rejected', 'quiet'))));
            const actions = el('td', { class: 'actions-cell' });
            if (m.status === 'pending') {
                const pick = el('select', { class: 'input', 'aria-label': 'Gate for ' + m.user.name });
                pick.appendChild(el('option', { value: '', text: gates.length ? 'Choose a gate' : 'Add a gate first' }));
                gates.forEach((g) => pick.appendChild(el('option', { value: g.value, text: g.label })));
                if (m.requested_gate) pick.value = m.requested_gate.id;
                else if (gates.length === 1) pick.value = gates[0].value;
                cell(tr, pick);
                actions.appendChild(el('button', { class: 'btn small primary', type: 'button', text: 'Accept', on: { click: () => teamDecide(m, 'accept', pick.value) } }));
                actions.appendChild(document.createTextNode(' '));
                actions.appendChild(el('button', { class: 'btn small danger', type: 'button', text: 'Reject', on: { click: () => teamDecide(m, 'reject') } }));
            } else {
                cell(tr, (m.gate ? m.gate.name : '') + (m.status === 'active' && !m.device_bound ? ' · phone not connected yet' : ''));
                if (m.status === 'active' && m.source === 'organizer_created' && m.assignment_id) {
                    actions.appendChild(el('button', { class: 'btn small', type: 'button', text: 'Reset password', on: { click: () => teamReset(m) } }));
                    actions.appendChild(document.createTextNode(' '));
                }
                if (m.status === 'active') {
                    actions.appendChild(el('button', { class: 'btn small ' + (m.staff_frozen ? '' : 'danger'), type: 'button', text: m.staff_frozen ? 'Unfreeze' : 'Freeze', on: { click: () => teamFreeze(m) } }));
                }
            }
            tr.appendChild(actions);
        });
        return true;
    }
    async function createTeamStaff(ev) {
        ev.preventDefault();
        if (!$('teamGate').value) { banner('Choose a gate.', 'warn'); return; }
        const body = { gate_id: $('teamGate').value, count: Number($('teamCount').value || 1) };
        if ($('teamName').value.trim()) body.name = $('teamName').value.trim();
        if ($('teamAutoFreeze').value !== '') body.auto_freeze_days = Number($('teamAutoFreeze').value);
        await busy($('teamForm'), async () => {
            const r = await api(eventApi('/team'), { method: 'POST', body });
            if (fail(r)) return;
            showSlips(r.data.data.slips || []);
            if (await loadStaff()) banner('Staff created. Print the slips now — passwords are shown once.', 'ok');
        });
    }
    async function teamReset(m) {
        const r = await api(eventApi('/team/' + m.assignment_id + '/reset-password'), { method: 'POST', body: {} });
        if (fail(r)) return;
        showSlips([r.data.data.slip]);
        banner('New password made for ' + m.user.name + '. Print the slip now — it is shown once.', 'ok');
    }
    async function teamFreeze(m) {
        const r = await api(eventApi('/team/members/' + m.user.id + '/' + (m.staff_frozen ? 'unfreeze' : 'freeze')), { method: 'POST', body: {} });
        if (fail(r)) return;
        if (await loadStaff()) banner((m.staff_frozen ? 'Unfrozen ' : 'Frozen ') + m.user.name + '. Records are kept.', 'ok');
    }
    async function teamDecide(m, action, gateId) {
        if (action === 'accept' && !gateId) { banner('Choose the gate this person will scan at.', 'warn'); return; }
        const body = action === 'accept' ? { gate_id: gateId } : {};
        const r = await api(eventApi('/team/requests/' + m.id + '/' + action), { method: 'POST', body });
        if (fail(r)) return;
        if (await loadStaff()) banner(action === 'accept' ? 'Accepted ' + m.user.name + '. They can now sign in on the Staff tab.' : 'Rejected ' + m.user.name + '.', 'ok');
    }

    async function addStaff(ev) {
        ev.preventDefault();
        const typed = $('staffUserId').value.trim();
        const userId = typed || $('staffUser').value;
        if (!UUID.test(userId)) { banner('Choose a person, or paste their Tickabo account ID.', 'warn'); return; }
        if (!$('staffGate').value || !$('staffDevice').value) { banner('Choose a gate and a device.', 'warn'); return; }
        const body = { user_id: userId, gate_id: $('staffGate').value, device_id: $('staffDevice').value };
        if ($('staffStarts').value) body.starts_at = toIso($('staffStarts').value);
        if ($('staffEnds').value) body.ends_at = toIso($('staffEnds').value);
        await busy($('staffForm'), async () => {
            const r = await api(eventApi('/staff'), { method: 'POST', body });
            if (fail(r)) return;
            $('staffForm').reset();
            S.staffPage = 1;
            if (await loadStaff()) banner('Added ' + r.data.data.user.name + ' to ' + r.data.data.gate.name + '.', 'ok');
        });
    }

    async function revokeStaff(a) {
        const reason = await askReason('Remove ' + a.user.name + '?', 'They stop scanning at ' + a.gate.name + ' from the next ticket.');
        if (!reason) return;
        const r = await api(eventApi('/staff/' + a.id + '/revoke'), { method: 'POST', body: { reason } });
        if (fail(r)) return;
        if (await loadStaff()) banner('Removed ' + a.user.name + '.', 'ok');
    }

    // ---- orders + tickets

    const orderKinds = { paid: 'good', pending_payment: 'warn', payment_review: 'warn', payment_failed: 'bad', refunded: 'quiet', expired: 'quiet', cancelled: 'quiet' };
    const orderLabels = { pending_payment: 'Awaiting payment', payment_review: 'In review' };
    const ticketKinds = { issued: 'good', consumed: 'quiet', refunded: 'quiet', cancelled: 'quiet', revoked: 'bad' };
    const ticketLabels = { issued: 'Valid', consumed: 'Used' };

    async function loadOrders() {
        const status = $('ordersStatus').value;
        const r = await api('/organizer/orders?event=' + S.ev.id + '&per_page=25&page=' + S.ordersPage + (status ? '&status=' + status : ''));
        if (fail(r)) return false;
        const m = r.data.meta || {};
        pager('orders', m.current_page || 1, m.last_page || 1, m.total || 0, true);
        rows('ordersBody', r.data.data || [], status ? 'No orders with this status.' : 'No orders yet.', (tr, o) => {
            cell(tr, o.code, 'mono');
            cell(tr, pill(orderLabels[o.status] || label(o.status), orderKinds[o.status] || 'quiet'));
            cell(tr, o.total_minor ? money(o.total_minor) : 'Free', 'num');
            cell(tr, el('span', {}, [o.customer.name, el('span', { class: 'sub', text: o.customer.email })]));
            cell(tr, when(o.created_at), 'small');
            cell(tr, when(o.paid_at), 'small');
        });
        return true;
    }

    async function loadTickets() {
        const r = await api(eventApi('/tickets?per_page=50&page=' + S.ticketsPage));
        if (fail(r)) return false;
        const m = r.data.meta || {};
        pager('tickets', m.current_page || 1, m.last_page || 1, m.total || 0, true);
        rows('ticketsBody', r.data.data || [], 'No tickets issued yet.', (tr, t) => {
            cell(tr, t.code, 'mono');
            cell(tr, t.ticket_type);
            cell(tr, el('span', {}, [t.holder.name, el('span', { class: 'sub', text: t.holder.email })]));
            cell(tr, pill(ticketLabels[t.status] || label(t.status), ticketKinds[t.status] || 'quiet'));
            cell(tr, t.order_code, 'mono');
            cell(tr, when(t.issued_at), 'small');
            cell(tr, when(t.consumed_at), 'small');
        });
        return true;
    }

    async function loadOrdersTab() { return (await loadOrders()) && (await loadTickets()); }

    // ---- scans + validation stats

    const scanKinds = { valid: 'good', already_used: 'warn', review_required: 'warn', invalid: 'bad', wrong_event: 'bad', ticket_not_active: 'bad', event_ended: 'quiet' };
    const scanLabels = { valid: 'Let in', already_used: 'Already used', invalid: 'Not a valid ticket', wrong_event: 'Wrong event', ticket_not_active: 'Ticket not active', review_required: 'Needs review', event_ended: 'Event ended' };

    async function loadStats() {
        const r = await api(eventApi('/validation-stats'));
        if (fail(r)) return false;
        const s = r.data.data || {};
        const tiles = [
            ['Tickets sold', s.tickets_sold], ['Tickets let in', s.tickets_admitted], ['Scans in total', s.total_scans],
            ['Already used', s.already_used], ['Refused', (s.invalid || 0) + (s.wrong_event || 0) + (s.ticket_not_active || 0)],
            ['Need review', s.review_required], ['After the event ended', s.event_ended],
        ];
        const box = $('statsTiles');
        box.textContent = '';
        tiles.forEach((t) => box.appendChild(el('div', { class: 'tile' }, [el('b', { text: String(t[1] || 0) }), el('span', { text: t[0] })])));
        rows('statsGatesBody', s.per_gate || [], 'No gates yet.', (tr, g) => {
            cell(tr, g.name);
            cell(tr, g.status === 'active' ? pill('Open', 'good') : pill('Closed', 'quiet'));
            cell(tr, g.admitted, 'num');
        });
        options('scansGate', (s.per_gate || []).map((g) => ({ value: g.gate_id, label: g.name })), 'All gates');
        return true;
    }

    async function loadScans() {
        const result = $('scansResult').value;
        const gateId = $('scansGate').value;
        const r = await api(eventApi('/scans?per_page=50&page=' + S.scansPage + (result ? '&result=' + result : '') + (gateId ? '&gate=' + gateId : '')));
        if (fail(r)) return false;
        const m = r.data.meta || {};
        pager('scans', m.current_page || 1, m.last_page || 1, m.total || 0, true);
        rows('scansBody', r.data.data || [], result || gateId ? 'No scans match.' : 'No scans yet.', (tr, s) => {
            cell(tr, when(s.scanned_at), 'small');
            cell(tr, s.ticket_code || 'Unknown', 'mono');
            cell(tr, pill(scanLabels[s.result] || label(s.result), scanKinds[s.result] || 'quiet'));
            cell(tr, s.gate.name);
            cell(tr, s.staff.name);
            cell(tr, s.device.name);
            cell(tr, label(s.mode), 'small');
        });
        return true;
    }

    async function loadScansTab() { return (await loadStats()) && (await loadScans()); }

    // ---- ticket theme

    function themeChoice(key, name, primary, accent, checked) {
        const input = el('input', { type: 'radio', name: 'theme', value: key });
        input.checked = checked;
        const swatch = el('span', { class: 'swatch' + (primary ? '' : ' custom') });
        if (primary) {
            const a = el('i'); a.style.background = primary;
            const b = el('i'); b.style.background = accent;
            swatch.appendChild(a); swatch.appendChild(b);
        }
        const node = el('label', { class: 'choice' + (checked ? ' on' : '') }, [input, swatch, el('span', { text: name })]);
        input.addEventListener('change', syncThemeChoice);
        return node;
    }

    function syncThemeChoice() {
        let picked = '';
        document.querySelectorAll('#themeChoices .choice').forEach((c) => {
            const on = c.querySelector('input').checked;
            c.classList.toggle('on', on);
            if (on) picked = c.querySelector('input').value;
        });
        $('themeCustom').hidden = picked !== 'custom';
    }

    // J1 (portal QA round 2, 2026-11-30): the theme tab used to save ONE event-wide theme —
    // saveTheme sent no `class`, so saving a second design overwrote the first and the preview
    // always showed General. The API already saves per category (ThemeSave::apply + `class`);
    // this tab now picks the category first and sends it with every save, and the preview
    // follows the picked category. Mirrors the picker page (event-theme.js currentClass()).
    function themeClass() {
        const typed = $('themeClassCustom') ? $('themeClassCustom').value.trim() : '';
        return typed || ($('themeClass') ? $('themeClass').value : 'General') || 'General';
    }

    function themeName(key) {
        const t = (S.catalogue.themes || []).find((x) => x.key === key);
        return t ? t.name : key;
    }

    function themeDesignFor(cls) {
        return (S.themeData && S.themeData.class_designs && S.themeData.class_designs[cls]) || null;
    }

    function renderThemeClasses() {
        const names = (S.themeData && S.themeData.classes && S.themeData.classes.length) ? S.themeData.classes : ['General'];
        options('themeClass', names.map((n) => {
            const d = themeDesignFor(n);
            return { value: n, label: n + (d ? ' — saved: ' + themeName(d.theme) : '') };
        }));
        if (S.themeClass && names.includes(S.themeClass)) $('themeClass').value = S.themeClass;
        S.themeClass = $('themeClass').value || names[0];
    }

    // Show the picked category's own saved design (or the event theme when it has none) as the
    // checked radio, and say so under the picker — so a reload shows each category's design.
    function syncThemeForClass() {
        const cls = themeClass();
        const design = themeDesignFor(cls);
        const current = S.themeData.theme;
        const key = design ? design.theme : current.key;
        document.querySelectorAll('#themeChoices input').forEach((input) => { input.checked = input.value === key; });
        if (key === 'custom') {
            const src = design || current;
            $('themePrimary').value = (src.primary || '#111827').toLowerCase();
            $('themeAccent').value = (src.accent || '#2563EB').toLowerCase();
            $('themeLayout').value = src.layout || 'stub';
        }
        syncThemeChoice();
        $('themeClassSaved').textContent = design
            ? cls + ' already has its own design: ' + themeName(design.theme) + '. Saving now replaces only ' + cls + "'s design."
            : cls + ' has no design of its own yet — it uses the event theme (' + current.name + '). Saving now sets ' + cls + "'s own design.";
    }

    async function onThemeClassChange() {
        S.themeClass = $('themeClass').value;
        if ($('themeClassCustom')) $('themeClassCustom').value = '';
        syncThemeForClass();
        await loadPreview(themeClass());
    }

    async function onThemeClassCustomChange() {
        if ($('themeClassCustom').value.trim()) {
            syncThemeForClass();
            await loadPreview(themeClass());
        }
    }

    async function loadTheme() {
        if (!S.catalogue) {
            const c = await api('/organizer/ticket-themes');
            if (fail(c)) return false;
            S.catalogue = c.data.data;
        }
        const r = await api(eventApi('/ticket-theme'));
        if (fail(r)) return false;
        S.themeData = r.data.data;
        const current = S.themeData.theme;
        const box = $('themeChoices');
        box.textContent = '';
        (S.catalogue.themes || []).forEach((t) => box.appendChild(themeChoice(t.key, t.name + (t.default ? ' (default)' : ''), t.primary, t.accent, current.key === t.key)));
        box.appendChild(themeChoice('custom', 'Custom colours', null, null, current.key === 'custom'));
        options('themeLayout', ((S.catalogue.custom || {}).layouts || []).map((l) => ({ value: l, label: label(l) })));
        renderThemeClasses();
        syncThemeForClass();
        // Brief E §8: this event's own ticket categories only (the server lists no other event's).
        const names = (S.themeData.classes && S.themeData.classes.length) ? S.themeData.classes : ['General'];
        options('themePreviewClass', names.map((n) => ({ value: n, label: n })));
        const rules = (S.catalogue.custom || {}).banner || {};
        $('bannerInfo').textContent = (current.has_banner ? 'This event has a banner. Uploading a new one replaces it. ' : 'No banner yet. ')
            + 'PNG, JPEG or WebP' + (rules.max_kb ? ', up to ' + rules.max_kb + ' KB' : '') + '.';
        $('bannerRemove').hidden = !current.has_banner;
        await loadPreview($('themePreviewClass').value || themeClass());
        return true;
    }

    async function loadPreview(cls) {
        // Kept as eventApi('/ticket-theme/preview') + query so the literal endpoint path stays
        // visible in this file (OrganizerDashboardTest asserts the script calls it).
        const r = await api(eventApi('/ticket-theme/preview') + '?class=' + encodeURIComponent(cls || 'General'), { html: true });
        $('themePreview').srcdoc = r.ok ? r.text : '';
    }

    async function saveTheme(ev) {
        ev.preventDefault();
        const picked = document.querySelector('#themeChoices input:checked');
        if (!picked) { banner('Choose a theme first.', 'warn'); return; }
        const cls = themeClass();
        const body = { theme: picked.value, class: cls };
        if (picked.value === 'custom') {
            body.primary = $('themePrimary').value;
            body.accent = $('themeAccent').value;
            body.layout = $('themeLayout').value || null;
        }
        await busy($('themeForm'), async () => {
            const r = await api(eventApi('/ticket-theme'), { method: 'PUT', body });
            if (fail(r)) return;
            S.themeClass = cls;
            if ($('themeClassCustom')) $('themeClassCustom').value = '';
            // NOTE: the PUT response carries the EVENT theme, not the saved per-category design,
            // so the banner names the picked design from the catalogue, not r.data.data.theme.
            if (await loadTheme()) banner('Theme saved for ' + cls + ': ' + (picked.value === 'custom' ? 'Custom colours' : themeName(picked.value)) + '.', 'ok');
        });
    }

    async function uploadBanner(ev) {
        ev.preventDefault();
        const file = $('bannerFile').files[0];
        if (!file) { banner('Choose an image file first.', 'warn'); return; }
        const form = new FormData();
        form.append('banner', file);
        await busy($('bannerForm'), async () => {
            const r = await api(eventApi('/ticket-theme/banner'), { method: 'POST', form });
            if (fail(r)) return;
            $('bannerForm').reset();
            if (await loadTheme()) banner('Banner uploaded.', 'ok');
        });
    }

    async function removeBanner() {
        if (!window.confirm('Remove the banner from this event\'s tickets?')) return;
        const r = await api(eventApi('/ticket-theme/banner'), { method: 'DELETE' });
        if (fail(r)) return;
        if (await loadTheme()) banner('Banner removed.', 'ok');
    }

    // ---- payment gateways

    async function loadGateways() {
        const r = await api(eventApi('/payment-gateways'));
        if (fail(r)) return false;
        const d = r.data.data || {};
        const available = d.available || [];
        const selected = (d.selected || []).map((g) => g.key);
        const offered = (d.offered || []).map((g) => g.name);
        $('gatewaysOffered').textContent = offered.length
            ? 'Buyers can pay with: ' + offered.join(', ') + '.'
            : 'No payment gateway is chosen for this event.';
        const box = $('gatewaysChoices');
        box.textContent = '';
        available.forEach((g) => {
            const input = el('input', { type: 'checkbox', value: g.key });
            input.checked = selected.indexOf(g.key) >= 0;
            box.appendChild(el('label', { class: 'check' }, [input, g.name]));
        });
        const gone = (d.selected || []).filter((g) => !available.some((a) => a.key === g.key)).map((g) => g.name);
        const note = $('gatewaysNote');
        if (!available.length) note.textContent = 'No payment gateway is switched on for Tickabo yet. Ask the Tickabo team to set one up.';
        else if (gone.length) note.textContent = 'Chosen earlier but not available right now: ' + gone.join(', ') + '. Saving will drop it.';
        note.hidden = available.length > 0 && !gone.length;
        $('gatewaysSave').disabled = !available.length && !selected.length;
        return true;
    }

    async function saveGateways(ev) {
        ev.preventDefault();
        const gateways = Array.from(document.querySelectorAll('#gatewaysChoices input:checked')).map((i) => i.value);
        await busy($('gatewaysForm'), async () => {
            const r = await api(eventApi('/payment-gateways'), { method: 'PUT', body: { gateways } });
            if (fail(r)) return;
            if (await loadGateways()) banner('Payment gateways saved.', 'ok');
        });
    }

    // ------------------------------------------------------------------ console pages (Phase 4 wholesale panel)

    function pageFromHash() {
        const name = (location.hash || '').slice(1);
        return PAGES.indexOf(name) >= 0 ? name : 'dashboard';
    }

    function showPage(name) {
        S.page = PAGES.indexOf(name) >= 0 ? name : 'dashboard';
        document.querySelectorAll('#view-dashboard .page[data-page]').forEach((p) => { p.hidden = p.dataset.page !== S.page; });
        document.querySelectorAll('.side-link').forEach((a) => {
            if (a.dataset.page === S.page && route().name === 'dashboard') a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current');
        });
    }

    /** Loads what a page needs beyond the overview (lists that would be wasteful to fetch up front). */
    async function loadPageData(name) {
        if (name === 'orders') await loadAllOrders();
        else if (name === 'analytics') await loadAnalytics();
        else if (name === 'checkin') await loadCheckin();
        else if (name === 'team') { await loadTeamPage(); await loadInbox(); }
        else if (name === 'revenue') { await loadBalance(); await loadPayouts(); }
        // Brief K: the event-list pages (My Events, Ticket Types, Studio, Attendees)
        // re-read the events when opened instead of showing the sign-in snapshot.
        else if (name === 'events' || name === 'types' || name === 'studio' || name === 'attendees') await loadEvents();
    }

    /** Sidebar / "View all" / Create Event: a page of the dashboard, from anywhere in the panel. */
    async function goPage(name) {
        if (route().name === 'event' || location.pathname.replace(/\/+$/, '') !== PANEL) {
            history.pushState({}, '', PANEL + '#' + name);
            banner('');
            await render();
            window.scrollTo(0, 0);
            return;
        }
        if (location.hash !== '#' + name) history.pushState({}, '', PANEL + '#' + name);
        showPage(name);
        window.scrollTo(0, 0);
        await loadPageData(name);
    }

    function sideCount(id, n) {
        const node = $(id);
        if (!node) return;
        node.textContent = String(n || 0);
        node.hidden = !n;
    }

    function showWho(me) {
        const name = me.name || me.email || '';
        const initials = name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0].toUpperCase()).join('') || 'O';
        $('who').textContent = name;
        ['topName', 'sideName', 'setName'].forEach((id) => { if ($(id)) $(id).textContent = name; });
        ['topAvatar', 'sideAvatar'].forEach((id) => { if ($(id)) $(id).textContent = initials; });
        if ($('setEmail')) $('setEmail').textContent = me.email || '';
        if ($('setOrgs')) $('setOrgs').textContent = (me.organizer_memberships || []).map((o) => o.name + ' (' + o.status + ')').join(', ') || 'None';
    }

    function eventLink(e, tab, text, cls) {
        const href = PANEL + '/events/' + e.public_code;
        return el('a', { class: 'btn small ' + (cls || ''), href, text, 'aria-label': text + ' — ' + e.title, on: { click: (ev) => { ev.preventDefault(); if (tab) S.tab = tab; go(PANEL + '/events/' + e.public_code); } } });
    }

    /** The per-event tables on Ticket Design Studio, Attendees and QR Check-in, plus the overview's newest events. */
    function renderEventPages() {
        const live = S.events.filter((e) => e.status !== 'cancelled');
        const dash = $('dashEventList');
        dash.textContent = '';
        S.events.slice(0, 3).forEach((e) => {
            dash.appendChild(el('li', { class: 'event' }, [
                eventThumb(e),
                el('div', { class: 'event-main' }, [
                    el('h3', { class: 'event-title', text: e.title }),
                    el('div', { class: 'tags' }, [pill(e.public_code, 'mono')].concat(statusTags(e))),
                    el('p', { class: 'event-meta muted small', text: range(e.starts_at, e.ends_at) + (e.venue ? ', ' + e.venue : '') }),
                ]),
                el('div', { class: 'event-actions actions' }, [eventLink(e, null, 'Manage', '')]),
            ]));
        });
        $('dashEventsEmpty').hidden = S.events.length > 0;
        rows('studioBody', live, 'No events yet.', (tr, e) => {
            cell(tr, el('span', {}, [e.title, el('span', { class: 'sub mono', text: e.public_code })]));
            cell(tr, statusTags(e)[0]);
            const a = cell(tr, '', 'actions-cell');
            a.appendChild(el('a', { class: 'btn small primary', href: PANEL + '/events/' + e.id + '/theme', text: 'Open the Studio', 'aria-label': 'Open the Studio for ' + e.title }));
            a.appendChild(eventLink(e, 'theme', 'See ticket design', ''));
        });
        rows('attendeesBody', live, 'No events yet.', (tr, e) => {
            cell(tr, el('span', {}, [e.title, el('span', { class: 'sub mono', text: e.public_code })]));
            cell(tr, statusTags(e)[0]);
            cell(tr, range(e.starts_at, e.ends_at), 'small');
            cell(tr, '', 'actions-cell').appendChild(eventLink(e, 'orders', 'Ticket holders', ''));
        });
        rows('checkinEventsBody', live, 'No events yet.', (tr, e) => {
            cell(tr, el('span', {}, [e.title, el('span', { class: 'sub mono', text: e.public_code })]));
            cell(tr, statusTags(e)[0]);
            cell(tr, range(e.starts_at, e.ends_at), 'small');
            const a = cell(tr, '', 'actions-cell');
            a.appendChild(eventLink(e, 'scans', 'Scans', ''));
            a.appendChild(eventLink(e, 'codes', 'Gate codes', ''));
        });
    }

    // ---- 30-day sales + ticket categories (GET /api/organizer/sales — the same read model as the admin console)

    async function loadSales() {
        const r = await api('/organizer/sales?days=30');
        if (!r.ok) { $('salesInfo').textContent = 'Sales could not be read just now.'; return false; }
        const d = r.data.data || {};
        const series = d.series || [];
        const max = series.reduce((m, p) => Math.max(m, p.gross_minor), 0);
        const bars = $('salesBars');
        bars.textContent = '';
        series.forEach((p) => {
            const bar = el('span', { class: 'chart-bar' + (p.gross_minor ? '' : ' zero'), title: p.date + ': ' + money(p.gross_minor) + ' · ' + p.orders + ' orders' });
            // Height through the CSSOM (CSP: no inline style attribute in markup).
            bar.style.height = max ? Math.max(2, Math.round(p.gross_minor / max * 100)) + '%' : '0';
            bars.appendChild(bar);
        });
        $('salesMax').textContent = money(max);
        $('salesMid').textContent = max ? money(Math.round(max / 2)) : '';
        const fmt = (iso) => { const t = new Date(iso + 'T00:00:00'); return isNaN(t) ? iso : t.toLocaleDateString(undefined, { day: 'numeric', month: 'short' }); };
        if (series.length) { $('salesFrom').textContent = fmt(series[0].date); $('salesTo').textContent = fmt(series[series.length - 1].date); }
        $('salesTotal').textContent = money(d.total_minor || 0) + ' total';
        $('anThirty').textContent = money(d.total_minor || 0);
        const days = series.filter((p) => p.gross_minor > 0);
        $('salesInfo').textContent = 'Daily gross from paid orders · ' + (series.length ? fmt(series[0].date) + ' – ' + fmt(series[series.length - 1].date) : '');
        $('salesSummary').textContent = days.length
            ? 'Sales landed on ' + days.length + (days.length === 1 ? ' day: ' : ' days: ') + days.slice(-4).map((p) => fmt(p.date) + ' — ' + money(p.gross_minor) + ' (' + p.orders + (p.orders === 1 ? ' order, ' : ' orders, ') + p.tickets + (p.tickets === 1 ? ' ticket)' : ' tickets)')).join('; ') + '. Every other day in the window is ৳0.'
            : 'No paid orders in the last 30 days.';
        renderCategories(d.categories || []);
        return true;
    }

    // ---- Analytics (Brief F point 1): event-wise AND day-wise, with a bar chart. Server-rendered
    // CSS bars (the same .chart-bars the dashboard sales card uses) — no new JS dependency.
    // Day-wise reads GET /api/organizer/sales (daily gross, optionally one event); event-wise reads
    // GET /api/organizer/analytics (per-event revenue, tickets sold, check-ins). Real numbers only.

    function setAnHead(labels) {
        const tr = $('anTableHead');
        tr.textContent = '';
        labels.forEach((l, i) => { const th = document.createElement('th'); th.textContent = l; if (i) th.className = 'num'; tr.appendChild(th); });
    }

    function renderAnBars(items, isDate) {
        const max = items.reduce((m, p) => Math.max(m, p.value), 0);
        const bars = $('anChartBars');
        bars.textContent = '';
        items.forEach((p) => {
            const bar = el('span', { class: 'chart-bar' + (p.value ? '' : ' zero'), title: p.title });
            // Height through the CSSOM (CSP: no inline style attribute in markup).
            bar.style.height = max ? Math.max(2, Math.round(p.value / max * 100)) + '%' : '0';
            bars.appendChild(bar);
        });
        $('anChartMax').textContent = money(max);
        $('anChartMid').textContent = max ? money(Math.round(max / 2)) : '';
        const fmt = (iso) => { const t = new Date(iso + 'T00:00:00'); return isNaN(t) ? iso : t.toLocaleDateString(undefined, { day: 'numeric', month: 'short' }); };
        if (items.length && isDate) { $('anChartFrom').textContent = fmt(items[0].label); $('anChartTo').textContent = fmt(items[items.length - 1].label); }
        else { $('anChartFrom').textContent = ''; $('anChartTo').textContent = ''; }
    }

    async function loadAnalytics() {
        const view = S.analyticsView;
        $('anViewDayBtn').className = 'btn' + (view === 'day' ? ' primary' : '');
        $('anViewEventBtn').className = 'btn' + (view === 'event' ? ' primary' : '');
        $('anDaysRow').hidden = view !== 'day';
        options('anEvent', (S.events || []).map((e) => ({ value: e.id, label: e.title + ' (' + (e.public_code || e.code || '') + ')' })), 'All events');
        S.analyticsEvent = $('anEvent').value;
        if (view === 'day') {
            $('anChartTitle').textContent = 'Sales by day';
            const p = new URLSearchParams();
            p.set('days', String(S.analyticsDays));
            if (S.analyticsEvent) p.set('event', S.analyticsEvent);
            const r = await api('/organizer/sales?' + p.toString());
            if (fail(r)) return false;
            const d = r.data.data || {};
            const series = d.series || [];
            renderAnBars(series.map((s) => ({ label: s.date, value: s.gross_minor, title: s.date + ': ' + money(s.gross_minor) + ' · ' + s.orders + ' orders' })), true);
            $('anChartInfo').textContent = 'Daily gross from paid orders · total ' + money(d.total_minor || 0) + ' in the last ' + (d.days || S.analyticsDays) + ' days.';
            setAnHead(['Date', 'Orders', 'Tickets', 'Gross']);
            const fmt = (iso) => { const t = new Date(iso + 'T00:00:00'); return isNaN(t) ? iso : t.toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }); };
            rows('anTableBody', series, 'No paid orders in this window.', (tr, s) => {
                cell(tr, fmt(s.date));
                cell(tr, String(s.orders || 0), 'num');
                cell(tr, String(s.tickets || 0), 'num');
                cell(tr, money(s.gross_minor), 'num');
            });
            return true;
        }
        $('anChartTitle').textContent = 'Sales by event';
        const r = await api('/organizer/analytics?per_page=100');
        if (fail(r)) return false;
        const all = r.data.data || [];
        const list = S.analyticsEvent ? all.filter((a) => a.event && a.event.id === S.analyticsEvent) : all;
        renderAnBars(list.map((a) => ({ label: a.event ? a.event.code : '', value: a.revenue_minor || 0, title: (a.event ? a.event.title : '') + ': ' + money(a.revenue_minor || 0) + ' · ' + (a.orders_paid || 0) + ' paid orders' })), false);
        $('anChartInfo').textContent = list.length ? 'Gross from paid orders per event · total ' + money(list.reduce((m, a) => m + (a.revenue_minor || 0), 0)) + '.' : 'No events yet.';
        setAnHead(['Event', 'Paid orders', 'Tickets sold', 'Check-ins', 'Gross']);
        rows('anTableBody', list, 'No events yet.', (tr, a) => {
            cell(tr, el('span', {}, [(a.event ? a.event.title : ''), el('span', { class: 'sub mono', text: a.event ? a.event.code : '' })]));
            cell(tr, String(a.orders_paid || 0), 'num');
            cell(tr, String(a.tickets_sold || 0), 'num');
            cell(tr, String(a.check_ins || 0), 'num');
            cell(tr, money(a.revenue_minor || 0), 'num');
        });
        return true;
    }

    // Brief E §8: ticket categories are listed for ONE event at a time — the event picked in the list above them —
    // never mixed across events.
    function categoryEvents(cats) {
        const seen = {};
        const list = [];
        cats.forEach((c) => { if (c.event && !seen[c.event.id]) { seen[c.event.id] = true; list.push(c.event); } });
        return list;
    }

    function fillEventPicker(id, events, keep) {
        const sel = $(id);
        const prev = keep || sel.value;
        options(id, events.map((e) => ({ value: e.id, label: e.title + ' (' + (e.public_code || e.code || '') + ')' })), events.length ? undefined : 'No events yet');
        if (prev && events.some((e) => e.id === prev)) sel.value = prev;
        return sel.value;
    }

    function renderCategories(cats) {
        S.categories = cats;
        const events = categoryEvents(cats);
        const pick = fillEventPicker('catEvent', events, S.catEvent);
        S.catEvent = pick;
        const mine = cats.filter((c) => c.event && c.event.id === pick);
        const box = $('categoryList');
        box.textContent = '';
        if (!mine.length) { box.appendChild(el('p', { class: 'muted small', text: 'No ticket categories yet. Add them on the event\'s Tickets tab.' })); }
        mine.slice(0, 8).forEach((c) => {
            const meter = el('div', { class: 'meter' }, [el('span')]);
            meter.firstChild.style.width = c.total ? Math.min(100, Math.round(c.sold / c.total * 100)) + '%' : '0';
            box.appendChild(el('div', { class: 'cat-row' }, [
                el('span', { class: 'cat-swatch', 'aria-hidden': 'true' }),
                el('div', {}, [el('b', { text: c.name }), el('span', { class: 'sub muted small', text: money(c.price_minor) }), meter]),
                el('div', { class: 'num' }, [el('b', { text: String(c.total) }), el('span', { class: 'sub muted small', text: c.sold + ' sold' })]),
            ]));
        });
        const typesPick = fillEventPicker('typesEvent', events, S.typesEvent);
        S.typesEvent = typesPick;
        const ev = S.events.find((e) => e.id === typesPick);
        rows('typesOverviewBody', cats.filter((c) => c.event && c.event.id === typesPick), 'No ticket categories for this event yet. Open the event and add them on its Tickets tab.', (tr, c) => {
            cell(tr, c.name + (c.status === 'inactive' ? ' (inactive)' : ''));
            cell(tr, money(c.price_minor), 'num');
            cell(tr, c.sold + ' / ' + c.total, 'num');
            cell(tr, '', 'actions-cell').appendChild(ev ? eventLink(ev, 'types', 'Edit', '') : document.createTextNode(''));
        });
    }

    // ---- recent orders, all orders (GET /api/organizer/orders, own events)

    function orderStatusPill(status) {
        return pill(label(status), status === 'paid' ? 'good' : (status === 'refunded' || status === 'payment_failed' || status === 'cancelled' ? 'bad' : 'quiet'));
    }

    async function loadRecentOrders() {
        const r = await api('/organizer/orders?per_page=5');
        if (!r.ok) { rows('recentOrdersBody', [], 'Orders could not be read just now.', () => {}); return false; }
        rows('recentOrdersBody', r.data.data || [], 'No orders yet.', (tr, o) => {
            cell(tr, o.code, 'mono');
            cell(tr, when(o.paid_at || o.created_at), 'small');
            cell(tr, (o.tickets || 0) + ' × ' + (o.event ? o.event.title : ''), 'small');
            cell(tr, money(o.total_minor), 'num');
            cell(tr, orderStatusPill(o.status));
        });
        return true;
    }

    async function loadAllOrders() {
        // Brief F point 6b: the event picker lists the organizer's own events (loaded at boot).
        options('allOrdersEvent', (S.events || []).map((e) => ({ value: e.id, label: e.title + ' (' + (e.public_code || e.code || '') + ')' })), 'All events');
        const p = new URLSearchParams();
        if ($('allOrdersEvent').value) p.set('event', $('allOrdersEvent').value);
        if ($('allOrdersStatus').value) p.set('status', $('allOrdersStatus').value);
        if ($('allOrdersQ').value.trim()) p.set('q', $('allOrdersQ').value.trim());
        p.set('page', String(S.allOrdersPage));
        p.set('per_page', '25');
        const r = await api('/organizer/orders?' + p.toString());
        if (fail(r)) return false;
        const meta = r.data.meta || {};
        S.allOrdersLast = meta.last_page || 1;
        $('allOrdersInfo').textContent = meta.total ? ('Page ' + S.allOrdersPage + ' of ' + S.allOrdersLast + ' · ' + meta.total + (meta.total === 1 ? ' order' : ' orders') + ', newest first') : 'No orders match.';
        $('allOrdersPrev').disabled = S.allOrdersPage <= 1;
        $('allOrdersNext').disabled = S.allOrdersPage >= S.allOrdersLast;
        rows('allOrdersBody', r.data.data || [], 'No orders match.', (tr, o) => {
            cell(tr, o.code, 'mono');
            cell(tr, el('span', {}, [o.event ? o.event.title : '', el('span', { class: 'sub mono', text: o.event ? o.event.code : '' })]));
            cell(tr, el('span', {}, [(o.customer && o.customer.name) || '', el('span', { class: 'sub', text: (o.customer && o.customer.email) || '' })]));
            cell(tr, String(o.tickets || 0), 'num');
            cell(tr, money(o.total_minor), 'num');
            cell(tr, when(o.created_at), 'small');
            cell(tr, orderStatusPill(o.status));
        });
        return true;
    }

    function topSearch(ev) {
        ev.preventDefault();
        $('allOrdersQ').value = $('topSearchInput').value.trim();
        S.allOrdersPage = 1;
        goPage('orders');
    }

    // ---- gate scans (GET /api/organizer/recent-scans — the same read model as the admin console)

    const SCAN_RESULT = { valid: ['Valid — entered', 'good'], already_used: ['Already used — blocked', 'quiet'], invalid: ['Not a valid ticket', 'bad'], wrong_event: ['Wrong event', 'bad'], ticket_not_active: ['Ticket not active', 'bad'], review_required: ['Needs review', 'warn'], event_ended: ['Event ended', 'quiet'] };

    function scanResult(v) { const x = SCAN_RESULT[v.result] || [v.result, 'quiet']; return pill(x[0], x[1]); }

    async function loadRecentScans() {
        const r = await api('/organizer/recent-scans?limit=6');
        if (!r.ok) { rows('recentScansBody', [], 'Scans could not be read just now.', () => {}); return false; }
        rows('recentScansBody', r.data.data || [], 'No gate scans yet.', (tr, v) => {
            cell(tr, el('span', {}, [v.ticket || 'Unknown ticket', el('span', { class: 'sub', text: (v.ticket_type || '') + (v.gate ? ' · ' + v.gate : '') })]), 'mono');
            cell(tr, (v.mode === 'offline' ? 'Scanned offline, synced' : 'Scanned online') + ' · ' + when(v.at), 'small');
            cell(tr, scanResult(v));
        });
        return true;
    }

    async function loadCheckin() {
        const r = await api('/organizer/recent-scans?limit=50');
        if (fail(r)) return false;
        rows('checkinBody', r.data.data || [], 'No gate scans yet.', (tr, v) => {
            cell(tr, when(v.at), 'small');
            cell(tr, el('span', {}, [v.ticket || 'Unknown ticket', el('span', { class: 'sub', text: v.ticket_type || '' })]), 'mono');
            cell(tr, (v.event ? v.event.code : '') + ' · ' + (v.gate || ''), 'small');
            cell(tr, v.mode === 'offline' ? 'Offline, synced' : 'Online', 'small');
            cell(tr, scanResult(v));
        });
        return true;
    }

    // ---- artwork & media tab (OD-046 organizer artwork endpoints, this event only)

    async function loadArtwork() {
        const r = await api(eventApi('/artwork'));
        if (fail(r)) return false;
        const d = r.data.data || {};
        $('artworkFor').textContent = 'Pictures for ' + (d.title || '') + ' (' + (d.public_code || '') + ') only. Other events are not changed.';
        const ids = { header: 'artHeader', footer: 'artFooter', promo: 'artPromo' };
        document.querySelectorAll('#panel-artwork form.slot').forEach((form) => {
            const slot = form.dataset.slot;
            const info = (d.slots || {})[slot] || {};
            // Brief E §10: no picture-size choices or size labels are shown.
            const art = $(ids[slot]);
            const old = art.querySelector('img');
            if (old) old.remove();
            if (info.url) art.prepend(el('img', { src: info.url, alt: '' }));
            const status = art.querySelector('.status') || art.appendChild(el('span', { class: 'status muted small' }));
            status.textContent = info.has_upload ? (info.url ? 'Uploaded' : 'Uploaded — shows publicly once the event is published') : 'No picture yet';
            form.querySelector('[data-remove]').hidden = !info.has_upload;
        });
        return true;
    }

    async function uploadArtwork(form) {
        const file = form.querySelector('input[type=file]').files[0];
        if (!file) { banner('Choose a PNG, JPEG or WebP picture first.', 'warn'); return; }
        const data = new FormData();
        data.append('image', file);
        await busy(form, async () => {
            const r = await api(eventApi('/artwork/' + form.dataset.slot), { method: 'POST', form: data });
            if (fail(r)) return;
            form.reset();
            if (await loadArtwork()) banner('Picture uploaded for this event.', 'ok');
        });
    }

    async function removeArtwork(form) {
        if (!window.confirm('Remove this picture from this event?')) return;
        const r = await api(eventApi('/artwork/' + form.dataset.slot), { method: 'DELETE' });
        if (fail(r)) return;
        if (await loadArtwork()) banner('Picture removed.', 'ok');
    }

    // ---- the 5-step Create Event wizard (steps 2-5 on the event page; ?wizard=<step>)

    const WIZARD_HINT = {
        types: 'Step 2 · Tickets: add each ticket category (for example General and VIP) with its price and how many you sell.',
        gates: 'Step 3 · Gates: add a gate (for example Main Gate), then tick which tickets use it. Every ticket category needs a gate.',
        gateways: 'Step 4 · Payment: choose how buyers pay. Paid tickets need at least one payment method.',
        publish: 'Step 5 · Review & publish: check the list below — tickets, gates, payment and approval — then press Publish once everything is ready.',
    };

    async function wizardStep(step) {
        S.wizard = step;
        $('wizard').hidden = false;
        const i = WIZARD.indexOf(step);
        document.querySelectorAll('#wizardSteps li[data-step]').forEach((li) => {
            const j = WIZARD.indexOf(li.dataset.step);
            li.classList.toggle('done', j < i);
            if (j === i) li.setAttribute('aria-current', 'step'); else li.removeAttribute('aria-current');
        });
        $('wizardHint').textContent = WIZARD_HINT[step] || '';
        $('wizardBack').disabled = i <= 0;
        $('wizardNext').textContent = i >= WIZARD.length - 1 ? 'Finish' : 'Next';
        history.replaceState({}, '', PANEL + '/events/' + S.ev.code + '?wizard=' + step);
        if (step === 'publish') {
            await refreshEvent();
            $('publishCard').scrollIntoView({ block: 'center' });
            const e = S.ev.data;
            if (e && e.status === 'published') {
                const link = el('a', { class: 'btn small', href: '/events/' + e.public_code, target: '_blank', rel: 'noopener', text: 'Preview the public page' });
                $('publishActions').appendChild(link);
            }
            return;
        }
        await selectTab(step);
    }

    async function wizardMove(delta) {
        const i = WIZARD.indexOf(S.wizard) + delta;
        if (i >= WIZARD.length) { leaveWizard(); banner('Wizard finished. Publish from the Publishing card once the event is approved.', 'ok'); return; }
        if (i < 0) return;
        await wizardStep(WIZARD[i]);
    }

    function leaveWizard() {
        S.wizard = null;
        $('wizard').hidden = true;
        history.replaceState({}, '', PANEL + '/events/' + S.ev.code);
    }

    // ---- language (Settings): stored on the account, so it survives reload and re-login

    async function saveLanguage(ev) {
        ev.preventDefault();
        const r = await api('/auth/me/locale', { method: 'PUT', body: { locale: $('languageSelect').value } });
        if (fail(r)) return;
        location.reload(); // the panel re-renders in the stored language
    }

    function toggleBell() {
        const open = $('bellPanel').hidden;
        $('bellPanel').hidden = !open;
        $('bellBtn').setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    // ------------------------------------------------------------------ reason dialog

    /** Asks for a written reason (the API needs at least 3 characters). Resolves to the text, or null if cancelled. */
    function askReason(title, text) {
        const dialog = $('reasonDialog');
        if (typeof dialog.showModal !== 'function') {
            const typed = window.prompt(title + ' ' + text + ' Reason:');
            return Promise.resolve(typed && typed.trim().length >= 3 ? typed.trim() : null);
        }
        $('reasonTitle').textContent = title;
        $('reasonText').textContent = text;
        $('reasonInput').value = '';
        return new Promise((resolve) => {
            const form = $('reasonForm');
            const finish = (value) => {
                form.removeEventListener('submit', onSubmit);
                $('reasonCancel').removeEventListener('click', onCancel);
                dialog.removeEventListener('cancel', onCancel);
                if (dialog.open) dialog.close();
                resolve(value);
            };
            const onSubmit = (e) => { e.preventDefault(); const v = $('reasonInput').value.trim(); if (v.length >= 3) finish(v); };
            const onCancel = () => finish(null);
            form.addEventListener('submit', onSubmit);
            $('reasonCancel').addEventListener('click', onCancel);
            dialog.addEventListener('cancel', onCancel);
            dialog.showModal();
            $('reasonInput').focus();
        });
    }

    // ------------------------------------------------------------------ wiring

    function paging(prefix, key, loader) {
        on(prefix + 'Prev', 'click', () => { if (S[key] > 1) { S[key]--; loader(); } });
        on(prefix + 'Next', 'click', () => { if (!$(prefix + 'Next').disabled) { S[key]++; loader(); } });
    }

    function panelLink(id) {
        on(id, 'click', (ev) => {
            if (!S.token) return; // signed out: a plain link back to the sign-in page
            ev.preventDefault();
            go(PANEL);
        });
    }

    // Owner rule (2026-11-30): Home goes to the main website, so the brand link is a plain
    // link now — only "All events" (backLink) is intercepted back into the panel.
    // The panel's elements arrive with the mount (they are not in the login shell): wire them each time.
    // Brief K: bind by id, skipping a missing element instead of throwing — one absent
    // node used to abort this whole callback and leave every later button dead.

    if (typeof TickaboSession !== 'undefined') TickaboSession.onMount(() => {
        panelLink('backLink');

        on('createForm', 'submit', createEvent);
        on('payoutForm', 'submit', requestPayout);
        on('inboxFind', 'submit', findInbox);
        on('inboxRefresh', 'click', () => { banner(''); loadInbox(); });
        document.querySelectorAll('#view-event .tab[data-tab]').forEach((t) => t.addEventListener('click', () => { banner(''); selectTab(t.dataset.tab); }));
        on('assignForm', 'submit', saveBindings);
        on('catEvent', 'change', () => { S.catEvent = $('catEvent').value; renderCategories(S.categories || []); });
        on('typesEvent', 'change', () => { S.typesEvent = $('typesEvent').value; renderCategories(S.categories || []); });
        on('assignAllBtn', 'click', assignAllToOneGate);
        on('themePreviewClass', 'change', () => loadPreview($('themePreviewClass').value));

        on('typeForm', 'submit', addType);
        on('typeEditForm', 'submit', saveType);
        on('typeEditCancel', 'click', () => { $('typeEditForm').hidden = true; S.editingType = null; });

        on('gateForm', 'submit', addGate);

        on('codeForm', 'submit', issueCode);
        on('codeHideBtn', 'click', () => { $('codeRevealCode').textContent = ''; $('codeReveal').hidden = true; });
        on('codeCopyBtn', 'click', async () => {
            try { await navigator.clipboard.writeText($('codeRevealCode').textContent); banner('Code copied.', 'ok'); }
            catch (e) { banner('Could not copy. Select the code and copy it by hand.', 'warn'); }
        });

        on('categoryForm', 'submit', saveCategory);
        on('descriptionForm', 'submit', saveDescription);
        on('eventEditForm', 'submit', saveEventEdit);
        bindDescriptionCounts();
        on('staffForm', 'submit', addStaff);
        on('teamForm', 'submit', createTeamStaff);
        on('teamPageForm', 'submit', createTeamPageStaff);
        on('tpEvent', 'change', loadTeamPageGates);
        on('tpPrint', 'click', () => window.print());
        on('tpSlipsHide', 'click', () => { $('tpSlipList').textContent = ''; $('tpSlips').hidden = true; });
        on('teamPrint', 'click', () => window.print());
        on('teamSlipsHide', 'click', () => { $('teamSlipList').textContent = ''; $('teamSlips').hidden = true; });
        on('connectFind', 'submit', findConnect);
        on('connectRefresh', 'click', () => { banner(''); loadStaff(); });
        on('connectLinkCopy', 'click', async () => {
            try { await navigator.clipboard.writeText($('connectLink').textContent); banner('Staff link copied.', 'ok'); }
            catch (e) { banner('Could not copy. Select the link and copy it by hand.', 'warn'); }
        });
        paging('staff', 'staffPage', loadStaff);

        on('ordersFilter', 'submit', (ev) => ev.preventDefault());
        on('ordersStatus', 'change', () => { S.ordersPage = 1; loadOrders(); });

        // Brief F point 4: Events list filters — type (Published / Draft) + date, beside it.
        on('eventsFilter', 'submit', (ev) => ev.preventDefault());
        on('eventsStatusFilter', 'change', () => { S.eventFilter.status = $('eventsStatusFilter').value; renderEvents(); });
        on('eventsDateFilter', 'change', () => { S.eventFilter.date = $('eventsDateFilter').value; renderEvents(); });
        paging('orders', 'ordersPage', loadOrders);
        paging('tickets', 'ticketsPage', loadTickets);

        on('scansFilter', 'submit', (ev) => ev.preventDefault());
        on('scansResult', 'change', () => { S.scansPage = 1; loadScans(); });
        on('scansGate', 'change', () => { S.scansPage = 1; loadScans(); });
        paging('scans', 'scansPage', loadScans);

        on('themeForm', 'submit', saveTheme);
        on('themeClass', 'change', onThemeClassChange);
        on('themeClassCustom', 'change', onThemeClassCustomChange);
        on('bannerForm', 'submit', uploadBanner);
        on('bannerRemove', 'click', removeBanner);

        on('gatewaysForm', 'submit', saveGateways);

        // Phase 4 console: sidebar pages, top bar, page lists, wizard, artwork, settings.
        document.querySelectorAll('.side-link[data-page], [data-goto]').forEach((a) => a.addEventListener('click', (ev) => {
            if (!S.token) return;
            ev.preventDefault();
            goPage(a.dataset.page || a.dataset.goto);
        }));
        on('consoleSignOut', 'click', logout);
        on('topSearch', 'submit', topSearch);
        on('bellBtn', 'click', toggleBell);
        on('allOrdersFilter', 'submit', (ev) => { ev.preventDefault(); S.allOrdersPage = 1; loadAllOrders(); });
        on('allOrdersEvent', 'change', () => { S.allOrdersPage = 1; loadAllOrders(); });
        // Brief F point 1: analytics view switcher, event picker and day range.
        on('anViewDayBtn', 'click', () => { S.analyticsView = 'day'; loadAnalytics(); });
        on('anViewEventBtn', 'click', () => { S.analyticsView = 'event'; loadAnalytics(); });
        on('anEvent', 'change', () => { S.analyticsEvent = $('anEvent').value; loadAnalytics(); });
        on('anDays', 'change', () => { S.analyticsDays = Number($('anDays').value) || 30; loadAnalytics(); });
        on('anFilter', 'submit', (ev) => { ev.preventDefault(); loadAnalytics(); });
        on('typesEventForm', 'submit', (ev) => ev.preventDefault());
        on('allOrdersPrev', 'click', () => { if (S.allOrdersPage > 1) { S.allOrdersPage--; loadAllOrders(); } });
        on('allOrdersNext', 'click', () => { if (S.allOrdersPage < S.allOrdersLast) { S.allOrdersPage++; loadAllOrders(); } });
        on('checkinRefresh', 'click', () => { banner(''); loadCheckin(); });
        on('languageForm', 'submit', saveLanguage);
        on('wizardBack', 'click', () => wizardMove(-1));
        on('wizardNext', 'click', () => wizardMove(1));
        on('wizardExit', 'click', leaveWizard);
        document.querySelectorAll('#panel-artwork form.slot').forEach((form) => {
            form.addEventListener('submit', (ev) => { ev.preventDefault(); uploadArtwork(form); });
            form.querySelector('[data-remove]').addEventListener('click', () => removeArtwork(form));
        });
    });

    // Admin–organizer sync (Phase 4, p4-4): coming back to this tab re-reads the shared state,
    // so a decision made in the admin panel while this tab was hidden shows up at once.
    document.addEventListener('DOMContentLoaded', () => {
        document.addEventListener('visibilitychange', () => {
            if (document.hidden || !S.token) return;
            if (route().name === 'event') refreshEvent();
            else { loadEvents(); loadPayouts(); loadKpiStats(); loadInbox(); }
        });
    });

    document.addEventListener('DOMContentLoaded', () => {
        $('loginForm').addEventListener('submit', login);
        $('logoutBtn').addEventListener('click', logout);
        window.addEventListener('popstate', () => { banner(''); render(); });
        window.addEventListener('hashchange', () => { if (S.token && route().name === 'dashboard') { showPage(pageFromHash()); loadPageData(S.page); } });
        if (typeof TickaboSession !== 'undefined') TickaboSession.start(enter, async (msg) => {
            // H-I2: a stored sign-in the panel mount refused (403) is a gate denial, not a
            // first visit — name this account's application state. The token is captured
            // before signedOut() revokes it, so the status lookup still authenticates.
            if (msg && msg === TickaboSession.refusal(403)) {
                await showGateDenial(window.TickaboSession ? TickaboSession.token() : null);
                return;
            }
            signedOut();
            if (msg) banner(msg, msg === TickaboSession.refusal(401) ? 'warn' : 'bad');
        });
    });
})();
