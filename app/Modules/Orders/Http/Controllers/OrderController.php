<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Inventory\Exceptions\InsufficientInventory;
use App\Modules\Inventory\Exceptions\SaleConditionsChanged;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Payments\GatewaySelectionFailed;
use App\Modules\Orders\Services\ComplimentaryLimitReached;
use App\Modules\Orders\Services\IdempotencyKeyReused;
use App\Modules\Orders\Services\OrderIdempotency;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Tickets\Models\Ticket;
use App\Support\PublicCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate as Authz;

final class OrderController
{
    public function __construct(private readonly OrderService $orders) {}

    public function store(Request $request): JsonResponse
    {
        Authz::authorize('create', Order::class);
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:5'],
            'items.*.ticket_type_id' => ['required', 'uuid', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:'.config('tickabo.orders.max_items_per_order')],
            // Task 27 (OD-034): optional; one of the event's offered gateway keys (GET /api/events/{code}).
            'gateway' => ['sometimes', 'nullable', 'string', 'regex:/^[a-z][a-z0-9_-]{0,29}$/'],
        ]);
        $lines = [];
        foreach ($data['items'] as $item) {
            $lines[$item['ticket_type_id']] = (int) $item['quantity'];
        }
        // Task 18 (OD-033): optional. Absent = exactly the previous behaviour (every request is a new order).
        $key = $request->headers->has(OrderIdempotency::HEADER) ? (string) $request->header(OrderIdempotency::HEADER) : null;
        if ($key !== null && ! OrderIdempotency::isValidKey($key)) {
            $msg = 'The Idempotency-Key header must be 1 to 255 visible ASCII characters.';

            return response()->json(['message' => $msg, 'errors' => ['idempotency_key' => [$msg]]], 422);
        }

        try {
            $order = $this->orders->create($request->user(), $lines, $key, $data['gateway'] ?? null);
        } catch (GatewaySelectionFailed $e) {
            return response()->json([
                'message' => $e->getMessage(), 'reason' => $e->reason, 'errors' => ['gateway' => [$e->getMessage()]],
                'offered_gateways' => $e->offered,
            ], 422);
        } catch (IdempotencyKeyReused $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['idempotency_key' => [$e->getMessage()]]], 422);
        } catch (ComplimentaryLimitReached $e) {
            return response()->json([
                'message' => $e->getMessage(), 'errors' => ['items' => [$e->getMessage()]],
                'ticket_type_id' => $e->ticketTypeId, 'limit' => $e->limit, 'held' => $e->held,
            ], 422);
        } catch (InsufficientInventory $e) {
            return response()->json(['message' => 'Not enough tickets available.', 'ticket_type_id' => $e->ticketTypeId, 'available' => $e->available], 409);
        } catch (SaleConditionsChanged $e) {
            return response()->json(['message' => $e->getMessage(), 'ticket_type_id' => $e->ticketTypeId], 409);
        }

        $data = $this->present($order->fresh());
        // OD-019: a zero-total order comes back already paid with "payment": null (no driver, no payment row,
        // nothing to redirect to). Its tickets are listed by GET /api/orders/{code} and GET /api/tickets.
        if ($data['payment']) {
            // OD-026: redirect gateways (EPS, SSLCommerz, ...) send the browser here. Null for simulated.
            $data['payment']['redirect_url'] = $order->paymentRedirectUrl;
        }
        // Task 18: a replay gets the original order with the original status code, flagged by a header.
        $headers = $order->idempotentReplay ? ['Idempotent-Replayed' => 'true'] : [];

        return response()->json(['data' => $data], 201, $headers);
    }

    public function index(Request $request): JsonResponse
    {
        $orders = Order::query()->where('user_id', $request->user()->id)->latest()->limit(100)->get();

        return response()->json(['data' => $orders->map(fn (Order $o) => $this->present($o))]);
    }

    public function show(Request $request, string $code): JsonResponse
    {
        abort_unless(PublicCode::isValid('OR', 10, $code), 404);
        $order = Order::query()->where('public_code', $code)->firstOrFail();
        Authz::authorize('view', $order);

        return response()->json(['data' => $this->present($order) + [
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

        return response()->json(['data' => $this->present($order->fresh())]);
    }

    private function present(Order $o): array
    {
        $payment = $o->payments()->latest()->first();

        return [
            'public_code' => $o->public_code,
            'status' => $o->status,
            'total_minor' => $o->total_minor,
            'currency' => $o->currency,
            'payment' => $payment ? ['provider' => $payment->provider, 'reference' => $payment->provider_payment_ref, 'status' => $payment->status] : null,
            'created_at' => $o->created_at?->toIso8601String(),
        ];
    }
}
