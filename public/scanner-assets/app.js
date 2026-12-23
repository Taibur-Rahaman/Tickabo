/* Tickabo gate scanner PWA (Task 6; setup guide, connect requests and Bangla wording: OD-047). Vanilla JS, no build step.
 * Storage: IndexedDB only (Web Storage is never used). Nothing sensitive in URLs or the console.
 *  - device Ed25519 keypair (private key non-extractable)
 *  - staff bearer token + device token, AES-GCM encrypted with a non-extractable key (needed to sync later)
 *  - verified snapshots, locally-used hashes, the signed offline event queue, sync batches, recent-scan history
 *    (history holds ticket code/type/verdict/time only: never a credential or hash)
 *  - the person's own connect request as the server last reported it (id, reference code, status: nothing secret)
 *  - the app shell HTML itself (OD-050: the signed-in shell from GET /scanner/app, no secrets, no data), so a
 *    signed-in staff member can still open the app offline; signing out deletes it
 * Everything a gate worker reads is in Bangla. Codes and ids stay as they are printed.
 * OD-050: GET /scanner is a sign-in-only shell. The app shell loads only after sign-in (or from the cached
 * copy when a stored token exists), and signing out reloads the sign-in-only shell.
 */
(function () {
    'use strict';
    const C = window.TickaboCore;
    const $ = (id) => document.getElementById(id);
    const meta = (n) => (document.querySelector('meta[name="' + n + '"]') || {}).content || '';
    const CFG = {
        version: meta('tickabo-version'),
        api: meta('tickabo-api'),
        snapshotKey: meta('tickabo-snapshot-key') || null,
        maxHours: Math.min(24, parseInt(meta('tickabo-snapshot-max-hours'), 10) || 24),
    };
    const BATCH_MAX = 500;
    const ATTENTION = ['conflict', 'rejected', 'quarantined'];
    const SPLASH_MS = 350;                // Brief K: the opening card is a flash, never a wait (was a full second)
    const POLL_MS = 5000;                 // how often a waiting phone asks whether its connect request was answered
    const HINT_TTL_MS = 24 * 3600 * 1000; // an organizer's staff link is remembered for a day
    const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
    const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
    /** 0-9 as Bangla digits, for anything a person reads (never for codes or ids). */
    const bn = (v) => String(v).replace(/\d/g, (d) => '০১২৩৪৫৬৭৮৯'[d]);
    // Brief K: the sign-in shell follows the site language (EN default, বাংলা toggle on the shell);
    // the signed-in gate screens stay Bangla for gate staff. tr(en, bn) picks for the shell/status words.
    const EN = (document.documentElement.lang || 'en').toLowerCase().startsWith('en');
    const tr = (en, bnText) => (EN ? en : bnText);

    // ------------------------------------------------------------------ words
    const STEP = { 1: 'সাইন ইন', 2: 'কানেক্ট রিকোয়েস্ট পাঠানো', 3: 'আয়োজকের অনুমোদন', 4: 'ডিভাইস সেটআপ', 5: 'স্ক্যান শুরু' };
    const WORD = {
        ready: 'প্রস্তুত', admit: 'ঢুকতে দিন', used: 'আগেই ব্যবহৃত', invalid: 'অবৈধ টিকিট', ended: 'ইভেন্ট শেষ',
        notAllowed: 'অনুমতি নেই', error: 'সমস্যা হয়েছে', slow: 'একটু ধীরে', stopped: 'স্ক্যান বন্ধ', setup: 'সেটআপ বাকি',
        noOffline: 'অফলাইনে যাচাই হচ্ছে না', signIn: 'সাইন ইন করুন', notFound: 'পাওয়া যায়নি', revoked: 'ডিভাইস বাতিল',
    };
    const MODE = { online: 'অনলাইন', offline: 'অফলাইন', queued: 'অফলাইন · পরে সিঙ্ক হবে', lookup: 'শুধু খোঁজ', lookupOffline: 'শুধু খোঁজ · অফলাইন' };
    const LOOKUP_ONLY = 'শুধু খোঁজা হয়েছে, ঢুকতে দেওয়া হয়নি';
    const TICKET_STATUS = { issued: 'বৈধ টিকিট', consumed: 'ব্যবহৃত টিকিট', refunded: 'রিফান্ড হয়েছে', cancelled: 'বাতিল টিকিট', revoked: 'বাতিল টিকিট' };
    const LOCAL_RESULT = { accepted: 'ঢুকতে দেওয়া হয়েছে', already_used: 'আগেই ব্যবহৃত', invalid: 'অবৈধ', event_ended: 'ইভেন্ট শেষ' };
    const OUTCOME = { conflict: 'ডুপ্লিকেট এন্ট্রি', rejected: 'সার্ভার নেয়নি', quarantined: 'আটকে রাখা হয়েছে' };
    const SNAPSHOT_TEXT = {
        no_ed25519: 'এই ব্রাউজারে সাইন যাচাই করা যায় না (Ed25519 নেই), তাই অফলাইন স্ক্যান বন্ধ।',
        no_pinned_key: 'সার্ভারে টিকিট লিস্টের সাইনিং কি সেট করা নেই, তাই অফলাইন স্ক্যান বন্ধ।',
        key_mismatch: 'টিকিট লিস্ট অচেনা কি দিয়ে সাইন করা। ইন্টারনেট থাকা অবস্থায় অ্যাপটা রিলোড করুন।',
        bad_signature: 'টিকিট লিস্টের সাইন মেলেনি। লিস্টটা ব্যবহার করা হয়নি।',
        bad_version: 'টিকিট লিস্টের এই ভার্সন অ্যাপে চলে না। অ্যাপটা রিলোড করুন।',
        wrong_device: 'এই টিকিট লিস্ট অন্য ডিভাইসের।',
        wrong_event: 'এই টিকিট লিস্ট অন্য ইভেন্টের।',
        wrong_gate: 'এই টিকিট লিস্ট অন্য গেটের।',
        bad_window: 'টিকিট লিস্টের মেয়াদ ঠিক নেই।',
        window_too_long: 'টিকিট লিস্টের মেয়াদ ২৪ ঘণ্টার বেশি, তাই নেওয়া হয়নি।',
        expired: 'টিকিট লিস্টের মেয়াদ শেষ। নতুন লিস্ট না নামা পর্যন্ত শুধু অনলাইনে স্ক্যান হবে।',
        clock_behind: 'এই ফোনের ঘড়ি পিছিয়ে আছে। ফোনের তারিখ ও সময় ঠিক করুন।',
    };
    const snapshotText = (code) => SNAPSHOT_TEXT[code] || 'টিকিট লিস্ট ব্যবহার করা যাচ্ছে না।';

    // ------------------------------------------------------------------ IndexedDB
    let dbp = null;
    function db() {
        if (dbp) return dbp;
        dbp = new Promise((resolve, reject) => {
            const req = indexedDB.open('tickabo-scanner', 1);
            req.onupgradeneeded = () => {
                const d = req.result;
                d.createObjectStore('kv', { keyPath: 'k' });
                d.createObjectStore('snapshots', { keyPath: 'snapshot_id' });
                d.createObjectStore('used', { keyPath: 'h' });
                d.createObjectStore('events', { keyPath: 'client_event_id' }).createIndex('state', 'state');
                d.createObjectStore('batches', { keyPath: 'client_batch_id' });
                d.createObjectStore('history', { keyPath: 'id', autoIncrement: true });
            };
            req.onsuccess = () => resolve(req.result);
            req.onerror = () => reject(req.error);
        });
        return dbp;
    }
    async function tx(stores, mode, fn) {
        const d = await db();
        return new Promise((resolve, reject) => {
            const t = d.transaction(stores, mode);
            let out;
            Promise.resolve(fn(t)).then((v) => { out = v; }, reject);
            t.oncomplete = () => resolve(out);
            t.onerror = () => reject(t.error);
            t.onabort = () => reject(t.error);
        });
    }
    const req2p = (r) => new Promise((res, rej) => { r.onsuccess = () => res(r.result); r.onerror = () => rej(r.error); });
    const get = (store, key) => tx([store], 'readonly', (t) => req2p(t.objectStore(store).get(key)));
    const put = (store, val) => tx([store], 'readwrite', (t) => { t.objectStore(store).put(val); });
    const del = (store, key) => tx([store], 'readwrite', (t) => { t.objectStore(store).delete(key); });
    const all = (store) => tx([store], 'readonly', (t) => req2p(t.objectStore(store).getAll()));
    const kvGet = async (k) => ((await get('kv', k)) || {}).v;
    const kvSet = (k, v) => put('kv', { k, v });

    // ------------------------------------------------------------------ encrypted secrets (tokens)
    async function secretsKey() {
        let key = await kvGet('secretsKey');
        if (!key) {
            key = await crypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
            await kvSet('secretsKey', key);
        }
        return key;
    }
    async function saveSecret(name, value) {
        if (value == null) return del('kv', 'secret:' + name);
        const iv = crypto.getRandomValues(new Uint8Array(12));
        const ct = await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, await secretsKey(), new TextEncoder().encode(value));
        return kvSet('secret:' + name, { iv, ct });
    }
    async function loadSecret(name) {
        const box = await kvGet('secret:' + name);
        if (!box) return null;
        try {
            return new TextDecoder().decode(await crypto.subtle.decrypt({ name: 'AES-GCM', iv: box.iv }, await secretsKey(), box.ct));
        } catch (e) { return null; }
    }

    // ------------------------------------------------------------------ state
    const S = {
        cfg: {},            // { staff_id, staff_name, device_id, event_id, gate_id, event_title, gate_name, active_snapshot_id, revoked, removed, token_tail }
        token: null,        // staff bearer token (memory + encrypted at rest)
        deviceToken: null,  // device token (memory + encrypted at rest)
        keys: null,         // { publicKey, privateKey }
        ed25519: false,
        snap: null,         // { record, data, byHash: Map, byCode: Map }
        snapError: null,
        used: new Set(),
        reachable: navigator.onLine,
        syncing: false,
        scanning: false,    // a scan verdict is being worked out — auto-sync waits, never interrupts it
        autoSyncRunning: false,
        autoSyncLastAttemptAt: 0,
        autoSyncLastOkAt: 0,   // last time BOTH queue sync and ticket-list refresh succeeded
        autoSyncFailed: false,
        queuedCount: 0,
        assignments: [],    // the signed-in staff member's own assignments (no secrets; cached for offline display)
        connect: null,      // this person's connect request as the server last reported it: { id, code, status, event, gate }
        connectProblem: null, // why an approved request could not be finished on this phone
        working: null,      // 'connect' while the request is being sent, 'setup' while the phone sets itself up
        opened: false,      // the opening card is gone; from now on the stuck-step popup may appear
        noticeFor: null,    // which setup state the visible popup describes
        noticeSeen: null,   // the last state the popup was shown (or closed) for
        appLoaded: false,   // the signed-in app shell (GET /scanner/app) is in the page
        pendingEventId: null, // ?event= from an organizer's staff link, applied once the shell loads
        pendingGateId: null,  // ?gate= likewise
    };
    const saveCfg = () => kvSet('config', S.cfg);

    // ------------------------------------------------------------------ API
    // Audit #3: in-flight GET deduplication. Concurrent callers of the same GET share one fetch;
    // the key is cleared when the request settles, so a later call always fetches fresh. POSTs
    // (scan, sync, login, join) and DELETEs are never deduped — each carries a unique payload.
    // The per-call timeout is unchanged (8 s default, per-call override via opts.timeout).
    const inflight = new Map();
    let inflightCreds = null; // token/device-token pair the map's entries were fetched with
    async function api(path, opts) {
        opts = opts || {};
        const method = opts.method || 'GET';
        if (method !== 'GET') return doApi(path, opts);
        const creds = (S.token || '') + '\n' + (S.deviceToken || '');
        if (creds !== inflightCreds) { inflight.clear(); inflightCreds = creds; }
        const key = method + ' ' + CFG.api + path;
        const existing = inflight.get(key);
        if (existing) return existing;
        const p = doApi(path, opts).finally(() => { if (inflight.get(key) === p) inflight.delete(key); });
        inflight.set(key, p);
        return p;
    }
    async function doApi(path, opts) {
        const headers = { Accept: 'application/json' };
        if (S.token) headers.Authorization = 'Bearer ' + S.token;
        if (opts.device) { headers['X-Device-Id'] = S.cfg.device_id || ''; headers['X-Device-Token'] = S.deviceToken || ''; }
        if (opts.body) headers['Content-Type'] = 'application/json';
        const ctl = new AbortController();
        const timer = setTimeout(() => ctl.abort(), opts.timeout || 8000);
        try {
            const res = await fetch(CFG.api + path, {
                method: opts.method || 'GET', headers, body: opts.body ? JSON.stringify(opts.body) : undefined,
                signal: ctl.signal, credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
            });
            let data = null;
            try { data = await res.json(); } catch (e) { /* empty body */ }
            setReachable(true);
            return { status: res.status, ok: res.ok, data: data || {} };
        } catch (e) {
            setReachable(false);
            throw new Error('network');
        } finally { clearTimeout(timer); }
    }

    /** Shared handling for device/auth failures. Returns true if the response was handled (caller should stop). */
    function handleAuthFailure(r) {
        if (r.status === 403 && r.data.device_status === 'revoked') { lockRevoked(); return true; }
        if (r.status === 403 && r.data.device_status) { banner('এই ডিভাইস এখনো অনুমোদিত নয়। অ্যাডমিনকে অনুমোদন দিতে বলুন।', 'warn'); return true; }
        if (r.status === 401 && /device/i.test(r.data.message || '')) { banner('ডিভাইস আইডি বা টোকেন মিলছে না। সেটআপ থেকে আবার কানেক্ট হন।', 'bad'); return true; }
        if (r.status === 401) { banner('সাইন-ইনের মেয়াদ শেষ। সেটআপে গিয়ে আবার সাইন ইন করুন (অফলাইন স্ক্যানগুলো থেকে যাবে)।', 'warn'); clearToken(); return true; }
        if (r.status === 403 && r.data.message === 'Account is not active.') { banner('আপনার অ্যাকাউন্ট চালু নেই।', 'bad'); clearToken(); return true; }
        return false;
    }

    /** Status light + words on the login shell: red, step 1, sign in. No scan UI, no data. */
    function renderLoginShell() {
        const st = setupState();
        $('shellLight').className = 'light big ' + st.light;
        $('shellStatusTitle').textContent = st.title;
        $('shellStatusDetail').textContent = st.detail;
        $('shellStaffBox').textContent = S.cfg.staff_name ? tr('Signed out (last: ', 'সাইন আউট অবস্থায় আছেন (শেষবার: ') + S.cfg.staff_name + ')' : '';
    }
    // ------------------------------------------------------------------ snapshot
    async function loadActiveSnapshot() {
        S.snap = null; S.snapError = null;
        const id = S.cfg.active_snapshot_id;
        if (!id) return;
        const rec = await get('snapshots', id);
        if (!rec) return;
        try {
            const data = await C.verifySnapshot(rec, expectation()); // re-verified on every start, never trusted from storage
            S.snap = { record: rec, data, byHash: new Map(data.tickets.map((t) => [t.h, t])), byCode: new Map(data.tickets.map((t) => [t.code, t])) };
        } catch (e) {
            S.snapError = snapshotText(e.code);
        }
    }
    function expectation() {
        return { pinnedKey: CFG.snapshotKey, deviceId: S.cfg.device_id, eventId: S.cfg.event_id, gateId: S.cfg.gate_id, maxHours: CFG.maxHours, now: Date.now() };
    }
    function snapshotProblem() {
        if (S.cfg.revoked) return 'ডিভাইস বাতিল করা হয়েছে।';
        if (!S.ed25519) return snapshotText('no_ed25519');
        if (!S.snap) return S.snapError || 'যাচাই করা টিকিট লিস্ট এখনো নামানো হয়নি।';
        const p = C.snapshotProblem(S.snap.data, Date.now(), CFG.maxHours);
        return p ? snapshotText(p) : null;
    }
    // Audit #3: one snapshot download at a time. Boot, the 30-second poll, the `online` event, the
    // Snap button and applyScope can all trigger a download at once; concurrent callers share the
    // single in-flight download (and its one storeSnapshot) instead of each fetching + verifying.
    // Note: a caller that joins a quiet in-flight download gets its result but no banner of its own.
    let snapshotDownload = null;
    async function downloadSnapshot(quiet) {
        if (snapshotDownload) return snapshotDownload;
        snapshotDownload = downloadSnapshotOnce(quiet).finally(() => { snapshotDownload = null; });
        return snapshotDownload;
    }
    async function downloadSnapshotOnce(quiet) {
        if (!ready(true)) return false;
        let r;
        try {
            r = await api('/scanner/snapshot?event_id=' + encodeURIComponent(S.cfg.event_id) + '&gate_id=' + encodeURIComponent(S.cfg.gate_id), { device: true, timeout: 30000 });
        } catch (e) { if (!quiet) banner('ইন্টারনেট নেই। টিকিট লিস্ট নামানো যায়নি।', 'warn'); return false; }
        if (handleAuthFailure(r)) return false;
        if (r.status === 403) { scopeRefused(r.data.reason); if (!quiet) banner('অনুমতি নেই: ' + reasonText(r.data.reason), 'bad'); return false; }
        if (!r.ok) { if (!quiet) banner('টিকিট লিস্ট নামানো যায়নি (' + bn(r.status) + ')।', 'bad'); return false; }
        return storeSnapshot(r.data, quiet);
    }
    /** Verifies a signed snapshot against the pinned key and this phone's scope, then makes it the active one. */
    async function storeSnapshot(body, quiet) {
        try {
            const data = await C.verifySnapshot(body, expectation());
            await put('snapshots', { snapshot_id: data.snapshot_id, payload: body.payload, signature: body.signature, public_key: body.public_key, downloaded_at: Date.now() });
            S.cfg.active_snapshot_id = data.snapshot_id;
            await saveCfg();
            await loadActiveSnapshot();
            if (!quiet) banner('টিকিট লিস্ট যাচাই হয়েছে: ' + bn(data.tickets.length) + 'টি টিকিট, ' + fmtTime(data.expires_at) + ' পর্যন্ত চলবে।', 'good');
            await pruneSnapshots();
            render();
            return true;
        } catch (e) {
            banner(snapshotText(e.code), 'bad');
            return false;
        }
    }
    async function pruneSnapshots() {
        const events = await all('events');
        const needed = new Set(events.filter((e) => e.state !== 'done').map((e) => e.snapshot_id));
        for (const s of await all('snapshots')) {
            if (s.snapshot_id !== S.cfg.active_snapshot_id && !needed.has(s.snapshot_id)) await del('snapshots', s.snapshot_id);
        }
    }

    // ------------------------------------------------------------------ scanning
    let busyUntil = 0;
    let last = { value: null, at: 0 };

    async function handleCode(raw, source) {
        raw = String(raw || '').trim();
        if (!raw) return;
        const now = Date.now();
        if (source === 'camera' && (now < busyUntil || (raw === last.value && now - last.at < 4000))) return;
        last = { value: raw, at: now };
        busyUntil = now + 60000; // released when the verdict is shown
        S.scanning = true;
        try {
            if (S.cfg.revoked) return lockRevoked();
            if (/^TK-[A-Z0-9]{10}$/i.test(raw)) return await lookup(raw.toUpperCase());
            if (!S.cfg.event_id || !S.cfg.gate_id || !S.cfg.device_id) return verdict('warn', WORD.setup, 'স্ক্যানের আগে সেটআপ ট্যাবের স্টেপগুলো শেষ করুন', '');

            const hash = await C.sha256Hex(raw);
            if (navigator.onLine && S.token && S.deviceToken) {
                let r = null;
                try {
                    r = await api('/scanner/scan', { method: 'POST', device: true, timeout: 6000, body: {
                        event_id: S.cfg.event_id, gate_id: S.cfg.gate_id, credential: raw, client_event_id: crypto.randomUUID(),
                    } });
                } catch (e) { r = null; } // no network: fall through to offline
                if (r) {
                    if (r.status === 200) return await onlineVerdict(r.data, hash);
                    if (r.status === 401 && !/device/i.test(r.data.message || '')) {
                        handleAuthFailure(r); // staff token expired: keep the gate moving offline
                    } else if (handleAuthFailure(r)) {
                        return verdict('bad', WORD.stopped, 'উপরের বার্তাটা দেখুন', '');
                    } else if (r.status === 403) {
                        scopeRefused(r.data.reason);
                        return verdict('bad', WORD.notAllowed, reasonText(r.data.reason), MODE.online);
                    } else if (r.status === 429) {
                        return verdict('warn', WORD.slow, 'এক মিনিটে অনেক বেশি স্ক্যান হয়েছে। আবার চেষ্টা করুন।', '');
                    } else if (r.status < 500) {
                        return verdict('bad', WORD.error, 'সার্ভার স্ক্যানটা নেয়নি (' + bn(r.status) + ')', MODE.online);
                    } // 5xx: fall back to offline
                }
            }
            return await offlineScan(hash);
        } finally {
            S.scanning = false;
            busyUntil = Date.now() + 1500;
        }
    }

    async function onlineVerdict(d, hash) {
        if (d.result === 'valid' || d.result === 'already_used') await markUsed(hash);
        const t = d.ticket || {};
        const detail = [t.ticket_type, t.code].filter(Boolean).join(' · ');
        let first = '';
        if (d.result === 'already_used' && d.first_valid_scan) {
            const f = d.first_valid_scan;
            first = 'প্রথমবার ঢুকেছে ' + fmtTime(f.scanned_at) + ', ' + (f.gate && f.gate.name || 'অন্য গেট') + ' দিয়ে';
        }
        const map = { valid: ['good', WORD.admit], already_used: ['used', WORD.used], event_ended: ['bad', WORD.ended] };
        const [cls, word] = map[d.result] || ['bad', WORD.invalid];
        verdict(cls, word, [detail || reasonText(d.scan && d.scan.reason), first].filter(Boolean).join('\n'), MODE.online);
        await addHistory({ mode: 'online', result: d.result, ticket_code: t.code || null, ticket_type: t.ticket_type || null });
    }

    async function offlineScan(hash) {
        const problem = snapshotProblem();
        if (problem) return verdict('bad', WORD.noOffline, problem, MODE.offline);
        if (!S.cfg.staff_id) return verdict('warn', WORD.signIn, 'ইন্টারনেট থাকা অবস্থায় একবার সাইন ইন করুন, যাতে স্ক্যানগুলো আপনার নামে জমা হয়।', '');

        const ticket = S.snap.byHash.get(hash);
        // OD-032: refuse after ends_at + grace by this phone's clock; the server re-checks on sync.
        // OD-049: refuse a ticket whose category is not bound to this gate (snapshot gate_map); the
        // server re-checks the binding on sync. Old snapshots without a gate_map keep old behaviour.
        const local = C.decideOffline(ticket, S.used.has(hash), C.validationCutoffMs(S.snap.data), Date.now(), S.snap.data.gate_map, S.cfg.gate_id);
        // Mark used BEFORE showing ADMIT: if the app dies here, the safe failure is "already used", never a double admit.
        if (local === 'accepted') await markUsed(hash);
        await queueEvent(hash, local, ticket);

        const detail = local === 'event_ended'
            ? reasonText('event_ended')
            : (ticket ? [ticket.type, ticket.code].join(' · ') : 'এই গেটের টিকিট লিস্টে নেই');
        const map = { accepted: ['good', WORD.admit], already_used: ['used', WORD.used], invalid: ['bad', WORD.invalid], event_ended: ['bad', WORD.ended] };
        verdict(map[local][0], map[local][1], detail, MODE.queued);
        await addHistory({ mode: 'offline', result: local === 'accepted' ? 'valid' : local, ticket_code: ticket ? ticket.code : null, ticket_type: ticket ? ticket.type : null });
        sync(false);
    }

    async function markUsed(hash) {
        S.used.add(hash);
        await put('used', { h: hash, at: Date.now() });
    }

    async function queueEvent(hash, local, ticket) {
        const seq = await tx(['kv'], 'readwrite', async (t) => {
            const store = t.objectStore('kv');
            const prev = ((await req2p(store.get('seq'))) || {}).v || 0;
            const next = C.nextSequence(prev, Date.now());
            store.put({ k: 'seq', v: next });
            return next;
        });
        const e = {
            client_event_id: crypto.randomUUID(),
            event_id: S.cfg.event_id,
            gate_id: S.cfg.gate_id,
            staff_user_id: S.cfg.staff_id,
            credential_hash: hash,
            local_result: local,
            device_sequence: seq,
            device_occurred_at: new Date().toISOString(),
        };
        const snapshotId = S.snap.data.snapshot_id;
        e.signature = await C.signB64(S.keys.privateKey, C.canonical(e, S.cfg.device_id, snapshotId));
        await put('events', Object.assign({}, e, {
            snapshot_id: snapshotId, state: 'pending', batch_id: null, outcome: null, reason: null, acknowledged: false,
            ticket_code: ticket ? ticket.code : null, ticket_type: ticket ? ticket.type : null, created_at: Date.now(),
        }));
        renderCounts();
    }

    async function lookup(code) {
        if (navigator.onLine && S.token && S.deviceToken && S.cfg.event_id && S.cfg.gate_id) {
            try {
                const r = await api('/scanner/tickets/' + encodeURIComponent(code) + '?event_id=' + encodeURIComponent(S.cfg.event_id) + '&gate_id=' + encodeURIComponent(S.cfg.gate_id), { device: true });
                if (handleAuthFailure(r)) return verdict('bad', WORD.stopped, 'উপরের বার্তাটা দেখুন', '');
                if (r.status === 404) return verdict('bad', WORD.notFound, code + ' · ' + LOOKUP_ONLY, MODE.lookup);
                if (r.ok) {
                    const d = r.data.data;
                    return verdict('info', TICKET_STATUS[d.status] || String(d.status), [d.ticket_type + ' · ' + d.code, d.holder_name, d.consumed_at ? 'ঢুকেছে ' + fmtTime(d.consumed_at) : '', LOOKUP_ONLY].filter(Boolean).join('\n'), MODE.lookup);
                }
            } catch (e) { /* offline: fall through */ }
        }
        const t = S.snap && S.snap.byCode.get(code);
        if (!t) return verdict('bad', WORD.notFound, code + ' · ' + LOOKUP_ONLY, MODE.lookupOffline);
        return verdict('info', t.used || S.used.has(t.h) ? TICKET_STATUS.consumed : TICKET_STATUS.issued, t.type + ' · ' + t.code + '\n' + LOOKUP_ONLY, MODE.lookupOffline);
    }

    // ------------------------------------------------------------------ sync
    /** @returns {Promise<boolean>} true when the queue is fully synced (nothing left waiting). */
    async function sync(manual) {
        if (S.syncing) return false;
        if (!navigator.onLine) { if (manual) banner('ইন্টারনেট নেই। সংযোগ ফিরলে স্ক্যানগুলো নিজে থেকেই সিঙ্ক হবে।', 'warn'); return false; }
        if (!S.token || !S.deviceToken) { if (manual) banner('সিঙ্ক করতে সেটআপ ট্যাবে সাইন ইন করুন আর ডিভাইস কানেক্ট করুন।', 'warn'); return false; }
        S.syncing = true;
        renderCounts();
        let ok = true;
        try {
            await createBatches();
            const batches = (await all('batches')).filter((b) => b.state === 'open' || (manual && b.state === 'error'));
            batches.sort((a, b) => a.created_at - b.created_at);
            for (const b of batches) {
                if (!(await sendBatch(b))) { ok = false; break; }
            }
            await pruneSnapshots();
            // A batch the server refused (state 'error') is still queued work, not a clean sync.
            if (ok && (await all('events')).some((e) => e.state !== 'done')) ok = false;
        } catch (e) {
            ok = false; /* network: keep everything, try again later with the SAME ids */
        } finally {
            S.syncing = false;
            render();
        }
        return ok;
    }

    /** Pending events get a batch id ONCE; retries resend the same client_batch_id + client_event_ids. */
    async function createBatches() {
        await tx(['events', 'batches'], 'readwrite', async (t) => {
            const evStore = t.objectStore('events');
            const pending = (await req2p(evStore.index('state').getAll('pending'))).sort((a, b) => a.device_sequence - b.device_sequence);
            const bySnap = new Map();
            for (const e of pending) {
                if (!bySnap.has(e.snapshot_id)) bySnap.set(e.snapshot_id, []);
                bySnap.get(e.snapshot_id).push(e);
            }
            for (const [snapshotId, list] of bySnap) {
                for (let i = 0; i < list.length; i += BATCH_MAX) {
                    const chunk = list.slice(i, i + BATCH_MAX);
                    const batch = { client_batch_id: crypto.randomUUID(), snapshot_id: snapshotId, event_ids: chunk.map((e) => e.client_event_id), state: 'open', created_at: Date.now(), error: null };
                    t.objectStore('batches').put(batch);
                    for (const e of chunk) { e.state = 'batched'; e.batch_id = batch.client_batch_id; evStore.put(e); }
                }
            }
        });
    }

    const WIRE = ['client_event_id', 'event_id', 'gate_id', 'staff_user_id', 'credential_hash', 'local_result', 'device_sequence', 'device_occurred_at', 'signature'];

    /** @returns {Promise<boolean>} true to continue with the next batch */
    async function sendBatch(b) {
        const snap = await get('snapshots', b.snapshot_id);
        const events = (await Promise.all(b.event_ids.map((id) => get('events', id)))).filter(Boolean);
        if (!snap) { b.state = 'error'; b.error = 'এই স্ক্যানগুলোর টিকিট লিস্ট এই ফোনে আর নেই।'; await put('batches', b); return true; }
        const body = {
            client_batch_id: b.client_batch_id,
            snapshot: { payload: snap.payload, signature: snap.signature },
            events: events.map((e) => Object.fromEntries(WIRE.map((k) => [k, e[k]]))),
        };
        const r = await api('/scanner/sync', { method: 'POST', device: true, body, timeout: 60000 }); // throws on network
        if (r.status === 200) {
            const byId = new Map(events.map((e) => [e.client_event_id, e]));
            await tx(['events', 'batches'], 'readwrite', (t) => {
                for (const res of r.data.results || []) {
                    const e = byId.get(res.client_event_id);
                    if (!e) continue;
                    e.state = 'done';
                    e.outcome = res.outcome;
                    e.reason = res.reason || null;
                    e.server_result = res.result || null;
                    e.acknowledged = !ATTENTION.includes(res.outcome);
                    t.objectStore('events').put(e);
                }
                b.state = 'done';
                b.error = null;
                t.objectStore('batches').put(b);
            });
            if (r.data.status === 'quarantined') lockRevoked();
            return true;
        }
        if (handleAuthFailure(r)) return false;
        if (r.status === 422) {
            b.state = 'error';
            b.error = 'সার্ভার এই ব্যাচটা নেয়নি।';
            await put('batches', b);
            return true;
        }
        return false; // 429 / 5xx: stop, retry later
    }

    // ------------------------------------------------------------------ Brief O: auto refresh + sync every 1 minute
    // Owner order 2026-12-23: ticket-list refresh and queue sync run automatically every minute
    // while the signed-in scanner is open, and the same two buttons sit on the main (scan) page
    // above the camera. Queued offline scans sync FIRST, then the ticket list refreshes, so the
    // fresh list already reflects this phone's scans. Paused while offline or the tab is hidden;
    // resumed on online/visible. Never overlaps itself and never interrupts an active scan or the
    // camera (the snapshot swaps in only after verification, as before).
    const AUTO_SYNC_TICK_MS = 5000;
    let autoSyncTimer = null;

    function autoSyncReady() {
        return !!(S.appLoaded && S.token && S.deviceToken && S.cfg.event_id && S.cfg.gate_id && !S.cfg.revoked);
    }

    /** The one path manual buttons and the 1-minute timer share. @returns {Promise<boolean>} */
    async function runRefreshSync(manual) {
        if (S.autoSyncRunning || S.syncing || snapshotDownload) return false;
        if (S.scanning) { // never swap the ticket list under a verdict being worked out
            if (manual) banner('একটা স্ক্যান চলছে। শেষ হলে আবার চাপ দিন।', 'warn');
            return false;
        }
        if (!navigator.onLine) {
            if (manual) banner('ইন্টারনেট নেই। সংযোগ ফিরলে নিজে থেকেই সিঙ্ক আর রিফ্রেশ হবে।', 'warn');
            renderAutoSyncStatus();
            return false;
        }
        if (!autoSyncReady()) {
            if (manual) banner('আগে সেটআপ ট্যাবের স্টেপগুলো শেষ করুন, তারপর সিঙ্ক আর রিফ্রেশ হবে।', 'warn');
            renderAutoSyncStatus();
            return false;
        }
        S.autoSyncRunning = true;
        S.autoSyncLastAttemptAt = Date.now();
        renderAutoSyncStatus();
        let ok = false;
        try {
            const synced = await sync(manual);          // queued offline scans first
            // Then the ticket list. Without Ed25519/a pinned key offline lists are disabled
            // (banner already shown at boot) — do not fail, or banner, every minute for it.
            const refreshed = (!S.ed25519 || !CFG.snapshotKey) ? true : await downloadSnapshot(!manual);
            ok = synced && refreshed;
        } catch (e) {
            ok = false;
        } finally {
            S.autoSyncRunning = false;
            S.autoSyncFailed = !ok;
            if (ok) {
                S.autoSyncLastOkAt = Date.now();
                kvSet('autoSyncLastOkAt', S.autoSyncLastOkAt).catch(() => {});
            }
            renderAutoSyncStatus();
            renderCounts();
        }
        return ok;
    }

    /** Timer/online/visible entry: run only when the pure decision in core.js says due. */
    function tickAutoSync() {
        const d = C.autoSyncDecision({
            now: Date.now(),
            lastAttemptAt: S.autoSyncLastAttemptAt,
            intervalMs: C.AUTO_SYNC_INTERVAL_MS,
            signedIn: autoSyncReady(),
            online: navigator.onLine,
            visible: document.visibilityState === 'visible',
            running: S.autoSyncRunning || S.syncing || !!snapshotDownload,
            scanning: S.scanning,
        });
        if (d.run) runRefreshSync(false);
        else renderAutoSyncStatus();
    }

    function startAutoSync() {
        if (autoSyncTimer) return;
        autoSyncTimer = setInterval(tickAutoSync, AUTO_SYNC_TICK_MS);
        tickAutoSync();
    }

    /** Last-synced time + queued count + state, on the main page above the camera. */
    function renderAutoSyncStatus() {
        const el = $('autoSyncStatus');
        if (!el) return;
        const parts = [];
        if (S.autoSyncRunning || S.syncing) parts.push('সিঙ্ক আর রিফ্রেশ হচ্ছে…');
        else if (!navigator.onLine) parts.push('অফলাইন — সংযোগ ফিরলেই সিঙ্ক হবে');
        else if (S.autoSyncFailed) parts.push('শেষবার হয়নি — ১ মিনিট পর আবার চেষ্টা হবে');
        else parts.push('প্রতি ১ মিনিটে অটো সিঙ্ক + রিফ্রেশ');
        parts.push(S.autoSyncLastOkAt ? 'শেষ সিঙ্ক ' + fmtTime(new Date(S.autoSyncLastOkAt).toISOString()) : 'এখনো সিঙ্ক হয়নি');
        parts.push('বাকি ' + bn(S.queuedCount) + 'টি');
        el.textContent = parts.join(' · ');
        const busy = S.autoSyncRunning || S.syncing || !!snapshotDownload;
        for (const id of ['refreshListBtn', 'syncNowBtn']) {
            const b = $(id);
            if (b) b.disabled = busy;
        }
    }

    async function acknowledge(id) {
        const e = await get('events', id);
        if (e) { e.acknowledged = true; await put('events', e); }
        renderQueue();
    }

    // ------------------------------------------------------------------ camera
    let stream = null, detector = null, looping = false;
    const video = () => $('video');

    async function startCamera() {
        if (S.cfg.revoked) return lockRevoked();
        try {
            stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 } }, audio: false });
        } catch (e) {
            $('cameraMsg').textContent = 'ক্যামেরা চালু করা যায়নি। নিচে কোড লিখে যাচাই করুন।';
            return;
        }
        video().srcObject = stream;
        await video().play();
        $('cameraMsg').textContent = '';
        detector = null;
        if ('BarcodeDetector' in window) {
            try {
                const formats = await window.BarcodeDetector.getSupportedFormats();
                if (formats.includes('qr_code')) detector = new window.BarcodeDetector({ formats: ['qr_code'] });
            } catch (e) { detector = null; }
        }
        if (!detector) await loadJsQR();
        $('camBtn').textContent = 'ক্যামেরা বন্ধ করুন';
        looping = true;
        loop();
    }
    function stopCamera() {
        looping = false;
        if (stream) stream.getTracks().forEach((t) => t.stop());
        stream = null;
        video().srcObject = null;
        $('camBtn').textContent = 'ক্যামেরা চালু করুন';
        $('cameraMsg').textContent = 'ক্যামেরা বন্ধ';
    }
    function loadJsQR() {
        if (window.jsQR) return Promise.resolve();
        return new Promise((resolve) => {
            const s = document.createElement('script');
            s.src = '/scanner-assets/vendor/jsQR.js?v=' + CFG.version;
            s.onload = resolve;
            s.onerror = () => { $('cameraMsg').textContent = 'QR রিডার লোড হয়নি। নিচে কোড লিখে যাচাই করুন।'; resolve(); };
            document.head.appendChild(s);
        });
    }
    async function loop() {
        if (!looping) return;
        const v = video();
        try {
            if (v.readyState >= 2 && Date.now() >= busyUntil) {
                let value = null;
                if (detector) {
                    const codes = await detector.detect(v);
                    value = codes.length ? codes[0].rawValue : null;
                } else if (window.jsQR) {
                    const c = $('frame');
                    const w = 640, h = Math.round((v.videoHeight / v.videoWidth) * 640) || 480;
                    c.width = w; c.height = h;
                    const ctx = c.getContext('2d', { willReadFrequently: true });
                    ctx.drawImage(v, 0, 0, w, h);
                    const found = window.jsQR(ctx.getImageData(0, 0, w, h).data, w, h, { inversionAttempts: 'dontInvert' });
                    value = found ? found.data : null;
                }
                if (value) await handleCode(value, 'camera');
            }
        } catch (e) { /* skip frame */ }
        setTimeout(loop, 150);
    }

    // ------------------------------------------------------------------ revocation
    function lockRevoked() {
        if (!S.cfg.revoked) { S.cfg.revoked = true; saveCfg(); }
        stopCamera();
        banner('এই ডিভাইস বাতিল করা হয়েছে, তাই স্ক্যান বন্ধ। আয়োজক বা অ্যাডমিনের সাথে কথা বলুন।', 'bad', true);
        verdict('bad', WORD.revoked, 'আয়োজক বা অ্যাডমিনের সাথে কথা বলুন', '');
        renderWizard();
    }

    // ------------------------------------------------------------------ setup: the five steps (OD-047)
    const hasDevice = () => !!(S.cfg.device_id && S.deviceToken);
    const hasScope = () => !!(S.cfg.event_id && S.cfg.gate_id);

    /** The event and gate this phone scans at, in words; plus an honest note when it can only scan online. */
    function scopeLine() {
        const mine = S.assignments.find((a) => a.event.id === S.cfg.event_id && a.gate.id === S.cfg.gate_id && (!S.cfg.device_id || (a.device && a.device.id === S.cfg.device_id)));
        const event = mine ? mine.event.title : S.cfg.event_title;
        const gate = mine ? mine.gate.name : S.cfg.gate_name;
        const where = event && gate ? event + ' · ' + gate : 'ইভেন্ট আর গেট সেট করা আছে';
        if (mine && mine.event.status !== 'published') return where + '। ইভেন্টটা প্রকাশিত হলে স্ক্যান চালু হবে।';
        return where + (snapshotProblem() ? '। এখন শুধু অনলাইনে স্ক্যান হবে।' : '। অনলাইন ও অফলাইন, দুইভাবেই স্ক্যান হবে।');
    }

    /**
     * Where the setup stands. `light` is the colour of the status light, always shown next to words that say the
     * same thing: red = stuck here (the person has to do something), yellow = waiting for the organizer's approval,
     * blue = the phone is setting itself up, green = ready to scan.
     */
    function setupState() {
        const c = S.connect;
        const open = c && (c.status === 'pending' || c.status === 'approved');
        const st = (key, step, light, title, detail, hint) => ({ key, step, light, title, detail, hint: hint || '' });

        if (!S.token) {
            return st('signin', 1, 'red', hasDevice() ? tr('Sign-in expired', 'সাইন-ইনের মেয়াদ শেষ') : tr('Setup has not started yet', 'সেটআপ এখনো শুরু হয়নি'),
                tr('You are at step 1. Sign in first.', 'স্টেপ ১-এ আটকে আছেন। আগে সাইন ইন করুন।'), tr('Sign in with your email and password.', 'ইমেইল ও পাসওয়ার্ড দিয়ে সাইন ইন করুন।'));
        }
        if (S.working === 'setup') return st('running', 4, 'blue', tr('Setting up…', 'সেটআপ চলছে…'), tr('Step 4. Event, gate, device and ticket list are being set up automatically.', 'স্টেপ ৪। ইভেন্ট, গেট, ডিভাইস আর টিকিট লিস্ট নিজে থেকেই বসছে।'));
        if (hasDevice() && hasScope() && !S.cfg.revoked && !S.cfg.removed && !open) return st('ready', 5, 'green', tr('Ready to scan', 'স্ক্যানের জন্য প্রস্তুত'), scopeLine());
        if (c && c.status === 'pending') {
            return st('waiting', 3, 'yellow', tr('Waiting for organizer approval', 'আয়োজকের অনুমোদনের অপেক্ষায়'),
                tr('Step 3. Once approved, the rest happens automatically.', 'স্টেপ ৩। অনুমোদন এলেই বাকিটা নিজে থেকে হয়ে যাবে।'), tr('Show the organizer your code ', 'আয়োজককে আপনার কোড ') + c.code + tr('.', ' দেখান।'));
        }
        if (c && c.status === 'approved' && !S.connectProblem) {
            return st('running', 4, 'blue', tr('Setting up…', 'সেটআপ চলছে…'), tr('Step 4. Approved — this phone is setting itself up.', 'স্টেপ ৪। অনুমোদন পাওয়া গেছে, ফোনটা নিজে থেকেই তৈরি হচ্ছে।'));
        }
        const again = tr('Send a new connect request.', 'আবার কানেক্ট রিকোয়েস্ট পাঠান।');
        if (c && c.status === 'approved') return st('other-phone', 2, 'red', tr('Setup could not finish on this phone', 'এই ফোনে সেটআপ শেষ করা যায়নি'), tr('You are at step 2. ', 'স্টেপ ২-এ আটকে আছেন। ') + S.connectProblem, again);
        // The answer to the latest request comes first: it is the newest thing that happened to this person.
        if (c && c.status === 'declined') return st('declined', 2, 'red', tr('Organizer declined the request', 'আয়োজক রিকোয়েস্ট নাকচ করেছেন'), tr('You are at step 2.', 'স্টেপ ২-এ আটকে আছেন।'), tr('Talk to the organizer, then: ', 'আয়োজকের সাথে কথা বলে ') + again);
        if (c && c.status === 'expired') return st('expired', 2, 'red', tr('That request is no longer active', 'রিকোয়েস্টটা আর চালু নেই'), tr('You are at step 2. It timed out, or the event/gate closed.', 'স্টেপ ২-এ আটকে আছেন। সময় শেষ, অথবা ইভেন্ট বা গেট বন্ধ হয়ে গেছে।'), again);
        if (S.cfg.revoked) return st('revoked', 2, 'red', tr('This device was revoked', 'এই ডিভাইস বাতিল করা হয়েছে'), tr('You are at step 2. This phone cannot scan now.', 'স্টেপ ২-এ আটকে আছেন। এই ফোন দিয়ে এখন স্ক্যান হবে না।'), tr('Talk to the organizer, then: ', 'আয়োজকের সাথে কথা বলে ') + again);
        if (hasDevice() && hasScope() && S.cfg.removed) return st('removed', 2, 'red', tr('Your assignment at this gate is not active', 'এই গেটে আপনার দায়িত্ব চালু নেই'), tr('You are at step 2. You were removed, or the event ended.', 'স্টেপ ২-এ আটকে আছেন। আপনাকে সরানো হয়েছে, অথবা ইভেন্ট শেষ।'), again);
        return st('connect', 2, 'red', tr('Not connected yet', 'এখনো কানেক্ট হননি'), tr('You are at step 2. Tap the button below.', 'স্টেপ ২-এ আটকে আছেন। নিচের বোতামে চাপ দিন।'), tr('Tap the connect button.', 'কানেক্ট বোতামে চাপ দিন।'));
    }

    /** States where something went wrong (their note is shown in red), as opposed to "it is simply your turn". */
    const PROBLEMS = ['other-phone', 'declined', 'expired', 'revoked', 'removed'];
    function renderWizard() {
        if (!S.appLoaded) return; // the setup guide lives in the app UI, not in the login shell
        const st = setupState();
        $('light').className = 'light big ' + st.light;
        $('lightDot').className = 'light ' + st.light;
        $('statusTitle').textContent = st.title;
        $('statusDetail').textContent = st.detail;
        const here = { red: 'stuck', yellow: 'waiting', blue: 'running', green: 'done' }[st.light];
        document.querySelectorAll('#steps .step').forEach((li) => {
            const n = Number(li.dataset.step);
            li.className = 'step ' + (n < st.step ? 'done' : (n === st.step ? here + (PROBLEMS.includes(st.key) ? ' problem' : '') : 'todo'));
            // Ready: the guide is done, so only the last step stays — the settings below are the surface now.
            li.hidden = st.step === 5 && n < 5;
        });

        // Step 1 (the sign-in form lives in the login shell, not here: it is hidden with the shell
        // once the app is loaded, so there is nothing to hide here)
        $('staffBox').textContent = S.token ? 'সাইন ইন করা আছে: ' + (S.cfg.staff_name || 'স্টাফ')
            : (S.cfg.staff_name ? tr('Signed out (last: ', 'সাইন আউট অবস্থায় আছেন (শেষবার: ') + S.cfg.staff_name + ')' : '');
        $('logoutBtn').hidden = !S.token;
        // Step 2
        $('connectNote').textContent = st.step === 2
            ? (st.key === 'connect' ? 'একবার চাপ দিলেই আয়োজকের কাছে রিকোয়েস্ট চলে যাবে। আর কিছু লিখতে হবে না।' : st.hint)
            : (st.step === 5 ? 'কানেক্ট করা আছে।' : (st.step > 2 ? 'রিকোয়েস্ট পাঠানো হয়েছে।' : ''));
        $('connectBtn').hidden = st.step !== 2;
        $('connectBtn').disabled = !!S.working;
        // Step 3
        const waiting = st.key === 'waiting';
        $('approvalNote').textContent = waiting ? 'রিকোয়েস্ট আয়োজকের ইনবক্সে গেছে — অনুমোদন এলে এই ফোন নিজে থেকেই পরের স্টেপে চলে যাবে। প্রয়োজনে আয়োজককে নিচের কোডটা দেখান।'
            : (st.step > 3 ? 'অনুমোদন পাওয়া গেছে।' : '');
        $('codeBox').hidden = !waiting;
        $('connectCode').textContent = waiting ? S.connect.code : '';
        $('connectCancelBtn').hidden = !waiting;
        // Step 4
        $('deviceNote').textContent = st.step === 4 ? 'ইভেন্ট, গেট, ডিভাইস আর টিকিট লিস্ট বসানো হচ্ছে। কিছু করতে হবে না।'
            : (st.step > 4 ? 'এই ফোন তৈরি।' : '');
        // Step 5
        $('readyNote').textContent = st.step === 5 ? 'সব ঠিক আছে। স্ক্যান ট্যাবে গিয়ে টিকিট স্ক্যান করুন।' : '';
        $('goScanBtn').hidden = st.step !== 5;
        $('reconnectBtn').hidden = st.step !== 5;
    }

    /**
     * The stuck-step popup. It comes first every time the app opens while the setup is not finished, and again
     * whenever the person gets stuck somewhere new. Closing it keeps it closed for that state.
     */
    function syncNotice(opening) {
        if (!S.opened) return;
        const st = setupState();
        const visible = !$('notice').hidden;
        if (st.light === 'green' || st.light === 'blue') { if (visible) hideNotice(); S.noticeSeen = null; return; }
        if (opening || (st.light === 'red' && S.noticeSeen !== st.key)) {
            $('noticeTitle').textContent = 'আপনি স্টেপ ' + bn(st.step) + '-এ আটকে আছেন';
            $('noticeBody').textContent = 'এই স্টেপ: ' + STEP[st.step] + '। পরবর্তী স্টেপ: ' + STEP[st.step + 1] + '।' + (st.hint ? ' ' + st.hint : '');
            $('notice').hidden = false;
            S.noticeFor = S.noticeSeen = st.key;
            return;
        }
        if (visible && S.noticeFor !== st.key) hideNotice(); // it described a state that is over
    }
    function hideNotice() {
        $('notice').hidden = true;
        S.noticeFor = null;
    }

    // ------------------------------------------------------------------ setup: connect request (OD-047)
    async function setConnect(c) {
        S.connect = c || null;
        if (c) await kvSet('connect', { staff_id: S.cfg.staff_id, request: c });
        else await del('kv', 'connect');
    }
    /** The event named by an organizer's staff link, while it is fresh. It only tells the server whose request this is. */
    async function connectHint() {
        const h = await kvGet('connectHint');
        return h && Date.now() - h.at < HINT_TTL_MS ? h.event : null;
    }
    const publicKeyB64 = async () => (S.ed25519 && S.keys ? C.exportPublicKeyB64(S.keys.publicKey) : null);
    function deviceLabel() {
        const ua = navigator.userAgent || '';
        const kind = /iPhone|iPad|iPod/.test(ua) ? 'iPhone' : (/Android/.test(ua) ? 'Android' : 'Browser');
        return ((S.cfg.staff_name || 'Staff') + ' · ' + kind).slice(0, 60);
    }

    /** Step 2, one tap: tells the organizer this person wants to be connected as staff. Nothing to type. */
    async function sendConnect() {
        if (!S.token) { banner('আগে সাইন ইন করুন।', 'warn'); return; }
        if (S.working) return;
        S.working = 'connect';
        S.connectProblem = null;
        render();
        try {
            const body = { device_name: deviceLabel() };
            const key = await publicKeyB64();
            if (key) body.public_key = key;
            const hint = await connectHint();
            if (hint) body.event_id = hint;
            let r;
            try { r = await api('/scanner/connect-requests', { method: 'POST', body, timeout: 20000 }); }
            catch (e) { banner('ইন্টারনেট নেই। কানেক্ট রিকোয়েস্ট পাঠাতে একবার ইন্টারনেট লাগবে।', 'warn'); return; }
            if (handleAuthFailure(r)) return;
            if (r.status === 429) { banner('অনেকবার চেষ্টা হয়েছে। এক মিনিট পরে আবার চাপ দিন।', 'warn'); return; }
            if (!r.ok) { banner('রিকোয়েস্ট পাঠানো যায়নি (' + bn(r.status) + ')। একটু পরে আবার চেষ্টা করুন।', 'bad'); return; }
            await setConnect(r.data.data);
            if (S.connect.status === 'pending') banner('রিকোয়েস্ট পাঠানো হয়েছে। আয়োজক অনুমোদন দিলেই এই ফোন নিজে থেকে তৈরি হয়ে যাবে।', 'good');
        } finally {
            S.working = null;
            render();
        }
        if (S.connect && S.connect.status === 'approved') await finishConnect(); // approved earlier for this very phone
        schedulePoll();
    }

    /** Asks the server what became of the request: every few seconds while waiting, and whenever the app comes back. */
    async function pollConnect() {
        clearTimeout(pollTimer);
        if (!S.token || !navigator.onLine || S.working) { schedulePoll(); return; }
        let r;
        try { r = await api('/scanner/connect-requests/current'); } catch (e) { schedulePoll(); return; }
        if (handleAuthFailure(r)) return;
        if (r.ok) {
            await setConnect(r.data.data);
            render();
            if (S.appLoaded && S.connect && S.connect.status === 'approved' && !S.connectProblem) { await finishConnect(); return; }
        }
        schedulePoll();
    }
    let pollTimer = null;
    function schedulePoll() {
        clearTimeout(pollTimer);
        const c = S.connect;
        const waiting = c && (c.status === 'pending' || (c.status === 'approved' && !S.connectProblem));
        if (waiting && S.token && document.visibilityState === 'visible') pollTimer = setTimeout(pollConnect, POLL_MS);
    }

    /**
     * Step 4, by itself: the approval is for the phone that asked, so this phone proves it with a signature from
     * its own device key (the private key never leaves the phone). The server answers like a gate-code join:
     * device, event + gate and the signed ticket list.
     */
    async function finishConnect() {
        if (S.working || !S.connect) return;
        S.working = 'setup';
        render();
        try {
            const body = { device_name: deviceLabel() };
            const key = await publicKeyB64();
            if (key) {
                body.public_key = key;
                body.proof = await C.signB64(S.keys.privateKey, ['tickabo-staff-connect:v1', S.connect.id, S.cfg.staff_id].join('\n'));
            }
            let r;
            try { r = await api('/scanner/connect-requests/current/complete', { method: 'POST', body, device: hasDevice(), timeout: 30000 }); }
            catch (e) { banner('ইন্টারনেট নেই। সংযোগ ফিরলে সেটআপ নিজে থেকেই আবার শুরু হবে।', 'warn'); return; }
            if (handleAuthFailure(r)) return;
            if (r.status === 422) {
                const errors = r.data.errors || {};
                // Approved for another phone: only a new request from this phone helps. Anything else: ask the server what became of it.
                S.connectProblem = errors.public_key || errors.proof ? 'অনুমোদনটা অন্য ফোনের জন্য দেওয়া হয়েছিল।' : null;
                if (!S.connectProblem) {
                    try { const now = await api('/scanner/connect-requests/current'); if (now.ok) await setConnect(now.data.data); } catch (e) { /* the next poll asks again */ }
                }
                return;
            }
            if (!r.ok) return; // 429 / 5xx: the next poll tries again
            await setConnect(null);
            await applyJoin(r.data.data);
        } finally {
            S.working = null;
            render();
            schedulePoll();
        }
    }

    async function cancelConnect() {
        if (S.working || !S.connect) return;
        try {
            const r = await api('/scanner/connect-requests/current', { method: 'DELETE' });
            if (handleAuthFailure(r)) return;
            if (!r.ok) { banner('রিকোয়েস্ট তুলে নেওয়া যায়নি। একটু পরে আবার চেষ্টা করুন।', 'bad'); return; }
        } catch (e) { banner('ইন্টারনেট নেই। রিকোয়েস্ট তুলে নিতে ইন্টারনেট লাগবে।', 'warn'); return; }
        await setConnect(null);
        banner('রিকোয়েস্ট তুলে নেওয়া হয়েছে।', 'good');
        render();
        schedulePoll();
    }

    /** A gate-code join and a finished connect request answer in the same shape. */
    async function applyJoin(d) {
        if (d.device_token) {
            S.cfg.device_id = d.device.id;
            S.cfg.token_tail = d.device_token.slice(-4);
            S.cfg.revoked = false;
            S.deviceToken = d.device_token;
            await saveSecret('deviceToken', d.device_token);
            $('deviceId').value = d.device.id;
        }
        if (d.event.id !== S.cfg.event_id || d.gate.id !== S.cfg.gate_id) S.cfg.active_snapshot_id = null;
        S.cfg.event_id = d.event.id; S.cfg.gate_id = d.gate.id;
        S.cfg.event_title = d.event.title; S.cfg.gate_name = d.gate.name;
        S.cfg.removed = false;
        $('eventId').value = d.event.id; $('gateId').value = d.gate.id;
        await saveCfg();
        await loadActiveSnapshot();
        const snapOk = d.snapshot ? await storeSnapshot(d.snapshot, true) : false;
        await loadAssignments();
        render();
        const note = snapOk ? ' অনলাইন ও অফলাইন, দুইভাবেই স্ক্যান করা যাবে।'
            : (d.event.status !== 'published' ? ' ইভেন্টটা এখনো প্রকাশিত হয়নি; প্রকাশিত হলে স্ক্যান চালু হবে।' : ' এখন শুধু অনলাইনে স্ক্যান হবে।');
        banner(d.event.title + ' · ' + d.gate.name + '-এ যুক্ত হয়েছেন।' + note, 'good', false);
        if (snapOk) show('scan');
    }

    /** The server refused a scan or a ticket list because this phone has no assignment: check the list, it knows why. */
    function scopeRefused(reason) {
        if (/^no_assignment_for_/.test(reason || '')) loadAssignments();
    }

    // ------------------------------------------------------------------ setup actions
    function ready(needScope) {
        if (!S.token) { banner('আগে সাইন ইন করুন (সেটআপ ট্যাব)।', 'warn'); return false; }
        if (!hasDevice()) { banner('আগে সেটআপ ট্যাবে কানেক্ট হন।', 'warn'); return false; }
        if (needScope && !hasScope()) { banner('আগে ইভেন্ট আর গেট ঠিক করুন (সেটআপ ট্যাব)।', 'warn'); return false; }
        return true;
    }
    async function login(ev) {
        ev.preventDefault();
        const email = $('loginEmail').value.trim();
        const password = $('loginPassword').value;
        $('loginPassword').value = '';
        try {
            S.token = null;
            const r = await api('/auth/login', { method: 'POST', body: { email, password, portal: 'scanner', token_name: 'scanner' } });
            if (r.status !== 200) return banner(r.status === 429 ? 'অনেকবার চেষ্টা হয়েছে। এক মিনিট অপেক্ষা করুন।' : 'সাইন ইন হয়নি। ইমেইল আর পাসওয়ার্ড মিলিয়ে দেখুন।', 'bad');
            S.token = r.data.token;
            const me = await api('/auth/me');
            if (!me.ok) { S.token = null; return banner('আপনার প্রোফাইল আনা যায়নি। আবার চেষ্টা করুন।', 'bad'); }
            if (me.data.data.id !== S.cfg.staff_id) await setConnect(null); // another person on this phone: their own request, not the last one's
            S.cfg.staff_id = me.data.data.id;
            S.cfg.staff_name = me.data.data.name;
            await saveCfg();
            await saveSecret('token', S.token);
            banner(S.cfg.staff_name + ' নামে সাইন ইন হয়েছে।', 'good');
            // OD-050: the app shell loads only now that there is a token; without it the sign-in
            // shell stays, with no scan UI. (Sign-in just worked, so the phone is online.)
            if (await loadAppShell()) await enterApp(Date.now());
            else banner('স্ক্যানারের পাতাটা আনা যায়নি। ইন্টারনেট দেখে আবার চেষ্টা করুন।', 'warn');
        } catch (e) { banner('ইন্টারনেট নেই। সাইন ইন করতে একবার ইন্টারনেট লাগবে।', 'warn'); }
    }
    async function clearToken() {
        S.token = null;
        await saveSecret('token', null);
        S.snap = null; S.snapError = null; // signed out: no snapshot data anywhere, not even the header chip
        clearTimeout(pollTimer);
        await del('kv', 'appShell'); // a signed-out phone keeps no app shell
        // The token is dead: back to the sign-in-only shell, with no scan UI showing. When the
        // shell was never loaded there is no app DOM to re-render; the sign-in shell is already up.
        if (S.appLoaded) location.reload();
    }
    async function logout() {
        const pending = (await all('events')).filter((e) => e.state !== 'done').length;
        if (pending && !confirm(bn(pending) + 'টি স্ক্যান এখনো সিঙ্ক হয়নি। সেগুলো এই ফোনেই থাকবে, কিন্তু সিঙ্ক করতে আবার সাইন ইন লাগবে। তবুও সাইন আউট করবে?')) return;
        try { if (S.token) await api('/auth/logout', { method: 'POST' }); } catch (e) { /* offline */ }
        S.token = null;
        await saveSecret('token', null);
        clearTimeout(pollTimer);
        S.assignments = [];
        await del('kv', 'assignments');
        await del('kv', 'appShell'); // a signed-out phone keeps no app shell
        await setConnect(null);
        S.connectProblem = null;
        document.cookie = 'tickabo_staff_shell=; Path=/scanner; Max-Age=0; SameSite=Lax';
        location.replace('/login?tab=staff&next=/scanner'); // signed out: back to Staff login, no scanner shell
    }
    async function saveDevice(ev) {
        ev.preventDefault();
        const id = $('deviceId').value.trim();
        const token = $('deviceToken').value.trim();
        $('deviceToken').value = '';
        if (!/^[0-9a-f-]{36}$/i.test(id) || token.length < 20) return banner('অ্যাডমিন যেভাবে দিয়েছেন, ঠিক সেভাবে ডিভাইস আইডি আর টোকেন লিখুন।', 'bad');
        const changed = id !== S.cfg.device_id;
        S.cfg.device_id = id;
        S.cfg.token_tail = token.slice(-4);
        if (changed) { S.cfg.revoked = false; S.cfg.active_snapshot_id = null; }
        S.deviceToken = token;
        await saveSecret('deviceToken', token);
        await saveCfg();
        await loadActiveSnapshot();
        banner('ডিভাইস সেভ হয়েছে।', 'good');
        await loadAssignments();
        render();
    }
    /**
     * Task 14 (OD-030): one step. The organizer's gate code approves this person; the server assigns them to the
     * code's event + gate, registers this phone with the public key generated here (or keeps the phone's current
     * device), and returns the signed snapshot. The private key never leaves the phone.
     */
    async function joinGate(ev) {
        ev.preventDefault();
        const code = $('joinCode').value.trim();
        if (!S.token) return banner('আগে সাইন ইন করুন, তারপর গেট কোড লিখুন।', 'warn');
        if (code.replace(/[\s-]/g, '').length !== 10) return banner('গেট কোডে ১০টা অক্ষর ও সংখ্যা থাকে, যেমন 7K3QX-M9PTA।', 'bad');
        const body = { code };
        const key = await publicKeyB64();
        if (key) body.public_key = key;
        // Audit §13 optimistic UI: flip the button to the expected state at once; the join is
        // provisional until the server confirms it — every failure path below rolls it back.
        const joinBtn = $('joinForm').querySelector('button[type="submit"]');
        const joinLabel = joinBtn.textContent;
        joinBtn.disabled = true;
        joinBtn.textContent = 'যুক্ত হচ্ছি…';
        banner('গেটে যুক্ত হচ্ছি…', '', true);
        const rollbackJoin = () => { joinBtn.disabled = false; joinBtn.textContent = joinLabel; };
        let r;
        try {
            r = await api('/scanner/join', { method: 'POST', body, device: hasDevice(), timeout: 30000 });
        } catch (e) { rollbackJoin(); return banner('ইন্টারনেট নেই। গেটে যুক্ত হতে একবার ইন্টারনেট লাগবে।', 'warn'); }
        if (r.status === 401) { rollbackJoin(); handleAuthFailure(r); return; }
        if (r.status === 429) { rollbackJoin(); return banner('অনেকবার চেষ্টা হয়েছে। এক মিনিট পরে আবার চেষ্টা করুন।', 'bad'); }
        if (r.status === 422) {
            const errors = r.data.errors || {};
            let msg;
            if (errors.event_id || errors.gate_id) msg = 'এই গেট কোডটা অন্য ইভেন্ট বা অন্য গেটের।';
            else if (errors.public_key) msg = 'এই ফোনের কি সার্ভার নেয়নি। অ্যাপটা রিলোড করে আবার চেষ্টা করুন।';
            else if (/removed/i.test((errors.code || [])[0] || '')) msg = 'আপনাকে এই গেট থেকে সরানো হয়েছে। আয়োজকের কাছ থেকে নতুন কোড নিন।';
            else msg = 'এই গেট কোড কাজ করছে না। কোডটা মিলিয়ে দেখুন, অথবা আয়োজকের কাছ থেকে নতুন কোড নিন।';
            rollbackJoin();
            return banner(msg, 'bad');
        }
        if (!r.ok) { rollbackJoin(); return banner('গেটে যুক্ত হওয়া যায়নি (' + bn(r.status) + ')।', 'bad'); }
        rollbackJoin();
        $('joinCode').value = '';
        // Joined with a code: a connect request that is still open is no longer needed, so it is withdrawn.
        if (S.connect && (S.connect.status === 'pending' || S.connect.status === 'approved')) {
            try { await api('/scanner/connect-requests/current', { method: 'DELETE' }); } catch (e) { /* it simply runs out */ }
        }
        await setConnect(null);
        S.connectProblem = null;
        await applyJoin(r.data.data);
    }
    async function saveScope(ev) {
        ev.preventDefault();
        await applyScope($('eventId').value.trim(), $('gateId').value.trim());
    }
    /** Shared by manual entry and the assignment picker: save event+gate, then fetch + verify the snapshot. */
    async function applyScope(e, g) {
        const uuid = /^[0-9a-f-]{36}$/i;
        if (!uuid.test(e) || !uuid.test(g)) return banner('ইভেন্ট আইডি আর গেট আইডি আপনার দায়িত্বের আইডি হতে হবে।', 'bad');
        if (e !== S.cfg.event_id || g !== S.cfg.gate_id) { S.cfg.active_snapshot_id = null; S.cfg.event_title = null; S.cfg.gate_name = null; S.cfg.removed = false; }
        S.cfg.event_id = e; S.cfg.gate_id = g;
        await saveCfg();
        await loadActiveSnapshot();
        await loadAssignments();
        render();
        await downloadSnapshot(false);
    }

    // ------------------------------------------------------------------ assignment picker (Task 7)
    /** Brief N item 11: bind this phone to a ready assignment; server answers like a gate-code join. */
    async function claimReadyAssignment(a) {
        if (S.claiming) return;
        S.claiming = true;
        try {
            const body = { device_name: deviceLabel() };
            const key = await publicKeyB64();
            if (key) body.public_key = key;
            const r = await api('/scanner/assignments/' + a.assignment_id + '/claim-device', { method: 'POST', body, timeout: 30000 });
            if (r.ok) { await applyJoin(r.data.data); return; }
            banner('এই ফোনটা গেটের সাথে কানেক্ট করা যায়নি। আয়োজকের সাথে কথা বলুন।', 'warn');
        } catch (e) { banner('ইন্টারনেট নেই। কানেক্ট করতে একবার ইন্টারনেট লাগবে।', 'warn'); }
        finally { S.claiming = false; }
    }
    async function loadAssignments() {
        if (!S.token) { S.assignments = []; renderAssignments(); return; }
        try {
            const r = await api('/scanner/assignments');
            if (r.ok) {
                S.assignments = r.data.data || [];
                await kvSet('assignments', { staff_id: S.cfg.staff_id, list: S.assignments });
                noteAssigned();
                await saveCfg();
                // Brief N item 11: a ready-made assignment (organizer-created / accepted) has no
                // device yet — bind this phone automatically on first sign-in.
                const ready = S.assignments.find((a) => !a.device);
                if (ready && !hasDevice() && !S.claiming) { claimReadyAssignment(ready); return; }
            } else if (handleAuthFailure(r)) {
                return;
            }
        } catch (e) {
            const cached = await kvGet('assignments'); // offline: last list for this staff member
            S.assignments = cached && cached.staff_id === S.cfg.staff_id ? cached.list : [];
        }
        renderAssignments();
        renderWizard();
        syncNotice(false);
    }
    /**
     * The server's list is the truth about who may scan where. Called only with a list that just came from the
     * server: when this phone's event + gate is not on it, the organizer or an admin removed the person (or the
     * event is over), and the guide says so instead of letting them find out at the gate.
     */
    function noteAssigned() {
        if (!S.cfg.device_id || !hasScope()) return;
        const mine = S.assignments.find((a) => a.device && a.device.id === S.cfg.device_id && a.event.id === S.cfg.event_id && a.gate.id === S.cfg.gate_id);
        if (mine) { S.cfg.event_title = mine.event.title; S.cfg.gate_name = mine.gate.name; }
        S.cfg.removed = !mine;
    }
    function renderAssignments() {
        if (!S.appLoaded) return; // the assignment picker lives in the app UI, not in the login shell
        const sel = $('assignmentSelect');
        const hint = $('assignmentHint');
        sel.textContent = '';
        const first = document.createElement('option');
        first.value = '';
        if (!S.token) {
            first.textContent = 'দায়িত্ব দেখতে আগে সাইন ইন করুন';
            sel.appendChild(first);
            sel.disabled = true;
            hint.textContent = '';
            return;
        }
        if (!S.assignments.length) {
            first.textContent = 'কোনো দায়িত্ব নেই';
            sel.appendChild(first);
            sel.disabled = true;
            hint.textContent = 'এখনো কোনো দায়িত্ব নেই। উপরের কানেক্ট বোতামে চাপ দিন, অথবা আয়োজকের কাছ থেকে গেট কোড নিন।';
            return;
        }
        sel.disabled = false;
        first.textContent = 'ইভেন্ট আর গেট বেছে নিন…';
        sel.appendChild(first);
        const groups = new Map();
        for (const a of S.assignments) {
            if (!groups.has(a.event.id)) {
                const g = document.createElement('optgroup');
                g.label = a.event.title + ' · ' + a.event.code + (a.event.starts_at ? ' · ' + fmtTime(a.event.starts_at) : '') + (a.event.status !== 'published' ? ' (প্রকাশিত নয়)' : '');
                groups.set(a.event.id, g);
                sel.appendChild(g);
            }
            const o = document.createElement('option');
            o.value = a.assignment_id;
            const thisPhone = S.cfg.device_id && a.device && a.device.id === S.cfg.device_id;
            o.textContent = a.gate.name + ' · ' + (a.device ? a.device.name : 'এই ফোনে কানেক্ট হবে') + (thisPhone ? ' (এই ফোন)' : '') + (a.device && a.device.status !== 'approved' ? ' · ডিভাইস অনুমোদিত নয়' : '');
            o.selected = a.event.id === S.cfg.event_id && a.gate.id === S.cfg.gate_id && (!S.cfg.device_id || thisPhone);
            groups.get(a.event.id).appendChild(o);
        }
        hint.textContent = bn(S.assignments.length) + 'টি দায়িত্ব। একটা বেছে নিলে সেটা সেভ হবে আর টিকিট লিস্ট নেমে যাবে।';
    }
    async function pickAssignment() {
        const a = S.assignments.find((x) => x.assignment_id === $('assignmentSelect').value);
        if (!a) return;
        $('eventId').value = a.event.id;
        $('gateId').value = a.gate.id;
        if (!a.device) { claimReadyAssignment(a); return; }
        if (S.cfg.device_id && a.device.id !== S.cfg.device_id) {
            banner('এই দায়িত্ব “' + a.device.name + '” ডিভাইসের, এই ফোনে সেভ করা ডিভাইসের নয়। দুটো না মিললে স্ক্যান হবে না।', 'warn', true);
        }
        await applyScope(a.event.id, a.gate.id);
        renderAssignments();
    }

    // ------------------------------------------------------------------ rendering
    function verdict(cls, word, detail, mode) {
        const box = $('verdict');
        box.className = 'verdict ' + cls;
        $('verdictWord').textContent = word;
        $('verdictDetail').textContent = detail || '';
        $('verdictMode').textContent = mode || '';
        if (navigator.vibrate) navigator.vibrate(cls === 'good' ? 120 : [80, 60, 80, 60, 200]);
    }
    let bannerTimer = null;
    function banner(text, kind, sticky) {
        const b = $('banner');
        b.textContent = text;
        b.className = 'banner ' + (kind || '');
        b.hidden = false;
        clearTimeout(bannerTimer);
        if (!sticky) bannerTimer = setTimeout(() => { if (!S.cfg.revoked) b.hidden = true; }, 7000);
    }
    function setReachable(v) {
        S.reachable = v;
        renderChips();
    }
    function fmtTime(iso) {
        const d = new Date(iso);
        if (isNaN(d)) return '';
        const opts = { hour: 'numeric', minute: '2-digit', day: 'numeric', month: 'short' };
        try { return d.toLocaleString('bn-BD', opts); } catch (e) { return d.toLocaleString([], opts); }
    }
    function reasonText(code) {
        return ({
            no_assignment_for_gate: 'এই ফোন থেকে এই গেটে আপনার দায়িত্ব নেই।',
            no_assignment_for_event: 'এই ফোন থেকে এই ইভেন্টে আপনার দায়িত্ব চালু নেই (শিফট শুরু হয়নি, অথবা আপনাকে সরানো হয়েছে)।',
            gate_not_in_event: 'এই গেট এই ইভেন্টের নয়।',
            gate_closed: 'এই গেট বন্ধ।',
            event_not_published: 'ইভেন্টটা এখনো প্রকাশিত হয়নি।',
            device_not_approved: 'এই ডিভাইস অনুমোদিত নয়।',
            device_not_for_organizer: 'এই ডিভাইস অন্য আয়োজকের।',
            missing_permission: 'আপনার অ্যাকাউন্ট দিয়ে টিকিট যাচাই করা যায় না।',
            staff_inactive: 'আপনার অ্যাকাউন্ট চালু নেই।',
            unknown_credential: 'অচেনা বা বদলে ফেলা QR কোড।',
            malformed_credential: 'এটা Tickabo টিকিটের QR নয়।',
            ticket_for_other_event: 'টিকিটটা অন্য ইভেন্টের।',
            already_consumed: 'টিকিটটা আগেই ব্যবহার হয়েছে।',
            ticket_refunded: 'টিকিটটা রিফান্ড করা হয়েছে।',
            ticket_cancelled: 'টিকিটটা বাতিল করা হয়েছে।',
            ticket_revoked: 'টিকিটটা বাতিল করা হয়েছে।',
            bad_device_signature: 'ডিভাইসের সাইন সার্ভার নেয়নি।',
            snapshot_invalid: 'সার্ভার টিকিট লিস্টটা নেয়নি।',
            snapshot_scope_mismatch: 'টিকিট লিস্ট এই ইভেন্ট বা গেটের সাথে মেলেনি।',
            snapshot_expired_at_scan_time: 'স্ক্যানটা টিকিট লিস্টের ২৪ ঘণ্টার মেয়াদের বাইরে হয়েছে।',
            out_of_scope: 'তখন আপনার দায়িত্ব চালু ছিল না।',
            device_sequence_reused: 'একই ক্রমিক নম্বর আবার এসেছে।',
            duplicate_entry_conflict: 'টিকিটটা আগেই অন্য জায়গায় ঢুকেছে (ডুপ্লিকেট এন্ট্রি)।',
            device_revoked: 'ডিভাইসটা বাতিল করা হয়েছে।',
            event_ended: 'ইভেন্ট শেষ হয়ে গেছে। এই টিকিটে আর ঢোকা যাবে না।',
            offline_local_event_ended: 'টিকিটটা স্ক্যানের সময় ইভেন্ট শেষ হয়ে গিয়েছিল।',
            offline_accepted_after_cutoff: 'ইভেন্ট শেষের পরে অফলাইনে ঢুকতে দেওয়া হয়েছিল; সার্ভার এটা গোনেনি।',
        })[code] || (code ? String(code).replace(/_/g, ' ') : '');
    }

    function renderChips() {
        const net = $('net');
        const online = navigator.onLine && S.reachable;
        net.textContent = online ? 'অনলাইন' : 'অফলাইন';
        net.className = 'chip ' + (online ? 'ok' : 'warn');
        const chip = $('snapChip');
        const problem = snapshotProblem();
        if (!problem && S.snap) {
            const ms = Date.parse(S.snap.data.expires_at) - Date.now();
            const h = Math.floor(ms / 3600000), m = Math.floor((ms % 3600000) / 60000);
            chip.textContent = 'লিস্ট ' + bn(h) + 'ঘ ' + bn(m) + 'মি';
            chip.className = 'chip ' + (ms < 2 * 3600000 ? 'warn' : 'ok');
        } else {
            chip.textContent = S.cfg.revoked ? 'ডিভাইস বাতিল' : (S.snap ? 'লিস্টের মেয়াদ শেষ' : 'লিস্ট নেই');
            chip.className = 'chip bad';
        }
    }
    async function renderCounts() {
        const events = await all('events');
        const pending = events.filter((e) => e.state !== 'done').length;
        const attention = events.filter((e) => e.state === 'done' && !e.acknowledged).length;
        const batchErrors = (await all('batches')).filter((b) => b.state === 'error').length;
        S.queuedCount = pending;
        $('queueChip').textContent = (S.syncing ? 'সিঙ্ক হচ্ছে… ' : 'বাকি ') + bn(pending);
        renderAutoSyncStatus();
        $('queueChip').className = 'chip ' + (pending ? 'warn' : 'ok');
        const badge = $('tabBadge');
        badge.hidden = !(pending || attention || batchErrors);
        badge.textContent = bn(pending + attention + batchErrors);
    }
    async function renderQueue() {
        const events = (await all('events')).sort((a, b) => b.device_sequence - a.device_sequence);
        const batches = await all('batches');
        const pending = events.filter((e) => e.state !== 'done');
        const attention = events.filter((e) => e.state === 'done' && !e.acknowledged);
        const synced = events.filter((e) => e.state === 'done').length;
        $('queueSummary').textContent = bn(pending.length) + 'টি অপেক্ষায় · ' + bn(attention.length) + 'টিতে নজর দরকার · ' + bn(synced) + 'টি সিঙ্ক হয়েছে';
        const al = $('attentionList');
        al.textContent = '';
        for (const b of batches.filter((x) => x.state === 'error')) {
            al.appendChild(item(bn(b.event_ids.length) + 'টি স্ক্যানের ব্যাচ', b.error + ' “এখনই সিঙ্ক” চাপলে একই আইডি দিয়ে আবার পাঠানো হবে।', 'bad'));
        }
        for (const e of attention) {
            const li = item((e.ticket_code || 'অচেনা টিকিট') + ' · ' + (OUTCOME[e.outcome] || e.outcome), 'ফোনে: ' + (LOCAL_RESULT[e.local_result] || e.local_result) + (e.reason ? ' · ' + reasonText(e.reason) : '') + ' · ' + fmtTime(e.device_occurred_at), e.outcome === 'conflict' ? 'used' : 'bad');
            const btn = document.createElement('button');
            btn.className = 'btn small';
            btn.textContent = 'দেখেছি';
            btn.addEventListener('click', () => acknowledge(e.client_event_id));
            li.appendChild(btn);
            al.appendChild(li);
        }
        if (!al.children.length) al.appendChild(item('নজর দেওয়ার মতো কিছু নেই', '', 'ok'));
        const pl = $('pendingList');
        pl.textContent = '';
        for (const e of pending.slice(0, 200)) {
            pl.appendChild(item((e.ticket_code || 'অচেনা টিকিট') + ' · ' + (LOCAL_RESULT[e.local_result] || e.local_result), fmtTime(e.device_occurred_at) + (e.batch_id ? ' · পাঠানো হচ্ছে' : ''), e.local_result === 'accepted' ? 'good' : 'used'));
        }
        if (!pl.children.length) pl.appendChild(item('সিঙ্কের অপেক্ষায় কিছু নেই', '', 'ok'));
    }
    function item(title, sub, cls) {
        const li = document.createElement('li');
        li.className = 'item ' + (cls || '');
        const t = document.createElement('div'); t.className = 'item-title'; t.textContent = title;
        const s = document.createElement('div'); s.className = 'item-sub'; s.textContent = sub;
        li.append(t, s);
        return li;
    }
    async function renderRecent() {
        const list = $('recentList');
        if (navigator.onLine && S.token && S.deviceToken && S.cfg.event_id) {
            try {
                const r = await api('/scanner/events/' + encodeURIComponent(S.cfg.event_id) + '/scans?per_page=50', { device: true });
                if (r.ok) {
                    list.textContent = '';
                    $('recentSource').textContent = 'এই ইভেন্টের সব স্ক্যান (সার্ভার থেকে)।';
                    for (const x of r.data.data) {
                        list.appendChild(item(resultWord(x.result) + ' · ' + (x.ticket_code || 'অচেনা টিকিট'), fmtTime(x.scanned_at) + ' · ' + x.gate.name + ' · ' + x.staff.name + ' · ' + x.device.name + ' · ' + (x.mode === 'offline' ? MODE.offline : MODE.online), resultClass(x.result)));
                    }
                    if (!list.children.length) list.appendChild(item('এখনো কোনো স্ক্যান হয়নি', '', 'ok'));
                    return;
                }
                if (handleAuthFailure(r)) return;
            } catch (e) { /* offline */ }
        }
        $('recentSource').textContent = 'অফলাইন: আজ এই ফোনে যে স্ক্যানগুলো হয়েছে।';
        const today = new Date().toDateString();
        const rows = (await all('history')).filter((h) => new Date(h.at).toDateString() === today).reverse();
        list.textContent = '';
        for (const h of rows) list.appendChild(item(resultWord(h.result) + ' · ' + (h.ticket_code || 'অচেনা টিকিট'), fmtTime(h.at) + ' · ' + (h.mode === 'offline' ? MODE.offline : MODE.online), resultClass(h.result)));
        if (!list.children.length) list.appendChild(item('আজ এই ফোনে কোনো স্ক্যান হয়নি', '', 'ok'));
    }
    const resultWord = (r) => ({ valid: WORD.admit, already_used: WORD.used, event_ended: WORD.ended })[r] || WORD.invalid;
    const resultClass = (r) => ({ valid: 'good', already_used: 'used' })[r] || 'bad';
    async function addHistory(h) {
        h.at = new Date().toISOString();
        h.gate_id = S.cfg.gate_id;
        await tx(['history'], 'readwrite', async (t) => {
            const store = t.objectStore('history');
            store.add(h);
            const count = await req2p(store.count());
            if (count > 1000) {
                const keys = await req2p(store.getAllKeys(null, count - 1000));
                keys.forEach((k) => store.delete(k));
            }
        });
    }
    /** The optional controls under "More options". */
    function renderSetup() {
        // Settings, read-only: this phone, and the event + gate it is assigned to.
        const info = $('deviceInfo');
        if (info) {
            info.textContent = hasDevice()
                ? deviceLabel() + ' · ডিভাইস ' + S.cfg.device_id + (S.deviceToken ? ' · টোকেন …' + (S.cfg.token_tail || '????') : ' · টোকেন সেভ করা নেই')
                : 'এখনো কোনো ডিভাইস সেট হয়নি। কানেক্ট হন বা গেট কোড দিন।';
            info.className = 'card ' + (hasDevice() ? 'ok' : 'warn');
        }
        const summary = $('assignmentSummary');
        if (summary) {
            summary.textContent = hasScope()
                ? scopeLine()
                : 'এখনো কোনো দায়িত্ব বেছে নেওয়া হয়নি। উপরের কানেক্ট বোতামে চাপ দিন, অথবা আয়োজকের কাছ থেকে গেট কোড নিন।';
            summary.className = 'card ' + (hasScope() ? 'ok' : 'warn');
        }
        if (S.cfg.device_id && !$('deviceId').value) $('deviceId').value = S.cfg.device_id;
        $('deviceTokenHint').textContent = S.deviceToken ? 'সেভ করা টোকেনের শেষ চার অক্ষর: …' + (S.cfg.token_tail || '????') + '। বদলাতে চাইলে তবেই নতুন টোকেন লিখুন।' : 'কোনো ডিভাইস টোকেন সেভ করা নেই।';
        if (S.cfg.event_id && !$('eventId').value) $('eventId').value = S.cfg.event_id;
        if (S.cfg.gate_id && !$('gateId').value) $('gateId').value = S.cfg.gate_id;
        const box = $('snapBox');
        const problem = snapshotProblem();
        box.textContent = S.snap && !problem
            ? 'যাচাই করা টিকিট লিস্ট: ' + bn(S.snap.data.tickets.length) + 'টি টিকিট · ' + fmtTime(S.snap.data.expires_at) + ' পর্যন্ত চলবে'
            : 'অফলাইন স্ক্যান এখন হবে না: ' + (problem || 'টিকিট লিস্ট নেই');
        box.className = 'card ' + (S.snap && !problem ? 'ok' : 'warn');
    }
    function render() {
        if (!S.appLoaded) return; // nothing to render until the app UI is injected
        renderChips();
        renderCounts();
        renderSetup();
        renderWizard();
        syncNotice(false);
        if (!$('view-queue').hidden) renderQueue();
    }
    function show(view) {
        if (!S.appLoaded) return; // no tabs exist in the login shell; nothing to switch to
        document.querySelectorAll('.view').forEach((v) => { v.hidden = v.id !== 'view-' + view; });
        document.querySelectorAll('.tab').forEach((t) => t.classList.toggle('active', t.dataset.view === view));
        if (view === 'queue') renderQueue();
        if (view === 'recent') renderRecent();
        if (view === 'setup') { renderSetup(); renderWizard(); if (S.opened) { loadAssignments(); pollConnect(); } }
        if (view !== 'scan' && looping) stopCamera();
    }

    // ------------------------------------------------------------------ OD-050: the signed-in app shell
    /**
     * The full app shell (GET /scanner/app) is rendered only for a signed-in account. The bearer token
     * travels in a header, never in a URL; the request asks for JSON on failure so a guest gets a real
     * 401 instead of a redirect to the homepage. The shell itself holds no secrets and no data, so the
     * phone keeps a copy (for the same page version) to open the app offline; signing out deletes it.
     * A response that is not the shell (a redirect landing page, a stale cache) is never injected.
     */
    async function loadAppShell() {
        try {
            const res = await fetch('/scanner/app', {
                method: 'GET',
                headers: { Accept: 'application/json, text/html', 'X-Requested-With': 'XMLHttpRequest', Authorization: 'Bearer ' + S.token },
                credentials: 'omit', cache: 'no-store', referrerPolicy: 'no-referrer',
            });
            if (res.status === 401 || res.status === 403) { await clearToken(); return false; }
            if (!res.ok) return false;
            const html = await res.text();
            if (!html.includes('id="view-scan"')) return false;
            await kvSet('appShell', { version: CFG.version, html });
            return showAppShell(html);
        } catch (e) {
            // Offline: the last shell this phone loaded, for the same page version, so a signed-in staff
            // member can still scan offline. A version change needs one online load.
            const cached = await kvGet('appShell');
            if (cached && cached.version === CFG.version && cached.html && cached.html.includes('id="view-scan"')) return showAppShell(cached.html);
            return false;
        }
    }
    function showAppShell(html) {
        const shell = $('loginShell');
        if (shell) shell.hidden = true; // the sign-in form leaves with the shell; the app has no sign-in form
        $('appRoot').innerHTML = html;
        $('appRoot').hidden = false;
        S.appLoaded = true;
        return true;
    }
    /** The sign-in form in the sign-in-only shell (bound once at boot). */
    function bindLogin() {
        $('loginForm').addEventListener('submit', login);
    }

    // ------------------------------------------------------------------ boot
    async function boot() {
        const started = Date.now();
        if (!window.isSecureContext || !window.indexedDB || !crypto.subtle) {
            $('splash').hidden = true; // Brief K: never leave the opening card over the reason it cannot start
            banner('এই পেজটা নতুন কোনো ব্রাউজারে HTTPS দিয়ে খুলতে হবে।', 'bad', true);
            return;
        }
        S.cfg = (await kvGet('config')) || {};
        S.token = await loadSecret('token');
        S.deviceToken = await loadSecret('deviceToken');
        S.ed25519 = await C.ed25519Supported();
        if (S.ed25519) {
            S.keys = await kvGet('deviceKeys');
            if (!S.keys) { S.keys = await C.generateDeviceKeys(); await kvSet('deviceKeys', S.keys); }
        }
        for (const u of await all('used')) S.used.add(u.h);
        await loadActiveSnapshot();
        // What was known when the app was last open, so the guide is right at once (and offline).
        const lastList = await kvGet('assignments');
        S.assignments = lastList && lastList.staff_id === S.cfg.staff_id ? lastList.list : [];
        const lastConnect = await kvGet('connect');
        S.connect = lastConnect && lastConnect.staff_id === S.cfg.staff_id ? lastConnect.request : null;

        // Organizer staff link: /scanner?event=<id>[&gate=<id>]. The event id tells the server which organizer this
        // person's connect request is for; both ids also prefill the manual fields once the shell loads
        // (ids are not secrets).
        const q = new URLSearchParams(location.search);
        if (q.get('event')) S.pendingEventId = q.get('event');
        if (q.get('gate')) S.pendingGateId = q.get('gate');
        if (UUID.test(q.get('event') || '')) await kvSet('connectHint', { event: q.get('event'), at: Date.now() });
        if (q.has('event') || q.has('gate')) history.replaceState(null, '', '/scanner');

        // Brief M: a Staff-tab sign-in on /login lands here directly — adopt that stored
        // staff sign-in (tickabo-session, same origin) as the scanner token, once.
        if (!S.token) {
            try {
                const staffToken = await new Promise((resolve) => {
                    const r = indexedDB.open('tickabo-session', 1);
                    r.onerror = () => resolve(null);
                    r.onsuccess = () => {
                        const d = r.result;
                        if (!d.objectStoreNames.contains('kv')) return resolve(null);
                        const store = d.transaction(['kv'], 'readonly').objectStore('kv');
                        const get = (k) => new Promise((res) => { const q = store.get(k); q.onsuccess = () => res((q.result || {}).v); q.onerror = () => res(null); });
                        Promise.all([get('token:staff'), get('key')]).then(async ([box, key]) => {
                            if (!box || (box.exp && !(Date.parse(box.exp) > Date.now()))) return resolve(null);
                            if (typeof box.plain === 'string') return resolve(box.plain);
                            try { resolve(new TextDecoder().decode(await crypto.subtle.decrypt({ name: 'AES-GCM', iv: box.iv }, key, box.ct))); }
                            catch (e) { resolve(null); }
                        });
                    };
                });
                if (staffToken) { S.token = staffToken; await saveSecret('token', staffToken); }
            } catch (e) { /* fall through to the Staff-tab redirect below */ }
        }
        // Brief M: no completed staff sign-in -> the login page Staff tab. No scanner UI
        // or data before staff auth (an organizer staff link with ?event= keeps the
        // connect-request onboarding shell instead).
        if (S.token) document.cookie = 'tickabo_staff_shell=1; Path=/scanner; Max-Age=2592000; SameSite=Lax';
        if (!S.token && navigator.onLine && !S.pendingEventId) {
            location.replace('/login?tab=staff&next=/scanner');
            return;
        }
        bindLogin();
        if ('serviceWorker' in navigator) navigator.serviceWorker.register('/scanner/sw.js', { scope: '/scanner' }).catch(() => {});

        // OD-050: no stored token, or the shell could not be fetched and none is cached: the visitor
        // stays on the sign-in-only shell — no scan view, no tabs, no setup steps.
        if (S.token) {
            const ok = await loadAppShell();
            if (!ok && !navigator.onLine) banner('অফলাইনে আছেন। স্ক্যান করতে আগে একবার অনলাইনে সাইন ইন করুন।', 'warn');
        }
        if (!S.appLoaded) {
            renderLoginShell(); // the sign-in shell shows where setup stands, even before sign-in
            $('splash').hidden = true; // Brief K: the sign-in form is ready — do not hold it behind the card
            return;
        }
        await enterApp(started);
    }
    /** Everything the old boot did once the app shell is in the page. */
    async function enterApp(started) {
        if (S.ed25519) $('pubKey').textContent = await C.exportPublicKeyB64(S.keys.publicKey);
        else $('pubKey').textContent = 'পাওয়া যাচ্ছে না: এই ব্রাউজার Ed25519 কি বানাতে পারে না। অনলাইনে স্ক্যান চলবে, অফলাইনে চলবে না।';
        if (S.pendingEventId) $('eventId').value = S.pendingEventId;
        if (S.pendingGateId) $('gateId').value = S.pendingGateId;

        bind();
        render();
        renderAssignments();
        if (S.cfg.revoked) lockRevoked();
        if (setupState().light !== 'green') show('setup');
        if (!S.ed25519) banner('এই ব্রাউজারে অফলাইন স্ক্যান বন্ধ (Ed25519 নেই)। অনলাইনে স্ক্যান চলবে।', 'warn', true);
        else if (!CFG.snapshotKey) banner('সার্ভারে টিকিট লিস্টের সাইনিং কি সেট করা নেই। অফলাইন স্ক্যান বন্ধ।', 'warn', true);

        // The first answers from the server, but never longer than the opening card stays up.
        // Brief K: `fresh` was never defined, so enterApp threw a ReferenceError here on every sign-in and
        // every signed-in reload — the splash never hid from script, S.opened stayed false and the first
        // sync/snapshot refresh below never ran (a fresh login even reported "no internet"). It is the
        // assignments + connect-request reads; both settle on their own and neither may block the app.
        const fresh = Promise.allSettled([loadAssignments(), pollConnect()]);
        await Promise.race([fresh, sleep(Math.max(0, SPLASH_MS - (Date.now() - started)))]);
        $('splash').hidden = true;
        S.opened = true;
        syncNotice(true); // first thing after the opening card: where the setup is stuck, and what comes next

        if (S.appLoaded) {
            S.autoSyncLastOkAt = Number(await kvGet('autoSyncLastOkAt')) || 0;
            startAutoSync(); // Brief O: sync + ticket-list refresh now, then every 1 minute
        }
    }
    let installEvent = null;
    let windowBound = false;
    /** App listeners: bound fresh after every injection (the elements are new each time). The window
        listeners are bound once — they survive sign-out, so each checks the token / app state itself. */
    function bind() {
        document.querySelectorAll('.tab').forEach((t) => t.addEventListener('click', () => show(t.dataset.view)));
        $('camBtn').addEventListener('click', () => (looping ? stopCamera() : startCamera()));
        $('manualForm').addEventListener('submit', (ev) => {
            ev.preventDefault();
            const v = $('manualInput').value;
            $('manualInput').value = '';
            busyUntil = 0;
            handleCode(v, 'manual');
        });
        $('syncBtn').addEventListener('click', () => runRefreshSync(true));
        $('refreshListBtn').addEventListener('click', () => runRefreshSync(true));
        $('syncNowBtn').addEventListener('click', () => runRefreshSync(true));
        $('recentBtn').addEventListener('click', renderRecent);
        $('logoutBtn').addEventListener('click', logout);
        $('connectBtn').addEventListener('click', sendConnect);
        $('reconnectBtn').addEventListener('click', sendConnect);
        $('connectCancelBtn').addEventListener('click', cancelConnect);
        $('goScanBtn').addEventListener('click', () => show('scan'));
        $('noticeClose').addEventListener('click', hideNotice);
        $('noticeOpen').addEventListener('click', () => { hideNotice(); show('setup'); });
        $('joinForm').addEventListener('submit', joinGate);
        $('deviceForm').addEventListener('submit', saveDevice);
        $('scopeForm').addEventListener('submit', saveScope);
        $('assignmentSelect').addEventListener('change', pickAssignment);
        $('snapBtn').addEventListener('click', () => runRefreshSync(true));
        // Portal QA #3: the scan page's own Load Ticket button — same snapshot download as
        // the Setup refresh button, so the gate can load the offline tickets from the scan page.
        $('loadTicketsBtn').addEventListener('click', () => runRefreshSync(true));
        $('copyKey').addEventListener('click', () => { if (navigator.clipboard) navigator.clipboard.writeText($('pubKey').textContent).then(() => banner('পাবলিক কি কপি হয়েছে।', 'good')); });
        $('installBtn').addEventListener('click', async () => { if (installEvent) { installEvent.prompt(); installEvent = null; $('installBtn').hidden = true; } });
        if (windowBound) return;
        windowBound = true;
        window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); installEvent = e; if ($('installBtn')) $('installBtn').hidden = false; });
        window.addEventListener('online', () => { setReachable(true); tickAutoSync(); pollConnect(); });
        window.addEventListener('offline', () => setReachable(false));
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState !== 'visible') return;
            render();
            tickAutoSync();
            if (S.opened && S.token) { loadAssignments(); pollConnect(); }
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        boot().catch(() => { $('splash').hidden = true; banner('স্ক্যানার চালু হয়নি। পেজটা রিলোড করুন।', 'bad', true); });
    });
})();
