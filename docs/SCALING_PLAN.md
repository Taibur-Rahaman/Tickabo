# Tickabo — Scaling Plan (PM document, v1.0 — 2026-11-23)

Status: **live v1 deployed** at https://tickabo.replypilotai.shop/ (Laravel 13 monolith + PWA scanner,
Hostinger Cloud Startup, 4 CPU / 4 GB RAM, MySQL on the same box). Phone-tested 2026-11-23:
online scan, offline scan + sync, and duplicate rejection all verified on a real phone.

This plan answers: what breaks first as Tickabo grows, what we fix now, what we fix later,
and how we scale vertically first and horizontally only when vertical stops working.
Numbers marked ~ are estimates to verify with a load test (Phase 1), not measurements.

## 1. Where we are (verified, 2026-11-23)

- Single server, single MySQL database, no Redis, no queues, no CDN, no separate worker.
- Synchronous everything: `tickabo:run-due` every minute drives reservation expiry.
- Deploy: manual zip upload via File Manager (no CI/CD, no Git deploy connected).
- Mail: not configured — password-reset tokens are created but delivered nowhere.
- Backups: **done 2026-11-24** — Hostinger daily automated backups at 22:20
  (files + `u661931912_tickabo`, ~44 days restorable, one-click restore),
  restore-tested once (see `docs/BACKUP_RESTORE.md`). No custom backup
  script: `shell_exec` is disabled in server PHP, so mysqldump cannot run
  from the app. Secrets live only in the server `.env` + hPanel — copy them
  to the password manager by hand.
- Cron: Hostinger cron jobs created during deploy never fired in that window; migrations ran
  through a one-time script instead. Cron firing is UNVERIFIED — must be proven (Phase 1).
- Known code gaps (fixed by Task 7): no first-admin bootstrap, no device key update endpoint,
  no staff assignment pick-list endpoint.

## 2. What scales, and what breaks first

| Dimension | Now | Breaks when | First symptom |
|---|---|---|---|
| Gate scans | ~tens/sec fine | Big-event entry rush, many gates at once | Slow verdicts, camera queue pile-up |
| Ticket sales | Small orders fine | Flash-sale rush on one event | Oversell lock contention, slow checkout |
| Data | Thousands of rows | ~100k+ tickets / audit rows | Slow organizer reports, big snapshot payloads |
| Snapshot download | Small | Large events (10k+ tickets) | Slow snapshot, old phones struggle |
| Team | 1 organizer, 1 device | Many organizers, many staff/devices | Admin toil, device onboarding friction |
| Features | Simulated pay, no mail | First real paid event | No money in, no ticket emails out |

The bottleneck is almost always the same box: PHP workers + MySQL share 4 CPU / 4 GB.
The scan path is one indexed write per scan; the sale path is one locked inventory row per
order. Both are cheap individually — volume and concurrency are what hurt.

## 3. Vertical scaling plan (primary path — stay on Hostinger)

Vertical = a bigger box on the same plan family. No architecture change, no migration risk,
~15 minutes per step (resize + verify). This is the right first move at every stage until
a single box genuinely cannot hold the load.

Ladder (Hostinger Cloud Hosting):
1. **Cloud Startup (current)** — 4 CPU / 4 GB RAM / 100 GB. Good for: first real events,
   up to ~a few thousand tickets per event, tens of concurrent scans.
2. **Cloud Professional** — more CPU/RAM on the same setup. Move when: sustained CPU > 70%
   during an event, or p95 scan verdict > 2 s, or sales rush queues.
3. **Cloud Enterprise** — top of the Hostinger cloud ladder. Move when Professional saturates.
4. **Beyond Enterprise → horizontal (Section 4).** Hostinger cloud tops out here; do not try
   to stretch a single box past this.

Rules: upgrade on MEASURED triggers (CPU, p95 latency, failed/queued scans), not on a date.
After each resize, re-run the smoke test (homepage, /scanner, one test scan) before the next event.
Keep the app stateless-ready even while vertical: no local files the app depends on except
`storage/` (logs, cache) — uploads, if any, must go to object storage later, never local disk
as a source of truth.

## 4. Horizontal scaling plan (only when vertical tops out)

Trigger: Cloud Enterprise saturates during real events, OR we need redundancy (one box dying
must not kill a live event), OR multiple regions. Do not build this speculatively.

- App: 2+ identical Laravel servers behind a load balancer; deploys via Git, not zip upload.
- Database: managed MySQL (primary + read replica for reports); audit/scan tables are the
  fastest growers — archive or partition them by event/month before they slow reports.
- Cache/queues: Redis for cache + queue driver (replaces database queue); queue workers for
  emails, receipts, and post-event reports — never on the web request path.
- Assets: object storage + CDN for the PWA shell and any event images.
- Sessions/tokens: Sanctum tokens already live in the DB (good — no sticky sessions needed).
- Snapshots: generated per event/gate; large events get paged/delta snapshots instead of one
  giant payload (only if a real event proves the payload too big).
- Hosting then is a VPS/cloud account (not Hostinger shared/cloud) — budget and run it as its
  own decision, not as part of this plan.

## 5. Phase 1 — fix now (v1 hardening, before the first real paid event)

1. **Task 7 (Claude):** bootstrap commands (`tickabo:make-super-admin`,
   `tickabo:make-organizer`), device key update endpoint, `GET /api/scanner/assignments`
   + PWA picker. Removes all three phpMyAdmin workarounds found on launch day.
2. **Prove the cron fires.** Create a Hostinger cron running `php artisan tickabo:run-due`
   every minute and verify reservation expiry actually runs (expiry is the load-bearing scheduled job;
   without it, unpaid reservations never release). If Hostinger cron will not fire reliably,
   switch the trigger to an external uptime monitor hitting a lightweight endpoint, or a
   1-minute cron on another host — decide on evidence, not hope.
3. **Mail (SMTP).** Configure a real sender before any real user registers: password reset,
   ticket delivery (A2: account page + email link), refund notices. Hostinger email or a
   transactional provider; verify a reset email end-to-end.
4. **Backups (OD-024 — PM decision).** RPO 24 h, RTO ~4 h. Daily automated MySQL dump +
   weekly file backup, stored OFF the server (separate Hostinger storage or external).
   Restore-tested once before the first real event, then quarterly. Document the restore steps.
   **Done 2026-11-24: Hostinger daily backups already cover this (see `docs/BACKUP_RESTORE.md`).**
5. **Git deploy.** Connect Hostinger Git deployment to `main` (or a deploy script) so updates
   stop being manual zip uploads. Keep the manual path as fallback.
6. **Monitoring.** Uptime check on `/` and `/scanner` (5-min interval) + an alert the owner
   actually sees; weekly glance at error logs and slow queries. No new vendor until volume
   justifies it.
   **Done 2026-11-24: uptime hook `tickabo-uptime` polls both endpoints every 5 min,
   alerts after 2 consecutive failures (once per outage) + on recovery; weekly log-glance
   cron Mondays 10:00 (reports only if something needs attention). All wake/silent/recovery
   branches hand-tested.**
7. **Load test (estimates → measurements).** Against a staging copy (never the live DB):
   500 concurrent ticket purchases on one event; 100 scans/sec across gates; one 10k-ticket
   snapshot download on a cheap Android phone. Record p95s; they set the real upgrade triggers.
   **Done 2026-11-24 (see `docs/` load-test record in goal hidden_files): all three scenarios
   PASS on a VM staging copy — 500 concurrent purchases, no oversell (exactly 500 + 100 clean
   409s at the boundary); 1000 scans = exactly 200 valid + 800 already_used; 10k snapshot
   201–249 ms, 1.6 MB, signature valid. CPU stayed 42–49% (trigger >70% not hit). Bottleneck
   is PHP worker count (6 workers → ~40 req/s, burst p95 ~2.8 s queueing; no-queueing p95
   ~130–260 ms). CORRECTED 2026-11-25: the "6 workers" figure was the VM staging copy's stock
   Ubuntu PHP-FPM (pm.max_children = 5), NOT the live server — Hostinger publishes 100 PHP
   workers for Cloud Startup and runs LiteSpeed+LSAPI (no PHP-FPM, nothing to raise). ACTION
   before a big event: re-test the burst against LIVE (staging numbers do not measure live)
   and use the free 24 h Plan Boost on the event day (see §6, OD-028). Cheap-Android
   phone snapshot check still pending.**

## 6. Phase 2 — first real event (payment + product decisions)

- **Payment gateway (A1 — PM recommendation: SSLCommerz).** The adapter boundary already
  exists; v1 stays SIMULATED until the gateway is wired, tested with a real (small) payment,
  and the refund path is proven end-to-end. bKash/Nagad/cards ride inside SSLCommerz; direct
  bKash/Nagad integrations are a later option, not the first one. Confirm SSLCommerz pricing
  and settlement timing before announcing ticket sales.
- **Ticket delivery (A2):** account page download + email link (already the design). No
  SMS/WhatsApp in this phase.
- **Complimentary tickets (OD-019 — PM decision).** Organizer-only, zero-price ticket type,
  fully audited, no discount codes in v1. A free ticket is a normal ticket with price 0 —
  same validation, same anti-duplicate rules, no special path.
- **Timezone (OD-023 — PM decision).** Store everything in UTC; display in the event's
  timezone. The public list `?from=`/`?to=` filters mean a whole UTC day — document that on
  the listing, and revisit only if an organizer reports confusion.
- **Offline conflicts (OD-007 — PM decision).** Keep the implemented rule: earliest authentic /
  authorized consumption wins; both conflicting records are flagged for review, never silently
  dropped. No wording change needed beyond what the code already does.
- **PWA vs native (OD-025 — PM decision).** PWA-only for v1 and Phase 2. A native app only if
  a real gate proves the browser cannot do something (hardware scanner, background sync the
  PWA cannot cover). Revisit after three real events.
- **Device onboarding (OD-013).** Keep the current flow: organizer requests, Admin/Super Admin
  approves. Lost-device recovery = revoke the old device, register the new one, re-assign —
  document it as the runbook, no new feature.
- **High-traffic readiness (OD-028 — PM decision, assessed 2026-11-25 from the Rail Sheba /
  Eid-rush video model; full assessment in the goal workspace `HIGH_TRAFFIC_MODEL.md`).** A
  sudden rush when a big event launches is the realistic risk, not Eid-scale traffic (33 lakh
  clicks / 15 min is far beyond this hosting). The two most important pieces of that model are
  ALREADY in place and need no build: pessimistic locking on the ticket_type row
  (`SELECT ... FOR UPDATE` + conditional UPDATE + CHECK constraint — no oversell proven at 500
  concurrent purchases) and the TTL hold (15-min reservation, per-minute expiry cron, no DB
  lock held during payment). What a big launch still needs, in order: (1) **live burst
  re-test** before the event (staging numbers do not measure live); (2) **bot / rate-limit
  protection** on order-create and checkout (rate limits first; virtual waiting room / CAPTCHA
  only if a launch needs it); (3) **event-list caching** so a search wave does not hit the main
  DB (the cheap alternative to a read replica at this scale); (4) **free 24 h Plan Boost** on
  the event morning (hPanel Resources Usage → Boost resources, once a month free).
  Deliberately NOT now: read replica (Phase 3, on evidence), bitmask (no seats/segments in
  Tickabo), a separate optimistic-lock mode (pessimistic stays), changing the 15-min hold to 10
  (bKash/Nagad PIN+OTP needs the time).
- **Settlement — platform-held balance + payout requests (OD-029 — owner decision,
  2026-11-25).** Customer payments go to the platform, never directly to the organizer (the
  platform owns the gateway merchant account). Each organizer has a balance on the platform; the
  organizer requests a payout during the event or after it ends, and the platform disburses from
  that balance. Refunds are executed by the platform from the organizer's balance (organizer
  initiates the refund for their event; Super Admin arbitrates disputes). **Platform fee: 10% of
  the ticket price (gross order value) — owner decision, 2026-11-25 — deducted FIRST from the
  main amount, then the gateway charge, then the remainder goes to the organizer** (e.g. a
  ৳2,500 ticket: platform ৳250 first, then the gateway charge at the chosen gateway's rate,
  organizer gets the rest). Builds after Task 9
  (real gateway). Still open: payout method (bKash/Nagad/bank),
  minimum payout, payout timing/SLA, refund-when-balance-insufficient rule, fee treatment on
  refunds, the exact gateway rate (set when the gateway is picked).
- **Gate staff onboarding — organizer approves, one code, rest automatic (OD-030 — owner
  decision, 2026-11-25).** The process must be 1–2 steps, understandable by a non-technical
  user. Flow: (1) the organizer issues one Gate Code for the event+gate — issuing the code IS
  the approval of that staff member; (2) the staff member opens the scanner and enters the code
  once — account link, assignment to event+gate, device registration and snapshot download then
  happen automatically. Device trust stays cryptographic (per-device keypair, server verifies
  every sync). The organizer can revoke the code or remove staff at any time. Admin/Super Admin
  device approval remains only for exceptional cases (lost/stolen device recovery).

## 7. Phase 3 — growth (only on evidence)

- Redis queue + workers (emails, receipts, reports off the request path).
- Read replica or archived audit/scan tables when organizer reports slow down.
- CDN + object storage for assets.
- Multi-organizer billing/settlement reporting (only when a second paying organizer exists).
- Native scanner app (only per OD-025 trigger above).
- Horizontal hosting (Section 4) when vertical tops out.

## 8. What we deliberately do NOT do yet

- No Redis, no separate queue worker, no microservices, no Kubernetes — the monolith is the
  scaling strategy until measurement says otherwise.
- No second payment gateway, no SMS/WhatsApp delivery, no resale/transfer market (A8 stays OFF).
- No multi-region, no read replicas, no CDN — all Phase 3, on evidence.
- No bitmask / seat-segment model — Tickabo has no seat numbers or route segments (general
  admission by ticket type). No optimistic-lock mode alongside pessimistic locking. No change
  of the 15-minute reservation hold to 10 minutes (OD-028).
- No speculative performance rewrites. The race tests already prove no oversell and exactly one
  entry per QR; do not "optimise" them without a measured bottleneck.

## 9. Runbooks the owner needs (write once, keep in repo docs)

- Deploy: Git deploy steps + manual zip fallback + smoke test.
- Bootstrap: `tickabo:make-super-admin` / `tickabo:make-organizer` usage (see Section 10 below and `AUTH_RBAC.md` §7).
- Device lost/stolen: revoke → register → re-assign.
- Backup restore: dump location, restore command, verification query.
- Incident: site down / scans failing at a live gate (offline mode is the fallback — snapshot
  + queue keeps gates running; sync when back online).
- Refund: organizer/admin refund path + what the customer sees.

## 10. Bootstrap (implemented in Task 7)

On a fresh deploy, after `php artisan migrate --force`, run on the server (SSH or a one-time script):

```
php artisan tickabo:make-super-admin owner@example.com --name="Owner"
php artisan tickabo:make-organizer "Organizer Name" --user-email=organizer@example.com --user-name="Organizer"
```

Both are idempotent, so re-running them is safe. A generated password is printed once only: store it in the password manager, then change it after the first login. They replace the phpMyAdmin inserts used on launch day.

Device onboarding without phpMyAdmin:
1. The phone opens `/scanner` and shows its public key.
2. The organizer or admin registers the device (`POST /api/admin/devices`, with `public_key` if available) and an admin approves it.
3. If the key came later, an admin sets it with `PATCH /api/admin/devices/{device}`.
4. Staff then pick their event and gate from the scanner's assignment list (`GET /api/scanner/assignments`).
