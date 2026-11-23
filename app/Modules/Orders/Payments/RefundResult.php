<?php

namespace App\Modules\Orders\Payments;

final readonly class RefundResult
{
    public function __construct(public string $providerRefundRef) {}
}
