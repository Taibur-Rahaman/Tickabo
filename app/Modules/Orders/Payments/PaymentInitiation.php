<?php

namespace App\Modules\Orders\Payments;

final readonly class PaymentInitiation
{
    public function __construct(
        public string $providerPaymentRef,
        public ?string $redirectUrl = null,
    ) {}
}
