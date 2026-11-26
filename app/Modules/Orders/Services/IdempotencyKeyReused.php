<?php

namespace App\Modules\Orders\Services;

use RuntimeException;

/** Task 18 (OD-033): the same Idempotency-Key was sent with different order lines. Nothing is created or returned. */
final class IdempotencyKeyReused extends RuntimeException
{
    public function __construct(public readonly string $orderId)
    {
        parent::__construct('This Idempotency-Key was already used for a different order request.');
    }
}
