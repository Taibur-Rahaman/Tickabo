/* Tickabo home page editor (OD-046). Vanilla JS, no build step.
 * PATCH-13: the sign-in is the shared panel session (/panel-assets/session.js): one sign-in survives reloads, other
 * panels and tabs (token AES-GCM encrypted in IndexedDB, never Web Storage, never a URL). This page is a login
 * shell until session.js mounts its signed-in markup with the token.
 * Everything shown here comes from GET /api/admin/homepage after sign-in, and every change goes back through the
 * admin API, which checks the grant, validates the value and writes an audit row. Text is always placed with
 * textContent, never as markup.
 */
(function () {
    'use strict';
    const $ = (id) => document.getElementById(id);
    const API = (document.querySelector('meta[name="tickabo-api"]') || {}).content || '';
    const S = { token: null, data: null, dirty: {}, errors: {}, featured: [], featuredDirty: false, event: null };

    const SITE_SLOT_NAMES = {
        hero_background: 'Hero background',
        header: 'Default hero picture (header artwork)',
        footer: 'Default footer strip',
        promo: 'Default promo poster',
    };
    const EVENT_SLOT_NAMES = { header: 'Header artwork', footer: 'Footer strip', promo: 'Promo poster' };

    // ------------------------------------------------------------------ helpers
    function el(tag, attrs, children) {
        const n = document.createElement(tag);
        Object.keys(attrs || {}).forEach((k) => {
            const v = attrs[k];
            if (v === null || v === undefined || v === false) return;
            if (k === 'text') n.textContent = v;
            else if (k === 'class') n.className = v;
            else if (k === 'on') Object.keys(v).forEach((ev) => n.addEventListener(ev, v[ev]));
            else if (k === 'hidden') n.hidden = !!v;
            else if (k === 'disabled') n.disabled = !!v;
            else if (k === 'checked') n.checked = !!v;
            else if (k === 'value') n.value = v;
            else n.setAttribute(k, v === true ? '' : v);
        });
        (children || []).forEach((c) => { if (c) n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
        return n;
    }

    function banner(text, kind) {
        const b = $('banner');
        b.textContent = text || '';
        b.className = 'banner ' + (kind || '');
        b.hidden = !text;
        if (text) b.scrollIntoView({ block: 'nearest' });
    }

    async function api(path, opts) {
        opts = opts || {};
        const headers = { Accept: 'application/json' };
        if (S.token) headers.Authorization = 'Bearer ' + S.token;
        let body = opts.body;
        if (body && !(body instanceof FormData)) { headers['Content-Type'] = 'application/json'; body = JSON.stringify(body); }
        const res = await fetch(API + path, {
            method: opts.method || 'GET', headers, body,
            credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
        });
        let data = null;
        try { data = await res.json(); } catch (e) { /* empty */ }
        return { status: res.status, ok: res.ok, data: data || {} };
    }

    function firstError(r) {
        const errs = (r.data && r.data.errors) || {};
        const k = Object.keys(errs)[0];
        return k && errs[k] && errs[k][0] ? errs[k][0] : ((r.data && r.data.message) || '');
    }

    /** True when the response was a failure this function already reported. 422 is left to the caller. */
    function failed(r) {
        if (r.status === 401) { expiredOut(); return true; }
        if (r.status === 403) { signedOut('This account cannot edit the home page. It needs a Super Admin, or an admin with the home page grant.'); return true; }
        if (r.status === 429) { banner('Too many requests. Wait a minute.', 'warn'); return true; }
        if (r.status === 422) return false;
        if (!r.ok) { banner('Something went wrong (' + r.status + ').', 'bad'); return true; }
        return false;
    }

    function when(iso) {
        const d = new Date(iso);
        return isNaN(d) ? '' : d.toLocaleString([], { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
    }

    function eventLine(e) {
        const state = e.shown ? 'on the home page' : (e.status === 'published' ? 'already started' : e.status);
        return e.title + ' · ' + e.code + (e.starts_at ? ' · ' + when(e.starts_at) : '') + ' · ' + state;
    }

    // ------------------------------------------------------------------ texts
    function dirtyCount() { return Object.keys(S.dirty).length; }

    // Brief F point 18 (c): the save bar is always visible, so how texts save is never a mystery.
    // Nothing dirty: it says so and the button is disabled. Something dirty: it says how many
    // texts are waiting and the button saves them. A successful save puts the banner up ("N texts
    // saved. They are on the home page now.") and the bar back to "All texts saved".
    function renderSavebar() {
        const n = dirtyCount();
        $('textSavebar').hidden = false;
        $('textDirty').textContent = n === 0 ? 'All texts saved' : n + (n === 1 ? ' text' : ' texts') + ' changed, not saved yet';
        $('textSave').disabled = n === 0;
    }

    function fieldState(f, box) {
        const input = box.querySelector('.field-input');
        const value = input.value;
        const pendingReset = Object.prototype.hasOwnProperty.call(S.dirty, f.key) && S.dirty[f.key] === null;
        const state = box.querySelector('.field-state');
        const unsaved = Object.prototype.hasOwnProperty.call(S.dirty, f.key);
        state.textContent = unsaved ? (pendingReset ? 'Will go back to the original when saved' : 'Changed, not saved') : (f.changed ? 'Edited' : 'Original');
        state.className = 'field-state small ' + (unsaved ? 'is-unsaved' : (f.changed ? 'is-edited' : 'muted'));
        box.querySelector('.field-count').textContent = Array.from(value).length + ' / ' + f.max;
        box.querySelector('.field-reset').disabled = !f.changed && value === f.default;
        const orig = box.querySelector('.field-original');
        orig.hidden = value === f.default;
        orig.textContent = 'Original: ' + (f.default === '' ? '(empty)' : f.default);
        const err = box.querySelector('.field-error');
        err.textContent = S.errors[f.key] || '';
        err.hidden = !S.errors[f.key];
    }

    function fieldBox(f) {
        const id = 'f-' + f.key.replace(/[^a-z0-9]+/gi, '-');
        const input = f.multiline
            ? el('textarea', { id, class: 'input field-input', rows: '4', maxlength: String(f.max), spellcheck: 'false' })
            : el('input', { id, class: 'input field-input', type: 'text', maxlength: String(f.max), spellcheck: 'false', autocomplete: 'off' });
        const pending = Object.prototype.hasOwnProperty.call(S.dirty, f.key) ? S.dirty[f.key] : undefined;
        input.value = pending === undefined ? f.value : (pending === null ? f.default : pending);
        const box = el('div', { class: 'field', 'data-key': f.key }, [
            el('label', { for: id, class: 'field-label' }, [f.label, f.optional ? el('i', { class: 'muted small', text: ' optional' }) : null]),
            input,
            el('div', { class: 'field-foot' }, [
                el('span', { class: 'field-state small muted' }),
                el('span', { class: 'field-count small muted' }),
                el('button', { class: 'btn small field-reset', type: 'button', text: 'Reset' }),
            ]),
            el('p', { class: 'field-original small muted', hidden: true }),
            el('p', { class: 'field-error small', hidden: true, role: 'alert' }),
        ]);
        box.dataset.search = (f.label + ' ' + f.value + ' ' + f.default + ' ' + f.key).toLowerCase();
        input.addEventListener('input', () => {
            delete S.errors[f.key];
            if (input.value === f.value) delete S.dirty[f.key];
            else S.dirty[f.key] = input.value;
            fieldState(f, box);
            renderSavebar();
            groupCounts();
        });
        box.querySelector('.field-reset').addEventListener('click', () => {
            delete S.errors[f.key];
            input.value = f.default;
            // An edited text goes back by sending null; a text never edited is simply not changed.
            if (f.changed) S.dirty[f.key] = null;
            else delete S.dirty[f.key];
            fieldState(f, box);
            renderSavebar();
            groupCounts();
        });
        fieldState(f, box);
        return box;
    }

    function groupCounts() {
        document.querySelectorAll('#textGroups details').forEach((d) => {
            const keys = Array.from(d.querySelectorAll('.field')).map((b) => b.dataset.key);
            const unsaved = keys.filter((k) => Object.prototype.hasOwnProperty.call(S.dirty, k)).length;
            const edited = Number(d.dataset.edited || 0);
            d.querySelector('.group-count').textContent = keys.length + ' texts' + (edited ? ' · ' + edited + ' edited' : '') + (unsaved ? ' · ' + unsaved + ' not saved' : '');
        });
    }

    function renderTexts() {
        const open = new Set(Array.from(document.querySelectorAll('#textGroups details[open]')).map((d) => d.dataset.group));
        const first = document.querySelectorAll('#textGroups details').length === 0;
        const root = $('textGroups');
        root.textContent = '';
        let total = 0;
        (S.data.groups || []).forEach((g, i) => {
            const d = el('details', { class: 'group', 'data-group': g.key }, [
                el('summary', {}, [el('b', { text: g.title }), el('span', { class: 'group-count muted small' })]),
            ]);
            d.dataset.edited = String(g.fields.filter((f) => f.changed).length);
            if (first ? i === 3 : open.has(g.key)) d.open = true; // first visit: the hero is open, the usual place to start
            g.fields.forEach((f) => { d.appendChild(fieldBox(f)); total++; });
            root.appendChild(d);
        });
        $('textCount').textContent = total + ' texts';
        groupCounts();
        renderSavebar();
        applyFilter();
    }

    function applyFilter() {
        const q = $('textFilter').value.trim().toLowerCase();
        let shown = 0;
        document.querySelectorAll('#textGroups details').forEach((d) => {
            let any = false;
            d.querySelectorAll('.field').forEach((b) => {
                const hit = q === '' || b.dataset.search.indexOf(q) !== -1 || b.querySelector('.field-input').value.toLowerCase().indexOf(q) !== -1;
                b.hidden = !hit;
                if (hit) { any = true; shown++; }
            });
            d.hidden = !any;
            if (q !== '' && any) d.open = true;
        });
        if (q !== '') $('textCount').textContent = shown + (shown === 1 ? ' text matches' : ' texts match');
        else $('textCount').textContent = document.querySelectorAll('#textGroups .field').length + ' texts';
    }

    async function saveTexts() {
        if (!dirtyCount()) return;
        banner('');
        $('textSave').disabled = true;
        const r = await api('/admin/homepage/texts', { method: 'PUT', body: { texts: S.dirty } }).catch(() => null);
        $('textSave').disabled = false;
        if (!r) { banner('No connection. Nothing was saved.', 'warn'); return; }
        if (failed(r)) return;
        if (r.status === 422) {
            S.errors = {};
            const errs = r.data.errors || {};
            Object.keys(errs).forEach((k) => { if (k.indexOf('texts.') === 0) S.errors[k.slice(6)] = errs[k][0]; });
            renderTexts();
            const firstBad = document.querySelector('#textGroups .field-error:not([hidden])');
            if (firstBad) { firstBad.closest('details').open = true; firstBad.closest('.field').scrollIntoView({ block: 'center' }); }
            banner(Object.keys(S.errors).length ? 'Nothing was saved. Fix the marked texts and save again.' : (firstError(r) || 'Nothing was saved.'), 'warn');
            return;
        }
        const n = (r.data.changed || []).length;
        S.data = r.data.data;
        S.dirty = {};
        S.errors = {};
        renderTexts();
        banner(n ? n + (n === 1 ? ' text saved. It is on the home page now.' : ' texts saved. They are on the home page now.') : 'Nothing had changed.', 'ok');
    }

    // ------------------------------------------------------------------ images
    /** One upload card. cfg: { name, info, onUpload(file) -> response, onRemove() -> response, note } */
    function slotCard(cfg) {
        const info = cfg.info;
        const src = info.url || info.default_url || null;
        const preview = src ? el('img', { class: 'slot-img', src, alt: cfg.name + ' preview' }) : el('div', { class: 'slot-empty muted small', text: cfg.emptyText || 'No picture' });
        const status = el('p', { class: 'slot-status small muted', role: 'status', text: info.has_upload ? (info.url ? 'Your uploaded picture' : 'Uploaded. It shows once the event is published.') : (info.default_url ? 'The built-in picture' : 'Nothing uploaded') });
        const file = el('input', { type: 'file', accept: 'image/png,image/jpeg,image/webp', class: 'slot-file' });
        const choose = el('label', { class: 'btn primary slot-choose' }, [info.has_upload ? 'Replace picture' : 'Upload picture', file]);
        const remove = el('button', { class: 'btn', type: 'button', text: 'Remove', hidden: !info.has_upload });
        const card = el('div', { class: 'slot-card' }, [
            el('b', { text: cfg.name }),
            el('div', { class: 'slot-frame slot-frame--' + cfg.shape }, [preview]),
            status,
            el('div', { class: 'actions' }, [choose, remove]),
        ]);
        const say = (text, kind) => { status.textContent = text; status.className = 'slot-status small ' + (kind || 'muted'); };

        file.addEventListener('change', () => {
            const f = file.files && file.files[0];
            if (!f) return;
            const url = URL.createObjectURL(f);
            const probe = new Image();
            probe.onload = async () => {
                // Brief E fix: no recommended-size display — any size works, so no size note.
                say('Uploading…', 'muted');
                const r = await cfg.onUpload(f).catch(() => null);
                URL.revokeObjectURL(url);
                file.value = '';
                if (!r) { say('No connection. The picture was not uploaded.', 'is-bad'); return; }
                if (failed(r)) return;
                if (r.status !== 201) { say(firstError(r) || 'The picture was not accepted.', 'is-bad'); return; }
                cfg.onDone(r, 'Uploaded.');
            };
            probe.onerror = () => { URL.revokeObjectURL(url); file.value = ''; say('That file is not a picture this page can read. Use PNG, JPEG or WebP.', 'is-bad'); };
            probe.src = url;
        });
        remove.addEventListener('click', async () => {
            const r = await cfg.onRemove().catch(() => null);
            if (!r) { say('No connection. Nothing was removed.', 'is-bad'); return; }
            if (failed(r)) return;
            if (!r.ok) { say(firstError(r) || 'The picture could not be removed.', 'is-bad'); return; }
            cfg.onDone(r, 'Removed.');
        });
        return card;
    }

    function form(file) { const fd = new FormData(); fd.append('image', file); return fd; }

    function renderSiteSlots(message, slot) {
        const root = $('siteSlots');
        root.textContent = '';
        $('maxKb').textContent = String((S.data.limits && S.data.limits.max_kb) || 2048);
        Object.keys(S.data.artwork || {}).forEach((name) => {
            const card = slotCard({
                name: SITE_SLOT_NAMES[name] || name,
                shape: name === 'footer' ? 'strip' : (name === 'promo' ? 'poster' : 'wide'),
                info: S.data.artwork[name],
                emptyText: name === 'hero_background' ? 'No background picture: the hero keeps its plain lavender band.' : 'No picture',
                onUpload: (f) => api('/admin/homepage/artwork/' + name, { method: 'POST', body: form(f) }),
                onRemove: () => api('/admin/homepage/artwork/' + name, { method: 'DELETE' }),
                onDone: (r, text) => { S.data = r.data.data; renderSiteSlots(text, name); },
            });
            if (message && slot === name) { const st = card.querySelector('.slot-status'); st.textContent = message; st.className = 'slot-status small is-ok'; }
            root.appendChild(card);
        });
    }

    function renderEventSlots(message, slot) {
        const box = $('eventBox');
        if (!S.event) { box.hidden = true; return; }
        box.hidden = false;
        const d = S.event;
        $('eventTitle').textContent = d.title + ' · ' + d.public_code + (d.published ? '' : ' · ' + d.status + ': its pictures show on the home page once it is published');
        const root = $('eventSlots');
        root.textContent = '';
        Object.keys(d.slots || {}).forEach((name) => {
            const base = '/admin/events/' + encodeURIComponent(d.public_code) + '/artwork/' + name;
            const card = slotCard({
                name: EVENT_SLOT_NAMES[name] || name,
                shape: name === 'footer' ? 'strip' : (name === 'promo' ? 'poster' : 'wide'),
                info: d.slots[name],
                emptyText: d.slots[name].has_upload ? 'Uploaded. Not public until the event is published.' : 'No picture of its own: the site picture is used.',
                onUpload: (f) => api(base, { method: 'POST', body: form(f) }),
                onRemove: () => api(base, { method: 'DELETE' }),
                onDone: (r, text) => { S.event = r.data.data; renderEventSlots(text, name); },
            });
            if (message && slot === name) { const st = card.querySelector('.slot-status'); st.textContent = message; st.className = 'slot-status small is-ok'; }
            root.appendChild(card);
        });
    }

    async function searchEvents(q, listEl, action) {
        const r = await api('/admin/homepage/events?q=' + encodeURIComponent(q)).catch(() => null);
        listEl.textContent = '';
        if (!r) { listEl.appendChild(el('li', { class: 'muted small', text: 'No connection.' })); return; }
        if (failed(r)) return;
        const rows = r.data.data || [];
        if (!rows.length) { listEl.appendChild(el('li', { class: 'muted small', text: 'No event matches.' })); return; }
        rows.forEach((e) => listEl.appendChild(el('li', {}, [el('span', { text: eventLine(e) }), action(e)])));
    }

    async function openEvent(code) {
        const r = await api('/admin/events/' + encodeURIComponent(code) + '/artwork').catch(() => null);
        if (!r) { banner('No connection.', 'warn'); return; }
        if (failed(r)) return;
        if (r.status === 404 || !r.ok) { banner('There is no event with that code.', 'warn'); return; }
        banner('');
        S.event = r.data.data;
        $('eventResults').textContent = '';
        renderEventSlots();
    }

    // ------------------------------------------------------------------ social links
    function renderSocial(errors) {
        const root = $('socialFields');
        root.textContent = '';
        (S.data.social || []).forEach((s) => {
            const id = 'social-' + s.name;
            const err = errors && errors['social.' + s.name] ? errors['social.' + s.name][0] : '';
            root.appendChild(el('div', { class: 'field' }, [
                el('label', { for: id, class: 'field-label', text: s.label }),
                el('input', { id, class: 'input', type: 'url', value: s.url || '', maxlength: '300', placeholder: 'https://' + ((s.hosts || [])[0] || '') + '/your-page', 'data-social': s.name, autocomplete: 'off', spellcheck: 'false' }),
                el('p', { class: 'small ' + (err ? 'field-error' : 'muted'), text: err || (s.url ? 'Shown in the footer.' : 'Empty: not shown.') }),
            ]));
        });
    }

    async function saveSocial(ev) {
        ev.preventDefault();
        const social = {};
        document.querySelectorAll('#socialFields [data-social]').forEach((i) => { social[i.dataset.social] = i.value.trim(); });
        const r = await api('/admin/homepage/social', { method: 'PUT', body: { social } }).catch(() => null);
        if (!r) { banner('No connection. Nothing was saved.', 'warn'); return; }
        if (failed(r)) return;
        if (r.status === 422) {
            const typed = social;
            renderSocial(r.data.errors || {});
            Object.keys(typed).forEach((k) => { const i = document.querySelector('#socialFields [data-social="' + k + '"]'); if (i) i.value = typed[k]; });
            banner('Nothing was saved. Check the marked links.', 'warn');
            return;
        }
        S.data = r.data.data;
        renderSocial();
        banner('Social links saved.', 'ok');
    }

    // ------------------------------------------------------------------ sections + featured
    function renderSections() {
        const root = $('sectionFields');
        root.textContent = '';
        (S.data.sections || []).forEach((s) => {
            root.appendChild(el('label', { class: 'check' }, [
                el('input', { type: 'checkbox', checked: s.on, 'data-section': s.name }),
                el('span', { text: s.label }),
            ]));
        });
    }

    async function saveSections(ev) {
        ev.preventDefault();
        const sections = {};
        document.querySelectorAll('#sectionFields [data-section]').forEach((c) => { sections[c.dataset.section] = c.checked; });
        const r = await api('/admin/homepage/sections', { method: 'PUT', body: { sections } }).catch(() => null);
        if (!r) { banner('No connection. Nothing was saved.', 'warn'); return; }
        if (failed(r)) return;
        if (!r.ok) { banner(firstError(r) || 'Nothing was saved.', 'warn'); return; }
        S.data = r.data.data;
        renderSections();
        renderFeatured(); // the slider may have moved: the "no event picked" warning follows it
        banner('Sections saved.', 'ok');
    }

    function renderFeatured() {
        const f = S.data.featured || { max: 8 };
        $('featuredNote').textContent = 'Pick up to ' + f.max + ' events, in the order they should slide. With none picked, the Featured section shows nothing. Only a published event that has not started yet is shown; the others wait in the list.';
        // Brief F point 18 (b): the slider is ON but nothing is picked, so the public Featured section
        // shows nothing. Say so as a warning — do not auto-pick an event.
        const featuredOn = (S.data.sections || []).some((s) => s.name === 'featured' && s.on);
        const warn = $('featuredWarning');
        warn.hidden = !(featuredOn && !S.featured.length);
        warn.textContent = 'No event picked — the Featured section shows nothing on the home page, even though the Featured events slider is on.';
        const root = $('featuredList');
        root.textContent = '';
        if (!S.featured.length) root.appendChild(el('li', { class: 'muted small', text: 'No event picked: the Featured section shows nothing.' }));
        S.featured.forEach((e, i) => {
            const move = (by) => () => { const j = i + by; if (j < 0 || j >= S.featured.length) return; const t = S.featured[i]; S.featured[i] = S.featured[j]; S.featured[j] = t; S.featuredDirty = true; renderFeatured(); };
            root.appendChild(el('li', {}, [
                el('span', { text: eventLine(e) }),
                el('span', { class: 'actions' }, [
                    el('button', { class: 'btn small', type: 'button', text: 'Up', 'aria-label': 'Move ' + e.title + ' up', disabled: i === 0, on: { click: move(-1) } }),
                    el('button', { class: 'btn small', type: 'button', text: 'Down', 'aria-label': 'Move ' + e.title + ' down', disabled: i === S.featured.length - 1, on: { click: move(1) } }),
                    el('button', { class: 'btn small', type: 'button', text: 'Remove', 'aria-label': 'Remove ' + e.title, on: { click: () => { S.featured.splice(i, 1); S.featuredDirty = true; renderFeatured(); } } }),
                ]),
            ]));
        });
        $('featuredSave').textContent = S.featuredDirty ? 'Save featured events (not saved yet)' : 'Save featured events';
    }

    async function saveFeatured() {
        const r = await api('/admin/homepage/featured', { method: 'PUT', body: { events: S.featured.map((e) => e.code) } }).catch(() => null);
        if (!r) { banner('No connection. Nothing was saved.', 'warn'); return; }
        if (failed(r)) return;
        if (!r.ok) { banner(firstError(r) || 'Nothing was saved.', 'warn'); return; }
        S.data = r.data.data;
        S.featured = (S.data.featured.events || []).slice();
        S.featuredDirty = false;
        renderFeatured();
        banner(S.featured.length ? 'Featured events saved.' : 'No event is picked now: the Featured section shows nothing.', 'ok');
    }

    // ------------------------------------------------------------------ page
    function showTab(name) {
        document.querySelectorAll('.tab').forEach((t) => { const on = t.dataset.tab === name; t.classList.toggle('on', on); t.setAttribute('aria-selected', on ? 'true' : 'false'); });
        document.querySelectorAll('.tab-panel').forEach((p) => { p.hidden = p.id !== 'tab-' + name; });
    }

    function renderAll() {
        renderTexts();
        renderSiteSlots();
        renderEventSlots();
        renderSocial();
        renderSections();
        S.featured = ((S.data.featured && S.data.featured.events) || []).slice();
        S.featuredDirty = false;
        renderFeatured();
    }

    async function load() {
        const r = await api('/admin/homepage');
        if (failed(r)) return false;
        S.data = r.data.data || {};
        renderAll();
        return true;
    }

    // PATCH-13: the server answered 401, so this token is dead everywhere: drop it from the shared session too.
    function expiredOut() {
        TickaboSession.expired(S.token);
        signedOut(TickaboSession.refusal(401));
    }

    // Brief L (AD-02): no valid token (first visit, logout, expired) goes to the unified
    // /login instead of the embedded form; a wrong-role refusal message keeps the
    // shell so the account sees why. next= returns here after sign-in.
    function redirectToLogin() {
        location.replace('/login?next=' + encodeURIComponent(location.pathname));
    }

    function signedOut(msg) {
        if (!msg || (typeof TickaboSession !== 'undefined' && msg === TickaboSession.refusal(401))) return redirectToLogin();
        S.token = null; S.data = null; S.dirty = {}; S.errors = {}; S.event = null; S.featured = [];
        document.body.classList.remove('console-on');
        $('view-login').hidden = false;
        $('view-editor').hidden = true;
        $('logoutBtn').hidden = true;
        $('who').textContent = '';
        if (window.TickaboPanelNav) window.TickaboPanelNav.hide();
        banner(msg || '', msg ? 'warn' : '');
    }

    async function logout() {
        S.token = null;
        await TickaboSession.signOut(); // revokes the token on the server, forgets it, signs out the other tabs
        signedOut();
    }

    async function login(ev) {
        ev.preventDefault();
        const email = $('loginEmail').value.trim();
        const password = $('loginPassword').value;
        $('loginPassword').value = '';
        try {
            S.token = null;
            const r = await api('/auth/login', { method: 'POST', body: { email, password, portal: (window.TickaboSession && TickaboSession.portal ? TickaboSession.portal() : 'customer'), token_name: 'homepage-editor' } });
            if (r.status !== 200 || !r.data.token) { banner(r.status === 429 ? 'Too many attempts. Wait a minute.' : (r.status === 403 && r.data && r.data.message ? r.data.message : 'Sign-in failed.'), 'bad'); return; }
            if (typeof TickaboSession === 'undefined') return banner('Sign-in could not load. Refresh the page and try again.', 'bad');
            const s = await TickaboSession.adopt(r.data);
            if (s.status !== 200) return signedOut(TickaboSession.refusal(s.status));
            await enter(s.token);
        } catch (e) { banner('No connection.', 'warn'); }
    }

    async function enter(token) {
        S.token = token;
        // Item 34 (§N14): the editor lives in the admin console, like /admin — the full-width shell applies
        // as soon as the editor opens, not only after the data loads. The old gate (add console-on only
        // when #topSearch exists, after load()) left the whole editor inside the 480px sign-in shell
        // (.shell-main) whenever that check did not run — sidebar rendered, editor squeezed. The dashboard
        // adds the class unconditionally in enter(); a non-admin never gets here (load() 403s and signedOut()
        // removes the class again).
        document.body.classList.add('console-on');
        try {
            const me = await api('/auth/me');
            banner('');
            if (!(await load())) return;
            $('who').textContent = (me.data.data && me.data.data.name) || '';
            showWho(me.data.data || {});
            $('view-login').hidden = true;
            $('view-editor').hidden = false;
            $('logoutBtn').hidden = false;
            if (window.TickaboPanelNav) window.TickaboPanelNav.show(S.token, logout);
        } catch (e) {
            banner('No connection.', 'warn');
        }
    }

    // Brief F point 18 (a): the console top bar + sidebar identity (same as the admin dashboard).
    function showWho(me) {
        const name = (me && (me.name || me.email)) || '';
        const roles = ((me && me.roles) || []).map((a) => a.role);
        const role = roles.indexOf('super_admin') >= 0 ? 'Super Admin' : 'Admin';
        const initials = name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0].toUpperCase()).join('') || 'A';
        ['topName', 'sideName'].forEach((id) => { const n = $(id); if (n) n.textContent = name; });
        ['topRole', 'sideRole'].forEach((id) => { const n = $(id); if (n) n.textContent = role; });
        ['topAvatar', 'sideAvatar'].forEach((id) => { const n = $(id); if (n) n.textContent = initials; });
    }

    function toggleBell() {
        const open = $('bellPanel').hidden;
        $('bellPanel').hidden = !open;
        $('bellBtn').setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    // The console search is orders-scoped on the dashboard; from this page it takes the admin to
    // the dashboard's Orders page. The typed query does not travel with it (the dashboard reads
    // its own search box, not the URL).
    function topSearch(ev) {
        ev.preventDefault();
        window.location.href = '/admin#orders';
    }

    // The panel's elements arrive with the mount (they are not in the login shell): wire them each time.
    // Brief K: bind by id, skipping a missing element instead of throwing — one absent
    // node used to abort this whole callback and leave every later button dead.
    function on(id, evName, fn) { const n = $(id); if (n) n.addEventListener(evName, fn); }

    if (typeof TickaboSession !== 'undefined') TickaboSession.onMount(() => {
        const signOut = $('consoleSignOut'); if (signOut) signOut.addEventListener('click', logout);
        const bell = $('bellBtn'); if (bell) bell.addEventListener('click', toggleBell);
        const search = $('topSearch'); if (search) search.addEventListener('submit', topSearch);
        document.querySelectorAll('.tab').forEach((t) => t.addEventListener('click', () => showTab(t.dataset.tab)));
        on('previewBtn', 'click', () => { window.open('/', '_blank', 'noopener'); });
        on('textFilter', 'input', applyFilter);
        on('textSave', 'click', saveTexts);
        on('textDiscard', 'click', () => { S.dirty = {}; S.errors = {}; banner(''); renderTexts(); });
        on('socialForm', 'submit', saveSocial);
        on('sectionsForm', 'submit', saveSections);
        on('featuredSave', 'click', saveFeatured);
        on('eventFind', 'submit', (ev) => {
            ev.preventDefault();
            const q = $('eventQuery').value.trim();
            if (/^ev-[a-z0-9]{6}$/i.test(q)) { openEvent(q.toUpperCase()); return; }
            searchEvents(q, $('eventResults'), (e) => el('button', { class: 'btn small', type: 'button', text: 'Choose', on: { click: () => openEvent(e.code) } }));
        });
        on('featuredFind', 'submit', (ev) => {
            ev.preventDefault();
            const max = (S.data.featured && S.data.featured.max) || 8;
            searchEvents($('featuredQuery').value.trim(), $('featuredResults'), (e) => {
                const has = S.featured.some((x) => x.code === e.code);
                return el('button', {
                    class: 'btn small', type: 'button', text: has ? 'In the list' : 'Add', disabled: has || S.featured.length >= max,
                    on: { click: (c) => { S.featured.push(e); S.featuredDirty = true; renderFeatured(); c.target.disabled = true; c.target.textContent = 'In the list'; } },
                });
            });
        });
    });

    document.addEventListener('DOMContentLoaded', () => {
        $('loginForm').addEventListener('submit', login);
        $('logoutBtn').addEventListener('click', logout);
        window.addEventListener('beforeunload', (ev) => { if (dirtyCount() || S.featuredDirty) { ev.preventDefault(); ev.returnValue = ''; } });
        if (typeof TickaboSession !== 'undefined') TickaboSession.start(enter, signedOut);
    });
})();
