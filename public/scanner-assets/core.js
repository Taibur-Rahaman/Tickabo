/* Tickabo scanner core (Task 6): pure, DOM-free logic shared by the PWA and by the Node contract check.
 * Every security-relevant rule of the offline protocol lives here so it can be reviewed in one place:
 *  - SHA-256 of the scanned QR (lowercase hex) is the only thing compared or sent; the raw value is never kept.
 *  - Snapshot = server-signed (Ed25519). It is verified against the key PINNED in the page, and must also
 *    match the key returned with it; then device/event/gate/expiry are checked. Max 24h.
 *  - Offline events are signed with the device's non-extractable Ed25519 key over the canonical string.
 * Wire format: docs/OFFLINE_SYNC_SPEC.md section 10.
 */
(function (root) {
    'use strict';

    const subtle = (root.crypto || globalThis.crypto).subtle;
    const enc = new TextEncoder();
    const dec = new TextDecoder();

    function b64(bytes) {
        const u8 = bytes instanceof Uint8Array ? bytes : new Uint8Array(bytes);
        let s = '';
        for (let i = 0; i < u8.length; i += 0x8000) {
            s += String.fromCharCode.apply(null, u8.subarray(i, i + 0x8000));
        }
        return btoa(s); // standard base64 with padding, as PHP base64_decode expects
    }

    function unb64(str) {
        const bin = atob(String(str));
        const out = new Uint8Array(bin.length);
        for (let i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
        return out;
    }

    function hex(buf) {
        return Array.from(new Uint8Array(buf), (b) => b.toString(16).padStart(2, '0')).join('');
    }

    async function sha256Hex(text) {
        return hex(await subtle.digest('SHA-256', enc.encode(text)));
    }

    /** Exactly 10 fields, "\n"-joined, no trailing newline. Order is part of the contract. */
    function canonical(e, deviceId, snapshotId) {
        return [
            e.client_event_id, deviceId, snapshotId, e.event_id, e.gate_id, e.staff_user_id,
            e.credential_hash, e.local_result, String(e.device_sequence), e.device_occurred_at,
        ].join('\n');
    }

    let ed25519 = null;
    async function ed25519Supported() {
        if (ed25519 !== null) return ed25519;
        try {
            const kp = await subtle.generateKey({ name: 'Ed25519' }, false, ['sign', 'verify']);
            const sig = await subtle.sign('Ed25519', kp.privateKey, enc.encode('probe'));
            ed25519 = await subtle.verify('Ed25519', kp.publicKey, sig, enc.encode('probe'));
        } catch (e) {
            ed25519 = false;
        }
        return ed25519;
    }

    /** Private key is NON-extractable: it can sign, but its bytes can never be read out. */
    function generateDeviceKeys() {
        return subtle.generateKey({ name: 'Ed25519' }, false, ['sign', 'verify']);
    }

    async function exportPublicKeyB64(publicKey) {
        return b64(await subtle.exportKey('raw', publicKey));
    }

    async function signB64(privateKey, text) {
        return b64(await subtle.sign('Ed25519', privateKey, enc.encode(text)));
    }

    async function verifyEd25519(publicKeyB64, signatureB64, dataBytes) {
        const key = await subtle.importKey('raw', unb64(publicKeyB64), { name: 'Ed25519' }, false, ['verify']);
        return subtle.verify('Ed25519', key, unb64(signatureB64), dataBytes);
    }

    class SnapshotError extends Error {
        constructor(code, message) { super(message); this.code = code; }
    }

    /**
     * Returns the decoded payload only if every check passes; throws SnapshotError otherwise.
     * expect = { pinnedKey, deviceId, eventId, gateId, maxHours, now (ms) }
     */
    async function verifySnapshot(snapshot, expect) {
        if (!(await ed25519Supported())) throw new SnapshotError('no_ed25519', 'This browser cannot verify signatures (Ed25519). Offline scanning is disabled.');
        if (!expect.pinnedKey) throw new SnapshotError('no_pinned_key', 'The server has no snapshot signing key configured. Offline scanning is disabled.');
        if (snapshot.public_key !== undefined && snapshot.public_key !== expect.pinnedKey) {
            throw new SnapshotError('key_mismatch', 'Snapshot signed with an unexpected key. Reload the scanner while online.');
        }
        const bytes = unb64(snapshot.payload);
        if (!(await verifyEd25519(expect.pinnedKey, snapshot.signature, bytes))) {
            throw new SnapshotError('bad_signature', 'Snapshot signature is invalid. It was not used.');
        }
        const data = JSON.parse(dec.decode(bytes));
        if (data.v !== 1) throw new SnapshotError('bad_version', 'Unsupported snapshot version.');
        if (data.device_id !== expect.deviceId) throw new SnapshotError('wrong_device', 'Snapshot belongs to another device.');
        if (expect.eventId && data.event_id !== expect.eventId) throw new SnapshotError('wrong_event', 'Snapshot is for another event.');
        if (expect.gateId && !(data.gate_ids || []).includes(expect.gateId)) throw new SnapshotError('wrong_gate', 'Snapshot is for another gate.');
        const problem = snapshotProblem(data, expect.now, expect.maxHours);
        if (problem) throw new SnapshotError(problem, problemText(problem));
        return data;
    }

    /** null when usable at `now`; otherwise a reason code. Never usable past 24h or its own expiry. */
    function snapshotProblem(data, now, maxHours) {
        const issued = Date.parse(data.issued_at);
        const expires = Date.parse(data.expires_at);
        const cap = Math.min(24, maxHours || 24) * 3600 * 1000;
        if (!Number.isFinite(issued) || !Number.isFinite(expires) || expires <= issued) return 'bad_window';
        if (expires - issued > cap) return 'window_too_long';
        if (now >= expires || now >= issued + cap) return 'expired';
        if (now < issued - 5 * 60 * 1000) return 'clock_behind';
        return null;
    }

    function problemText(code) {
        return {
            bad_window: 'Snapshot has an invalid validity window.',
            window_too_long: 'Snapshot is valid for more than 24 hours, so it was rejected.',
            expired: 'Snapshot expired. Scanning is online-only until a new one is downloaded.',
            clock_behind: 'This phone\'s clock is behind the snapshot time. Fix the date/time settings.',
        }[code] || 'Snapshot cannot be used.';
    }

    /**
     * OD-032: the snapshot's validation cutoff (ends_at + grace) in ms, or null when there is none.
     * Snapshots issued before Task 16 have no `validation_cutoff_at` key: null, so the old rules apply.
     */
    function validationCutoffMs(data) {
        if (!data || data.validation_cutoff_at === undefined || data.validation_cutoff_at === null) return null;
        const t = Date.parse(data.validation_cutoff_at);
        return Number.isFinite(t) ? t : null;
    }

    /**
     * Offline verdict. `ticket` is the snapshot entry for the hash (or undefined).
     * OD-032: when `cutoffMs` is given and `nowMs` (THIS PHONE'S CLOCK) is after it, the verdict is 'event_ended'.
     * The phone clock can drift or be changed, so this is a best effort at the gate: the server re-checks the
     * cutoff on sync and its answer is the one that counts.
     * OD-049: `gateMap` is the snapshot's gate_map (ticket_type_id => gate ids) and `gateId` is this
     * gate. When the snapshot carries a non-empty map and the ticket carries its type_id, a ticket whose
     * category is not bound to this gate is 'invalid'. Old snapshots (no gate_map / no type_id) keep the
     * old behaviour; the server re-checks the binding on sync and its answer is the one that counts.
     */
    function decideOffline(ticket, usedLocally, cutoffMs, nowMs, gateMap, gateId) {
        if (!ticket) return 'invalid';
        if (cutoffMs !== undefined && cutoffMs !== null && Number.isFinite(cutoffMs) && Number(nowMs) > cutoffMs) return 'event_ended';
        if (ticket.used || usedLocally) return 'already_used';
        if (gateMap && typeof gateMap === 'object' && Object.keys(gateMap).length > 0
            && ticket.type_id !== undefined && ticket.type_id !== null) {
            const allowed = gateMap[ticket.type_id];
            if (!Array.isArray(allowed) || !allowed.includes(gateId)) return 'invalid';
        }
        return 'accepted';
    }

    /**
     * Brief O: auto refresh+sync every 60s while the signed-in scanner is open.
     * Pure decision so it is unit-testable: run only when signed in, online, visible, not already
     * running, not mid-scan, and the interval since the last attempt has elapsed. Paused states
     * (offline/hidden) do not consume the interval — on resume the next tick runs at once if due.
     */
    const AUTO_SYNC_INTERVAL_MS = 60000;
    function autoSyncDecision(state) {
        const s = state || {};
        const interval = s.intervalMs > 0 ? s.intervalMs : AUTO_SYNC_INTERVAL_MS;
        if (!s.signedIn) return { run: false, reason: 'signed_out' };
        if (s.running) return { run: false, reason: 'running' };
        if (s.scanning) return { run: false, reason: 'scanning' };
        if (!s.online) return { run: false, reason: 'offline' };
        if (!s.visible) return { run: false, reason: 'hidden' };
        const last = Number(s.lastAttemptAt) || 0;
        if (last && Number(s.now) - last < interval) return { run: false, reason: 'not_due', dueInMs: interval - (Number(s.now) - last) };
        return { run: true, reason: 'due' };
    }

    /** Strictly increasing and never reused, even if local storage was wiped (falls back to the clock in ms). */
    function nextSequence(previous, nowMs) {
        return Math.max((Number(previous) || 0) + 1, Math.floor(nowMs));
    }

    const api = {
        b64, unb64, hex, sha256Hex, canonical, ed25519Supported, generateDeviceKeys, exportPublicKeyB64,
        signB64, verifyEd25519, verifySnapshot, snapshotProblem, problemText, decideOffline, validationCutoffMs, nextSequence, SnapshotError, AUTO_SYNC_INTERVAL_MS, autoSyncDecision,
    };
    if (typeof module !== 'undefined' && module.exports) module.exports = api;
    else root.TickaboCore = api;
})(typeof self !== 'undefined' ? self : this);
