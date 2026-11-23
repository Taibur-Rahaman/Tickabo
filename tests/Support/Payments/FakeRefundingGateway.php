<?php

namespace Tests\Support\Payments;

use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Payments\RefundFailed;
use App\Modules\Orders\Payments\RefundResult;
use App\Modules\Orders\Payments\RefundsPayments;

/** A FakeGateway that can also refund at the "provider", idempotently. */
class FakeRefundingGateway extends FakeGateway implements RefundsPayments
{
    /** idempotency key => provider refund ref */
    public static array $issuedRefunds = [];

    /** every call, including retries: [key, amount] */
    public static array $calls = [];

    public static bool $fail = false;

    public static function reset(): void
    {
        parent::reset();
        static::$issuedRefunds = [];
        static::$calls = [];
        static::$fail = false;
    }

    public function refund(Payment $payment, int $amountMinor, string $reason, string $idempotencyKey): RefundResult
    {
        static::$calls[] = [$idempotencyKey, $amountMinor];
        if (static::$fail) {
            throw new RefundFailed('insufficient merchant balance');
        }

        return new RefundResult(static::$issuedRefunds[$idempotencyKey] ??= 'RF-'.substr(sha1($idempotencyKey), 0, 10));
    }
}
