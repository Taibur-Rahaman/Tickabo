<?php

namespace App\Modules\Orders\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Inventory\Services\InventoryService;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Payments\PaymentDriver;
use App\Modules\Orders\Payments\PaymentGatewayManager;
use App\Modules\Tickets\Services\TicketEmailDelivery;
use App\Modules\Tickets\Services\TicketIssuer;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class OrderService
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly PaymentGatewayManager $gateways,
        private readonly AuditLogger $audit,
        private readonly TicketIssuer $issuer,
        private readonly ?TicketEmailDelivery $delivery = null, // Task 10; optional so existing constructions keep working
    ) {}

    /**
     * Creates a pending order, reserves inventory and opens a payment attempt — all or nothing.
     * Prices and totals come from the database, never from the request.
     *
     * OD-019: when the total is 0 (every line is a complimentary type) there is nothing to pay. No payment
     * driver is resolved or called and no Payment row is written; the order is paid and its tickets are
     * issued in the same transaction, through the same InventoryService::commit + TicketIssuer path a
     * verified payment uses.
     *
     * @param  array<string,int>  $lines  ticket_type_id => quantity
     */
    public function create(User $customer, array $lines): Order
    {
        $types = TicketType::query()->whereIn('id', array_keys($lines))->get()->keyBy('id');
        if ($types->count() !== count($lines)) {
            throw ValidationException::withMessages(['items' => 'Unknown ticket type.']);
        }
        $eventIds = $types->pluck('event_id')->unique();
        if ($eventIds->count() !== 1) {
            throw ValidationException::withMessages(['items' => 'All items must belong to the same event.']);
        }
        $event = Event::query()->findOrFail($eventIds->first());
        if (! $event->isPublished()) {
            throw ValidationException::withMessages(['items' => 'Event is not on sale.']);
        }
        $currency = config('tickabo.currency');
        $total = 0;
        foreach ($lines as $id => $qty) {
            $t = $types[$id];
            if (! $t->isOnSale() || $t->currency !== $currency) {
                throw ValidationException::withMessages(['items' => "Ticket type {$t->name} is not on sale."]);
            }
            if ($qty > $t->max_per_order) {
                throw ValidationException::withMessages(['items' => "Maximum {$t->max_per_order} per order for {$t->name}."]);
            }
            $total += $t->price_minor * $qty; // integer arithmetic only
        }
        $free = $total === 0;
        // Resolved per order (not per service instance), so a PAYMENT_DRIVER change applies to the next order
        // and a misconfigured driver fails here, loudly, before anything is reserved or written.
        // A zero-total order never touches the payment module.
        $gateway = $free ? null : $this->gateways->active();
        $issuedIds = [];

        $order = DB::transaction(function () use ($customer, $event, $lines, $types, $total, $currency, $gateway, $free, &$issuedIds) {
            $issuedIds = []; // reset on a deadlock retry: the rolled-back attempt issued nothing
            $order = Order::create([
                'user_id' => $customer->id,
                'event_id' => $event->id,
                'status' => Order::STATUS_PENDING_PAYMENT,
                'currency' => $currency,
                'total_minor' => $total,
            ]);
            // Take the inventory row locks FIRST. Inserting order_items earlier would take a shared FK
            // lock on ticket_types and deadlock against competing buyers' FOR UPDATE.
            $this->inventory->reserve($order->id, $lines, now()->addMinutes(config('tickabo.orders.reservation_ttl_minutes')),
                $types->mapWithKeys(fn ($t) => [$t->id => $t->price_minor])->all());
            foreach ($lines as $id => $qty) {
                OrderItem::create([
                    'order_id' => $order->id,
                    'ticket_type_id' => $id,
                    'quantity' => $qty,
                    'unit_price_minor' => $types[$id]->price_minor,
                    'line_total_minor' => $types[$id]->price_minor * $qty,
                ]);
            }

            if ($free) {
                // Same issuance path as a verified payment. Idempotent per order: commit() skips converted
                // reservations and TicketIssuer skips existing (order_item_id, sequence) slots.
                $this->inventory->commit($order->id);
                $issuedIds = array_map(fn ($i) => $i['ticket']->id, $this->issuer->issueForOrder($order));
                $order->forceFill(['status' => Order::STATUS_PAID, 'paid_at' => now()])->save();
                // Task 10: emailed after commit (a deadlock retry discards this attempt's callback). Never throws.
                ($this->delivery ?? app(TicketEmailDelivery::class))->afterIssuance($order->id);

                return $order;
            }

            $init = $gateway->initiate($order);
            $provider = $gateway->name();
            if ($provider === '' || $init->providerPaymentRef === '') {
                throw new \LogicException('Payment driver returned an empty provider name or payment reference.');
            }
            if ($gateway instanceof PaymentDriver && $gateway->flow() === PaymentDriver::FLOW_REDIRECT && ! $init->redirectUrl) {
                throw new \LogicException("Redirect payment driver '{$provider}' returned no redirect URL.");
            }
            // Transient (not stored): where to send the browser for redirect gateways. Null for simulated.
            $order->paymentRedirectUrl = $init->redirectUrl;
            Payment::create([
                'order_id' => $order->id,
                'provider' => $provider,
                'provider_payment_ref' => $init->providerPaymentRef,
                'amount_minor' => $total,
                'currency' => $currency,
                'status' => Payment::STATUS_PENDING,
            ]);

            return $order;
        }, attempts: 3); // retried automatically if the database reports a deadlock

        $this->audit->record('order.created', 'success', $customer->id, 'order', $order->id,
            ['total_minor' => $total, 'event_id' => $event->id] + ($free ? ['complimentary' => true] : []));
        if ($free) {
            $this->audit->record('tickets.issued', 'success', $customer->id, 'order', $order->id, [
                'ticket_ids' => $issuedIds, 'complimentary' => true, 'payment' => 'none',
            ]);
        }

        return $order;
    }

    /**
     * Task 4. Customer cancels their own order while it is still pending_payment. Uses the same release path
     * as expiry. A payment callback that arrives later finds the order cancelled and goes to payment_review
     * (existing PaymentService behaviour), so no ticket is issued for a cancelled order.
     *
     * @return bool false if the order is no longer pending_payment
     */
    public function cancelPending(Order $order, User $customer): bool
    {
        $done = DB::transaction(function () use ($order) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($locked->status !== Order::STATUS_PENDING_PAYMENT) {
                return false;
            }
            $this->inventory->release($locked->id);
            $locked->forceFill(['status' => Order::STATUS_CANCELLED])->save();

            return true;
        }, attempts: 3);

        if ($done) {
            $this->audit->record('order.cancelled', 'success', $customer->id, 'order', $order->id);
        }

        return $done;
    }

    /** Releases inventory for unpaid orders whose reservation window has passed. Run by the scheduler. */
    public function expireStale(int $limit = 200): int
    {
        $orderIds = DB::table('inventory_reservations')
            ->where('status', 'active')->where('expires_at', '<', now())
            ->distinct()->limit($limit)->pluck('order_id');

        $expired = 0;
        foreach ($orderIds as $orderId) {
            DB::transaction(function () use ($orderId, &$expired) {
                $order = Order::query()->lockForUpdate()->find($orderId);
                if (! $order || $order->status !== Order::STATUS_PENDING_PAYMENT) {
                    return;
                }
                $this->inventory->release($order->id);
                $order->forceFill(['status' => Order::STATUS_EXPIRED])->save();
                $this->audit->record('order.expired', 'success', null, 'order', $order->id);
                $expired++;
            });
        }

        return $expired;
    }
}
