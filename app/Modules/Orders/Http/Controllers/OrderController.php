<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Orders\Http\Controllers\Concerns\PlacesOrders;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Tickets\Models\Ticket;
use App\Support\PublicCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate as Authz;

final class OrderController
{
    use PlacesOrders;

    public function __construct(private readonly OrderService $orders) {}

    public function store(Request $request): JsonResponse
    {
        Authz::authorize('create', Order::class);
        $data = $request->validate($this->orderRules());
        $lines = $this->orderLines($data);

        // Task 28: rules, Idempotency-Key handling, error answers and the response body live in PlacesOrders,
        // shared with the guest endpoint. Nothing about this endpoint changed.
        return $this->placeOrder($request, fn (?string $key) => $this->orders->create($request->user(), $lines, $key, $data['gateway'] ?? null));
    }

    public function index(Request $request): JsonResponse
    {
        $orders = Order::query()->where('user_id', $request->user()->id)->latest()->limit(100)->get();

        return response()->json(['data' => $orders->map(fn (Order $o) => $this->presentOrder($o))]);
    }

    public function show(Request $request, string $code): JsonResponse
    {
        abort_unless(PublicCode::isValid('OR', 10, $code), 404);
        $order = Order::query()->where('public_code', $code)->firstOrFail();
        Authz::authorize('view', $order);

        return response()->json(['data' => $this->presentOrder($order) + [
            'items' => $order->items()->get(['ticket_type_id', 'quantity', 'unit_price_minor', 'line_total_minor']),
            // Public ticket codes and status only. Credentials are never returned here.
            'tickets' => Ticket::query()->where('order_id', $order->id)->orderBy('order_item_id')->orderBy('sequence')
                ->get(['public_code', 'status', 'ticket_type_id']),
        ]]);
    }

    /** Task 4: owner cancels while pending_payment. Paid orders: 422 (refunds are organizer/admin only, A7). */
    public function cancel(Request $request, string $code): JsonResponse
    {
        abort_unless(PublicCode::isValid('OR', 10, $code), 404);
        $order = Order::query()->where('public_code', $code)->firstOrFail();
        Authz::authorize('view', $order); // another customer's order => 404

        if (! $this->orders->cancelPending($order, $request->user())) {
            return response()->json(['message' => 'Only an order that is still awaiting payment can be cancelled. Paid orders are refunded by the organizer.'], 422);
        }

        return response()->json(['data' => $this->presentOrder($order->fresh())]);
    }
}
