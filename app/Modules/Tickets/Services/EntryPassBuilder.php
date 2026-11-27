<?php

namespace App\Modules\Tickets\Services;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Tickets\EntryPass\EntryPass;
use App\Modules\Tickets\EntryPass\EntryPassTicket;
use App\Modules\Tickets\Models\Ticket;
use App\Support\Qr\QrPng;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Task 19 (OD-004 / A2): gathers the ticket data that the ticket email and the PDF entry pass both show.
 * One place, so the email, the PDF and the account page cannot drift apart.
 *
 * - The QR of every ticket is QrPng::render(CredentialService::reveal()), exactly what the account page
 *   returns as qr.value and what the Task 10 email embeds. QR construction (A6) is unchanged.
 * - The raw credential exists only in memory here; it goes into the PNG and nowhere else.
 * - Optional lines are filled only from data that exists: the holder's phone only if the account stores one,
 *   the event's terms only if the event carries them, the gate only if the ticket has one assigned.
 * - Task 28 (OD-035): a guest order has no account, so the holder name and phone are the buyer's own
 *   (orders.buyer_name / buyer_phone). Everything else on the pass, the QR included, is built the same way.
 */
final class EntryPassBuilder
{
    public function __construct(private readonly CredentialService $credentials) {}

    /** The whole order's pass: every ticket that can still be used. Null when there is none (unpaid, refunded...). */
    public function forOrder(Order $order): ?EntryPass
    {
        if ($order->status !== Order::STATUS_PAID) {
            return null;
        }
        $tickets = $this->usableTickets($order);

        return $tickets === [] ? null : $this->build($order, $tickets);
    }

    /**
     * Tickets that belong on the pass: status `issued` (a consumed, refunded or cancelled ticket cannot get
     * anyone in, and has no QR on the account page either). Same order as the email.
     *
     * @return list<Ticket>
     */
    public function usableTickets(Order $order): array
    {
        return Ticket::query()->where('order_id', $order->id)->where('status', Ticket::STATUS_ISSUED)
            ->orderBy('order_item_id')->orderBy('sequence')->get()->all();
    }

    /**
     * @param  list<Ticket>  $tickets  tickets of $order, in page order
     *
     * @throws RuntimeException if a ticket has no active credential
     */
    public function build(Order $order, array $tickets): EntryPass
    {
        $event = Event::query()->findOrFail($order->event_id);
        $owner = $order->user_id === null ? null : User::query()->find($order->user_id);
        $guest = $order->user_id === null; // Task 28: no account; the buyer columns name the holder
        $types = TicketType::query()->whereIn('id', array_map(fn (Ticket $t) => $t->ticket_type_id, $tickets))->pluck('name', 'id');
        $tz = $event->timezone ?: config('app.timezone', 'UTC');
        $startsAt = $event->starts_at ? Carbon::parse($event->starts_at)->setTimezone($tz) : null;

        $entries = [];
        foreach ($tickets as $t) {
            $raw = $this->credentials->reveal($t); // same value GET /api/tickets/{code} returns
            if ($raw === null) {
                throw new RuntimeException('Ticket has no active credential.');
            }
            $entries[] = new EntryPassTicket(
                code: (string) $t->public_code,
                ticketType: (string) ($types[$t->ticket_type_id] ?? ''),
                // Tickets carry no assigned gate before they are scanned, and only unscanned (issued) tickets are on
                // the pass, so there is nothing to show today. The slot exists for when gates are pre-assigned.
                gate: null,
                qrPng: QrPng::render($raw),
            );
            unset($raw);
        }

        return new EntryPass(
            orderCode: (string) $order->public_code,
            holderName: (string) ($guest ? $order->buyer_name : ($owner?->name ?? '')),
            holderPhone: $guest ? self::optional($order, 'buyer_phone') : ($owner ? self::optional($owner, 'phone') : null),
            eventTitle: (string) $event->title,
            venue: (string) ($event->venue ?? ''),
            startsAt: $startsAt ? $startsAt->format('l, j F Y, g:i A').' ('.$tz.')' : '',
            terms: self::optional($event, 'terms'),
            tickets: $entries,
        );
    }

    /**
     * A column that does not exist yet (users.phone, events.terms) reads as null. Raw attributes, so strict
     * mode (preventAccessingMissingAttributes) cannot turn a missing column into an exception.
     */
    private static function optional(\Illuminate\Database\Eloquent\Model $model, string $column): ?string
    {
        $value = $model->getAttributes()[$column] ?? null;
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }
}
