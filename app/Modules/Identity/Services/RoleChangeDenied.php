<?php

namespace App\Modules\Identity\Services;

use RuntimeException;

final class RoleChangeDenied extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('You are not allowed to make this role change.');
    }
}
