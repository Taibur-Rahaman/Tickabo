<?php

namespace App\Modules\Validation\Services;

use RuntimeException;

final class ScopeDenied extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Not allowed to validate at this event/gate with this device.');
    }
}
