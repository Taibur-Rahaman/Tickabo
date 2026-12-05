# Tickabo — Refund Runbook (PM document, v1.0 — 2026-11-25)

Status: **ready to use**. Covers decision A7 (no self-serve refund in v1)
and OD-026 (refund behaviour per payment driver). The only live driver is
`simulated`, so every v1 refund is a **manual record** — Tickabo never
moves money itself.

Related docs: `docs/OPEN_DECISIONS.md` (A7, OD-018, OD-026),
`docs/PAYMENT_GATEWAYS.md` (refund contract, `refund_mode`),
`docs/TICKET_SYSTEM_SPEC.md` §8 (cancellation/refund policy questions),
`docs/OFFLINE_SYNC_SPEC.md` §7 (revocation and stale snapshots).

## 1. Policy (A7 — owner-approved, 2026-11-23)

- **No self-serve refund.** A customer cannot refund their own order.
  There is no refund button on the customer side and no route for it.
- **Organizer/Admin only.** The organizer of the event, or a Super Admin /
  Admin with a platform-wide `orders.refund` grant.
- A refunded ticket becomes `refunded`, validation is blocked, and the
  refund is audited (`order.refunded`).
- **Whole order only.** A refund refunds every ticket on the order.
  Partial refunds (one ticket out of an order, or part of the amount) do
  not exist in v1 (OD-006: partial refunds still open).
- Transfer/resale is OFF in v1 (A8) — a refunded ticket cannot be
  transferred to someone else instead.

## 2. Who may refund, and how

| Who | Route | Rule |
|---|---|---|
| Organizer of the event | `POST /api/organizer/events/{event}/orders/{order}/refund` | `orders.refund` on their own events only; an order of another event answers 404 |
| Super Admin, or Admin with a **platform-wide** `orders.refund` grant | `POST /api/admin/orders/{order}/refund` | Organizer-scoped grants do **not** count here; without the platform-wide grant it is 403 + audit |
| Customer | — (no route) | A customer can only **cancel** an order that is still awaiting payment (§3) |

```http
POST /api/organizer/events/{event_id}/orders/OR-XXXXXXXXXX/refund
Authorization: Bearer <organizer token>
Content-Type: application/json

{"reason": "Event date moved; customer asked for a refund on 2026-11-25"}
```

- `reason` is required (3–500 chars). It is stored in the audit row, so
  write the real reason, not "test".
- Success returns the order with `status: "refunded"`, plus
  `tickets_refunded`, `units_released` and `refund_mode` (§4).
- Only a **paid** order can be refunded. An already-refunded order
  answers 422 ("This order has already been refunded."). A
  `pending_payment` order answers 422 ("Only a paid order can be
  refunded.") — let it expire instead (§3).

### Before you refund

1. Find the order and confirm it is the right one:

```http
GET /api/orders/OR-XXXXXXXXXX
GET /api/organizer/events/{event}/tickets
```

Check the buyer, the event, the ticket codes, the amount
(`total_minor` is in minor units — 250000 = ৳2,500) and the payment
`provider` (v1: `simulated`). Confirm the customer actually paid: a
`pending_payment` order has no money to return.

2. If any ticket on the order was already consumed at the gate, read §6
   before you proceed — the refund is still allowed, but the seat stays
   counted as sold.

## 2B. Customer refund requests (Task 26)

A customer can **ask** for a refund through the site, but cannot refund anything themselves.
The request is only a record — execution is still §2 above.

- **Page:** `GET /refund-request` (public). The form asks for order code, name, mobile, event,
  ticket price, bKash TrxID and reason. It posts to `POST /api/refund-requests` (public, rate limited).
- **Record:** `refund_requests`, one row per order, status `Pending`. Fields: order, event (always the
  order's event, never trusted from the form), requester name, mobile (normalized to `01XXXXXXXXX`),
  ticket price (checked against the order — it must equal the order total or one ticket's unit price;
  the form's price is never trusted), bKash TrxID (the customer's payment transaction id, for
  verification), reason.
- **One request per order.** A second request for the same order is blocked in code and by a unique
  index, even if the details differ, and gets the same response shape ("already requested" + the date).
- **Requesting is NOT refunding.** The request never calls `RefundService::refund()`, never changes
  the order, tickets or payments, and never moves money. The request is audited as `refund.requested`
  (who/when/order; no PII in the audit metadata). The organizer/admin then acts on it through §2 —
  and the money still goes back by hand (§5).
- **Status values beyond `Pending`** are decided by the organizer/admin through the refund-request
  queue (§2C): `approved` (the refund was executed) or `rejected` (the order stays paid).

## 2C. Refund-request queue (panels audit §5 finding 2, §10 #2)

The requests §2B collects are visible and decidable here — before this, nobody could see them at all.

- **Page:** `GET /refund-requests` (public shell, same pattern as `/organizer/history`). Sign in, then
  the page picks the list for your role: Super Admin (or an Admin with a platform-wide
  `orders.refund` grant) sees every request; an organizer sees only their own events' requests.
- **API:** `GET /api/admin/refund-requests` and `GET /api/organizer/refund-requests` (filters `status`,
  `event_id`, `per_page`; newest first). `POST …/refund-requests/{id}/approve` and `…/reject`.
- **Approve** executes the refund through `RefundService::refund()` — same rules as §2 (only a paid
  order, whole order, tickets revoked). The reason is optional: without one, the customer's own
  reason is used as the refund reason. The request becomes `approved` and the order `refunded`.
- **Reject** only marks the request `rejected`; the order, tickets and payments are untouched. A
  reason is required — it is the only trace of why the request was refused.
- **One decision only.** A decided request answers 422 on any further approve/reject. If the order
  was already refunded directly (§2), approve is refused (422) and the request stays `Pending` —
  reject it with the real reason instead.
- **Audit:** `refund.request.approved` / `refund.request.rejected` (who/when/order; no PII in the
  metadata), plus the usual `order.refunded` on approve. Both decisions show on the organizer's
  history page under Money. The money still goes back by hand (§5).

## 3. Cancelling is not refunding

A customer cancels their **own** order only while it is still awaiting
payment:

```http
POST /api/orders/{order_code}/cancel
Authorization: Bearer <customer token>
```

- Success cancels a `pending_payment` order (422 otherwise: "Only an
  order that is still awaiting payment can be cancelled. Paid orders are
  refunded by the organizer.").
- Cancelling releases the inventory reservation and issues no tickets.
  No money moves, because no money was taken.
- Unpaid orders also expire on their own: `tickabo:expire-reservations`
  runs every minute from the Hostinger cron (`php artisan tickabo:run-due`).
  If a customer reports "I never paid", check whether the order already
  expired before doing anything.

## 4. What the refund does (RefundService, in one transaction)

The order row is locked first, so two simultaneous refunds cannot both
go through. Then, in order:

1. **The provider is asked — or not.** This is decided by the payment's
   **own** driver (`payments.provider`), not by whichever driver is
   active today (OD-026):
   - `supportsRefunds() == false` (**simulated, v1**): no provider call.
     `refund_mode: "manual_record"`. Tickabo updates its own records and
     the money is returned **outside the system** — see §5.
   - `supportsRefunds() == true` (a future gateway driver): the driver
     is called once with idempotency key `refund:<payment id>`. If the
     provider refuses, the **whole refund rolls back** and the order
     stays paid (HTTP 422). `refund_mode: "gateway"`.
   - The payment's provider is no longer a registered driver: refused
     (422) — re-register the driver before refunding.
2. **Every ticket on the order becomes `refunded`** — issued and consumed
   alike. Each ticket's active QR credential is revoked (`revoked_at`
   set), so the QR fails online validation and fails offline sync, and
   the ticket can never be rotated or re-issued.
3. **Sold counts are released for tickets not yet used at the gate**
   (`units_released`). See §6 for the consumed-ticket exception.
4. The payment row becomes `refunded` and the order becomes `refunded`.
5. The refund is audited as `order.refunded` with the reason, amount,
   currency and the result above. Find it at
   `GET /api/organizer/activity?approvals=1` (organizer) or
   `GET /api/admin/activity` (Super Admin / `admin.activity.view`).

Response shape (organizer and admin routes return the same):

```json
{"data": {"code": "OR-XXXXXXXXXX", "status": "refunded",
          "tickets_refunded": 2, "units_released": 2,
          "refund_mode": "manual_record"}}
```

## 5. The money (v1: manual, outside the system)

Because the only live driver is `simulated`, **Tickabo does not return
any money**. `refund_mode: "manual_record"` means:

1. The organizer/admin returns the money to the customer by hand —
   the same way the customer paid (in v1 that is a manual send, e.g.
   bKash/Nagad send-money to the customer's number). Keep the transfer
   receipt / transaction ID with the order code.
2. Record that the money was actually sent. Tickabo's record is the
   `order.refunded` audit row; the proof the money moved lives outside
   Tickabo (transfer receipt, bank statement). Do not mark a refund
   "done" until both exist.
3. If the customer disputes it later, the audit row (who refunded, when,
   why, how much) plus the transfer receipt is the evidence. Neither
   alone is enough.

When a real gateway goes live with `supportsRefunds() == true`, this
section changes: the refund goes through the provider and
`refund_mode` becomes `"gateway"` (see `docs/PAYMENT_GATEWAYS.md`
go-live checklist — the refund path must be tested end to end before
the driver goes live).

## 6. Already-consumed tickets

A ticket that was already scanned at the gate can still be refunded —
the refund covers the whole order, consumed tickets included. What
changes is the inventory:

- The consumed ticket becomes `refunded` like the others, and its QR
  is revoked, so it cannot be used again.
- **Its unit stays counted as sold** (`units_released` excludes it).
  The person is already inside the venue; releasing the seat would let
  the same seat be sold twice and overfill the venue.
- So: refund the money if the organizer agrees to it, but **do not
  resell that seat**. If the event is sold out, that seat stays empty
  on paper even though the person is inside.

## 7. Refunded ticket in a downloaded gate snapshot

A gate snapshot is a point-in-time list: it contains the tickets that
existed (and were unused) when it was downloaded. A ticket refunded
**after** a snapshot was downloaded is still in that snapshot, so:

- **Online validation: blocked immediately.** The credential is revoked
  and the ticket status is `refunded`, so an online scan fails.
- **Offline validation: still accepted until the snapshot is refreshed.**
  The phone checks only its downloaded snapshot, which still lists the
  ticket as unused. This is the same 24-hour snapshot-TTL window as any
  other revocation (`OFFLINE_SYNC_SPEC.md` §7): a refunded ticket can
  still be admitted offline until the snapshot expires (max 24 h) or a
  fresh snapshot is downloaded.
- **At sync, the server rejects it.** The sync path checks the live
  ticket status: a refunded ticket is stored as
  `ticket_not_active` with reason `offline_accepted_ticket_refunded`,
  flagged for review, and consumes nothing server-side. But the person
  may already be inside — the sync rejection does not undo the entry.

Mitigation, every time you refund during or shortly before an event:

1. Tell the gate staff the ticket code and the holder's name
   (from the order) so they can refuse it by sight.
2. Have every gate download a **fresh snapshot** right after the refund
   (online → Download snapshot → success message). A fresh snapshot no
   longer contains the refunded ticket.
3. After the event, check the scan history
   (`GET /api/organizer/events/{event}/scans`) for that ticket code. A
   row with `result: "ticket_not_active"` and reason
   `offline_accepted_ticket_refunded` means it was admitted offline
   before the sync caught it — review it with the organizer.

## 8. Verification (after every refund)

API:

```http
GET /api/orders/OR-XXXXXXXXXX
# expect: status "refunded", payment status "refunded"

GET /api/organizer/events/{event}/tickets
# expect: every ticket on the order shows status "refunded"

GET /api/organizer/activity?approvals=1&action=order.refunded
# expect: one row, actor = you, resource = the order, with reason + amount
```

Database (phpMyAdmin, read-only checks):

```sql
SELECT public_code, status FROM orders WHERE public_code = 'OR-XXXXXXXXXX';
-- expect: refunded

SELECT public_code, status FROM tickets WHERE order_id = (
  SELECT id FROM orders WHERE public_code = 'OR-XXXXXXXXXX');
-- expect: every row refunded

SELECT status FROM ticket_credentials WHERE ticket_id IN (
  SELECT id FROM tickets WHERE order_id = (
    SELECT id FROM orders WHERE public_code = 'OR-XXXXXXXXXX'));
-- expect: revoked (no active credential remains)

SELECT * FROM audit_logs WHERE action = 'order.refunded'
  AND resource_id = (SELECT id FROM orders WHERE public_code = 'OR-XXXXXXXXXX');
-- expect: one row
```

And the inventory check:

```http
GET /api/organizer/events/{event}/inventory
```

`sold_quantity` for the ticket type should have dropped by
`units_released` — and **not** by the consumed tickets (§6).

## 9. What the customer sees

- Their ticket page shows the ticket as `refunded`. The QR no longer
  works anywhere: online scans fail, and a fresh snapshot does not
  contain it.
- A customer can **request** a refund through `GET /refund-request` (§2B): one `Pending` request per
  order. Requesting is not refunding — the organizer still executes it (§2) and returns the money by
  hand (§5). There is no automatic email in v1 (mail is not configured yet — see
  `docs/SCALING_PLAN.md` §5 item 3). Tell the customer directly that the refund was processed and how
  the money is coming back (§5).
- A refunded order cannot be "un-refunded". If it was a mistake, the
  remedy is a new order, not an edit to the old one.

## 10. What NOT to do

- **Do not refund a `pending_payment` order.** There is no money to
  return. Let it expire, or have the customer cancel it (§3).
- **Do not refund the same order twice.** The second call is 422, but
  do not work around it by editing rows — a double refund means the
  customer was paid twice.
- **Do not hand-edit `orders`, `tickets`, `ticket_credentials` or
  `ticket_types.sold_quantity`** to "fix" a refund. Use the API routes
  in §2. Direct edits bypass the transaction, the audit row and the
  inventory release, and they can leave a revoked QR still valid.
- **Do not promise a gateway refund while the driver is simulated.**
  The money moves by hand (§5). Say so plainly to the customer.
- **Do not refund without a reason.** The reason is required by the API
  and is the audit trail. "Customer asked" is not a reason — write why.
- **Do not forget the gates.** A refund during an event is not finished
  until the snapshots are refreshed (§7). The database change alone
  does not stop an offline scan.
