<?php

namespace App\Modules\Orders\Http\Controllers\Concerns;

use App\Modules\Inventory\Exceptions\InsufficientInventory;
use App\Modules\Inventory\Exceptions\SaleConditionsChanged;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Payments\GatewaySelectionFailed;
use App\Modules\Orders\Services\ComplimentaryLimitReached;
use App\Modules\Orders\Services\IdempotencyKeyReused;
use App\Modules\Orders\Services\OrderIdempotency;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/**
 * Task 28 (OD-035): the HTTP side of creating an order, shared by POST /api/orders (account) and
 * POST /api/guest/orders (guest) so the two cannot drift: the same line rules, the same Idempotency-Key
 * handling, the same error answers and the same response body. Moved here unchanged from OrderController::store.
 */
trait PlacesOrders
{
    /** @return array<string, list<mixed>> rules for the order lines and the optional gateway choice */
    protected function orderRules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:5'],
            'items.*.ticket_type_id' => ['required', 'uuid', 'distinct'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:'.config('tickabo.orders.max_items_per_order')],
            // Task 27 (OD-034): optional; one of the event's offered gateway keys (GET /api/events/{code}).
            'gateway' => ['sometimes', 'nullable', 'string', 'regex:/^[a-z][a-z0-9_-]{0,29}$/'],
            // Brief N item 5: the browser's draft-lead session token, so the placed order can be
            // linked to (and, once paid, convert) its incomplete-checkout draft. Optional.
            'checkout_session_token' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9_-]{16,128}$/'],
        ];
    }

    /**
     * @param  array{items: list<array{ticket_type_id: string, quantity: int|string}>}  $data  validated with orderRules()
     * @return array<string,int> ticket_type_id => quantity
     */
    protected function orderLines(array $data): array
    {
        $lines = [];
        foreach ($data['items'] as $item) {
            $lines[$item['ticket_type_id']] = (int) $item['quantity'];
        }

        return $lines;
    }

    /**
     * Reads the optional Idempotency-Key, runs $create with it and answers. $create is OrderService::create()
     * or ::createGuest(), already bound to its buyer and lines.
     *
     * @param  Closure(?string $idempotencyKey): Order  $create
     */
    protected function placeOrder(Request $request, Closure $create): JsonResponse
    {
        // Task 18 (OD-033): optional. Absent = exactly the previous behaviour (every request is a new order).
        $key = $request->headers->has(OrderIdempotency::HEADER) ? (string) $request->header(OrderIdempotency::HEADER) : null;
        if ($key !== null && ! OrderIdempotency::isValidKey($key)) {
            $msg = 'The Idempotency-Key header must be 1 to 255 visible ASCII characters.';

            return response()->json(['message' => $msg, 'errors' => ['idempotency_key' => [$msg]]], 422);
        }

        try {
            $order = $create($key);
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

        // Brief N item 5: link this order to its checkout draft (converted there once paid;
        // a free order is already paid, so linkOrder converts it straight away).
        app(\App\Modules\Orders\Services\CheckoutDraftService::class)
            ->linkOrder($request->input('checkout_session_token'), $order);
        $data = $this->presentOrder($order->fresh());
        // OD-019: a zero-total order comes back already paid with "payment": null (no driver, no payment row,
        // nothing to redirect to). Its tickets are listed by GET /api/orders/{code} and GET /api/tickets.
        if ($data['payment']) {
            // OD-026: redirect gateways (EPS, SSLCommerz, ...) send the browser here. Null for simulated.
            $data['payment']['redirect_url'] = $order->paymentRedirectUrl;
        }
        // Brief J: a guest order's browser gets the order's checkout token, its only way to the post-purchase
        // page's direct PDF downloads (POST /api/checkout/orders/{code}/tickets). Derived, so a replay gets the
        // same one. Account orders do not get one: their tickets are in My tickets.
        if ($order->user_id === null) {
            $data['checkout_token'] = \App\Modules\Orders\Services\CheckoutToken::for($order);
            $data['complete_url'] = url('/orders/'.$order->public_code.'/complete');
        }
        // Task 18: a replay gets the original order with the original status code, flagged by a header.
        $headers = $order->idempotentReplay ? ['Idempotent-Replayed' => 'true'] : [];

        return response()->json(['data' => $data], 201, $headers);
    }

    protected function presentOrder(Order $o): array
    {
        $payment = $o->payments()->latest()->first();

        return [
            'public_code' => $o->public_code,
            'status' => $o->status,
            'total_minor' => $o->total_minor,
            'currency' => $o->currency,
            'payment' => $payment ? ['provider' => $payment->provider, 'reference' => $payment->provider_payment_ref, 'status' => $payment->status] : null,
            // Portal QA #10: a short-lived signed PDF link for a paid account order, so the plain
            // anchor on /account downloads (the browser sends no bearer token). Guest orders get
            // null here — their pass comes from the guest signed route, never this one.
            'pdf_url' => ($o->status === Order::STATUS_PAID && $o->user_id !== null)
                ? url(URL::temporarySignedRoute('orders.tickets.pdf.signed', now()->addHours(2), ['code' => $o->public_code], absolute: false))
                : null,
            'created_at' => $o->created_at?->toIso8601String(),
        ];
    }
}
