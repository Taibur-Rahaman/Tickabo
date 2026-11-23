<?php

namespace App\Modules\Orders\Payments;

use App\Modules\Orders\Models\Order;
use Illuminate\Http\Request;

/**
 * Provider-neutral payment boundary. v1 ships only SimulatedPaymentGateway (owner decision #1).
 * A real provider (suggested later: SSLCommerz) implements this same contract: it must verify the
 * callback signature AND confirm status server-side before returning a VerifiedPaymentEvent.
 */
interface PaymentGateway
{
    public function name(): string;

    /** Starts a payment attempt and returns the provider's payment reference. */
    public function initiate(Order $order): PaymentInitiation;

    /**
     * Authenticates a provider callback. Throws InvalidPaymentCallback on any doubt.
     * Browser redirects never go through here and can never produce a VerifiedPaymentEvent.
     */
    public function verifyCallback(Request $request): VerifiedPaymentEvent;
}
