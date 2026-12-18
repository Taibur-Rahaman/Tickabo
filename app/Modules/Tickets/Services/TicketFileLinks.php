<?php

namespace App\Modules\Tickets\Services;

use App\Modules\Events\Models\Event;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Support\Facades\URL;

/**
 * Brief J: an order's tickets with a signed, short-lived link to each ticket's own PDF (download and view)
 * and, for more than one file, to a ZIP of all of them.
 *
 * The links are signed with APP_KEY over path + query + expiry (URL::temporarySignedRoute), so nobody can
 * build one, stretch its expiry or point it at another ticket. They are handed out ONLY by callers that
 * already proved the right to this order:
 *  - the post-purchase page, with the buyer browser's checkout token (CheckoutToken), and
 *  - the admin console (Super Admin / Admin with orders.view, admin portal).
 * The response never carries a QR credential: the PDF behind the link does.
 */
final class TicketFileLinks
{
    public function __construct(private readonly TicketPdfFiles $files) {}

    /** @return array<string, mixed> */
    public function present(Order $order): array
    {
        $event = Event::query()->find($order->event_id);
        $tickets = Ticket::query()->where('order_id', $order->id)->orderBy('order_item_id')->orderBy('sequence')->get();
        $types = TicketType::query()->whereIn('id', $tickets->pluck('ticket_type_id')->unique()->all())->pluck('name', 'id');
        $expires = now()->addMinutes(max(1, (int) config('tickabo.tickets.file_link_ttl_minutes', 60)));
        $paid = $order->status === Order::STATUS_PAID;
        $usable = 0;

        $rows = $tickets->map(function (Ticket $t) use ($types, $expires, $paid, &$usable) {
            $ok = $paid && $t->status === Ticket::STATUS_ISSUED;
            $usable += $ok ? 1 : 0;

            return [
                'public_code' => $t->public_code,
                'ticket_type' => (string) ($types[$t->ticket_type_id] ?? ''),
                'status' => $t->status,
                'pdf_url' => $ok ? self::signed('ticket-files.ticket', $expires, ['code' => $t->public_code]) : null,
                'view_url' => $ok ? self::signed('ticket-files.ticket', $expires, ['code' => $t->public_code, 'inline' => 1]) : null,
            ];
        })->all();

        return [
            'public_code' => $order->public_code,
            'status' => $order->status,
            'total_minor' => (int) $order->total_minor,
            'currency' => $order->currency,
            'admin_complimentary' => (bool) $order->admin_complimentary,
            'event' => $event === null ? null : [
                'public_code' => $event->public_code,
                'title' => $event->title,
                'venue' => $event->venue,
                'timezone' => $event->timezone,
                'starts_at' => $event->starts_at?->toIso8601String(),
            ],
            'tickets' => $rows,
            'zip_url' => $usable > 1 && TicketPdfFiles::canZip() ? self::signed('ticket-files.order-zip', $expires, ['code' => $order->public_code]) : null,
            'links_expire_at' => $usable > 0 ? $expires->toIso8601String() : null,
        ];
    }

    private static function signed(string $route, \DateTimeInterface $expires, array $params): string
    {
        return url(URL::temporarySignedRoute($route, $expires, $params, absolute: false));
    }
}
