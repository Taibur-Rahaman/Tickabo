<?php

namespace App\Modules\Orders\Payments;

use RuntimeException;

/**
 * Task 27 (OD-034): checkout could not pick a gateway for this event (none offered, the requested one is not
 * offered, or several are offered and none was chosen). Thrown before anything is reserved or written; the API
 * answers 422 with the reason and the offered gateway keys.
 */
final class GatewaySelectionFailed extends RuntimeException
{
    public const NONE_OFFERED = 'no_gateway_for_event';

    public const NOT_OFFERED = 'gateway_not_offered';

    public const CHOICE_REQUIRED = 'gateway_required';

    /** @param  list<string>  $offered */
    public function __construct(public readonly string $reason, public readonly array $offered, string $message)
    {
        parent::__construct($message);
    }
}
