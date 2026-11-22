<?php

namespace App\Modules\Orders\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Organizer/Admin refund (A7). No self-serve. v1 payments are simulated, so no money moves; the payment
 * row is marked refunded for reporting.
 *
 * In one transaction (lock order: order -> tickets -> ticket_types, same direction as the payment path):
 *  - only a PAID order can be refunded (a refunded order cannot be refunded again);
 *  - every ticket on it becomes refunded and its active QR credential is revoked, so it fails online
 *    validation (status) and offline sync (status), and can never be rotated or re-issued;
 *  - sold counts are released for tickets NOT yet used at the gate. A consumed ticket is refunded too,
 *    but its unit stays counted: that person is inside the venue, so reselling the seat would overfill it.
 */
final class RefundService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @return array{tickets_refunded: int, units_released: int} */
    public function refund(Order $order, User $actor, string $reason): array
    {
        $result = DB::transaction(function () use ($order) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($locked->status !== Order::STATUS_PAID) {
                throw ValidationException::withMessages(['order' => $locked->status === Order::STATUS_REFUNDED
                    ? 'This order has already been refunded.'
                    : 'Only a paid order can be refunded.']);
            }

            $tickets = Ticket::query()->where('order_id', $locked->id)->orderBy('id')->lockForUpdate()->get();
            $release = [];
            $consumed = 0;
            foreach ($tickets as $t) {
                if ($t->status === Ticket::STATUS_CONSUMED) {
                    $consumed++;
                } elseif ($t->status === Ticket::STATUS_ISSUED) {
                    $release[$t->ticket_type_id] = ($release[$t->ticket_type_id] ?? 0) + 1;
                }
            }

            $now = now();
            DB::table('tickets')->where('order_id', $locked->id)
                ->whereIn('status', [Ticket::STATUS_ISSUED, Ticket::STATUS_CONSUMED])
                ->update(['status' => Ticket::STATUS_REFUNDED, 'updated_at' => $now]);
            DB::table('ticket_credentials')->whereIn('ticket_id', $tickets->pluck('id'))->where('status', 'active')
                ->update(['status' => 'revoked', 'active_ticket_id' => null, 'revoked_at' => $now, 'updated_at' => $now]);

            ksort($release, SORT_STRING);
            foreach ($release as $typeId => $qty) {
                DB::table('ticket_types')->where('id', $typeId)->where('sold_quantity', '>=', $qty)
                    ->update(['sold_quantity' => DB::raw('sold_quantity - '.(int) $qty), 'updated_at' => $now]);
            }

            Payment::query()->where('order_id', $locked->id)->where('status', Payment::STATUS_SUCCEEDED)
                ->update(['status' => Payment::STATUS_REFUNDED]);
            $locked->forceFill(['status' => Order::STATUS_REFUNDED])->save();

            return [
                'tickets_refunded' => $tickets->whereIn('status', [Ticket::STATUS_ISSUED, Ticket::STATUS_CONSUMED])->count(),
                'units_released' => array_sum($release),
                'consumed_kept_counted' => $consumed,
                'ticket_codes' => $tickets->pluck('public_code')->all(),
            ];
        }, attempts: 3);

        $this->audit->record('order.refunded', 'success', $actor->id, 'order', $order->id, [
            'reason' => $reason, 'amount_minor' => $order->total_minor, 'currency' => $order->currency,
        ] + $result);

        return ['tickets_refunded' => $result['tickets_refunded'], 'units_released' => $result['units_released']];
    }
}
