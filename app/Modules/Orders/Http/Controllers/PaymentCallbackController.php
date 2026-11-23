<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Orders\Payments\InvalidPaymentCallback;
use App\Modules\Orders\Payments\PaymentGateway;
use App\Modules\Orders\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Server-to-server provider callback. Public route, but nothing happens without a valid signature. */
final class PaymentCallbackController
{
    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly PaymentService $payments,
        private readonly AuditLogger $audit,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $event = $this->gateway->verifyCallback($request);
        } catch (InvalidPaymentCallback $e) {
            $this->audit->record('payment.callback_rejected', 'denied', null, 'payment', null, ['reason' => $e->getMessage()]);

            return response()->json(['message' => 'Callback rejected.'], 400);
        }

        return response()->json(['outcome' => $this->payments->apply($event)]);
    }
}
