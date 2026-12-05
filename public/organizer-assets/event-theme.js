/* Tickabo theme-select picker (OD-042, Fix 2). Vanilla JS, no build step.
 * PATCH-13: the sign-in is the shared panel session (/panel-assets/session.js): one sign-in survives reloads, other
 * panels and tabs (token AES-GCM encrypted in IndexedDB, never Web Storage, never a URL). This page is a login
 * shell until session.js mounts its signed-in markup with the token.
 * One theme per event: the organizer picks their own event's theme; an admin changes any event's theme from this
 * same page — the role check after sign-in picks the organizer or the admin API. All data comes from the API.
 * Gradients are server-provided (hex only); they are applied through the CSSOM, never as markup.
 */
(function () {
    'use strict';
    const $ = (id) => document.getElementById(id);
    const meta = (n) => (document.querySelector('meta[name="' + n + '"]') || {}).content || '';
    const API = meta('tickabo-api');
    const EVENT = meta('tickabo-event');
    // Phase 4 (Brief B §3A): which Studio placement this is. The organizer page uses the organizer theme API only;
    // the admin page (/admin/events/{event}/theme) uses the admin theme API only (OD-037 role separation).
    const AREA = meta('tickabo-studio-area') === 'admin' ? 'admin' : 'organizer';
    const S = { token: null, isAdmin: false, data: null };

    function banner(text, kind) {
        const b = $('banner');
        b.textContent = text || '';
        b.className = 'banner ' + (kind || '');
        b.hidden = !text;
    }

    function show(id) {
        ['view-login', 'view-picker'].forEach((v) => { $(v).hidden = v !== id; });
        $('logoutBtn').hidden = id !== 'view-picker';
    }

    // PATCH-13: the server answered 401, so this token is dead everywhere: drop it from the shared session too.
    function expiredOut() {
        TickaboSession.expired(S.token);
        signedOut(TickaboSession.refusal(401));
    }

    function signedOut(msg) {
        S.token = null;
        S.data = null;
        show('view-login');
        $('who').textContent = '';
        if (msg) banner(msg, 'warn');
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

    async function apiHtml(path) {
        const res = await fetch(API + path, {
            method: 'GET', headers: { Accept: 'text/html', Authorization: 'Bearer ' + S.token },
            credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
        });
        return { status: res.status, ok: res.ok, html: res.ok ? await res.text() : '' };
    }

    function handleError(r) {
        if (r.status === 401) { expiredOut(); return true; }
        if (r.status === 403) { banner('This account cannot change this event\u2019s theme.', 'bad'); return true; }
        if (r.status === 422) { banner((r.data && r.data.message) || 'Check the colours (hex #RRGGBB).', 'warn'); return true; }
        if (r.status === 429) { banner('Too many requests. Wait a minute.', 'warn'); return true; }
        if (!r.ok) { banner('Something went wrong (' + r.status + ').', 'bad'); return true; }
        return false;
    }

    function base() {
        return S.isAdmin ? '/admin/events/' + EVENT + '/ticket-theme' : '/organizer/events/' + EVENT + '/ticket-theme';
    }

    function el(tag, cls, text) {
        const n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = text;
        return n;
    }

    function swatch(color) {
        const s = el('span', 'swatch');
        s.style.background = color;
        s.title = color;
        return s;
    }

    function gradChip(g) {
        const c = el('span', 'grad-chip');
        c.style.background = g.css;
        c.style.color = g.on_gradient;
        c.textContent = g.class;
        c.title = g.class + ': ' + g.from + ' \u2192 ' + g.to;
        return c;
    }

    function themeCard(t) {
        const card = el('div', 'theme-card');
        if (S.data && S.data.theme && S.data.theme.key === t.key) card.classList.add('selected');
        const head = el('div', 'theme-head');
        head.appendChild(el('b', null, t.name));
        // OD-042 (revised): each theme is a distinct full layout, not a colour swap.
        head.appendChild(el('span', 'muted small', t.layout === 'banner' ? 'Full-page banner' : 'Stub + ADMIT ONE'));
        card.appendChild(head);
        const meta = el('div', 'muted small', 'Page ' + (t.page || '') + ' · Grid ' + (t.grid || '') + ' · Terms ' + (t.terms || ''));
        card.appendChild(meta);
        const sw = el('div', 'swatches');
        sw.appendChild(swatch(t.primary));
        sw.appendChild(swatch(t.accent));
        card.appendChild(sw);
        const chips = el('div', 'grad-chips');
        Object.values(t.class_gradients || {}).forEach((g) => chips.appendChild(gradChip(g)));
        card.appendChild(chips);
        const btn = el('button', 'btn primary', 'Use this theme');
        btn.type = 'button';
        btn.addEventListener('click', () => save({ theme: t.key }));
        card.appendChild(btn);
        return card;
    }

    function render() {
        const d = S.data;
        const cur = $('currentTheme');
        cur.textContent = '';
        cur.appendChild(el('b', null, 'Current: ' + (d.theme ? d.theme.name : '—') + (d.explicit ? '' : ' (default)')));
        const chips = el('div', 'grad-chips');
        Object.values(d.class_gradients || {}).forEach((g) => chips.appendChild(gradChip(g)));
        cur.appendChild(chips);
        const grid = $('themeGrid');
        grid.textContent = '';
        (d.themes || []).forEach((t) => grid.appendChild(themeCard(t)));
        renderClasses();
        renderBackground();
        renderHeaderUpload();
        renderDisplay();
    }

    // Display options (OD-042 + FINAL A4 TICKET SPEC, steps 3/5/6/7): glass opacity, background
    // fit/position, header fit/position, manual text colour (Auto/White/Black) and page size
    // (A4/Legal/A3). Auto-adapt is the default; the manual choice overrides it; the server-side
    // contrast guard flips the colour if it would match the background. The resolved colour is
    // shown so the organizer sees what the text renders as.
    function renderDisplay() {
        const d = S.data;
        const opts = d.display_options || {};
        if ($('displayTextColor')) $('displayTextColor').value = opts.text_color || 'auto';
        if ($('displayFit')) $('displayFit').value = opts.fit || 'image';
        if ($('displayPageSize')) $('displayPageSize').value = opts.page_size || 'A4';
        if ($('glassOpacity')) $('glassOpacity').value = opts.glass_opacity === undefined || opts.glass_opacity === null ? 12 : opts.glass_opacity;
        if ($('backgroundFit')) $('backgroundFit').value = opts.background_fit || 'cover';
        if ($('backgroundPosition')) $('backgroundPosition').value = opts.background_position || 'center';
        if ($('headerPosition')) $('headerPosition').value = opts.header_position || 'center';
        // Two different colours, two different names: `theme.text_color_resolved` is the body text
        // (follows the page background); `header_text_color` is text over the header image.
        const word = (hex) => (hex === '#FFFFFF' ? 'white' : 'black');
        const body = d.theme && d.theme.text_color_resolved;
        const r = $('resolvedText');
        if (r) r.textContent = (body ? 'Body text renders ' + word(body) + ' on this page.' : '') + (d.header_text_color ? ' Text over the header image renders ' + word(d.header_text_color) + '.' : '');
    }

    // Ticket categories (step 8). The names are the event's own: the five seeded classes, this
    // event's ticket type names, and anything already saved. Nothing here is fixed in the page.
    function currentClass() {
        const typed = $('saveClassCustom') ? $('saveClassCustom').value.trim() : '';
        return typed || ($('saveClass') ? $('saveClass').value : 'General') || 'General';
    }

    function renderClasses() {
        const sel = $('saveClass');
        if (!sel) return;
        const keep = sel.value;
        const names = (S.data.classes && S.data.classes.length) ? S.data.classes : ['General'];
        const designs = S.data.class_designs || {};
        const backgrounds = S.data.class_backgrounds || [];
        sel.textContent = '';
        names.forEach((name) => {
            const o = document.createElement('option');
            o.value = name;
            const marks = [];
            if (designs[name]) marks.push('design saved');
            if (backgrounds.includes(name)) marks.push('own background');
            o.textContent = name + (marks.length ? ' (' + marks.join(', ') + ')' : '');
            sel.appendChild(o);
        });
        sel.value = names.includes(keep) ? keep : names[0];
    }

    async function saveDisplay(ev) {
        ev.preventDefault();
        const d = S.data;
        const body = {
            theme: d.theme ? d.theme.key : 'purple-full',
            text_color: $('displayTextColor').value,
            fit: $('displayFit').value,
            page_size: $('displayPageSize').value,
            glass_opacity: parseInt($('glassOpacity').value, 10),
            background_fit: $('backgroundFit').value,
            background_position: $('backgroundPosition').value,
            header_position: $('headerPosition').value,
        };
        if (body.theme === 'custom') {
            body.primary = d.theme.primary;
            body.accent = d.theme.accent;
            body.layout = d.theme.layout;
        }
        await save(body);
    }

    async function apiFile(path, field, file, extra) {
        const form = new FormData();
        form.append(field, file);
        Object.keys(extra || {}).forEach((k) => form.append(k, extra[k]));
        const res = await fetch(API + path, {
            method: 'POST', headers: { Accept: 'application/json', Authorization: 'Bearer ' + S.token },
            body: form, credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
        });
        let data = null;
        try { data = await res.json(); } catch (e) { /* empty */ }
        return { status: res.status, ok: res.ok, data: data || {} };
    }

    // Background (FINAL A4 TICKET SPEC, step 1): the full-page background image (layer 1).
    // A custom background upload is Admin + Moderator only — the organizer side has no background
    // endpoint at all, so the upload is shown only when the server says this account may use it.
    // The ticket surface over the background is frosted glass (step 3), so the background shows
    // through. No background presets exist yet; designer presets arrive with the assets.
    function renderBackground() {
        const box = $('backgroundUpload');
        if (!box) return;
        box.textContent = '';
        const d = S.data;
        if (d.has_background) box.appendChild(el('p', 'muted small', 'A full-page background is set for this event.'));
        if (d.can_upload_background) {
            const up = el('div', 'stack');
            const input = document.createElement('input');
            input.type = 'file'; input.accept = 'image/png,image/jpeg,image/webp'; input.className = 'input';
            input.setAttribute('aria-label', 'Upload a full-page background image');
            const upBtn = el('button', 'btn', 'Upload custom background');
            upBtn.type = 'button';
            upBtn.addEventListener('click', () => { if (input.files && input.files[0]) uploadBackground(input.files[0]); else banner('Choose an image first.', 'warn'); });
            // Whole event, or only the category picked at step 8 (its own background wins for it).
            const scope = document.createElement('select');
            scope.id = 'backgroundScope'; scope.className = 'input';
            scope.setAttribute('aria-label', 'Which tickets this background is for');
            [['event', 'All categories of this event'], ['class', 'Only the category picked at step 8']].forEach(([v, t]) => {
                const o = document.createElement('option'); o.value = v; o.textContent = t; scope.appendChild(o);
            });
            up.appendChild(scope);
            up.appendChild(input);
            up.appendChild(upBtn);
            const rm = el('button', 'btn', 'Remove background');
            rm.type = 'button';
            rm.addEventListener('click', removeBackground);
            up.appendChild(rm);
            box.appendChild(up);
            const own = d.class_backgrounds || [];
            if (own.length) box.appendChild(el('p', 'muted small', 'Categories with their own background: ' + own.join(', ') + '.'));
            const specs = d.asset_specs || {};
            const specText = ['background_a4', 'background_a3', 'background_legal'].map((k) => specs[k] ? specs[k].label + ' ' + specs[k].width + '×' + specs[k].height : null).filter(Boolean).join(' · ');
            if (specText) box.appendChild(el('p', 'muted small', 'Designer specs (300 DPI): ' + specText + '.'));
        } else {
            box.appendChild(el('p', 'muted small', 'A custom background is uploaded by an admin or moderator.'));
        }
        const saved = Object.entries(d.class_designs || {});
        if (saved.length) {
            box.appendChild(el('p', 'muted small', 'Saved per category: ' + saved.map(([c, e]) => c + ' (' + (e.theme || '—') + ')').join(', ') + '.'));
        }
    }

    function backgroundClass() {
        return $('backgroundScope') && $('backgroundScope').value === 'class' ? currentClass() : null;
    }

    async function uploadBackground(file) {
        banner('');
        const cls = backgroundClass();
        const r = await apiFile(base() + '/background', 'background', file, cls ? { class: cls } : {});
        if (handleError(r)) return;
        S.data = r.data.data || {};
        render();
        await loadPreview();
        banner(cls ? 'Background uploaded for ' + cls + '.' : 'Background uploaded.', 'ok');
    }

    async function removeBackground() {
        banner('');
        const cls = backgroundClass();
        const r = await api(base() + '/background', { method: 'DELETE', body: cls ? { class: cls } : undefined });
        if (handleError(r)) return;
        S.data = r.data.data || {};
        render();
        await loadPreview();
        banner(cls ? 'Background removed for ' + cls + '.' : 'Background removed.', 'ok');
    }

    // Header image (FINAL A4 TICKET SPEC, step 4): the organizer's own independent top header
    // image (e.g. the Sample Fest header), into the 1400x560 top-band slot, plus the 2
    // owner-supplied header-background presets for the purple themes. Header upload belongs to
    // moderator + organizer + admin; the admin side has the same endpoints. The header artwork
    // never duplicates the background (step 1).
    function renderHeaderUpload() {
        const box = $('headerUpload');
        if (!box) return;
        box.textContent = '';
        const d = S.data;
        const presets = (d.header_background_presets || []).filter((p) => (p.for_themes || []).includes(d.theme && d.theme.key));
        if (presets.length) {
            const grid = el('div', 'preset-grid');
            presets.forEach((p) => {
                const card = el('div', 'preset-card');
                const img = document.createElement('img');
                img.src = p.url; img.alt = p.name; img.className = 'preset-img';
                card.appendChild(img);
                card.appendChild(el('b', null, p.name));
                const btn = el('button', 'btn primary', 'Use this header background');
                btn.type = 'button';
                btn.addEventListener('click', () => saveBannerPreset(p.key));
                card.appendChild(btn);
                grid.appendChild(card);
            });
            box.appendChild(grid);
        }
        const up = el('div', 'stack');
        const input = document.createElement('input');
        input.type = 'file'; input.accept = 'image/png,image/jpeg,image/webp'; input.className = 'input';
        input.setAttribute('aria-label', 'Upload a header image');
        const upBtn = el('button', 'btn', 'Upload custom header');
        upBtn.type = 'button';
        upBtn.addEventListener('click', () => { if (input.files && input.files[0]) uploadBanner(input.files[0]); else banner('Choose an image first.', 'warn'); });
        up.appendChild(input);
        up.appendChild(upBtn);
        if (d.has_banner) {
            const rm = el('button', 'btn', 'Remove header background');
            rm.type = 'button';
            rm.addEventListener('click', removeBanner);
            up.appendChild(rm);
        }
        box.appendChild(up);
    }

    async function saveBannerPreset(key) {
        banner('');
        const r = await api(base() + '/banner/preset', { method: 'POST', body: { preset: key } });
        if (handleError(r)) return;
        S.data = r.data.data || {};
        render();
        await loadPreview();
        banner('Header background saved.', 'ok');
    }

    async function uploadBanner(file) {
        banner('');
        const r = await apiFile(base() + '/banner', 'banner', file);
        if (handleError(r)) return;
        S.data = r.data.data || {};
        render();
        await loadPreview();
        banner('Header background uploaded.', 'ok');
    }

    async function removeBanner() {
        banner('');
        const r = await api(base() + '/banner', { method: 'DELETE' });
        if (handleError(r)) return;
        S.data = r.data.data || {};
        render();
        await loadPreview();
        banner('Header background removed.', 'ok');
    }

    async function loadPreview() {
        // Per-category preview (OD-042, step 9): the View step shows the saved design for the
        // category picked at step 8; General when nothing is picked yet.
        const cls = currentClass();
        const r = await apiHtml(base() + '/preview?class=' + encodeURIComponent(cls));
        if (r.ok) {
            const box = $('previewBox');
            if (box) box.innerHTML = r.html;
        }
    }

    // Print (FINAL A4 TICKET SPEC, step 10): a print preview of a sample page at the chosen
    // paper size — the preview HTML carries the @page size, so the printed page IS A4 / Legal / A3.
    async function printPreview() {
        const cls = currentClass();
        const r = await apiHtml(base() + '/preview?class=' + encodeURIComponent(cls));
        if (!r.ok) { banner('Could not load the sample page.', 'warn'); return; }
        const w = window.open('', '_blank');
        if (!w) { banner('Allow pop-ups to see the print preview.', 'warn'); return; }
        w.document.write(r.html); w.document.close(); w.focus(); w.print();
    }

    // Save (FINAL A4 TICKET SPEC, step 11): the design is saved PER ticket category — the
    // current theme + display options go to the picked category only; other categories keep
    // theirs. Categories: General, VIP, VVIP, Premium and the rest.
    async function saveForCategory() {
        const d = S.data;
        const body = {
            theme: d.theme ? d.theme.key : 'purple-full',
            text_color: $('displayTextColor').value,
            fit: $('displayFit').value,
            page_size: $('displayPageSize').value,
            glass_opacity: parseInt($('glassOpacity').value, 10),
            background_fit: $('backgroundFit').value,
            background_position: $('backgroundPosition').value,
            header_position: $('headerPosition').value,
            class: currentClass(),
        };
        if (body.theme === 'custom') {
            body.primary = d.theme.primary;
            body.accent = d.theme.accent;
            body.layout = d.theme.layout;
        }
        await save(body);
        if ($('saveClassCustom') && $('saveClassCustom').value.trim()) {
            // The new name is now in the list the server returned: select it there and clear the box.
            const typed = $('saveClassCustom').value.trim().toLowerCase();
            const match = (S.data.classes || []).find((n) => n.toLowerCase() === typed);
            $('saveClassCustom').value = '';
            if (match) { $('saveClass').value = match; await loadPreview(); }
        }
    }

    async function load() {
        const r = await api(base());
        if (handleError(r)) return;
        S.data = r.data.data || {};
        render();
        await loadPreview();
    }

    async function save(body) {
        banner('');
        const r = await api(base(), { method: 'PUT', body });
        if (handleError(r)) return;
        S.data = r.data.data || {};
        render();
        await loadPreview();
        banner('Theme saved. Already-issued tickets use it too.', 'ok');
    }

    async function login(ev) {
        ev.preventDefault();
        const email = $('loginEmail').value.trim();
        const password = $('loginPassword').value;
        $('loginPassword').value = '';
        try {
            S.token = null;
            const r = await api('/auth/login', { method: 'POST', body: { email, password, token_name: 'event-theme' } });
            if (r.status !== 200 || !r.data.token) return banner(r.status === 429 ? 'Too many attempts. Wait a minute.' : 'Sign-in failed.', 'bad');
            const s = await TickaboSession.adopt(r.data);
            if (s.status !== 200) return signedOut(TickaboSession.refusal(s.status));
            await enter(s.token);
        } catch (e) { banner('No connection.', 'warn'); }
    }

    async function enter(token) {
        S.token = token;
        try {
            const me = await api('/auth/me');
            if (handleError(me)) return;
            const profile = me.data.data || {};
            const roles = (Array.isArray(profile.roles) ? profile.roles : []).map((x) => x && x.role);
            const isAdminRole = roles.includes('super_admin') || roles.includes('admin');
            const isOrganizer = roles.includes('organizer');
            S.isAdmin = AREA === 'admin';
            // PATCH-13: refuse the page, keep the browser's sign-in (it is shared with the other pages; revoking
            // it here would sign this account out of /account too). The API refuses this account anyway.
            if (AREA === 'admin' && !isAdminRole) {
                return signedOut('This Studio is the admin placement. Organizers open their event\u2019s Studio from the organizer dashboard.');
            }
            if (AREA === 'organizer' && !isOrganizer) {
                return signedOut(isAdminRole
                    ? 'This is the organizer Studio. Admins open the Studio from the admin console (Ticket Design Studio).'
                    : 'This page is for organizers and admins only.');
            }
            $('who').textContent = profile.name || '';
            $('backLink').href = S.isAdmin ? '/admin#studio' : '/organizer#studio';
            $('backLink').textContent = S.isAdmin ? '\u2190 Back to the admin dashboard' : '\u2190 Back to the organizer dashboard';
            banner('');
            show('view-picker');
            await load();
        } catch (e) {
            banner('No connection.', 'warn');
        }
    }

    async function logout() {
        S.token = null;
        await TickaboSession.signOut(); // revokes the token on the server, forgets it, signs out the other tabs
        signedOut();
    }

    // The panel's elements arrive with the mount (they are not in the login shell): wire them each time.
    TickaboSession.onMount(() => {
        $('displayForm').addEventListener('submit', saveDisplay);
        $('printBtn').addEventListener('click', printPreview);
        $('saveDesignBtn').addEventListener('click', saveForCategory);
        $('saveClass').addEventListener('change', () => loadPreview());
        if ($('saveClassCustom')) $('saveClassCustom').addEventListener('change', () => loadPreview());
        $('customForm').addEventListener('submit', (ev) => {
            ev.preventDefault();
            save({
                theme: 'custom',
                primary: $('customPrimary').value.trim(),
                accent: $('customAccent').value.trim(),
                layout: $('customLayout').value,
            });
        });
    });

    document.addEventListener('DOMContentLoaded', () => {
        $('loginForm').addEventListener('submit', login);
        $('logoutBtn').addEventListener('click', logout);
        TickaboSession.start(enter, signedOut);
    });
})();
