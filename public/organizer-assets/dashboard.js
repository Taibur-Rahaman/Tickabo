/* Tickabo organizer dashboard (Phase 3.3). Vanilla JS, no build step.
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
    const meta = (n, doc) => ((doc || document).querySelector('meta[name="' + n + '"]') || {}).content || '';
    const API = meta('tickabo-api');
    const PANEL = new URL(meta('tickabo-panel'), location.href).pathname.replace(/\/+$/, '');
    const EVENT_CODE = /^EV-[A-HJKMNP-Z2-9]{6}$/;
    const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
    const TABS = ['types', 'gates', 'codes', 'staff', 'orders', 'scans', 'theme', 'gateways'];

    const S = {
        token: null, me: null, organizer: false, events: [],
        ev: null,            // { id, code, data }
        tab: 'types',
        gates: [], types: [], editingType: null, editingGate: null,
        staffPage: 1, ordersPage: 1, ticketsPage: 1, scansPage: 1,
        connectCode: '',     // OD-047: the code typed to find a connect request; sent again with the answer
        inboxCode: '',       // Phase 4: the same code, for the dashboard inbox across all own events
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
        ['login', 'dashboard', 'event'].forEach((v) => { $('view-' + v).hidden = v !== view; });
        $('logoutBtn').hidden = view === 'login';
    }

    // PATCH-13: the server answered 401, so this token is dead everywhere: drop it from the shared session too.
    function expiredOut() {
        TickaboSession.expired(S.token);
        signedOut(TickaboSession.refusal(401));
    }

    function signedOut(msg) {
        stopConnectPoll();
        S.token = null; S.me = null; S.organizer = false; S.events = []; S.ev = null;
        $('who').textContent = '';
        show('login');
        if (window.TickaboPanelNav) window.TickaboPanelNav.hide(); // Phase 4: the shared nav goes with the sign-in
        banner(msg || '', msg ? 'warn' : '');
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
        if (!S.token) { show('login'); return; }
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
            signedOut();
            banner('This account cannot use the organizer panel. Sign in with an organizer account.', 'bad');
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
            const r = await api('/auth/login', { method: 'POST', body: { email, password, token_name: 'organizer-dashboard' } });
            if (r.status === 0) { banner('No connection. Check the network and try again.', 'warn'); return; }
            if (r.status !== 200 || !r.data.token) {
                banner(r.status === 429 ? 'Too many attempts. Wait a minute and try again.' : 'Sign-in failed. Check the email and password.', 'bad');
                return;
            }
            const s = await TickaboSession.adopt(r.data);
            if (s.status === 403) {
                signedOut();
                banner('This account cannot use the organizer panel. Sign in with an organizer account.', 'bad');
                return;
            }
            if (s.status !== 200) { signedOut(TickaboSession.refusal(s.status)); return; }
            await enter(s.token);
        });
    }

    async function enter(token) {
        S.token = token;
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
        show('dashboard');
        if (!S.me) {
            const me = await api('/auth/me');
            if (fail(me)) return;
            S.me = me.data.data || {};
            $('who').textContent = S.me.name || S.me.email || '';
            const orgs = (S.me.organizer_memberships || []).filter((o) => o.status === 'active');
            options('createOrg', orgs.map((o) => ({ value: o.id, label: o.name })));
            $('createOrgRow').hidden = orgs.length < 2;
            Array.from($('createForm').elements).forEach((f) => { f.disabled = orgs.length === 0; });
        }
        const loaded = await loadEvents();
        if (loaded) await loadKpiStats();
        if (loaded) await loadPayouts();
        if (loaded) await loadInbox();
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
        $('kpiCheckin').textContent = (s.check_in_rate === null || s.check_in_rate === undefined)
            ? '—' : Math.round(s.check_in_rate * 100) + '%';
        return true;
    }

    async function loadEvents() {
        const r = await api('/organizer/events');
        if (fail(r)) return false;
        S.events = r.data.data || [];
        const list = $('eventList');
        list.textContent = '';
        S.events.forEach((e) => {
            const href = PANEL + '/events/' + e.public_code;
            const manage = el('a', { class: 'btn', href, text: 'Manage', 'aria-label': 'Manage ' + e.title, on: { click: (ev) => { ev.preventDefault(); go(href); } } });
            // MISMATCH-047: the publish controls live on the card, next to Manage, and call the
            // existing publish / approval-request endpoints (no new endpoint). Every control
            // shown here is wired; a draft with no request offers the submit control.
            const actions = el('div', { class: 'event-actions actions' }, publishButtons(e, loadEvents));
            actions.appendChild(manage);
            list.appendChild(el('li', { class: 'event' }, [
                el('div', { class: 'event-main' }, [
                    el('h2', { class: 'event-title', text: e.title }),
                    el('div', { class: 'tags' }, [pill(e.public_code, 'mono')].concat(statusTags(e))),
                    el('p', { class: 'event-meta muted small', text: range(e.starts_at, e.ends_at) + (e.venue ? ', ' + e.venue : '') }),
                ]),
                actions,
            ]));
        });
        $('eventsEmpty').hidden = S.events.length > 0;
        options('payoutEvent', S.events.map((e) => ({ value: e.id, label: e.title })), 'Any event');
        const n = S.events.length;
        $('eventsInfo').textContent = n === 0 ? 'Nothing here yet.' : (n >= 100 ? 'Your 100 newest events.' : n + (n === 1 ? ' event' : ' events') + ', newest first.');
        return true;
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
                venue: $('createVenue').value.trim() || null,
                starts_at: starts, ends_at: ends,
                category: $('createCategory').value || null,
            } });
            if (fail(r)) return;
            $('createForm').reset();
            if (await loadEvents()) {
                await loadKpiStats(); // the new draft changes the event counts
                // MISMATCH-047: creating the draft files its approval request automatically,
                // so the banner says so (the create response carries the filed request).
                const filed = r.data.data.approval_request && r.data.data.approval_request.status === 'pending';
                banner('Draft created: ' + r.data.data.public_code + '. '
                    + (filed ? 'An approval request was filed automatically. ' : '')
                    + 'Open it to add ticket types and gates.', 'ok');
            }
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
            list.appendChild(el('li', { class: 'payout' }, [
                el('div', { class: 'payout-main' }, [
                    el('span', { class: 'payout-amount', text: money(p.amount_minor) }),
                    el('span', { class: 'muted small', text: (p.method || '') + (p.event && p.event.title ? ' · ' + p.event.title : '') }),
                    el('span', { class: 'muted small', text: when(p.requested_at) }),
                ]),
                pill(label(p.status), p.status === 'sent' ? 'good' : (p.status === 'processing' ? 'warn' : 'quiet')),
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
            banner('Payout requested.', 'ok');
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
            if (me.ok) { S.me = me.data.data || {}; $('who').textContent = S.me.name || S.me.email || ''; }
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
        renderPublishCard();
        await selectTab(S.tab);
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
        renderPublishCard();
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

    const loaders = {
        types: loadTypes, gates: loadGatesTab, codes: loadCodes, staff: loadStaff,
        orders: loadOrdersTab, scans: loadScansTab, theme: loadTheme, gateways: loadGateways,
    };

    async function selectTab(name) {
        S.tab = TABS.indexOf(name) >= 0 ? name : 'types';
        document.querySelectorAll('#tabs .tab').forEach((t) => {
            if (t.dataset.tab === S.tab) t.setAttribute('aria-current', 'true'); else t.removeAttribute('aria-current');
        });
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
        $('typeEditPrice').value = (type.price_minor / 100).toString();
        $('typeEditTotal').value = type.total_quantity;
        $('typeEditMax').value = type.max_per_order;
        $('typeEditStarts').value = toLocalInput(type.sale_starts_at);
        $('typeEditEnds').value = toLocalInput(type.sale_ends_at);
        $('typeEditForm').hidden = false;
        $('typeEditPrice').focus();
    }

    async function saveType(ev) {
        ev.preventDefault();
        const type = S.editingType;
        if (!type) return;
        // Only what changed is sent: the API refuses a price or sale-date change once tickets are sold or held.
        const body = {};
        const price = Math.round(parseFloat($('typeEditPrice').value) * 100);
        const total = parseInt($('typeEditTotal').value, 10);
        const max = parseInt($('typeEditMax').value, 10);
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
            if (await loadTypes()) banner('Saved ' + type.name + '.', 'ok');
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
        await busy($('typeForm'), async () => {
            const r = await api(eventApi('/ticket-types'), { method: 'POST', body });
            if (fail(r)) return;
            $('typeForm').reset();
            if (await loadTypes()) banner('Added ' + body.name + '.', 'ok');
        });
    }

    // ---- gates

    async function loadGatesTab() {
        if (!(await fetchGates())) return false;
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
        rows('codesBody', r.data.data || [], 'No Gate Codes yet.', (tr, c) => {
            cell(tr, gateName(c.gate_id));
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

    // ---- staff connection requests inbox (Phase 4, D-O10 — read-only)

    /** The same visible rows as the per-event Staff tab, across all of the organizer's own events. Re-read on
        every dashboard open and on Refresh, so a request answered in the admin panel (or another tab) does not
        sit stale here. DECISION-1 visibility is unchanged: a first-timer with no event and no code stays
        invisible. This inbox never answers: Approve/Decline live in the event's Staff tab. */
    async function loadInbox() {
        const r = await api('/organizer/connect-requests' + (S.inboxCode ? '?code=' + encodeURIComponent(S.inboxCode) : ''));
        if (fail(r)) return false;
        const meta = r.data.meta || {};
        const list = r.data.data || [];
        rows('inboxBody', list, 'No connect requests are waiting.', (tr, c) => {
            cell(tr, el('span', {}, [c.user.name || 'Unknown', el('span', { class: 'sub', text: c.user.email || '' })]));
            const ev = c.requested_event || c.event;
            cell(tr, ev ? el('span', {}, [ev.title, el('span', { class: 'sub', text: ev.code })]) : 'No event yet', 'small');
            cell(tr, c.device_name || 'Phone');
            cell(tr, c.code, 'mono');
            cell(tr, when(c.created_at), 'small');
            cell(tr, c.status === 'approved' ? 'Approved — waiting for the phone' : 'Waiting', 'small');
            const open = document.createElement('td');
            open.className = 'actions-cell';
            if (ev) open.appendChild(el('a', { class: 'btn small', href: PANEL + '/events/' + ev.code, text: 'Open event', 'aria-label': 'Open ' + ev.title, on: { click: (e) => { e.preventDefault(); go(PANEL + '/events/' + ev.code); } } }));
            tr.appendChild(open);
        });
        $('inboxInfo').textContent = list.length === 0 ? '' : list.length + (list.length === 1 ? ' request' : ' requests') + ' waiting across your events.';
        if (S.inboxCode && meta.code_found === false) banner('No waiting request has that code. Check it on the person\'s phone.', 'warn');
        return true;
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
        if (!(await loadConnect())) return false;
        const r = await api(eventApi('/staff?per_page=50&page=' + S.staffPage));
        if (fail(r)) return false;
        const list = r.data.data || [];
        const m = r.data.meta || {};
        pager('staff', m.current_page || 1, m.last_page || 1, m.total || 0, true);
        rows('staffBody', list, 'Nobody is assigned to scan at this event yet.', (tr, a) => {
            cell(tr, el('span', {}, [a.user.name, el('span', { class: 'sub', text: a.user.email })]));
            cell(tr, a.gate.name);
            cell(tr, a.device.name);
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
        const rules = (S.catalogue.custom || {}).banner || {};
        $('bannerInfo').textContent = (current.has_banner ? 'This event has a banner. Uploading a new one replaces it. ' : 'No banner yet. ')
            + 'PNG, JPEG or WebP' + (rules.max_kb ? ', up to ' + rules.max_kb + ' KB' : '') + '.';
        $('bannerRemove').hidden = !current.has_banner;
        await loadPreview(themeClass());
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
        $(prefix + 'Prev').addEventListener('click', () => { if (S[key] > 1) { S[key]--; loader(); } });
        $(prefix + 'Next').addEventListener('click', () => { S[key]++; loader(); });
    }

    function panelLink(id) {
        $(id).addEventListener('click', (ev) => {
            if (!S.token) return; // signed out: a plain link back to the sign-in page
            ev.preventDefault();
            go(PANEL);
        });
    }

    // Owner rule (2026-11-30): Home goes to the main website, so the brand link is a plain
    // link now — only "All events" (backLink) is intercepted back into the panel.
    // The panel's elements arrive with the mount (they are not in the login shell): wire them each time.
    TickaboSession.onMount(() => {
        panelLink('backLink');

        $('createForm').addEventListener('submit', createEvent);
        $('payoutForm').addEventListener('submit', requestPayout);
        $('inboxFind').addEventListener('submit', findInbox);
        $('inboxRefresh').addEventListener('click', () => { banner(''); loadInbox(); });
        document.querySelectorAll('#tabs .tab').forEach((t) => t.addEventListener('click', () => { banner(''); selectTab(t.dataset.tab); }));

        $('typeForm').addEventListener('submit', addType);
        $('typeEditForm').addEventListener('submit', saveType);
        $('typeEditCancel').addEventListener('click', () => { $('typeEditForm').hidden = true; S.editingType = null; });

        $('gateForm').addEventListener('submit', addGate);

        $('codeForm').addEventListener('submit', issueCode);
        $('codeHideBtn').addEventListener('click', () => { $('codeRevealCode').textContent = ''; $('codeReveal').hidden = true; });
        $('codeCopyBtn').addEventListener('click', async () => {
            try { await navigator.clipboard.writeText($('codeRevealCode').textContent); banner('Code copied.', 'ok'); }
            catch (e) { banner('Could not copy. Select the code and copy it by hand.', 'warn'); }
        });

        $('categoryForm').addEventListener('submit', saveCategory);
        $('staffForm').addEventListener('submit', addStaff);
        $('connectFind').addEventListener('submit', findConnect);
        $('connectRefresh').addEventListener('click', () => { banner(''); loadStaff(); });
        $('connectLinkCopy').addEventListener('click', async () => {
            try { await navigator.clipboard.writeText($('connectLink').textContent); banner('Staff link copied.', 'ok'); }
            catch (e) { banner('Could not copy. Select the link and copy it by hand.', 'warn'); }
        });
        paging('staff', 'staffPage', loadStaff);

        $('ordersFilter').addEventListener('submit', (ev) => ev.preventDefault());
        $('ordersStatus').addEventListener('change', () => { S.ordersPage = 1; loadOrders(); });
        paging('orders', 'ordersPage', loadOrders);
        paging('tickets', 'ticketsPage', loadTickets);

        $('scansFilter').addEventListener('submit', (ev) => ev.preventDefault());
        $('scansResult').addEventListener('change', () => { S.scansPage = 1; loadScans(); });
        $('scansGate').addEventListener('change', () => { S.scansPage = 1; loadScans(); });
        paging('scans', 'scansPage', loadScans);

        $('themeForm').addEventListener('submit', saveTheme);
        $('themeClass').addEventListener('change', onThemeClassChange);
        $('themeClassCustom').addEventListener('change', onThemeClassCustomChange);
        $('bannerForm').addEventListener('submit', uploadBanner);
        $('bannerRemove').addEventListener('click', removeBanner);

        $('gatewaysForm').addEventListener('submit', saveGateways);
    });

    // Admin–organizer sync (Phase 4, p4-4): coming back to this tab re-reads the shared state,
    // so a decision made in the admin panel while this tab was hidden shows up at once.
    document.addEventListener('DOMContentLoaded', () => {
        document.addEventListener('visibilitychange', () => {
            if (document.hidden || !S.token) return;
            if (route().name === 'event') refreshEvent();
            else { loadEvents(); loadPayouts(); }
        });
    });

    document.addEventListener('DOMContentLoaded', () => {
        $('loginForm').addEventListener('submit', login);
        $('logoutBtn').addEventListener('click', logout);
        window.addEventListener('popstate', () => { banner(''); render(); });
        TickaboSession.start(enter, (msg) => {
            signedOut();
            if (msg) banner(msg === TickaboSession.refusal(403) ? 'This account cannot use the organizer panel. Sign in with an organizer account.' : msg, msg === TickaboSession.refusal(401) ? 'warn' : 'bad');
        });
    });
})();
