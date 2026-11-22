<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Orders\Models\Order;
use App\Support\PublicCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate as Authz;

/**
 * Where the customer's browser lands after paying. It is READ-ONLY: whatever query parameters a
 * redirect carries ("status=success" etc.) are ignored. Tickets are issued only by the verified
 * server-side callback in PaymentService.
 */
final class PaymentReturnController
{
    public function __invoke(Request $request, string $code): JsonResponse
    {
        abort_unless(PublicCode::isValid('OR', 10, $code), 404);
        $order = Order::query()->where('public_code', $code)->firstOrFail();
        Authz::authorize('view', $order);

        return response()->json(['data' => [
            'public_code' => $order->public_code,
            'status' => $order->status, // pending_payment until the verified callback arrives
        ]]);
    }
}
