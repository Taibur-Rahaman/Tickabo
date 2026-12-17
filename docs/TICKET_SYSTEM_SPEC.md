# Ticket System Specification

**Status:** Draft domain specification. Credential algorithm and lifecycle transitions are not locked.

## 1. Three separate concepts

- **Internal Ticket ID:** stable internal primary key, preferably UUID/ULID or equivalent.
- **Public Ticket Code:** human-readable reference for support and display. It is not a secret and must not authorize access.
- **Ticket Credential:** high-entropy opaque bearer value used by the QR flow. It must not be derived from the public Ticket Code and must contain no PII.

Order ID is separate from Ticket ID. One order may contain multiple independently identifiable tickets.

## 2. QR payload requirements

The QR payload must:
- carry only the minimum opaque credential or a safely designed credential reference;
- contain no name, email, phone, payment details, or other PII;
- not contain a public Ticket ID as the sole proof of validity;
- avoid embedding trusted permissions or mutable ticket state;
- be unguessable with sufficient entropy and protected against brute-force lookup;
- be revocable/invalidatable through the chosen credential lifecycle;
- be verified by the trusted backend online, and by a defined cryptographic/local snapshot design offline.

The exact encoding, entropy, signature/MAC strategy, key rotation, credential expiry, and QR URL format are open decisions. Do not implement a guessed format.

## 3. Credential storage

- Generate credentials using a cryptographically secure random source or an approved cryptographic construction.
- Store a cryptographic hash of the credential in the database where hash-only lookup is compatible with the design.
- Never log raw credentials.
- Do not expose credentials in analytics, crash reports, referrer-bearing URLs, or debug output.
- Define safe credential rotation and revocation.
- Protect offline verification material and snapshots on approved devices.

## 4. Issuance flow

1. Customer places an order for a selected event/ticket type.
2. Backend validates event/ticket sale rules and reserves inventory transactionally.
3. Payment adapter creates or tracks the payment attempt.
4. Backend verifies successful payment using trusted provider evidence.
5. Backend applies an approved, idempotent order/payment transition.
6. System creates the required ticket records and credentials exactly once.
7. System records issuance and delivery status.
8. Customer receives ticket access using the delivery method selected by product policy.

Issuance must not be triggered solely by a frontend redirect. Duplicate provider callbacks must not create duplicate tickets.

## 5. Lifecycle (conceptual only)

Potential states include:
- pending/reserved
- issued/active
- consumed/validated
- cancelled
- refunded
- expired
- revoked

These are candidate states, not a final state machine. Exact allowed transitions and their relationship to orders, payments, and validation must be approved. In particular, the behavior of cancellation/refund while a device is offline is unresolved.

## 6. Ticket validity invariants

- A ticket belongs to one event and one ticket type.
- A ticket is linked to its order item/order according to the schema.
- Only eligible issued tickets can validate.
- A central ticket can have at most one authoritative successful consumption.
- All scan attempts and conflict outcomes are retained according to the validation policy.
- Public IDs cannot be used as authentication credentials.
- Revocation and eligibility checks must be applied in online validation; offline behavior is constrained by snapshot freshness.

### 6.1 Validation cutoff after the event ends — Task 16 (OD-032)

- A ticket can validate only until `cutoff = event.ends_at + event.validation_grace_minutes` (UTC; grace default 120, set per event by the organizer, 0–1440). An event without `ends_at` has no cutoff.
- After the cutoff, every validation path answers `event_ended` (distinct from `already_used` and `invalid`):
  - online scan: server clock;
  - offline scan: the phone's clock, against `validation_cutoff_at` in the signed snapshot;
  - offline sync: the server re-checks the signed scan time against the event's current cutoff and stores a past-cutoff "accepted" event as `event_ended` / `rejected` / `needs_review`, audited. The device clock never decides alone.
- The cutoff never deletes a ticket, never changes its status and never consumes it. Every attempt is stored in `validation_events`, and past-event history stays readable by the organizer and Super Admin.
- Snapshots issued before the cutoff fields existed keep the previous rules until they refresh.
- Details and alternatives: OPEN_DECISIONS.md "OD-032 — implementation notes (Task 16)".

## 7. Ticket access URL

If ticket pages use URLs:
- use authenticated ownership or an independent high-entropy access token;
- never use Ticket ID alone as authorization;
- avoid leaking credential values through analytics/referrer headers;
- apply rate limits and prevent enumeration;
- define token expiry/revocation if a bearer link is selected.

### 7.1 Ticket delivery by email — Task 10 (OD-004 / A2)

Delivery is the account page (`GET /api/tickets/{code}`, owner-only) plus one email per order. No SMS/WhatsApp. The PDF entry pass (Task 19) is described in §7.2.

**When.** Right after issuance, on the request path (no queue worker until Phase 3). Both issuance paths call `TicketEmailDelivery::afterIssuance()`: `PaymentService` after a verified payment, and `OrderService` for a zero-total order (OD-019). The email is sent only after the issuing transaction commits; if it rolls back, nothing is sent.

**Mail never loses a ticket.** Delivery never throws. A mail failure (SMTP down, refused address, timeout) does not fail the order, the payment or issuance: the order stays `paid`, the tickets stay `issued` and the account page shows them as before. SMTP has a 10-second timeout (`MAIL_TIMEOUT`) so a dead server cannot hang checkout.

**To whom.** Always the order owner's address (`orders.user_id`), one recipient, no cc/bcc. Nothing in the request or the command can change the recipient.

**What.** One section per ticket: event title, venue, start date/time in the event's timezone, ticket type, public ticket code, the QR image, and a link to the ticket on the account page: `TICKET_ACCOUNT_URL/<TK-code>` (default `APP_URL/account/tickets/<TK-code>`). That page must require sign-in; the public code grants nothing by itself, so the link is safe to forward or leak. The link never contains the credential or the internal ticket id. The HTML sets `no-referrer`.

**QR.** Each QR is rendered from `CredentialService::reveal()`, the same value the account page returns as `qr.value`, so the emailed QR and the account page QR are identical and scan to what the scanner's `credential` field accepts. QR construction (A6) is unchanged. The image is a PNG embedded inline (`cid:`), because most mail clients block `data:` images. It is produced by `App\Support\Qr\QrEncoder` + `QrPng`, a small in-house encoder (byte mode, versions 1-10, level Q; a credential is version 4, 33×33 modules) that needs only ext-zlib, no composer package and no GD/Imagick. Before delivery its output was checked module-for-module against python-qrcode (504 symbols, all levels, all 8 masks, versions 1-10) and decoded by ZXing and OpenCV (334 images, 0 failures); the test suite round-trips every emailed QR through an independent reader (`tests/Support/QrImageReader.php`).

**The raw credential** appears only in memory and inside the PNG. It is never in a URL, a log line, audit metadata or the email text. Failure logs record the order code, ticket codes, exception class and a scrubbed message (email addresses and credential-shaped strings removed). Audit actions: `tickets.emailed` (success) and `tickets.email_failed` (failure), both with ticket codes only. Do not run production with `MAIL_MAILER=log`: that driver writes whole emails, QR images included, into the Laravel log. The mailable is deliberately not queued, so QR images are never serialized into a jobs table; Phase 3 should queue a job carrying ticket ids and build the mail in the worker.

**Task 24 (2026-11-26):** the account page itself exists now — `GET /account/tickets/{code}`. A bearer-authenticated holder gets the same themed rendering as `GET /api/tickets/{code}/view` (same `TicketRenderer`, same QR helpers); anyone else gets the sign-in shell and no ticket data, and another user's ticket or an unknown code answers 404. The raw credential is never in the page as text.

**Status per ticket** (`tickets.email_status`, `tickets.email_sent_at`; additive, reversible migration):

| `email_status` | meaning |
|---|---|
| NULL | never attempted (issued before Task 10) |
| `pending` | issued, email not finished yet (set inside the issuing transaction) |
| `sent` | accepted by the mail server; `email_sent_at` set. Never emailed again. |
| `failed` | the send failed; resend with the command below |

Dedupe: an email only ever includes tickets that are `issued` and not `sent`, and a per-order lock stops two deliveries of one order running at once, so a retry, a sweep or a duplicate payment callback cannot email a ticket twice. A refunded/cancelled ticket is never emailed.

**Resend (operator, CLI only):**

```
php artisan tickabo:resend-ticket-email OR-XXXXXXXXXX     # one order
php artisan tickabo:resend-ticket-email --all-failed      # every order with a failed ticket, or one stuck in pending > 15 min
```

Rate limit: `TICKET_EMAIL_RESEND_PER_HOUR` (default 3) send attempts per order per hour, so the command cannot be used to flood an address. Output lists order codes and outcomes (`sent`, `failed`, `nothing_to_send`, `busy`, `rate_limited`), never addresses. There is no customer-facing resend button in v1: the account page already shows every ticket.

### 7.2 PDF entry pass — Task 19 (OD-004 / A2)

> **Brief I (supersedes the layout notes below).** The PDF, the on-screen ticket and the Studio preview are
> one drawing: `TicketPageComposer` lays a ticket out once, `TicketPagePdf` paints it into the PDF and
> `TicketPageSvg` paints it on screen. Field set: TICKET ID, DATE & VENUE, ORDER ID, GATE, NAME ("Name ·
> phone"), PRICE. QR caption: "Show this QR at the gate. Do not share it." No ticket number under any QR.
> The `STYLE` constant and the Helvetica layout mentioned below are gone. Details: `docs/OPEN_DECISIONS.md`,
> "Brief I".

One PDF per order, one A4 page per ticket, pages numbered "N of M". Generated on demand from the database every time: no stored file, no new table, no new column, no queue.

**Which tickets.** Every ticket of the order whose status is `issued` (a consumed, refunded or cancelled ticket cannot get anyone in and has no QR on the account page either). Same order as the email: by order item, then sequence.

**What each page shows.** Event title, venue, start date/time in the event's timezone, ticket type, public ticket code, order code (`OR-...`), holder name (the order owner's account name) and the ticket's QR, plus a short "show this at the gate, one entry, don't share" line and the event's terms. Optional lines appear only when the data exists, nothing is invented:

| line | shown when |
|---|---|
| Phone | the owner's account stores a phone number (`users.phone`; no such column today, so never shown yet) |
| Gate | the ticket has an assigned gate (tickets get a gate only when scanned, and only unscanned tickets are on the pass, so never shown today) |
| Terms | the event's own terms text (`events.terms`; no such column today), otherwise a short generic line |

**QR.** Same as the email and the account page: `QrPng::render(CredentialService::reveal())`, so every page's QR scans to exactly the account page's `qr.value`. The PNG is embedded in the PDF unchanged (byte-for-byte the email's image). QR construction (A6) is unchanged.

**Download (owner only).**

```
GET /api/orders/{OR-code}/tickets.pdf        auth:sanctum + active, throttle 30/min
```

| case | response |
|---|---|
| caller owns the order (`orders.user_id`) and it has usable tickets | `200`, `Content-Type: application/pdf`, `Content-Disposition: attachment; filename="tickabo-tickets-OR-....pdf"`, `Cache-Control: no-store, private` |
| caller owns the order but it is not paid or has no `issued` ticket | `422 {"message": "This order has no valid tickets to download."}` |
| another customer's order, unknown or malformed code | `404` (indistinguishable from not found) |
| not signed in | `401` |

The body is the PDF itself, not the `{"data": ...}` envelope; errors are JSON as usual. The URL carries only the public order code, never a credential or internal id. A front end downloads it with the bearer token (e.g. `fetch` → blob), not with a plain link.

**Email attachment.** The Task 10 email (one per order) carries the same PDF as an attachment, `tickabo-tickets-OR-....pdf`. It is the whole order's pass, byte-identical to the download (rendering is deterministic). The inline QR images stay as they were.

**A PDF failure never blocks anything.** The PDF is built inside the email step, after issuance has committed, in its own try/catch. If it fails: a warning is logged (order code, ticket codes, exception class, scrubbed message; never a credential or address), the audit records `tickets.pdf_failed` (ticket codes, trigger, exception class), and the email goes out without the attachment. The order stays `paid`, tickets stay `issued`, the account page and the download still work. `tickets.emailed` records `pdf_attached: true|false`.

**Code.** `EntryPassBuilder` gathers the data (shared with the email, so email, PDF and account page cannot drift), `EntryPass`/`EntryPassTicket` hold it, `EntryPassPdfRenderer` draws it. All visual choices sit in the renderer's `STYLE` constant so ticket themes (Task 15) can change the look without touching the data side. The PDF is written by `App\Support\Pdf\PdfDocument`, a small in-house writer (PDF 1.4, standard Helvetica fonts, PNG images); it needs only ext-zlib, like `QrPng`, and no composer package.

**Bengali text (Phase 4).** Bengali in an event title, venue, ticket type, name or terms is drawn with an embedded Hind Siliguri font and shaped properly (conjuncts, vowel signs, reph); a pass without Bengali is byte-for-byte unchanged. Font, licence, shaping approach and known limits: `docs/OPEN_DECISIONS.md`, "Task 19 / Phase 4". Other scripts outside Windows-1252 still print as `?`.

**Not stored, not queued.** The PDF holds raw credentials inside its QR images, so it is never written to disk, cache, logs or a jobs table. Do not run production with `MAIL_MAILER=log` (it would write the attachment into the log, as it already does the inline QR images).

## 8. Cancellation, refunds, transfer, and resale

No policy is assumed here. Before implementation, decide:
- whether tickets can be transferred;
- whether resale is allowed;
- whether cancellation/refund revokes ticket credentials;
- how partial order refunds affect individual tickets;
- how already-validated tickets are handled;
- how offline devices learn about revocation;
- whether complimentary/zero-price tickets are allowed and under what permissions (decided: see below).

### 8.1 Complimentary (zero-price) tickets — OD-019, Task 11

Allowed, under these rules:
- **Who:** only an organizer (or a Super Admin / Admin holding `ticket_types.manage` for that organizer) creates a complimentary type, on its own event, through the normal ticket-type endpoint with `price_minor: 0`. Customers and other organizers get 404. There are no discount, promo or partial-discount codes in v1, no bulk issue and no transfer.
- **What it is:** a normal ticket type with `price_minor = 0` and `is_complimentary = true`. The flag follows the price and the database enforces price 0 ⇔ complimentary; negative prices are impossible.
- **Ordering:** customers order it like any type, within `max_per_order` and stock. If the order total is 0, no payment driver is called and no payment row is created; the order is `paid` immediately (`"payment": null`) and tickets are issued in the same transaction by the same issuance path as paid orders (same ticket records, HMAC credentials, inventory commit; idempotent per order).
- **Validation:** identical to paid tickets: in gate snapshots, first-scan-wins online and offline, `already_used` on repeat, OD-018 admit-only override, never for refunded/cancelled tickets.
- **Changes:** price and sale window lock once any unit is sold or reserved. A type never switches between free and paid once any order exists for it.
- **Refunds:** organizer/admin only, recorded as `manual_record` (no money moved). Credentials are revoked; a consumed ticket stays counted as sold.
- **Audit:** `ticket_type.created` (with `is_complimentary`), and for each zero-total order `order.created` and `tickets.issued` (`complimentary: true`, `payment: none`). All appear in the organizer's activity history.

### 8.2 Customer refund requests — Task 26

A customer can ask for a refund through `GET /refund-request` (`POST /api/refund-requests`, public,
rate limited). It creates one `Pending` row in `refund_requests` per order (order, event from the
order, requester name, normalized Bangladeshi mobile, ticket price verified against the order,
bKash TrxID, reason), audited as `refund.requested`. A second request for the same order is blocked
in code and by a unique index. Requesting is NOT refunding: it never calls `RefundService::refund()`,
never changes the order, tickets or payments, and never moves money — execution stays
organizer/admin-only (see `docs/RUNBOOK_REFUND.md` §2B).

## 9. Acceptance criteria

- Multiple tickets in one order have distinct Ticket IDs and credentials.
- Guessing a Ticket ID does not reveal or validate a ticket.
- Raw credentials are not stored in logs or plaintext database fields.
- Repeated payment callbacks do not duplicate issuance.
- Invalid, cancelled, revoked, wrong-event, or already-consumed tickets cannot pass central validation.
- Every lifecycle transition is validated server-side and audited.
- Credential design is documented and security-reviewed before code is written.

## Payments: demo flow with the fake PayStation (Task 20, OD-033)

With `PAYMENT_DRIVER=fake` (demo environments only), payment works exactly like the real PayStation flow, against an in-app fake provider:

1. `POST /api/orders` reserves stock and returns `data.payment.redirect_url`, the demo checkout page.
2. The customer opens it, sees a DEMO banner, picks a demo method and chooses Pay, Fail or Cancel. No payment details are ever asked for.
3. The page records the outcome in the fake provider's ledger and sends the browser back to `GET /api/payments/fake/callback?status=…&invoice_number=…[&trx_id=FAKE-…]`.
4. The server ignores those hints and asks the fake provider's `transaction-status` API, then applies the answer:
   - success → order `paid`, tickets issued;
   - failed → `payment_failed`, stock released;
   - canceled/processing → nothing changes; the order expires with its reservation.

Refunds stay manual records, as with PayStation. Tickets, QR credentials and validation are identical to paid tickets from any other driver.

## Payments: gateway choice at checkout (Task 27, OD-034)

- `GET /api/events/{code}` and each row of `GET /api/events` carry `payment_gateways`: `[{"key": "paystation", "name": "PayStation"}]`,
  the gateways this event offers right now (event's own list ∩ globally configured + enabled). Names only.
- `POST /api/orders` accepts an optional `"gateway": "<key>"`. It must be one the event offers. Omitted: the only offered
  gateway is used; with several the answer is 422 `gateway_required` listing `offered_gateways`; with none, 422
  `no_gateway_for_event`. All before any reservation. Free (complimentary) orders never use a gateway (OD-019, unchanged).
- The payment row's `provider` is the chosen gateway, so callbacks and refunds keep resolving by provider as before.

## Guest orders, guest email, lookup and PDF (Task 28, OD-035)

A guest order is an order with no account behind it. Everything in sections 1 to 6 applies to its tickets unchanged: the same public code, the same hashed credential, the same QR, the same scan path, first-scan-wins across gates and offline, and the Task 16 cutoff.

**The order**

- `POST /api/guest/orders` (public, rate limited). Body: `{"items": [{"ticket_type_id": "…", "quantity": 2}], "buyer": {"name": "…", "phone": "01712345678", "email": "…"}, "gateway": "…"}`. `items` and the optional `gateway` follow `POST /api/orders` exactly; so do the response body, the 409s and the 422s.
- Stored as `orders.user_id = NULL` with `buyer_name`, `buyer_email` (lower-cased) and `buyer_phone` (`01XXXXXXXXX`). No `users` row, no password. Tickets carry `holder_user_id = NULL`.
- Optional `Idempotency-Key` header, as on `POST /api/orders`: the same key from the same buyer email for the same event within 24 h returns the original order with `Idempotent-Replayed: true`. Nothing is created, reserved, issued or emailed twice.
- A complimentary type's `max_per_order` caps what one buyer email can hold across guest orders.
- Refused with 422: missing or invalid name / email / phone, a quantity above `max_per_order`, lines from two events, an unpublished, cancelled or finished event, a ticket type that is not on sale.

**Email (extends 7.1)**

- One email per order to `buyer_email`, sent after the issuing transaction commits: the same `TicketsIssuedMail`, the same inline QR per ticket and the same PDF attachment as an account order.
- The links in it point at `/tickets/lookup?code=<OR code>`, never at the account page, and never contain the address.
- Same rules as 7.1: a ticket marked `sent` is never emailed again, a mail failure never undoes a payment or a ticket, a failed email marks the tickets `failed` and `tickabo:resend-ticket-email` (single order or `--all-failed`) sends it to `buyer_email`.
- `sent` means the mail server accepted the message. It does not prove the buyer's mailbox exists or received it.

**Lookup**

- `POST /api/guest/orders/lookup` (public, rate limited), body `{"public_code": "OR-…", "email": "…"}`. The email is only ever sent in the body.
- 200 only when the email matches the order's `buyer_email` (case-insensitive): order status, event summary, and per ticket `public_code`, `ticket_type`, `status`, `pdf_url`.
- 404 with one fixed message for an unknown code, a malformed code, a wrong email and an account's order.
- Never returns a QR credential. Public ticket codes grant nothing on their own (section 7).

**PDF (extends 7.2)**

- `pdf_url` is `GET /api/guest/tickets/{TK code}/pdf?expires=…&signature=…`: signed with APP_KEY, valid 24 h, issued again on every successful lookup. Present only for a ticket that can still be used (order `paid`, ticket `issued`).
- The file is the Task 19 entry pass for that ticket (same builder, same renderer, same QR). The holder line is the buyer's name and phone.
- A bad, altered or expired signature answers 403. A ticket that belongs to an account answers 404 on this route; the account's own download in 7.2 is unchanged and still owner-only.

**Pages:** `/events/{EV code}/checkout` (buy) and `/tickets/lookup` (find tickets again).
