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
        'eps' => [                                    // example shape only
            'class' => \App\Modules\Orders\Payments\Drivers\EpsGateway::class,
            'merchant_id' => env('EPS_MERCHANT_ID'),
            'secret' => env('EPS_SECRET'),
            'base_url' => env('EPS_BASE_URL'),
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

`POST /api/payments/{driver}/callback`, rate limited by `throttle:payment-callback`, unauthenticated (the provider calls it). `POST /api/payments/simulated/callback` keeps working unchanged. The route only dispatches to `driver->verifyCallback()`; it never reads payment state from the request itself. A callback whose verified event names a different provider than the URL is rejected.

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
- [ ] `PAYMENT_DRIVER=<name>` set only after all of the above; keep `simulated` configured until in-flight simulated payments are done.
- [ ] Rollback: set `PAYMENT_DRIVER` back. In-flight payments on the new driver still complete through their own callback URL.
