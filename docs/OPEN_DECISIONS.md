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

Still open after Task 1: OD-007 comparator wording (see README "Offline conflict rule as implemented"), OD-013 key provisioning UX and lost-device recovery, OD-019 complimentary tickets (decided in Task 11), OD-023/024/025, and the delivery-vs-hash-only question below.

**Resolved in Task 4 (A2 vs A6):** the hash-only credential could not be shown twice. The QR is now HMAC-derived (A6 row above), so the account page re-derives the same QR from the stored ticket id and active version; nothing raw is stored. Offline snapshots and the scanner still use only the stored hash.

**Task 10 implementation (2026-11-25):** delivery = account page + one email per order, as decided in A2.
- The email is sent at issuance, after the issuing transaction commits (verified payment, or zero-total order per OD-019), to the order owner only. It carries each ticket's details, its QR (same value as the account page) and a link to the authenticated account page keyed by the public ticket code.
- A mail failure never blocks, fails or rolls back issuance. Tickets are always on the account page.
- Per-ticket status `email_status` = pending | sent | failed (NULL for tickets issued before Task 10).
- Retry is deduped on ticket id: a ticket marked `sent` is never emailed again. Resend is the operator command `tickabo:resend-ticket-email` (one order, or `--all-failed`), rate limited per order per hour. No customer resend button in v1.
- QR images come from a small in-house encoder (no new dependency, no GD); see TICKET_SYSTEM_SPEC.md §7.1.
- **Task 24 (2026-11-26):** the account page the ticket emails link to exists now — `GET /account/tickets/{code}` (TICKET_SYSTEM_SPEC.md §7.1). Holder-only themed rendering, same as `GET /api/tickets/{code}/view`; anonymous visitors get the in-page sign-in shell (there is no standalone sign-in page in the repo), and another user's ticket or an unknown code answers 404.

**Task 23 (2026-11-26):** the `GET /reset-password` page the reset email links to exists now — the link no longer 404s. Public shell; the form posts to the existing `POST /api/auth/password/reset`, token read from the query string at submit time and never rendered or logged by the page. No sign-in page exists in the repo yet, so a successful reset shows the API's message as plain text with no sign-in link.
- Open for later: queued delivery (Phase 3), PDF attachment (only if the owner asks), a customer resend action, and whether the scheduler should run `--all-failed` automatically.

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
| OD-017 | Organizer event publication/approval process | Trust, moderation, and platform operations | **Decided (PM, 2026-11-23):** organizers publish their own events (no platform approval step in v1). **SUPERSEDED for event creation by OD-037 (owner, 2026-11-27 ~04:44 +06): opening a new event now needs platform approval + an admin-set fee — see OD-037 below.** Publishing needs at least one active ticket type with total_quantity > 0 and a sale window, and at least one active gate (Phase 3A BASE, 2026-12-05: without a gate no staff can be assigned and no Gate Code can be issued, so the event could never validate a ticket). Unpublish is blocked (422) once any ticket is sold; cancel only when nothing is sold (422 otherwise); cancelled events are never public and cannot be republished. Publish/unpublish/cancel are audited. Implementation also blocks unpublish/cancel while orders are awaiting payment. |
| OD-018 | Ticket transfer, resale, cancellation, refund policy | Affects ticket lifecycle and validation | Partly decided: refunds per A7/Task 4. **Override (PM, 2026-11-23, Task 5):** manual override is `admit` only, by Super Admin or an Admin with an explicit `validation.override` grant, with a reason (min 10 chars). It applies only to an already_used / invalid / wrong_event / ticket_not_active scan whose ticket is still `issued` and belongs to that event; it consumes through the normal scan path and creates a new `mode=override` validation event pointing at the original (`override_of`, unique). No override may admit a refunded/cancelled/revoked ticket, and no override may un-consume a ticket in v1. Transfer/resale still OFF (A8). |
| OD-019 | Complimentary tickets, discounts, and zero-price policy | Pricing and abuse prevention | **Decided (PM, SCALING_PLAN §6; built in Task 11):** complimentary tickets are organizer-only, a zero-price ticket type, fully audited; no discount, promo, percentage or partial-discount codes in v1. A free ticket is a normal ticket (same QR, validation, snapshot, first-scan-wins, override and refund rules). **Implementation choices:** (a) `ticket_types.is_complimentary` boolean, derived from the price on every write (price 0 ⇔ true; a client value is ignored) and enforced by CHECK `chk_ticket_types_price_kind`, which replaces `chk_ticket_types_price_positive`; returned as `is_complimentary` in organizer, public and create responses. (b) Creation uses the existing ticket-type endpoint and policy, so a customer or another organizer gets 404 (the Task 1 `denyAsNotFound` convention for that endpoint), not 403. (c) A zero-total order (every line free) never touches the payment module: no driver, no `Payment` row; it is `paid` on creation with `"payment": null` and its tickets are issued in the same transaction through `InventoryService::commit` + `TicketIssuer`. An order mixing free and paid lines is a normal paid order. (d) Issuance is idempotent per order; a repeated POST is a new order, as for paid types (no request idempotency key exists today). Free orders are capped only by `max_per_order` and stock. (e) Switching a type between free and paid is refused once any order exists for it, even after a full refund; other price changes keep the Task 3 rule (locked once sold or reserved). (f) Audit: `ticket_type.created` carries `is_complimentary`; zero-total orders record `order.created` and `tickets.issued` with `complimentary: true, payment: none`, actor = customer. |
| OD-020 | Staff assignment across events/gates | Determines RBAC scope and shift workflow | **Decided (PM, 2026-11-23, Task 5):** one assignment = one staff user + one event + one gate + one device, with an optional shift window (starts_at/ends_at, UTC). A staff user may hold assignments on several events/gates (one row each). Only the event's organizer (or an Admin with a platform-wide `staff.manage` grant, or Super Admin) creates or revokes them; the assignee must hold the staff role and the device must be approved and belong to the event's organizer (or the platform). Revocation takes effect on the next scan. |
| OD-021 | Maximum scale assumptions | Hosting, indexing, caching, queue, and load-test targets | Product owner — Open |
| OD-022 | Assigned seating and ticket-type behavior | Inventory model and customer checkout | Product owner — Open |
| OD-023 | Event timezone and schedule semantics | Event start/end and scan windows | Product owner — Open |
| OD-024 | Backup, restore, RPO/RTO targets | Operational recovery | Product owner — Open |
| OD-025 | PWA-only vs native scanner app | Device storage, installation, background sync, hardware support | Product owner — Open |
| OD-026 | Payment gateway module | Lets a provider be added or switched without touching Orders/Tickets/Validation/Inventory | **Decided (PM, Task 8):** `PaymentGatewayManager` registry in `App\Modules\Orders\Payments`. Config `payments.drivers.<name>.*` (class + its settings), selector `payments.driver` / `PAYMENT_DRIVER`; `payments.simulated.secret` read as a fallback for one release. Unknown or mis-declared drivers throw (no fallback to simulated). Each driver declares `supportsRefunds()`, `supportsServerVerification()`, `flow()`; PaymentService refuses events from unregistered/unverifiable drivers and RefundService calls the provider only when the payment's own driver supports refunds. `payments.provider` is set on every payment. Generic callback route `POST /api/payments/{driver}/callback`. Simulated is the only live driver (refunds unsupported, manual records). Guide: docs/PAYMENT_GATEWAYS.md. |
| OD-027 | Event Host activity and approval history | Organizers need to read who approved or changed what on their resources | **Decided (PM, Task 8):** read-only endpoints over the existing append-only `audit_logs`: `GET /api/organizer/activity`, `GET /api/organizer/events/{event}/activity` (404 for anyone else's event), `GET /api/admin/activity` (Super Admin or explicit `admin.activity.view`). Organizer visibility is resolved at query time from the row's resource (no schema change, no rewriting of audit rows); unresolvable rows, including user rows, are hidden from organizers. New permissions: `activity.view` (organizer default), `admin.activity.view` (admin grant). **Approval actions:** `device.approved`, `device.revoked`, `device.key_updated`, `staff.assigned`, `staff.revoked`, `event.published`, `event.unpublished`, `event.cancelled`, `order.refunded`, `validation.override_admit`. **General activity:** everything else AuditLogger records, e.g. `event.created`/`updated`, `ticket_type.*`, `gate.*`, `device.registered`, `order.created`/`cancelled`/`expired`, `payment.*`, `tickets.issued`, `ticket.rotated`, `snapshot.issued`, `validation.offline_conflict`, `sync.*`, `organizer.access_denied`, `organizer.created`. Scans themselves are in `validation_events` (scan history endpoint), not the audit log. Details: AUTH_RBAC.md "Activity history". |
| OD-028 | High-traffic readiness (Eid-rush model) | A sudden rush when a big event launches could overwhelm the server; the Rail Sheba video model was assessed 2026-11-25 | **Decided (PM, 2026-11-25):** the two most important pieces of that model are already in place — pessimistic locking on the ticket_type row (`SELECT ... FOR UPDATE` + conditional UPDATE + CHECK constraint) and the 15-min TTL hold with per-minute expiry (no DB lock held during payment). Before a big event: (1) re-test the burst against LIVE (staging numbers do not measure live); (2) rate limiting on order-create/checkout (virtual waiting room / CAPTCHA only if a launch needs it); (3) event-list caching instead of a read replica at this scale; (4) free 24 h Plan Boost on the event morning. Deliberately NOT now: read replica (Phase 3, on evidence), bitmask (no seats/segments in Tickabo), a separate optimistic-lock mode (pessimistic stays), changing the 15-min hold to 10. Details: docs/SCALING_PLAN.md §6; full assessment in the goal workspace `HIGH_TRAFFIC_MODEL.md`. |
| OD-029 | Payment settlement: platform-held balance + payout requests | Customer payments must not go to the organizer directly; the platform holds the money and disburses on request | **Decided (owner, 2026-11-25):** all customer payments go to the platform (the platform owns the gateway merchant account). Each organizer has a balance on the platform. The organizer may request a payout during the event or after it ends; the platform disburses from that balance. Refunds are executed by the platform from the organizer's balance (organizer initiates the refund for their event; Super Admin arbitrates disputes). This supersedes the earlier PM suggestion that the organizer refunds directly. **Decided 2026-11-25: platform fee is 10% of the ticket price (gross order value), deducted FIRST from the main amount; then the gateway charge; the remainder goes to the organizer** — e.g. a ৳2,500 ticket: platform ৳250 first, then the gateway charge (the chosen gateway's rate on the transaction amount, e.g. ~2.5% = ৳62.50 for SSLCommerz), organizer gets the rest (~৳2,187.50). (Owner corrected the order on 2026-11-25: platform first, gateway second — the earlier idea of gateway-first is NOT the rule.) **OD-045 (2026-11-28, PayStation only): the customer pays the gateway charge (`pay_with_charge=1`), so for PayStation the gateway-charge step drops out — the organizer's remainder is gross minus the 10% platform fee only.** Still open: payout method (bKash/Nagad/bank), minimum payout, payout timing/SLA, refund-when-balance-insufficient rule, fee treatment on refunds, the exact gateway rate (set when the gateway is picked). Depends on Task 9 (real gateway) — settlement is built after the gateway. Details: docs/SCALING_PLAN.md §6. |
| OD-030 | Gate staff approval + one-code automatic onboarding | The staff/device onboarding process is too complex for non-technical users; it must be 1–2 steps and automatic | **Decided (owner, 2026-11-25):** the event organizer approves gate staff (changes OD-013 for staff approval). Simplified flow (2 steps): (1) organizer issues one Gate Code for the event+gate — issuing the code IS the approval; (2) staff opens the scanner and enters the code once — account link, assignment to event+gate, device registration and snapshot download then happen automatically. Device trust stays cryptographic: the phone generates its own keypair and the server verifies signatures on every sync; approval of the PERSON is the organizer's, approval of the DEVICE is automatic once the staff is signed in and organizer-approved. Organizer can revoke the code or remove staff at any time. Still open: exact code format/expiry, code-leak handling (revoke + reissue). Details: docs/SCALING_PLAN.md §6. |
| OD-031 | Custom ticket themes | Organizers want tickets that match their event — different built-in themes plus a custom option | **Decided (owner, 2026-11-25):** the organizer can choose a theme for their event's tickets — several built-in themes plus a custom option (colours, banner/logo). Themes change only the ticket's look (account page + email); the QR credential, ticket data and validation never change. Still open: which built-in themes first, logo upload limits. Details: Phase 2 pack Task 15 (draft). |
| OD-032 | Validation after the event ends | A ticket for a past event still scanned valid — no event-time check at scan time | **Decided (owner, 2026-11-25; built in Task 16):** validation is blocked once now > `ends_at` + `validation_grace_minutes` (per event, default 120, organizer-set on create/edit, 0–1440), with a distinct `event_ended` result online, offline and in `validation_events`. The ticket is never deleted or changed by the cutoff; past-event history stays readable. Purchase after the event is a separate gap (not covered). Details: "OD-032 — implementation notes (Task 16)" below. |
| OD-036 | Order idempotency + per-customer cap on complimentary orders | A repeated `POST /api/orders` created a second order (no Idempotency-Key), so a customer could drain a free type by re-ordering `max_per_order` at a time | **Built (Task 18, PM brief 2026-11-25):** optional `Idempotency-Key` header on `POST /api/orders`, scoped per customer, remembered 24 h; a repeat returns the original order (201 + `Idempotent-Replayed: true`). A customer holds at most the type's own `max_per_order` tickets of one complimentary type across all their orders (422 beyond); paid types are not capped. Replays and cap refusals are audited. Supersedes OD-019 (d). Originally briefed as OD-033; renumbered OD-036 at merge because OD-033 was already used by Tasks 20 and 22. Details: "OD-036 — implementation notes (Task 18)" below. |
| OD-040 | Organizer dashboard: sample page before the full build | The organizer has an API but no dashboard UI; the owner approves one page before the other pages are built (sample-before-batch) | **Sample built, pending owner approval (2026-11-27):** `GET /organizer` = dashboard shell + the organizer's own events list, nothing else. Ticket types, gates, gate codes, staff, orders, scans, ticket themes and per-event gateways come only after the owner approves the sample. **Also records the owner's ruling of 2026-11-27 ~04:44 +06 on the OD-017 / OD-037 conflict: OD-037 stands (admin approval + a fee are required to open an event); OD-017 is superseded for event creation.** This sample builds no fee or approval behaviour. Details: "OD-040 — organizer dashboard sample" below. |
| OD-042 | Theme-select picker + per-class gradients (Fix 2) | Task 15 built the theme API but no page ever let anyone pick a theme, and no admin could change one; every ticket class should also get its own gradient in the same theme family | **Built (Fix 2, 2026-11-28; REVISED same day per owner clarification):** picker page `GET /organizer/events/{event}/theme` (organizer picks, admin changes from the same page — Super Admin or Admin with a platform-wide `events.theme` grant). The 5 built-ins are 5 DISTINCT full layouts, 1:1 with the owner's 5 design images (Purple Stub, Purple Full-Page, Maroon & Gold, Red & Black, White & Red) — not gradient swaps. `TicketThemes::gradientForClass()` gives General / VIP / VVIP / Premium / Early Bird each its own gradient (both stops are mixes of the theme's primary + accent); unseeded category names get a deterministic gradient, never an error. The HTML view renders the selected layout + the ticket's class gradient; the PDF download (Fix 1) reads the same contract (`TicketThemes::forEvent($event, $class)` + `gradientForClass()`). Details: "OD-042 — theme-select picker + per-class gradients (Fix 2)" below. |
| OD-049 | Gate–category binding | A VIP ticket scans valid at the General gate and vice versa — no link between a ticket category and the gates that admit it | **Decided (owner, 2026-12-05; built):** the organizer assigns gates per ticket category before publishing (pick existing gates); the gate number is printed on the ticket + PDF; scanning enforces the binding online, in the offline snapshot, and again on offline sync (server is authoritative). One gate admitting several categories is the organizer's permission — the binding rows for that gate, held by the staff account assigned to it; no second permission table. An event with no bindings at all keeps scanning (legacy). A gate with bindings cannot be deleted. Details: "OD-049 — gate–category binding" below. Closes mismatch #14/#25. |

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

## OD-030 — implementation notes (Task 14)

Decision (owner, 2026-11-25): gate staff are approved by the event organizer with one Gate Code per event + gate; issuing the code is the approval; the staff member signs in and enters it once. Implementation choices made where the decision is silent:

- **Code format.** 10 characters from Crockford's base32 alphabet (no I, L, O or U), shown as `XXXXX-XXXXX`: about 50 bits of randomness, easy to read aloud or type on a phone. Typing is forgiving: case, spaces and dashes are ignored, and O/I/L count as 0/1/1.
- **Storage.** Only `HMAC-SHA256(code)`, keyed from `APP_KEY`, is stored in `gate_codes.code_hash`. A database copy alone cannot be used to recover or brute-force codes. The plain code is shown once, in the issue response. Rotating `APP_KEY` invalidates outstanding codes.
- **Expiry.** The default is the end of the event; the organizer may choose an earlier time but never a later one. Expiry stops new joins only. Staff who already joined keep scanning until the event ends (their assignment's window is the event end), or until they are removed or the code is revoked.
- **One code per event + gate.** Issuing a new code for a gate retires the previous one (`replaced`) for new joins but keeps the staff who already joined with it. That is the path for a lost code. Revoking a code stops it at once AND revokes every assignment created through it.
- **Publish needs a gate (Phase 3A BASE, 2026-12-05).** Publishing is refused (422, `gates`) until the event has at least one active gate; a deactivated gate does not count. Gates and Gate Codes can both be created on a draft event, so this never blocks the pre-publish setup (add the gate, approve the staff, then publish). Seam: this check stays at "at least one active gate" — the per-category gate assignment (which gate each ticket category may enter through, publish blocked until every category has one) is OD-049, separate work that strengthens this check.
- **Removal sticks.** A person the organizer removed cannot rejoin with the same code. A new code is a new approval.
- **Account link.** An account without the staff role gets the (platform-wide) staff role on joining. The role only allows scanning where the person holds an active assignment, so it grants nothing else. It is recorded as `staff.role_granted`.
- **Device.**
  - If the phone sends valid device credentials for an approved device of the same organizer (or a platform device) with the same public key, that device is reused.
  - Otherwise a new device is registered for the event's organizer with the key the phone generated, approved automatically (`approved_by` = the code's issuer), and its token is returned once.
  - The Admin/Super Admin device approval path is unchanged.
- **Event and gate come only from the code.** If the client also names an event or gate and it differs, the join is refused with 422. Unknown, expired, revoked and retired codes all get the same 422 message.
- **Rate limits.** Joining is limited to 5 attempts per minute per user and 30 per minute per IP (`RATE_LIMIT_GATE_CODE_JOIN_*`). Failed attempts are audited as `gate_code.join_failed`.
- **Audit actions.**
  - New: `gate_code.issued` and `gate_code.revoked` (both approval actions in the activity history), `gate_code.joined`, `gate_code.join_failed`, `staff.role_granted`.
  - Reused: `staff.assigned`, `staff.revoked`, `device.registered` and `device.approved`, all with `via: gate_code`.

## OD-003 / OD-006 / OD-029 — provider decided (Task 9)

- **Provider (owner, 2026-11-25): PayStation** (Hosted Checkout; cards, bKash, Nagad, Rocket, Upay, bank). This supersedes the PM's SSLCommerz recommendation. Driver name `paystation`. OD-003 and OD-006 are now decided except for the items below.
- **Verification:** PayStation signs no callback, so the Transaction Status API is the only, and authoritative, check (docs/PAYMENT_GATEWAYS.md, "PayStation").
- **Refunds:** PayStation documents no refund API, so refunds stay manual records and finance refunds in the PayStation dashboard.
- **Settlement (OD-029, owner):**
  - Payments go to the platform, never the organizer; the organizer has a balance on the platform and asks for payouts during or after the event.
  - The platform fee is 10% of the gross order value, deducted first; then the gateway charge; the remainder goes to the organizer. Example: ৳2,500 ticket → ৳250 platform → about ৳62.50 PayStation at 2.5% → about ৳2,187.50 organizer. **OD-045 (2026-11-28, PayStation only): the customer pays the gateway charge (`pay_with_charge=1`, added on top at PayStation's checkout), so the "then the gateway charge" step drops out for PayStation — the organizer's remainder is gross minus the 10% platform fee only. Other gateways keep the OD-029 order (fee first, then gateway charge) when they arrive.**
  - Recorded as config (`PLATFORM_FEE_PERCENT=10`, `PAYSTATION_CHARGE_PERCENT`); nothing computes balances or payouts yet (separate task).
  - Refund-request queue (2026-11-27, panels audit §10 #2): `GET /refund-requests` page + admin/organizer list and approve/reject API. Approve executes `RefundService::refund()`; reject leaves the order paid. Audited as `refund.request.approved` / `refund.request.rejected`, visible on the organizer history Money feed.
  - `pay_with_charge=1` (OD-045, 2026-11-28): the CUSTOMER pays PayStation's charge — PayStation adds it on top of the ticket price at its hosted checkout. (Before OD-045 it was `0`: the platform paid the charge and deducted it from proceeds.)
- **Still open:**
  - PayStation's charge rate (verified 2026-11-28 from the merchant dashboard, store DokanXpress — see OD-045): bKash 1.8% (1.84% if the customer bears it), Nagad/Rocket/Upay 1.5% (1.53%), most other MFS 1.5% (1.52%), RTN Bank Asia/DBBL/IBBL 0%; Visa/Mastercard 2.1% (2.14%), Amex 3.1% (3.21%); no fixed fee. Single display/reference value `PAYSTATION_CHARGE_PERCENT=1.84` (bKash, customer-bears column) — never settlement math; the actual charge per order comes from PayStation's own transaction/settlement record.
  - Partial refunds: out of scope.
  - Customer phone (OD-043, 2026-11-28): PayStation requires `cust_phone`; every order now carries the buyer's own number — guest orders in `buyer_phone`, account orders in a per-order `contact_phone` collected at checkout (required, BdMobile-validated). The `PAYSTATION_CUSTOMER_PHONE_FALLBACK` setting is retired.
  - Whole-taka prices: PayStation's `payment_amount` is an integer, so a ticket priced with paisa cannot be paid through it (422 at checkout). Organizers should price in whole taka, or a later task can round.




## OD-031 — implementation notes (Task 15)

Decision (owner, 2026-11-25): the organizer picks a theme for its event's tickets (built-in, or custom colours + banner/logo). Presentation only: QR credential, ticket data and validation never change. Choices made where the decision is silent:

- **Built-in themes (6, data in `config/ticket_themes.php`):** Minimal (default), Concert, Conference, Wedding, Sports, Festival. Each is a name, one of four layouts (`minimal`, `band`, `stub`, `frame`) and two colours. Adding a theme is a config entry; the renderer only knows the layouts.
- **Custom:** `primary` and `accent` as `#RRGGBB`, plus an optional layout (default `band`).
- **Legibility is built in, not checked per theme:**
  - Every ticket detail (event, when, where, type, price, holder, ticket/order/event codes) sits on white with fixed dark text.
  - Theme colours only fill bands, stubs, borders and rules.
  - Text placed on a theme colour is black or white, whichever contrasts more; that is always at least 4.5:1, which is WCAG AA.
  - The QR is always black on white with a 4-module quiet zone, in its own box, never covered or recoloured.
- **Banner/logo, one image:**
  - Allowed with any theme, not only custom; an organizer's logo on the Concert theme is a reasonable want.
  - Limits: PNG, JPEG or WebP, judged by the file's own header (client filename and MIME ignored); at most 2 MB; each side 64–4,000 px; at most 16 million pixels.
  - The image is decoded and re-encoded with GD: PNG stays PNG for transparency, everything else becomes JPEG. It is resized to at most 1,200 px wide.
  - If the host has no GD, uploads are refused with 422 (rendering never needs GD). Only the re-encoded copy is stored, under a random name on the private `local` disk (`TICKET_BANNER_DISK`). It is embedded in the rendered ticket, never served by URL.
  - Replacing or removing it deletes the old file. SVG and GIF are refused.
- **Rendering:**
  - `TicketRenderer` produces one self-contained HTML ticket (inline styles, tables, embedded images). The holder gets it at `GET /api/tickets/{code}/view`; Task 10's email calls the same renderer with `qrFormat: 'png'`, because most email apps do not show inline SVG.
  - `GET /api/tickets/{code}` gains an additive `theme` object.
  - Used, refunded, cancelled or revoked tickets render without a QR, with a notice.
- **QR:** no new encoder. `TicketRenderer` uses Task 10's `App\Support\Qr\QrEncoder` (level M) for the matrix, the new `QrEncoder::svg()` for the web view and `QrPng::fromMatrix()` for email; neither needs GD. The credential appears only inside the QR image, never as text in the page.
- **Access:** the same rule as editing the event (`events.update`, 403 + audit for customers and other organizers). The theme can be changed at any time, including after sales, because it touches nothing but the look.
- **Audit:** `event.ticket_theme_updated`, `event.ticket_banner_uploaded`, `event.ticket_banner_removed` (event resource, visible in the organizer's activity history).
## Task 17 — organizer history notes (builds on OD-027)

- **Source.** A view over OD-027's `ActivityQuery` (the append-only `audit_logs`). No second log, no writes; every route is GET. Own-scope is `ownedByOrganizers()`, exactly as on `GET /api/organizer/activity`, and the filters only narrow it.
- **What counts as history.** Organizer-meaningful actions only: `event.created/updated/published/unpublished/cancelled`, `gate.*`, `ticket_type.created/updated/deactivated`, `staff.assigned/revoked`, `gate_code.issued/revoked`, `device.registered/approved/revoked/key_updated`, `order.refunded`, `validation.override_admit`, `validation.offline_conflict`, `sync.quarantined_revoked_device`, and any `payout.*` row. Customer checkout rows (`order.created`, `payment.*`, `tickets.issued`), `snapshot.issued`, `gate_code.joined` (shown through its `staff.assigned` row) and denied-access probes stay in the raw API only.
- **Old → new.** Already recorded by `ticket_type.updated` (`previous_total_quantity`, `previous_price_minor`), so no audit action was added.
- **Who approved.** The actor for approval rows. For Gate Code joins, the code's issuer (`approved_by` / `code_issued_by` in the row).
- **Payouts (Task 13).** Built: see "Task 13 — payout requests" at the end of this file. `payout.requested`, `payout.processing` and `payout.sent` are shown under Money with their recorded `amount_minor`, `currency` and `status`; nothing is invented. The summary wording is still the generic one ("Payout request requested."), because Task 13 left `HistoryPresenter` unchanged.
- **Scans.** Still not audited. The page shows per-event totals from `validation_events`, using the same definitions as `validation-stats` (sold = sum of `sold_quantity`, validated = distinct authoritative admits, unused = sold minus validated, never below 0). These totals are lifetime, not date-filtered.
- **Language.** Entries are in English, like the rest of the UI. A Bangla version is a separate decision.
## OD-032 — implementation notes (Task 16)

Decision (owner, 2026-11-25): block ticket validation after the event ends, after `ends_at` plus a short grace period (2 hours by default, organizer-configurable per event), returning a clear `event_ended` result. Past-event history stays visible.

- **Field.** `events.validation_grace_minutes`, unsigned smallint, NOT NULL, default 120 (existing events get 120 from the migration). Set with `validation_grace_minutes` on `POST /api/organizer/events` and `PATCH /api/organizer/events/{event}`; integer 0–1440 (24h, the snapshot cap), 422 otherwise. Responses add `validation_grace_minutes` and `validation_cutoff_at`.
- **Editable after sales.** The grace is a gate setting, not a term of sale, so it stays editable once tickets are sold (like venue and timezone). Times stay locked as before (OD-017 unchanged). Changes are audited as `event.updated`.
- **Cutoff.** `cutoff = ends_at + grace` (UTC). A scan strictly after the cutoff is refused; at or before it, validation runs exactly as before. An event without `ends_at` has no cutoff.
- **Online.** Checked by `ScanService` after the credential and event match, before the ticket-status checks, so a used ticket scanned after the cutoff answers `event_ended`, not `already_used`. Unknown or malformed QR codes still answer `invalid`. The attempt is stored with result `event_ended`, reason `event_ended`, linked to the ticket, never authoritative. Ticket status, `consumed_at` and credentials are untouched.
- **Offline.** The snapshot adds `event_ends_at`, `validation_grace_minutes` and `validation_cutoff_at` (additive; `v` stays 1). The scanner refuses after `validation_cutoff_at` by the phone's clock (`local_result: "event_ended"`, shown as EVENT ENDED).
- **Clock drift.** The phone clock can drift or be changed, so the server stays authoritative. On sync it re-checks every offline `accepted` event against the event's *current* cutoff, using the signed `device_occurred_at`, which is already bounded by the snapshot window (not before `issued_at`, not after `expires_at`). Past the cutoff the event is stored, not deleted: result `event_ended`, reason `offline_accepted_after_cutoff`, `reconciliation_status: rejected`, `needs_review: true`, the cutoff in `evidence`, audit `validation.offline_after_cutoff`. It consumes nothing. A device whose clock is set back can still claim an in-grace time, but no earlier than its snapshot was issued; a snapshot taken after the cutoff cannot produce an accepted scan.
- **Old snapshots.** A snapshot without `validation_cutoff_at` (issued before this release) is validated under the previous rules, on the phone and on sync, until it refreshes (at most 24h; the scanner refreshes every 30 min when online).
- **History.** Nothing is hidden or deleted. `event_ended` is filterable in `GET /api/organizer/events/{event}/scans?result=event_ended` and counted as `event_ended` in validation stats (additive key). Organizer and Super Admin read past events as before.
- **Alternatives considered.** (a) Hard cutoff at `ends_at`, no grace: rejected, late arrivals and re-entries near the end would fail. (b) A fixed platform grace in config: rejected, the owner wants it per event. (c) Treating the cutoff as a scope denial (403): rejected, the attempt would not be recorded in `validation_events` and the scanner would show "not allowed" instead of "event ended". (d) Auto-unpublishing or archiving past events: rejected, it would hide history and touch OD-017.
- **Not covered:** the purchase cutoff (the direct EV link and sale window are unchanged), OD-017, issuance, the QR, payments and the conflict policy.
## OD-033 — fake PayStation payment system for demos (Task 20)

- **Decision (owner, voice call 2026-11-26):** the real gateway stays skipped for now. Tickabo gets a FAKE payment API system so the whole flow can be demoed end to end: order → hosted checkout → pay/fail/cancel → browser return → server-side status check → paid/failed → tickets. The fake mirrors PayStation's request/response shapes, uses demo data only, never calls PayStation and never uses real credentials.
- **Built as:**
  - A third driver, `fake`, next to `simulated` and `paystation`; neither of those changed.
  - An in-app fake provider (`/api/fake-paystation/*`) with its own ledger table, `fake_payment_transactions`.
  - A demo checkout page.
  - A walkthrough command, `tickabo:demo-payment`.
  - Details: docs/PAYMENT_GATEWAYS.md, "Fake PayStation".
- **Fee split:** the fake uses the same OD-029 split (10% platform first, then the gateway charge, the rest to the organizer) for reporting only. `FAKE_PAYMENT_CHARGE_PERCENT` (default 2.5) is config like `PAYSTATION_CHARGE_PERCENT`; nothing computes balances or payouts.
- **Choices made where the decision was silent:**
  - Cancel maps to `trx_status: canceled`, which the driver treats as not final. The order stays pending until its reservation expires, as the decision says.
  - `1001` is the fake's code for a missing or invalid field; PayStation publishes none.
  - The checkout link carries a random one-time token, so only the browser sent there can act on that demo invoice.
  - A `callback_url` outside this app is refused (no open redirect).
  - Demo orders are ordinary order rows. They are identifiable by `payments.provider = fake`, `FAKE-` transaction ids, `[DEMO]` event, organizer and customer names from the command, and `fake_paystation.*` log lines with `demo: true`.
  - The demo needs MySQL/MariaDB and a server that handles 2+ requests at once (see the PAYMENT_GATEWAYS note).
- **Grant-token:** PayStation's documentation shows no grant-token endpoint for v1 or v2. Initiate takes `merchantId` + `password` in the body; status takes `merchantId` in a header. So the fake has no token step.

## OD-033 — Public marketplace: design system + sample home page (Task 22, redo)

Status: **Proposed, pending owner approval of the sample.** v1 of the sample was rejected by the owner as generic; this is v2.

- **Design system:** `design-system/MASTER.md` (v2). UI/UX Pro Max workflow followed by hand (its search script/data were not available; no database match claimed), checked against the frontend-design tell list. Built only from the owner's verified resources (MotionSites timing note, Lightswind 3d-hover-gallery, ThreeUI shader techniques, FeralUI spring/hologram feel; Originkit and 21st could not be read in enough detail to borrow from). Not used: "bohurup" Figma post (no verified link), "Agent Router" (ambiguous, not a design resource), liquid glass (glassmorphism is banned by the brief).
- **Sample page `GET /`:** hero with a WebGL stage-light background and a featured-events 3D gallery; event calendar (date → that day's events + next dates with counts); all-events card grid; Add to Calendar per event (Google Calendar link + Apple `.ics`, both carrying the purchase link); "Become an Event Organizer" section with facilities and a sign-up form. The form is **not wired** (button disabled, labelled as sample): organizer accounts are admin-approved and the sign-up backend is Phase B. Organizer pricing terms never appear on public pages (test-enforced).
- **`GET /` changed** from JSON to HTML (200); deploy/uptime checks that parsed JSON must be updated (PM). Runs without the `web` middleware (no session/cookie per visitor).
- **New route:** `GET /events/{code}/calendar.ics` (published, upcoming events only; 404 otherwise; `throttle:public-read`; no session).
- **One listing path:** same cached query as `GET /api/events` (moved unchanged into `PublicEventListing`); prices/availability read fresh (OD-028).
- **Purchase link:** cards and calendar entries point at `/events/{EV code}`. That page does not exist yet (Phase B), so the link 404s until it is built; buying still needs Task 20 (fake payment) first.
- **Demo preview:** `/?preview=demo` shows test-style sample events ("Tickabo Test Concert" etc.), each labelled "নমুনা (Sample)", no purchase links, `noindex`; never reads or writes the database. Switch: `TICKABO_MARKETPLACE_DEMO_PREVIEW`. `MarketplaceDemoSeeder` (local/staging only, refuses production) writes the same samples with a `[Sample]` title prefix.
- **Open: event imagery.** Events have no poster/photo field and no owner photos were supplied, so covers are typographic, built from each event's own data. Owner to decide on organizer poster uploads (field, limits, storage, moderation).
- **Open: organizer facilities.** The section lists only built features. Owner-listed but unbuilt (PDF entry passes, custom ticket themes, payouts on request) are left out until they exist.

## OD-036 — implementation notes (Task 18)

Brief (PM, verified 2026-11-25): a second identical `POST /api/orders` created a second order. Task 12's rate limits slowed free-ticket draining but did not stop it. This replaces OD-019 (d) ("a repeated POST is a new order; free orders are capped only by `max_per_order` and stock"). Choices made where the brief left room:

- **Idempotency-Key header.** Optional, 1–255 visible ASCII characters (a UUID is the expected client choice); anything else is 422 on `idempotency_key`. No header = exactly the previous behaviour.
- **Scope and storage.** Per customer: the same key from another customer is a different key. Only `SHA-256(key)` is stored (`order_idempotency_keys.key_hash`), with a hash of the normalized order lines.
- **TTL: 24 hours** (`TICKABO_ORDER_IDEMPOTENCY_TTL_HOURS`, minimum 1). Long enough for any real retry, including a phone that lost signal and resends the next morning, and far longer than the 15-minute hold. That's why a key can't create a second order while its first one could still be paid. Expired keys are deleted hourly by `tickabo:prune-idempotency-keys` (run hourly by `tickabo:run-due`); an expired key may create a new order.
- **Replay response.** Same body as the original (same `public_code`, payment reference and, for redirect gateways, the stored hosted-checkout URL), same status 201, plus the header `Idempotent-Replayed: true`. Nothing is reserved, issued, charged or emailed again. A replay is answered even if the type has since sold out or the customer has since hit the cap.
- **Same key, different items.** 422 on `idempotency_key`, nothing created, audited as `order.idempotency_key_reused` (denied). Silently returning the earlier order for a different request would be wrong.
- **Failed attempts don't use the key.** The key is written in the order's transaction, so a 409 (sold out, sale changed) or 422 leaves no key behind and the client may retry with it.
- **Complimentary cap: N = that type's own `max_per_order`, counted across all of the customer's orders.** Orders that hold or may still hold tickets count (`pending_payment`, `paid`, `payment_review`). Expired, cancelled, failed and refunded orders don't count. A free line inside a mixed (paid) order counts. An order that would cross the cap is refused whole with 422 (`errors.items`, plus `ticket_type_id`, `limit`, `held`). Why `max_per_order`: organizers already set it per type, so it needs no new setting, and "4 per order" on a guest list then means 4 per person, which is what an organizer means by it. A fixed platform-wide cap would be too tight for family passes and too loose for 1-per-person comps.
- **Concurrency.** An order with a key or a complimentary line first takes `FOR UPDATE` on the customer's row in `order_customer_locks`, a one-row-per-customer mutex table that nothing else reads or locks, so it cannot form a lock cycle with payments, refunds or issuance. That customer's keyed or free orders then run one at a time: a duplicate waits, then sees the committed key and replays. Their cap count is read after the lock, so parallel requests cannot all slip under it. Other customers never wait on it, and paid orders without a key don't take it at all. The unique index on `(user_id, key_hash)` stays as a second guard. Proven on MariaDB with separate processes: 8 simultaneous duplicates make one order, 8 simultaneous duplicates that all sell out leave no key and no deadlock error, and 10 simultaneous free orders of 1 against a cap of 4 let exactly 4 through.
- **Audit (organizer activity history).** New `order.replayed` (result `info`, on the original order), `order.complimentary_limit_reached` (denied, on the ticket type, with limit / held / requested) and `order.idempotency_key_reused` (denied, on the original order). `order.created` and these rows carry `idempotency_key`: the first 16 hex characters of the key's hash, never the key, so a replay can be matched to the order it repeated. None of them is an approval action.
- **Unchanged.** The 15-minute hold, pessimistic locking on ticket types, first-scan-wins, the rate limits (a replay still counts toward the per-user limit) and every other endpoint. Payment callbacks and refunds keep their own idempotency.

## OD-034 — Modular gateway panel + per-event gateway selection (Task 27)

> Numbering note: OD-033 is used twice above (Task 20 fake payments and Task 22 marketplace). Neither is renumbered;
> this decision takes the next free number.

- **Decision (owner, voice call 2026-11-26 ~12:08–12:09 +06):** PayStation is set up from an admin panel, but the
  panel is GENERIC and gateways stay modular (OD-026 registry, same `PaymentDriver` interface, registered only when
  configured, never a silent fallback). PayStation is the first fully working gateway. SSLCommerz, EPS, bKash, Nagad
  and Bangla QR are slots. **Per-event control:** the organizer picks which gateways each event offers; checkout shows
  only those, and each payment records the chosen gateway.
- **PayStation test-connection (owner decision, option a, 2026-11-26 13:15):** the Transaction Status call on a made-up
  invoice is accepted as a reachability + merchant-id check ONLY. No charge, no payment, `initiate-payment` is never
  called in a test.
- **Built as:**
  - `payment_gateway_settings` (one row per gateway) and `event_payment_gateways` (event ↔ gateway). No column on `events`.
  - Super Admin API `/api/admin/payment-gateways[/{gateway}[/test-connection]]`, `PUT /api/admin/events/{event}/payment-gateways`,
    organizer API `GET|PUT /api/organizer/events/{event}/payment-gateways`, page shell `/admin/payment-gateways`.
  - `POST /api/orders` takes an optional `gateway`; the public event detail and `GET /api/events` list the offered gateways (names only).
  - Details: docs/PAYMENT_GATEWAYS.md, "Task 27".
- **Per-mode credentials:** sandbox and live are different merchant accounts, so the row stores
  `sandbox_merchant_id` / `sandbox_password_encrypted` and `live_merchant_id` / `live_password_encrypted` separately.
  Passwords are `Crypt::encryptString` (APP_KEY), write-only, never returned, logged or audited. Merchant ids are plain
  (identifiers), but the API still returns only booleans plus the last four characters of the merchant that passed a test.
- **DB over .env, per field, at request time:** a non-empty DB value wins; otherwise `.env`; otherwise unset. The `.env`
  pair belongs to the mode its `PAYSTATION_BASE_URL` points at, so a sandbox `.env` password is never sent to the live host.
  Nothing is read at boot, so `config:cache` never freezes a panel setting.
- **Decrypt failure** (APP_KEY rotated, damaged ciphertext): the gateway is unregistered, the panel shows "needs re-entry",
  a warning without values is logged, checkout answers 422 "no payment gateway enabled for this event". Never a 500,
  never the `.env` or stored text as a fallback.
- **No silent fallback:** an event with no offered gateway has no paid checkout (`POST /api/orders` → 422
  `no_gateway_for_event`, before anything is reserved). Publishing a paid event with no gateway → 422. Free-only events
  and complimentary orders are unaffected (OD-019).
- **Legacy backfill:** the migration gives every existing event the current `PAYMENT_DRIVER`, but only if it is a real,
  configured catalog gateway. With `PAYMENT_DRIVER=simulated` (every committed `.env`), existing events get nothing.
- **Live guard, enforced in code twice:**
  1. Panel: switching to live, or enabling a live gateway, needs the live password re-entered in that request, live
     credentials present, and a recorded passing sandbox test (`sandbox_test_passed_at`).
  2. Driver resolution: a catalog driver never boots against its production host without that record, so editing
     `PAYSTATION_BASE_URL` + `PAYMENT_DRIVER` in `.env` alone cannot take an untested gateway live.
- **Slot status (docs checked 2026-11-26):**

  | Gateway | Status | What is still missing |
  |---|---|---|
  | SSLCommerz | `not_configured`, schema + hosts verified, no driver | Full session-API request field list and the `verify_sign` hash rule are not on the public v4 page; needs a reviewed driver, a sandbox store and a sandbox run. Credentials: `store_id` + `store_passwd`, separate store per mode. Hosts: `sandbox.sslcommerz.com` / `securepay.sslcommerz.com`. Validation, transaction-query and refund APIs are documented. |
  | EPS | `not_configured` | No public API reference on eps.com.bd. Credential fields, hosts, status call, refunds and callback signing all unverified. |
  | bKash | `not_configured` | developer.bka.sh could not be read; only third-party SDKs seen. To confirm from bKash's merchant docs. |
  | Nagad | `not_configured` | No public merchant docs; Nagad issues docs and sandbox access on request. |
  | Bangla QR | `not_configured` | A Bangladesh Bank QR standard acquired through banks/PSPs (EPS, PayStation, SSLCommerz offer it), not a direct merchant API. Likely a payment method inside one of those gateways. |

- **Choices made where the decision was silent (PM to confirm):**
  - **Non-catalog drivers keep the old path.** When an event's list is empty AND `PAYMENT_DRIVER` is not a catalog
    gateway (`simulated`, the `fake` demo, or a code-registered test driver), checkout uses `PAYMENT_DRIVER` exactly as
    before. A real gateway is never used unless the event selected it. Without this, every simulated/demo flow and
    ~280 existing tests would need a gateway list. The same rule applies to the publishing guard.
  - **A broken `PAYMENT_DRIVER` still fails loudly** (`UnknownPaymentDriver`) on every paid checkout, even for events
    with their own gateways.
  - **Per-event selection beats `PAYMENT_DRIVER`.** An event that selected PayStation keeps PayStation after
    `PAYMENT_DRIVER` is set back to `simulated`. Rollback for such an event = remove the gateway from the event or
    disable it globally. In-flight payments still complete through their own callback URL either way.
  - **Disabled ≠ unregistered.** A globally disabled gateway is no longer offered or accepted for new orders, but stays
    registered so callbacks for in-flight payments still resolve.
  - **No row yet = today's behaviour.** An `.env`-registered gateway counts as enabled in its `.env` mode until a Super
    Admin saves a row; the first save keeps that state.
  - **Changing a merchant id needs that mode's password in the same request**, so the panel never pairs a new account
    with an old password.
  - **A sandbox pass is not cleared** when sandbox credentials change later; the panel shows which merchant passed
    (last four characters). Clearing it would silently stop a live gateway.
  - **The `fake` demo is selectable per event while registered**, shown read-only in the panel (`.env` only).
  - **Test-connection pass rule:** `status_code` 200, or `2001` whose message says "not found" without any
    auth/merchant/token wording. PayStation documents `2001` as "invalid token or not found", so an ambiguous answer is
    never a pass. Its own limit: 5 per minute per Super Admin (`RATE_LIMIT_GATEWAY_TEST_PER_MINUTE`), on top of the admin throttle.
- **Still open:** what PayStation's sandbox really answers for an unknown invoice with a good merchant id (if it is
  "Invalid Token." the test can never pass and the pass rule must change; one sandbox call by the operator settles it);
  live merchant agreement (`charge_percent`); drivers for the five slots.

## Auth / mail — password-reset email (Task 21)

Decision (PM, Task 21): `POST /api/auth/password/forgot` now emails the reset link through the configured mailer (production: `smtp`, Task 9), from `MAIL_FROM_ADDRESS`, to the account's own address only. Until this task the token was created but never delivered outside local/testing.

- **Mail approach.** A Mailable, `App\Modules\Identity\Mail\PasswordResetMail` (views `mail.password-reset` + `mail.password-reset-text`), sent with `Mail::to()->send()`, the same way as Task 10's `TicketsIssuedMail`. It is not queued (the link carries the plain token; no jobs table may hold it).
- **Sent after the response.** The email goes out from an application terminating callback, after the response has been flushed to the client. An SMTP round trip inside the broker's Timebox would make existing accounts answer measurably slower than unknown ones and reveal which addresses have accounts. It also means a mail failure cannot change the response.
- **Unchanged guarantees.** Same generic 200 body for an existing, unknown, suspended or throttled email. Suspended accounts: token deleted, no email. Audit row `auth.password_reset_requested` kept. One token per account per 60 s (broker throttle) plus the existing `throttle:password-forgot` route limit, so one email per account per 60 s at most. Token scheme, 60-minute expiry and the reset endpoint are unchanged.
- **Mail failure.** Caught; logged as `Password reset email could not be sent.` with the user id, exception class and a scrubbed message (no address, no token, no link parameters). The caller still gets the generic 200. No resend command: the user simply asks again after 60 s.
- **Logs.** The link (with token) is written to the Laravel log in `local`/`testing` only, as before. In every other environment the token appears in no log line. `MAIL_MAILER=log` must not be used in production (it would write the whole email, link included, to the log), same rule as Task 10.
- **Gap closed (Task 23):** the page now exists — `GET /reset-password` (`ResetPasswordPageController`, `public/reset-password-assets/`). It reads `?token=&email=`, asks for the new password and POSTs them to `/api/auth/password/reset`, so the link in the email (via `PASSWORD_RESET_URL`, default `APP_URL/reset-password`) no longer opens a 404.

## Task 19 / Phase 4 — Bengali in the PDF entry pass (OD-004 / A2 notes, no new decision)

Bengali on the pass (event title, venue, ticket type, holder name, terms, gate) is now drawn properly instead of as `?`. Nothing else about the pass changed; a pass without Bengali is byte-for-byte what it was (pinned by a test).

- **Font (PM decision).** Hind Siliguri, version 1.001, Regular and Bold (the event title is bold). Copyright (c) 2015 Indian Type Foundry; SIL Open Font License 1.1, no Reserved Font Name. Source files: `HindSiliguri-Regular.ttf` (SHA-256 `45071a7da902a74877f432722f525d00502d61aef71fca4cab3da8a23156c33d`) and `HindSiliguri-Bold.ttf` (SHA-256 `d135765781d1a4aebc7dd4a2af221427ec8689060121d8a48b19bca3eeb3977e`) from `github.com/google/fonts`, `ofl/hindsiliguri`, commit `5026800`.
- **Where it lives.** In the repo, as text, because a patch cannot carry a `.ttf`: `app/Support/Pdf/Fonts/HindSiliguriRegular.php` and `HindSiliguriBold.php` hold base64 of the deflated font file, next to the licence (`OFL.txt`). Nothing is installed on the server and no package or PHP extension was added. Each file is a Bengali-only subset (Bengali block, danda, ZWNJ, ZWJ, dotted circle; all 488 glyphs and all GSUB/GPOS/GDEF data they reach; no hinting): about 99 KB as a font, 68 KB + 61 KB as base64. To rebuild (fontTools 4.67): `pyftsubset HindSiliguri-<Weight>.ttf --unicodes="U+0980-09FF,U+0964,U+0965,U+200C,U+200D,U+25CC" --layout-features='*' --layout-scripts=bng2 --no-hinting --notdef-outline --name-IDs=0,1,2,3,4,5,6,13,14 --name-languages=0x409 --no-glyph-names --drop-tables+=gasp`, then `base64(gzdeflate(file, 9))`.
- **In the PDF.** A PDF that contains Bengali embeds only the outlines of the glyphs it uses (TrueType CID font, Identity-H): about 2 to 6 KB per weight. Each stretch of Bengali also carries its original characters (`/ActualText`), so search and copy give the real text. A one-ticket English pass is about 3.5 KB; the same pass with a Bengali title, venue and ticket type is about 11 KB, and a two-ticket pass with a long Bengali terms text came to 38 KB.
- **Shaping approach.** `App\Support\Pdf\BengaliShaper` implements the OpenType Bengali (`bng2`) model on top of the font's own tables, read by `OpenTypeFont`: normalise (split two-part vowel signs), cut into syllables, find the base consonant and reorder (pre-base vowel signs, reph), apply the font's GSUB features in the standard order (`nukt akhn rphf blwf half pstf`, then `init pres` together), then place marks with GPOS (`abvm blwm`). The rules mirror HarfBuzz, the engine browsers use, so the PDF matches the website. Checked against HarfBuzz 15.0.0 on 1,329,751 different strings per weight (every consonant pair and many triples with every vowel sign, reph, ZWJ/ZWNJ, broken input, real words and titles, random noise): glyph ids, advances and offsets identical, 0 differences. `EntryPassPdfTest` keeps 48 of those sequences as fixed expectations.
- **Text mixing.** Only Bengali goes to Hind Siliguri. Latin letters, ASCII digits, spaces and punctuation on the same line stay in Helvetica (Bengali digits ০-৯ and `৳` come from Hind Siliguri).
- **Known limits.**
  - Bengali only. Any other script outside Windows-1252 (Hindi, Arabic, Chinese, emoji) still prints as `?`.
  - Four Bengali-block characters have no glyph in Hind Siliguri 1.001 and still print as `?`: `৲` (U+09F2), U+09FC, U+09FD, U+09FE. All letters, signs, digits and `৳` are covered.
  - The shaper is written for this font's feature set. It refuses a font with other features or lookup types instead of drawing it half-shaped, so changing the font or its version means re-running the HarfBuzz comparison, not just swapping the file.
  - Invalid sequences are shown the way a browser shows them: a sign with no letter to sit on gets a dotted circle, and so does a vowel letter followed by the sign that imitates another letter (`অ` + `া`).
  - Layout is unchanged (the title still steps 24 pt at 20 pt), so in a two-line Bengali title a tall stack can come close to the line above it.
  - Search and copy of Bengali text were checked in three PDF engines: exact in PDFium (Chrome) and poppler; MuPDF-based readers repeat a letter in some words. How the page looks is the same in all three.
  - Mark heights follow HarfBuzz 15. Older HarfBuzz (14 and before) places a candrabindu that follows a below-base `ু` slightly lower; browsers still on such a version differ from the PDF in that one combination.

## Mail — shared HTML email layout (Phase 4)

Not a new decision; a note on where the email look lives. Both HTML emails, `mail.tickets-issued` (Task 10) and `mail.password-reset` (Task 21), now extend one layout, `resources/views/mail/layout.blade.php`, through `@extends('mail.layout')`, the same mechanism the marketplace pages use. The layout holds the chrome only: a light-grey page, one centred 560px white card with a hairline border and rounded corners, near-black text, a text-only `Tickabo` wordmark at the top of the card and one footer line under it (`Tickabo — tickabo.replypilotai.shop`). The black, white-text call-to-action button stays an inline-styled link in the template that needs it (today only the reset email); its style string is recorded in the layout's header comment. Everything is inline-styled: no `<style>` block, no CSS file, no web font, no image, no remote content, no tracking pixel. The two text templates (`mail.tickets-issued-text`, `mail.password-reset-text`) do not use the layout and are unchanged, and so are both mail classes, the wording, the links, the QR embedding and the reset token. A new HTML email should extend the same layout and fill `title` and `content` (plus `head` for extra `<head>` lines, as the ticket email does for its `no-referrer` meta). Side padding is deliberately small (8px page + 20px card) because the ticket QR is a fixed 264px wide: it fits inside its ticket card down to a 356px-wide viewport (330px before this change); narrower than that the card stretches past the screen edge, with the QR still whole.

## P1 — "Forgot your password?" link on the sign-in shells (panels audit finding 3, user-flow break #8)

Added 2026-11-27. No new decision; this records what the P1 patch did.

- Every sign-in shell now carries one plain link, `Forgot your password?` → `/reset-password` (same tab, no JS, no new route): `/scanner` (Setup tab), `/organizer/history`, `/admin/payment-gateways`, `/account/tickets/{code}`. `/refund-requests` already had it from the refund-queue PR; unchanged.
- Placement: directly under the sign-in form, inside the shell's sign-in block. On `/scanner` it is the last line inside the form, because the scanner hides only the form once staff are signed in and the link has to disappear with it.
- Styling: none of the shells had a link style, and their CSP (`style-src 'self'`) blocks inline styles, so the three existing stylesheets (`history.css`, `account-ticket.css`, scanner `app.css`) each got one rule, `a { color: inherit; }`. The browser-default link blue was close to unreadable on the dark background. This also restyles the link that was already on `/refund-requests`. No new CSS file, no new class.
- Still the one deliberate exception to "no links between panels": it points at the shared auth page, not at another panel.
- **KNOWN GAP (open, follow-up task):** `/reset-password` opened without `?token=&email=` shows "This reset link is incomplete … or ask for a new one", and no page in the repo lets a user ask for one. `POST /api/auth/password/forgot` has no caller in any shell. So the new link takes a user who forgot their password to a page that cannot send them the reset email. Closing this needs a "request a reset email" state on `/reset-password` (email field → `POST /api/auth/password/forgot`), which this task was told not to build.

## OD-033 (Task 22 marketplace) — v3 design revision: 21st.dev look (Task 22 redo v3)

Status: **Proposed, pending owner approval of the sample.** Revises the merged v2.2 sample; data plumbing, routes,
controllers and Add to Calendar are unchanged.

- **Direction (owner, voice call 2026-11-26 ~20:13):** no dark or Discord-like look; the home page looks like
  21st.dev: white page, near-black type, generous whitespace, hairline borders, rounded cards, pills, restrained hover
  (lift + border darkening only), black primary button, nav with search, FAQ, minimal footer.
- **Resources used:** 21st.dev for the look (checked live); MotionSites for the hero rise only (40px, 0.8s,
  cubic-bezier(.16, 1, .3, 1), staggered). **Left out in v3:** Originkit, Lightswind UI (v2's 3D gallery removed),
  Three.js (v2's WebGL hero removed), FeralUI (no readable ease values; hover ease is ours). **Missing:** the "bohurup"
  Figma post: link still needed from the owner. **Not a UI resource:** Agent Router. Full provenance table:
  `design-system/MASTER.md` §8.
- **Home-page behaviour added:** search (`/?q=`, title or venue) through the same listing query as `GET /api/events`
  (its existing `q` filter; no new route); a proof strip with one real number (published upcoming events from that
  query), omitted when zero; a five-question FAQ describing only what exists. The featured row is gone
  (`HomePage::FEATURED` is now 0), so no event appears or is labelled "Sample" twice.
- **Organizer sign-up** stays a disabled entry card (no action) until Phase B.
- **Open: poster field.** Events still have no poster/photo field; cards lead with a typographic date block. Owner to
  decide on organizer poster uploads (field, limits, storage, moderation).
- **Spec vs main, for the record:** the Google Calendar base URL lives at `config('tickabo.marketplace.google_calendar_url')`
  (the v3 brief called it `tickabo.calendar.google_base_url`); unchanged. The brief's "theme toggle, cart, Sign in"
  nav items do not exist on main and were not added (no feature behind them).
## OD-039 — Organizer accounts are admin-approved; public organizer landing page + sign-up (Task 25)

- **Decision (owner, voice call 2026-11-26):** organizer accounts are **admin-approved**. An organizer signs up as an ordinary Customer; an admin then grants the organizer role. There is no self-serve organizer role: no role picker, no instant path, no API that lets a role be self-assigned.
- **Decision (owner, 2026-11-26):** organizer pricing terms (OD-029) are **never shown on a public page**, including this landing page and its sign-up form. They are shown only after an organizer has signed up. Test-enforced for the page, its stylesheet, its script and its design note.
- **Built as:**
  - `GET /organizers` (`OrganizerLandingController`, Marketplace module): a static, cookie-free HTML shell in the marketplace design system. No query, no session, no CSRF token. Served with the same strict content security policy as `/scanner`.
  - Content, in Bangla like the home page: why Tickabo (offline gate scanning and first-scan-wins, Gate Code staff onboarding, emailed tickets with the PDF entry pass, ticket themes) and what an organizer gets (create events, ticket types and inventory, Gate Codes, scan history, payout on request). Facilities are described in words only; the page links to no working page.
  - Sign-up on the same page: the form sends `name`, `email`, `password` from the browser to the existing `POST /api/auth/register`. That endpoint is unchanged and always creates a Customer. On `201` the page says the account is a Customer account, that an admin will approve the organizer role, and that no organizer feature is available until then. The API token in the reply is not used or kept by the page.
  - The home page links to `/organizers` from its organizer section. Nothing else on the home page changed.
- **Approval stays manual, by existing means.** The admin finds the account with `GET /api/admin/users?q=<email or name>` (or the `auth.register` row in the activity log) and grants the role with `POST /api/admin/users/{user}/roles` (`action: assign`, `role: organizer`, `organizer_id`), or runs `php artisan tickabo:make-organizer "<Organizer name>" --user-email=<email>`. No approval UI was built.
- **Payout wording.** The page says payout is on request and done by hand: the admin sends the money and updates the request's status. No amount, share or minimum is stated (the minimum is still open under OD-029). Payout requests themselves are not in this codebase yet (Task 13); the page describes the agreed process, it does not link to one.
- **Open, for the owner/PM:**
  - *Telling applicants apart.* A sign-up from this page is recorded exactly like any other registration, so an admin cannot tell an organizer applicant from an ordinary customer by the record alone. The applicant has to be known to the admin by email. If that is not enough, the smallest fix is a marker on the audit row or an "organizer applications" filter; both need a decision because they touch the registration API or the admin API.
  - *Organizer or business name and phone* are not collected: the registration API stores name, email and password only, and this task may not change it. The admin names the organizer when approving.
  - *Where the pricing terms are shown after sign-up.* Nothing shows them yet, because there is no signed-in organizer page in this task. They belong on the organizer's first signed-in page (dashboard task).
  - *Existing customers* who want to become organizers cannot use the form (the email is taken). They need the same admin approval on their existing account; how they ask is not defined.
  - *The home page's sample form* (Task 22) is still disabled and still says sign-up is not live. This task was limited to adding the link; the PM should decide whether to remove that form now.

## OD-035 — Guest checkout: buy without an account (Task 28)

Decision (owner, via PM, Task 28): a visitor can buy a ticket without registering. They pick an event and ticket type, give name, phone and email, pay through the event's gateway, and get their tickets by email and through a code + email lookup. No account is created and no password exists. This section records how it is built and the choices the brief left open.

- **One order path.** `OrderService::create()` (account) and `OrderService::createGuest()` (guest) both run the private `place()`: the same pricing from the database, `max_per_order`, reservation, payment initiation, zero-total issuance (OD-019), 15-minute hold and expiry. The only input that differs is the buyer (`OrderBuyer`). `PaymentService`, `TicketIssuer`, `InventoryService` and order status transitions are untouched.
- **Buyer-contact storage.** A guest order has `orders.user_id = NULL` and `buyer_name`, `buyer_email`, `buyer_phone` set. An account order keeps `user_id` and has all three NULL. The database enforces "one or the other" (`chk_orders_buyer`). `buyer_email` is stored trimmed and lower-cased; `buyer_phone` is normalized to `01XXXXXXXXX` with the Task 26 rule (Bangladeshi mobile numbers only). These three columns are the only place the contact details are kept. They are never logged, never in audit metadata, never in a URL.
- **No-account rule.** No `users` row is created for a guest at order time, payment time, email time or lookup time, and nothing sets, stores or emails a password. `tickets.holder_user_id` is NULL for guest tickets. A guest order is invisible to every account: the customer endpoints (`/api/orders*`, `/api/tickets*`, Task 19's `/api/orders/{code}/tickets.pdf`) answer 404 for it, even to an account with the same email. Nothing merges a guest order into an account.
- **Guest API.** `POST /api/guest/orders` takes the same `items` (and optional `gateway`) as `POST /api/orders` plus `buyer: {name, phone, email}`, and answers with the same body, errors and status codes (shared trait `PlacesOrders`). Name and email use the registration rules (2–100 characters; `email:rfc`, max 255).
- **Idempotency (Task 18 mechanism).** Same `Idempotency-Key` header, same store, same 24 h TTL, same replay response and "same key, different items → 422" rule. Scope: per buyer email per event (accounts: per customer). `order_idempotency_keys` gained a nullable `guest_scope` = SHA-256(buyer email + event id); the address itself is not stored there. A different key, a different email or a different event is a separate order. For a guest the key is the only secret in a replay (an account has its token as well), so a client must send a random key; the checkout page sends a UUID.
- **Complimentary cap (Task 18).** Applies to guests per buyer email, counted over guest orders only, serialized by a per-email mutex row in `order_guest_locks` (a hash of the email, same role as `order_customer_locks`). An account and a guest with the same email have separate allowances. A person can get a second allowance with a second email address, exactly as they could with a second account; the cap slows casual draining, it does not identify people.
- **Past events.** Guest checkout refuses an event that is over: past `ends_at`, or past `starts_at` when there is no end time (`Event::isOver()`). An event in progress still sells. Account checkout keeps its previous rule (published + type on sale) so its behaviour is unchanged; aligning the two is a follow-up for the PM.
- **Payment.** Guest orders use whichever gateway the event offers, through the same `EventGatewaySelection` as account orders (Task 27): the only offered gateway, or the requested one, and 422 `no_gateway_for_event` when the event offers none. The provider's `cust_name` / `cust_phone` / `cust_email` come from the buyer columns. Callback, server-side status check, failure, cancel and expiry are the same code for both.
- **Email.** `TicketEmailDelivery` sends a guest order's one email to `buyer_email`: same `TicketsIssuedMail`, same QR, same PDF attachment, same dedupe, lock, failure marking and `tickabo:resend-ticket-email`. The links in it go to `/tickets/lookup?code=<order code>` instead of the account page.
- **Lookup ownership rule.** `POST /api/guest/orders/lookup` with `{public_code, email}` in the body returns the order status and its tickets' public codes only when the email equals the order's `buyer_email`. A wrong email, an unknown code, a malformed code and an account's order all get the same 404 body. The response never contains a QR credential. Limits: 5 per minute per order code + IP and 15 per minute per IP (`RATE_LIMIT_GUEST_LOOKUP_PER_MINUTE`). Each attempt is audited as `guest.order_lookup` with the order code only.
- **Guest PDF.** Each usable ticket in a successful lookup carries a signed URL, `GET /api/guest/tickets/{code}/pdf?expires=…&signature=…`, valid 24 h (`TICKET_GUEST_PDF_LINK_TTL_HOURS`) and reissued on every lookup. The signature is Laravel's (HMAC with APP_KEY over path + expiry), so the link cannot be extended or pointed at another ticket. The PDF is the Task 19 pass for that one ticket, built by the same builder and renderer; the holder line shows the buyer's name and phone. The route only serves guest tickets: an account's ticket is 404 there whatever the signature, so Task 19's owner-only download is not weakened. Anyone holding a live link can download that ticket, the same trust as holding the email.
- **Rate limits.** `POST /api/guest/orders`: 10 per minute per buyer email + IP and 30 per minute per IP (`RATE_LIMIT_GUEST_ORDERS_PER_IP_PER_MINUTE`).
- **Pages.** `GET /events/{code}/checkout` and `GET /tickets/lookup`, Blade in the Task 22 design system, vanilla CSS/JS (`public/marketplace-assets/guest.css`, `guest.js`), no build step, strict CSP, no cookies. The home page's "টিকিট কিনুন" button now opens the checkout page. Organizer pricing terms appear on neither page (test-enforced, same patterns as the home page).

### Known limit: order code + email is the whole lock on a guest order

The lookup hands the tickets (PDF, QR inside) to whoever presents the order code and the buyer's email together. The code is unguessable (10 random characters) but it is not a secret in the way a password is: it is in the ticket email, on the demo checkout page, in the payment provider's invoice number and in the organizer's order list, and that list also shows the buyer's email. So an organizer account with `orders.view` can fetch the QR of a guest ticket for its own events, which it cannot do for an account holder's ticket. The organizer already controls the gate, so this does not let a stranger in, but it is a real difference from account orders. Closing it means either masking guest emails in the organizer list (support then loses the address) or making the lookup email a fresh link to `buyer_email` instead of answering directly (which removes the fallback for mail that never arrives). Left as specified; PM to decide.

### Known gap: email delivery to a guest address is not proven

Task 10 proved delivery to an account holder's address. Guest delivery uses the same code and is tested with the mail fake and a failing mailer (addressed to `buyer_email`, tickets + PDF attached, sent once, failure never loses a ticket, resend works). What no test in this repo can show is that mail reaches an arbitrary address a stranger typed: a typo, a full or non-existent mailbox, or a spam filter all look like `sent` to the application, because `sent` only means the mail server accepted the message. An account's address has the same limit in principle, but an account holder can also sign in and see the ticket; a guest cannot. The address is not verified before payment, and a mistyped address that belongs to someone else would deliver the tickets to that person.

The lookup page is the deliberate fallback: order code + the email typed at checkout bring the tickets back. Its own limit is that a buyer who mistyped the email does not know what they typed, and the order code is shown only on the checkout page before the payment redirect (and kept in that browser's local storage). Such a buyer has to go through the organizer, who can see the order's buyer name and email. There is no delivery guarantee, no "verified email" state and no SMS.

### Choices made where the brief was silent or in conflict (PM to confirm)

- **The two redirect drivers were touched, three lines each.** The brief says both "the driver's cust_* come from the buyer contact columns" and "do not touch any payment driver". The drivers read `User::find($order->user_id)`, and the fake provider rejects an empty `cust_email`, so an untouched driver cannot start a guest payment at all. `PayStationGateway::initiate()` and `FakePayStationGateway::initiate()` now read `OrderContact::of($order)`. For an account order the request is identical to before (account name and email, fallback phone), which a test asserts. Nothing else in either driver changed.
- **`tickets.holder_user_id` became nullable.** `TicketIssuer` copies `orders.user_id` into it, so a guest ticket could not be issued otherwise. `TicketIssuer` itself is unchanged.
- **Three read-only queries switched from `JOIN users` to `LEFT JOIN users`:** the organizer's order list, the organizer's ticket list, and the scanner's manual ticket lookup (`ValidationOpsController::lookup`). With the inner join a guest order vanished from the organizer's lists and a valid guest ticket answered "Not found" to gate staff. They now show the buyer's name (and, for the organizer, email) where an account's would be. The organizer does not get the phone. The scan path and its guarantees are untouched; a test scans a guest ticket at two gates and gets `valid` then `already_used`.
- **One PDF per ticket, as the brief's route says,** not one PDF per order. The emailed attachment is still the whole order.
- **`OrderController::store` now delegates to the shared trait.** Its rules, messages, status codes and response body are the same code moved, and the existing order suite passes unchanged.
- **One existing assertion changed:** `HomePageTest` expected the buy button to link to `/events/{code}`; it now expects `/events/{code}/checkout`, as the brief requires. The calendar links (Google, .ics) still carry `/events/{code}`, which has no page yet.
- **The Task 28 migration's `down()` refuses while guest orders exist** and changes nothing in that case, because rolling back would drop the only record of who bought them.

### Follow-ups noted, not built

- A payment return page. After Pay / Fail / Cancel the browser lands on the callback's JSON (`{"outcome":"paid"}`), the same as for account orders today. For a guest this is the weakest moment of the flow: the checkout page shows the order code and the lookup link before redirecting, but nothing human-readable greets them afterwards.
- Unauthenticated orders reserve stock for 15 minutes without any sign-up. The per-IP limit bounds it; a CAPTCHA or proof-of-work on `POST /api/guest/orders` is the real answer if someone starts holding inventory on purpose.
- Guest cancel of a pending order (it expires on its own after 15 minutes), guest order history, "claim this order into an account", an email-typo confirmation step, and refusing ended events for account checkout too.
- `/events/{code}` (event detail page) so calendar links stop pointing at a 404.

## OD-044 — organizer applicant flow: ID proof + review queue (Phase 3.2)

One owner decision (voice call 2026-11-27), built in two phases: this section is who may become an
organizer; OD-037 is what a new event needs before it can be published. This file used to carry both
phases under one heading, "OD-037"; the applicant flow is retitled OD-044 so each phase has its own
number. Nothing else changed.

Status: **Applicant flow built.** The event fee + approval flow is not part of this phase: it is
OD-037 (Phase 3.1), built, so an organizer-created event needs an approved request before it can
be published.

- **Flow.** A customer signs up (Task 25 landing, Customer role only), then submits ID proof at
  `GET /organizer-application`: `document_type` (`nid` | `trade_licence` | `other`) + one file
  (image/PDF, up to 10 MB). One pending application per user — a second pending one is 409.
  An admin reviews at `GET /admin/organizer-applications` (pending first): approve creates an
  Organizer (name = applicant name, status active) and grants the organizer role through
  `RoleAssignmentService::change` — the same path `UserAdminController` uses. Reject needs a reason
  (3–500 chars) and grants nothing. A decided application cannot be decided again (422).
- **Who can approve.** The queue lists/rejects for a Super Admin or an Admin with the
  `organizer.applications.review` grant. Approving ALSO needs the roles grant (`admin.roles.manage`),
  because the role grant goes through the shared service: a review-only Admin gets 403 at approve
  time (with a denied audit row) and sees the server's message.
- **ID proof storage.** The file lives on the local disk only
  (`organizer-applications/{user_id}/<uuid>.<ext>`), served to admins through
  `GET /api/admin/organizer-applications/{id}/document` (download name `id-proof.<ext>`). No public
  URL reaches it and no signed URL is ever generated for these files. What counts as ID proof is
  still TBD by the owner (admin judges manually). No email is sent — the admin contacts the
  applicant manually.
- **State.** The application table is the source of truth for the pending state; `organizers.status`
  is not extended. Audit literals `organizer.application.submitted` / `.approved` / `.rejected` are
  recorded literally but are NOT in `ActivityQuery::APPROVAL_ACTIONS`, so they do not show in
  organizer history. No throttle on the submit route (admin routes sit under `throttle:admin`).
- **Pages.** `GET /organizer-application` (applicant status + upload, `public/applicant-assets/`) and
  `GET /admin/organizer-applications` (review queue). Same shell pattern as `/refund-requests`:
  no data in the page, sign-in through `/api/auth/login`, token in memory only, no cross-panel links.
- **Tests.** `tests/Feature/OrganizerApplicationTest.php` (10 API tests) +
  `tests/Feature/OrganizerApplicationPagesTest.php` (3 page tests).

## OD-037 — event fee + approval flow (Phase 3.1)

Status: **Built (Phase 3.1).** Owner decision (voice call 2026-11-27 ~04:44 +06): every new event needs platform approval AND an admin-set fee. OD-017 is superseded for event creation. Each new event needs its own approval + fee.

- **Fee setting.** `platform_settings.event_opening_fee_bdt` — integer taka, >= 0, default 0. Super-Admin-only writes (`GET/PUT /api/admin/platform-settings`, 403 + audit otherwise); the fee is read from the DB with a config fallback (`tickabo.event_opening_fee_bdt`, env `EVENT_OPENING_FEE_BDT`, default 0). The amount is TBD by the admin; until it is set, approval is still required but no fee is charged. No online payment — manual only, by owner decision.
- **Request.** `POST /api/organizer/events/{event}/approval-request` (own draft events only; one open request per event — a second open request is 409; published events cannot request). The fee is snapshotted from the setting at request time. `GET …/approval-request` returns the organizer's own latest request. Request creation is audited as `event.approval.requested`.
- **Admin queue.** `GET /api/admin/event-approval-requests` (Super Admin / Admin with the `events.approval` grant; pending first). `POST …/{id}/record-payment` sets `fee_paid_at` + `fee_payment_note` (e.g. bKash TrxID or "cash/manual") and stays pending, audited as `event.approval.fee_paid`. `POST …/{id}/approve` requires `fee_paid_at` when the fee is > 0 (a 0-fee request may be approved directly), audited as `event.approval.approved`. `POST …/{id}/reject` requires a reason, audited as `event.approval.rejected`. All four actions are in `ActivityQuery::APPROVAL_ACTIONS`, so they appear in the organizer history feed (approvals group).
- **Publish gate.** `EventLifecycleService::publish` returns 422 unless the event has an `approved` approval request (organizer-created events only). Admin-created events are exempt — the approver does not request approval from themselves; the exemption is decided by the event's `created_by` user holding a Super Admin or Admin assignment at publish time. The gate sits after the sellable + payment-gateway checks, so the existing error keys for those failures are unchanged. A shared test helper `requestAndApprove()` in `tests/Support/BuildsTickabo.php` requests + approves through the real APIs.
- **Pages.** `GET /admin/event-approvals` (admin queue shell: list + record-payment / approve / reject) and `GET /organizer/events/{event}/approval` (organizer shell: request form + current request status). Same shell pattern as `/refund-requests`: no data in the page, sign-in through `/api/auth/login`, bearer token in memory only, strict CSP.
- **Fee visibility.** The fee is shown ONLY to a signed-in organizer (their own requests) and to admins. It never appears on any public page (home, event pages) — a test asserts the absence.
- **Tests.** `tests/Feature/Events/EventFeeSettingTest.php` + `tests/Feature/Events/EventApprovalRequestTest.php` + `tests/Feature/EventApprovalPagesTest.php`.
- **Not built in this phase.** No online fee payment. The organizer applicant flow is OD-044 (Phase 3.2); the organizer dashboard (Phase 3.3) and payout requests (Task 13) were separate builds.

## OD-040 — organizer dashboard sample (shell + events list)

Status: **Superseded by Phase 3.3 (full dashboard build, rebased onto main 9136cf42).** The sample files (sample controller, `organizer-dashboard.{js,css}`, sample test + Node harness) were removed when the full build landed; the live pages are the Phase 3.3 shell (`dashboard.{js,css}`) with tests in `tests/Feature/Events/OrganizerDashboardTest.php`. The record below is kept as the sample's history.

- **OD-017 / OD-037 conflict, resolved by the owner (2026-11-27 ~04:44 +06).** OD-037 (owner, voice call 2026-11-27) says opening a new event needs platform approval AND a fee; OD-017 said organizers publish their own events with no approval step in v1. **OD-037 stands. OD-017 is superseded for event creation.** The admin sets the fee (amount not set yet), the organizer requests, the admin settles the payment with the organizer manually and then approves; only then can the organizer run that event. Each event needs its own approval + fee.
- **OD-037 / OD-044 as briefed for this task** (now their own entries above: OD-044 for the applicant flow, OD-037 for the event fee): (1) organizer signup is admin-approved, with ID proof checked manually; (2) a new event needs approval + fee, as above; (3) staff get the QR scanner only and never the organizer or admin panel; (4) the admin sign-in lives on the admin sign-in page only, never on a public page and never linked from this dashboard; (5) links exist only inside a role's own area, with no cross-role access and no shared sign-in across roles.
- **Not built here, on purpose.** No fee field, no approval endpoint, no applicant state, no ID-proof upload, no review queue, no migration, no new API endpoint, no change to the publish flow. **Until the approval + fee build lands, the code still behaves as OD-017:** `POST /api/organizer/events` and `POST …/publish` work for any organizer without approval or fee. That build has now landed as Phase 3.1 (OD-037, above).
- **The page, `GET /organizer`.** Public shell with no data, served without the `web` middleware (no session, cookie or CSRF), strict CSP, same pattern as `/organizer/history`. Files: `OrganizerDashboardController` (shell only), `organizer-dashboard.blade.php`, `public/organizer-assets/organizer-dashboard.{js,css}`. It holds exactly four things:
  1. its own sign-in form; after sign-in the role is checked with `GET /api/auth/me` and only an account holding the organizer role goes on. Any other account is signed straight back out and sees a 403 view with no data and no links;
  2. the organizer's own events from `GET /api/organizer/events`: title, `EV-XXXXXX` code, date range in the event's timezone, venue, status tag;
  3. one disabled "Request a new event / Coming soon" card saying approval + an event fee are required and the request flow comes next. No amount, no endpoint call, nothing that submits;
  4. the eight planned sections as disabled "Soon" items (plain text, not links or buttons) with the line "More sections arrive after this sample is approved."
- **Statuses shown.** Only what the API stores: `draft`, `published`, `cancelled`. There is no stored `unpublished` state (unpublishing returns an event to `draft`). "Live now", "Upcoming" and "Past" are worked out from the dates on the viewer's device and are shown as a second tag, never stored. No "pending approval" is shown anywhere.
- **Facts found in main that shaped the page (PM to confirm the choices):**
  - **The role gate is in the page, not the API.** `GET /api/organizer/events` answers a customer, a staff member or an Admin without grants with 200 and an empty list (not 403), and answers a Super Admin with every event on the platform. The API was not to be touched, so the 403 is the page's own view, decided from `/api/auth/me`. For those accounts the page never requests the events list.
  - **Own events only, twice.** The API scopes the list; the page also drops any event whose organizer is not one of the signed-in account's own organizers before rendering.
  - **An account holding the organizer role plus another role is let in** (it sees its own organizers' events only). Refusing such accounts is a one-line change if the owner reads rule 5 that way.
  - **No link from an event to the history page.** `/organizer/history` reads no event parameter from the URL (its event filter is a dropdown filled after sign-in), so events are rendered without a link. The page has no links at all, so nothing can 404 or cross into another role's area.
  - **The words "event fee" are in the shell's HTML**, which anyone can load without signing in (the card is hidden until an organizer signs in, and no amount is shown). If the owner's rule that organizer pricing never appears publicly covers this wording too, the card text should move behind the API.
- **Tests.** `tests/Feature/OrganizerDashboardTest.php`. What the page does after sign-in is decided by its script, so those checks run the shipped script in Node against a small fake DOM (`tests/Support/Dashboard/run-organizer-dashboard.js`, standard library only), fed with the test's real API responses. Without Node they are reported incomplete, as in `TicketThemeTest`.
- **Design.** Clean and minimal, following the owner's direction for the Task 22 REDO v3 home page: white page, big black type, small tags, hairline cards, no colour blocks. System fonts only. The REDO v3 home page is not in main yet, so this was built from the written direction, not matched against it.
- **Still open:** the approval + fee flow (admin fee setting, request, review queue, the gate on create/publish); organizer applicant flow (ID proof); the other eight dashboard sections; whether the dashboard should link to `/organizer/history` (allowed by rule 5, left out because the brief limits this page to four things and the history page asks for its own sign-in).

## Task 13 — payout requests (Phase 4, minimal; builds on OD-029)

A payout-request record with a manual-disbursement workflow. The money is sent by a person, outside this system; Tickabo only records the request and its status. No new decision number.

- **What exists.**
  - Table `payout_requests`: organizer, optional event, `amount_minor`, `currency` (always `BDT`), `method`, `details`, `status`, `requested_at`, `processed_at`, `sent_at`, `processed_by`.
  - Organizer API: `POST /api/organizer/payout-requests`, `GET /api/organizer/payout-requests`.
  - Admin API: `GET /api/admin/payout-requests` (filters `status`, `organizer_id`), `GET /api/admin/payout-requests/{id}`, `POST /api/admin/payout-requests/{id}/processing`, `POST /api/admin/payout-requests/{id}/sent`.
  - Admin page: `/payout-requests` (same shell pattern as `/refund-requests`). No organizer page yet (Phase 3); the organizer uses the API.
- **Status flow.** `pending` → `processing` → `sent`. Nothing else: no reject, cancel, edit or delete, and no way back. `sent` straight from `pending` is refused (422), and a database CHECK refuses `sent_at` without `processed_at`. `processed_at` and `processed_by` are set once, by the admin who takes the request out of `pending`; the admin who marks it sent is the actor of the `payout.sent` audit row.
- **Whose request (PM decision, 2026-11-27).** `organizer_id` points at `organizers`, like `events.organizer_id`, not at `users`: the balance belongs to the organizer, so every login of that organizer sees the same requests. It is never read from the request body. It is the event's organizer when `event_id` is sent (the event must be the caller's own, 403 + audit otherwise), else the caller's only organizer. A login that belongs to several organizers must send `event_id`. The login that asked is the actor of the `payout.requested` audit row.
- **Access.** New permission keys. `payouts.request` is an organizer default and is not grantable to an Admin; a Super Admin cannot file a request on an organizer's behalf. `payouts.manage` is the admin side: Super Admin, or an Admin with an explicit platform-wide grant (in `ADMIN_GRANTABLE`), the same grant style as the refund queue. A refusal is audited (`organizer.access_denied` / `admin.payout_request`).
- **`details` is sensitive.** Only `GET /api/admin/payout-requests/{id}` returns it (the admin needs it to send the money). No list selects the column, the organizer endpoints never echo it, and neither `details` nor `method` is written to the audit log.
- **Audit / history.** `payout.requested`, `payout.processing`, `payout.sent` on the organizer resource, with `payout_request_id`, `amount_minor`, `currency`, `status` (and `event_id` when set). They appear in the organizer history under Money through the existing `payout.*` handling.
- **Rate limit.** `POST /api/organizer/payout-requests`: `payout-request`, 10 per minute per signed-in account (`RATE_LIMIT_PAYOUT_REQUEST_PER_MINUTE`). A new limiter name: `refund-request` is keyed per IP for a public form and would have shared its counter.
- **Open items.**
  - **No minimum payout in v1** (PM decision): any amount above zero is accepted; the admin decides per request.
  - **Method is free text** (PM decision): no list, no validation beyond non-empty. The method choice itself is still an open owner decision (OD-029), so it is not an enum.
  - **No balance engine yet** (PM decision): nothing computes a balance or checks the amount against sales; the admin judges each request against the organizer's orders and history. Balance computation is a separate follow-up after a live gateway runs.
  - Also open from OD-029, unchanged: payout timing/SLA, the refund-when-balance-insufficient rule, fee treatment on refunds.
  - Several pending requests per organizer are allowed (the refund queue's one-per-order rule has no equivalent here). Say so if one open request at a time is wanted.
  - No email on a status change. Organizer-facing page: Phase 3.3 follow-up — the `GET /organizer` Payouts card is real (a form posting to `POST /api/organizer/payout-requests` plus the list from `GET /api/organizer/payout-requests`); "Request a new event" stays Coming soon until the approval flow lands.

## OD-041 — shared admin sign-in shell (Phase 3.5)

One admin sign-in page for every admin page: `GET /admin/login` (OD-037: the admin sign-in lives on the admin sign-in page only, never on a public page). It signs in through the existing `POST /api/auth/login` (no new auth logic; `throttle:login` reused, failures already audited as `auth.login` with `bad_credentials` / `inactive`), checks the role with `GET /api/auth/me`, and goes to the `?next=` destination — allow-listed to `/admin/*` paths only, default `config('tickabo.admin.login_default_destination')` (`/admin/payment-gateways`). A non-admin account is signed straight back out (its token revoked at once); the shell grants nothing, the admin APIs enforce on every call. The bearer token lives in memory only (never Web Storage, never a URL), like every other shell in this codebase. No public page links to `/admin/login` (grep-style test).

- **Not rewired (PM decision, recorded so it is not "fixed" later by accident).** No existing admin shell was changed to link here. `/refund-requests` serves organizers too — they must never use the admin-only shell. `/payout-requests` would loop: with an in-memory-only token, a link-only destination page can never be used after the redirect (the redirect lands on a fresh page with no token, which shows the sign-in link again). The admin dashboard and approval-queue pages (separate tasks) link to this shell from the start instead, so they never embed their own form.
- **Resolved (owner decision 2026-11-30, PATCH-13):** login-shell + token handoff — the token survives the redirect through the shared panel session (encrypted IndexedDB, not Web Storage); see `docs/AUTH_RBAC.md` §Panel session. Original note:
- **Open choice for the owner:** if the token should survive the redirect so a signed-in admin lands straight inside a destination page, that is a sessionStorage handoff (tab-scoped, cleared on tab close, never in a URL) — deliberately NOT implemented here, because every page script in this codebase refuses Web Storage and the task brief says in-memory only. Until the owner decides otherwise, an admin signs in once at `/admin/login` (role check + destination) and once more on the destination page itself (that page's own API token).
- **Tests.** `tests/Feature/Admin/AdminLoginTest.php`. The shipped script is run in Node against a fake DOM (`tests/Support/Dashboard/run-admin-login.js`), fed with the test's real API responses, like `OrganizerDashboardTest`.

## OD-038 — Guest order history: claim into the account, only after email verification

Decision (owner, voice call 2026-11-27 ~06:36 +06, refined 2026-11-28 ~05:46 +06): a guest who buys without an account and later signs up with the SAME email sees their earlier guest orders in the account — but only after verifying that email. No verification, no claim. Registration alone links nothing.

- **Verification flow (new, minimal).** `User` implements `MustVerifyEmail` (the trait methods already come from the framework's `Authenticatable` base; `Notifiable` was added). Registration sends Laravel's `VerifyEmail` notification after the response (same terminating-callback pattern as Task 21's reset email, so an SMTP failure can never change the registration response). `GET /email/verify/{id}/{hash}` (named `verification.verify`, signed, 60 minutes, throttled) marks the address verified and fires `Verified`; `POST /api/auth/email/verification-notification` (authenticated, 6 per minute) re-sends it. The verify link opens from any mail client: no session, the signed URL plus the hash are the whole proof. `GET /api/auth/me` now reports `email_verified_at` (null until verified).
- **Claim (on `Verified`, via `ClaimGuestOrders` listener → `GuestOrderClaim::claimFor`).** Every still-guest order whose `buyer_email` equals the verified address is converted into an account order: `user_id` is set and the buyer columns are cleared — `chk_orders_buyer` allows one or the other, never both — and the order's tickets get `holder_user_id`, so they show in `GET /api/orders`, `GET /api/tickets` and on the account ticket page. The account's name and email are the contact from then on; the guest phone is not retained on the order (account orders never have one). One audit row per claimed order (`order.guest_claimed`, order code only, never the email). Idempotent: only still-guest orders match, so verifying twice claims nothing twice. A buyer who verifies long after registering is covered too, because the claim runs on the event, not at registration.
- **Guest lookup unchanged.** `POST /api/guest/orders/lookup` keeps working for orders that are still guests. A claimed order answers 404 there, exactly like any other account order.
- **What this does not do.** No `verified` middleware is applied anywhere: sign-in and buying still work unverified; only the claim is gated. Users who registered before this ships are unverified until they use the resend endpoint; their guest orders claim when they do. The claim does not touch idempotency keys, refund requests or the complimentary cap.

## OD-042 — theme-select picker + per-class gradients (Fix 2)

Task 15 (OD-031) built the theme API (`events.ticket_theme`, catalogue/show/update, banner, preview) but no page ever let an organizer pick a theme, and no admin could change one — the picker is the gap Fix 2 closes.

**REVISED 2026-11-28 (owner clarification, chat 08:22 +06 — supersedes "themes are modular, gradient-only"):** the 5 built-in themes are 5 DISTINCT full layouts, 1:1 with the 5 design images the owner sent ("ei type e just info gula bosbee" — the ticket uses THESE exact layouts, with just the info placed in them). Not gradient swaps of one layout. The Studio sample's 5 themes already match these 5 (verified for the sample PDF, which is the Purple Full-Page design — white page, banner header, no ADMIT ONE strip); the mapping is verified again when the real ticket build lands.

| Key | Design | Layout | Page | Grid | Terms | Source image |
|---|---|---|---|---|---|---|
| `purple-stub` | Purple Stub | stub (perforated stub + QR + barcode + ADMIT ONE strip) | dark | light | dark | `image-355eb1d5.png` |
| `purple-full` | Purple Full-Page | banner (full-width header, no stub, no ADMIT ONE) | light | dark | dark | `image-cd48a35d.png` |
| `maroon-gold` | Maroon & Gold | stub | dark | dark | dark | `image-a0ca96b5.png` |
| `red-black` | Red & Black | stub (gold ADMIT ONE strip) | dark | dark | dark | `image.jpg` |
| `white-red` | White & Red | stub | light | light | light | `image-14d386d9.jpg` |

The pre-revision keys (`minimal`, `concert`, `conference`, `wedding`, `sports`, `festival`) no longer exist; an event saved with one resolves to the default (`purple-full`) — a removed key never breaks a ticket. Custom themes pick `stub` or `banner` only (the old `minimal`/`band`/`frame` layouts are gone).

**Phase 4 contract (Fix 1, the PDF download — read this, do not re-derive):** `TicketThemes::forEvent($event, $ticketClass)` returns `key, name, layout (stub|banner), page (dark|light), page_bg, page_fg, grid (light|dark), terms (dark|light), primary, accent, on_primary, on_accent, strip_from, strip_to, strip_fg, strip_css, title (serif-italic|sans-bold), pill (outline|solid), has_banner, class, class_gradient`. Slots, identical in every design: header art slot 1400×560 (organizer-uploaded banner), event title, season/tagline/artists, date pill, "{CLASS} - ENTRY PASS" pill, detail grid (Ticket ID, Order ID, name + phone, Gate, Date & Venue, gate-open time), non-transferable note, Terms & Conditions (the fixed 10 bullets), QR, footer strip 1400×100 (event | artists | date), "Ticketing Partner: Tickabo". The HTML view fills every slot except Gate and gate-open time (no gate data exists on the ticket — Phase 4 places those from the gate/order data it has); the HTML view puts Price in the sixth grid cell instead. The PDF must render the SELECTED design with the real info in the same slots.

- **Picker page.** `GET /organizer/events/{event}/theme` — shell + `public/organizer-assets/event-theme.js` (token in memory only, same pattern as `/organizer/events/{event}/approval`). Built-in theme cards (name, layout, primary/accent swatches, per-class gradient chips), a custom-colours form (primary/accent/layout), and a live preview of a sample General ticket (server-rendered HTML in a div; the preview QR is not a real ticket). The page's CSP allows `style-src 'unsafe-inline'` only so the server-rendered preview (inline styles, same HTML the holder sees) can render; the page itself has no inline scripts and no inline styles of its own.
- **Header background (owner-supplied 2026-11-28).** The ticket's 1400×560 header-art slot is filled from the event's banner (`events.ticket_banner_path`, uploaded by the organizer — BannerStore validates + re-encodes). Two preset backgrounds ship in `public/ticket-assets/header-backgrounds/` (Purple moon + Sunset moon, text-free, artwork at the top with empty space below for text) and are offered in the picker for the purple themes (`TicketThemes::headerBackgroundPresets()`, carried by the catalogue + show responses); picking one copies it through BannerStore exactly like an upload (`POST /api/organizer/events/{event}/ticket-theme/banner/preset`, audited `event.ticket_banner_preset`). The picker also offers a custom upload (`POST .../banner`, the existing Task 15 endpoint) and remove (`DELETE .../banner`). The banner `max_kb` was raised 2048 → 3072 because the sunset preset is ~2.1 MB. The header upload belongs to moderator + organizer + admin ("moderator" is the admin panel — no separate moderator role exists): the admin side has the same three banner endpoints behind the `events.theme` grant. Phase 4's download renderer draws the header-background slot from the same banner path.
- **Text follows the header + contrast guard (owner rules 2026-11-28 ~08:49–08:50 +06).** Body-text colour adapts AUTOMATICALLY to the uploaded header/background image (average luminance of the stored banner via GD; the theme's page colour when there is no banner) — light text on a dark image, dark text on a light image, computed from the image, never hard-coded per theme. The picker also offers a MANUAL text-colour choice (White / Black); auto is the default and the manual choice overrides it when set. A final CONTRAST GUARD flips the colour if it would match the background, so white-on-white and black-on-black can never happen (this fixes the reported bug: black body text turning unreadable on a dark theme). Contract: display options ride in `events.ticket_theme_colors` (`text_color: auto|white|black`, `fit`, `page_size`; a theme change never wipes them); the show/catalogue responses carry `display_options` + the resolved `text_color_resolved` (`#FFFFFF` / `#000000`). The HTML view + PDF (Phase 4 renderer) apply the resolved colour.
- **Header fit + page size (owner rule 2026-11-28 ~08:49 +06).** The upload flow offers "Fit to image" / "Fit to page" (`fit: image|page`) and page sizes A4 / Legal / A3 (`page_size`), stored with the display options above and carried in the show responses. The renderer (Phase 4) implements the fit/crop + page-size behaviour.
- **Upload roles (owner rule 2026-11-28 ~08:50 +06).** Header upload: moderator + organizer + admin (admin banner endpoints exist behind the `events.theme` grant). FULL-BACKGROUND upload: moderator + admin ONLY, never the organizer — the background slot + endpoints now exist (FINAL A4 TICKET SPEC, below).
- **Correction 2026-11-28 ~08:48 +06 (owner, voice call — supersedes any full-ticket use of the 2 images):** the preset images are header-slot artwork ONLY — they must never be used as the ticket design itself. The ticket keeps its own separate design: the 5 layouts (Purple Stub / Purple Full-Page / Maroon & Gold / Red & Black / White & Red) stay the design, with the header artwork as a separate slot. Verified in Fix 2: the banner renders only inside the header (`tickets/themed.blade.php`, header `<img>`, max-height 180px), never as a page background or layout. **The separate background-image upload slot is BUILT in round 22 (FINAL A4 TICKET SPEC, below)** — `BannerStore::storeBackground()` + admin-only endpoints + picker step 1 + renderer support via `TicketThemes::forEvent()['background_path']`.
- **One theme per event.** The organizer picks their own event's theme; an admin changes any event's theme from the same page (the JS picks the organizer or the admin API after the `/api/auth/me` role check; the back link goes to `/organizer` or `/admin` by role). Admin side: `GET/PUT /api/admin/events/{event}/ticket-theme` + `GET .../preview` — Super Admin, or Admin with a platform-wide `events.theme` grant (new, in `ADMIN_GRANTABLE`). Same validation, same storage, same audit action (`event.ticket_theme_updated`, `by_admin: true` on the admin side); a denied admin change is audited (`ticket_theme` / `denied`) and lands nothing.
- **Per-class gradients.** `TicketThemes::gradientForClass($class, $theme)` returns `css` (`linear-gradient(<angle>deg, <from>, <to>)`), `from`, `to`, `angle`, `on_gradient` (black/white vs the gradient midpoint, ≥ 4.5:1). Both stops are mixes of the theme's primary + accent, so no class escapes the event's look. Seeded classes: General (pure primary → accent, 135°), VIP (120°), VVIP (105°), Premium (150°), Early Bird (90°). Category names are decided by admin/moderator, not fixed in code (OD-031): an unseeded name gets a deterministic gradient (crc32 pick among the seeded blends), never an error.
- **Where the gradient renders.** The HTML ticket view (`TicketRenderer`, `tickets/themed.blade.php`) uses the ticket's own class gradient for the header (stub art area / banner) and the footer strip, and renders the theme's full layout (stub vs banner header, dark/light page, light/dark detail grid, dark/light Terms panel, serif-italic vs sans-bold title, outline vs solid class pill). The PDF entry pass (Fix 1, Phase 4) reads the same contract — `TicketThemes::forEvent($event, $ticketClass)` + `gradientForClass()` — so the download matches the view. Field contract, shared by both fixes: `events.ticket_theme` (key), `events.ticket_theme_colors` (custom `{primary, accent, layout}`), `events.ticket_banner_path`.
- **API shape.** The show responses (organizer + admin) now carry the full catalogue (`themes`, each with `class_gradients`) and the current theme's `class_gradients`, so the picker renders from one call. The catalogue endpoint carries `class_gradients` per theme too. Additive only — no existing field changed.
- **Tests.** `tests/Feature/Tickets/TicketThemePickerTest.php` (seeded gradients distinct + readable, unknown class stable, custom colours, VIP rendering, organizer/admin preview, admin override + grants + audit, picker shell, no theme text on public pages; plus the 5-layout catalogue in order, stub renders ADMIT ONE / banner does not, legacy keys fall back to the default). `TicketThemeTest` updated for the 5 layouts (stub header + ADMIT ONE, banner header, T&Cs panel, footer strip, Ticketing Partner line) and the merged dashboard's theme-tab test updated the same way.
- **Panel option order (owner rule 2026-11-28 ~08:57–08:58 +06 — exact order, keep it).** The Studio panel presents the options in exactly this order: (1) Background — the 2 preset backgrounds + an upload option; (2) Theme — preset themes matched to the background, in our colours, background stays glassmorphism; (3) Header Upload — the top header image (e.g. the Sample Fest header); (4) View — preview; (5) Page Size (A4/A3/paper size) — BEFORE Print; (6) Print — shows a print preview of a sample page; (7) Save. "Page Customize" (text colour / fit / page size) is step 5, headed "Page Size" with "Page Customize" in the copy, top-level and clearly labelled, not nested or hidden. The picker implements this order with numbered headings 1–7 (asserted by heading order in the shell test).
- **Per-category save (owner rule 2026-11-28 ~08:58 +06).** A design is saved PER ticket category — a design saved for VIP means VIP buyers see that design; another saved for Premium means Premium buyers see theirs — applied automatically per layout. Stored in `events.ticket_theme_colors['by_class'][<class>]` (same JSON column, no migration): theme key + optional custom colours + display options; the event-level theme stays the default for classes without a saved design. `TicketThemes::forEvent($event, $class)` applies the class design when one exists; both update endpoints accept optional `class` (validated against the 5 classes); the show responses carry `classes` + `class_designs`; the preview accepts `?class=` so the View step shows the category being saved. Audited as `event.ticket_theme_updated` with `class`.
- **Ticket-page separation (owner correction 2026-11-28 ~08:53 +06).** No ChatGPT prompt section and no upload / moderator-role controls inside the ticket view — they belong in the organizer/admin panel (Artwork & Media). Audited in Fix 2: zero "chatgpt"/"prompt" hits in the ticket view, picker, or ticket modules; zero upload/preset/display references in `themed.blade.php`. The ticket view shows only the ticket design + layer controls; all upload/role controls live in the picker panel.
- **Layer 1 + glassmorphism (owner rules 2026-11-28 ~08:54–08:56 +06).** Layer 1 contains exactly ONE background — the organizer's image — with NOTHING underneath it (no wash/backdrop layer under the background); shapes/text/QR sit directly on it. Verified in Fix 2: the header banner image is opaque (BannerStore re-encodes) and is the sole background of its slot — the gradient below it is the title band, part of the ticket's own design, not an under-layer. The layer OVER the background is frosted glass — very low opacity, background image visible through it — replacing the plain solid ticket-card surface. The glass surface is drawn by the renderer (Phase 4): spec is a translucent frosted layer (very low opacity + blur where the renderer supports it), never an opaque card over the image. The full-background slot itself is BUILT in round 22 (FINAL A4 TICKET SPEC, below): the background image is layer 1, the glass veil (configurable opacity, default 12) is layer 2.
- **True page size + A4 default (owner rules 2026-11-28 ~08:56–09:04 +06).** The ticket page canvas IS a true A4 / Legal / A3 page with correct proportions, not an arbitrary size — the page-size selector sizes the canvas (`@page { size: <page_size> }` in the ticket HTML; Phase 4's renderer produces the page at the true paper size). A4 is the DEFAULT (Legal/A3 remain selectable); the full ticket fits inside one A4 page. Published design specs the designer designs to: header 1400×560, footer 1400×100, background A4. The HTML view applies the resolved body-text colour (`text_color_resolved`, page-based) and carries the banner-aware `text_color_on_header` for text over the header image.
- **Print preview: whole page, side space (owner bug + follow-up 2026-11-28 ~09:03 +06).** The print preview must show the WHOLE page — nothing cut off at the bottom, at ANY page size. Fix 2: no fixed heights, no clipping in the ticket; `@page` margin `0 10mm` (side space widened towards the sides, top/bottom kept at 0 so the whole page still fits); `@media print` drops the body padding and rows never split across a page break (`page-break-inside: avoid`), so a break falls between sections, never through one. The panel preview box (`.preview-box`) has no max-height/overflow clipping. The Print step opens the sample page in a new window and prints it; Phase 4's renderer/print output must fit the full page the same way.
- **FINAL A4 TICKET SPEC (owner 2026-11-28 ~09:10 +06, typed message — AUTHORITATIVE, consolidates and SUPERSEDES all earlier ticket-design relays, including the 7-step panel order above).** Problem it fixes: in the A4 page the ticket's content width was far too small (too much empty space on both sides) and the full-page background was covered by a separate purple panel. Primary objective: the ENTIRE ticket (header, ticket info, terms, QR, footer, ticketing-partner branding) fits inside ONE A4 page by default. Page layout: A4 210×297 mm; ~190 mm usable content width with 10 mm margins each side; no narrow ticket container in the middle of a wide page; no excessive padding or vertical spacing; background artwork covers the entire page; no clipping, overflow, missing footer, or unnecessary second page. Layer architecture: (1) full-page background image; (2) optional low-opacity glass layer; (3) independent header artwork; (4) ticket shapes and info containers; (5) dynamic ticket info; (6) server-generated QR code; (7) footer artwork and branding. The background is NEVER duplicated inside the header, and the extra solid purple container covering the background is removed. Studio panel order — 11 steps, REPLACING the 7-step order: (1) Background presets + custom upload; (2) Theme presets + accent colours; (3) Glass opacity control; (4) Independent header image upload; (5) Image crop, fit and positioning; (6) Automatic, white and black text colours with contrast protection; (7) Page size A4/A3/Legal; (8) Ticket category selection; (9) Full-page preview; (10) Print preview and print; (11) Save template. Permissions (enforced server-side): full-page background upload = Admin + Moderator; header artwork upload = Admin + Moderator + Organizer. Category templates: separate saved configurations for General, VIP, VVIP, Premium and other categories, applied automatically when a customer purchases a ticket. Designer asset specs (300 DPI): A4 background 2480×3508, A3 background 3508×4961, Legal background 2550×4200, header artwork 1400×560, footer artwork 1400×100, marketplace poster 1600×1000 — all background assets free of text, QR codes, barcodes and info containers (recorded in `config/ticket_themes.php` → `asset_specs`, carried by the catalogue + show responses).
- **FINAL A4 TICKET SPEC — how Fix 2 implements it (round 22).** The full-page background slot EXISTS now (it was the open follow-up above): `BannerStore::storeBackground()` / `removeBackground()` (same GD validate + re-encode as the header banner, print-width config `ticket_themes.background`, `ticket-backgrounds/` prefix, path in `events.ticket_theme_colors['background_path']` — same JSON column, no migration; a per-category design may override it). Endpoints `POST/DELETE /api/admin/events/{event}/ticket-theme/background` — Admin + Moderator only (Super Admin / Admin with the `events.theme` grant); the organizer side has NO background endpoint at all, and the picker hides the upload unless `can_upload_background` is true. Display options grew: `glass_opacity` (0–100, default 12 — very low), `background_fit` (cover|contain), `background_position` (center|top|bottom), `header_position` (center|top) — validated on both update endpoints, merged the same way as the older options, carried per-category in `by_class`. The ticket HTML (`tickets/themed.blade.php`) renders the background as the full-page layer (`max-width:720px` ≈ 190 mm, body padding 0, `@page` 10 mm side margins), the glass as a translucent white fill at the chosen opacity, and the header/stub cells transparent when a background is set — no solid panel over it. STACK FLAG (reconciled): the owner's text said \"preserve Livewire, Dompdf\", but the real stack is Laravel + Blade + Tickabo's OWN `PdfDocument` class + own QR classes — Livewire is NOT present and Dompdf is NOT the PDF engine; this spec applies to the REAL stack. Glassmorphism is simulated with translucent fills (rgba), never `backdrop-filter` (asserted absent from the ticket HTML, panel CSS and picker JS). NO height-shrink (layered-sample v7 warning, 2026-11-28 ~09:18 +06): the ticket is NEVER scaled down to fit the sheet height (no transform/zoom/scale anywhere — asserted); height is fitted by compacting header/terms/padding instead. The v7 sample's own verification found the same narrow-content failure (~70% sheet width, ~15% empty each side) — the correction went to the sample; the real build must not repeat it. COMPACT STEPS (v7 full-width fix VERIFIED in audit 2026-11-28 ~09:22 +06 — the sample's `fitTicket()` no longer shrinks width to fit height; the ticket stays pinned at width:100%, A4 ~190 mm usable, 10 mm margins, and height fits by compacting the inside layout): compact-1 tightens the header, Terms padding and title; compact-2 tightens the info cells, Terms, QR and footer, with the stub wrapping to two columns — width NEVER narrows; header/info/full Terms/QR/footer/branding all on one A4 page, nothing clipped. Fix 2 applies the same rule: the Studio preview pins the ticket at full width (asserted: `width="100%"` + `max-width:720px`) and compacts the inside layout (padding, step 1); the stepped compaction in the PDF is the Phase 4 renderer's job. (Note: the sample's print-preview modal was NOT clicked directly in that audit — it clones the stage node, so it inherits the same fit.) ACCEPTANCE (owner's emphasis): a browser preview looking right is NOT enough — the task is not complete until the ACTUAL generated A4 PDF is verified as a single page without clipping, with real PDF generation, long attendee/event names and full T&Cs. That check belongs to the REAL BUILD: Phase 4's renderer implements the page layout + layer architecture + those acceptance tests (Fix 2 only carries the resolved values — `background_path`, `glass_opacity`, `background_fit`, `background_position`, `header_position` — in `TicketThemes::forEvent()` for the renderer to read). Remove AI prompts, developer instructions, layer debugging controls and permission descriptions from the customer-facing ticket (audited: none in `themed.blade.php`). Footer artwork (1400×100) and marketplace poster (1600×1000) slots are NOT built here — no designer files for them exist yet; the specs are recorded and the slots are a follow-up when the assets arrive. The 5 ticket layouts, A4 default and all earlier rules stand where not superseded by this spec.
## OD-039 — the ticket download serves the designed ticket (2026-11-28, Phase 4; owner chat 08:22 +06; rebased onto OD-042 in round 22)

The ticket download (`GET /api/orders/{code}/tickets.pdf`, `GET /api/guest/tickets/{code}/pdf`) served the
Task 19 pass: black text on white, unthemed, no header artwork, no QR in the header, no colour. The owner
showed on voice that a test PDF generated outside the app (plain text, "Template: 02 Modern Event Pass",
"Design version: v2", "Sample test PDF - not a real ticket, no QR validity") is what a download must NOT
look like. That placeholder text exists nowhere in the app codebase and no app route serves it; the fix is
the renderer rework below, not removing a generator.

- **Five designs, not gradient swaps (owner refinement, supersedes the "only the colours/gradient change"
  rule in the design spec).** The five Studio designs in `~/workspace/user/media_library/image/` are five
  distinct full layouts, and the PDF renders the SELECTED one with the real ticket info in the same slots:
  (1) `image-355eb1d5.png` Purple Stub — dark page, stub header with ADMIT ONE strip; (2)
  `image-cd48a35d.png` Purple Full-Page — white page, full banner header (this is the 05:57 sample ticket);
  (3) `image-a0ca96b5.png` Maroon & Gold — dark page, stub header; (4) `image.jpg` Red & Black — dark page,
  stub header; (5) `image-14d386d9.jpg` White & Red — white page, stub header, light terms box. The picker
  maps 1:1 to these five (OD-042 reads the same catalogue). The old six Task 15 built-in themes
  (minimal/concert/conference/wedding/sports/festival) are replaced by these five keys
  (`purple-stub`, `purple-full`, `maroon-gold`, `red-black`, `white-red`; default `purple-full`); an event
  holding an old key falls back to the default through the existing resolve() fallback.
- **Slots (every design).** Header artwork (organizer banner, flattened to the 2.25:1 header slot, or the
  theme primary band); event title as real text (in the band when there is no banner, below the artwork
  when there is one); the "<TIER> - ENTRY PASS - N of M" title pill; the bordered 2x3 detail grid
  (TICKET ID / GATE, ORDER ID / DATE & VENUE, TICKET HOLDER + phone / CITY); the non-transferable notice;
  the terms box with the QR beside it; the footer strip (event title left, short date right, on the theme
  primary); "Ticketing Partner: Tickabo" under the strip. A stub header also carries a second QR, the
  ticket number running down, a barcode drawn from the ticket code, and the ADMIT ONE strip. Sample-only
  elements are never drawn: the SAMPLE ribbon, the slot notes, "SAMPLE TICKET — NOT VALID FOR ENTRY".
- **What the PDF primitives cannot do.** No rounded corners (pill, grid and boxes are square-cornered), no
  icons in the grid, no perforation notches (the dashed line marks the stub edge), and the barcode is a
  decorative bar pattern from the ticket code — the QR is the only thing that admits anyone. The footer
  strip is drawn in the theme primary (there is no footer-image field yet); the gate-open time has no
  source field, so the grid's third cell shows the city. Per-tier gradients are NOT rendered as such: the
  five designs replace that rule (the per-class gradient is available in the resolved theme as
  `class_gradient` for the HTML view; the PDF does not draw it).
- **Properties preserved.** One page per ticket; the QR decodes to the account-page credential (both QRs on
  a stub page); the email attachment is byte-identical to the download; the download is owner-only; a PDF
  failure never blocks issuance or the email. Deterministic: the same pass gives the same bytes. The golden
  pass was re-captured for the redesigned layout (14,334 bytes) and again for the OD-042 rebase (14,634
  bytes, SHA-256 f497e540…).
- **Theme data (OD-042 rebase, round 22).** `config/ticket_themes.php` carries, per theme, `layout`
  (stub|banner), `page`/`page_bg`/`page_fg`, `grid`/`terms` (light/dark), `strip_*`, `title`, `pill`
  (OD-042); the renderer reads the resolved theme from `TicketThemes::forEvent($event, $class)` — the
  builder resolves it per the first ticket's class, so a per-category saved design wins for that class (a
  multi-class order renders every page in the first ticket's class theme). The renderer falls back to a
  hard-coded copy of the OD-042 default design (purple-full, primary #4C1D95) when a pass carries no theme,
  so it stays usable without the Laravel config. Content margin is 28.35 pt (10 mm sides, ~190 mm usable,
  FINAL A4 TICKET SPEC §17).
- **NOT YET (open rebase remainder).** The full-page background image (`background_path`) and the glass veil
  (`glass_opacity`, default 12) are carried in the resolved theme but the PDF renderer does not draw them
  yet — it fills `page_bg` and draws solid fills; no ExtGState/alpha support exists in `PdfDocument`. The
  §17 acceptance — the ACTUAL generated A4 PDF verified as a single page without clipping, with long
  attendee/event names and full T&Cs — still belongs to the real build and is not yet asserted.

## OD-043 — phone number MANDATORY at ticket purchase (owner, voice call 2026-11-28 ~11:54 +06)

Decision: when buying a ticket, the customer MUST provide a phone number. No platform fallback number, no silent substitution.

- **Why.** PayStation's initiate-payment API lists `cust_phone` as Required — an initiate without a phone is rejected. "It should work without a phone" is not possible with PayStation.
- **Account orders (the gap).** Guest checkout already required it (`GuestOrderController`: `buyer.phone` required + `BdMobile::normalize`, invalid BD mobile → 422). Account orders did not: `OrderContact::of()` returned phone null for accounts and both PayStation drivers fell back to `PAYSTATION_CUSTOMER_PHONE_FALLBACK` (env, never set) — an account purchase would have sent `cust_phone` null and failed.
- **What changed.**
  - `POST /api/orders` now requires `buyer.phone` too (same required + `BdMobile::normalize` rule and message as guest checkout). It applies to every account order, including zero-total ones — the phone is collected at purchase, not at payment time.
  - The phone is stored per order in `orders.contact_phone` (new nullable column, normalized to 01XXXXXXXXX). The `buyer_*` columns stay guest-only: `chk_orders_buyer` is untouched, so an account order still has all three `buyer_*` columns NULL.
  - `OrderContact::of()` reads `contact_phone` for account orders. Both PayStation drivers send the buyer's own number as `cust_phone` and refuse to initiate (`buyer.phone` 422) when an order has none — no order proceeds without a customer-supplied phone.
  - **Fallback retired.** `customer_phone_fallback` is gone from both drivers (`fromConfig` no longer requires it), from `config/tickabo.php` (both the PayStation `PAYSTATION_CUSTOMER_PHONE_FALLBACK` and the fake `FAKE_PAYMENT_CUSTOMER_PHONE` entries), from `GatewaySettings::FALLBACK_FIELDS` and the admin detail response, from the admin update validation and the `PaymentGatewaySetting` fillable, and from `.env.example`. The `payment_gateway_settings.customer_phone_fallback` column remains in the database, unused — no code reads or writes it any more; dropping it is a follow-up if wanted. The PayStation go-live checklist in `docs/PAYMENT_GATEWAYS.md` loses the "set `PAYSTATION_CUSTOMER_PHONE_FALLBACK`" item.
- **OD-038 note.** OD-038 said "the guest phone is not retained on the order (account orders never have one)". That sentence is superseded for new account orders: they now carry a per-order `contact_phone`. The claim itself is unchanged — it still clears the guest buyer columns and does not backfill `contact_phone` (the phone was needed at payment time, which already happened before the claim).
- **Tests.** `tests/Feature/Orders/AccountOrderPhoneTest.php` (missing/invalid phone → 422; valid phone stored normalized; the number reaches the provider; a driver refuses an order with no phone). Existing account-order tests now send `buyer.phone`; driver-config tests no longer pass a fallback.

## OD-045 — PayStation charge paid by the CUSTOMER (owner, voice call 2026-11-28 ~12:13 +06)

Decision: the PayStation gateway charge is paid by the CUSTOMER, not the platform. The driver sends `pay_with_charge = 1` on initiate-payment, so PayStation adds the charge on top of what the customer pays.

- **What changed.**
  - `config/tickabo.php`: `PAYSTATION_CUSTOMER_PAYS_CHARGE` env default flipped `false` → `true`, and `.env.example` now shows `true`. The admin panel's existing `customer_pays_charge` boolean setting follows the same value (DB row wins when set, otherwise the env default) — a Super Admin can still switch it off per gateway, and the driver keeps working when the panel has never set it.
  - `PayStationGateway::fromConfig()`: a config block without the key now defaults to customer-pays (`?? true`, was `?? false`), matching the env default.
  - The fake demo driver is untouched (it is OFF forever; its demo checkout still shows the old split for reporting only).
- **Settlement consequence (updates OD-029 for PayStation).** The "then gateway charge" deduction step drops out — the organizer's remainder is gross minus the 10% platform fee only; the charge no longer comes out of proceeds. Other gateways keep the OD-029 order (fee first, then gateway charge) when they arrive.
- **Charge rate (verified 2026-11-28 from the PayStation merchant dashboard, store DokanXpress).** Percentage only, no fixed fee. Customer-bears column applies now: bKash 1.84%, Nagad/Rocket/Upay 1.53%, most other MFS 1.52%, RTN Bank Asia/DBBL/IBBL 0%, Visa/Mastercard 2.14%, Amex 3.21%. Single display/reference value `PAYSTATION_CHARGE_PERCENT=1.84` (bKash, the dominant method) in `.env.example` — it must NEVER be used as an exact figure in any settlement math, because PayStation computes the per-method charge itself at its hosted checkout and Tickabo never sees the customer's method before that page. The actual charge per order must come from PayStation's own transaction/settlement record if exact reporting is ever needed (future task, not this one). No per-method handling is built in Tickabo.
- **Tests.** `tests/Feature/Payments/CustomerPaysChargeTest.php` (default sends `pay_with_charge=1`; explicit `false` still sends `0`; config default is true; the admin panel's effective config defaults to true with no DB row).

## OD-046 — home page redesign as real repo code, with an admin editor (PM brief, base `07445e33`)

Decision: `GET /` is rebuilt from the approved design and shows real data only. Demo or sample events never fill it; `?preview=demo` keeps its old page exactly as before.

- **Page.** `marketplace/homepage.blade.php` with `home.css` / `home.js`. Search (`?q=`), city (`?city=dhaka` or the name) and category (`?category=`) run server-side through `PublicEventListing`; cards and prices come from `HomeEventCards`, the calendar from `HomePage::build`.
- **Categories.** `events.category` (nullable): concert, show, meetup, workshop, conference, run, theatre, other. The organizer sets it at create/update. An event with no category shows only under "all".
- **Artwork model (decided).** Per event, three slots: header 1400×560, footer 1400×100, promo 1600×1000 (`ArtworkStore`, same byte checks and GD re-encode as `BannerStore`, 2048 KB). The organizer uploads for own events, an admin for any event by `EV-` code. Site-level images (hero picture, hero background, footer strip, promo poster) are uploaded in the admin editor; a built-in SVG is the last fallback. Served by `GET /artwork/{code}/{slot}` and `GET /artwork/site/{slot}`.
- **Admin editor (`/admin/homepage`).** Every text on the page is one field (199 of them, `config/homepage.php` holds the labels and the current copy as defaults; edits live in `homepage_settings`). Also: the four site images, footer social links (an empty link hides it), Featured / Upcoming / hero picture on or off, and which events are featured and in what order (none picked: the next three upcoming). Changes show at once. Needs Super Admin or the new `homepage.manage` grant. Every change is audited.
- **The editor refuses pricing wording.** A text that mentions a fee, a commission or "10%" is rejected, so the "no fee text on public pages" rule can't be broken from the panel.
- **Newsletter.** `POST /api/newsletter/subscribe` stores the address (`newsletter_subscriptions`, unique). It does not send anything yet.
- **Deviations from the design, on purpose.**
  - No Inter font: none is in the repo and no CDN is allowed. System UI font for Latin, Hind Siliguri for Bangla.
  - The favourites heart is removed (there is no favourites feature).
  - Footer policy links (privacy, terms, cookies) and the "বাংলা | English" switcher are left out: those pages and a second language do not exist.
  - The promo card's button leads to the newsletter form.
  - Social links are monogram buttons (Fb, Yt, Ig, In), not brand logos.
  - The page is its own document, not `marketplace/layout.blade.php` (that layout carries the old header and footer for five other pages, which keep their look).
- **Open.** Policy pages; a second language; sending the newsletter; whether the other public pages should get the new look.
- **Tests.** `tests/Feature/Marketplace/{HomePageRedesignTest,EventArtworkTest,NewsletterTest,HomepageAdminTest}.php`, `tests/Feature/Events/EventCategoryTest.php`.

## OD-047 — scanner: guided staff setup, connect requests, Bangla wording, redesign (PM brief, same patch)

Decision: after sign-in a gate worker taps one button, "আমি স্টাফ হিসেবে কানেক্ট হতে চাই". An organizer (own event) or an admin approves with a gate, and the phone sets itself up: event, gate, device, ticket list.

- **Who receives the request (decided here, please confirm).** The brief says "the organizer", but an account is not tied to one. A waiting request is shown to an organizer when (a) the person opened that event's staff link (`/scanner?event=<id>`, shown with a copy button in the Staff tab), (b) the person has worked one of the organizer's events before, (c) the organizer types the code shown on the person's phone (`SC-XXXXXX`), or (d) — Brief H H-D1, DECISION-1 decided by the owner (voice call 2026-12-12 ~16:29) — the request names no event at all (plain `/scanner`, first-timer): it is listed for every organizer as an unaddressed request, and the organizer who answers it picks one of their own events + an active gate. Once approved for an event it belongs to that event's organizer only. An admin with the platform-wide `staff.manage` grant sees all of them. Nobody else can see who asked. Brief H H-D1 v2 (owner decision 2026-12-13) adds two guards on the unaddressed pool: an organizer declining an unaddressed request declines only for their own scope — the request stays pending for every other organizer until someone approves it — and an unaddressed request shows the organizer a masked email (first character + `***` + `@domain`) and no device detail until it is approved, when the approving organizer sees the full details. The admin list is untouched by either guard.
- **Approval grants nothing by itself.** It fixes event + gate and records the approver. The phone that asked finishes: it signs `tickabo-staff-connect:v1\n<request id>\n<user id>` with its device key, so another phone on the same account cannot use the approval. Then, in one transaction: staff role if missing, device (kept if this phone already has one for the organizer), assignment until the event ends. The device token goes to that phone once.
- **Fails closed.** Gate closed, event cancelled or ended, approver no longer allowed: nothing is granted and the request is closed.
- **Cancelling a staff member.** Unchanged: organizer "Remove" in the Staff tab, admin "Revoke" in the dashboard. Both work on people who came in by connect request. The phone then shows a red light and says the person was removed. Revoking the assignment also marks the connect request that produced it `revoked` (audit `staff.connect_revoked`), so the phone's own request no longer reads as connected. An unanswered request can be declined, and an approval can be taken back until the phone has used it.
- **App.** Five labelled steps; a blinking status light with the same words beside it (red = stuck here, yellow = waiting for approval, blue = setting up, green = ready). The stuck-step message is a small notification with a close button, shown first on every open while setup is incomplete. No voice. Gate code, admin device + token, manual ids, the assignment dropdown and snapshot refresh are under "আরও অপশন". One-second opening card "TICKABOO STAFF". Everything staff read is Bangla. Light iOS-style theme (#101828, #6941C6, #F4F3FF, #F8FAFC, #FFFFFF).
- **Limits.** `staff_connect` in `config/tickabo.php`: a waiting request lapses after 24 h; request and poll rate limits.
- **Deviations.** Inter is not bundled (same reason as OD-046); Bangla uses the Hind Siliguri files already in `public/marketplace-assets/fonts`, cached by the service worker. People who set "reduce motion" get a steady light. The decline reason is kept for the audit trail and not shown to the staff member.
- **Found, not changed — since fixed by OD-050.** `POST /api/scanner/join` (gate codes) answered 500 on a server with no snapshot signing key, after the join was saved. The connect route handled that case; the gate-code route was left alone at the time (scope). OD-050 wraps the join's snapshot issue in the same try/catch, so the join now succeeds without a ticket list.
- **Organizer inbox (Phase 4, read-only).** `GET /api/organizer/connect-requests[?code=SC-XXXXXX]` lists the same visible rows across all of the organizer's own events, under the same rule above — Brief H H-D1 decided DECISION-1: a first-timer with no event and no code is now listed here as an unaddressed request ("No event yet"); the organizer picks one of their own events + a gate to answer it. The dashboard home shows the inbox with a link into the event; answering still happens from the event's Staff tab, which is the only place Approve/Decline live.
- **Tests.** `tests/Feature/Validation/StaffConnectRequestTest.php`, `tests/Feature/Validation/StaffConnectInboxTest.php`, `tests/Feature/Scanner/ScannerPageTest.php`.

## OD-048 — admin dashboard (Phase 3.4)

Status: **Built (merged as PR #40).** `GET /admin` — one page, same shell pattern as `/admin/payment-gateways` (no data in the page, sign-in through `/api/auth/login`, bearer <redacted> in memory only, strict CSP).

- **Sections.** Approval queues — event approvals + organizer applicants, counted live from their real queue APIs (`GET /api/admin/event-approval-requests`, `GET /api/admin/organizer-applications`) with a link to each queue page; a queue shows Coming Soon ONLY while its flow is not merged yet (its API answers 404). Users & roles — list + change roles via the existing API (`GET /api/admin/users`, `POST /api/admin/users/{user}/roles`). Devices — list + approve/revoke (`GET /api/admin/devices`, `POST …/{device}/approve`, `POST …/{device}/revoke` with a reason). Activity log — recent platform activity (`GET /api/admin/activity`). Staff assignments — list + revoke (`GET /api/admin/staff-assignments`, `POST …/revoke` with a reason). Only the validation override stays Coming Soon: no list of validation events exists yet (only `POST /api/admin/validation-events/{id}/override` by ID), so there is nothing real to show.
- **Access.** Super Admin sees everything; an Admin sees only the sections their explicit grants allow (a section whose list call answers 403 stays hidden); everyone else is signed straight back out after the `/api/auth/me` role check. All admin actions are audited (existing audit actions).
- **Look.** The page reuses the shared admin shell CSS (`history-assets/history.css`); the 21st.dev white/minimal look from the prompt was not applied, to keep the admin shells consistent — a restyle is a one-file change if the owner asks for it after approving the sample.
- **Tests.** `tests/Feature/AdminDashboardTest.php` (6 tests: shell assertions + API-level grant checks; users/devices endpoint behaviour is covered by `tests/Feature/Admin/DeviceAdminTest.php` and `tests/Feature/Admin/RoleManagementTest.php`).

## OD-050 — scanner login gate (Phase 3A staff auth; Brief A / mismatch #2)

Decision: opening the scanner link shows a LOGIN page first; the staff app only after passing login. Today the link auto-opened the full staff portal without login — the owner calls this a security threat (voice call 2026-11-30 ~04:58 +06).

- **Gate.** `GET /scanner` is a sign-in-only shell: the 1s `TICKABOO STAFF` splash, the staff sign-in form (email + password, autocomplete username/current-password, forgot-password link) and nothing else — no scan view, camera button, manual QR input, tabs, setup steps, connect button or gate-code form in the served HTML. `GET /scanner/manifest.webmanifest` and `/scanner/sw.js` stay public (PWA install + service worker cannot sign in).
- **Handoff (owner decision 2026-11-30 ~12:37: login-shell + token handoff; cookie SPA rejected).** The full app shell is `GET /scanner/app`, behind `auth:sanctum` + `active`, so only a signed-in account ever receives it. The app fetches it with the bearer token in an `Authorization` header — never in a URL, never in HTML served to anonymous visitors, never in logs. The shell holds no secrets and no data, so the phone keeps a copy (same page version only) in IndexedDB to open the app offline; signing out deletes it and reloads the sign-in-only shell. A response that is not the shell is never injected (the app checks for the scan view first).
- **What did NOT change.** Sign-in itself is the existing `POST /api/auth/login` (any active account, staff included); the bearer token still persists encrypted in the phone's IndexedDB (AES-GCM, non-extractable key), so a signed-in staff member stays signed in across reloads — the scanner never had the panels' tab-scoped session problem (MISMATCH-049, PATCH-13, separate lane). Device-key binding/approval, connect requests, gate-code join, scan scope (staff ∩ device ∩ event ∩ gate) and offline snapshot/scan/sync are untouched. Staff still get 403 on every organizer/admin route.
- **Also fixed here (OD-047 "found, not changed").** `POST /api/scanner/join` answered 500 on a server with no snapshot signing key, after the join was already saved. The join now wraps the snapshot issue in the same try/catch as `StaffConnectController::complete()`: the join succeeds, the device token is returned once, the failure is audited as `snapshot.issue_failed`, and the phone scans online and fetches its ticket list later.
- **Out of scope (not built here).** The first-timer connect-visibility hole (mismatch #1) was closed by Brief H H-D1, which decided DECISION-1: a request sent from plain `/scanner` with no `?event=` link is now listed in every organizer's inbox as an unaddressed request. Gate–category binding (OD-049) is a separate build. The "Load Ticket" button is Phase 3B ticket loading, not auth.
- **Tests.** `tests/Feature/Scanner/ScannerPageTest.php` (login shell, app shell, no-secrets on both, manifest/sw, script rules), `tests/Feature/Validation/GateCodeOnboardingTest.php` (join without a signing key).

## OD-049 — gate–category binding (owner, 2026-12-05)

Decision: a ticket category ("category" is `TicketType.name` — VIP, General, and so on; there is no
category column) is admitted only through the gates the organizer binds it to. The problem it closes:
a VIP ticket scanned valid at the General gate and a General ticket at the VIP gate (mismatch #14/#25).

- **Organizer assigns gates per category before publish (pick existing gates).** `GET` /
  `PUT /api/organizer/events/{event}/ticket-type-gates` (`organizer.ticket-type-gates.index/update`;
  index `events.view` + `gate.list`, update `events.update` + `gate.update`). The PUT body is
  `{bindings: [{ticket_type_id, gate_ids: [...]}]}`; every type and gate must belong to this event
  and every gate must be active, or the whole PUT is refused (422). It replaces ALL of the event's
  bindings in one transaction (an entry with an empty `gate_ids` unbinds that type); refused on a
  cancelled event; audited as `ticket_type_gates.updated`. One gate may admit several categories
  and one category may use several gates.
- **Publish is blocked until every category has a gate.** `EventLifecycleService::publish()`, right
  after the sellable check: if any sellable ticket type (on sale, quantity above zero, sale window
  set — the same set as the publish sellable query) has no ACTIVE gate bound, publish is refused
  (422, `ticket_type_gates`: "Every ticket category needs at least one gate before publishing.
  Assign gates to: <names>."). The paid-gateway and approval checks after it keep their error keys.
- **Gate number printed on the ticket + PDF.** `EntryPassBuilder` is the single data source: the
  gate on the pass is the comma-joined names of the ACTIVE gates bound to the ticket's type (name
  order), null when none — one query for all tickets in the order. The PDF renderer already reads
  that slot (`$ticket->gate ?? '—'`), so the gate cell shows the names, or the em dash when unbound.
  The HTML ticket view shows no gate value from any source, so nothing there was re-routed.
- **Scan enforcement, online.** `ScanService::scan()` checks after the OD-032 cutoff and status
  checks and before consuming: a ticket whose category is not bound to this gate is rejected as
  `invalid` / `wrong_gate`, and the ticket is NOT consumed — so it can still enter at the right gate.
- **Scan enforcement, offline.** The snapshot (payload v stays 1, additive, OD-032 precedent)
  carries `gate_map` (ticket_type_id => gate ids, only types that have bindings; `[]` when none)
  and each ticket entry carries `type_id`. The scanner's `decideOffline()` refuses a ticket whose
  category is not bound to this gate (`invalid`); old snapshots without the map keep the old
  behaviour. On sync the server re-checks the binding and its answer is the one that counts: an
  offline "accepted" scan at the wrong gate is stored as `invalid` / `offline_accepted_wrong_gate`
  (rejected, `needs_review`), and consumes nothing.
- **One gate / multiple categories only via organizer binding attached to the staff account.**
  A gate admitting several categories IS the organizer's permission — the binding rows for that
  gate — and the staff/scanner account assigned to that gate (a `StaffAssignment` row, already
  enforced by `ScanScope`) holds that permission. No second permission table was added.
- **Legacy events keep scanning.** An event with no binding rows at all admits every ticket at
  every gate, exactly as before OD-049. Only events that opt in (by having bindings) are enforced.
- **Gate deletion guard.** A gate with `ticket_type_gates` rows cannot be deleted (422, same style
  as the assignments/scans guard); it can still be deactivated.
- **Tests.** `tests/Feature/Validation/GateCategoryBindingTest.php` (9 tests: publish blocked until
  bound, PUT/GET + cross-event and inactive-gate refusals, VIP-at-General and General-at-VIP
  rejections with the ticket unconsumed, one gate admitting two categories, legacy event still
  scanning, snapshot gate_map + wrong-gate offline sync rejection without consuming, gate names on
  the entry pass, gate with bindings cannot be deleted).

## Brief I — ticket PDF = Studio preview, same-to-same (one renderer)

Evidence: EV-EWBFTH "Michale Jackson Live in Dhaka", category Gorib (৳1, Gate001), Purple Stub; Studio
preview screenshot vs the real PDF of TK-6XCRUYGT3T. The two were separate layouts (an HTML table and a
hand-drawn Helvetica PDF). Now there is one.

- **Architecture.** `App\Modules\Tickets\Render\TicketPageComposer` is the only ticket layout. It turns one
  ticket of an `EntryPass` into a `TicketPage` (a finished drawing: shapes, images, text lines with every
  position, size, colour and line break decided). `TicketPagePdf` paints that drawing into the PDF;
  `TicketPageSvg` paints the same drawing as inline SVG for the Studio preview and the on-screen ticket.
  The painters measure and decide nothing. `tickets/themed.blade.php` is a shell around the SVG.
- **Fonts.** Every glyph is drawn from fonts embedded in the repo, the same outlines in both outputs (PDF:
  embedded subsets; screen: the glyph outlines as SVG paths plus invisible selectable text). Faces, all SIL
  OFL 1.1, Windows-1252 subsets, renamed: Tickabo Sans Regular/Bold and Tickabo Mono Bold (from Liberation
  Sans/Mono 2.1.5, metric-compatible with the preview's Arial / Courier New; SHA-256 of the sources:
  LiberationSans-Regular `4659bc0c58c5028dd488ec928d41d9265db43d9b669fc14ca8b0832daca7b144`,
  LiberationSans-Bold `3973aa5054fb467dd5627245d3dc82e37bf16fe075756156a570455871351582`,
  LiberationMono-Bold `626655e94dd82f3f42549daf995c921b0915fa8ab1f4b839559e8892ea41d240`); Tickabo Serif
  Regular/Italic/Bold Italic (from Gelasio 1.008 variable fonts at wght 400/400/700, metric-compatible with
  Georgia; `Gelasio[wght].ttf` `4daecea457258c9ebeb8bc99ed3fd24353618bfad3ea4b93fa0b5d0468fc04e4`,
  `Gelasio-Italic[wght].ttf` `52559e845a4d33514e5f93bb9ae7dbeae1894a53f2c565a15f18af40cd337c09`). Bengali
  still falls back to Hind Siliguri. Rebuild (fontTools 4.67): instantiate the Gelasio variable font at the
  weight, `pyftsubset` to U+0020-007E, U+00A0-00FF and the 27 extra cp1252 characters, no hinting, no layout
  tables (no kerning, no ligatures: both painters place glyphs by advance), name IDs 0/13/14 kept, family
  renamed; then `base64(gzdeflate(file, 9))` into the class's `DATA`. No composer package, no server fonts.
- **Choices made where the brief left one (each matches the Studio preview).**
  - Field set, decided once (`TicketPageComposer::FIELDS`): TICKET ID, DATE & VENUE (venue under the date),
    ORDER ID, GATE (OD-049), NAME ("Name · phone" on one line, as the preview shows it), PRICE. The
    preview's second VENUE cell became GATE; the PDF's "TICKET HOLDER" became NAME.
  - Date as the preview shows it (weekday, start time, no end time): "Fri 1 Jan 2027, 7:30 PM (Asia/Dhaka)".
  - Stub: ticket number runs down beside the QR ("TICKET NO. TK-…"), never under it. ADMIT ONE strip and
    barcode as in the preview.
  - One QR caption everywhere: "Show this QR at the gate. Do not share it."
  - Footer: centred "title | date" strip, "Ticketing Partner: Tickabo", then "{theme} theme · {event code} ·
    Valid once…" at 75% opacity.
  - Page fill: 10 mm margins on all sides; one fixed density per paper size so content runs margin to
    margin; long text shrinks the terms first, then everything, never a second page and never truncation.
  - The preview's yellow "Preview: this QR is not a ticket." bar is now a small label pill in the top margin
    (outside the layout), so the preview and the real ticket have identical layouts. It says which values
    are samples.
  - Preview data: real event, category price and bound gate; samples only for holder name/phone, ticket ID,
    order ID. Header lines (season / tagline / artists) on a real event are the stored ones only; the
    Studio's fields for them are saved with the design. Sample Fest keeps its sample lines and shows "—"
    for price and gate (it has no category). The "Class / pass" and "Date & venue" sample fields are gone.
  - Glass veil is a true translucent white fill (PDF transparency), drawn identically on screen.
  - Issued tickets keep their frozen sale-time snapshot (theme, artwork, terms, header lines, paper size);
    they are drawn by the new engine, so an already-issued ticket's PDF changes look once, then stays fixed.
- **Tests.** `tests/Feature/BriefI/TicketSameToSameTest.php` (49 cases): on-screen ticket vs downloaded PDF
  compared line by line (position, size, colour, rotation, glyph ids per face), image boxes, shape starts
  and fill colours, for all five presets × {theme band, header artwork, background + glass, artwork +
  background with glass off}, and A4 / Legal / A3; preview vs real ticket identical except the label and
  the QR; real price and gate on the preview; one field set and one caption in all three; no ticket number
  under any QR; rounded corners; page filled; sale-time design kept.
- **Known limits.** Rasterisers anti-alias edges differently (Chrome vs poppler: about 1% of pixels differ
  by more than 25%, all on glyph and shape edges, no shifts). Font packing via zlib is not bit-identical
  across zlib builds, so the old byte-golden PDF test became a determinism + structure test.
