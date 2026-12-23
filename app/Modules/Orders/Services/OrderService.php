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
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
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
        private readonly ?OrderIdempotency $keys = null, // Task 18; optional for the same reason
        private readonly ?PlatformFeeResolver $fees = null, // Brief F point 16; optional so existing constructions keep working
    ) {}

    /** Statuses in which an order holds, or may still come to hold, its tickets. Used by the complimentary cap. */
    private const HOLDING_STATUSES = [Order::STATUS_PENDING_PAYMENT, Order::STATUS_PAID, Order::STATUS_PAYMENT_REVIEW];

    /**
     * Creates a pending order, reserves inventory and opens a payment attempt — all or nothing.
     * Prices and totals come from the database, never from the request.
     *
     * OD-019: when the total is 0 (every line is a complimentary type) there is nothing to pay. No payment
     * driver is resolved or called and no Payment row is written; the order is paid and its tickets are
     * issued in the same transaction, through the same InventoryService::commit + TicketIssuer path a
     * verified payment uses.
     *
     * Task 27 (OD-034): a paid order uses the gateway the EVENT offers (EventGatewaySelection): $gateway when given
     * (must be offered), the only offered one when there is exactly one, otherwise GatewaySelectionFailed (422)
     * before anything is reserved. PAYMENT_DRIVER is used only on the legacy path (event with no list + a
     * non-catalog driver such as simulated).
     *
     * Task 18 (OD-033):
     *  - With an $idempotencyKey, a repeat from the same customer within the key's TTL returns the original order
     *    (marked $order->idempotentReplay) and creates, reserves and issues nothing. A failed attempt (sold out,
     *    refused) rolls its key back, so the key can be retried. The same key with different lines throws
     *    IdempotencyKeyReused.
     *  - A customer may hold at most `max_per_order` tickets of one complimentary type across all their orders.
     *    Paid types are not capped by this rule.
     *  - Concurrency: an order with a key or a complimentary line first takes FOR UPDATE on the customer's row in
     *    order_customer_locks (a mutex table nothing else touches), so that customer's keyed/complimentary orders
     *    run one at a time. A duplicate waits, then finds the committed key and replays. Exclusive locks queue
     *    instead of deadlocking (unlike waiters on a unique index), and orders of other customers never wait.
     *    Lock order: order_customer_locks -> ticket_types -> ..., and no other code locks order_customer_locks.
     *
     * @param  array<string,int>  $lines  ticket_type_id => quantity
     * @param  ?string  $phone  OD-043: the account buyer's per-order phone, already normalized (BdMobile).
     *                         Null only for non-HTTP callers (e.g. the demo command passes its own);
     *                         the account endpoint requires it, and the payment drivers refuse to
     *                         initiate an order without one.
     *
     * @throws ComplimentaryLimitReached|GatewaySelectionFailed|IdempotencyKeyReused
     */
    public function create(User $customer, array $lines, ?string $idempotencyKey = null, ?string $gateway = null, ?string $phone = null): Order
    {
        return $this->place(OrderBuyer::account($customer, $phone), $lines, $idempotencyKey, $gateway);
    }

    /**
     * Task 28 (OD-035): the same order for a buyer WITHOUT an account. It runs the body below, i.e. the same
     * pricing, reservation, payment initiation, zero-total issuance and expiry as create(); only the buyer differs:
     *  - the order has user_id NULL and the buyer contact columns set. No users row is created, here or later.
     *  - an Idempotency-Key is scoped per buyer email per event (create(): per customer), same TTL and rules.
     *  - the complimentary cap is counted per buyer email, over guest orders only.
     *  - an event that is already over is refused (Event::isOver()); create() keeps its previous rules untouched.
     *
     * @param  array{name: string, email: string, phone: string}  $buyer  validated; phone normalized (BdMobile)
     * @param  array<string,int>  $lines  ticket_type_id => quantity
     *
     * @throws ComplimentaryLimitReached|GatewaySelectionFailed|IdempotencyKeyReused
     */
    public function createGuest(array $buyer, array $lines, ?string $idempotencyKey = null, ?string $gateway = null): Order
    {
        return $this->place(OrderBuyer::guest($buyer['name'], $buyer['email'], $buyer['phone']), $lines, $idempotencyKey, $gateway);
    }

    /**
     * The one order path, shared by create() (account) and createGuest() (guest). Everything documented on
     * create() happens here; $buyer says whose order it is.
     *
     * @param  array<string,int>  $lines
     */
    private function place(OrderBuyer $buyer, array $lines, ?string $idempotencyKey, ?string $gateway): Order
    {
        $keys = $this->keys ?? app(OrderIdempotency::class);
        $key = null;
        $scope = $buyer->isGuest() ? null : $buyer->keyScope(); // a guest scope needs the event, resolved below
        if ($idempotencyKey !== null) {
            $key = ['hash' => OrderIdempotency::hashKey($idempotencyKey), 'request' => OrderIdempotency::requestHash($lines)];
            // Checked before any sale rule: a replay returns the original order even if the type has since sold out.
            if ($scope && ($row = $keys->find($scope, $key['hash']))) {
                return $this->replay($row, $buyer, $key);
            }
        }

        $types = TicketType::query()->whereIn('id', array_keys($lines))->get()->keyBy('id');
        if ($types->count() !== count($lines)) {
            throw ValidationException::withMessages(['items' => 'Unknown ticket type.']);
        }
        $eventIds = $types->pluck('event_id')->unique();
        if ($eventIds->count() !== 1) {
            throw ValidationException::withMessages(['items' => 'All items must belong to the same event.']);
        }
        $event = Event::query()->findOrFail($eventIds->first());
        if ($buyer->isGuest()) {
            // Task 28: guest keys are per buyer email per event. Same rule as above: the replay comes before any
            // sale rule, so a repeated key gets its original order back even after the event sold out or closed.
            $scope = $buyer->keyScope($event->id);
            if ($key && ($row = $keys->find($scope, $key['hash']))) {
                return $this->replay($row, $buyer, $key);
            }
        }
        if (! $event->isPublished()) {
            throw ValidationException::withMessages(['items' => 'Event is not on sale.']);
        }
        if ($buyer->isGuest() && $event->isOver()) {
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
        // Resolved per order (not per service instance), so a settings or PAYMENT_DRIVER change applies to the next
        // order and a misconfigured driver fails here, loudly, before anything is reserved or written.
        // A zero-total order never touches the payment module.
        $requestedGateway = $gateway;
        $gateway = $free ? null : app(EventGatewaySelection::class)->driverForCheckout($event, $requestedGateway);
        $issuedIds = [];
        $serialize = $key !== null || $types->contains(fn ($t) => $t->is_complimentary);
        if ($serialize) {
            // Autocommitted, outside the order transaction: create the customer's mutex row once.
            // Task 28: a guest's row lives in order_guest_locks, keyed by a hash of the buyer email.
            [$lockTable, $lockColumn, $lockKey] = $buyer->lock();
            DB::table($lockTable)->insertOrIgnore([$lockColumn => $lockKey, 'created_at' => now()]);
        }

        try {
            $order = DB::transaction(function () use ($buyer, $scope, $event, $lines, $types, $total, $currency, $gateway, $free, $keys, $key, $serialize, &$issuedIds) {
                $issuedIds = []; // reset on a deadlock retry: the rolled-back attempt issued nothing
                $keyId = null;
                if ($serialize) {
                    // Task 18: FIRST statement, a locking read (it takes no snapshot). Everything below that reads
                    // without a lock therefore sees every order of this customer committed before we got the lock.
                    [$lockTable, $lockColumn, $lockKey] = $buyer->lock();
                    DB::table($lockTable)->where($lockColumn, $lockKey)->lockForUpdate()->value($lockColumn);
                }
                if ($key) {
                    $row = $keys->current($scope, $key['hash']);
                    if ($row && $row->order_id && Carbon::parse($row->expires_at)->isFuture()) {
                        return $row; // a duplicate committed while we waited: nothing written, answered as a replay
                    }
                    if ($row) {
                        $keys->delete($row->id); // expired: the key may create a new order
                    }
                    $keyId = $keys->claim($scope, $key['hash'], $key['request']);
                }
                $this->enforceComplimentaryCap($buyer, $lines, $types);
                // Brief F point 16: snapshot the platform fee at placement (OD-029, through the resolver). A
                // later discount change never rewrites what this order already owes the platform.
                $feeMinor = ($this->fees ?? app(PlatformFeeResolver::class))->feeFor($event, $total);
                $order = Order::create($buyer->orderColumns() + [
                    'event_id' => $event->id,
                    'status' => Order::STATUS_PENDING_PAYMENT,
                    'currency' => $currency,
                    'total_minor' => $total,
                    'platform_fee_minor' => $feeMinor,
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
                    // Brief N item 5: a completed (paid) order converts its matching checkout drafts.
                    app(CheckoutDraftService::class)->markConvertedForOrder($order);
                    // Task 10: emailed after commit (a deadlock retry discards this attempt's callback). Never throws.
                    ($this->delivery ?? app(TicketEmailDelivery::class))->afterIssuance($order->id);
                    if ($keyId) {
                        $keys->attach($keyId, $order->id, null);
                    }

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
                if ($keyId) {
                    $keys->attach($keyId, $order->id, $order->paymentRedirectUrl);
                }

                return $order;
            }, attempts: 3); // retried automatically if the database reports a deadlock
        } catch (UniqueConstraintViolationException $e) {
            // Belt and braces: the customer lock means this should not happen, but if a duplicate key ever wins
            // the insert race anyway, answer with its order rather than an error.
            if ($key && ($row = $keys->find($scope, $key['hash']))) {
                return $this->replay($row, $buyer, $key);
            }
            throw $e;
        } catch (ComplimentaryLimitReached $e) {
            // Recorded outside the rolled-back transaction, on the ticket type, so the organizer's history shows it.
            $this->audit->record('order.complimentary_limit_reached', 'denied', $buyer->userId, 'ticket_type', $e->ticketTypeId, [
                'event_id' => $event->id, 'limit' => $e->limit, 'held' => $e->held, 'requested' => $e->requested,
            ] + ($key ? ['idempotency_key' => OrderIdempotency::fingerprint($key['hash'])] : []) + $buyer->auditMeta());
            throw $e;
        }

        if (! $order instanceof Order) {
            return $this->replay($order, $buyer, $key);
        }

        // Task 28: a guest order has no actor (no account exists); it is marked guest. Never the contact details.
        $this->audit->record('order.created', 'success', $buyer->userId, 'order', $order->id,
            ['total_minor' => $total, 'event_id' => $event->id] + ($free ? ['complimentary' => true] : [])
            + ($key ? ['idempotency_key' => OrderIdempotency::fingerprint($key['hash'])] : []) + $buyer->auditMeta());
        if ($free) {
            $this->audit->record('tickets.issued', 'success', $buyer->userId, 'order', $order->id, [
                'ticket_ids' => $issuedIds, 'complimentary' => true, 'payment' => 'none',
            ] + $buyer->auditMeta());
        }

        return $order;
    }

    /**
     * Task 18. Answers a repeated key with the order it created. $row is a live order_idempotency_keys row of
     * this customer (Task 28: or of this guest buyer email + event).
     *
     * @param  array{hash:string, request:string}  $key
     *
     * @throws IdempotencyKeyReused
     */
    private function replay(object $row, OrderBuyer $buyer, array $key): Order
    {
        // Scoped to the customer as well as the key row: never hand out another customer's order.
        $order = $buyer->scopeOrders(Order::query()->whereKey($row->order_id))->firstOrFail();
        $fingerprint = OrderIdempotency::fingerprint($key['hash']);
        if (! hash_equals($row->request_hash, $key['request'])) {
            $this->audit->record('order.idempotency_key_reused', 'denied', $buyer->userId, 'order', $order->id, ['idempotency_key' => $fingerprint] + $buyer->auditMeta());
            throw new IdempotencyKeyReused($order->id);
        }
        $order->paymentRedirectUrl = $row->payment_redirect_url;
        $order->idempotentReplay = true;
        $this->audit->record('order.replayed', 'info', $buyer->userId, 'order', $order->id, [
            'idempotency_key' => $fingerprint, 'event_id' => $order->event_id, 'status' => $order->status,
        ] + $buyer->auditMeta());

        return $order;
    }

    /**
     * Task 18 (OD-033). A customer may hold at most `max_per_order` tickets of one complimentary type, summed over
     * their orders that hold or may still hold tickets (pending_payment, paid, payment_review). Expired, cancelled,
     * failed and refunded orders do not count.
     *
     * Race safety: the caller holds FOR UPDATE on the customer's order_customer_locks row, taken as the
     * transaction's first statement, so this customer's complimentary orders are serialized and, on InnoDB
     * (REPEATABLE READ), this transaction's snapshot is taken after that lock was granted. The count therefore sees
     * every order of theirs committed before us. Other customers are not affected. Known edge, accepted: a late
     * payment that revives an EXPIRED mixed order (free + paid lines) is not serialized by this lock, so in that
     * rare case the customer can end up over the cap by that order's free quantity.
     * `max_per_order` and the price come from the pre-transaction read; a type repriced in flight is refused by
     * reserve() as SaleConditionsChanged.
     *
     * Task 28 (OD-035): for a guest the same cap is counted per buyer email, over guest orders only, under the
     * guest's own mutex row (order_guest_locks). An account and a guest order never count towards each other,
     * even with the same email; a different email is a different buyer, exactly as a second account would be.
     *
     * @param  array<string,int>  $lines
     */
    private function enforceComplimentaryCap(OrderBuyer $buyer, array $lines, $types): void
    {
        foreach ($lines as $id => $qty) {
            $type = $types[$id];
            if (! $type->is_complimentary) {
                continue;
            }
            $held = (int) $buyer->scopeOrders(DB::table('order_items as oi')->join('orders as o', 'o.id', '=', 'oi.order_id'), 'o')
                ->where('oi.ticket_type_id', $id)
                ->whereIn('o.status', self::HOLDING_STATUSES)
                ->sum('oi.quantity');
            if ($held + $qty > $type->max_per_order) {
                throw new ComplimentaryLimitReached($type->id, $type->name, $type->max_per_order, $held, $qty);
            }
        }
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
