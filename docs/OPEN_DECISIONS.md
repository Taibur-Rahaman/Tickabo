# Open Decisions Register

Use this file as the decision log. A status of **Approved** means the project owner explicitly approved the direction; **Proposed** is not approval.

## Decisions reported as approved

| ID | Topic | Current decision | Notes |
|---|---|---|---|
| OD-001 | Application stack | Laravel modular monolith + PWA direction | Verify actual hosting capabilities before final architecture lock. |
| OD-002 | Database | MySQL/MariaDB depending on hosting support | Confirm version, transaction behavior, and operational access. |
| OD-008 | QR identity | Opaque credential; no PII; Ticket ID is not secret | Construction decided in OD-014 / A6 (Task 4). |
| OD-009 | Offline trust | Approved device + fresh snapshot | Snapshot freshness TTL remains open. |
| OD-010 | v1 offline sync | Local consume + central sync; peer/mesh deferred | No promise of coordination between disconnected devices. |
| OD-011 | Conflict retention | Retain both conflicting offline events | Reconciliation rule must be explicitly documented; never silently delete the non-authoritative event. |

**Payment:** use an adapter boundary and choose the gateway later. This is the current planning direction; do not assume a specific provider is approved.

## Owner-approved v1 decisions (2026-11-23)

| # | Topic | Decision | Resolves |
|---|---|---|---|
| A1 | Payment v1 | SIMULATED only, behind the adapter boundary. Later suggestion: SSLCommerz (bKash/Nagad/cards). | OD-003/OD-006 for v1 |
| A2 | Ticket delivery v1 | Account page download + email link. No SMS/WhatsApp. | OD-004 |
| A3 | Recent scans | No 60-second window. Scanner lists ALL scans with time, ticket, gate, staff/device, result. First scan wins; later scans are rejected but listed. | OD-016 |
| A4 | Offline snapshot TTL | 24 hours max. Older = online-only or manual staff approval. | OD-012 |
| A5 | Event ID | Public `EV-XXXXXX` (random, non-sequential, not secret) + internal UUID. | OD-015 |
| A6 | QR credential | Opaque, secret-keyed, deterministic token; stored only as SHA-256; no PII; public Ticket ID is not the credential. **Construction decided (PM, 2026-11-23, Task 4):** `raw = base64url(first 32 bytes of HMAC-SHA256(TICKET_QR_SECRET, ticket_id + ':' + version))` (43 chars). The server re-derives it to re-show the QR on the owner's account page; a version bump (rotate) cancels the old QR. Replaces the Task 1 random/plain-SHA-256 construction. | OD-014 |
| A7 | Refund/cancel v1 | No self-serve refund. Organizer/Admin only; ticket becomes refunded, validation blocked, audited. | OD-018 (partial) |
| A8 | Transfer/resale, assigned seating | OFF in v1. General admission by ticket type. | OD-018, OD-022 |

Still open after Task 1: OD-007 comparator wording (see README "Offline conflict rule as implemented"), OD-013 key provisioning UX and lost-device recovery, OD-019 complimentary tickets, OD-023/024/025, and the delivery-vs-hash-only question below.

**Resolved in Task 4 (A2 vs A6):** the hash-only credential could not be shown twice. The QR is now HMAC-derived (A6 row above), so the account page re-derives the same QR from the stored ticket id and active version; nothing raw is stored. Offline snapshots and the scanner still use only the stored hash.

## Blocking decisions

| ID | Decision needed | Why it matters | Suggested owner/status |
|---|---|---|---|
| OD-003 | Payment gateway and server-side verification contract | Callback signature, status query, refund support, reconciliation | **Decided in part (PM, Task 8, OD-026):** the contract is decided: a driver must verify the callback signature AND confirm status, amount and currency with the provider server-side before returning a `VerifiedPaymentEvent`; refunds go through `RefundsPayments` with an idempotency key; reconciliation is on the go-live checklist (docs/PAYMENT_GATEWAYS.md). Still open: which provider. |
| OD-004 | Customer ticket delivery method | Email, SMS, WhatsApp, download, account page, or combination | Product owner — Open |
| OD-005 | Event, order, ticket, and payment state machines | Prevents ambiguous transitions and invalid issuance/refund behavior | Product owner + engineering — Open |
| OD-006 | Payment adapter details and failure/refund behavior | Adapter boundary is planned; exact provider and contract remain open | **Decided in part (PM, Task 8, OD-026):** adapter boundary built (driver registry, capabilities, per-payment provider, generic callback route); provider refusal of a refund rolls the refund back (422); drivers without refund support keep manual refund records. Still open: provider choice, fees, settlement, partial refunds. |
| OD-007 | Offline conflict authenticity/ordering comparator | Required before authoritative reconciliation behavior can be specified | Security/engineering — Blocking |
| OD-012 | Offline snapshot freshness TTL | Determines how long disconnected validation is allowed | Product owner + security — Blocking |
| OD-013 | Device enrollment, approval, key provisioning, revocation | Determines trust and recovery of scanner devices | **Partly decided (PM, 2026-11-23):** an Organizer may request device registration for their own organizer only (device starts `pending`); approval and revocation are Admin (explicit `devices.manage` grant) / Super Admin only; a revoked device can never be re-approved, a new device must be registered. Key provisioning (Task 7): key at registration or later via `PATCH /api/admin/devices/{device}` (admin only, audited by fingerprint). Lost-device recovery runbook: revoke, register new, re-assign (SCALING_PLAN §6). |
| OD-014 | QR credential format, entropy, signing, rotation, lookup | Security-critical implementation detail | **Decided (PM, 2026-11-23):** HMAC-SHA256 keyed with `TICKET_QR_SECRET`, input `ticket_id:version`, 256-bit output base64url-encoded; SHA-256 hash stored and looked up; rotation = version bump. See A6. Open: secret rotation procedure (changing the secret invalidates every outstanding QR). |
| OD-015 | Event ID/public code format | Display, URL, enumeration resistance, integrations | Product owner — Open |
| OD-016 | Recent-scan protection window and override UX | Scanner behavior and staff workflow | Product owner — Open |
| OD-017 | Organizer event publication/approval process | Trust, moderation, and platform operations | **Decided (PM, 2026-11-23):** organizers publish their own events (no platform approval step in v1). Publishing needs at least one active ticket type with total_quantity > 0 and a sale window. Unpublish is blocked (422) once any ticket is sold; cancel only when nothing is sold (422 otherwise); cancelled events are never public and cannot be republished. Publish/unpublish/cancel are audited. Implementation also blocks unpublish/cancel while orders are awaiting payment. |
| OD-018 | Ticket transfer, resale, cancellation, refund policy | Affects ticket lifecycle and validation | Partly decided: refunds per A7/Task 4. **Override (PM, 2026-11-23, Task 5):** manual override is `admit` only, by Super Admin or an Admin with an explicit `validation.override` grant, with a reason (min 10 chars). It applies only to an already_used / invalid / wrong_event / ticket_not_active scan whose ticket is still `issued` and belongs to that event; it consumes through the normal scan path and creates a new `mode=override` validation event pointing at the original (`override_of`, unique). No override may admit a refunded/cancelled/revoked ticket, and no override may un-consume a ticket in v1. Transfer/resale still OFF (A8). |
| OD-019 | Complimentary tickets, discounts, and zero-price policy | Pricing and abuse prevention | Product owner — Open |
| OD-020 | Staff assignment across events/gates | Determines RBAC scope and shift workflow | **Decided (PM, 2026-11-23, Task 5):** one assignment = one staff user + one event + one gate + one device, with an optional shift window (starts_at/ends_at, UTC). A staff user may hold assignments on several events/gates (one row each). Only the event's organizer (or an Admin with a platform-wide `staff.manage` grant, or Super Admin) creates or revokes them; the assignee must hold the staff role and the device must be approved and belong to the event's organizer (or the platform). Revocation takes effect on the next scan. |
| OD-021 | Maximum scale assumptions | Hosting, indexing, caching, queue, and load-test targets | Product owner — Open |
| OD-022 | Assigned seating and ticket-type behavior | Inventory model and customer checkout | Product owner — Open |
| OD-023 | Event timezone and schedule semantics | Event start/end and scan windows | Product owner — Open |
| OD-024 | Backup, restore, RPO/RTO targets | Operational recovery | Product owner — Open |
| OD-025 | PWA-only vs native scanner app | Device storage, installation, background sync, hardware support | Product owner — Open |
| OD-026 | Payment gateway module | Lets a provider be added or switched without touching Orders/Tickets/Validation/Inventory | **Decided (PM, Task 8):** `PaymentGatewayManager` registry in `App\Modules\Orders\Payments`. Config `payments.drivers.<name>.*` (class + its settings), selector `payments.driver` / `PAYMENT_DRIVER`; `payments.simulated.secret` read as a fallback for one release. Unknown or mis-declared drivers throw (no fallback to simulated). Each driver declares `supportsRefunds()`, `supportsServerVerification()`, `flow()`; PaymentService refuses events from unregistered/unverifiable drivers and RefundService calls the provider only when the payment's own driver supports refunds. `payments.provider` is set on every payment. Generic callback route `POST /api/payments/{driver}/callback`. Simulated is the only live driver (refunds unsupported, manual records). Guide: docs/PAYMENT_GATEWAYS.md. |
| OD-027 | Event Host activity and approval history | Organizers need to read who approved or changed what on their resources | **Decided (PM, Task 8):** read-only endpoints over the existing append-only `audit_logs`: `GET /api/organizer/activity`, `GET /api/organizer/events/{event}/activity` (404 for anyone else's event), `GET /api/admin/activity` (Super Admin or explicit `admin.activity.view`). Organizer visibility is resolved at query time from the row's resource (no schema change, no rewriting of audit rows); unresolvable rows, including user rows, are hidden from organizers. New permissions: `activity.view` (organizer default), `admin.activity.view` (admin grant). **Approval actions:** `device.approved`, `device.revoked`, `device.key_updated`, `staff.assigned`, `staff.revoked`, `event.published`, `event.unpublished`, `event.cancelled`, `order.refunded`, `validation.override_admit`. **General activity:** everything else AuditLogger records, e.g. `event.created`/`updated`, `ticket_type.*`, `gate.*`, `device.registered`, `order.created`/`cancelled`/`expired`, `payment.*`, `tickets.issued`, `ticket.rotated`, `snapshot.issued`, `validation.offline_conflict`, `sync.*`, `organizer.access_denied`, `organizer.created`. Scans themselves are in `validation_events` (scan history endpoint), not the audit log. Details: AUTH_RBAC.md "Activity history". |
| OD-028 | High-traffic readiness (Eid-rush model) | A sudden rush when a big event launches could overwhelm the server; the Rail Sheba video model was assessed 2026-11-25 | **Decided (PM, 2026-11-25):** the two most important pieces of that model are already in place — pessimistic locking on the ticket_type row (`SELECT ... FOR UPDATE` + conditional UPDATE + CHECK constraint) and the 15-min TTL hold with per-minute expiry (no DB lock held during payment). Before a big event: (1) re-test the burst against LIVE (staging numbers do not measure live); (2) rate limiting on order-create/checkout (virtual waiting room / CAPTCHA only if a launch needs it); (3) event-list caching instead of a read replica at this scale; (4) free 24 h Plan Boost on the event morning. Deliberately NOT now: read replica (Phase 3, on evidence), bitmask (no seats/segments in Tickabo), a separate optimistic-lock mode (pessimistic stays), changing the 15-min hold to 10. Details: docs/SCALING_PLAN.md §6; full assessment in the goal workspace `HIGH_TRAFFIC_MODEL.md`. |
| OD-029 | Payment settlement: platform-held balance + payout requests | Customer payments must not go to the organizer directly; the platform holds the money and disburses on request | **Decided (owner, 2026-11-25):** all customer payments go to the platform (the platform owns the gateway merchant account). Each organizer has a balance on the platform. The organizer may request a payout during the event or after it ends; the platform disburses from that balance. Refunds are executed by the platform from the organizer's balance (organizer initiates the refund for their event; Super Admin arbitrates disputes). This supersedes the earlier PM suggestion that the organizer refunds directly. **Decided 2026-11-25: platform fee is 10% of the ticket price (gross order value)** — e.g. a ৳2,500 ticket gives the platform ৳250 and the organizer ৳2,250. Still open: payout method (bKash/Nagad/bank), minimum payout, payout timing/SLA, refund-when-balance-insufficient rule, fee treatment on refunds, whether the gateway fee is inside or outside the 10%. Depends on Task 9 (real gateway) — settlement is built after the gateway. Details: docs/SCALING_PLAN.md §6. |
| OD-030 | Gate staff approval + one-code automatic onboarding | The staff/device onboarding process is too complex for non-technical users; it must be 1–2 steps and automatic | **Decided (owner, 2026-11-25):** the event organizer approves gate staff (changes OD-013 for staff approval). Simplified flow (2 steps): (1) organizer issues one Gate Code for the event+gate — issuing the code IS the approval; (2) staff opens the scanner and enters the code once — account link, assignment to event+gate, device registration and snapshot download then happen automatically. Device trust stays cryptographic: the phone generates its own keypair and the server verifies signatures on every sync; approval of the PERSON is the organizer's, approval of the DEVICE is automatic once the staff is signed in and organizer-approved. Organizer can revoke the code or remove staff at any time. Still open: exact code format/expiry, code-leak handling (revoke + reissue). Details: docs/SCALING_PLAN.md §6. |

## Conflict policy

Both offline validation events are retained permanently. During reconciliation, the system determines the authoritative consumption according to the documented validation ordering/authenticity rules. The later conflicting event is not silently deleted; it becomes a conflict/rejected/reviewable event with a complete audit trail.

Device wall-clock timestamp alone must not decide the winner because clocks can drift or be manipulated. The comparator may consider authenticated device identity, signed event sequence/counters, snapshot/version provenance, server receipt order, and other verified evidence, but the final rule must be reviewed and approved before implementation.

## Decision template

For each resolved item, record:
- Decision and rationale
- Status and approval date
- Alternatives considered
- Security/privacy/data implications
- Documents requiring updates
- Tests/acceptance criteria