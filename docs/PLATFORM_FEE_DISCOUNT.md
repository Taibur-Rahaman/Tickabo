# Per-event platform-fee discount (Brief F point 16) — admin only

Default platform fee: **10% of gross order value, deducted first** (OD-029). For some events an admin may
discount it. The discount applies to **that specific event only — never to the whole organizer**.

## How it is stored

Two nullable columns on `events` (migration `2026_12_09_000200_add_platform_fee_discount_to_events`):

- `platform_fee_percent_override` (decimal) — a discounted fee percent, e.g. `5` for 5%.
- `platform_fee_discount_amount_minor` (integer, minor units) — a fixed amount off the fee, e.g. `5000`
  for ৳50 off.

Null on both = the default 10%. Exactly one of the two may be set — the admin API refuses both (422).

## How it is computed

All fee math lives in one place: `App\Modules\Orders\Services\PlatformFeeResolver`
(`app/Modules/Orders/Services/PlatformFeeResolver.php`):

- `effectiveFeePercent($event): float` — the event's discounted percent, else the default 10%.
- `feeFor($event, $grossMinor): int` — the fee in minor units. Percent override: gross × override%.
  Fixed amount: gross × 10% minus the fixed amount. The fee never goes below zero.
- `netFor($event, $grossMinor): int` — gross minus fee (the organizer's remainder, OD-029 / OD-045).

No other code computes the 10%: the percent previously existed only as config and as a read-only admin
display. Order placement snapshots the fee into `orders.platform_fee_minor` (migration
`2026_12_09_000300_add_platform_fee_minor_to_orders`) so a later discount change never rewrites what an
order already owes. The admin/organizer order lists show `platform_fee_minor` per order.

## Admin API (Super Admin only; 403 + audit otherwise)

- `GET /api/admin/events/{event}/platform-fee` — the event's discount + effective fee percent.
- `PUT /api/admin/events/{event}/platform-fee` — body `platform_fee_percent_override` (0–10, never above
  the default — a discount never raises the fee) and/or `platform_fee_discount_amount_minor` (≥ 0). Both
  empty clears the discount. Changes are audited (`event.platform_fee_discount`).

Panel: the **Platform Fee Settings** page (`/admin#fee`) has a "Per-event platform-fee discount" section
(event picker, discounted % or fixed amount in ৳, save / clear).

## Never public

The discount columns appear in no public response: the public event listing, the public ticket types, and
the organizer event presenter all use explicit field lists with no fee fields. The discounted fee is
visible only to a Super Admin, in the panel and in the two admin endpoints above.
