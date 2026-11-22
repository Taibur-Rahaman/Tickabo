<?php

namespace App\Modules\Orders\Payments;

/** Only constructed by a PaymentGateway after the callback was authenticated server-side. */
final readonly class VerifiedPaymentEvent
{
    public const SUCCEEDED = 'succeeded';
    public const FAILED = 'failed';

    public function __construct(
        public string $provider,
        public string $providerEventId,
        public string $providerPaymentRef,
        public string $status,
        public int $amountMinor,
        public string $currency,
    ) {}
}
