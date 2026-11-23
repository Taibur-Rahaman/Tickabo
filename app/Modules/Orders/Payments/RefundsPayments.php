<?php

namespace App\Modules\Orders\Payments;

use App\Modules\Orders\Models\Payment;

/**
 * Optional: a driver that declares supportsRefunds() === true must implement this.
 * No v1 driver does: refunds are manual records (A7). The interface exists so a future gateway plugs
 * in without touching RefundService.
 */
interface RefundsPayments
{
    /**
     * Refunds $amountMinor of $payment at the provider. MUST be idempotent on $idempotencyKey: Tickabo may call
     * again with the same key after a timeout, and the provider must not refund twice.
     * Throw RefundFailed if the provider refuses; Tickabo then rolls back and keeps the order paid.
     */
    public function refund(Payment $payment, int $amountMinor, string $reason, string $idempotencyKey): RefundResult;
}
