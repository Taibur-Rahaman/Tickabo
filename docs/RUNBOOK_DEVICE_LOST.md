# Tickabo — Device Lost / Stolen / Key Compromised Runbook (PM document, v1.0 — 2026-11-25)

Status: **ready to use**. Covers OD-013 (device enrollment, approval, revocation,
key provisioning) and SCALING_PLAN.md §6 ("Lost-device recovery = revoke the old
device, register the new one, re-assign"). There is no self-serve recovery and
no "un-revoke": a revoked device can never be re-approved.

Related docs: `docs/AUTH_RBAC.md` §3 (device states) and §7 (key update),
`docs/OFFLINE_SYNC_SPEC.md` §2 and §7 (revocation and stale information),
`docs/SCALING_PLAN.md` §10 (onboarding without phpMyAdmin).

## 1. Who may do what

| Step | Who | Route / command |
|---|---|---|
| Revoke a device | Super Admin, or Admin with explicit `devices.manage` grant | `POST /api/admin/devices/{device}/revoke` |
| Register (request) a device | Super Admin, Admin with `devices.register`, or Organizer for **their own organizer only** | `POST /api/admin/devices` |
| Approve a device | Super Admin, or Admin with `devices.manage` | `POST /api/admin/devices/{device}/approve` |
| Update a device key | Super Admin, or Admin with `devices.manage` | `PATCH /api/admin/devices/{device}` |
| Create / revoke a staff assignment | The event's Organizer (`staff.manage`), or Super Admin, or Admin with a platform-wide `staff.manage` grant | `POST /api/organizer/events/{event}/staff`, `POST /api/organizer/events/{event}/staff/{assignment}/revoke` |
| Sign in on the phone, pick assignment, download snapshot | The staff user themself | `/scanner` (PWA) |

An Organizer may **request** a device for their own organizer, but may never
approve or revoke one. Every step above is audited (`device.revoked`,
`device.registered`, `device.approved`, `device.key_updated`,
`staff.assigned`, `staff.revoked`); check them at
`GET /api/organizer/activity?approvals=1` or `GET /api/admin/activity`.

## 2. Phone lost or stolen — do this first (minutes matter)

### Step 1 — Revoke the device immediately

```http
POST /api/admin/devices/{device_id}/revoke
Authorization: Bearer <super-admin or admin token>
Content-Type: application/json

{"reason": "Phone lost at Gate A, 2026-11-25"}
```

- `reason` is required (3–500 chars).
- Success returns the device with `status: "revoked"`. A device that is
  already revoked answers 409 (`Device is already revoked.`) — that is fine,
  it is already dead.
- Revocation takes effect on the device's **very next request**: device status
  is checked on every scanner call. Online endpoints then answer
  `403 {"device_status": "revoked"}` and the PWA stops scanning.
- A revoked device may still upload its queue (`POST /api/scanner/sync`
  allows revoked devices), but the whole batch is **quarantined**: the events
  are kept as evidence and never consume a ticket.

### Step 2 — Understand the window you cannot close

A revoked device that is still offline does **not** learn about the
revocation until its next central contact (`OFFLINE_SYNC_SPEC.md` §7).
Until then it can keep scanning offline against the snapshot it already
downloaded, for at most the snapshot TTL of **24 hours** from issue.
There is no per-snapshot kill-switch: sync only verifies the snapshot
signature, scope and 24-hour window, so a downloaded snapshot cannot be
invalidated early.

Mitigation, in order:

1. Revoke first (Step 1) — this is the control that exists. Do it before
   anything else, even before you know whether the phone is really lost.
2. Tell the gate staff, in person, that the device is dead: do not let
   anyone keep scanning on it, and do not accept "it still works offline"
   as a reason to keep using it.
3. After the event, check the scan history for that device
   (`GET /api/organizer/events/{event}/scans`, filter by gate) and look for
   rows with `mode: "offline"` from the revoked device. Anything it admitted
   offline after revocation arrives at sync as `quarantined` / `review_required`
   and consumes nothing server-side — but the person may already be inside,
   so review those rows with the organizer instead of assuming they are fine.
4. The snapshot expires on its own within 24 hours; after that the device
   cannot scan offline at all.

### Step 3 — Register the replacement device

On the new phone, open `/scanner`. The phone generates its own Ed25519
keypair locally (WebCrypto; the private key never leaves the device) and
shows its public key in the "This device" section. Then register it:

```http
POST /api/admin/devices
Authorization: Bearer <admin token>
Content-Type: application/json

{"name": "Gate A Phone 2", "organizer_id": "<organizer uuid>", "public_key": "<base64 32-byte key from the phone, optional>"}
```

- `name` is required (2–100 chars). `organizer_id` is the organizer the
  device belongs to (omit only for a platform device). `public_key` may be
  omitted if the phone has not shown it yet — it can be added later (§4).
- Success is 201 and returns the device with `status: "pending"` plus a
  **`device_token` that is shown once, in this response only, and never
  again**. Save it now (password manager / the staff member's phone) and
  enter it on the phone. If it is lost, there is no "show again": register
  another device.
- A `pending` device cannot validate. It must be approved first.

### Step 4 — Approve the replacement

```http
POST /api/admin/devices/{new_device_id}/approve
Authorization: Bearer <super-admin or admin token>
```

- A revoked device can never be re-approved (409). If you revoked the wrong
  device by mistake, you still have to register a new one — there is no
  undo. (Re-running `tickabo:make-super-admin` does not help; that command
  is for user roles, not devices.)

### Step 5 — Re-assign staff to the new device

The old assignment points at the old device, and an assignment is one staff
user + one event + one gate + one device. Create a new assignment for the
same staff user, event and gate, naming the new device:

```http
POST /api/organizer/events/{event_id}/staff
Authorization: Bearer <organizer or admin token>
Content-Type: application/json

{"user_id": "<staff user uuid>", "gate_id": "<gate uuid>", "device_id": "<new device uuid>"}
```

- Optional `starts_at` / `ends_at` (UTC) set a shift window.
- The assignee must hold the staff role and be active; the gate must be an
  active gate of the event; the device must be approved and belong to the
  event's organizer (or the platform). Violations answer 422.
- Then, for cleanliness, revoke the old assignment so it cannot be picked
  by mistake:

```http
POST /api/organizer/events/{event}/staff/{old_assignment_id}/revoke
{"reason": "Device lost, replaced by Gate A Phone 2"}
```

Revocation takes effect on the next scan. (Re-assigning the same
user/event/gate/device combination reactivates a revoked row instead of
creating a duplicate — that is the normal path if you ever re-issue the
same device.)

### Step 6 — Phone setup and verification

1. On the new phone, in the scanner, pick the assignment from the list
   (`GET /api/scanner/assignments` — the PWA picker). Picking it saves the
   scope and downloads the snapshot.
2. While online, tap **Download snapshot** and wait for the success message.
   The snapshot is valid for at most 24 hours; the PWA refreshes it every
   30 minutes while online.
3. Do one test scan of a known ticket and confirm it in the scan history
   (`GET /api/organizer/events/{event}/scans` — the new row should show
   the new device, the right gate, `mode: "online"`, `result: "valid"`).
4. Check the activity log shows the whole chain:
   `device.revoked` → `device.registered` → `device.approved` →
   `staff.assigned` (and `staff.revoked` for the old row).

## 3. Key compromised, phone still in hand

This is different from a lost phone: the device is fine, but its keypair is
suspect (e.g. the public key was pasted to the wrong place, or the phone was
briefly in someone else's hands and you cannot prove the key stayed private).

**Sync first, then rotate. In that order.**

1. While the phone is online, let it sync until the pending queue is empty
   (the scanner shows the pending count; `POST /api/scanner/sync` must
   return no open batches). Offline events are signed with the **current**
   key, and the server always verifies against the current key — anything
   still queued under the old key fails verification with
   `bad_device_signature` after the key changes, and is stored for review
   instead of consuming.
2. Generate a new keypair on the phone (the scanner creates a fresh keypair
   when its stored one is cleared; the exact UI step is the phone's
   "This device" reset — see §6 if it is unclear).
3. Set the new public key:

```http
PATCH /api/admin/devices/{device_id}
Authorization: Bearer <super-admin or admin token>
Content-Type: application/json

{"public_key": "<new base64 32-byte key>"}
```

- `public_key` is required and must base64-decode to exactly 32 bytes
  (anything else is 422). `name` is optional.
- The response carries a `warning`: *"Queued offline events signed with
  the previous key will fail verification on sync."* That is why Step 1
  comes first.
- A revoked device cannot get a new key (409) — register a new device
  instead (§2).
- The change is audited as `device.key_updated` (with 8-char key
  fingerprints only, never the key itself).

4. Download a fresh snapshot on the phone and do one test scan.

## 4. Key arrived after registration

If the device was registered without a `public_key` (the phone had not
generated its keypair yet), the same endpoint fills it in later — this is
the normal onboarding path, not an incident:

```http
PATCH /api/admin/devices/{device_id}
{"public_key": "<base64 32-byte key from the phone>"}
```

Same rules as §3, except there is no old queue signed under a previous key
(the device never had one), so no sync-first step is needed. The device
stays `pending` until approved, then works normally.

## 5. Verification checklist (after any recovery)

- `GET /api/admin/devices?status=revoked` — the lost device is listed,
  `status: "revoked"`.
- `GET /api/admin/devices?status=approved` — the replacement is listed,
  `status: "approved"`, `has_public_key: true`.
- `GET /api/organizer/events/{event}/staff` — the staff user has an active
  assignment naming the new device (and the old row is `revoked`).
- `GET /api/organizer/activity?approvals=1` — the chain
  `device.revoked`, `device.registered`, `device.approved`,
  `staff.assigned` is visible with the right actor and time.
- One online test scan on the new device returns `valid`; one offline
  test scan queues and syncs cleanly (no `bad_device_signature` rows in
  the scan history).

## 6. What NOT to do

- **Do not try to re-approve a revoked device.** It is impossible by
  design (409). Register a new device.
- **Do not change a device key before its queue has synced.** Queued
  offline events signed with the old key fail with `bad_device_signature`
  and never consume — you lose the admission record, not just the key.
- **Do not delete the device row** (in the API there is no delete; in the
  database, never). The audit trail and the scan history point at it.
- **Do not reuse the old device token** on the new phone. The token belongs
  to the old device row; the new device gets its own token at registration.
- **Do not hand-edit `devices`, `staff_assignments` or `validation_events`
  in phpMyAdmin.** Use the API routes above; every change is audited and
  scope-checked. Direct edits bypass both.
- **Do not keep scanning on a revoked device "because it still works
  offline".** It works only until its snapshot expires, and everything it
  admits in that window arrives as quarantined evidence, not as admissions.

## 7. To be confirmed

- The exact phone UI step that clears/regenerates the scanner keypair
  ("This device" reset) — not described in the repo docs; confirm on a
  real phone before writing it into staff instructions.
- Owner's direct contact details for a lost device during a live event
  (who the gate staff call) — not in the repo docs; fill in here.
