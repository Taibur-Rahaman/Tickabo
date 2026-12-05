# Tickabo — Incident Triage Runbook (PM document, v1.0 — 2026-11-25)

Status: **ready to use**. Covers the live site at
https://tickabo.replypilotai.shop/ (Laravel 13 monolith + PWA scanner,
Hostinger Cloud Startup, PHP 8.3, MySQL `u661931912_tickabo`, app path
`/home/u661931912/domains/replypilotai.shop/public_html/tickabo`).

Related docs: `docs/BACKUP_RESTORE.md` (restore steps — read it before any
restore), `docs/SCALING_PLAN.md` §5 (Phase 1: cron, mail, backups, Git
deploy, monitoring, load test), `docs/OFFLINE_SYNC_SPEC.md` (snapshot and
sync behaviour), `docs/OPEN_DECISIONS.md` (OD-007 conflicts, OD-018
override).

## 0. First five minutes (every incident)

1. **Say it out loud:** tell the organizer(s) something is wrong and what
   you know so far. Silence at a live gate is worse than bad news.
2. **Confirm, don't guess:** run the checks in the section below before
   touching anything. A wrong "fix" during an event is a second incident.
3. **Keep the gates running:** as long as phones have a fresh snapshot
   (≤ 24 h old), offline scanning keeps working with no server at all.
   Do not pull staff off gates to "help fix the website".
4. **Write down times:** when it started, what you checked, what you
   changed. The audit log records API actions, but not your hPanel clicks.
5. **One change at a time**, then re-check. Never stack a deploy, a
   restore and a config change on top of each other.

Monitoring that should already have told you: the uptime hook
`tickabo-uptime` polls `/` and `/scanner` every 5 minutes and wakes the
worker only after **2 consecutive failed polls** (once per outage) and
again on **recovery**. If it has not woken anyone, check that the hook is
still enabled before assuming the site is fine. There is also a weekly
error-log glance (Mondays 10:00) that reports only if something needs
attention — it is not a live alert.

## 1. Site down (homepage / scanner / API not responding)

### Symptoms

- `https://tickabo.replypilotai.shop/` does not return the Tickabo JSON,
  or returns 500/502/503.
- `/scanner` does not load, or the API returns 5xx.
- The uptime hook woke with `tickabo_down`.

### Confirm

```bash
curl -s -m 10 https://tickabo.replypilotai.shop/
# expect: {"app":"Tickabo","api":"https://tickabo.replypilotai.shop/api"}

curl -s -o /dev/null -w "%{http_code}\n" -m 10 https://tickabo.replypilotai.shop/scanner
# expect: 200

curl -s -o /dev/null -w "%{http_code}\n" -m 10 https://tickabo.replypilotai.shop/api/events
# expect: 200
```

If all three fail, it is the site or the hosting, not one page. If only
`/api/*` fails, it is the app. Then check, in hPanel:

- **Error log / `storage/logs/laravel-*.log`** (tail the latest file in
  File Manager): the last lines usually name the failure (DB connection,
  missing `.env` value, out of memory).
- **PHP version is still 8.3** (Advanced → PHP Configuration). A plan or
  panel change that flips the PHP version breaks the app.
- **Disk / resource usage** on the Cloud Startup plan (4 CPU / 4 GB).
  The load test showed 6 PHP workers (~40 req/s) with burst queueing —
  a traffic spike can look like "down" while the site is only slow.
- **Database `u661931912_tickabo`** exists and the app can reach it
  (a DB error in the log, or every page 500ing, points here).

### Immediate mitigation

- **Gates keep working offline.** Tell staff: keep scanning; offline
  scans queue on the phone and sync when the site is back. Do not stop
  entry because the website is down. The limit is the snapshot age
  (24 h max) — a snapshot downloaded this morning covers the whole event.
- Do not restart, redeploy or restore anything until the log tells you
  what broke. A blind restore loses the day's data (see
  `docs/BACKUP_RESTORE.md` §1: RPO is 24 h — a restore rolls the
  database back to the last 22:20 backup).

### Fix and rollback

- **If a deploy just broke it:** roll back to the last known-good `main`
  commit. Preferred route is the hPanel Git deployment pointed at
  `public_html/tickabo` (note: as of 2026-11-24 the Git deployment was
  pointed at the **test** folder `public_html/tickabo-git-test`, not the
  live folder — pointing it at live is the owner's call; until then the
  fallback is the manual zip method: code-only zip from `main`, extract
  into a new subfolder, move the contents into the live app with Replace,
  never move whole folders, then refresh the cache with a temporary
  `public/run-cache.php` — bootstrap + `config:cache` + `route:cache`,
  expect exit=0 for both — load it once and **delete it immediately**,
  then delete the zip and the extraction subfolder).
- **If files or the database are corrupt:** restore from Hostinger
  automated backups following `docs/BACKUP_RESTORE.md` §2 — daily
  backups at 22:20, ~44 days of history. **Check the Database dropdown:
  it defaults to another database on the account (`u661931912_Jyhs5`).
  Select `u661931912_tickabo` before you click anything.**
  After any restore, re-apply code deploys made after that backup, verify
  the scheduler cron is still present, and run the smoke test
  (`BACKUP_RESTORE.md` §4).
- **If it is the hosting (not the app):** Hostinger support via hPanel.
  Say exactly which check failed and paste the log lines.

### Verify it is fixed

The three curl checks above, plus one staff login and one test scan.
Only then tell the organizer(s) the site is back.

## 2. Scanner offline / snapshot expired

### Symptoms

- The scanner shows "offline scanning unavailable, snapshot expired,
  scanning is online only until a new one is downloaded" (or similar),
  or "No verified snapshot downloaded".
- Offline scans do not queue; the phone insists on being online.

### Confirm

- Is the phone **online right now**? Snapshot download needs the
  network. If it has no signal, nothing below can run — that is the
  situation §0 covers (keep scanning only works while a snapshot is
  still valid).
- Is the snapshot actually expired? A snapshot lives at most **24 hours**
  from issue (A4/OD-012). Ask the staff member when they last downloaded
  it, or check the server side:

```http
GET /api/scanner/snapshot?event_id=<event uuid>&gate_id=<gate uuid>
Authorization: Bearer <staff token>
X-Device-Id: <device uuid>
X-Device-Token: <device token>
```

A working call returns `{payload, signature, public_key, expires_at}`.
If it answers 403, the problem is scope, not the snapshot: the device
is not approved, the staff user has no active assignment for that
event/gate/device, or the device was revoked (403
`{"device_status": "revoked"}`).

- Is the scanner open in a **real browser**? The PWA needs Chrome
  (Android) / Safari (iPhone) with "Add to Home Screen". A page opened
  inside Messenger/WhatsApp (in-app WebView) has no service worker and
  cannot save a snapshot — this was the cause of the same symptom on
  2026-11-23. Private/incognito mode also blocks the storage the
  snapshot lives in (IndexedDB).

### Fix

1. Open `/scanner` in Chrome/Safari (not inside another app), while online.
2. Sign in as the staff user. If it says "Sign in first / Setup", the
   saved login is not in this browser profile — sign in again and pick
   the assignment from the list (`GET /api/scanner/assignments`).
3. Tap **Download snapshot** and wait for the success message. The PWA
   also refreshes the snapshot automatically every 30 minutes while
   online, so a phone that stays online rarely needs the manual tap.
4. Only then go offline and scan. The snapshot covers the event/gate it
   was issued for, and the tickets in it at download time — a ticket
   issued **after** the download is not in it, so re-download after
   issuing new tickets.

### If it still fails

- Check the device is `approved` and has a public key
  (`GET /api/admin/devices`, `has_public_key: true`), and the assignment
  is active (`GET /api/organizer/events/{event}/staff`).
- Check `GET /api/organizer/events/{event}/scans` for `sync.*` / error
  rows from that device.
- As a last resort during a live event: that gate scans **online only**
  (staff stay on network, or tether to a phone that has signal). Do not
  hand out another device's credentials to "make it work".

## 3. Suspected duplicate entry (same ticket through two gates)

### Symptoms

- A ticket holder is reported to have entered twice, or a scan returns
  `already_used` at a second gate while the holder insists they have not
  entered yet.
- Two gates both show a green ADMIT for the same ticket.

### Confirm — read the scan history before accusing anyone

```http
GET /api/organizer/events/{event}/scans?result=already_used&per_page=50
GET /api/organizer/events/{event}/validation-stats
```

- `validation-stats` gives `tickets_admitted` (distinct tickets that got
  in — one authoritative row per ticket) vs `tickets_sold`. If
  `tickets_admitted` ≤ `tickets_sold`, nobody got in twice **according
  to the server**.
- Each row in the scan history shows `mode` (`online` / `offline` /
  `override`), `result` (`valid`, `already_used`, `invalid`,
  `wrong_event`, `ticket_not_active`, `review_required`), ticket code,
  gate, staff/device, and `server_received_at`. For a conflict, the
  non-authoritative row carries `authoritative_scan_id` pointing at the
  scan that won.

### The rule (OD-007, earliest authentic consumption wins)

- One ticket has at most one authoritative consumption. The **earliest
  authentic / authorized** consumption wins.
- **Both conflicting records are kept permanently and flagged** — never
  silently deleted, overwritten or hidden. Device wall-clock time alone
  never decides the winner (clocks drift and can be manipulated).
- Two offline gates can both admit the same ticket locally before either
  syncs. That is the known window in the v1 design, not a bug: the
  conflict is detected at sync and the later one is recorded as a
  conflict/rejected event. Peer-to-peer/mesh sync between devices is
  deferred (OD-010) — isolated devices do not coordinate.

### Mitigation

- **Do not delete or edit scan rows.** There is no API for it and the
  audit/scan tables are append-only by design.
- If a person was wrongly **refused** (e.g. the first scan was a test or
  a mistake and the ticket is genuinely unused), the only in-system
  remedy is the manual override (§3.1). If a person was wrongly
  **admitted**, that is a gate-staff matter — talk to the person, do not
  try to "un-consume" the ticket in the database: v1 has no such
  operation.
- After the event, review every `review_required` / conflict row with
  the organizer and record the outcome outside the system (this is the
  "flagged for review" step the design requires).

#### 3.1 Manual override (admit only, OD-018)

```http
POST /api/admin/validation-events/{validation_event_id}/override
Authorization: Bearer <super-admin token, or admin with validation.override>
Content-Type: application/json

{"decision": "admit", "reason": "Ticket holder was refused by a test scan at Gate A; verified by ID at the desk"}
```

- `decision` must be `"admit"` — v1 has no other decision. `reason` is
  required, minimum 10 characters.
- It only applies to an `already_used` / `invalid` / `wrong_event` /
  `ticket_not_active` scan whose ticket is still `issued` and belongs to
  that event. It consumes through the normal scan path and creates a new
  `mode: "override"` validation event pointing at the original
  (`override_of`, unique — a scan can be overridden only once).
- **Refused, always:** `wrong_event` overrides are refused (422) — a
  ticket for another event cannot be admitted here. No override may admit
  a refunded/cancelled/revoked ticket, and no override may un-consume a
  ticket in v1.

## 4. Suspected oversell (more tickets sold than exist)

### Symptoms

- `tickets_sold` is at or above the ticket type's `total_quantity`, or
  a customer reports buying a ticket after the event showed sold out.

### Confirm

```http
GET /api/organizer/events/{event}/inventory
GET /api/organizer/events/{event}/validation-stats
GET /api/organizer/orders?per_page=50
```

- Compare `sold_quantity` per ticket type against `total_quantity`,
  and `tickets_admitted` against `tickets_sold`.
- Inventory is reserved transactionally under a row lock (the race tests
  prove no oversell: 500 concurrent purchases on one event sold exactly
  500, the rest cleanly rejected with 409). A genuine oversell in
  production would mean the lock path was bypassed — preserve the
  evidence before anything is "fixed".

### Mitigation

- **Do not hand-edit `sold_quantity`, orders or tickets** in phpMyAdmin
  or anywhere else. That destroys the evidence and can double-sell the
  same seat.
- Stop further sales for the affected ticket type if the count is
  genuinely over: deactivate the ticket type
  (`POST /api/organizer/events/{event}/ticket-types/{id}/deactivate`)
  and tell the organizer.
- Escalate to the owner with the numbers (event, ticket type, quantity,
  sold, order codes). Oversell is a code-level bug until proven
  otherwise — it is not a runbook fix.

## 5. Payment stuck (order never becomes paid)

### Symptoms

- An order sits at `pending_payment` long after the customer paid, or
  no tickets were issued after a payment.
- Customers report paying but receiving nothing.

### Confirm

```http
GET /api/orders/{order_code}
```

- `status: "pending_payment"` with a `payment` row `status: "pending"`
  means the provider callback never arrived (or never verified).
- Check whether the reservation already expired: unpaid reservations
  are expired by `tickabo:expire-reservations`, which runs **every
  minute** from the Hostinger cron (`php artisan tickabo:run-due`). If the
  cron is not firing, reservations never release — check the cron in
  hPanel (View Output should show
  `run-due ok expired=N pruned=M` — or `run-due ok expired=N` on minutes
  when prune is not due — each minute). That is a separate incident (cron dead), not a payment bug.

### Fix — simulated driver (v1, the only live driver)

Simulated payments are completed by the operator command, never by
hand-editing the order:

```bash
php artisan tickabo:simulate-payment OR-XXXXXXXXXX success
# or: php artisan tickabo:simulate-payment OR-XXXXXXXXXX failed
```

- Runs on the server (SSH or a one-time script through the app, deleted
  immediately after — same method as deploys). It refuses to run unless
  the active driver is `simulated`.
- It sends a signed simulated callback for the order; the normal payment
  path then issues the tickets. Verify with
  `GET /api/orders/{order_code}` (`status: "paid"`) and
  `GET /api/organizer/events/{event}/tickets`.
- **Never** mark an order paid, or create tickets, by editing the
  database. Issuance must go through the payment path or it will not
  be idempotent or audited.

### Fix — real gateway (future, not live in v1)

- Check the provider dashboard for the payment reference first: if the
  provider has no record of the payment, the customer did not pay and
  there is nothing to fix on our side.
- If the provider shows the payment as successful, check the callback:
  `POST /api/payments/{driver}/callback` is rate-limited and verifies
  the signature **and** confirms status/amount/currency with the
  provider server-side before issuing tickets. A callback that fails
  either check is rejected and audited (`payment.callback_rejected` /
  `payment.callback_unverifiable`).
- See `docs/PAYMENT_GATEWAYS.md` for the go-live checklist and the
  reconciliation step (provider settlement reports vs `payments` rows).

## 6. What NOT to do (any incident)

- **Never delete live data by hand.** No `DELETE` or `UPDATE` in
  phpMyAdmin against `validation_events`, `audit_logs`, `tickets`,
  `orders`, `ticket_types` or `devices`. The audit log is append-only;
  scan rows are evidence. If data is wrong, fix the process and record
  the correction — do not rewrite history.
- **Never deploy during a live event without the owner's explicit call.**
  A deploy mid-event is how a small incident becomes a stopped gate.
  The Git deployment is currently pointed at the test folder
  (see §1) — do not "quickly" repoint it during an event.
- **Never change `.env` secrets on live without recording the new
  values** (password manager) and verifying the site afterwards.
  Rotating `TICKET_QR_SECRET` invalidates every outstanding QR;
  changing `OFFLINE_SNAPSHOT_SIGNING_SECRET_KEY` invalidates every
  downloaded snapshot.
- **Never edit the live database to "fix" a scan, a ticket or an order.**
  Use the API routes in §3.1 and `docs/RUNBOOK_REFUND.md`. If no route
  exists for the fix you want, the fix does not exist yet — escalate.
- **Never promise a customer a refund, a re-entry or a ticket at the
  gate on the system's behalf.** Only the organizer/admin refund path
  and the override path exist, and both are audited to a named person.

## 7. Who to contact

| Situation | Contact |
|---|---|
| Any incident at a live event | The event's organizer, then the owner (Super Admin) |
| Site/hosting down, PHP/DB errors, backups | Hostinger support via hPanel (quote the failing check and the log lines) |
| Suspected oversell, duplicate-entry dispute, payment mismatch | The owner — this is a code-level or money question, not a gate fix |
| Uptime hook woke but the site looks fine | Check the hook state first (`~/hooks/state/tickabo-uptime/state.json`); a single failed poll is silent by design |

Direct contact details (phone/email) for the owner and organizers are
not in the repo docs — **to be confirmed** and filled in here. Until
then, the organizer is reached through the channel the event was
planned on, and the owner through the project chat.

## 8. After the incident

1. Write down what happened, when, what you checked, what you changed,
   and what the organizer was told. Keep it with the project files.
2. Verify the fix with the smoke test (`/` JSON, `/scanner` 200,
   `/api/events` 200, one test scan) — not just "the page loads".
3. If the incident exposed a gap in this runbook, update the runbook
   the same day while it is fresh.
4. If a restore was involved, follow `docs/BACKUP_RESTORE.md` §2
   (re-apply later deploys, check the cron, tell the organizers what
   was restored and to which point in time).
