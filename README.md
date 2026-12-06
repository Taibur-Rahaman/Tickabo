# Tickabo

Bangladesh-focused event ticketing platform. Implementation has started with **Task 1 (foundation)** after the project owner approved the v1 decisions recorded in [OPEN_DECISIONS.md](docs/OPEN_DECISIONS.md) (2026-11-23). Later tasks still follow the documentation-first rules below.

## Documentation

- [Platform PRD](docs/PLATFORM_PRD.md) — product goals, actors, scope, requirements, and acceptance criteria
- [Master Specification](docs/MASTER_SPEC.md) — source-of-truth rules and document map
- [System Architecture](docs/SYSTEM_ARCHITECTURE.md) — proposed v1 architecture
- [Open Decisions](docs/OPEN_DECISIONS.md) — unresolved decisions and blockers
- [Database Architecture](docs/DATABASE_ARCHITECTURE.md) — logical schema and integrity constraints
- [Authorization and RBAC](docs/AUTH_RBAC.md) — roles, scopes, and authorization rules
- [Payment Gateways](docs/PAYMENT_GATEWAYS.md) — driver registry, plug-in contract, go-live checklist
- [Ticket System Specification](docs/TICKET_SYSTEM_SPEC.md) — ticket identity, credential, lifecycle, and issuance
- [Validation Engine Specification](docs/VALIDATION_ENGINE_SPEC.md) — online/offline scan and conflict-handling requirements
- [Offline and Sync Specification](docs/OFFLINE_SYNC_SPEC.md) — v1 offline mode and central synchronization
- [Security Architecture](docs/SECURITY_ARCHITECTURE.md) — threats and security requirements
- [Testing Strategy](docs/TESTING_STRATEGY.md) — required test coverage and release gates
- [AI Master Prompt](docs/AI_MASTER_PROMPT.md) — instructions for AI coding tools
- [Task Prompt](docs/prompts/TASK.md) — implementation-task template
- [Debug Prompt](docs/prompts/DEBUG.md) — evidence-led debugging template
- [Security Audit Prompt](docs/prompts/SECURITY_AUDIT.md) — security review template

## Current planning baseline

- Proposed stack: Laravel modular monolith, MySQL/MariaDB, and a PWA scanner, subject to host compatibility verification.
- v1 offline model: local ticket consumption on an approved device, followed by central synchronization. Peer-to-peer/mesh synchronization is deferred.
- QR credentials must be opaque and contain no personal information. Public ticket IDs are identifiers, not secrets.
- Conflicting offline validation events must both be retained and audited; do not use last-write-wins or silently delete an event.
- Payment gateway selection remains open. The driver registry (OD-026) is built and `simulated` is the only live driver; adding a gateway is a driver class + config block + `PAYMENT_DRIVER` (docs/PAYMENT_GATEWAYS.md).
- Implementation proceeds one approved task at a time (Task 1 done: see below).

The product/domain name and future domain are not deployment approvals. All URLs must be configuration-driven, never hard-coded throughout the application.

## Task 1 — what is built

Laravel 13 (PHP ^8.3; select PHP 8.4 or 8.5 in Hostinger hPanel) modular monolith, API only. No Redis, no queue worker, no separate services.

Modules live in `app/Modules/`:

| Module | Owns |
|---|---|
| Identity | users, roles, scoped role assignments, organizers, devices, login, active-account and device middleware |
| Events | events (`EV-XXXXXX` public code + internal UUID), gates, staff assignments, organizer-scoped policy |
| Inventory | ticket types, reservations, the only code that moves reserved/sold counters |
| Orders | orders, items, payments, `PaymentGatewayManager` driver registry, simulated driver, payment application |
| Tickets | tickets (`TK-…` public code), hashed credentials, issuance |
| Validation | online scan, scan list, signed offline snapshots, offline sync and conflict handling |
| Audit | append-only audit log |

Invariants and where they are enforced:

| Rule | Database | Code |
|---|---|---|
| reserved + sold <= total | `CHECK chk_ticket_types_inventory` (SQLite: trigger) | row lock + conditional UPDATE in `InventoryService` |
| money is integer paisa | `BIGINT UNSIGNED` columns, `CHECK price_minor > 0`, `CHECK line_total = unit * qty` | validation rejects non-integers |
| one entry per ticket | unique `validation_events.authoritative_ticket_id` | compare-and-set on `tickets.status` in `TicketConsumption` |
| sync idempotent | unique `validation_events.client_event_id`, unique `(device_id, device_sequence)`, unique `(device_id, client_batch_id)` | duplicate returns stored outcome |
| tickets issued once, only after verified payment | unique `(order_item_id, sequence)` | `PaymentService` is the only caller of `TicketIssuer`, and only accepts a gateway-verified event |
| credential is opaque, hash-only | unique `ticket_credentials.credential_hash`, one active credential per ticket | 256-bit CSPRNG value, SHA-256 stored, never logged |

### Run it

```bash
composer install
cp .env.example .env
php artisan key:generate
# set DB_*, APP_URL, and:
#   SIMULATED_PAYMENT_SECRET=$(openssl rand -hex 32)
php artisan tickabo:snapshot-key        # paste the secret into OFFLINE_SNAPSHOT_SIGNING_SECRET_KEY
php artisan migrate
```

Cron on Hostinger (every minute): `php /path/to/artisan tickabo:run-due` (runs the due scheduled jobs in-process: expires unpaid reservations every minute, prunes expired idempotency keys hourly). `schedule:run` is not used — it needs `proc_open`, disabled on Hostinger.

Simulated payment for an order: `php artisan tickabo:simulate-payment OR-XXXXXXXXXX success`

### Tests

```bash
php artisan test                         # SQLite in memory; the 2 multi-process race tests are skipped
DB_CONNECTION=mariadb DB_HOST=127.0.0.1 DB_DATABASE=tickabo_test DB_USERNAME=... DB_PASSWORD=... php artisan test
```

The race tests start 20 (inventory) and 8 (scan) separate PHP processes against MySQL/MariaDB at the same instant.

### Offline conflict rule as implemented (needs owner confirmation, OD-007)

Every offline event is stored. An offline event can consume a ticket only if its Ed25519 device signature verifies, the server-signed snapshot verifies and belongs to that device/event/gate, the scan time falls inside the snapshot's window (24h max), and the staff ∩ device ∩ event ∩ gate assignment exists. If the ticket is already consumed, the event is kept as `already_used` / `conflict` / `needs_review` and audited. The first consumption recorded centrally stays authoritative; a device clock that claims an earlier time is stored as evidence (`device_claims_earlier`) but does not flip the winner on its own. In both cases the person already entered, so this only decides which record is labelled authoritative.

## Task 2 — auth and RBAC endpoints

Public (rate limited): `POST /api/auth/register` (always creates a Customer), `POST /api/auth/password/forgot`, `POST /api/auth/password/reset`.
Authenticated: `GET /api/auth/me`, `POST /api/auth/password/change`, `POST /api/auth/logout/all`.
Admin (Super Admin, or Admin with an explicit grant; Organizers may register devices for their own organizer only): `GET /api/admin/users`, `POST /api/admin/users/{user}/roles`, `GET|POST /api/admin/devices`, `POST /api/admin/devices/{device}/approve`, `POST /api/admin/devices/{device}/revoke`.

Grantable Admin permissions: `admin.users.view`, `admin.roles.manage`, `devices.view`, `devices.register`, `devices.manage`, plus the event permissions. A Super Admin grants them via `POST /api/admin/users/{user}/roles` with `{"action":"assign","role":"admin","permissions":[...]}`.

Password reset email is not sent yet. Tokens are created (hashed, 60-minute, single-use), and in `local`/`testing` the reset link is written to `storage/logs`. Real mail delivery is a later task. Set `PASSWORD_RESET_URL` to the front-end page that will accept `?token=&email=`; it defaults to `APP_URL/reset-password`.

## Task 3 — events, ticket types, gates, inventory

Public (rate limited): `GET /api/events` (published, not yet started, soonest first; `?q=`, `?from=`, `?to=`, `?per_page=`), `GET /api/events/{code}/ticket-types` (active types of published events, available count only).

Organizer (own organizer only; another organizer's event answers 403 and is audited):
`PATCH /api/organizer/events/{event}`, `POST .../publish`, `POST .../unpublish`, `POST .../cancel`,
`GET .../ticket-types`, `PATCH .../ticket-types/{ticketType}`, `POST .../ticket-types/{ticketType}/deactivate`,
`GET .../inventory`, `GET|POST .../gates`, `PATCH .../gates/{gate}`, `POST .../gates/{gate}/deactivate`, `DELETE .../gates/{gate}` (unused gates only).

Times sent with an offset (e.g. `2027-01-10T19:00:00+06:00`) are stored in UTC and returned with `Z`. The event `timezone` is display-only (OD-023 open). Date-only `from`/`to` filters are whole UTC days.

## Task 4 — customer tickets, order cancel, refunds

Set `TICKET_QR_SECRET` (e.g. `openssl rand -hex 32`) in every environment before the first ticket is issued. QR credentials are `base64url(HMAC-SHA256(secret, ticket_id:version)[0..32])`; only their SHA-256 is stored. Changing the secret makes every outstanding QR unshowable, so set it once.

Customer (own data only; another customer's ticket or order answers 404):
`GET /api/tickets` (`?event=EV-…`, `?status=`), `GET /api/tickets/{code}` (includes `qr.value`, the string to encode in the QR image, only while the ticket is unused), `POST /api/tickets/{code}/rotate` (rate limited), `POST /api/orders/{code}/cancel` (pending_payment only).

Customer account page (P1, minimal): `GET /account` lists the signed-in customer's own orders (newest first, with event name, ticket count, total and status) and their tickets (each linking to the existing `GET /account/tickets/{code}` page), with a PDF download link per order. Anonymous visitors see the sign-in shell only. Same Task 24 shell pattern (no session/cookie/CSRF, bearer token in memory only); no new API endpoint.

Organizer (own events; 403 + audit otherwise): `GET /api/organizer/orders` (`?event=`, `?status=`), `GET /api/organizer/events/{event}/tickets`, `POST /api/organizer/events/{event}/orders/{order}/refund` (`reason` required).
Admin (Super Admin or platform-wide `orders.refund` grant): `POST /api/admin/orders/{order}/refund`.

Refunds are simulated (no money moves in v1). A refunded ticket's QR is revoked, so it fails validation and cannot be rotated. Units of tickets that were never used are released back to sale; a ticket already used at the gate is refunded but its place stays counted.

## Task 5 — validation operations

Organizer (own events; 403 + audit otherwise):
`GET|POST /api/organizer/events/{event}/staff`, `POST .../staff/{assignment}/revoke` (`reason` required),
`GET .../scans` (`?result=`, `?gate=`, newest first), `GET .../validation-stats`.

Admin: `GET /api/admin/staff-assignments` (`?event=`, `?user=`, `?status=`) and `POST /api/admin/staff-assignments/{assignment}/revoke` (Super Admin or platform-wide `staff.manage`); `POST /api/admin/validation-events/{validationEvent}/override` with `{"decision":"admit","reason":"..."}` (Super Admin or explicit `validation.override` grant).

Gate staff: `GET /api/scanner/tickets/{code}?event_id=&gate_id=` (device headers required) is a read-only lookup. It never consumes a ticket, creates no validation event, never returns the QR, and is audited.

New migration: `validation_events.override_of` (nullable, unique, self-referencing).

## Task 6 — PWA gate scanner

Open `APP_URL/scanner` on the gate phone (HTTPS required for camera, service worker and WebCrypto) and install it from the browser menu or the Setup tab. Vanilla JS, no build step: assets live in `public/scanner-assets/` (see its README).

Setup on the phone:
1. Staff signs in.
2. The device shows its public key. An admin registers the device with that key and gives the device ID and token, which are entered once.
3. Enter the event ID and gate ID of the staff assignment. Organizers can share `APP_URL/scanner?event=<id>&gate=<id>` to prefill them.
4. Download the snapshot.

From then on the phone scans online when it can and falls back to the verified offline snapshot when it can't, queueing signed events that sync automatically.

Requires `OFFLINE_SNAPSHOT_SIGNING_SECRET_KEY` to be set: its public half is pinned into the page. Offline scanning needs a browser with WebCrypto Ed25519 (current Chrome/Android, Safari 17+, Firefox 129+). Elsewhere the scanner works online only. Wire contract: `docs/OFFLINE_SYNC_SPEC.md` section 10.

## Task 7 — bootstrap, device keys, scanner assignments

- `php artisan tickabo:make-super-admin {email}` and `php artisan tickabo:make-organizer {name} --user-email=` create the first accounts. They're CLI only and idempotent; see `docs/AUTH_RBAC.md` §7.
- `PATCH /api/admin/devices/{device}` with `{"public_key": "<base64 32 bytes>", "name": "..."}` sets a device key after registration (Super Admin or `devices.manage`).
- `GET /api/scanner/assignments` returns the signed-in user's own active assignments. The scanner's Setup tab shows them as an Event › Gate picker, with manual ID entry kept as a fallback.

## Task 8 — payment gateway module, activity history

- Payments go through `PaymentGatewayManager` (OD-026). A gateway is a driver class + a `payments.drivers.<name>` config block + `PAYMENT_DRIVER=<name>`; unknown or mis-declared drivers fail loudly. `simulated` is still the only live driver. Callbacks: `POST /api/payments/{driver}/callback` (the simulated URL is unchanged). `POST /api/orders` now also returns `data.payment.redirect_url` (null for simulated); refund responses include `refund_mode` (`manual_record` for simulated). Guide: `docs/PAYMENT_GATEWAYS.md`.
- Activity history (OD-027), read-only: `GET /api/organizer/activity`, `GET /api/organizer/events/{event}/activity`, `GET /api/admin/activity` (Super Admin or explicit `admin.activity.view`). Filters: `action` (comma list), `approvals=1`, `resource_type`, `event_id`, `actor_user_id`, `from`, `to`, `result`, `per_page` (≤100). See `docs/AUTH_RBAC.md` "Activity history".

## Task 11 — complimentary tickets (OD-019)

- An organizer creates a free type with `price_minor: 0` on the normal ticket-type endpoint; responses carry `is_complimentary`. Orders whose total is 0 are paid on creation with `"payment": null`, with no payment driver and no payment row, and the tickets are issued immediately. Everything else (validation, snapshots, overrides, refunds, price lock) is the same as paid tickets. Migration: `2026_11_25_000100_add_complimentary_ticket_types`. See `docs/TICKET_SYSTEM_SPEC.md` §8.1.

## Task 12 — rate limits and event-list cache (OD-028)

- `POST /api/orders` is limited per user (10/min) and per IP (60/min).
- Throttled requests on any named limiter get 429 + `Retry-After` and one `rate_limited` warning log line, with no personal data.
- `GET /api/events` is cached for 60 s and refreshed on any event change.
- New env keys are in `.env.example`; details in `docs/SECURITY_ARCHITECTURE.md` (last section).

## Task 14 — one-code gate staff onboarding (OD-030)

- An organizer issues a Gate Code per event + gate (`POST /api/organizer/events/{event}/gate-codes`); the response shows the code once.
- Staff open `/scanner`, sign in, enter the code under "2 · Gate code", and can scan straight away, online and offline.
- Revoking the code (`…/gate-codes/{id}/revoke`) or removing the staff member stops validation immediately.
- Migration: `2026_11_25_000200_create_gate_codes_table`. Details: `docs/OPEN_DECISIONS.md` (OD-030 implementation notes) and `docs/AUTH_RBAC.md`.

## Task 9 — PayStation driver

- New payment driver `paystation` (Hosted Checkout), registered only when `PAYSTATION_MERCHANT_ID` is set. `PAYMENT_DRIVER` stays `simulated` until the go-live checklist in `docs/PAYMENT_GATEWAYS.md` ("PayStation") is complete.
- Tests never reach the network (`Http::fake`); nothing extra to run.
- New: `GET /api/payments/{driver}/callback` (the customer's browser coming back from PayStation), handled exactly like the POST callback.

## Task 10 — ticket email delivery

Tickets are emailed to the order owner as soon as they are issued (one email per order, QR images inline). A mail failure never blocks or undoes an order: the tickets stay on the account page and the email is marked `failed` per ticket. Production needs real SMTP in `.env` (`MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_SCHEME`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`). Never use `MAIL_MAILER=log` in production: it writes whole emails, QR images included, into the log.

Run `php artisan migrate` after deploying (adds `tickets.email_status` / `email_sent_at`).

Re-send emails that failed (never re-sends a ticket already sent; max `TICKET_EMAIL_RESEND_PER_HOUR` per order):

    php artisan tickabo:resend-ticket-email OR-XXXXXXXXXX
    php artisan tickabo:resend-ticket-email --all-failed

Optional: add the sweep to the cron/scheduler next to `tickabo:expire-reservations`, e.g. every 15 minutes.

New `.env` keys: `MAIL_TIMEOUT` (default 10 s), `TICKET_ACCOUNT_URL` (default `APP_URL/account/tickets`), `TICKET_EMAIL_RESEND_PER_HOUR` (default 3). Details: docs/TICKET_SYSTEM_SPEC.md §7.1.

## Task 20 — demo payments with the fake PayStation (OD-033)

Walk the whole payment flow with demo data, no real money and no PayStation account.

**Needs:**
- MySQL/MariaDB (SQLite cannot do this flow).
- The app served at `APP_URL` by a server that handles 2+ requests at once, because the app calls its own fake provider:
  - Locally: `cd public && PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8000 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php`, with `APP_URL=http://127.0.0.1:8000`.
  - Apache/LiteSpeed is fine as is.

**Steps:**
1. `.env`: `PAYMENT_DRIVER=fake` (never in production; there it refuses to boot unless `FAKE_PAYMENTS_ENABLED=true`). Then `php artisan migrate`.
2. Automatic walk: `php artisan tickabo:demo-payment pay` (or `fail`, `cancel`). It creates a `[DEMO]` organizer, event and customer the first time, places an order, opens the demo checkout, makes the choice, follows the browser return, and prints the final order status and the number of tickets.
3. In a browser instead: `php artisan tickabo:demo-payment --manual` prints the demo checkout link. Open it, choose Pay / Fail / Cancel, and the browser lands on the callback. The customer's login is printed once, when the demo customer is first created.
4. Inspect: `fake_payment_transactions` (the fake provider's ledger); `payments` where `provider = 'fake'` (ids `trx:FAKE-…`); `audit_logs`.

Switch back with `PAYMENT_DRIVER=simulated`. Details: `docs/PAYMENT_GATEWAYS.md`, "Fake PayStation".

## Task 16 — validation cutoff after the event ends (OD-032)

- Tickets stop validating after the event's `ends_at` + `validation_grace_minutes` (default 120, set per event on create/edit). Online, offline and in scan history the result is `event_ended`; the ticket itself is not changed.
- New migration: `2026_11_26_000100_add_validation_grace_to_events` (run `php artisan migrate`). No new env variables.
- Gate phones pick up the cutoff with their next snapshot; older snapshots keep the old rules until they refresh. Details: `docs/OPEN_DECISIONS.md` (OD-032 notes), `docs/TICKET_SYSTEM_SPEC.md` §6.1.

## Task 17 — organizer history page (builds on OD-027)

- Page: `/organizer/history`. A plain server-rendered shell like `/scanner`. The organizer signs in on the page (the token stays in memory, so reloading asks again) and sees their own history in plain language: what happened, when, on which event, who did it, who approved it, the amount and status for money, and old → new for every ticket quantity or price change. A per-event scan summary (tickets sold, validated, still unused) sits on top.
- Filters: event, type of action (`approvals`, `tickets`, `money`, `staff`, `scans`), date from/to. Paginated, newest first.
- Export: `GET /organizer/history.csv` with the same filters and the same columns as the page (bearer token, UTF-8 with BOM, newest 10,000 rows per file; header `X-Tickabo-Truncated: 1` if there were more).
- API behind the page (additive, read-only): `GET /api/organizer/history`, `GET /api/organizer/history/scan-summary`. Same scope as `GET /api/organizer/activity`: own organizers only; Super Admin sees the platform. `GET /api/admin/activity` is unchanged.
- No new audit actions, no migration, no new `.env` keys. Details: `docs/OPEN_DECISIONS.md` ("Task 17 — organizer history notes").

## Task 15 — ticket themes (OD-031)

- Organizers pick a ticket theme per event: 6 built-in themes, or custom colours, plus an optional banner/logo image.
  - Endpoints: `GET /api/organizer/ticket-themes`, `GET|PUT /api/organizer/events/{event}/ticket-theme`, `POST|DELETE …/ticket-theme/banner`, `GET …/ticket-theme/preview`.
- Holders get their ticket rendered in the theme at `GET /api/tickets/{code}/view` (HTML). The QR and validation are unchanged.
- Migration: `2026_11_25_000300_add_ticket_theme_to_events`. Banner images go to the private `local` disk (`storage/app/private/ticket-banners`); include that folder in backups.
- Details: `docs/OPEN_DECISIONS.md` (OD-031 implementation notes).

## Task 18 — order idempotency + complimentary cap (OD-036)

- `POST /api/orders` accepts an optional `Idempotency-Key` header (1–255 visible ASCII characters, e.g. a UUID). The same key from the same customer within 24 h returns the original order with 201 and `Idempotent-Replayed: true`. Nothing is created, reserved or issued twice. The same key with different items gets 422. Without the header nothing changes.
- A customer can hold at most a complimentary type's own `max_per_order` tickets across all their orders. Beyond that the order is refused with 422. Paid types are not capped by this.
- Replays and cap refusals show in the organizer's activity history (`order.replayed`, `order.complimentary_limit_reached`).
- Run `php artisan migrate` after deploying (adds `order_idempotency_keys` and `order_customer_locks`). Expired keys are pruned hourly by `tickabo:prune-idempotency-keys` through the existing `tickabo:run-due` cron, so there's nothing new to set up.
- New `.env` key: `TICKABO_ORDER_IDEMPOTENCY_TTL_HOURS` (default 24). Details: `docs/OPEN_DECISIONS.md` (OD-036 implementation notes).

## Task 27 — payment gateway panel and per-event gateways (OD-034)

Migrate (`php artisan migrate`) to create `payment_gateway_settings` and `event_payment_gateways`. Existing events get the
current `PAYMENT_DRIVER` only if it is a configured real gateway; with `simulated` they get none.

**Configure a gateway (Super Admin):** open `/admin/payment-gateways`, sign in, pick PayStation, enter the sandbox
merchant id + password and the customer phone fallback, tick Enabled, Save. Passwords are encrypted with APP_KEY and are
write-only: leave the field empty to keep the stored one. Keep APP_KEY stable; after a rotation the panel shows
"needs re-entry" and the gateway stops taking orders until the password is typed again. `.env` (`PAYSTATION_*`) still
works as a fallback for any field the panel leaves empty.

**Sandbox test:** "Test connection (sandbox)" calls PayStation's sandbox Transaction Status with a made-up invoice. It
never starts a payment and never touches the live host. A pass proves the sandbox is reachable and the merchant id is
accepted. It does not check the password.

**Enable for an event:** the organizer calls `PUT /api/organizer/events/{event}/payment-gateways` with
`{"gateways": ["paystation"]}` (a Super Admin can use `PUT /api/admin/events/{event}/payment-gateways`). Customers then
see it in `GET /api/events/{code}` → `payment_gateways` and may send `"gateway": "paystation"` with `POST /api/orders`.
A paid event with no gateway can't be published and has no paid checkout.

**Live guard:** live mode needs a passing sandbox test, the live merchant id + password, and the live password re-typed
when switching to live or re-enabling a live gateway. The same rule is enforced when a driver loads, so setting
`PAYSTATION_BASE_URL=https://api.paystation.com.bd` and `PAYMENT_DRIVER=paystation` in `.env` without a recorded sandbox
pass fails loudly. `RATE_LIMIT_GATEWAY_TEST_PER_MINUTE` (default 5) limits test calls per Super Admin.

## Task 28 — guest checkout (OD-035)

A visitor can buy without an account: pick an event and tickets, give name, mobile number and email, pay, and get the tickets, QR codes and PDF by email. No user row and no password are ever created for them.

- **Deploy:** `php artisan migrate`. It makes `orders.user_id`, `tickets.holder_user_id` and `order_idempotency_keys.user_id` nullable, adds `orders.buyer_name / buyer_email / buyer_phone`, `order_idempotency_keys.guest_scope` and the `order_guest_locks` table. Existing rows are not rewritten. Rolling it back is refused while guest orders exist.
- **Pages:** `/events/{EV code}/checkout` (the home page's buy button goes there) and `/tickets/lookup` (order code + email → tickets and PDF downloads).
- **API:** `POST /api/guest/orders` (same `items` as `POST /api/orders` plus `buyer: {name, phone, email}`, optional `Idempotency-Key`), `POST /api/guest/orders/lookup` (`{public_code, email}`; one 404 for any mismatch), `GET /api/guest/tickets/{code}/pdf` (signed link from the lookup, 24 h).
- **New `.env` keys, all optional:** `RATE_LIMIT_GUEST_ORDERS_PER_IP_PER_MINUTE` (30), `RATE_LIMIT_GUEST_LOOKUP_PER_MINUTE` (5), `TICKET_GUEST_LOOKUP_URL` (empty = `APP_URL/tickets/lookup`), `TICKET_GUEST_PDF_LINK_TTL_HOURS` (24).
- **Keep `APP_KEY` stable:** guest PDF links are signed with it. After a rotation old links stop working; a new lookup issues new ones.
- **Mail:** guest tickets go to whatever address the buyer typed. `tickabo:resend-ticket-email` covers guest orders too. `MAIL_MAILER=log` writes the whole email, address included, to the log, so it stays a local-only setting (same rule as Task 10).

**Guest demo purchase (fake driver, no real money).** Same setup as "Task 20 — demo payments": MariaDB/MySQL, `PAYMENT_DRIVER=fake`, and a server that handles two requests at once (`PHP_CLI_SERVER_WORKERS=4`).

1. Have a published event with an on-sale ticket type. Locally, `php artisan db:seed --class=MarketplaceDemoSeeder` creates sample events (it refuses to run in production).
2. Open `/` and press "টিকিট কিনুন" on an event.
3. Choose a quantity, enter a name, a mobile number (e.g. `01712345678`) and an email, and press "টিকিট কিনুন". Note the order code the page shows.
4. On the DEMO checkout choose Pay (or Fail / Cancel). The browser lands on the callback's JSON; `{"outcome":"paid"}` means the order is paid and the tickets are issued.
5. With `MAIL_MAILER=log` the ticket email is in `storage/logs`; with real SMTP it arrives at the address from step 3.
6. Open `/tickets/lookup`, enter the order code and that email, and download the PDF tickets.

Details, the email-delivery gap and the open choices: `docs/OPEN_DECISIONS.md` (OD-035).

## P1 — public event page

- New route: `GET /events/{public_code}` (web, named `events.show`). It's the page the home card's "টিকিট কিনুন" button links to; before this the link was a 404.
- Server-rendered Blade, public, no sign-in, no session, no cookie (same as `GET /`). No new API endpoint: it reads the same rows as `GET /api/events/{code}` and `GET /api/events/{code}/ticket-types`.
- Shows the title, date and time in the event's own timezone (OD-023: stored in UTC), venue, ticket types with prices, and one buy button. The buy button links to `/events/{public_code}/checkout`, which is Task 28's page; nothing about checkout is built here.
- Unknown code, draft, unpublished or cancelled event: 404. Once `starts_at` has passed the page still renders, marked as ended, with no buy button. A sold-out ticket type carries a sold-out badge; when no type can be bought right now there's no buy button. Availability rules are the home card's (`HomeEventCards`).
- Files: `EventPageController`, `Services/EventPage` (Marketplace module), `resources/views/marketplace/event.blade.php`, an "Event page" block at the end of `public/marketplace-assets/site.css`, look in `design-system/pages/event.md`. `marketplace/layout.blade.php` gained optional sections so the bar links reach the home sections from another page. No migration, no new `.env` key, no new dependency.
- Tests: `tests/Feature/Marketplace/EventPageTest.php`.

## Phase 3.1 — event fee + approval flow (OD-037)

Every new event needs platform approval AND an admin-set fee (owner decision 2026-11-27; OD-017 superseded for event creation). Each event needs its own approval + fee; the fee is paid manually (sorted by talking).

- Fee setting (Super Admin only): `platform_settings.event_opening_fee_bdt`, integer taka >= 0, default 0 (approval still required, no fee charged until the admin sets an amount). `GET/PUT /api/admin/platform-settings`; config fallback `tickabo.event_opening_fee_bdt`.
- Request: `POST /api/organizer/events/{event}/approval-request` (own draft only, one open request per event, 409 on a second; fee snapshotted at request time) + `GET …/approval-request` (own latest request).
- Admin queue: `GET /api/admin/event-approval-requests` (Super Admin / Admin with `events.approval` grant, pending first), `POST …/{id}/record-payment` (sets `fee_paid_at` + note, stays pending), `POST …/{id}/approve` (fee > 0 requires the payment recorded; 0-fee approves directly), `POST …/{id}/reject` (reason required). All four decisions are audited and appear in the organizer history feed (approvals group).
- Publish gate: `EventLifecycleService::publish` returns 422 without an approved request (organizer-created events only; admin-created events exempt, decided by `created_by`). Test helper `requestAndApprove()` in `tests/Support/BuildsTickabo.php`.
- Pages: `GET /admin/event-approvals` (queue) + `GET /organizer/events/{event}/approval` (request form + status). Same shell pattern as `/refund-requests`.
- The fee never appears on any public page (home, event pages) — a test asserts the absence.
- Tests: `tests/Feature/Events/EventFeeSettingTest.php` + `tests/Feature/Events/EventApprovalRequestTest.php` + `tests/Feature/EventApprovalPagesTest.php`.
- The organizer applicant flow is Phase 3.2 (OD-044).

## Phase 3.2 — organizer applicant flow (OD-044)

A stranger who wants to sell on Tickabo applies with ID proof; the platform owner checks it by hand and approves. Only then can the organizer work. No new API for the landing page itself — this builds on Task 25 (signup as Customer).

- `GET /organizer-application`: the applicant's own latest application (status, document type, review note) + an upload form (document type `nid` | `trade_licence` | `other`, image/PDF up to 10 MB). One pending application per user; a rejected one may be re-submitted.
- `GET /admin/organizer-applications`: the review queue (pending first). An admin with the `organizer.applications.review` grant downloads the ID proof, approves (creates the organizer, grants the organizer role) or rejects with a reason. Approving also needs the roles grant — a review-only admin is refused at approve time.
- The ID file lives on the local disk only and is never reachable by a public URL. No email is sent; the admin contacts the applicant manually. What counts as ID proof is TBD by the owner. The event fee + approval flow is built: it is Phase 3.1 (OD-037), the section above.
- Tests: `tests/Feature/OrganizerApplicationTest.php` + `tests/Feature/OrganizerApplicationPagesTest.php`.

## Phase 3.3 — organizer dashboard

Two pages, one shell (`resources/views/organizer-dashboard.blade.php`, `public/organizer-assets/`). No new API endpoint, no migration, no new `.env` key, no build step.

- `GET /organizer`: the organizer's own events (title, EV code, dates, venue, status) and a form that creates a draft through `POST /api/organizer/events`. "Request a new event" is a disabled "Coming soon" item; "Payouts" is a real card — a form (amount in ৳, method, account details, event) posting to `POST /api/organizer/payout-requests` and a list from `GET /api/organizer/payout-requests`.
- `GET /organizer/events/{code}`: one own event, with a tab per section: ticket types and inventory, gates, Gate Codes, staff, orders and tickets, scans and validation stats, ticket theme (pick, custom colours, banner, preview), payment gateways. Every tab reads and writes the existing `/api/organizer/events/{event}/...` endpoints. The device list in the staff form comes from `GET /api/admin/devices`, which an organizer may already read for own devices.
- Sign-in works like `/organizer/history`: the page signs in through `/api/auth/login` and keeps the token in memory, so a reload asks again. Moving between the two pages doesn't reload, so it doesn't.
- Who gets in: after sign-in the page asks for its own URL with the bearer token. An account without the organizer role gets 403 and an `organizer.access_denied` audit row (customers, staff, Admin and Super Admin alike). Another organizer's event gets 403 and an audit row; an unknown code gets 404. Without a token both URLs return the sign-in shell with no data in it.
- Not in the pages yet: publish / unpublish / cancel / edit event, refunds from the order list, deleting a gate. The API for each exists.
- Tests: `tests/Feature/Events/OrganizerDashboardTest.php`.

## Phase 3.6 — role-aware in-panel navigation (OD-037)

Owner rule: links between panels exist only inside a role's own area. Organizer pages link to organizer pages, admin
pages to admin pages, and nothing links across roles. The scanner (staff) has no navigation at all. No shared login.

- **Partials, one per role area:** `resources/views/nav/organizer.blade.php`, `nav/admin.blade.php`,
  `nav/customer.blade.php` (shared markup in `nav/bar.blade.php`; styling `public/panel-assets/nav.css`).
- **Links live in config**, `config/tickabo.php` → `navigation`. A link renders only when a GET page route exists for
  its path, so the entries for pages that aren't merged yet (`/organizer`, `/admin`, `/admin/event-approvals`,
  `/admin/organizer-applications`, `/account`) stay invisible until their task lands. Nothing to edit when it does.
  `PanelNavigation` drops any configured path that sits in another role's area.
- **Where it shows:** `/organizer/history` (organizer nav), `/admin/payment-gateways` (admin nav), `/refund-requests`
  (admin nav for a Super Admin/Admin, organizer nav for an organizer, never both), `/account/tickets/{code}` (customer
  nav). An account outside a page's area gets no nav there and keeps the page's old Sign out button.
- **How it gets there:** the staff shells stay public and data-free. After sign-in the page asks the server for itself
  with the bearer token, and the server answers with that user's own area nav (`public/panel-assets/nav.js`). A
  visitor's copy of the page has no panel links in it. The customer nav is in the ticket page, hidden until sign-in.
- **Sign out** in the nav is the page's own sign-out: revoke the token (`POST /api/auth/logout`), forget it, back to
  that panel's sign-in form.
- PATCH-13 (MISMATCH-049): one sign-in now survives reloads, nav links and tabs — see `docs/AUTH_RBAC.md` §Panel session (login-shell + token handoff).
- No migration, no new route, no new `.env` key, no new dependency.

## Phase 3.5 — shared admin sign-in shell (OD-041)

One admin sign-in page for every admin page: `GET /admin/login`. It signs in through `POST /api/auth/login` (the existing `throttle:login` limiter; failures audited as `auth.login`), checks the role with `GET /api/auth/me`, and goes to the `?next=` destination — allow-listed to `/admin/*` paths only, default `config('tickabo.admin.login_default_destination')` (`/admin/payment-gateways`). A customer, organizer or staff account is signed straight back out; the shell grants nothing, the admin APIs enforce Super Admin / Admin-with-grant on every call. The bearer token lives in memory only, so leaving the page asks to sign in again. No public page links to it (OD-037).

No existing admin shell was rewired to it: `/refund-requests` serves organizers too, and `/payout-requests` would loop on an in-memory-only token. The admin dashboard and approval-queue pages link to it from the start instead. Details: `docs/OPEN_DECISIONS.md` (OD-041).

## Phase 3.4 — admin dashboard, sample (approval queues + users + devices)

Owner direction: sample first, owner approves, then the rest. `GET /admin` — one page, same shell pattern as `/admin/payment-gateways` (no data in the page, sign-in through `/api/auth/login`, bearer token in memory only, strict CSP).

- Five sections, all real except one: (a) approval queues — event approvals + organizer applicants, counted live from their real queue APIs (`GET /api/admin/event-approval-requests`, `GET /api/admin/organizer-applications`) with a link to each queue page; a queue shows Coming Soon ONLY while its flow is not merged yet (its API answers 404); (b) users & roles — list + change roles via the existing API (`GET /api/admin/users`, `POST /api/admin/users/{user}/roles`); (c) devices — list + approve/revoke via the existing API (`GET /api/admin/devices`, `POST …/{device}/approve`, `POST …/{device}/revoke` with a reason); (d) activity log — recent platform activity via the existing API (`GET /api/admin/activity`); (e) staff assignments — list + revoke via the existing API (`GET /api/admin/staff-assignments`, `POST …/revoke` with a reason).
- Only the validation override stays Coming Soon: no list of validation events exists yet (only `POST /api/admin/validation-events/{id}/override` by ID), so there is nothing real to show until that list is built.
- Access: Super Admin sees everything; an Admin sees only the sections their explicit grants allow (a section whose list call answers 403 stays hidden); everyone else is signed straight back out after the `/api/auth/me` role check. All admin actions are audited (existing audit actions).
- Look: the page reuses the shared admin shell CSS (`history-assets/history.css`); the 21st.dev white/minimal look from the prompt was not applied, to keep the admin shells consistent — a restyle is a one-file change if the owner asks for it after approving the sample.
- Tests: `tests/Feature/AdminDashboardTest.php` (shell assertions + API-level grant checks; users/devices endpoint behaviour is covered by `tests/Feature/Admin/DeviceAdminTest.php` and `tests/Feature/Admin/RoleManagementTest.php`).
- Details: `docs/OPEN_DECISIONS.md` (OD-048).

## Fix 2 — theme-select picker + per-class gradients (OD-042)

Task 15 built the theme API but no page ever let anyone pick a theme. The picker is `GET /organizer/events/{event}/theme` (shell + `public/organizer-assets/event-theme.js`, token in memory only): the 5 built-in theme cards — Purple Stub, Purple Full-Page, Maroon & Gold, Red & Black, White & Red — each a DISTINCT full layout (stub header with perforation + QR + ADMIT ONE strip, or a full-width banner header; dark/light page, light/dark detail grid, dark/light Terms panel), 1:1 with the 5 design images the owner sent (revised 2026-11-28 — supersedes "themes are modular, gradient-only"), with swatches and per-class gradient chips, a custom-colours form (primary/accent/layout), and a live preview of a sample General ticket. The organizer picks their own event's theme (`PUT /api/organizer/events/{event}/ticket-theme`); an admin changes any event's theme from the same page (`GET/PUT /api/admin/events/{event}/ticket-theme`, Super Admin or Admin with a platform-wide `events.theme` grant — new grant in `RoleAssignmentService::ADMIN_GRANTABLE`). Same validation, same storage (`events.ticket_theme` / `ticket_theme_colors`), same audit action (`event.ticket_theme_updated`, with `by_admin: true` on the admin side). The theme never appears on any public page. (The merged organizer dashboard also has a theme tab on its event page for organizers; this standalone page is the admin-change surface — the dashboard refuses non-organizers — and the only place that previews the per-class gradients.)

One theme per event, but each ticket class gets its own gradient in the same family: `TicketThemes::gradientForClass($class, $theme)` (General / VIP / VVIP / Premium / Early Bird seeded; any other name, e.g. an admin-renamed category, gets a deterministic gradient picked from the seeded blends, never an error). The HTML ticket view renders the selected layout in full (`TicketRenderer` passes the ticket type; the header, detail grid, Terms panel and footer strip follow the theme's `layout`/`page`/`grid`/`terms`/`title`/`pill` fields, the header and footer use the ticket's class gradient, text uses `on_gradient` for contrast). The PDF entry pass (Fix 1) reads the same contract — `TicketThemes::forEvent($event, $ticketClass)` + `gradientForClass()` — so the download matches the view. The show responses now also carry the full catalogue (`themes`, each with `class_gradients`) and the current theme's `class_gradients`, so the picker renders from one call. Events saved with a pre-revision theme key resolve to the default (Purple Full-Page). Header background: the organizer uploads the ticket’s header artwork or picks one of the two owner-supplied presets (Purple moon / Sunset moon, offered for the purple themes); a preset is copied through BannerStore like an upload. Text & page: body text follows the header automatically (manual White/Black override, contrast guard so white-on-white and black-on-black never happen), header fit (Fit to image / Fit to page) and page size (A4/Legal/A3) — all stored as display options with the theme.

FINAL A4 TICKET SPEC (owner 2026-11-28 ~09:10 +06, authoritative — supersedes all earlier ticket-design relays, including the 7-step panel order): the Studio panel is 11 steps (Background → Theme → Glass opacity → Header image → Crop, fit and positioning → Text colour → Page size → Ticket category → Full-page preview → Print preview and print → Save template). The full-page background slot exists now (`BannerStore::storeBackground()` + `POST/DELETE /api/admin/events/{event}/ticket-theme/background`, Admin + Moderator only — no organizer endpoint; path in `ticket_theme_colors['background_path']`, per-category overridable). Display options grew: `glass_opacity` (0–100, default 12), `background_fit` (cover|contain), `background_position` (center|top|bottom), `header_position` (center|top). The ticket renders at full width (`max-width:720px` ≈ 190 mm, `@page` 10 mm side margins) with the background as the full-page layer, glass as a translucent fill (never `backdrop-filter`), and the header/stub cells transparent over it — no solid purple panel covering the background, and NEVER height-shrunk to fit (no transform/zoom/scale; height is fitted by compacting padding). Designer asset specs (300 DPI) in `config/ticket_themes.php` → `asset_specs`: A4 background 2480×3508, A3 3508×4961, Legal 2550×4200, header 1400×560, footer 1400×100, marketplace poster 1600×1000. Stack: the real stack is Laravel + Blade + Tickabo's own `PdfDocument` + own QR classes (not Livewire/Dompdf). The real-PDF single-page acceptance check (real generation, long names, full T&Cs) belongs to Phase 4's renderer. Details: `docs/OPEN_DECISIONS.md` (OD-042).

Files: `TicketThemes` (gradients), `TicketRenderer` + `tickets/themed.blade.php` (class gradient in the view), `TicketThemeController` (catalogue/show carry gradients), `AdminTicketThemeController` + admin routes + `events.theme` grant, `TicketThemePageController` + `/organizer/events/{event}/theme` + blade/JS/CSS. Tests: `tests/Feature/Tickets/TicketThemePickerTest.php` (gradients, admin override + grants, picker shell, VIP rendering). Details: `docs/OPEN_DECISIONS.md` (OD-042).

## Home page redesign + admin editor (OD-046)

`GET /` is the redesigned home page: real published events only, server-side search / city / category filters, featured slider, event cards, calendar with `.ics`, FAQ, organizer panel, newsletter form. Events have an optional `category`, set by the organizer.

- **Admin editor:** `/admin/homepage` (Super Admin, or Admin with the `homepage.manage` grant). Tabs: Texts (one field per text, Reset returns the default), Images (hero picture 1400x560, hero background, footer strip 1400x100, promo poster 1600x1000; plus per-event artwork by `EV-` code), Social links, Featured and sections.
- **Organizer:** uploads artwork for own events in the home page's upload section, and picks the event category in the dashboard.
- **API:** `GET /api/admin/homepage`, `PUT /api/admin/homepage/{texts|social|sections|featured}`, `POST|DELETE /api/admin/homepage/artwork/{slot}`, `.../api/admin/events/{event}/artwork/{slot}`, `.../api/organizer/events/{event}/artwork/{slot}`, `POST /api/newsletter/subscribe`. Images: `GET /artwork/{code}/{slot}`, `GET /artwork/site/{slot}`.
- **Deploy:** run the migrations (`events.category` + artwork columns, `newsletter_subscriptions`, `homepage_settings`, `staff_connect_requests`). New `.env` keys are optional (see `.env.example`).

## Scanner: guided setup and connect requests (OD-047)

Gate staff sign in at `/scanner` and tap one button. The organizer approves in the event's Staff tab ("Connect requests": pick a gate, Approve), or an admin does in the dashboard ("Staff connect requests": event code + gate). The phone then sets itself up. Send staff the event's staff link from that tab and their requests arrive addressed to the event; otherwise type the `SC-` code from their phone.

- **API (phone):** `POST /api/scanner/connect-requests`, `GET|DELETE /api/scanner/connect-requests/current`, `POST /api/scanner/connect-requests/current/complete`.
- **API (organizer):** `GET /api/organizer/events/{event}/connect-requests[?code=]`, `POST .../{id}/approve {gate_id}`, `POST .../{id}/decline`.
- **API (admin):** `GET /api/admin/staff-connect-requests`, `GET .../gates?event=EV-XXXXXX`, `POST .../{id}/approve {event, gate_id}`, `POST .../{id}/decline`.
- Gate codes, admin-registered devices and manual ids still work, under "আরও অপশন" in the app.

## Phase 5 / Brief C — the customer account as a profile (e-commerce login)

Owner correction (voice call 2026-11-29 ~12:45): a customer logs in as a profile and, after signing in, still sees the marketplace home page, with a side profile menu: Profile / My tickets / Order history / Sign out.

- **Home page (`GET /`):** the same public, cookie-free page for everyone. `session.js` (PATCH-13) reads the browser's own stored sign-in and mounts the menu from `GET /account/menu` (bearer token + `X-Tickabo-Panel: mount`; the menu for a valid token of an active account, an empty slot otherwise; a plain navigation goes to `/account`). Signed in, the menu takes the place of "log in" / "create account". Its words are home page texts (editor group "Signed-in profile menu (header)"; English in `lang/en/homepage.php`), in the page's language. "Log in" brings the customer back to the home page after signing in (`/account?next=/`, the only value accepted). The artwork upload panel uses the same one sign-in. The production home page now sends a strict CSP (`script-src 'self'`).
- **`/account`:** three read-only views, one at a time from the URL hash (`#profile`, `#tickets`, `#orders`; `#tickets/OR-…` shows one order's tickets). Profile: the `GET /api/auth/me` fields with the email-verification state, the phone of the newest checkout (accounts have no phone of their own, OD-043) and totals. My tickets: upcoming then past by the event's own clock (`Event::isOver`), with category, status, order, date, gate (OD-049 binding), venue and a link to `/account/tickets/{code}`. Order history: newest first, the event of the order itself, tickets, payment method, total, status, the signed PDF (PATCH-04) and "View tickets".
- **DECISION-9 is not decided by the owner.** This build follows the recorded defaults under the blanket approval of 2026-12-06, correctable later: no profile editing (no edit form; the password-change API is not surfaced) and no guest-order claim entry point. OD-038 is unchanged: a guest order shows up only after the same email is verified.
- One new route (`GET /account/menu`); no migration, no new `.env` key, no new dependency. Tests: `tests/Feature/Tickets/CustomerProfilePageTest.php`, `tests/Feature/Marketplace/HomeProfileMenuTest.php`.
