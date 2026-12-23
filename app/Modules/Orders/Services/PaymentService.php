<?php

namespace App\Modules\Orders\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Inventory\Exceptions\InsufficientInventory;
use App\Modules\Inventory\Services\InventoryService;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Payments\InvalidPaymentDriver;
use App\Modules\Orders\Payments\PaymentGatewayManager;
use App\Modules\Orders\Payments\UnknownPaymentDriver;
use App\Modules\Orders\Payments\VerifiedPaymentEvent;
use App\Modules\Tickets\Services\TicketEmailDelivery;
use App\Modules\Tickets\Services\TicketIssuer;
use Illuminate\Support\Facades\DB;

/**
 * Applies VERIFIED payment events. This is the only path that marks an order WITH MONEY DUE paid and
 * the only caller of TicketIssuer for such orders (zero-total complimentary orders, OD-019, are paid and
 * issued by OrderService::create because there is nothing to verify). It accepts a VerifiedPaymentEvent, which only a PaymentGateway can
 * produce after authenticating the callback — a browser redirect cannot reach this code.
 *
 * Idempotent: duplicate or replayed callbacks are recognised under a row lock and change nothing.
 */
final class PaymentService
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly TicketIssuer $issuer,
        private readonly AuditLogger $audit,
        private readonly PaymentGatewayManager $gateways,
        private readonly ?TicketEmailDelivery $delivery = null, // Task 10; optional so existing constructions keep working
    ) {}

    /** @return string outcome: paid | failed | duplicate | ignored | review */
    public function apply(VerifiedPaymentEvent $e): string
    {
        // OD-026: only a registered driver that confirms payments server-side may move an order to paid.
        try {
            $driver = $this->gateways->driver($e->provider);
        } catch (UnknownPaymentDriver|InvalidPaymentDriver $ex) {
            $driver = null;
        }
        if (! $driver || ! $driver->supportsServerVerification()) {
            $this->audit->record('payment.callback_unverifiable', 'denied', null, 'payment', null, [
                'provider' => substr($e->provider, 0, 30), 'provider_event_id' => $e->providerEventId,
                'reason' => $driver ? 'driver_cannot_verify_server_side' : 'driver_not_registered',
            ]);

            return 'ignored';
        }

        return DB::transaction(function () use ($e) {
            $payment = Payment::query()
                ->where('provider', $e->provider)
                ->where('provider_payment_ref', $e->providerPaymentRef)
                ->lockForUpdate()
                ->first();

            if (! $payment) {
                $this->audit->record('payment.callback_unknown_ref', 'failure', null, 'payment', null, ['provider' => $e->provider, 'provider_event_id' => $e->providerEventId]);

                return 'ignored';
            }

            if ($payment->status === Payment::STATUS_SUCCEEDED) {
                $this->audit->record('payment.callback_duplicate', 'info', null, 'payment', $payment->id, ['provider_event_id' => $e->providerEventId]);

                return 'duplicate';
            }
            if ($payment->status === Payment::STATUS_FAILED) {
                $this->audit->record('payment.callback_after_terminal', 'info', null, 'payment', $payment->id, ['provider_event_id' => $e->providerEventId, 'status' => $e->status]);

                return 'ignored';
            }

            $order = Order::query()->lockForUpdate()->findOrFail($payment->order_id);

            // Never trust the amount in the callback over our own record.
            if ($e->amountMinor !== $payment->amount_minor || $e->currency !== $payment->currency) {
                $order->forceFill(['status' => Order::STATUS_PAYMENT_REVIEW])->save();
                $this->audit->record('payment.amount_mismatch', 'failure', null, 'payment', $payment->id, [
                    'expected_minor' => $payment->amount_minor, 'received_minor' => $e->amountMinor, 'provider_event_id' => $e->providerEventId,
                ]);

                return 'review';
            }

            if ($e->status === VerifiedPaymentEvent::FAILED) {
                $payment->forceFill(['status' => Payment::STATUS_FAILED, 'verified_at' => now(), 'last_provider_event_id' => $e->providerEventId])->save();
                if ($order->status === Order::STATUS_PENDING_PAYMENT) {
                    $this->inventory->release($order->id);
                    $order->forceFill(['status' => Order::STATUS_PAYMENT_FAILED])->save();
                }
                $this->audit->record('payment.failed', 'success', null, 'payment', $payment->id, ['order_id' => $order->id]);

                return 'failed';
            }

            // Verified success.
            $payment->forceFill(['status' => Payment::STATUS_SUCCEEDED, 'verified_at' => now(), 'last_provider_event_id' => $e->providerEventId])->save();
            $succeededMeta = ['order_id' => $order->id, 'amount_minor' => $payment->amount_minor];
            if ($e->confirmedAmountMinor !== null && $e->confirmedAmountMinor !== $payment->amount_minor) {
                // What the customer actually paid the provider (order + gateway charge when the
                // customer bears it); the order itself is settled for amount_minor. Combine fix:
                // the audit row below is no longer retained (Brief F point 21 drops payment rows
                // from the Activity log), so the confirmed total now also lives on the payment row.
                $succeededMeta['confirmed_minor'] = $e->confirmedAmountMinor;
                $payment->forceFill(['confirmed_amount_minor' => $e->confirmedAmountMinor])->save();
            }
            $this->audit->record('payment.succeeded', 'success', null, 'payment', $payment->id, $succeededMeta);

            if (! in_array($order->status, [Order::STATUS_PENDING_PAYMENT, Order::STATUS_EXPIRED], true)) {
                $this->audit->record('order.unexpected_state_on_payment', 'failure', null, 'order', $order->id, ['status' => $order->status]);

                return 'review';
            }

            try {
                $issued = DB::transaction(function () use ($order) { // savepoint
                    $this->inventory->commit($order->id);

                    return $this->issuer->issueForOrder($order);
                });
            } catch (InsufficientInventory) {
                // Paid after the hold expired and stock is gone: money taken, no ticket. Needs staff action (refund policy OD-018).
                $order->forceFill(['status' => Order::STATUS_PAYMENT_REVIEW])->save();
                $this->audit->record('order.paid_but_sold_out', 'failure', null, 'order', $order->id);

                return 'review';
            }

            $order->forceFill(['status' => Order::STATUS_PAID, 'paid_at' => now()])->save();
            // Brief N item 5: payment completed — matching incomplete-checkout drafts convert.
            app(CheckoutDraftService::class)->markConvertedForOrder($order);
            $this->audit->record('tickets.issued', 'success', null, 'order', $order->id, [
                'ticket_ids' => array_map(fn ($i) => $i['ticket']->id, $issued),
            ]);
            // Raw credentials in $issued are intentionally dropped here. Task 10: the email is sent only after
            // this transaction commits, re-deriving each QR through CredentialService. It never throws, so a
            // mail failure cannot undo the payment or the tickets.
            ($this->delivery ?? app(TicketEmailDelivery::class))->afterIssuance($order->id);

            return 'paid';
        });
    }
}
