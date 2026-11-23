<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Orders\Payments\InvalidPaymentCallback;
use App\Modules\Orders\Payments\PaymentGatewayManager;
use App\Modules\Orders\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Server-to-server provider callback. Public route, but nothing happens without a valid signature. */
final class PaymentCallbackController
{
    public function __construct(
        private readonly PaymentGatewayManager $gateways,
        private readonly PaymentService $payments,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * POST /api/payments/{driver}/callback (OD-026) and the original /api/payments/simulated/callback.
     * Any REGISTERED driver may receive callbacks, so payments started before a gateway switch still complete.
     */
    public function __invoke(Request $request, ?string $driver = null): JsonResponse
    {
        $name = $driver ?? (string) $request->route('driver', 'simulated');
        if (! $this->gateways->has($name)) {
            $this->audit->record('payment.callback_rejected', 'denied', null, 'payment', null, ['reason' => 'unknown_driver', 'driver' => substr($name, 0, 30)]);

            return response()->json(['message' => 'Not found.'], 404);
        }

        try {
            $event = $this->gateways->driver($name)->verifyCallback($request);
            if ($event->provider !== $name) {
                throw new InvalidPaymentCallback("Driver '{$name}' produced an event for provider '{$event->provider}'.");
            }
        } catch (InvalidPaymentCallback $e) {
            $this->audit->record('payment.callback_rejected', 'denied', null, 'payment', null, ['reason' => $e->getMessage(), 'driver' => $name]);

            return response()->json(['message' => 'Callback rejected.'], 400);
        }

        return response()->json(['outcome' => $this->payments->apply($event)]);
    }
}
