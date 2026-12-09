# Payment gateways: plug-in guide (OD-026)

Tickabo takes payments through a driver registry. Orders, Tickets, Validation and Inventory never name a provider: they ask `PaymentGatewayManager` for the active driver, and the payment row remembers which driver created it (`payments.provider`).

v1 status: **`simulated` is the only live driver.** No real gateway, no provider SDK and no money movement exist in the codebase. This guide is the checklist for the day one is added (OD-003/OD-006 provider choice is still open).

## What adding a gateway touches

| Touch | Do not touch |
|---|---|
| A new driver class (e.g. `app/Modules/Orders/Payments/Drivers/EpsGateway.php`) | `OrderService`, `PaymentService`, `RefundService`, `TicketIssuer`, inventory, validation |
| A block under `payments.drivers.<name>` in `config/tickabo.php` | routes (the generic callback route already exists) |
| Its secrets in `.env`, and `PAYMENT_DRIVER=<name>` when it goes live | the `PaymentGateway` contract |
| Tests for the driver (below) | |

## The contract

A driver implements `App\Modules\Orders\Payments\PaymentDriver`, which extends the unchanged `PaymentGateway`:

```php
public static function fromConfig(array $config): static; // gets payments.drivers.<name>
public function name(): string;                            // MUST equal <name>; stored on every payment
public function initiate(Order $order): PaymentInitiation; // provider ref (+ redirect URL for 'redirect' flow)
public function verifyCallback(Request $request): VerifiedPaymentEvent; // or throw InvalidPaymentCallback
public function supportsRefunds(): bool;
public function supportsServerVerification(): bool;
public function flow(): string; // PaymentDriver::FLOW_REDIRECT | FLOW_SERVER_TO_SERVER | FLOW_SIMULATED
```

`verifyCallback()` may only return a `VerifiedPaymentEvent` after **both**:

1. **Signature verification** of the callback (the provider's HMAC/signature scheme, constant-time compare, secret from config). A failed check throws `InvalidPaymentCallback`.
2. **Server-side status confirmation**: the driver calls the provider's status/validation API with the payment ref and builds the event from *that* answer: status, amount and currency. Values in the callback body or a browser redirect are never trusted. A pending, unknown or mismatched answer throws `InvalidPaymentCallback`.

`supportsServerVerification()` must be `true` for both to be possible. The registry refuses to make a driver active otherwise, and `PaymentService` ignores (and audits `payment.callback_unverifiable`) any event whose provider is unregistered or cannot verify.

`PaymentService` then applies the event idempotently under a payment-row lock: it checks amount and currency against the stored payment, ignores duplicates by `provider_event_id`, and is the only code that issues tickets.

Refunds: if `supportsRefunds()` is `true` the driver must also implement `RefundsPayments::refund(Payment, amountMinor, reason, idempotencyKey): RefundResult`. It must be idempotent on the key (Tickabo sends `refund:<payment id>`) and throw `RefundFailed` when the provider refuses. `RefundService` calls it inside the refund transaction, after locking the order, so a provider refusal rolls the whole refund back (HTTP 422). Drivers with `supportsRefunds() === false` (simulated) keep the v1 behaviour: the refund is a manual organizer/admin record, `refund_mode: manual_record`.

Refunds and callbacks resolve the driver from the **payment's own `provider`**, not from `PAYMENT_DRIVER`. Switching the active driver therefore never strands in-flight payments: their callbacks still arrive at their own URL and their refunds still go to the driver that took the money. Remove a driver's config block only once none of its payments can still change (a refund of such a payment returns 422).

## Config

```php
'payments' => [
    'driver' => env('PAYMENT_DRIVER', 'simulated'),   // selector for NEW payments
    'drivers' => [
        'simulated' => [
            'class' => SimulatedPaymentGateway::class,
            'secret' => env('SIMULATED_PAYMENT_SECRET'),
        ],
        'paystation' => env('PAYSTATION_MERCHANT_ID') ? [  // the worked example (Task 9)
            'class' => \App\Modules\Orders\Payments\Drivers\PayStationGateway::class,
            'merchant_id' => env('PAYSTATION_MERCHANT_ID'),
            'password' => env('PAYSTATION_PASSWORD'),
            'base_url' => env('PAYSTATION_BASE_URL', 'https://sandbox.paystation.com.bd'),
            'allowed_hosts' => ['sandbox.paystation.com.bd', 'api.paystation.com.bd'],
            // ...see config/tickabo.php
        ] : null,                                     // no merchant id => not registered
        ],
    ],
    'simulated' => ['secret' => env('SIMULATED_PAYMENT_SECRET')], // DEPRECATED alias, removed next release
],
```

Driver names: lowercase letters, digits, `-`, `_`, max 30 characters (fits `payments.provider`).

`payments.simulated.secret` is still read when `payments.drivers.simulated.secret` is empty, for one release. Both come from `SIMULATED_PAYMENT_SECRET`, so existing `.env` files need no change.

## Registry step

Nothing to register in code: a `payments.drivers.<name>` array whose `class` implements `PaymentDriver` is a registered driver. (`PaymentGatewayManager::extend()` exists for tests and packages that need a closure factory.)

The registry fails loudly and never falls back to `simulated`:

| Problem | Exception |
|---|---|
| `PAYMENT_DRIVER` or callback names an unregistered driver | `UnknownPaymentDriver` (lists the registered names); callback URL answers 404 + audit `payment.callback_rejected` |
| `class` missing or not a `PaymentDriver` | `InvalidPaymentDriver` |
| `name()` differs from the config key | `InvalidPaymentDriver` |
| `supportsRefunds()` without `RefundsPayments` | `InvalidPaymentDriver` |
| unknown `flow()` | `InvalidPaymentDriver` |
| active driver with `supportsServerVerification() === false` | `InvalidPaymentDriver` |

An order request against a broken driver fails before inventory is reserved or any row is written.

## Callback URL

`POST /api/payments/{driver}/callback`, rate limited by `throttle:payment-callback`, unauthenticated (the provider calls it). Since Task 9 the same URL also accepts `GET` (`payments.callback.redirect`) for providers that send the customer's browser back with query parameters (PayStation); it goes through the same driver verification. `POST /api/payments/simulated/callback` keeps working unchanged. The route only dispatches to `driver->verifyCallback()`; it never reads payment state from the request itself. A callback whose verified event names a different provider than the URL is rejected.

Redirect-flow drivers return a checkout URL from `initiate()`. `POST /api/orders` returns it as `data.payment.redirect_url` (null for simulated). The browser's return from the provider is cosmetic only: tickets are issued by the verified callback, never by a redirect.

## Tests to write for a new driver

Copy the pattern in `tests/Feature/Payments/PaymentGatewayModuleTest.php` (its `FakeGateway` behaves like a real driver against an in-memory provider ledger). At minimum:

- registered through config only, order → `redirect_url` → verified callback → order `paid` → tickets issued; a duplicate callback is `duplicate`;
- a correctly signed callback for a payment the provider reports as pending/failed issues no tickets;
- bad signature, tampered body, wrong amount or currency: 400 and no tickets;
- the provider's status API is mocked with `Http::fake()`; no test reaches the network;
- if refunds are supported: called once with `refund:<payment id>`, provider refusal rolls back, a second refund is 422 before any provider call;
- `name()` equals the config key;
- every new payment has `provider = <name>` (the suite's `TestCase::tearDown` also enforces this globally).

## Go-live checklist

- [ ] Product owner decision recorded (OD-003/OD-006): provider, fees, settlement account, refund policy.
- [ ] Secrets only in `.env` (`EPS_SECRET`, etc.). Nothing in code, config defaults, logs or audit metadata. The audit logger redacts keys containing `secret`, `signature`, `token`, `authorization`; do not log raw callback bodies.
- [ ] Sandbox credentials first, on staging; production keys only in the production `.env`.
- [ ] Callback URL registered with the provider is exactly `${APP_URL}/api/payments/<name>/callback` over HTTPS. Success/fail/cancel return URLs are built from `APP_URL`, never from request input. If the provider publishes callback source IPs, allow-list them at the web server too (defence in depth; the signature + status check is the real control).
- [ ] Server-side status confirmation tested against the sandbox, including pending, failed and amount-mismatch cases.
- [ ] Reconciliation: a daily job (or manual runbook until then) compares provider settlement reports with `payments` rows (`provider`, `provider_payment_ref`, amount, status); mismatches go to Super Admin. Stale `pending_payment` orders are expired by the existing expiry command.
- [ ] Refund path tested end to end if `supportsRefunds()`; otherwise refunds stay manual records and finance refunds at the provider dashboard.
- [ ] Rate limits on the callback route reviewed for the provider's retry behaviour.
- [ ] **Task 27 (OD-034) live guard:** a passing sandbox Test connection is recorded in the admin panel (`/admin/payment-gateways`) for the gateway. Enforced in code: the panel refuses live mode without it, and the driver refuses to boot against its production host without it, whatever `.env` says.
- [ ] **Task 27 (OD-034):** each event that should take payments has the gateway selected (organizer or Super Admin API). An event with no gateway has no paid checkout.
- [ ] `PAYMENT_DRIVER=<name>` set only after all of the above; keep `simulated` configured until in-flight simulated payments are done.
- [ ] Rollback: set `PAYMENT_DRIVER` back. In-flight payments on the new driver still complete through their own callback URL.

## PayStation (Task 9) — the worked example and its go-live status

Driver: `App\Modules\Orders\Payments\Drivers\PayStationGateway`. Flow `redirect`, refunds unsupported, server-side verification by the Transaction Status API. Tests: `tests/Feature/Payments/PayStationGatewayTest.php`.

**Checked against PayStation's documentation page (2026-11-25):**

| Step | Call | What Tickabo sends / uses |
|---|---|---|
| Start | `POST {base}/initiate-payment`, form fields | `merchantId`, `password`, `invoice_number` = order public code, `payment_amount` (whole taka), `currency=BDT`, `pay_with_charge=1` (the customer pays the charge — OD-045), , `cust_name`, `cust_email`, `cust_phone` (the buyer's own number, required at checkout — OD-043), `callback_url` = `${APP_URL}/api/payments/paystation/callback`. Customer goes to `payment_url`. |
| Return | browser `GET /api/payments/paystation/callback?...` | Only `invoice_number` is used (to find our payment). `status`, `trx_id`, `currency` are hints; a `trx_id` or `currency` that disagrees with the provider is refused. |
| IPN | `POST /api/payments/paystation/callback` (JSON) | Same handling. Configured with PayStation per merchant, not from code. |
| Confirm | `POST {base}/transaction-status`, header `merchantId`, field `invoice_number` | Status (`success`/`successful`/`failed`/`cancelled`/`canceled`, trimmed, any case), amount and `trx_id` come from here. `processing`, `refund`, not found, unreachable, other invoice, amount that does not cover the order (see below): refused (400), nothing changes. `failed`/`cancelled`/`canceled`: order `payment_failed`, stock released. |
| Refund | none documented | `supportsRefunds() = false`: manual record; finance refunds in the PayStation dashboard. |

**Differences from the Task 9 brief:**
- **No callback signature.** PayStation signs nothing (neither the redirect nor the IPN), so the status API is the only verification.
- **No currency in the status answer.** BDT is enforced instead: orders in another currency are refused at initiation, and a stored payment or a callback hint that isn't BDT is refused.
- **Whole taka only.** `payment_amount` is documented as an integer, so a total with paisa is refused at checkout (422).
- **Live status values.** The live Transaction Status API reports a paid transaction as `trx_status: successful` and a cancelled one as `cancelled` (observed 2026-12-09, order OR-X8BT5UDZMD); the driver accepts `success`/`successful` as paid and `failed`/`cancelled`/`canceled` as failed.
- **Live amount values.** With `pay_with_charge=1` the customer pays the order total PLUS PayStation's charge, and v1 `/transaction-status` returns only that charged total (`data.payment_amount`) — there is no separate base/charge field in v1 (v2 has `request_amount`, but v2 is queried by `trxId`). Live 2026-12-09 (order OR-SZXC7XR4X9): a ৳1 order was confirmed as ৳1.11. The driver therefore accepts a confirmed amount from the order total up to the order total + 25% (sanity ceiling, not a fee schedule — documented customer-bears rates top out at 3.21% Amex, so the 11% sandbox observation should be confirmed with PayStation support); underpayment and absurd overpayment are still refused. When the merchant bears the charge the check stays exact equality. The verified event still carries the order amount; the confirmed total is recorded in the `payment.succeeded` audit row as `confirmed_minor`.
- **Callback parameter names.** The docs don't name the redirect parameters; the driver relies only on `invoice_number`, which the brief and the IPN both use.

**Go-live checklist (status at delivery; nothing is ticked without evidence):**

- [x] **Owner decision recorded.** Provider PayStation; platform fee and settlement per OD-029 (docs/OPEN_DECISIONS.md). Still open: PayStation's charge rate (`PAYSTATION_CHARGE_PERCENT`, owner to confirm from the merchant agreement) and partial refunds.
- [x] **Secrets only in `.env`.**
  - `PAYSTATION_MERCHANT_ID` and `PAYSTATION_PASSWORD` have no defaults in code or config; `.env.example` leaves them empty.
  - Evidence: `test_simulated_still_works_and_secrets_never_reach_logs_or_audit` checks logs, `audit_logs` and `payments`; exception messages never include the password.
  - Allowed provider hosts are fixed in `config/tickabo.php`, so a wrong `PAYSTATION_BASE_URL` cannot send credentials elsewhere.
- [ ] **Sandbox on staging first. NOT DONE**: needs a staging server with HTTPS. Steps:
  1. Set the sandbox `PAYSTATION_MERCHANT_ID` / `PAYSTATION_PASSWORD` from PayStation's docs, plus `PAYSTATION_BASE_URL=https://sandbox.paystation.com.bd` and `PAYMENT_DRIVER=paystation`, on staging only. (OD-043: there is no phone fallback to set any more — the buyer's own number is collected at checkout.)
  2. Buy a ticket and pay at the sandbox checkout.
  3. Confirm the order turns `paid`.
- [ ] **Callback URL. PARTLY DONE.**
  - Done: `callback_url` is built from `APP_URL` only, never from request input (asserted in `test_order_to_checkout_to_confirmed_payment_to_tickets`). The production host refuses a non-https `APP_URL` (`test_registry_and_configuration_failures_are_loud`).
  - Still to do: if PayStation configures an IPN for the merchant, give them exactly `${APP_URL}/api/payments/paystation/callback`.
  - PayStation publishes no callback IP list; if they provide one, allow-list it at the web server.
- [x] **Status confirmation logic tested with the provider mocked** (`Http::fake`, stray requests blocked):
  - pending (`processing`), `failed`, `refund`, not found, unreachable;
  - amount mismatch (less, and paisa more), other invoice, tampered `trx_id`, wrong currency.

  A sandbox run is still required (item above).
- [x] **Reconciliation.** Manual runbook until a daily job exists, run daily during sales and after each event:
  1. Export the settlement report from the PayStation merchant panel.
  2. Run `SELECT provider_payment_ref, amount_minor, status, verified_at FROM payments WHERE provider = 'paystation' AND created_at >= ?`.
  3. Match by invoice number (= `provider_payment_ref`) and amount (report taka × 100 = `amount_minor`).
  4. Send anything paid at PayStation but not `succeeded` here, or the reverse, to the Super Admin. Orders in `payment_review` need the same check.
  5. Stale `pending_payment` orders expire through the existing expiry command.
- [x] **Refund path: not applicable.** PayStation has no refund API: `supportsRefunds()` is false and refunds are manual records (`test_refunds_are_manual_records_because_paystation_has_no_refund_api` proves no provider call). Finance refunds in the PayStation dashboard and notes the refund there against the invoice number.
- [ ] **Callback rate limit. REVIEWED, CHANGE RECOMMENDED before go-live.**
  - Today: `RATE_LIMIT_PAYMENT_CALLBACK_PER_MINUTE=60` per IP. That's fine for browser returns, which come from each customer's own IP.
  - The Merchant IPN comes from PayStation's servers (one or a few IPs). On a busy sale, more than 60 successful payments a minute would get 429s.
  - PayStation retries non-2xx, so nothing is lost, only delayed, and the browser return usually completes the order first.
  - Recommendation: set it to 300 in the production `.env` when the IPN is turned on.
  - Each callback also makes one outbound status call (timeout `PAYSTATION_TIMEOUT_SECONDS`, 15 s), which holds a PHP worker; keep this in mind on shared hosting.
- [ ] **`PAYMENT_DRIVER=paystation`. NOT DONE, on purpose.** Every committed file keeps `simulated`. The PM flips it in the production `.env` after a small real payment and the items above.
- [x] **Rollback.** Set `PAYMENT_DRIVER=simulated` again. PayStation payments already in flight still complete through `/api/payments/paystation/callback`, because callbacks resolve the payment's own driver (`test_simulated_still_works_and_secrets_never_reach_logs_or_audit` switches back and pays through simulated). Keep the `PAYSTATION_*` values until no PayStation payment is pending.

## Fake PayStation (Task 20, OD-033) — the demo driver

`fake` is a demo driver: `App\Modules\Orders\Payments\Drivers\FakePayStationGateway`. **It is never a go-live driver, and the go-live checklist above does not apply to it.**

Its code path is the PayStation driver's, step for step: the same `initiate-payment` form fields, the same `transaction-status` confirmation, the same checks and failure modes. The differences:

| | PayStation | fake |
|---|---|---|
| Provider | PayStation's servers | the in-app fake provider, `/api/fake-paystation/*`, reached by real HTTP to `APP_URL`'s own origin |
| Allowed hosts | `allowed_hosts` in config | only `APP_URL`'s origin. `fromConfig()` refuses any other `base_url`, PayStation's hosts included |
| Credentials | `PAYSTATION_*` from `.env` | demo placeholders `demo-merchant` / `demo-password` |
| Transaction ids | PayStation's | always `FAKE-` + 12 characters; the driver refuses any other id |
| Hosted checkout | PayStation's page | `/api/fake-paystation/checkout/{invoice}?t=…`, with a red DEMO banner on every render, demo method buttons only, and no payment details collected |
| Refunds | none (manual records) | none (manual records) |

**Fake provider endpoints:**
- `POST initiate-payment` (form fields as PayStation). Answers `200` with `payment_url`; `1008` for a reused invoice; `2001` "Invalid Token." for wrong demo credentials; `1001` for a missing or invalid field. `1001` is the fake's own choice, because PayStation's docs don't publish a code for it.
  - Requires BDT, a whole-taka amount, and a `callback_url` on this app (no open redirect).
- `POST transaction-status` (header `merchantId`, field `invoice_number`). Answers `200` with `data.invoice_number`, `data.trx_status`, `data.trx_id`, `data.payment_amount` (and the other v1 fields, set to null or demo values).
- `GET checkout/{invoice}?t=…` is the demo page, and `POST checkout/{invoice}` takes the choice:
  - The ledger is updated first: Pay → `success` with a `FAKE-…` trx id, Fail → `failed`, Cancel → `canceled`.
  - Then the browser is sent back with a GET, `{callback_url}?status=Successful|Failed|Canceled&invoice_number=…[&trx_id=…]`, as PayStation does.
  - The page needs the random token from `payment_url`, and it only serves payments whose `provider` is `fake`.
  - Once decided, a demo payment cannot change.
- `canceled` is reported as `trx_status: canceled`. The driver treats `cancelled`/`canceled` as a final failure (order `payment_failed`, stock released); any other status (as with PayStation's `processing`) is not final and the callback is refused.

**Switching:**
- The driver is registered when `PAYMENT_DRIVER=fake` or `FAKE_PAYMENTS_ENABLED=true`; otherwise every fake-provider route and `/api/payments/fake/callback` answer 404.
- With `APP_ENV=production` it refuses to boot unless `FAKE_PAYMENTS_ENABLED=true`. Treat that flag as "anyone can get demo tickets without paying": it is for a deliberate demo server only.
- No grant-token step: PayStation's documentation describes none for the v1 flow the real driver uses, so the fake has none either.

**Hosting needs:**
- The app calls its own fake provider while serving a request, so the server must handle at least 2 requests at once. Apache/LiteSpeed on Hostinger does; PHP's built-in server needs `PHP_CLI_SERVER_WORKERS=4`.
- It also needs MySQL/MariaDB. SQLite locks the whole database file while an order is being created, so the in-app provider cannot write its ledger.

## Task 27 (OD-034) — gateway panel, per-event selection, slots

### How a gateway is added now

1. **Catalog entry** in `config/tickabo.php` → `payments.gateways.<key>`: display name, `driver` (true/false), driver
   `class`, credential labels, fixed `sandbox_base_url` / `live_base_url`, `allowed_hosts`, `production_host`, the
   non-charging `test_connection` call (or `null`), accepted currencies. Hosts live here only, never in the panel or `.env`.
2. **Driver class** implementing `PaymentDriver`, exactly as above (contract, registry checks and tests unchanged).
3. **Settings:** a Super Admin enters credentials per mode in `/admin/payment-gateways`
   (`payment_gateway_settings`, passwords encrypted). An `.env` block under `payments.drivers.<key>` still works as the
   per-field fallback. `GatewaySettings::effectiveConfig()` merges the two at request time and hands the result to
   `fromConfig()`.
4. **Sandbox test** from the panel, then live mode (guarded, see below).
5. **Per-event selection:** the organizer (`PUT /api/organizer/events/{event}/payment-gateways`) or the Super Admin
   (`PUT /api/admin/events/{event}/payment-gateways`) chooses which configured + enabled gateways the event offers.

Orders, Tickets, Validation and Inventory are still untouched by a new gateway. `simulated` and `fake` are not catalog
gateways and are read exactly as before.

### Resolution rules

| Situation | Result |
|---|---|
| Row value non-empty | wins, per field |
| Row value empty / no row | `.env` value, but credentials only for the mode `.env`'s base URL points at |
| No effective merchant id | not registered: `UnknownPaymentDriver`, callback 404 |
| Stored password won't decrypt | not registered, panel "needs re-entry", warning logged without values |
| Production host, no `sandbox_test_passed_at` | `InvalidPaymentDriver` on every resolution |
| Row `enabled = false` | registered (callbacks still work) but never offered or accepted for a new order |

### Checkout

`offered(event)` = the event's list ∩ globally configured + enabled + registered. `POST /api/orders`:
`gateway` given → must be offered (422 `gateway_not_offered`); omitted + one offered → that one; omitted + several → 422
`gateway_required` with `offered_gateways`; none → 422 `no_gateway_for_event`. All before reservation. The legacy
exception (empty list + non-catalog `PAYMENT_DRIVER`) is in OD-034.

### Admin API (Super Admin only; 403 + `admin.payment_gateways` denied audit for everyone else)

- `GET /api/admin/payment-gateways`: every catalog gateway (+ `fake` while registered): `key`, `display_name`, `state`
  (`configured` | `not_configured` | `needs_reentry`), `configured`, `enabled`, `mode`, `charge_percent`,
  `sandbox_test_passed_at`, `password_configured`, `password_source` (`db` | `env` | `none`), `test_available`, `note` for slots.
- `GET /api/admin/payment-gateways/{gateway}`: plus `customer_pays_charge`, `timeout_seconds`,
  per-mode flags (`modes.sandbox|live.{merchant_id_configured, merchant_id_source, password_configured, password_source, password_needs_reentry}`),
  fixed hosts, `sandbox_tested_merchant_id_hint` (last four characters).
- `PUT /api/admin/payment-gateways/{gateway}`: `enabled`, `mode`, `charge_percent` (0–100 or null), `customer_pays_charge`,
  `timeout_seconds` (1–60), `sandbox_merchant_id`, `sandbox_password`, `live_merchant_id`,
  `live_password`. `base_url` / `allowed_hosts` / `production_host` are refused. Passwords: omitted = kept, sent = replaced.
  Null in a fallback field = use `.env`. Refusals answer 422 with a `reason`.
- `POST /api/admin/payment-gateways/{gateway}/test-connection`: admin throttle + `gateway-test` limiter.
- `POST /api/admin/payment-gateways/{gateway}/test-connection-live` (Brief F point 17b): the live test — the
  same read-only transaction-status call, against the live host with the live merchant id. Never charges,
  never checks the password, never flips the mode. Same throttle. A pass records `live_test_passed_at` /
  `live_tested_merchant_id` on the row; the detail payload also carries `live_ready` and
  `live_blocked_reason` (`live_credentials_missing` | `live_requires_sandbox_test` | null).

**Going live (Brief F point 17a):** saving live credentials flips the mode to Live in the same save — but
only when the save freshly types the live password (proof of possession in that request) and a sandbox test
has already passed. An ordinary save never flips a gateway live on stored credentials alone. When the flip
is blocked the credentials still save, the mode stays Sandbox, and the panel shows why (see
`live_blocked_reason` above) instead of a bare "Saved." The panel's live-password placeholder reads
"required to go live" only while no live password is stored; once one is stored it reads "re-enter to
change". The flip itself is still the owner's manual step in the panel after deploy — this code only makes
the save behave.

Audit: `payment_gateway.updated` (field names, mode, enabled), `payment_gateway.tested` (mode, result, provider code),
`event.payment_gateways.updated` (event id, added, removed). Never a value.

### PayStation through the panel (worked example)

- Credentials per mode: Merchant ID + Password. Sandbox `https://sandbox.paystation.com.bd`, live `https://api.paystation.com.bd`.
- **Test connection:** `POST https://sandbox.paystation.com.bd/transaction-status`, header `merchantId` = the sandbox
  merchant, field `invoice_number` = `TKBTEST-` + 12 random hex characters (real invoices are `OR-XXXXXXXXXX`, so it can
  never match an order). It asks about a transaction; it cannot start or charge one, and it sends no password. Pass:
  `status_code` 200, or `2001` with a "not found" message and no auth/merchant/token wording. Anything else fails with the
  provider code. So a pass proves **reachability + merchant id only, not the password** (owner decision, option a). The
  password is first exercised by the first sandbox order.
- **Docs re-checked 2026-11-26:** initiate and transaction-status shapes match the driver. PayStation documents no
  grant-token endpoint, no callback or IPN signature, no refund endpoint. `2001` means "invalid token or not found".
- **Operator step before trusting the pass rule:** call the sandbox Transaction Status once with the sandbox merchant id
  and an unknown invoice and look at the message. If it says "Invalid Token." rather than "not found", the test can never
  pass and the rule in `GatewaySettingsService::testPayStation()` must change.

### Slots (`not_configured`)

None of these has a driver class or a registered config block. The admin list shows them with a `note`; saving settings
answers 422 `driver_not_available`, test-connection 422 `test_not_available`, organizers cannot select them, checkout never offers them.

- **SSLCommerz** (developer.sslcommerz.com/doc/v4): `store_id` + `store_passwd`, a separate store per mode. Session API
  `POST /gwprocess/v4/api.php` → `GatewayPageURL`; validation `GET /validator/api/validationserverAPI.php` (`val_id`);
  transaction query `GET /validator/api/merchantTransIDvalidationAPI.php` (`tran_id` or `sessionkey`); refund initiate and
  query on the same endpoint. IPN carries `verify_sign` / `verify_key`, but the page doesn't give the hash rule, so the
  validation API must be the authority. Settlement in BDT; `total_amount` 10.00–500000.00. A future non-charging test:
  transaction query by a synthetic `tran_id`. Missing: the full session-API field list, a reviewed driver, a sandbox store.
- **EPS:** eps.com.bd's gateway page links no API reference; only a sandbox payment-link host (`sandboxpg.eps.com.bd`)
  is public. Third-party SDKs mention merchant id, store id, username, password and a hash key; not used, because they
  are not the provider's docs. Missing: everything.
- **bKash:** developer.bka.sh refused automated reading. Secondary sources point to Tokenized Checkout with a token-grant
  step under `tokenized.sandbox.bka.sh` and a refund endpoint. Missing: confirmation from bKash itself.
- **Nagad:** no public merchant documentation; docs and sandbox are issued on request. Missing: everything.
- **Bangla QR:** Bangladesh Bank's interoperable QR standard. Merchants get it through an acquirer (EPS, PayStation and
  SSLCommerz each sell it). There is no public direct merchant API; most likely it ends up as a method inside one of
  those gateways rather than its own driver.

## Task 28 (OD-035) — guest orders use the same drivers

Guest checkout adds no payment code path. `POST /api/guest/orders` reaches `OrderService::createGuest()`, which runs the same body as `create()`: the driver is chosen by `EventGatewaySelection::driverForCheckout()` (the event's offered gateway, the requested one, or the legacy `PAYMENT_DRIVER` path for `simulated` / `fake`), `initiate()` is called once, and the `payments` row is written in the order's transaction. Callbacks, the server-side status check, amount and currency checks, duplicate handling and refunds do not know or care whether an order has an account.

What a driver sees differently for a guest order:

- `orders.user_id` is NULL. A driver that needs the payer's details must not look up a user. Use `App\Modules\Orders\Services\OrderContact::of($order)`: it returns name, email and phone from the order's buyer columns for a guest, and name and email from the account plus the per-order `contact_phone` (OD-043) otherwise.
- `PayStationGateway` and `FakePayStationGateway` send `cust_name`, `cust_email` and `cust_phone` from that contact — the buyer's own number in both cases (guest `buyer_phone`, account `contact_phone`); there is no fallback number any more, and an order with no phone is refused at initiate (OD-043).

Add to "Tests to write for a new driver": a guest order (`createGuest`) initiates with the buyer's contact and completes through the callback with no `users` row present.

**Fake-driver demo walkthrough for a guest** (same needs as the Task 20 demo: MySQL/MariaDB and a server that handles two requests at once):

1. `PAYMENT_DRIVER=fake`, `php artisan migrate`, a published event with an on-sale ticket type (the Task 20 `tickabo:demo-payment` command creates a `[DEMO]` event, or use the marketplace seeder).
2. Open `/`, press "টিকিট কিনুন" on the event, pick a quantity, enter any name, a mobile number such as `01712345678` and an email, and submit. No sign-in.
3. The page shows the order code, then opens the demo checkout: DEMO banner, the order summary, Pay / Fail / Cancel.
4. Pay → the browser returns to `/api/payments/fake/callback…`, the server asks the fake provider's status API and answers `{"outcome":"paid"}`. The order is `paid`, tickets exist, one email went to the address typed in step 2.
5. Open `/tickets/lookup` (the code is prefilled in the same browser), type the email, and download each ticket's PDF.
6. Fail → `payment_failed`, stock released, no tickets, no email. Cancel → nothing changes; the order expires with its 15-minute hold.
