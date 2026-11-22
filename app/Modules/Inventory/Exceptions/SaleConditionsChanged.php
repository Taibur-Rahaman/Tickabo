<?php

namespace App\Modules\Inventory\Exceptions;

use RuntimeException;

/** The event or ticket type changed (unpublished, cancelled, deactivated, repriced, sale window) since the customer saw it. */
final class SaleConditionsChanged extends RuntimeException
{
    public function __construct(public readonly string $ticketTypeId)
    {
        parent::__construct('This ticket type is no longer available on the same terms. Please reload and try again.');
    }
}
