<?php

namespace App\Modules\Inventory\Exceptions;

use RuntimeException;

final class InsufficientInventory extends RuntimeException
{
    public function __construct(public readonly string $ticketTypeId, public readonly int $requested, public readonly int $available)
    {
        parent::__construct('Not enough tickets available.');
    }
}
