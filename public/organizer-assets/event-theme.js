/* Tickabo Ticket Studio (Phase 6, Brief D; OD-042; rebuilt Brief E follow-up item 5 to the owner-approved
 * "Layered Ticket" demo, same-to-same: same panels, same order, same controls — in English, wired to the
 * real backend. Vanilla JS, no build step.
 * PATCH-13: the sign-in is the shared panel session (/panel-assets/session.js): one sign-in survives reloads, other
 * panels and tabs (token AES-GCM encrypted in IndexedDB, never Web Storage, never a URL). This page is a login
 * shell until session.js mounts its signed-in markup with the token.
 * Preview-first: on entry only the event + category bar and the ticket preview show. Edit opens the left panels;
 * every change previews live through the server (the same validated body a save sends, rendered on an unsaved
 * copy), and Save stores the design for that ticket category and closes the panels again.
 * "Sample Fest" is always in the event list: a practice ticket with no event behind it (nothing is stored).
 * The role check after sign-in picks the organizer or the admin API; the server enforces every right.
 * Server-provided colours are applied through the CSSOM, never as markup.
 * Layered model (demo): one full-page background image (layer 1), a low-opacity glass layer over it,
 * independent header artwork, shapes/info containers, dynamic info from the event, a server QR, and the
 * "Ticketing Partner: Tickabo" footer — all rendered by the server ticket renderer, so the preview is the
 * real ticket. Full-width A4 (190 mm usable, 10 mm margins), never shrunk to fit the height.
 * Demo elements that cannot be reproduced in the real Studio (no demo data, real backend): the demo's
 * event create/rename/delete (events are opened in the Create Event wizard); category rename/delete
 * (categories are the event's own ticket types); the editable ticket-info fields (a real ticket's
 * name/phone/ticket/order numbers come from the buyer and the order — Brief I: those four are the only
 * sample fields; the category, date, venue, price and gate always show the event's real data, and
 * season/tagline/artists are the event's stored header lines, saved with the design); the Stretch fit
 * and the separate header-text tone (the server only supports
 * cover/contain for the background and resolves header text from the artwork automatically); the four
 * custom-theme text colours (the server derives text colours for contrast). The info panel shows the
 * event's real data instead, and the ticket itself is the server render, not the demo's client ticket.
 */
(function () {
    'use strict';
    const $ = (id) => document.getElementById(id);
    // Theme-page fix (2026-12-09): a missing element must never kill the boot or the rest of the
    // wiring. The 2026-12-09 live check ran a stale Studio script against a newer blade: one
    // `$('...').value = ...` on a missing id threw inside render(), the boot died with
    // "No connection." and the preview never loaded. Every direct DOM write below goes through
    // these guards, and every listener through on().
    const on = (id, evName, fn) => { const n = $(id); if (n) n.addEventListener(evName, fn); };
    const setText = (id, text) => { const n = $(id); if (n) n.textContent = text; };
    const setVal = (id, value) => { const n = $(id); if (n) n.value = value; };
    const setHidden = (id, hidden) => { const n = $(id); if (n) n.hidden = hidden; };
    const meta = (n) => (document.querySelector('meta[name="' + n + '"]') || {}).content || '';
    const API = meta('tickabo-api');
    const SAMPLE = '__sample';
    // Phase 4 (Brief B §3A): which Studio placement this is. The organizer page uses the organizer theme API only;
    // the admin page (/admin/events/{event}/theme) uses the admin theme API only (OD-037 role separation).
    const AREA = meta('tickabo-studio-area') === 'admin' ? 'admin' : 'organizer';
    const S = {
        token: null, isAdmin: false, data: null, event: meta('tickabo-event') || null, events: [],
        draft: null, cls: 'General', editing: false, customs: [], customSeq: 0, timer: null, seq: 0, artwork: null,
        glassTouched: false, bgLabel: 'none', info: {}, bgThumb: null, netFail: false,
        bannerRules: null, backgroundRules: null,
    };
    const PAGE_NAMES = { A4: 'A4 (210 × 297 mm)', Legal: 'Legal (216 × 356 mm)', A3: 'A3 (297 × 420 mm)' };
    const PAGE_LABELS = { A4: 'A4 (210 × 297 mm)', Legal: 'Legal (216 × 356 mm)', A3: 'A3 (297 × 420 mm)' };
    const STANDARD_TERMS = [
        'One ticket admits one person only.',
        'Age limit: 16+. Valid ticket and photo ID required.',
        'Tickets are non-transferable, non-refundable & non-resalable.',
        'Weapons, alcohol, drugs, tobacco/vapes, outside food & drinks are prohibited.',
        'Bags, power banks, chargers & Bluetooth speakers are not allowed.',
        'Security checks may be conducted at entry.',
        'No refund unless the event is cancelled.',
        'Management reserves the right to refuse entry or remove anyone causing disturbance or posing a security risk.',
        'CCTV, photography and videography will be in operation at the venue.',
        'Tickabo is responsible only for ticketing services. All event-related matters, including event management and decisions, are the responsibility of the Event Management Company.',
    ];
    // Custom Theme builder fields (Layered Ticket demo order: border, main box background, main text,
    // header box background, info box background, info box text, terms box background, terms text,
    // pill/footer background — plus the theme's own primary, accent and second accent).
    const CUSTOM_FIELDS = [
        ['primary', 'customPrimary'], ['accent', 'customAccent'], ['accent2', 'customAccent2'], ['border', 'customBorder'],
        ['page_bg', 'customPageBg'], ['wash_ink', 'customWashInk'], ['head_bg', 'customHeadBg'], ['grid_bg', 'customGridBg'],
        ['card_ink', 'customCardInk'], ['terms_bg', 'customTermsBg'], ['terms_ink', 'customTermsInk'], ['pill_bg', 'customPillBg'],
    ];
    const OPTION_KEYS = ['text_color', 'header_text_tone', 'fit', 'page_size', 'glass_opacity', 'background_fit', 'background_position', 'header_position'];
    // Ticket-info panel fields: [input id, sample override key]. Brief I: a SAMPLE is offered only where
    // real data cannot exist before a sale (name, phone, ticket ID, order ID). The category and the date
    // are the event's own and are not editable here. Season / tagline / artists are the event's header
    // lines: they are filled from the event, preview as typed and are saved with the design (admin).
    const INFO_FIELDS = [['infoName', 'name'], ['infoPhone', 'phone'], ['infoTicket', 'ticket'], ['infoOrder', 'order'], ['infoSeason', 'season'], ['infoTagline', 'tagline'], ['infoArtists', 'artists']];
    const LINE_KEYS = ['season', 'tagline', 'artists'];
    // The demo's glass slider runs 0–40 (default 10). The server still accepts 0–100; a design saved
    // earlier with a higher value keeps it — the slider only writes when the user moves it.
    const GLASS_MAX = 40;
    const GLASS_DEFAULT = 10;

    function banner(text, kind) {
        const b = $('banner');
        if (!b) return;
        b.textContent = text || '';
        b.className = 'banner ' + (kind || '');
        b.hidden = !text;
    }

    function show(id) {
        ['view-login', 'view-picker'].forEach((v) => { const n = $(v); if (n) n.hidden = v !== id; });
        setHidden('logoutBtn', id !== 'view-picker');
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
        S.token = null;
        S.data = null;
        document.body.classList.remove('console-on');
        show('view-login');
        setText('who', '');
        if (msg) banner(msg, 'warn');
    }

    // A rejected fetch (offline, DNS, connection reset) returns status 0 instead of throwing, so the
    // boot can tell a network failure from a server answer and retry once instead of dying on it.
    async function api(path, opts) {
        opts = opts || {};
        const headers = { Accept: 'application/json' };
        if (S.token) headers.Authorization = 'Bearer ' + S.token;
        if (opts.body) headers['Content-Type'] = 'application/json';
        let res;
        try {
            res = await fetch(API + path, {
                method: opts.method || 'GET', headers, body: opts.body ? JSON.stringify(opts.body) : undefined,
                credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
            });
        } catch (e) { return { status: 0, ok: false, data: {} }; }
        let data = null;
        try { data = await res.json(); } catch (e) { /* empty */ }
        return { status: res.status, ok: res.ok, data: data || {} };
    }

    async function apiHtml(path) {
        let res;
        try {
            res = await fetch(API + path, {
                method: 'GET', headers: { Accept: 'text/html', Authorization: 'Bearer ' + S.token },
                credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
            });
        } catch (e) { return { status: 0, ok: false, html: '' }; }
        return { status: res.status, ok: res.ok, html: res.ok ? await res.text() : '' };
    }

    async function apiFile(path, field, file, extra) {
        const form = new FormData();
        form.append(field, file);
        Object.keys(extra || {}).forEach((k) => form.append(k, extra[k]));
        let res;
        try {
            res = await fetch(API + path, {
                method: 'POST', headers: { Accept: 'application/json', Authorization: 'Bearer ' + S.token },
                body: form, credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
            });
        } catch (e) { return { status: 0, ok: false, data: {} }; }
        let data = null;
        try { data = await res.json(); } catch (e) { /* empty */ }
        return { status: res.status, ok: res.ok, data: data || {} };
    }

    // H-I1: check an image in the browser BEFORE uploading it, with the same limits the server
    // enforces, so a wrong format, an oversize file or a too-small image is refused at once with
    // a clear message instead of after a round trip. Returns the message, or null when the file
    // passes. When no rules are known (the catalogue did not load) the check is skipped — the
    // server still validates.
    function humanSize(bytes) {
        if (bytes >= 1024 * 1024) return (Math.round(bytes / (1024 * 1024) * 10) / 10) + ' MB';
        return Math.max(1, Math.round(bytes / 1024)) + ' KB';
    }

    function imageDimensions(file) {
        return new Promise((resolve) => {
            const url = URL.createObjectURL(file);
            const img = new Image();
            img.onload = () => { URL.revokeObjectURL(url); resolve({ w: img.naturalWidth, h: img.naturalHeight }); };
            img.onerror = () => { URL.revokeObjectURL(url); resolve(null); };
            img.src = url;
        });
    }

    async function checkImageFile(file, rules) {
        if (!rules) return null;
        const byType = { 'image/png': 'PNG', 'image/jpeg': 'JPEG', 'image/webp': 'WebP' };
        let format = byType[file.type] || null;
        if (!format) {
            const ext = (file.name.split('.').pop() || '').toLowerCase();
            format = ext === 'jpg' ? 'JPEG' : (ext === 'png' ? 'PNG' : (ext === 'webp' ? 'WebP' : null));
        }
        if (!format) return 'Only PNG, JPEG and WebP images are accepted — this file is not one of those.';
        if (file.size > rules.max_kb * 1024) return 'The image is ' + humanSize(file.size) + ' — it must be at most ' + rules.max_kb + ' KB.';
        const dims = await imageDimensions(file);
        if (!dims) return 'The ' + format + ' image could not be read — it may be damaged. Try a different file.';
        if (Math.min(dims.w, dims.h) < rules.min_px || Math.max(dims.w, dims.h) > rules.max_px) {
            return 'The image is ' + dims.w + '×' + dims.h + ' pixels — each side must be between ' + rules.min_px + ' and ' + rules.max_px + ' pixels.';
        }
        if (rules.max_pixels && dims.w * dims.h > rules.max_pixels) {
            return 'The image is ' + dims.w + '×' + dims.h + ' pixels — images must be at most ' + (rules.max_pixels / 1000000) + ' megapixels.';
        }
        return null;
    }

    function handleError(r) {
        if (r.status === 0) { S.netFail = true; banner('No connection. Check the network and try again.', 'warn'); return true; }
        if (r.status === 401) { expiredOut(); return true; }
        if (r.status === 403) { banner('This account cannot change this event\u2019s tickets.', 'bad'); return true; }
        if (r.status === 422) { banner((r.data && r.data.message) || 'Check the values.', 'warn'); return true; }
        if (r.status === 429) { banner('Too many requests. Wait a minute.', 'warn'); return true; }
        if (!r.ok) { banner('Something went wrong (' + r.status + ').', 'bad'); return true; }
        return false;
    }

    const isSample = () => S.event === SAMPLE || !S.event;
    const side = () => (S.isAdmin ? '/admin' : '/organizer');

    function base() {
        return S.isAdmin ? '/admin/events/' + S.event + '/ticket-theme' : '/organizer/events/' + S.event + '/ticket-theme';
    }

    function artworkBase() {
        return S.isAdmin ? '/admin/events/' + S.event + '/artwork/' : '/organizer/events/' + S.event + '/artwork/';
    }

    function el(tag, cls, text) {
        const n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = text;
        return n;
    }

    function escHtml(s) { return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); }

    // ------------------------------------------------------------------ draft (the design being edited)

    // The saved design of one category: its own per-category entry, else the event-level design.
    function savedDesign(cls) {
        const d = S.data || {};
        const own = (d.class_designs || {})[cls];
        const draft = {};
        const src = own || null;
        if (src) {
            draft.theme = src.theme;
            CUSTOM_FIELDS.forEach(([k]) => { if (src[k]) draft[k] = src[k]; });
            if (src.layout) draft.layout = src.layout;
        } else if (d.theme) {
            draft.theme = d.theme.key;
            if (d.theme.key === 'custom') {
                draft.primary = d.theme.primary; draft.accent = d.theme.accent; draft.layout = d.theme.layout;
                ['border', 'page_bg', 'wash_ink', 'head_bg', 'grid_bg', 'card_ink', 'terms_bg', 'terms_ink', 'pill_bg'].forEach((k) => { if (d.theme[k]) draft[k] = d.theme[k]; });
                if (d.theme.strip_to && d.theme.strip_to !== d.theme.accent) draft.accent2 = d.theme.strip_to;
            }
        } else {
            draft.theme = 'purple-full';
        }
        const opts = Object.assign({}, d.display_options || {});
        if (own) OPTION_KEYS.forEach((k) => { if (own[k] !== undefined) opts[k] = own[k]; });
        OPTION_KEYS.forEach((k) => { draft[k] = opts[k]; });
        if (draft.glass_opacity === undefined || draft.glass_opacity === null) draft.glass_opacity = GLASS_DEFAULT;
        return draft;
    }

    function sampleDesign() {
        return { theme: 'purple-stub', glass_opacity: GLASS_DEFAULT, background_fit: 'cover', background_position: 'center', fit: 'image',
            header_position: 'center', text_color: 'auto', page_size: 'A4', background_preset: 'purple-night', header_preset: null };
    }

    function draftQuery(draft, cls) {
        const p = new URLSearchParams();
        p.set('theme', draft.theme || 'purple-full');
        if (draft.theme === 'custom') {
            CUSTOM_FIELDS.forEach(([k]) => { if (draft[k]) p.set(k, draft[k]); });
            p.set('layout', draft.layout || 'stub');
        }
        OPTION_KEYS.forEach((k) => { if (draft[k] !== undefined && draft[k] !== null && draft[k] !== '') p.set(k, String(draft[k])); });
        // Brief G item 3: preset picks ride the draft preview for the organizer too (preview-only —
        // the server renders them from the preset files, nothing is stored). The admin side sets
        // these only on Sample Fest, so its real-event previews are unchanged.
        if (draft.background_preset) p.set('background_preset', draft.background_preset);
        if (draft.header_preset) p.set('header_preset', draft.header_preset);
        return p.toString();
    }

    function saveBody() {
        const body = { theme: S.draft.theme || 'purple-full', class: S.cls };
        if (body.theme === 'custom') {
            CUSTOM_FIELDS.forEach(([k]) => { if (S.draft[k]) body[k] = S.draft[k]; });
            body.layout = S.draft.layout || 'stub';
        }
        OPTION_KEYS.forEach((k) => { if (S.draft[k] !== undefined && S.draft[k] !== null && S.draft[k] !== '') body[k] = S.draft[k]; });
        body.glass_opacity = parseInt(body.glass_opacity, 10) || 0;
        return body;
    }

    // ------------------------------------------------------------------ preview (the true page canvas)

    function frame(html, pageSize, fit) {
        const f = document.createElement('iframe');
        // No scripts in the frame; same origin only so the page can read the content height and grow the
        // frame to it — the whole page always shows, nothing is cut off at the bottom.
        f.setAttribute('sandbox', 'allow-same-origin');
        f.className = 'page-frame' + (pageSize === 'Legal' ? ' legal' : pageSize === 'A3' ? ' a3' : '');
        f.title = 'Ticket preview';
        f.srcdoc = html;
        f.addEventListener('load', () => {
            try {
                const doc = f.contentDocument;
                if (!doc || !doc.documentElement) return; // empty frame: keep the page ratio
                const need = Math.max(doc.documentElement.scrollHeight, doc.body ? doc.body.scrollHeight : 0);
                const ratio = pageSize === 'Legal' ? 356 / 216 : pageSize === 'A3' ? 420 / 297 : 297 / 210;
                const pageH = Math.round(f.clientWidth * ratio);
                f.style.height = Math.max(pageH, need) + 'px';
                f.style.aspectRatio = 'auto';
                if (fit) fitFrame(f);
            } catch (e) { /* keep the page ratio */ }
        });
        return f;
    }

    // Brief H-A1 v2 (A1-3): the preview renders at the true 794px page width and only SHRINKS
    // on screen — transform: scale(columnWidth / 794) — so the render is identical to the
    // printed ticket. The wrapper is sized to the scaled frame, so no gap is left below it.
    // The full-page/print modal is never scaled (it shows the true page).
    function fitFrame(f) {
        const box = $('previewBox');
        const avail = box ? box.clientWidth : 0;
        const scale = avail > 0 ? Math.min(1, avail / 794) : 1;
        f.style.transform = scale === 1 ? '' : 'scale(' + scale + ')';
        const h = parseFloat(f.style.height) || 0;
        if (f.parentElement) {
            f.parentElement.style.height = h ? Math.round(h * scale) + 'px' : '';
            f.parentElement.style.width = Math.round(794 * scale) + 'px';
            f.parentElement.style.margin = '0 auto';
        }
    }

    // Ticket-info fields as the sample_* query params the preview endpoints accept. For a real event
    // the three header lines are sent as the whole draft (sample_lines=1: an empty field = no line), so
    // the preview shows exactly what saving them prints; on Sample Fest an empty field keeps its sample.
    function infoQuery() {
        const p = new URLSearchParams();
        const o = S.info || {};
        if (o.name) p.set('sample_name', o.name);
        if (o.phone) p.set('sample_phone', o.phone);
        if (o.ticket) p.set('sample_ticket', o.ticket);
        if (o.order) p.set('sample_order', o.order);
        if (o.season) p.set('sample_season', o.season);
        if (o.tagline) p.set('sample_tagline', o.tagline);
        if (o.artists) p.set('sample_artists', o.artists);
        if (!isSample()) p.set('sample_lines', '1');
        return p.toString();
    }

    // The event's stored header lines (season / tagline / artists), or empty strings.
    function storedLines() {
        const hl = (!isSample() && S.data && S.data.header_lines) || {};
        const out = {};
        LINE_KEYS.forEach((k) => { out[k] = typeof hl[k] === 'string' ? hl[k] : ''; });
        return out;
    }

    // The Ticket-info fields at rest: no samples typed, the header lines as the event has them stored.
    function resetInfo() {
        S.info = {};
        const lines = storedLines();
        LINE_KEYS.forEach((k) => { if (lines[k]) S.info[k] = lines[k]; });
    }

    function linesChanged() {
        const lines = storedLines();
        return LINE_KEYS.some((k) => ((S.info || {})[k] || '') !== lines[k]);
    }

    async function previewHtml() {
        const info = infoQuery();
        const extra = info ? '&' + info : '';
        if (isSample()) {
            return apiHtml(side() + '/ticket-studio/sample-preview?class=' + encodeURIComponent(S.cls) + '&' + draftQuery(S.draft, S.cls) + extra);
        }
        // In preview mode the SAVED design shows; while editing, the unsaved draft does.
        const q = S.editing ? '&' + draftQuery(S.draft, S.cls) : '';
        return apiHtml(base() + '/preview?class=' + encodeURIComponent(S.cls) + q + extra);
    }

    // The preview page carries the full-page background as an embedded image (the page drawing's
    // background layer). Read it back so the current-background thumbnail can show a stored background,
    // which has no public URL of its own.
    function extractBgThumb(html) {
        if (!html) return null;
        const m = html.match(/<image data-part="background"[^>]*\shref="(data:image\/[a-z]+;base64,[A-Za-z0-9+\/=]+)"/);
        return m ? m[1] : null;
    }

    async function loadPreview() {
        const seq = ++S.seq;
        const r = await previewHtml();
        if (seq !== S.seq) return; // a newer preview is on its way
        const box = $('previewBox');
        if (!box) return;
        box.textContent = '';
        if (!r.ok) {
            if (r.status === 0) S.netFail = true;
            if (r.status === 401) signedOut('Your sign-in expired. Please sign in again.');
            else box.appendChild(el('p', 'muted', 'The preview could not be loaded.'));
            return;
        }
        const wrap = el('div', 'stage-scroll');
        wrap.appendChild(frame(r.html, S.draft.page_size || 'A4', true));
        box.appendChild(wrap);
        setText('stageTitle', S.cls + ' ticket — ' + (S.editing ? 'editing (not saved yet)' : 'preview'));
        S.bgThumb = extractBgThumb(r.html);
        renderBackground();
    }

    function schedulePreview() {
        clearTimeout(S.timer);
        S.timer = setTimeout(loadPreview, 250);
    }

    async function openModal(print) {
        const r = await previewHtml();
        if (!r.ok) { banner('Could not load the page.', 'warn'); return; }
        const size = S.draft.page_size || 'A4';
        setText('printTitle', (print ? 'Print preview — ' : 'Full-page preview — ') + (PAGE_NAMES[size] || size));
        setHidden('printNowBtn', !print);
        const box = $('printBox');
        if (!box) return;
        box.textContent = '';
        box.appendChild(frame(r.html, size));
        S.printHtml = r.html;
        setHidden('printModal', false);
    }

    // 05 · Print preview: the whole page at the chosen paper size, then the browser's print.
    function printPreview() {
        return openModal(true);
    }

    function printNow() {
        const w = window.open('', '_blank');
        if (!w) { banner('Allow pop-ups to print.', 'warn'); return; }
        w.document.write(S.printHtml || ''); w.document.close(); w.focus(); w.print();
    }

    // ------------------------------------------------------------------ segmented controls (demo style)

    function syncSeg(id, attr, val) {
        document.querySelectorAll('#' + id + ' [' + attr + ']').forEach((b) => {
            b.setAttribute('aria-pressed', b.getAttribute(attr) === val ? 'true' : 'false');
        });
    }

    function segWire(id, attr, fn) {
        const seg = $(id);
        if (!seg) return;
        seg.addEventListener('click', (e) => {
            const btn = e.target.closest('[' + attr + ']'); if (!btn) return;
            seg.querySelectorAll('[' + attr + ']').forEach((b) => { b.setAttribute('aria-pressed', b === btn ? 'true' : 'false'); });
            fn(btn.getAttribute(attr));
        });
    }

    // ------------------------------------------------------------------ panel rendering

    function render() {
        renderClasses();
        renderThemes();
        renderCustomList();
        renderBackground();
        renderHeaderUpload();
        renderArtwork();
        renderDisplay();
        renderTerms();
        renderInfo();
        renderSaved();
        const cur = $('currentTheme');
        if (cur) {
            cur.textContent = '';
            if (isSample()) {
                cur.textContent = 'Sample Fest is a practice ticket: try any design here — nothing is stored. Pick one of your events to save a design.';
            } else {
                const d = S.data;
                cur.textContent = 'Event: ' + ((d.event && d.event.title) || '') + ' · event theme ' + (d.theme ? d.theme.name : '—') + (d.explicit ? '' : ' (default)');
            }
        }
        setText('saveDesignBtn', isSample() || AREA === 'organizer' ? 'Done — back to the preview' : 'Save template for this category');
        setText('saveDesignBottom', isSample() || AREA === 'organizer' ? 'Done — back to the preview' : 'Save template for this category');
        setText('saveHint', isSample()
            ? 'Sample Fest designs are not stored. This closes the panel and shows the design on the sample ticket.'
            : (AREA === 'organizer'
                ? 'Preview only — saving is done by the Tickabo team. Nothing you change here is saved; the sample ticket shows what you tried.'
                : 'Saves this design for ' + S.cls + ' and returns to the preview. Tickets sold from now on use it; tickets already sold keep the design they were sold with.'));
    }

    function classNames() {
        if (isSample()) return ['General', 'VIP', 'VVIP', 'Premium', 'Early Bird'];
        const names = (S.data.classes && S.data.classes.length) ? S.data.classes.slice() : ['General'];
        if (!names.includes(S.cls)) names.push(S.cls);
        return names;
    }

    function renderClasses() {
        const names = classNames();
        const designs = isSample() ? {} : (S.data.class_designs || {});
        const backgrounds = isSample() ? [] : (S.data.class_backgrounds || []);
        [$('saveClass'), $('topClass')].forEach((sel) => {
            if (!sel) return;
            sel.textContent = '';
            names.forEach((name) => {
                const o = document.createElement('option');
                o.value = name;
                const marks = [];
                if (designs[name]) marks.push('own design');
                if (backgrounds.includes(name)) marks.push('own background');
                o.textContent = name + (marks.length ? ' (' + marks.join(', ') + ')' : '');
                sel.appendChild(o);
            });
            sel.value = S.cls;
        });
        const list = $('classList');
        if (!list) return;
        list.textContent = '';
        names.forEach((name) => {
            const e = designs[name];
            list.appendChild(el('li', null, name + ': ' + (e ? 'own design (' + e.theme + ')' : 'uses the event design')));
        });
    }

    // 02 · Theme: the five built-in themes as pill buttons (demo style), with the live ticket preview
    // showing each theme — the picker needs no thumbnails of its own.
    function themeDot(t) {
        const dot = el('span', 'dot');
        dot.style.background = t.primary && t.accent ? 'linear-gradient(135deg,' + t.primary + ',' + t.accent + ')' : (t.primary || '#7c3aed');
        return dot;
    }

    function renderThemes() {
        const box = $('themeBtns');
        if (!box) return;
        box.textContent = '';
        const themes = (S.data && S.data.themes) || (S.catalogue || []);
        themes.forEach((t) => {
            const btn = el('button', 'theme-btn');
            btn.type = 'button';
            btn.setAttribute('data-theme', t.key);
            btn.setAttribute('aria-pressed', S.draft.theme === t.key ? 'true' : 'false');
            btn.appendChild(themeDot(t));
            btn.appendChild(el('span', null, t.name));
            btn.addEventListener('click', () => {
                CUSTOM_FIELDS.forEach(([k]) => { delete S.draft[k]; });
                delete S.draft.layout;
                S.draft.theme = t.key;
                renderThemes();
                renderCustomList();
                renderHeaderUpload();
                schedulePreview();
            });
            box.appendChild(btn);
        });
    }

    // Custom themes: the ones saved on this event (per category or event-wide) plus the ones applied in
    // this session. Clicking one loads its colours back into the builder and the draft.
    function customEntries() {
        const found = [];
        if (!isSample()) {
            Object.entries(S.data.class_designs || {}).forEach(([cls, e]) => { if (e.theme === 'custom') found.push(Object.assign({ label: 'Saved for ' + cls }, e)); });
            if (S.data.theme && S.data.theme.key === 'custom') found.push({ label: 'Event theme', primary: S.data.theme.primary, accent: S.data.theme.accent, layout: S.data.theme.layout, border: S.data.theme.border, grid_bg: S.data.theme.grid_bg, terms_bg: S.data.theme.terms_bg, pill_bg: S.data.theme.pill_bg, page_bg: S.data.theme.page_bg, wash_ink: S.data.theme.wash_ink, head_bg: S.data.theme.head_bg, card_ink: S.data.theme.card_ink, terms_ink: S.data.theme.terms_ink, accent2: S.data.theme.accent2 || S.data.theme.strip_to });
        }
        S.customs.forEach((c) => found.push(c));
        return found;
    }

    function renderCustomList() {
        const box = $('customThemes');
        if (!box) return;
        const found = customEntries();
        box.textContent = '';
        const ce = $('customEmpty');
        if (ce) ce.style.display = found.length ? 'none' : '';
        found.forEach((c) => {
            const btn = el('button', 'theme-btn');
            btn.type = 'button';
            btn.setAttribute('data-theme', 'custom:' + (c.id || c.label || c.name || ''));
            btn.setAttribute('aria-pressed', S.draft.theme === 'custom' && S.draft.primary === c.primary ? 'true' : 'false');
            if (c.primary) btn.appendChild(themeDot(c));
            btn.appendChild(el('span', null, c.name || c.label || 'Custom theme'));
            btn.addEventListener('click', () => { loadCustom(c); applyCustom(); });
            box.appendChild(btn);
        });
    }

    function loadCustom(c) {
        CUSTOM_FIELDS.forEach(([k, id]) => { const n = $(id); if (n && c[k]) n.value = c[k].toLowerCase(); });
        if (c.layout) setVal('customLayout', c.layout);
        if (c.name) setVal('customName', c.name);
    }

    function customFromForm() {
        const nameEl = $('customName');
        const layoutEl = $('customLayout');
        const c = { name: ((nameEl ? nameEl.value : '') || 'My Theme').trim() || 'My Theme', layout: layoutEl ? layoutEl.value : 'stub' };
        CUSTOM_FIELDS.forEach(([k, id]) => { const n = $(id); c[k] = n ? n.value.toUpperCase() : ''; });
        return c;
    }

    // Typing in the builder previews the colours live (demo behaviour); Apply keeps the theme in the
    // list under its name. The text colours the demo's builder shows (main text, info-box text, terms
    // text) are real fields now — the server uses each only when it passes 4.5:1 on its box, else the
    // readable colour for that box.
    function liveCustom() {
        const c = customFromForm();
        S.draft.theme = 'custom';
        Object.assign(S.draft, c);
        setText('ctState', 'Previewing — press Apply to keep this as a theme.');
        renderThemes();
        renderCustomList();
        schedulePreview();
    }

    function applyCustom() {
        const c = customFromForm();
        S.draft.theme = 'custom';
        Object.assign(S.draft, c);
        const existing = S.customs.find((x) => x.name === c.name);
        if (existing) { Object.assign(existing, c); }
        else { S.customSeq++; S.customs.push(Object.assign({ id: 'c' + S.customSeq }, c)); }
        renderThemes();
        renderCustomList();
        setText('ctState', '\u201C' + c.name + '\u201D theme added to the list — saving this category keeps these colours.');
        schedulePreview();
    }

    // 01 · Background. Presets + upload are Admin + Moderator only (the organizer API has no background
    // route at all); on Sample Fest anyone can TRY a preset because nothing is stored. An upload on
    // Sample Fest cannot be previewed (the server preview only takes preset keys), so it asks for a real
    // event instead. The stored background has no public URL (private disk), so the current-background
    // thumbnail is read back from the preview HTML (loadPreview extracts it into S.bgThumb).
    function backgroundPresets() {
        return (S.data && S.data.background_presets) || S.backgroundPresets || [];
    }

    function presetLabel(key) {
        if (!key) return 'White';
        const p = backgroundPresets().find((x) => x.key === key);
        return p ? p.name : key;
    }

    function renderBackground() {
        const d = S.data || {};
        const presets = backgroundPresets();
        // Brief G item 3: the organizer tries background presets on the sample preview only
        // (pickBackground keeps them in the draft, never calls the admin-only background API).
        const previewBg = isSample() || AREA === 'organizer';
        const canPick = previewBg || d.can_upload_background;
        const current = previewBg ? (S.draft.background_preset || null) : (d.has_background ? 'set' : null);
        // No pick yet: Sample Fest shows its White default; an organizer sees the stored
        // background (or none) until they try a preset on the preview.
        const bgLabelText = S.draft.background_preset ? presetLabel(S.draft.background_preset)
            : (AREA === 'organizer' && !isSample() ? (d.has_background ? 'set for this event' : 'none') : presetLabel(null));
        S.bgLabel = previewBg ? bgLabelText : (d.has_background ? 'set for this event' : 'none');

        const img = $('orgPreview');
        const empty = $('orgPreviewEmpty');
        if (img && empty) {
            if (previewBg && S.draft.background_preset) {
                const p = presets.find((x) => x.key === S.draft.background_preset);
                if (p && p.url) { img.src = p.url; img.hidden = false; empty.hidden = true; }
                else { img.hidden = true; empty.hidden = false; empty.textContent = 'No background image yet'; }
            } else if (d.has_background && S.bgThumb) {
                // Stored background, read back from the preview HTML (no public URL exists for it).
                img.src = S.bgThumb; img.hidden = false; empty.hidden = true;
            } else {
                img.hidden = true; empty.hidden = false;
                empty.textContent = previewBg ? 'No background image yet' : (d.has_background ? 'A background is set for this event — see it on the ticket preview.' : 'No background image yet');
            }
        }
        setText('orgBadge', 'Current background: ' + bgLabelText);
        setText('bgState', previewBg
            ? (S.draft.background_preset ? 'Now the ' + presetLabel(S.draft.background_preset) + ' image is the page background — not inside the ticket.' : (AREA === 'organizer' && !isSample() && d.has_background ? 'A background is set for this event — the ticket preview shows it.' : 'No page background — only the ticket\u2019s own design is shown.'))
            : (d.has_background ? 'A background is set for this event — the ticket preview shows it.' : 'No page background — only the ticket\u2019s own design is shown.'));

        const grid = $('bgPresets');
        if (!grid) return;
        grid.textContent = '';
        if (canPick) {
            presets.concat([{ key: '', name: 'White', url: null }]).forEach((p) => {
                const card = el('button', 'preset-thumb');
                card.type = 'button';
                card.setAttribute('data-bg', p.key);
                card.setAttribute('data-label', p.name);
                if (previewBg) card.setAttribute('aria-pressed', (S.draft.background_preset || '') === p.key ? 'true' : 'false');
                if (p.url) {
                    const im = document.createElement('img');
                    im.src = p.url; im.alt = '';
                    card.appendChild(im);
                } else {
                    card.appendChild(el('span', 'preset-white'));
                }
                card.appendChild(el('span', null, p.name));
                card.addEventListener('click', () => pickBackground(p.key));
                grid.appendChild(card);
            });
        }
        let scope = $('backgroundScope');
        if (!isSample() && d.can_upload_background && !scope) {
            scope = document.createElement('select');
            scope.id = 'backgroundScope'; scope.className = 'input';
            scope.setAttribute('aria-label', 'Which tickets this background is for');
            [['class', 'Only the category being edited'], ['event', 'All categories of this event']].forEach(([v, t]) => {
                const o = document.createElement('option'); o.value = v; o.textContent = t; scope.appendChild(o);
            });
            grid.after(scope);
        }
        if (scope) scope.hidden = previewBg || !d.can_upload_background;
        if (!previewBg && !d.can_upload_background) {
            grid.appendChild(el('p', 'muted small', 'The full-page background is set by an admin or moderator.'));
        }
    }

    function backgroundClass() {
        return $('backgroundScope') && $('backgroundScope').value === 'class' ? S.cls : null;
    }

    async function pickBackground(key) {
        // Brief G item 3: an organizer tries a preset on the sample preview only — no API call,
        // nothing stored (the organizer API has no background route at all).
        if (isSample() || AREA === 'organizer') { S.draft.background_preset = key || null; renderBackground(); schedulePreview(); return; }
        banner('Applying the background\u2026', 'ok');
        const cls = backgroundClass();
        const r = key
            ? await api(base() + '/background/preset', { method: 'POST', body: Object.assign({ preset: key }, cls ? { class: cls } : {}) })
            : await api(base() + '/background', { method: 'DELETE', body: cls ? { class: cls } : undefined });
        if (handleError(r)) return;
        S.data = r.data.data || {};
        render();
        await loadPreview();
        banner(key ? 'Background set' + (cls ? ' for ' + cls : '') + '.' : 'Background removed' + (cls ? ' for ' + cls : '') + '.', 'ok');
    }

    async function uploadBackground(file) {
        if (isSample()) { banner('Uploads apply to a real event — pick one of your events to upload a background. On Sample Fest, try the presets.', 'warn'); return; }
        // Brief G item 3 (DECISION-5): the full-page background is set by the Tickabo team — an
        // organizer cannot upload one from the Studio; presets above preview it instead.
        if (AREA === 'organizer') { banner('The full-page background is set by the Tickabo team. Try a preset above to preview one.', 'warn'); return; }
        const problem = await checkImageFile(file, S.backgroundRules);
        if (problem) { banner(problem, 'warn'); return; }
        banner('Uploading the background\u2026', 'ok');
        const cls = backgroundClass();
        const r = await apiFile(base() + '/background', 'background', file, cls ? { class: cls } : {});
        if (handleError(r)) return;
        S.data = r.data.data || {};
        render();
        await loadPreview();
        banner(cls ? 'Background uploaded for ' + cls + '.' : 'Background uploaded.', 'ok');
    }

    // 03 · Header image: presets + upload (organizer, moderator and admin). The header-text tone
    // (demo: Text tone Auto / light / dark) is its own control in the panel below — Auto measures the
    // artwork and picks the readable header text, guarded against white-on-white.
    function renderHeaderUpload() {
        const box = $('headerPresets');
        if (!box) return;
        box.textContent = '';
        const d = S.data || {};
        const presets = ((S.data && S.data.header_background_presets) || S.headerPresets || []);
        presets.forEach((p) => {
            const card = el('button', 'preset-thumb');
            card.type = 'button';
            // Brief G item 3: the organizer tries header presets on the sample preview only.
            if (isSample() || AREA === 'organizer') card.setAttribute('aria-pressed', S.draft.header_preset === p.key ? 'true' : 'false');
            const img = document.createElement('img');
            img.src = p.url; img.alt = p.name;
            card.appendChild(img);
            card.appendChild(el('span', null, p.name));
            card.addEventListener('click', () => saveBannerPreset(p.key));
            box.appendChild(card);
        });
        if (isSample() || AREA === 'organizer') {
            setText('headState', S.draft.header_preset
                ? 'The header slot now shows the ' + ((presets.find((p) => p.key === S.draft.header_preset) || {}).name || 'preset') + ' artwork.'
                : 'The ticket\u2019s own built-in art is in the header — no header image is set.');
        } else {
            setText('headState', d.has_banner
                ? 'A header image is set for this event.'
                : 'The ticket\u2019s own built-in art is in the header — no header image is set.');
        }
    }

    async function saveBannerPreset(key) {
        // Brief G item 3: an organizer tries a header preset on the sample preview only — no API
        // call, nothing stored (DECISION-5: theme changes are admin-only).
        if (isSample() || AREA === 'organizer') { S.draft.header_preset = key; renderHeaderUpload(); schedulePreview(); return; }
        banner('');
        const r = await api(base() + '/banner/preset', { method: 'POST', body: { preset: key } });
        if (handleError(r)) return;
        S.data = r.data.data || {};
        render();
        await loadPreview();
        banner('Header image saved.', 'ok');
    }

    async function uploadBanner(file) {
        if (isSample()) { banner('Uploads apply to a real event — pick one of your events to upload a header image. On Sample Fest, try the presets.', 'warn'); return; }
        // G10 (OD-042): header uploads are allowed for the organizer as well as admin — the
        // organizer banner route exists server-side (POST /organizer/events/{event}/ticket-theme/banner).
        const problem = await checkImageFile(file, S.bannerRules);
        if (problem) { banner(problem, 'warn'); return; }
        banner('');
        const r = await apiFile(base() + '/banner', 'banner', file);
        if (handleError(r)) return;
        S.data = r.data.data || {};
        render();
        await loadPreview();
        banner('Header image uploaded.', 'ok');
    }

    async function removeBanner() {
        // Brief G item 3: an organizer clears a tried preset from the sample preview only.
        if (isSample() || AREA === 'organizer') { S.draft.header_preset = null; renderHeaderUpload(); schedulePreview(); return; }
        banner('');
        const r = await api(base() + '/banner', { method: 'DELETE' });
        if (handleError(r)) return;
        S.data = r.data.data || {};
        render();
        await loadPreview();
        banner('Header image removed.', 'ok');
    }

    // The event's other artwork slots (OD-046 artwork API): footer strip 1400x100 and promo poster 1600x1000.
    function renderArtwork() {
        const box = $('artworkSlots');
        if (!box) return;
        box.textContent = '';
        if (isSample()) return;
        // Brief G item 3 (DECISION-5): footer & promo artwork is set by the Tickabo team — the
        // organizer Studio shows no upload controls for it.
        if (AREA === 'organizer') { box.appendChild(el('p', 'muted small', 'Footer & promo artwork is set by the Tickabo team.')); return; }
        const slots = (S.artwork && S.artwork.slots) || {};
        [['footer', 'Footer strip'], ['promo', 'Promo poster (marketplace card)']].forEach(([slot, label]) => {
            const s = el('div', 'slot');
            s.appendChild(el('b', 'small', label));
            if (slots[slot] && slots[slot].has_upload) s.appendChild(el('span', 'muted small', 'Uploaded.'));
            const input = document.createElement('input');
            input.type = 'file'; input.accept = 'image/png,image/jpeg,image/webp'; input.className = 'input';
            input.setAttribute('aria-label', 'Upload ' + slot + ' artwork');
            const up = el('button', 'btn', 'Upload');
            up.type = 'button';
            up.addEventListener('click', async () => {
                if (!(input.files && input.files[0])) { banner('Choose an image first.', 'warn'); return; }
                const problem = await checkImageFile(input.files[0], (S.artwork && S.artwork.limits) || null);
                if (problem) { banner(problem, 'warn'); return; }
                const r = await apiFile(artworkBase() + slot, 'image', input.files[0]);
                if (handleError(r)) return;
                S.artwork = r.data.data || S.artwork;
                renderArtwork();
                banner(slot === 'footer' ? 'Footer strip uploaded.' : 'Promo poster uploaded.', 'ok');
            });
            s.appendChild(input);
            s.appendChild(up);
            if (slots[slot] && slots[slot].has_upload) {
                const rm = el('button', 'btn', 'Remove');
                rm.type = 'button';
                rm.addEventListener('click', async () => {
                    const r = await api(artworkBase() + slot, { method: 'DELETE' });
                    if (handleError(r)) return;
                    S.artwork = r.data.data || S.artwork;
                    renderArtwork();
                });
                s.appendChild(rm);
            }
            box.appendChild(s);
        });
    }

    // 02 (continued) + 03 (fitting) + 04 (page size): the segmented controls and the glass slider.
    // The demo's single fit control drives the page background: Crop = cover, Fit = contain,
    // Stretch = fill the page exactly. The header fit the old panel offered wrote an option nothing
    // renders, so it is gone; the stored value still survives a save untouched.
    function renderDisplay() {
        const o = S.draft;
        syncSeg('textToneSeg', 'data-ttone', o.text_color || 'auto');
        syncSeg('headToneSeg', 'data-htone', o.header_text_tone || 'auto');
        syncSeg('fitSeg', 'data-fit', o.background_fit || 'cover');
        syncSeg('pageSeg', 'data-page', o.page_size || 'A4');
        const g = (o.glass_opacity === undefined || o.glass_opacity === null) ? GLASS_DEFAULT : o.glass_opacity;
        setVal('glassOpacity', Math.min(GLASS_MAX, g));
        setText('glassValue', String(g) + '%');
        S.glassTouched = false;
        setVal('backgroundPosition', o.background_position || 'center');
        setVal('headerPosition', o.header_position || 'center');
        setText('pageState', 'Page size: ' + (PAGE_LABELS[o.page_size || 'A4'] || o.page_size));
        const d = S.data || {};
        const word = (hex) => (hex === '#FFFFFF' ? 'white' : 'black');
        setText('resolvedText', (!isSample() && d.header_text_color) ? 'Saved design: text over the header image renders ' + word(d.header_text_color) + '.' : '');
        setText('guardState', (o.text_color === 'white' || o.text_color === 'black')
            ? 'Manual text colour is set — the contrast guard still flips it if it would vanish (white on white, black on black).'
            : '');
        setText('headToneState', (o.header_text_tone === 'light' || o.header_text_tone === 'dark')
            ? 'Header text is set to ' + o.header_text_tone + ' — the contrast guard still flips it if it would vanish on the header artwork.'
            : 'Auto reads the header artwork and picks the text that reads on it.');
    }

    // Ticket info (the demo's Ticket info panel). Name, phone, ticket ID and order ID are samples: they
    // change the preview only (an empty field keeps the sample default) — a real ticket takes them from
    // the buyer and the order. Season, tagline and artists are the event's header lines: filled from the
    // event, previewed as typed, saved with the design by the Tickabo team. The category, the date, the
    // venue, the price and the gate are the event's own and always show as they are. The event select
    // here is the same event list as the top bar.
    function renderInfo() {
        const sel = $('infoEventSelect');
        if (sel) sel.value = isSample() ? SAMPLE : S.event;
        INFO_FIELDS.forEach(([id, key]) => { const el = $(id); if (el) el.value = (S.info || {})[key] || ''; });
        const can = !isSample() && AREA === 'admin' && S.data && S.data.can_edit_header_lines;
        setText('linesHint', isSample()
            ? 'Sample Fest is practice only — nothing here is saved.'
            : (can
                ? 'Season, tagline and artists are printed on the ticket header. They are saved with the design; tickets already sold keep the lines they were sold with.'
                : 'Season, tagline and artists are set by the Tickabo team. Typing here only tries them on the preview.'));
    }

    // 05 · Saved designs: one row per category with its own saved design (demo's saved list).
    function renderSaved() {
        const box = $('savedList');
        if (!box) return;
        box.textContent = '';
        if (isSample()) {
            box.appendChild(el('p', 'hint', 'No designs saved yet — Sample Fest is not stored.'));
            return;
        }
        const designs = S.data.class_designs || {};
        const names = Object.keys(designs);
        const themes = (S.data.themes || []);
        const themeName = (key) => {
            if (key === 'custom') return 'Custom theme';
            const t = themes.find((x) => x.key === key);
            return t ? t.name : key;
        };
        if (!names.length) {
            box.appendChild(el('p', 'hint', 'No category has its own saved design yet — categories use the event design.'));
            return;
        }
        names.forEach((name) => {
            const d = designs[name];
            const item = el('div', 'saved-item');
            item.appendChild(el('b', null, name + ' — saved design'));
            item.appendChild(el('span', null, 'Theme: ' + themeName(d.theme) + ' · Glass: ' + (d.glass_opacity !== undefined && d.glass_opacity !== null ? d.glass_opacity : GLASS_DEFAULT) + '% · Page: ' + (d.page_size || 'A4') + ' · Header: ' + (S.data.has_banner ? 'uploaded image' : 'built-in art')));
            box.appendChild(item);
        });
    }

    // 05 · Copy template configuration (demo): the current design as JSON, for the category being edited.
    function currentDesignConfig() {
        const d = {
            event: isSample() ? 'Sample Fest' : ((S.data && S.data.event && S.data.event.title) || ''),
            category: S.cls,
            theme: S.draft.theme || 'purple-full',
            background: S.bgLabel,
            glass_opacity: S.draft.glass_opacity,
            text_color: S.draft.text_color,
            header_text_tone: S.draft.header_text_tone,
            background_fit: S.draft.background_fit,
            background_position: S.draft.background_position,
            header_position: S.draft.header_position,
            page_size: S.draft.page_size,
            page_size_label: PAGE_LABELS[S.draft.page_size || 'A4'],
        };
        if (S.draft.theme === 'custom') d.custom_theme = customFromForm();
        return d;
    }

    function copyConfig() {
        const text = JSON.stringify(currentDesignConfig(), null, 2);
        const done = () => { setText('copyState', 'Template configuration copied — for the ' + S.cls + ' category.'); };
        const fallbackCopy = () => {
            const ta = document.createElement('textarea');
            ta.value = text; ta.style.position = 'fixed'; ta.style.opacity = '0';
            document.body.appendChild(ta); ta.select();
            try { document.execCommand('copy'); } catch (e) { /* clipboard unavailable */ }
            document.body.removeChild(ta);
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(done, () => { fallbackCopy(); done(); });
        } else { fallbackCopy(); done(); }
    }

    // Terms & Conditions: admin only. The organizer page never shows the editor.
    function renderTerms() {
        const can = !isSample() && S.data && S.data.can_edit_terms;
        setHidden('termsBox', !can);
        setHidden('advTerms', !can);
        // Brief K: a re-render (category switch, preview reload) must not wipe terms the admin
        // has typed but not saved yet — only refill when the box still holds the stored text.
        const box = $('termsText');
        if (can && box && (box.dataset.stored === undefined || box.value === box.dataset.stored)) {
            box.value = S.data.terms || '';
        }
        if (box) box.dataset.stored = (S.data && S.data.terms) || '';
    }

    async function saveTerms() {
        const termsEl = $('termsText');
        if (!termsEl) return;
        banner('');
        const r = await api('/admin/events/' + S.event + '/ticket-terms', { method: 'PUT', body: { terms: termsEl.value } });
        if (handleError(r)) return;
        S.data = r.data.data || {};
        renderTerms();
        await loadPreview();
        banner('Terms saved.', 'ok');
    }

    // ------------------------------------------------------------------ flow

    function setEditing(on) {
        // Brief G item 3 (DECISION-5): the organizer edits the SAMPLE preview only — edit mode
        // opens the same panels + fixed preview as the admin side, but nothing is ever saved:
        // the save controls stay hidden + disabled in the blade and saveForCategory refuses.
        S.editing = on;
        // Brief I: outside edit mode the preview is the SAVED ticket, so header lines that were typed but
        // not saved go back to what the event has stored (the sample name / IDs stay as typed).
        if (!on) {
            const typed = S.info || {};
            resetInfo();
            ['name', 'phone', 'ticket', 'order'].forEach((k) => { if (typed[k]) S.info[k] = typed[k]; });
        }
        // Brief H-A1: leaving edit mode folds every Advanced folder away again, so the next
        // open starts with all of them hidden by default.
        if (!on) document.querySelectorAll('.adv-section').forEach((sec) => { sec.open = false; });
        document.body.classList.toggle('editing', on);
        setHidden('editPanel', !on);
        const eb = $('editBtn');
        if (eb) eb.hidden = on;
        setText('modeStatus', on
            ? (AREA === 'organizer'
                ? 'Edit mode — changes preview live on the sample ticket only; nothing here is saved.'
                : 'Edit mode — changes preview live; Save stores them for this category.')
            : (AREA === 'organizer'
                ? 'Preview only — press Edit design to try changes on the sample ticket. The Tickabo team sets the ticket designs; nothing you change here is saved.'
                : 'Preview mode — only the ticket is shown. Press Edit to change the design.'));
    }

    async function switchClass(name) {
        S.cls = name || 'General';
        resetInfo();
        // Brief H-A1 v2 (owner flow: category FIRST, then preset): switching the category loads
        // that category's own saved design — a preset picked for another category never carries over.
        if (!isSample()) S.draft = savedDesign(S.cls);
        render();
        await loadPreview();
    }

    // 05 · Save template: the design goes to the category being edited only; other categories keep theirs.
    async function saveForCategory() {
        if (S.saving) return; // Brief K: a double click must not save twice
        if (isSample()) { setEditing(false); await loadPreview(); banner('Sample Fest is not stored — pick one of your events to save a design.', 'ok'); return; }
        // Brief G item 3 (DECISION-5): an organizer never saves — the button is hidden + disabled
        // in the blade and the server PUT is 403 + audit; refuse here too so no call is even made.
        if (AREA === 'organizer') { setEditing(false); await loadPreview(); banner('Only the Tickabo team can save a ticket design. Your changes previewed here only.', 'ok'); return; }
        S.saving = true;
        banner('');
        // Brief I: the header lines typed in Ticket info are part of what the preview shows, so Save
        // stores them too (admin only; the same PUT the API has had since Brief H) — what was previewed
        // is what tickets sold from now on print.
        const lines = { season_line: S.info.season || '', tagline: S.info.tagline || '', artists_line: S.info.artists || '' };
        const saveLines = S.data && S.data.can_edit_header_lines && linesChanged();
        const r = await api(base(), { method: 'PUT', body: saveBody() });
        if (handleError(r)) { S.saving = false; return; }
        S.data = r.data.data || {};
        if (saveLines) {
            const h = await api('/admin/events/' + S.event + '/ticket-header-lines', { method: 'PUT', body: lines });
            if (handleError(h)) { S.saving = false; return; }
            S.data = h.data.data || S.data;
        }
        S.draft = savedDesign(S.cls);
        resetInfo();
        setEditing(false);
        render();
        await loadPreview();
        S.saving = false;
        banner('Saved for ' + S.cls + '. Tickets sold from now on use this design.', 'ok');
    }

    function renderEvents() {
        [$('eventSelect'), $('eventSelectEdit'), $('infoEventSelect')].forEach((sel) => {
            if (!sel) return;
            sel.textContent = '';
            const sample = document.createElement('option');
            sample.value = SAMPLE; sample.textContent = 'Sample Fest (practice)';
            sel.appendChild(sample);
            S.events.forEach((e) => {
                const o = document.createElement('option');
                o.value = e.id;
                o.textContent = e.title + (e.status === 'draft' ? ' (draft)' : '');
                sel.appendChild(o);
            });
            sel.value = isSample() ? SAMPLE : S.event;
        });
    }

    async function loadEvent(id) {
        S.event = id;
        S.cls = 'General';
        S.artwork = null;
        S.info = {};
        S.bgThumb = null;
        S.data = null;
        if (isSample()) {
            S.data = null;
            S.draft = sampleDesign();
        } else {
            const r = await api(base());
            if (handleError(r)) return;
            S.data = r.data.data || {};
            S.draft = savedDesign(S.cls);
            resetInfo();
            const a = await api(artworkBase().replace(/\/$/, ''));
            if (a.ok) S.artwork = a.data.data || null;
            // The Studio lives at /organizer/events/{id}/theme and /admin/events/{id}/theme; keep the
            // URL on the placement the page was opened from.
            const path = AREA === 'admin' ? '/admin/events/' + id + '/theme' : '/organizer/events/' + id + '/theme';
            try { history.replaceState(null, '', path); } catch (e) { /* keep the URL */ }
        }
        renderEvents();
        render();
        await loadPreview();
    }

    // The boot: the events list and the catalogue are independent, so they load together instead of
    // one after the other. Returns false when a network failure stopped the boot (S.netFail), so the
    // caller can retry once; any other handled error also returns false, without a retry.
    async function start() {
        S.netFail = false;
        const [list, cat] = await Promise.all([api(side() + '/ticket-studio/events'), api('/organizer/ticket-themes')]);
        if (handleError(list)) return false;
        S.events = list.data.data || [];
        // The catalogue + presets for Sample Fest (an event response carries them too).
        if (cat.ok) {
            S.catalogue = (cat.data.data || {}).themes || [];
            S.headerPresets = (cat.data.data || {}).header_background_presets || [];
            S.backgroundPresets = (cat.data.data || {}).background_presets || [];
            // H-I1: the upload limits, so a file is checked in the browser before it is sent.
            const custom = (cat.data.data || {}).custom || {};
            S.bannerRules = custom.banner || null;
            S.backgroundRules = custom.background || null;
        }
        // The event in the URL if it is one of the caller's events, else the first event, else Sample Fest.
        const wanted = S.event && S.events.some((e) => e.id === S.event) ? S.event : (S.events[0] ? S.events[0].id : SAMPLE);
        setEditing(false);
        await loadEvent(wanted);
        return !S.netFail;
    }

    async function login(ev) {
        ev.preventDefault();
        const email = $('loginEmail').value.trim();
        const password = $('loginPassword').value;
        $('loginPassword').value = '';
        try {
            S.token = null;
            const r = await api('/auth/login', { method: 'POST', body: { email, password, portal: (window.TickaboSession && TickaboSession.portal ? TickaboSession.portal() : 'customer'), token_name: 'event-theme' } });
            if (r.status !== 200 || !r.data.token) return banner(r.status === 429 ? 'Too many attempts. Wait a minute.' : (r.status === 403 && r.data && r.data.message ? r.data.message : 'Sign-in failed.'), 'bad');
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
            setText('who', profile.name || '');
            // Console shell (Brief E): the sidebar / top bar carry the same identity as the dashboards.
            const initials = (profile.name || '').split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0].toUpperCase()).join('') || 'O';
            setText('topName', profile.name || '');
            setText('sideName', profile.name || '');
            setText('topAvatar', initials);
            setText('sideAvatar', initials);
            document.body.classList.add('console-on');
            // Brief G item 3 (DECISION-5): the organizer placement is an editor for the SAMPLE
            // preview only — the Edit button stays visible and enabled; only the save controls
            // stay hidden + disabled (blade) and the server PUT stays 403 + audit.
            if (AREA === 'organizer') {
                const eb = $('editBtn');
                if (eb) { eb.hidden = false; eb.disabled = false; }
            }
            const bl = $('backLink');
            if (bl) {
                bl.href = S.isAdmin ? '/admin#studio' : '/organizer#studio';
                bl.textContent = S.isAdmin ? '\u2190 Back to the admin dashboard' : '\u2190 Back to the organizer dashboard';
            }
            banner('');
            show('view-picker');
            // A network failure mid-boot retries once (read-only GETs only); anything else stops here.
            let ok = await start();
            if (!ok && S.netFail) {
                banner('');
                S.netFail = false;
                await new Promise((res) => setTimeout(res, 1500));
                ok = await start();
            }
            if (!ok && S.netFail) banner('No connection. Check the network and try again.', 'warn');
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
    // Every line goes through on(): one missing element must not stop the rest of the wiring — the
    // 2026-12-09 live check's stale script died on a missing id mid-wiring and silently lost every
    // listener after it, including the Back-to-preview button.
    TickaboSession.onMount(() => {
        on('eventSelect', 'change', () => { const n = $('eventSelect'); if (n) { setEditing(false); loadEvent(n.value); } });
        on('eventSelectEdit', 'change', () => { const n = $('eventSelectEdit'); if (n) { setEditing(false); loadEvent(n.value); } });
        on('infoEventSelect', 'change', () => { const n = $('infoEventSelect'); if (n) { setEditing(false); loadEvent(n.value); } });
        // Ticket info: typing changes the preview. The sample fields never reach a real ticket; the header
        // lines are saved with the design (saveForCategory).
        INFO_FIELDS.forEach(([id, key]) => {
            on(id, 'input', () => {
                const n = $(id);
                if (!n) return;
                const v = n.value.trim();
                const max = key === 'name' || key === 'tagline' || key === 'artists' ? 120 : key === 'season' ? 60 : 30;
                if (v) S.info[key] = v.slice(0, max); else delete S.info[key];
                schedulePreview();
            });
        });
        on('topClass', 'change', () => { const n = $('topClass'); if (n) switchClass(n.value); });
        on('saveClass', 'change', () => { const n = $('saveClass'); if (n) switchClass(n.value); });
        on('editBtn', 'click', async () => { setEditing(true); render(); await loadPreview(); });
        on('exitEditBtn', 'click', async () => { setEditing(false); render(); await loadPreview(); window.scrollTo(0, 0); });
        on('customForm', 'submit', (ev) => { ev.preventDefault(); applyCustom(); });
        CUSTOM_FIELDS.forEach(([, id]) => { on(id, 'input', liveCustom); });
        on('customLayout', 'change', liveCustom);
        on('glassOpacity', 'input', () => {
            const g = $('glassOpacity');
            if (!g) return;
            S.glassTouched = true;
            S.draft.glass_opacity = parseInt(g.value, 10) || 0;
            setText('glassValue', String(S.draft.glass_opacity) + '%');
            schedulePreview();
        });
        segWire('textToneSeg', 'data-ttone', (v) => { S.draft.text_color = v; renderDisplay(); schedulePreview(); });
        segWire('headToneSeg', 'data-htone', (v) => { S.draft.header_text_tone = v; renderDisplay(); schedulePreview(); });
        segWire('fitSeg', 'data-fit', (v) => { S.draft.background_fit = v; schedulePreview(); });
        segWire('pageSeg', 'data-page', (v) => { S.draft.page_size = v; renderDisplay(); schedulePreview(); });
        on('backgroundPosition', 'change', () => { const n = $('backgroundPosition'); if (n) { S.draft.background_position = n.value; schedulePreview(); } });
        on('headerPosition', 'change', () => { const n = $('headerPosition'); if (n) { S.draft.header_position = n.value; schedulePreview(); } });
        on('bgFile', 'change', function () { const f = this.files && this.files[0]; this.value = ''; if (f) uploadBackground(f); });
        on('bgReset', 'click', () => pickBackground('purple-night'));
        on('bgClear', 'click', () => pickBackground(''));
        const dz = $('bgDropZone');
        if (dz) {
            ['dragenter', 'dragover'].forEach((evName) => dz.addEventListener(evName, (e) => { e.preventDefault(); dz.classList.add('drag'); }));
            ['dragleave', 'drop'].forEach((evName) => dz.addEventListener(evName, (e) => { e.preventDefault(); dz.classList.remove('drag'); }));
            dz.addEventListener('drop', (e) => {
                const f = e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0];
                if (f && f.type && f.type.indexOf('image/') === 0) uploadBackground(f);
            });
        }
        on('headFile', 'change', function () { const f = this.files && this.files[0]; this.value = ''; if (f) uploadBanner(f); });
        on('headReset', 'click', removeBanner);
        on('addClassBtn', 'click', () => {
            const n = $('saveClassCustom');
            if (!n) return;
            const name = n.value.trim().replace(/\s+/g, ' ');
            if (!name) { banner('Type a category name first.', 'warn'); return; }
            n.value = '';
            switchClass(name.slice(0, 100));
        });
        on('fullPreviewBtn', 'click', () => openModal(false));
        on('printBtn', 'click', printPreview);
        const printNowBtn = $('printNowBtn');
        if (printNowBtn && !printNowBtn.dataset.wired) { printNowBtn.dataset.wired = '1'; printNowBtn.addEventListener('click', printNow); }
        const printCloseBtn = $('printCloseBtn');
        if (printCloseBtn && !printCloseBtn.dataset.wired) { printCloseBtn.dataset.wired = '1'; printCloseBtn.addEventListener('click', () => { setHidden('printModal', true); }); }
        on('saveDesignBtn', 'click', saveForCategory);
        on('saveDesignBottom', 'click', saveForCategory); // Brief H-A1: the bottom Save does the same save as §05.
        on('copyCfgBtn', 'click', copyConfig);
        on('termsStandardBtn', 'click', () => { setVal('termsText', STANDARD_TERMS.join('\n')); });
        on('termsSaveBtn', 'click', saveTerms);
        on('consoleSignOut', 'click', logout);
        // Brief H-A1: Advanced folders unfold ONE at a time — opening one closes the others.
        document.querySelectorAll('.adv-section').forEach((sec) => {
            sec.addEventListener('toggle', () => {
                if (!sec.open) return;
                document.querySelectorAll('.adv-section').forEach((other) => { if (other !== sec) other.open = false; });
            });
        });
        // Brief H-A1 v2 (A1-3): the preview column can change width (window resize, sidebar
        // collapse) — re-fit the preview frame so the scale always matches the column.
        window.addEventListener('resize', () => { const fr = document.querySelector('#previewBox .page-frame'); if (fr) fitFrame(fr); });
    });

    document.addEventListener('DOMContentLoaded', () => {
        on('loginForm', 'submit', login);
        on('logoutBtn', 'click', logout);
        TickaboSession.start(enter, signedOut);
    });
})();
