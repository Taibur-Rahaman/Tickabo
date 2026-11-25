<?php

namespace App\Modules\Tickets\Services;

use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Creates one ticket per entry unit. Two callers, both inside the transaction that marks the order paid:
 * PaymentService after a verified payment success, and OrderService for a zero-total (complimentary,
 * OD-019) order, which has nothing to verify. Idempotent: the (order_item_id, sequence) unique
 * index makes a second issuance for the same slot impossible even if called twice.
 */
final class TicketIssuer
{
    public function __construct(private readonly CredentialService $credentials) {}

    /**
     * @return list<array{ticket: Ticket, credential: string}> newly issued tickets with their raw
     *                                                         credential (in memory only; for the delivery step)
     */
    public function issueForOrder(Order $order): array
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Ticket issuance must run inside the payment transaction.');
        }
        $issued = [];
        /** @var OrderItem $item */
        foreach ($order->items()->orderBy('id')->get() as $item) {
            $existing = Ticket::query()->where('order_item_id', $item->id)->pluck('sequence')->all();
            for ($seq = 1; $seq <= $item->quantity; $seq++) {
                if (in_array($seq, $existing, true)) {
                    continue;
                }
                $ticket = Ticket::create([
                    'event_id' => $order->event_id,
                    'ticket_type_id' => $item->ticket_type_id,
                    'order_id' => $order->id,
                    'order_item_id' => $item->id,
                    'sequence' => $seq,
                    'holder_user_id' => $order->user_id,
                    'status' => Ticket::STATUS_ISSUED,
                    'issued_at' => now(),
                ]);
                $issued[] = ['ticket' => $ticket, 'credential' => $this->credentials->issue($ticket)];
            }
        }

        return $issued;
    }
}
