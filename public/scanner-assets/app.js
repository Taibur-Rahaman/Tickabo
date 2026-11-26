/* Tickabo gate scanner PWA (Task 6). Vanilla JS, no build step.
 * Storage: IndexedDB only (Web Storage is never used). Nothing sensitive in URLs or the console.
 *  - device Ed25519 keypair (private key non-extractable)
 *  - staff bearer token + device token, AES-GCM encrypted with a non-extractable key (needed to sync later)
 *  - verified snapshots, locally-used hashes, the signed offline event queue, sync batches, recent-scan history
 *    (history holds ticket code/type/verdict/time only: never a credential or hash)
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
        cfg: {},            // { staff_id, staff_name, device_id, event_id, gate_id, active_snapshot_id, revoked, token_tail }
        token: null,        // staff bearer token (memory + encrypted at rest)
        deviceToken: null,  // device token (memory + encrypted at rest)
        keys: null,         // { publicKey, privateKey }
        ed25519: false,
        snap: null,         // { record, data, byHash: Map, byCode: Map }
        snapError: null,
        used: new Set(),
        reachable: navigator.onLine,
        syncing: false,
        assignments: [],    // the signed-in staff member's own assignments (no secrets; cached for offline display)
    };
    const saveCfg = () => kvSet('config', S.cfg);

    // ------------------------------------------------------------------ API
    async function api(path, opts) {
        opts = opts || {};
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
        if (r.status === 403 && r.data.device_status) { banner('Device is ' + r.data.device_status + '. Ask an admin to approve it.', 'warn'); return true; }
        if (r.status === 401 && /device/i.test(r.data.message || '')) { banner('Device ID or token is wrong. Re-enter them in Setup.', 'bad'); return true; }
        if (r.status === 401) { banner('Staff sign-in expired. Sign in again in Setup (offline scans are kept).', 'warn'); clearToken(); return true; }
        if (r.status === 403 && r.data.message === 'Account is not active.') { banner('Your staff account is not active.', 'bad'); clearToken(); return true; }
        return false;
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
            S.snapError = e.message;
        }
    }
    function expectation() {
        return { pinnedKey: CFG.snapshotKey, deviceId: S.cfg.device_id, eventId: S.cfg.event_id, gateId: S.cfg.gate_id, maxHours: CFG.maxHours, now: Date.now() };
    }
    function snapshotProblem() {
        if (S.cfg.revoked) return 'Device revoked.';
        if (!S.ed25519) return 'This browser cannot do Ed25519, so offline scanning is disabled.';
        if (!S.snap) return S.snapError || 'No verified snapshot downloaded.';
        const p = C.snapshotProblem(S.snap.data, Date.now(), CFG.maxHours);
        return p ? C.problemText(p) : null;
    }
    async function downloadSnapshot(quiet) {
        if (!ready(true)) return false;
        let r;
        try {
            r = await api('/scanner/snapshot?event_id=' + encodeURIComponent(S.cfg.event_id) + '&gate_id=' + encodeURIComponent(S.cfg.gate_id), { device: true, timeout: 30000 });
        } catch (e) { if (!quiet) banner('No connection. Snapshot not downloaded.', 'warn'); return false; }
        if (handleAuthFailure(r)) return false;
        if (r.status === 403) { banner('Not allowed: ' + reasonText(r.data.reason), 'bad'); return false; }
        if (!r.ok) { banner('Snapshot download failed (' + r.status + ').', 'bad'); return false; }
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
            if (!quiet) banner('Snapshot verified: ' + data.tickets.length + ' tickets, valid until ' + fmtTime(data.expires_at) + '.', 'good');
            await pruneSnapshots();
            render();
            return true;
        } catch (e) {
            banner(e.message || 'Snapshot rejected.', 'bad');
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
        try {
            if (S.cfg.revoked) return lockRevoked();
            if (/^TK-[A-Z0-9]{10}$/i.test(raw)) return await lookup(raw.toUpperCase());
            if (!S.cfg.event_id || !S.cfg.gate_id || !S.cfg.device_id) return verdict('warn', 'SETUP NEEDED', 'Finish Setup before scanning', '');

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
                        return verdict('bad', 'STOPPED', 'See the message above', '');
                    } else if (r.status === 403) {
                        return verdict('bad', 'NOT ALLOWED', reasonText(r.data.reason), 'ONLINE');
                    } else if (r.status === 429) {
                        return verdict('warn', 'SLOW DOWN', 'Too many scans per minute. Try again.', '');
                    } else if (r.status < 500) {
                        return verdict('bad', 'ERROR', 'Server refused the scan (' + r.status + ')', 'ONLINE');
                    } // 5xx: fall back to offline
                }
            }
            return await offlineScan(hash);
        } finally {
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
            first = 'First entry ' + fmtTime(f.scanned_at) + ' at ' + (f.gate && f.gate.name || 'another gate');
        }
        const map = { valid: ['good', 'ADMIT'], already_used: ['used', 'ALREADY USED'], event_ended: ['bad', 'EVENT ENDED'] };
        const [cls, word] = map[d.result] || ['bad', 'INVALID'];
        verdict(cls, word, [detail || reasonText(d.scan && d.scan.reason), first].filter(Boolean).join('\n'), 'ONLINE');
        await addHistory({ mode: 'online', result: d.result, ticket_code: t.code || null, ticket_type: t.ticket_type || null });
    }

    async function offlineScan(hash) {
        const problem = snapshotProblem();
        if (problem) return verdict('bad', 'CANNOT CHECK OFFLINE', problem, 'OFFLINE');
        if (!S.cfg.staff_id) return verdict('warn', 'SIGN IN', 'Sign in once while online so scans can be attributed.', '');

        const ticket = S.snap.byHash.get(hash);
        // OD-032: refuse after ends_at + grace by this phone's clock; the server re-checks on sync.
        const local = C.decideOffline(ticket, S.used.has(hash), C.validationCutoffMs(S.snap.data), Date.now());
        // Mark used BEFORE showing ADMIT: if the app dies here, the safe failure is "already used", never a double admit.
        if (local === 'accepted') await markUsed(hash);
        await queueEvent(hash, local, ticket);

        const detail = local === 'event_ended'
            ? 'This event has ended. Tickets can no longer be used for entry.'
            : (ticket ? [ticket.type, ticket.code].join(' · ') : 'Not in this gate\'s ticket list');
        const map = { accepted: ['good', 'ADMIT'], already_used: ['used', 'ALREADY USED'], invalid: ['bad', 'INVALID'], event_ended: ['bad', 'EVENT ENDED'] };
        verdict(map[local][0], map[local][1], detail, 'OFFLINE · will sync');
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
                if (handleAuthFailure(r)) return verdict('bad', 'STOPPED', 'See the message above', '');
                if (r.status === 404) return verdict('bad', 'NOT FOUND', code + ' · lookup only, not admitted', 'LOOKUP');
                if (r.ok) {
                    const d = r.data.data;
                    return verdict('info', d.status.toUpperCase(), [d.ticket_type + ' · ' + d.code, d.holder_name, d.consumed_at ? 'Entered ' + fmtTime(d.consumed_at) : '', 'Lookup only, not admitted'].filter(Boolean).join('\n'), 'LOOKUP');
                }
            } catch (e) { /* offline: fall through */ }
        }
        const t = S.snap && S.snap.byCode.get(code);
        if (!t) return verdict('bad', 'NOT FOUND', code + ' · lookup only, not admitted', 'LOOKUP · OFFLINE');
        return verdict('info', t.used || S.used.has(t.h) ? 'USED' : 'ISSUED', t.type + ' · ' + t.code + '\nLookup only, not admitted', 'LOOKUP · OFFLINE');
    }

    // ------------------------------------------------------------------ sync
    async function sync(manual) {
        if (S.syncing) return;
        if (!navigator.onLine) { if (manual) banner('Offline. The queue will sync when the connection is back.', 'warn'); return; }
        if (!S.token || !S.deviceToken) { if (manual) banner('Sign in and save the device in Setup to sync.', 'warn'); return; }
        S.syncing = true;
        renderCounts();
        try {
            await createBatches();
            const batches = (await all('batches')).filter((b) => b.state === 'open' || (manual && b.state === 'error'));
            batches.sort((a, b) => a.created_at - b.created_at);
            for (const b of batches) {
                if (!(await sendBatch(b))) break;
            }
            await pruneSnapshots();
        } catch (e) {
            /* network: keep everything, try again later with the SAME ids */
        } finally {
            S.syncing = false;
            render();
        }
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
        if (!snap) { b.state = 'error'; b.error = 'The snapshot for these scans is missing on this device.'; await put('batches', b); return true; }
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
            b.error = 'Server rejected the batch: ' + (r.data.message || 'validation error');
            await put('batches', b);
            return true;
        }
        return false; // 429 / 5xx: stop, retry later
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
            $('cameraMsg').textContent = 'Camera unavailable. Use manual entry below.';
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
        $('camBtn').textContent = 'Stop camera';
        looping = true;
        loop();
    }
    function stopCamera() {
        looping = false;
        if (stream) stream.getTracks().forEach((t) => t.stop());
        stream = null;
        video().srcObject = null;
        $('camBtn').textContent = 'Start camera';
        $('cameraMsg').textContent = 'Camera off';
    }
    function loadJsQR() {
        if (window.jsQR) return Promise.resolve();
        return new Promise((resolve) => {
            const s = document.createElement('script');
            s.src = '/scanner-assets/vendor/jsQR.js?v=' + CFG.version;
            s.onload = resolve;
            s.onerror = () => { $('cameraMsg').textContent = 'QR decoder failed to load. Use manual entry.'; resolve(); };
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
        banner('Device revoked. Contact the admin. Scanning has stopped.', 'bad', true);
        verdict('bad', 'DEVICE REVOKED', 'Contact the admin', '');
    }

    // ------------------------------------------------------------------ setup actions
    function ready(needScope) {
        if (!S.token) { banner('Sign in first (Setup).', 'warn'); return false; }
        if (!S.cfg.device_id || !S.deviceToken) { banner('Enter your gate code first (Setup).', 'warn'); return false; }
        if (needScope && (!S.cfg.event_id || !S.cfg.gate_id)) { banner('Enter the event and gate first (Setup).', 'warn'); return false; }
        return true;
    }
    async function login(ev) {
        ev.preventDefault();
        const email = $('loginEmail').value.trim();
        const password = $('loginPassword').value;
        $('loginPassword').value = '';
        try {
            S.token = null;
            const r = await api('/auth/login', { method: 'POST', body: { email, password, token_name: 'scanner' } });
            if (r.status !== 200) return banner(r.status === 429 ? 'Too many attempts. Wait a minute.' : 'Sign-in failed.', 'bad');
            S.token = r.data.token;
            const me = await api('/auth/me');
            if (!me.ok) return banner('Could not load your profile.', 'bad');
            const roles = (me.data.data.roles || []).map((x) => x.role);
            S.cfg.staff_id = me.data.data.id;
            S.cfg.staff_name = me.data.data.name;
            await saveCfg();
            await saveSecret('token', S.token);
            loadAssignments();
            banner(roles.includes('staff') ? 'Signed in as ' + S.cfg.staff_name + '.' : 'Signed in, but this account has no staff role: scans will be refused.', roles.includes('staff') ? 'good' : 'warn');
            render();
            sync(false);
        } catch (e) { banner('No connection. Sign-in needs the internet once.', 'warn'); }
    }
    async function clearToken() {
        S.token = null;
        await saveSecret('token', null);
        render();
        renderAssignments();
    }
    async function logout() {
        const pending = (await all('events')).filter((e) => e.state !== 'done').length;
        if (pending && !confirm(pending + ' scans have not synced yet. They stay on this device, but syncing needs a staff sign-in. Sign out anyway?')) return;
        try { if (S.token) await api('/auth/logout', { method: 'POST' }); } catch (e) { /* offline */ }
        await clearToken();
        S.assignments = [];
        await del('kv', 'assignments');
        renderAssignments();
        banner('Signed out.', 'good');
    }
    async function saveDevice(ev) {
        ev.preventDefault();
        const id = $('deviceId').value.trim();
        const token = $('deviceToken').value.trim();
        $('deviceToken').value = '';
        if (!/^[0-9a-f-]{36}$/i.test(id) || token.length < 20) return banner('Enter the device ID and token exactly as the admin gave them.', 'bad');
        const changed = id !== S.cfg.device_id;
        S.cfg.device_id = id;
        S.cfg.token_tail = token.slice(-4);
        if (changed) { S.cfg.revoked = false; S.cfg.active_snapshot_id = null; }
        S.deviceToken = token;
        await saveSecret('deviceToken', token);
        await saveCfg();
        await loadActiveSnapshot();
        banner('Device saved.', 'good');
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
        if (!S.token) return banner('Sign in first, then enter the gate code.', 'warn');
        if (code.replace(/[\s-]/g, '').length !== 10) return banner('A gate code has 10 letters and numbers, like 7K3QX-M9PTA.', 'bad');
        const body = { code };
        if (S.ed25519 && S.keys) body.public_key = await C.exportPublicKeyB64(S.keys.publicKey);
        let r;
        try {
            r = await api('/scanner/join', { method: 'POST', body, device: !!(S.cfg.device_id && S.deviceToken), timeout: 30000 });
        } catch (e) { return banner('No connection. Joining a gate needs the internet once.', 'warn'); }
        if (r.status === 401) { handleAuthFailure(r); return; }
        if (r.status === 429) return banner('Too many attempts. Wait a minute and try again.', 'bad');
        if (r.status === 422) return banner((r.data.errors && (r.data.errors.code || r.data.errors.event_id || r.data.errors.gate_id || r.data.errors.public_key) || [r.data.message])[0] || 'Code refused.', 'bad');
        if (!r.ok) return banner('Joining failed (' + r.status + ').', 'bad');
        $('joinCode').value = '';
        const d = r.data.data;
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
        $('eventId').value = d.event.id; $('gateId').value = d.gate.id;
        await saveCfg();
        await loadActiveSnapshot();
        const snapOk = d.snapshot ? await storeSnapshot(d.snapshot, true) : false;
        await loadAssignments();
        render();
        banner('Joined ' + d.event.title + ' · ' + d.gate.name + '.' + (snapOk ? ' Ready to scan, online and offline.' : (d.snapshot ? '' : ' The event is not published yet, so offline scanning starts once it is.')), 'good', false);
        if (snapOk) show('scan');
    }
    async function saveScope(ev) {
        ev.preventDefault();
        await applyScope($('eventId').value.trim(), $('gateId').value.trim());
    }
    /** Shared by manual entry and the assignment picker: save event+gate, then fetch + verify the snapshot. */
    async function applyScope(e, g) {
        const uuid = /^[0-9a-f-]{36}$/i;
        if (!uuid.test(e) || !uuid.test(g)) return banner('Event ID and Gate ID must be the IDs from your assignment.', 'bad');
        if (e !== S.cfg.event_id || g !== S.cfg.gate_id) S.cfg.active_snapshot_id = null;
        S.cfg.event_id = e; S.cfg.gate_id = g;
        await saveCfg();
        await loadActiveSnapshot();
        render();
        await downloadSnapshot(false);
    }

    // ------------------------------------------------------------------ assignment picker (Task 7)
    async function loadAssignments() {
        if (!S.token) { S.assignments = []; renderAssignments(); return; }
        try {
            const r = await api('/scanner/assignments');
            if (r.ok) {
                S.assignments = r.data.data || [];
                await kvSet('assignments', { staff_id: S.cfg.staff_id, list: S.assignments });
            } else if (handleAuthFailure(r)) {
                return;
            }
        } catch (e) {
            const cached = await kvGet('assignments'); // offline: last list for this staff member
            S.assignments = cached && cached.staff_id === S.cfg.staff_id ? cached.list : [];
        }
        renderAssignments();
    }
    function renderAssignments() {
        const sel = $('assignmentSelect');
        const hint = $('assignmentHint');
        sel.textContent = '';
        const first = document.createElement('option');
        first.value = '';
        if (!S.token) {
            first.textContent = 'Sign in to load your assignments';
            sel.appendChild(first);
            sel.disabled = true;
            hint.textContent = '';
            return;
        }
        if (!S.assignments.length) {
            first.textContent = 'No assignments';
            sel.appendChild(first);
            sel.disabled = true;
            hint.textContent = 'No assignments yet — ask your organizer for a gate code and enter it above (or enter IDs manually below).';
            return;
        }
        sel.disabled = false;
        first.textContent = 'Choose your event and gate…';
        sel.appendChild(first);
        const groups = new Map();
        for (const a of S.assignments) {
            if (!groups.has(a.event.id)) {
                const g = document.createElement('optgroup');
                g.label = a.event.title + ' · ' + a.event.code + (a.event.starts_at ? ' · ' + fmtTime(a.event.starts_at) : '') + (a.event.status !== 'published' ? ' (' + a.event.status + ')' : '');
                groups.set(a.event.id, g);
                sel.appendChild(g);
            }
            const o = document.createElement('option');
            o.value = a.assignment_id;
            const thisPhone = S.cfg.device_id && a.device.id === S.cfg.device_id;
            o.textContent = a.gate.name + ' · ' + a.device.name + (thisPhone ? ' (this phone)' : '') + (a.device.status !== 'approved' ? ' · device ' + a.device.status : '');
            o.selected = a.event.id === S.cfg.event_id && a.gate.id === S.cfg.gate_id && (!S.cfg.device_id || thisPhone);
            groups.get(a.event.id).appendChild(o);
        }
        hint.textContent = S.assignments.length + ' assignment' + (S.assignments.length === 1 ? '' : 's') + '. Picking one saves it and downloads the snapshot.';
    }
    async function pickAssignment() {
        const a = S.assignments.find((x) => x.assignment_id === $('assignmentSelect').value);
        if (!a) return;
        $('eventId').value = a.event.id;
        $('gateId').value = a.gate.id;
        if (S.cfg.device_id && a.device.id !== S.cfg.device_id) {
            banner('This assignment is for device "' + a.device.name + '", not the device saved on this phone. Scans will be refused until they match.', 'warn', true);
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
        return isNaN(d) ? '' : d.toLocaleString([], { hour: '2-digit', minute: '2-digit', day: '2-digit', month: 'short' });
    }
    function reasonText(code) {
        return ({
            no_assignment_for_gate: 'You are not assigned to this gate on this device.',
            no_assignment_for_event: 'You are not assigned to this event on this device (or the shift has not started / was revoked).',
            gate_not_in_event: 'This gate does not belong to the event.',
            gate_closed: 'This gate is closed.',
            event_not_published: 'The event is not published.',
            device_not_approved: 'This device is not approved.',
            device_not_for_organizer: 'This device belongs to another organizer.',
            missing_permission: 'Your account cannot validate tickets.',
            staff_inactive: 'Your staff account is not active.',
            unknown_credential: 'Unknown or replaced QR code.',
            malformed_credential: 'Not a Tickabo ticket QR.',
            ticket_for_other_event: 'Ticket is for a different event.',
            already_consumed: 'Ticket already used.',
            ticket_refunded: 'Ticket was refunded.',
            ticket_cancelled: 'Ticket was cancelled.',
            ticket_revoked: 'Ticket was revoked.',
            bad_device_signature: 'Device signature rejected.',
            snapshot_invalid: 'Snapshot rejected by the server.',
            snapshot_scope_mismatch: 'Snapshot did not match this event/gate.',
            snapshot_expired_at_scan_time: 'Scan happened outside the snapshot\'s 24h window.',
            out_of_scope: 'Staff assignment was not active.',
            device_sequence_reused: 'Replayed sequence number.',
            duplicate_entry_conflict: 'Ticket was already admitted elsewhere (duplicate entry).',
            device_revoked: 'Device was revoked.',
            event_ended: 'This event has ended. Tickets can no longer be used for entry.',
            offline_local_event_ended: 'This event had ended when the ticket was scanned.',
            offline_accepted_after_cutoff: 'Admitted offline after the event had ended; the server did not count it.',
        })[code] || (code ? String(code).replace(/_/g, ' ') : '');
    }

    function renderChips() {
        const net = $('net');
        const online = navigator.onLine && S.reachable;
        net.textContent = online ? 'Online' : 'Offline';
        net.className = 'chip ' + (online ? 'ok' : 'warn');
        const chip = $('snapChip');
        const problem = snapshotProblem();
        if (!problem && S.snap) {
            const ms = Date.parse(S.snap.data.expires_at) - Date.now();
            const h = Math.floor(ms / 3600000), m = Math.floor((ms % 3600000) / 60000);
            chip.textContent = 'Snapshot ' + h + 'h ' + m + 'm';
            chip.className = 'chip ' + (ms < 2 * 3600000 ? 'warn' : 'ok');
        } else {
            chip.textContent = S.cfg.revoked ? 'Revoked' : (S.snap ? 'Snapshot expired' : 'No snapshot');
            chip.className = 'chip bad';
        }
    }
    async function renderCounts() {
        const events = await all('events');
        const pending = events.filter((e) => e.state !== 'done').length;
        const attention = events.filter((e) => e.state === 'done' && !e.acknowledged).length;
        const batchErrors = (await all('batches')).filter((b) => b.state === 'error').length;
        $('queueChip').textContent = (S.syncing ? 'Syncing… ' : '') + pending + ' queued';
        $('queueChip').className = 'chip ' + (pending ? 'warn' : 'ok');
        const badge = $('tabBadge');
        badge.hidden = !(pending || attention || batchErrors);
        badge.textContent = String(pending + attention + batchErrors);
    }
    async function renderQueue() {
        const events = (await all('events')).sort((a, b) => b.device_sequence - a.device_sequence);
        const batches = await all('batches');
        const pending = events.filter((e) => e.state !== 'done');
        const attention = events.filter((e) => e.state === 'done' && !e.acknowledged);
        const synced = events.filter((e) => e.state === 'done').length;
        $('queueSummary').textContent = pending.length + ' waiting · ' + attention.length + ' need attention · ' + synced + ' synced';
        const al = $('attentionList');
        al.textContent = '';
        for (const b of batches.filter((x) => x.state === 'error')) {
            al.appendChild(item('Batch of ' + b.event_ids.length + ' scans', b.error + ' (Sync now retries with the same IDs.)', 'bad'));
        }
        for (const e of attention) {
            const li = item((e.ticket_code || 'Unknown ticket') + ' · ' + e.outcome.toUpperCase(), 'Local: ' + e.local_result + (e.reason ? ' · ' + reasonText(e.reason) : '') + ' · ' + fmtTime(e.device_occurred_at), e.outcome === 'conflict' ? 'used' : 'bad');
            const btn = document.createElement('button');
            btn.className = 'btn small';
            btn.textContent = 'Acknowledge';
            btn.addEventListener('click', () => acknowledge(e.client_event_id));
            li.appendChild(btn);
            al.appendChild(li);
        }
        if (!al.children.length) al.appendChild(item('Nothing needs attention', '', 'ok'));
        const pl = $('pendingList');
        pl.textContent = '';
        for (const e of pending.slice(0, 200)) {
            pl.appendChild(item((e.ticket_code || 'Unknown ticket') + ' · ' + e.local_result, fmtTime(e.device_occurred_at) + (e.batch_id ? ' · sending' : ''), e.local_result === 'accepted' ? 'good' : 'used'));
        }
        if (!pl.children.length) pl.appendChild(item('Queue empty', '', 'ok'));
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
                    $('recentSource').textContent = 'All scans for this event (server).';
                    for (const x of r.data.data) {
                        list.appendChild(item(resultWord(x.result) + ' · ' + (x.ticket_code || 'unknown ticket'), fmtTime(x.scanned_at) + ' · ' + x.gate.name + ' · ' + x.staff.name + ' · ' + x.device.name + ' · ' + x.mode, resultClass(x.result)));
                    }
                    if (!list.children.length) list.appendChild(item('No scans yet', '', 'ok'));
                    return;
                }
                if (handleAuthFailure(r)) return;
            } catch (e) { /* offline */ }
        }
        $('recentSource').textContent = 'Offline: scans made on this device today.';
        const today = new Date().toDateString();
        const rows = (await all('history')).filter((h) => new Date(h.at).toDateString() === today).reverse();
        list.textContent = '';
        for (const h of rows) list.appendChild(item(resultWord(h.result) + ' · ' + (h.ticket_code || 'unknown ticket'), fmtTime(h.at) + ' · ' + h.mode, resultClass(h.result)));
        if (!list.children.length) list.appendChild(item('No scans on this device today', '', 'ok'));
    }
    const resultWord = (r) => ({ valid: 'ADMIT', already_used: 'ALREADY USED', event_ended: 'EVENT ENDED' })[r] || 'INVALID';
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
    function renderSetup() {
        $('staffBox').textContent = S.token ? 'Signed in as ' + (S.cfg.staff_name || 'staff') : (S.cfg.staff_name ? 'Signed out (last: ' + S.cfg.staff_name + ')' : 'Not signed in');
        $('loginForm').hidden = !!S.token;
        $('logoutBtn').hidden = !S.token;
        if (S.cfg.device_id && !$('deviceId').value) $('deviceId').value = S.cfg.device_id;
        $('deviceTokenHint').textContent = S.deviceToken ? 'Saved token ends with …' + (S.cfg.token_tail || '????') + '. Enter a new one only to replace it.' : 'No device token saved.';
        if (S.cfg.event_id && !$('eventId').value) $('eventId').value = S.cfg.event_id;
        if (S.cfg.gate_id && !$('gateId').value) $('gateId').value = S.cfg.gate_id;
        const box = $('snapBox');
        const problem = snapshotProblem();
        box.textContent = S.snap && !problem
            ? 'Verified snapshot: ' + S.snap.data.tickets.length + ' tickets · valid until ' + fmtTime(S.snap.data.expires_at)
            : 'Offline scanning unavailable: ' + (problem || 'no snapshot');
        box.className = 'card ' + (S.snap && !problem ? 'ok' : 'warn');
    }
    function render() {
        renderChips();
        renderCounts();
        renderSetup();
        if (!$('view-queue').hidden) renderQueue();
    }
    function show(view) {
        document.querySelectorAll('.view').forEach((v) => { v.hidden = v.id !== 'view-' + view; });
        document.querySelectorAll('.tab').forEach((t) => t.classList.toggle('active', t.dataset.view === view));
        if (view === 'queue') renderQueue();
        if (view === 'recent') renderRecent();
        if (view === 'setup') { renderSetup(); loadAssignments(); }
        if (view !== 'scan' && looping) stopCamera();
    }

    // ------------------------------------------------------------------ boot
    async function boot() {
        if (!window.isSecureContext || !window.indexedDB || !crypto.subtle) {
            banner('This page must be opened over HTTPS in a modern browser.', 'bad', true);
            return;
        }
        S.cfg = (await kvGet('config')) || {};
        S.token = await loadSecret('token');
        S.deviceToken = await loadSecret('deviceToken');
        S.ed25519 = await C.ed25519Supported();
        if (S.ed25519) {
            S.keys = await kvGet('deviceKeys');
            if (!S.keys) { S.keys = await C.generateDeviceKeys(); await kvSet('deviceKeys', S.keys); }
            $('pubKey').textContent = await C.exportPublicKeyB64(S.keys.publicKey);
        } else {
            $('pubKey').textContent = 'Unavailable: this browser cannot create Ed25519 keys. Online scanning still works; offline scanning is disabled.';
        }
        for (const u of await all('used')) S.used.add(u.h);
        await loadActiveSnapshot();

        // Organizer setup link: /scanner?event=<id>&gate=<id> prefills (IDs are not secrets).
        const q = new URLSearchParams(location.search);
        if (q.get('event')) $('eventId').value = q.get('event');
        if (q.get('gate')) $('gateId').value = q.get('gate');
        if (q.has('event') || q.has('gate')) history.replaceState(null, '', '/scanner');

        bind();
        render();
        loadAssignments();
        if (S.cfg.revoked) lockRevoked();
        if (!S.token || !S.cfg.device_id || !S.cfg.event_id) show('setup');
        if (!S.ed25519) banner('Offline scanning is disabled on this browser (no Ed25519). Online scanning works.', 'warn', true);
        else if (!CFG.snapshotKey) banner('Server snapshot key is not configured. Offline scanning is disabled.', 'warn', true);

        if ('serviceWorker' in navigator) navigator.serviceWorker.register('/scanner/sw.js', { scope: '/scanner' }).catch(() => {});
        sync(false);
        maybeRefreshSnapshot();
        setInterval(renderChips, 30000);
        setInterval(() => { sync(false); maybeRefreshSnapshot(); }, 30000);
    }
    /** Online and the snapshot is older than 30 min: refresh quietly, so refunds/rotations reach the gate. */
    async function maybeRefreshSnapshot() {
        if (!navigator.onLine || S.cfg.revoked || !S.token || !S.deviceToken || !S.cfg.event_id || !S.ed25519) return;
        const rec = S.snap && S.snap.record;
        if (rec && Date.now() - (rec.downloaded_at || 0) < 30 * 60000) return;
        await downloadSnapshot(true);
    }

    let installEvent = null;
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
        $('syncBtn').addEventListener('click', () => sync(true));
        $('recentBtn').addEventListener('click', renderRecent);
        $('loginForm').addEventListener('submit', login);
        $('logoutBtn').addEventListener('click', logout);
        $('joinForm').addEventListener('submit', joinGate);
        $('deviceForm').addEventListener('submit', saveDevice);
        $('scopeForm').addEventListener('submit', saveScope);
        $('assignmentSelect').addEventListener('change', pickAssignment);
        $('snapBtn').addEventListener('click', () => downloadSnapshot(false));
        $('copyKey').addEventListener('click', () => { if (navigator.clipboard) navigator.clipboard.writeText($('pubKey').textContent).then(() => banner('Public key copied.', 'good')); });
        $('installBtn').addEventListener('click', async () => { if (installEvent) { installEvent.prompt(); installEvent = null; $('installBtn').hidden = true; } });
        window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); installEvent = e; $('installBtn').hidden = false; });
        window.addEventListener('online', () => { setReachable(true); sync(false); maybeRefreshSnapshot(); });
        window.addEventListener('offline', () => setReachable(false));
        document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') { render(); sync(false); } });
    }

    document.addEventListener('DOMContentLoaded', () => { boot().catch(() => banner('Scanner failed to start. Reload the page.', 'bad', true)); });
})();
