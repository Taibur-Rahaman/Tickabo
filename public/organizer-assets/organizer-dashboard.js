/* Tickabo organizer dashboard — SAMPLE (OD-040): shell + events list only. Vanilla JS, no build step.
 * Same pattern as the organizer history page: the bearer token lives in memory only (never Web Storage, never a
 * URL), so reloading the page asks to sign in again. All data comes from the authenticated API.
 *
 * Role rule (OD-037): only an organizer account gets past sign-in. Any other account, whatever its role, is
 * signed straight back out and sees the 403 view; the events list is never requested for it.
 * Own events only: the API already scopes the list, and this page also drops any event whose organizer is not
 * one of the signed-in account's own organizers before rendering.
 *
 * This file calls three endpoints and nothing else: POST /auth/login, GET /auth/me, GET /organizer/events
 * (plus POST /auth/logout). No lifecycle action, no fee, no approval call.
 */
(function () {
    'use strict';
    const $ = (id) => document.getElementById(id);
    const API = (document.querySelector('meta[name="tickabo-api"]') || {}).content || '';
    const LIST_LIMIT = 100; // GET /organizer/events returns the newest 100 at most
    const S = { token: null, orgs: {} };

    // Real lifecycle states only (Event::STATUS_*). Anything else the API ever sends is shown as it is.
    const STATUS = { draft: 'Draft', published: 'Published', cancelled: 'Cancelled' };
    const TIME = { live: 'Live now', upcoming: 'Upcoming', past: 'Past' };

    function banner(text, kind) {
        const b = $('banner');
        b.textContent = text || '';
        b.className = 'banner ' + (kind || '');
        b.hidden = !text;
    }

    async function api(path, opts) {
        opts = opts || {};
        const headers = { Accept: 'application/json' };
        if (S.token) headers.Authorization = 'Bearer ' + S.token;
        if (opts.body) headers['Content-Type'] = 'application/json';
        const res = await fetch(API + path, {
            method: opts.method || 'GET', headers, body: opts.body ? JSON.stringify(opts.body) : undefined,
            credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
        });
        let data = null;
        try { data = await res.json(); } catch (e) { /* empty */ }
        return { status: res.status, ok: res.ok, data: data || {} };
    }

    function show(view) {
        ['view-login', 'view-forbidden', 'view-dashboard'].forEach((id) => { $(id).hidden = id !== view; });
        $('logoutBtn').hidden = view !== 'view-dashboard';
        if (typeof window !== 'undefined' && window.scrollTo) window.scrollTo(0, 0);
    }

    function clearDashboard() {
        S.orgs = {};
        $('who').textContent = '';
        $('orgTags').textContent = '';
        $('eventsMeta').textContent = '';
        $('eventsList').textContent = '';
        state('');
    }

    function signedOut(msg) {
        S.token = null;
        clearDashboard();
        show('view-login');
        banner(msg || '', msg ? 'warn' : '');
    }

    async function forbidden() {
        // Drop the token at once: a non-organizer account keeps no session on this page.
        try { if (S.token) await api('/auth/logout', { method: 'POST' }); } catch (e) { /* offline */ }
        S.token = null;
        clearDashboard();
        banner('');
        show('view-forbidden');
    }

    function handleError(r) {
        if (r.status === 401) { signedOut('Your sign-in expired. Please sign in again.'); return true; }
        if (r.status === 403) { forbidden(); return true; }
        if (r.status === 429) { banner('Too many requests. Wait a minute.', 'warn'); return true; }
        if (!r.ok) { banner('Something went wrong (' + r.status + ').', 'bad'); return true; }
        return false;
    }

    function el(tag, cls, text) {
        const node = document.createElement(tag);
        if (cls) node.className = cls;
        if (text !== undefined && text !== null) node.textContent = String(text);
        return node;
    }

    function state(text) {
        const s = $('eventsState');
        s.textContent = text || '';
        s.hidden = !text;
    }

    function part(iso, tz, opts) {
        const d = new Date(iso);
        try { return new Intl.DateTimeFormat('en-GB', Object.assign({ timeZone: tz || undefined }, opts)).format(d); }
        catch (e) { return new Intl.DateTimeFormat('en-GB', opts).format(d); }
    }

    /** "Sat, 12 Dec 2026, 6:00 pm – 11:00 pm", in the event's own timezone. */
    function dateRange(e) {
        if (!e.starts_at || isNaN(Date.parse(e.starts_at))) return 'Date not set';
        const D = { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' };
        const T = { hour: 'numeric', minute: '2-digit', hour12: true };
        const d1 = part(e.starts_at, e.timezone, D);
        let out = d1 + ', ' + part(e.starts_at, e.timezone, T);
        if (e.ends_at && !isNaN(Date.parse(e.ends_at))) {
            const d2 = part(e.ends_at, e.timezone, D);
            out += ' – ' + (d2 === d1 ? '' : d2 + ', ') + part(e.ends_at, e.timezone, T);
        }
        let here = '';
        try { here = new Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (err) { /* keep '' */ }
        if (e.timezone && e.timezone !== here) out += ' (' + String(e.timezone).replace(/_/g, ' ') + ' time)';
        return out;
    }

    /** Live / upcoming / past come from the dates, on this device's clock. They are not stored states. */
    function timeState(e, now) {
        if (e.status === 'cancelled') return null;
        const start = Date.parse(e.starts_at);
        const end = Date.parse(e.ends_at);
        if (!isNaN(end) && end < now) return 'past';
        if (!isNaN(start) && start > now) return 'upcoming';
        if (e.status === 'published' && !isNaN(start)) return 'live';
        return null;
    }

    function order(events, now) {
        const rank = (e) => {
            if (e.status === 'cancelled') return 3;
            const t = timeState(e, now);
            return t === 'live' ? 0 : (t === 'past' ? 2 : 1);
        };
        return events.map((e) => ({ e, r: rank(e), t: Date.parse(e.starts_at) || 0 }))
            .sort((a, b) => a.r - b.r || (a.r === 1 ? a.t - b.t : b.t - a.t))
            .map((x) => x.e);
    }

    function card(e, now, showOrg) {
        const li = el('li', 'event');
        const main = el('div', 'event-main');
        main.appendChild(el('h2', 'event-title', e.title || 'Untitled event'));
        const meta = el('div', 'event-meta');
        meta.appendChild(el('span', 'code', e.public_code || ''));
        meta.appendChild(el('span', 'when', dateRange(e)));
        if (e.venue) meta.appendChild(el('span', 'venue', e.venue));
        if (showOrg && S.orgs[e.organizer_id]) meta.appendChild(el('span', 'org', S.orgs[e.organizer_id]));
        main.appendChild(meta);
        li.appendChild(main);

        const tags = el('div', 'tags');
        const known = Object.prototype.hasOwnProperty.call(STATUS, e.status);
        tags.appendChild(el('span', 'tag tag-status' + (known ? ' tag-' + e.status : ''), known ? STATUS[e.status] : String(e.status || 'Unknown')));
        const t = timeState(e, now);
        if (t) tags.appendChild(el('span', 'tag tag-time tag-' + t, TIME[t]));
        li.appendChild(tags);
        return li;
    }

    function renderEvents(all) {
        const list = $('eventsList');
        list.textContent = '';
        // Own events only, whatever the API returned.
        const rows = Array.isArray(all) ? all : [];
        const own = rows.filter((e) => e && Object.prototype.hasOwnProperty.call(S.orgs, e.organizer_id));
        if (!own.length) {
            $('eventsMeta').textContent = '';
            state('You have no events yet.');
            return;
        }
        state('');
        const now = Date.now();
        const showOrg = Object.keys(S.orgs).length > 1;
        order(own, now).forEach((e) => list.appendChild(card(e, now, showOrg)));
        $('eventsMeta').textContent = (own.length === 1 ? '1 event' : own.length + ' events')
            + (rows.length >= LIST_LIMIT ? '. Showing your ' + LIST_LIMIT + ' newest.' : '');
    }

    async function loadEvents() {
        $('eventsList').textContent = '';
        $('eventsMeta').textContent = '';
        state('Loading your events…');
        const r = await api('/organizer/events');
        if (handleError(r)) { state(''); return; }
        renderEvents(r.data.data);
    }

    /** The account's own organizers, from its organizer-scoped role assignments. */
    function ownOrganizers(profile) {
        const names = {};
        (Array.isArray(profile.organizer_memberships) ? profile.organizer_memberships : []).forEach((m) => {
            if (m && m.id) names[m.id] = m.name || '';
        });
        const orgs = {};
        (Array.isArray(profile.roles) ? profile.roles : []).forEach((r) => {
            if (r && r.role === 'organizer' && r.scope_type === 'organizer' && r.scope_id) orgs[r.scope_id] = names[r.scope_id] || '';
        });
        return orgs;
    }

    async function login(ev) {
        ev.preventDefault();
        const email = $('loginEmail').value.trim();
        const password = $('loginPassword').value;
        $('loginPassword').value = '';
        $('loginBtn').disabled = true;
        try {
            S.token = null;
            const r = await api('/auth/login', { method: 'POST', body: { email, password, token_name: 'organizer-dashboard' } });
            if (r.status !== 200 || !r.data.token) return banner(r.status === 429 ? 'Too many attempts. Wait a minute.' : 'Sign-in failed.', 'bad');
            S.token = r.data.token;

            const me = await api('/auth/me');
            if (handleError(me)) return;
            const profile = me.data.data || {};
            const isOrganizer = (Array.isArray(profile.roles) ? profile.roles : []).some((x) => x && x.role === 'organizer');
            if (!isOrganizer) return await forbidden();

            S.orgs = ownOrganizers(profile);
            $('who').textContent = profile.name || '';
            const tags = $('orgTags');
            tags.textContent = '';
            Object.keys(S.orgs).forEach((id) => { if (S.orgs[id]) tags.appendChild(el('span', 'tag', S.orgs[id])); });
            banner('');
            show('view-dashboard');
            await loadEvents();
        } catch (e) {
            banner('No connection.', 'warn');
        } finally {
            $('loginBtn').disabled = false;
        }
    }

    async function logout() {
        try { if (S.token) await api('/auth/logout', { method: 'POST' }); } catch (e) { /* offline */ }
        signedOut();
    }

    document.addEventListener('DOMContentLoaded', () => {
        $('loginForm').addEventListener('submit', login);
        $('logoutBtn').addEventListener('click', logout);
        $('forbiddenBackBtn').addEventListener('click', () => signedOut());
    });
})();
