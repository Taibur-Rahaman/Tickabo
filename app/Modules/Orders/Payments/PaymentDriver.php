<?php

namespace App\Modules\Orders\Payments;

/**
 * A pluggable payment gateway (OD-026). Extends the unchanged PaymentGateway contract
 * (initiate / verifyCallback / name) with a factory and explicit capabilities, so Orders, Tickets,
 * Validation and Inventory never have to know which gateway is active.
 *
 * How to add a gateway: docs/PAYMENT_GATEWAYS.md.
 */
interface PaymentDriver extends PaymentGateway
{
    /** The browser is sent to a hosted payment page (EPS, SSLCommerz, bKash, Nagad checkout). */
    public const FLOW_REDIRECT = 'redirect';

    /** No browser hop: the server talks to the provider directly. */
    public const FLOW_SERVER_TO_SERVER = 'server-to-server';

    /** v1 only: no real provider; signed callbacks are produced by the operator CLI. */
    public const FLOW_SIMULATED = 'simulated';

    public const FLOWS = [self::FLOW_REDIRECT, self::FLOW_SERVER_TO_SERVER, self::FLOW_SIMULATED];

    /**
     * Builds the driver from its config block, config('tickabo.payments.drivers.<name>').
     * Secrets arrive here from .env via config; a driver must never hard-code or log them.
     *
     * @param  array<string,mixed>  $config
     */
    public static function fromConfig(array $config): static;

    /**
     * True only if the driver can refund money at the provider. It must then also implement RefundsPayments.
     * False: refunds stay organizer/admin manual records (A7). Tickabo updates its own records; the money is
     * returned outside the system.
     */
    public function supportsRefunds(): bool;

    /**
     * True only if verifyCallback() both authenticates the callback (signature/HMAC) AND confirms the payment
     * status with the provider server-to-server before returning a VerifiedPaymentEvent. Tickabo refuses to
     * take payments through, or apply callbacks from, a driver that returns false.
     */
    public function supportsServerVerification(): bool;

    /** One of self::FLOWS. A redirect driver's initiate() must return a redirect URL. */
    public function flow(): string;
}
