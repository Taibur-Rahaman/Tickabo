<?php

namespace App\Modules\Events\Services;

use RuntimeException;

/** Internal to GateCodeService: a join was refused inside the transaction (rolled back, then audited). */
final class JoinRefused extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly string $field = 'code', ?string $message = null)
    {
        parent::__construct($message ?? '');
    }
}
