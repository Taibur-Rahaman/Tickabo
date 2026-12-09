<?php

namespace App\Modules\Orders\Payments;

/** Only constructed by a PaymentGateway after the callback was authenticated server-side. */
final readonly class VerifiedPaymentEvent
{
    public const SUCCEEDED = 'succeeded';
    public const FAILED = 'failed';

    /**
     * @param amountMinor the amount credited to the order — always the stored payment row's
     *                    amount, which PaymentService checks the event against.
     * @param confirmedAmountMinor what the provider actually charged the customer, when it
     *                    differs from the order amount (PayStation with customer-pays-charge:
     *                    order total + gateway charge). Recorded in the audit trail only; it
     *                    never changes what the order is settled for.
     */
    public function __construct(
        public string $provider,
        public string $providerEventId,
        public string $providerPaymentRef,
        public string $status,
        public int $amountMinor,
        public string $currency,
        public ?int $confirmedAmountMinor = null,
    ) {}
}
