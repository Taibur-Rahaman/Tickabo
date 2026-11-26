<?php

namespace App\Modules\Orders\Services;

use RuntimeException;

/** Task 18 (OD-033): the customer already holds the most tickets of this complimentary type they may hold. */
final class ComplimentaryLimitReached extends RuntimeException
{
    public function __construct(
        public readonly string $ticketTypeId,
        public readonly string $ticketTypeName,
        public readonly int $limit,
        public readonly int $held,
        public readonly int $requested,
    ) {
        parent::__construct("You can hold at most {$limit} free {$ticketTypeName} ticket(s); you already have {$held}.");
    }
}
