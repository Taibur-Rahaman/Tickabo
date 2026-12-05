# Offline Validation and Synchronization Specification

## 1. v1 boundary

v1 supports **local consumption on an approved device, followed by central synchronization**. Peer-to-peer/mesh synchronization is deferred. The system must not claim that isolated devices coordinate with one another.

## 2. Device trust

- Only approved, active devices can enter offline validation mode.
- Each device must have a defined identity and a secure method for authenticating queued events.
- Device enrollment, key provisioning, recovery, and revocation workflow remain open.
- Pending or revoked devices cannot validate.
- A lost device must be revocable centrally; behavior while that device remains disconnected must be described as a limitation.

## 3. Snapshot requirements

A snapshot should be scoped to approved events/gates and include the minimum data needed for offline eligibility checks, plus version, issue time, expiry/freshness metadata, and integrity protection. It must not include unnecessary customer PII or reusable raw secrets.

The following are open: exact TTL, refresh schedule, snapshot signature/encryption format, offline ticket eligibility fields, and handling of event/ticket changes after snapshot issuance.

If a snapshot is stale, malformed, tampered with, or outside its allowed scope, offline validation must be blocked or routed to an explicit review/fallback flow. Do not silently accept.

## 4. Local consumption and queue

For each offline scan:
- validate local authorization and snapshot context;
- check local consumed state;
- write local consumed state and the queued validation event atomically where storage supports it;
- assign a stable `client_event_id`;
- capture device identity, event/gate scope, snapshot version, local sequence/counter where approved, event time, and integrity metadata;
- persist until the server acknowledges durable processing;
- never discard queued events merely because a sync attempt failed.

The local store must be protected against casual access and tampering. PWA storage limitations and browser/device security must be assessed before finalizing the implementation.

## 5. Sync protocol requirements

1. Authenticate the device and verify current device status.
2. Submit a batch with stable batch/event identifiers.
3. Verify request integrity and each event's provenance.
4. Deduplicate by `client_event_id`; duplicate submissions return the previous outcome.
5. Persist all received event evidence.
6. Apply the approved reconciliation rule.
7. Return per-event results: accepted, duplicate/already processed, conflict/review, rejected with reason, or retryable error.
8. Device deletes/marks an event delivered only after durable server acknowledgement.
9. Retried batches must be safe and idempotent.

## 6. Conflict behavior

Both conflicting offline validation events are retained permanently. The authoritative consumption is selected only by the documented authenticity/ordering comparator. The non-authoritative event remains recorded and reviewable. Do not silently delete, overwrite, or hide it.

OD-007 is a blocker for the final reconciliation implementation. Device wall-clock time alone is not an acceptable comparator.

## 7. Revocation and stale information

An offline device cannot instantly learn that a user, ticket, event, or device was revoked after the snapshot was issued. The product must define a maximum stale window and communicate the risk. A revoked device must be denied on its next central contact; previously queued evidence should be retained and evaluated under the approved policy.

## 8. Observability

Track pending queue count, oldest unsynced event age, last successful sync, rejected/conflicted events, device status, snapshot age, and repeated sync errors. Logs must never contain raw QR credentials or secrets.

## 9. Acceptance criteria

- Offline mode is unavailable to unapproved devices.
- Stale/invalid snapshots cannot silently authorize scans.
- Local consumption survives normal app restart and temporary network loss.
- Sync retries do not duplicate events.
- All conflict evidence is retained.
- Server acknowledgement is required before queued events are considered fully synchronized.
- User interface clearly shows offline status and pending sync count.
## 10. Implemented wire contract (Tasks 1 and 6)

This section is normative for any scanner client. `tests/Feature/Scanner/PwaWireContractTest.php` builds every value below the way the PWA does and must keep passing. Reference client: `public/scanner-assets/core.js`.

**Device identity.** The device generates an Ed25519 keypair locally (WebCrypto, private key non-extractable, stored in IndexedDB). The raw 32-byte public key, standard base64, is given to an admin, who registers the device (`POST /api/admin/devices`, `public_key`). If the keypair is generated after registration, an admin stores it with `PATCH /api/admin/devices/{device}` (Task 7). Signatures are always verified against the device's CURRENT key, so events queued under an older key fail with `bad_device_signature`; sync before changing keys. The private key never leaves the device. Every scanner request carries `X-Device-Id` and `X-Device-Token`, plus the staff bearer token.

**Snapshot** (`GET /api/scanner/snapshot?event_id=&gate_id=`) returns `{payload, signature, public_key, expires_at}`.
- `payload` is base64 of the exact signed bytes: JSON `{v:1, snapshot_id, device_id, event_id, gate_ids[], issued_to, issued_at, expires_at, tickets:[{h, code, type, used}]}`. `h` is SHA-256 (lowercase hex) of the QR credential. No names, emails or phones.
- `signature` is the Ed25519 detached signature over the payload bytes, base64.
- The client verifies `signature` against the server key PINNED in the scanner page (`<meta name="tickabo-snapshot-key">`), not just the `public_key` in the response, and requires the two to be equal.
- Before use, it checks `device_id`, `event_id`, that `gate_id` is in `gate_ids`, `expires_at - issued_at <= 24h`, and that now is inside the window. Any failure means no offline scanning (online only). A browser without WebCrypto Ed25519 never scans offline.

**Offline decision.** `h = sha256_hex(raw QR string)`. Not in the snapshot gives `invalid`. In it and `used`, or already used locally, gives `already_used`. Otherwise `accepted`, and the client marks `h` used locally before showing the verdict. Every scan, including invalid ones, is queued.

**Event signature.** Ed25519 over the canonical string. It has exactly these 10 fields joined by `\n` (LF), with no trailing newline:

```
client_event_id
device_id
snapshot_id
event_id
gate_id
staff_user_id
credential_hash
local_result
device_sequence
device_occurred_at
```

- `device_sequence` is a decimal integer, strictly increasing per device and never reused. The reference client uses `max(previous + 1, Date.now())`, so a wiped device still never repeats a number.
- `device_occurred_at` is sent exactly as signed. The reference client uses `toISOString()`, e.g. `2026-11-23T05:00:00.123Z`.
- `signature` is standard base64 of the 64-byte signature.

**Sync** (`POST /api/scanner/sync`) body: `{client_batch_id, snapshot:{payload, signature}, events:[{client_event_id, event_id, gate_id, staff_user_id, credential_hash, local_result, device_sequence, device_occurred_at, signature}]}`. At most 500 events per batch, all signed against the same snapshot.
- A client assigns `client_batch_id` and each `client_event_id` once and reuses them on every retry. The server deduplicates on them and answers `duplicate`.
- Per-event `outcome` is one of `accepted`, `recorded`, `duplicate`, `conflict`, `rejected` (with `reason`) or `quarantined`. The client must show `conflict`, `rejected` and `quarantined` until a person acknowledges them.
- A batch `status` of `quarantined` means the device is revoked, and the client stops scanning. Online endpoints answer `403 {device_status:"revoked"}` for the same case.

### 10.1 Validation cutoff fields — Task 16 (OD-032)

Additive only; `v` stays 1.
- Snapshot payload adds `event_ends_at`, `validation_grace_minutes` and `validation_cutoff_at` (ISO-8601 UTC, or null when the event has no end time).
- The scanner refuses a scan when its clock is after `validation_cutoff_at`, and queues it with `local_result: "event_ended"` (now accepted by `/api/scanner/sync` next to `accepted`, `already_used`, `invalid`). Such an event comes back as outcome `recorded`, result `event_ended`.
- On sync the server re-checks any `accepted` event against the event's current cutoff. Past it: outcome `rejected`, result `event_ended`, reason `offline_accepted_after_cutoff`, kept for review. A snapshot without `validation_cutoff_at` keeps the previous rules.

### 10.2 Category–gate map seam — OD-049 (Phase 3B note; the map itself is owned by OD-049, not this patch)

Additive only; `v` stays 1. No payload change is needed for the map to ride along:
- The snapshot payload is one signed JSON object; the client verifies the signature over the whole
  bytes and then reads only the keys it knows (`core.js verifySnapshot` ignores unknown keys), and the
  server decodes the whole payload and reads keys individually (`SnapshotService::verify`). A new key
  therefore travels inside the existing signed payload without a version bump, and a snapshot without
  the key keeps the old rules.
- OD-049's map rides this way: `gate_map` (`ticket_type_id` => gate ids, only types that have bindings)
  plus each ticket entry's `type_id`. The scanner refuses a wrong-gate scan while offline; the server
  re-checks the binding on sync and its answer is the one that counts — exactly the OD-032 pattern above.
- This patch (Phase 3B ticket loading + offline sync) adds no category–gate check itself: no `gate_map`
  key, no `type_id`, no client or server gate decision. If OD-049 lands first, this patch still applies
  (it touches neither `SnapshotService`, `core.js` nor `OfflineSyncService`).
