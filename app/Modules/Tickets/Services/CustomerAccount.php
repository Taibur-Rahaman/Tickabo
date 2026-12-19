<?php

namespace App\Modules\Tickets\Services;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Services\TicketTypeGateService;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\ProfilePresenter;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Payments\GatewaySettings;
use App\Modules\Tickets\Models\Ticket;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/**
 * Phase 5 / Brief C: what the signed-in customer sees of their own account — the read-only profile, My Tickets and
 * Order History on /account, and the profile menu in the home page header.
 *
 * Ownership is absolute: every query is scoped to the customer's own user id (orders.user_id, tickets.holder_user_id),
 * never to an email address. That is also what keeps OD-038 intact: a guest order bought with this customer's email
 * has no user_id until the address is verified and GuestOrderClaim links it, so before verification it cannot appear
 * here, be counted here, or leave any trace of its existence here.
 *
 * Read-only. Nothing here writes, and no QR credential is ever read (the QR lives behind /account/tickets/{code}).
 */
final class CustomerAccount
{
    /** Fallback display zone for a date with no event of its own (Bangladesh-first; as RefundRequestController). */
    private const DISPLAY_TZ = 'Asia/Dhaka';

    /** At most this many orders are listed: the same 100 GET /api/orders returns. */
    private const ORDER_LIMIT = 100;

    private const ORDER_STATUS = [
        Order::STATUS_PENDING_PAYMENT => 'Awaiting payment',
        Order::STATUS_PAID => 'Paid',
        Order::STATUS_PAYMENT_FAILED => 'Payment failed',
        Order::STATUS_EXPIRED => 'Expired',
        Order::STATUS_PAYMENT_REVIEW => 'Payment under review',
        Order::STATUS_CANCELLED => 'Cancelled',
        Order::STATUS_REFUNDED => 'Refunded',
    ];

    private const TICKET_STATUS = [
        Ticket::STATUS_ISSUED => 'Valid — not used yet',
        Ticket::STATUS_CONSUMED => 'Used',
        Ticket::STATUS_REFUNDED => 'Refunded',
        Ticket::STATUS_CANCELLED => 'Cancelled',
        Ticket::STATUS_REVOKED => 'Revoked',
    ];

    public function __construct(
        private readonly ProfilePresenter $profiles,
        private readonly TicketTypeGateService $gates,
        private readonly GatewaySettings $gateways,
    ) {}

    /**
     * The read-only profile. Name, email, verification state and member-since are exactly what GET /api/auth/me
     * returns (the same ProfilePresenter). OD-043 puts a phone on each order (orders.contact_phone),
     * so the phone shown is the one given at the customer's newest checkout that has one, falling
     * back to the account's own number from customer sign-up (Brief L Lane A, users.phone).
     *
     * @return array{name: string, email: string, initial: string, verified: bool, member_since: ?string, phone: ?string, orders_count: int, tickets_count: int, payments_failed: int, payments_succeeded: int}
     */
    public function profile(User $user): array
    {
        $me = $this->profiles->present($user);
        $name = trim((string) $me['name']);
        $phone = Order::query()->where('user_id', $user->id)->whereNotNull('contact_phone')
            ->orderByDesc('created_at')->orderByDesc('id')->value('contact_phone');

        return [
            'name' => $name,
            'email' => (string) $me['email'],
            'initial' => self::initial($name !== '' ? $name : (string) $me['email']),
            'verified' => ($me['email_verified_at'] ?? null) !== null,
            'member_since' => ! empty($me['created_at']) ? Carbon::parse($me['created_at'])->setTimezone(self::DISPLAY_TZ)->format('j M Y') : null,
            'phone' => is_string($phone) && $phone !== '' ? $phone : (is_string($me['phone'] ?? null) && $me['phone'] !== '' ? $me['phone'] : null),
            'phone_from_checkout' => is_string($phone) && $phone !== '',
            'orders_count' => Order::query()->where('user_id', $user->id)->count(),
            'tickets_count' => Ticket::query()->where('holder_user_id', $user->id)->count(),
            // Brief F point 21: the customer's own failed/succeeded payment counts (from /api/auth/me's profile).
            'payments_failed' => (int) ($me['payments']['failed'] ?? 0),
            // Brief K: "Payments succeeded 0" beside 5 paid orders read as a bug — free/complimentary
            // orders have no payment row. The stat the customer reconciles against is paid orders.
            'paid_orders_count' => Order::query()->where('user_id', $user->id)->where('status', Order::STATUS_PAID)->count(),
            'payments_succeeded' => (int) ($me['payments']['succeeded'] ?? 0),
        ];
    }

    /**
     * Order History, newest first. The event comes from the order itself (orders.event_id), not from its first ticket,
     * so every order names its event even before it has tickets (MISMATCH-036). The payment is the order's latest one,
     * exactly as GET /api/orders reports it; a free order has none. Paid orders carry the PATCH-04 signed PDF link.
     *
     * @return list<array<string, mixed>>
     */
    public function orders(User $user): array
    {
        $orders = Order::query()->where('user_id', $user->id)
            ->orderByDesc('created_at')->orderByDesc('id') // ids are UUIDv7 (time-ordered): a same-second tie stays newest first
            ->limit(self::ORDER_LIMIT)
            ->get(['id', 'user_id', 'public_code', 'event_id', 'status', 'total_minor', 'currency', 'created_at']);
        if ($orders->isEmpty()) {
            return [];
        }
        $ids = $orders->pluck('id')->all();
        $events = Event::query()->whereIn('id', $orders->pluck('event_id')->unique()->values()->all())
            ->get(['id', 'title', 'timezone'])->keyBy('id');
        $quantities = OrderItem::query()->whereIn('order_id', $ids)
            ->groupBy('order_id')->selectRaw('order_id, SUM(quantity) as qty')->pluck('qty', 'order_id');
        $issued = Ticket::query()->whereIn('order_id', $ids)
            ->groupBy('order_id')->selectRaw('order_id, COUNT(*) as n')->pluck('n', 'order_id');
        // Brief K: the PDF link is only offered when a ticket can actually be downloaded —
        // a paid order whose tickets are all used/refunded answered 422 behind a live-looking button.
        $usable = Ticket::query()->whereIn('order_id', $ids)->where('status', Ticket::STATUS_ISSUED)
            ->groupBy('order_id')->selectRaw('order_id, COUNT(*) as n')->pluck('n', 'order_id');
        // Oldest to newest, keyed by order: the last one per order wins, i.e. its latest payment.
        $payments = Payment::query()->whereIn('order_id', $ids)->orderBy('created_at')->orderBy('id')
            ->get(['order_id', 'provider', 'status'])->keyBy('order_id');

        return $orders->map(function (Order $o) use ($events, $quantities, $issued, $usable, $payments): array {
            $event = $events[$o->event_id] ?? null;
            $payment = $payments[$o->id] ?? null;
            $total = (int) $o->total_minor;

            return [
                'public_code' => $o->public_code,
                'status' => $o->status,
                'status_label' => self::ORDER_STATUS[$o->status] ?? ucfirst(str_replace('_', ' ', (string) $o->status)),
                'event_title' => $event?->title,
                'tickets' => (int) ($quantities[$o->id] ?? 0),
                'issued' => (int) ($issued[$o->id] ?? 0),
                'payment_method' => $payment !== null
                    ? $this->gateways->displayName((string) $payment->provider)
                    : ($total === 0 ? 'Free (no payment)' : null),
                'total' => number_format($total / 100, 2).' '.$o->currency,
                // Portal QA #10 / PATCH-04: the same short-lived signed link GET /api/orders hands out, so the
                // plain anchor downloads (a browser sends no bearer token). Paid account orders only.
                'pdf_url' => $o->status === Order::STATUS_PAID && (int) ($usable[$o->id] ?? 0) > 0
                    ? url(URL::temporarySignedRoute('orders.tickets.pdf.signed', now()->addHours(2), ['code' => $o->public_code], absolute: false))
                    : null,
                'created_at' => $o->created_at?->toIso8601String(),
                'date' => $o->created_at?->copy()->setTimezone($event?->timezone ?: self::DISPLAY_TZ)->format('j M Y, g:i A'),
            ];
        })->all();
    }

    /**
     * My Tickets: the customer's own tickets, split by the event's own clock — the rule of Event::isOver(): over once
     * past its end, or past its start when it has no end. An event in progress is still upcoming. Upcoming soonest
     * first, past most recent first. The gate is the organizer's category–gate binding (OD-049), the same names the
     * PDF entry pass prints; an event with no bindings admits every ticket at every gate, so no gate is named.
     *
     * @return array{upcoming: list<array<string, mixed>>, past: list<array<string, mixed>>}
     */
    public function tickets(User $user, ?CarbonInterface $now = null): array
    {
        $now ??= now();
        $gateNames = [];
        $upcoming = [];
        $past = [];
        foreach ($this->ticketRows($user) as $r) {
            $gateNames[$r->event_id] ??= $this->gates->gateNamesByTicketType($r->event_id);
            $tz = $r->event_timezone ?: self::DISPLAY_TZ;
            $starts = $r->event_starts_at !== null ? Carbon::parse($r->event_starts_at) : null;
            $over = self::isOver($r, $now);
            // Entry stays possible until ends_at + grace (OD-032): only then is it "ended".
            $cutoff = $r->event_ends_at !== null
                ? Carbon::parse($r->event_ends_at)->addMinutes(max(0, (int) ($r->event_grace ?? 120)))
                : ($r->event_starts_at !== null ? Carbon::parse($r->event_starts_at) : null);
            $closed = $cutoff !== null && $now->gt($cutoff);
            $row = [
                'code' => $r->public_code,
                'status' => $closed && $r->status === Ticket::STATUS_ISSUED ? 'ended' : $r->status,
                // Brief K: a past event's unused ticket is not "entry pending" and shows no QR.
                'status_label' => $closed && $r->status === Ticket::STATUS_ISSUED
                    ? 'Event ended'
                    : (self::TICKET_STATUS[$r->status] ?? ucfirst((string) $r->status)),
                'usable' => $r->status === Ticket::STATUS_ISSUED && ! $closed,
                // Brief K: each usable ticket carries its own signed PDF link (Brief J ticket-files
                // route), so My Tickets downloads that ticket directly — not only via Order history.
                'pdf_url' => $r->status === Ticket::STATUS_ISSUED && ! $closed && $r->order_status === Order::STATUS_PAID
                    ? url(URL::temporarySignedRoute('ticket-files.ticket', now()->addHours(2), ['code' => $r->public_code], absolute: false))
                    : null,
                'ticket_type' => $r->ticket_type,
                'order_code' => $r->order_code,
                'gate' => $gateNames[$r->event_id][$r->ticket_type_id] ?? null,
                'event' => [
                    'code' => $r->event_code,
                    'title' => $r->event_title,
                    'day' => $starts?->copy()->setTimezone($tz)->format('j'),
                    'month' => $starts?->copy()->setTimezone($tz)->format('M'),
                    'venue' => $r->event_venue,
                    'starts_at' => $starts?->toIso8601ZuluString(),
                    'date' => $starts?->copy()->setTimezone($tz)->format('D, j M Y · g:i A'),
                ],
            ];
            if ($over) {
                $past[] = $row + ['_sort' => $starts?->getTimestamp() ?? 0];
            } else {
                $upcoming[] = $row + ['_sort' => $starts?->getTimestamp() ?? PHP_INT_MAX];
            }
        }
        // Stable sorts: tickets of one event keep the query's order (newest order first, then ticket sequence).
        usort($upcoming, fn (array $a, array $b) => $a['_sort'] <=> $b['_sort']);
        usort($past, fn (array $a, array $b) => $b['_sort'] <=> $a['_sort']);
        $strip = fn (array $rows) => array_map(function (array $r) {
            unset($r['_sort']);

            return $r;
        }, $rows);

        return ['upcoming' => $strip($upcoming), 'past' => $strip($past)];
    }

    /** Tickets still usable for an event that is not over yet: the count beside "My tickets". */
    public function upcomingCount(User $user, ?CarbonInterface $now = null): int
    {
        $now ??= now();

        return count(array_filter(
            $this->ticketRows($user),
            fn (object $r) => $r->status === Ticket::STATUS_ISSUED && ! self::isOver($r, $now),
        ));
    }

    /**
     * The home page header's profile menu: who is signed in and how many upcoming tickets they hold.
     *
     * @return array{name: string, first_name: string, email: string, initial: string, upcoming: int}
     */
    public function menu(User $user): array
    {
        $name = trim((string) $user->name);
        $email = (string) $user->email;
        $first = $name !== '' ? (preg_split('/\s+/u', $name)[0] ?? $name) : $email;

        return [
            'name' => $name !== '' ? $name : $email,
            'first_name' => $first,
            'email' => $email,
            'initial' => self::initial($name !== '' ? $name : $email),
            'upcoming' => $this->upcomingCount($user),
        ];
    }

    /** @return list<object> the holder's ticket rows, newest order first within an event */
    private function ticketRows(User $user): array
    {
        return DB::table('tickets as t')
            ->join('events as e', 'e.id', '=', 't.event_id')
            ->join('ticket_types as tt', 'tt.id', '=', 't.ticket_type_id')
            ->join('orders as o', 'o.id', '=', 't.order_id')
            ->where('t.holder_user_id', $user->id)
            ->select(['t.public_code', 't.status', 't.event_id', 't.ticket_type_id',
                'e.public_code as event_code', 'e.title as event_title', 'e.venue as event_venue', 'e.starts_at as event_starts_at', 'e.ends_at as event_ends_at',
                'e.timezone as event_timezone', 'e.validation_grace_minutes as event_grace', 'tt.name as ticket_type', 'o.public_code as order_code', 'o.status as order_status'])
            ->orderBy('e.starts_at')->orderByDesc('o.created_at')->orderByDesc('o.id')->orderBy('t.sequence')->orderBy('t.id')
            ->get()->all();
    }

    /** Event::isOver() on a joined row: past its end, or past its start when it has no end. */
    private static function isOver(object $row, CarbonInterface $now): bool
    {
        $last = $row->event_ends_at ?? $row->event_starts_at;

        return $last !== null && $now->gt(Carbon::parse($last));
    }

    private static function initial(string $text): string
    {
        return mb_strtoupper(mb_substr(trim($text), 0, 1));
    }
}
