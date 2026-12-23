<?php

namespace App\Modules\Orders\Services;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Organizer;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\PayoutRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Brief F point 25 (Group E): the balance view — money held on the platform.
 *
 * One read spine for both panels, like SalesReadModel: revenue is the sum of
 * PAID orders only (pending, failed, expired, review, cancelled and refunded
 * add nothing; complimentary / zero-price orders add ৳0). The commission on
 * each paid order is computed through commissionFor() — the ONE place in
 * this group that does fee math — so a per-event fee discount (Brief F
 * point 16, Group D) flows into every balance figure automatically.
 *
 *   net       = gross − commission
 *   available = net − disbursed − pending reserved   (Brief N item 10)
 *   balance_minor is the available figure (legacy key, same number everywhere:
 *   organizer revenue, admin balance and admin payout all read this service).
 * Disbursed = payout_disbursements + legacy 'sent' requests with no
 * disbursement rows (their full amount, dated by sent_at). Reserved = the
 * undisbursed remainder of pending/processing/partial requests; a rejected
 * remainder reserves nothing. Reserved is a current-state figure, so it is
 * only subtracted on the lifetime view (no date range).
 *
 * A date range filters paid orders by paid_at (falling back to created_at
 * when paid_at is missing) and sent payouts by sent_at. Lifetime = no
 * filter. Nothing here is invented: an empty scope reads as zeros.
 */
final class BalanceService
{
    /**
     * THE fee helper for this group. Calls Group D's PlatformFeeResolver when
     * it exists (Brief F point 16: per-event fee discount) and falls back to
     * the flat configured platform fee (default 10%, OD-029) otherwise.
     * The resolver is resolved through the container and called on the
     * instance, so it works whether Group D declares feeFor() static or
     * not. No other code in this group computes a commission.
     */
    public function commissionFor(Event $event, int $grossMinor): int
    {
        $resolverClass = \App\Modules\Orders\Services\PlatformFeeResolver::class;
        if (class_exists($resolverClass)) {
            return max(0, (int) app($resolverClass)->feeFor($event, $grossMinor));
        }

        $percent = (float) config('tickabo.payments.platform_fee_percent', 10);

        return (int) round($grossMinor * $percent / 100);
    }

    /** Effective fee percent for display (resolver when present, else the flat default). */
    public function effectiveFeePercent(Event $event): float
    {
        $resolverClass = \App\Modules\Orders\Services\PlatformFeeResolver::class;
        if (class_exists($resolverClass)) {
            return (float) app($resolverClass)->effectiveFeePercent($event);
        }

        return (float) config('tickabo.payments.platform_fee_percent', 10);
    }

    /**
     * The admin date filter (Brief F point 25): 'this_month' | 'lifetime' |
     * 'custom' (from/to dates, Y-m-d). Returns [from, to, range] with nulls
     * for lifetime. The range bounds are in the platform zone (Asia/Dhaka).
     *
     * @return array{0: ?Carbon, 1: ?Carbon, 2: string}
     */
    public function rangeFrom(string $range, ?string $from, ?string $to): array
    {
        if ($range === 'this_month') {
            return [Carbon::now('Asia/Dhaka')->startOfMonth(), Carbon::now('Asia/Dhaka'), 'this_month'];
        }
        if ($range === 'custom' && $from !== null && $to !== null) {
            return [
                Carbon::parse($from, 'Asia/Dhaka')->startOfDay(),
                Carbon::parse($to, 'Asia/Dhaka')->endOfDay(),
                'custom',
            ];
        }

        return [null, null, 'lifetime'];
    }

    /**
     * Platform-wide balance: totals + one row per organizer with paid orders
     * in scope. $organizerIds null = every organizer.
     *
     * @param  list<string>|null  $organizerIds
     * @return array{totals: array<string, int>, organizers: list<array<string, mixed>>}
     */
    public function platformBalance(?array $organizerIds, ?Carbon $from, ?Carbon $to): array
    {
        $events = $this->eventsInScope($organizerIds);
        $byEvent = $this->eventRows($events, $from, $to);
        $totals = $this->sumRows($byEvent);
        $totals = $this->withPayouts($totals, $this->payoutFigures($organizerIds, null, $from, $to));

        $organizers = Organizer::query()
            ->when($organizerIds !== null, fn ($q) => $q->whereIn('id', $organizerIds))
            ->orderBy('name')->get()
            ->map(function (Organizer $org) use ($byEvent, $from, $to) {
                $rows = array_values(array_filter($byEvent, fn ($r) => $r['organizer']['id'] === $org->id));
                $t = $this->withPayouts($this->sumRows($rows), $this->payoutFigures([$org->id], null, $from, $to));

                return [
                    'organizer' => ['id' => $org->id, 'name' => $org->name],
                    'events_count' => count($rows),
                    'orders_paid' => $t['orders_paid'],
                    'tickets_sold' => $t['tickets_sold'],
                    'gross_minor' => $t['gross_minor'],
                    'commission_minor' => $t['commission_minor'],
                    'net_minor' => $t['net_minor'],
                    'payouts_sent_minor' => $t['payouts_sent_minor'],
                    'payouts_disbursed_minor' => $t['payouts_disbursed_minor'],
                    'pending_reserved_minor' => $t['pending_reserved_minor'],
                    'available_minor' => $t['available_minor'],
                    'balance_minor' => $t['balance_minor'],
                ];
            })
            // An organizer with no paid orders in scope lists nothing: the
            // per-organizer table answers "how much came from each organizer".
            ->filter(fn ($row) => $row['orders_paid'] > 0)
            ->values()->all();

        return ['totals' => $totals, 'organizers' => $organizers,
            'payment_history' => $this->paymentHistory($organizerIds, null, $from, $to)];
    }

    /**
     * One organizer's balance: totals + one row per event (with per-category
     * sold counts and gross). Own events only — the caller scopes the id.
     *
     * @return array{organizer: array{id: string, name: string}, totals: array<string, int>, events: list<array<string, mixed>>}
     */
    public function organizerBalance(string $organizerId, ?Carbon $from, ?Carbon $to): array
    {
        $org = Organizer::query()->findOrFail($organizerId);
        $events = $this->eventsInScope([$organizerId]);
        $rows = $this->eventRows($events, $from, $to);
        $totals = $this->withPayouts($this->sumRows($rows), $this->payoutFigures([$organizerId], null, $from, $to));

        return [
            'organizer' => ['id' => $org->id, 'name' => $org->name],
            'totals' => $totals,
            'events' => $rows,
            'payment_history' => $this->paymentHistory([$organizerId], null, $from, $to),
        ];
    }

    /** Lifetime available balance for one organizer — the payout-request ceiling. */
    public function availableForOrganizer(string $organizerId): int
    {
        return $this->organizerBalance($organizerId, null, null)['totals']['available_minor'];
    }

    /**
     * One event's balance: totals + per-category sold counts and gross.
     * The commission is shown at event level only — the fee is per event
     * (Brief F point 16), not per category.
     *
     * @return array{event: array<string, mixed>, totals: array<string, int>, categories: list<array<string, mixed>>}
     */
    public function eventBalance(Event $event, ?Carbon $from, ?Carbon $to): array
    {
        $rows = $this->eventRows(collect([$event]), $from, $to);
        $row = $rows[0] ?? null;
        $totals = $this->withPayouts(
            $this->sumRows($rows),
            $this->payoutFigures([$event->organizer_id], $event->id, $from, $to),
        );

        return [
            'event' => [
                'id' => $event->id, 'code' => $event->public_code, 'title' => $event->title,
                'organizer' => ['id' => $event->organizer_id],
                'fee_percent' => $this->effectiveFeePercent($event),
            ],
            'totals' => $totals,
            'categories' => $row['categories'] ?? [],
            'payment_history' => $this->paymentHistory([$event->organizer_id], $event->id, $from, $to),
        ];
    }

    /** @param  list<string>|null  $organizerIds */
    private function eventsInScope(?array $organizerIds): \Illuminate\Support\Collection
    {
        return Event::query()
            ->when($organizerIds !== null, fn ($q) => $q->whereIn('organizer_id', $organizerIds))
            ->orderBy('starts_at')->orderBy('title')->get();
    }

    /**
     * One row per event: paid-order totals, commission (per ORDER, so any
     * per-event fee shape Group D's resolver computes is honoured), and the
     * per-category breakdown from the paid orders' items.
     *
     * @param  \Illuminate\Support\Collection<int, Event>  $events
     * @return list<array<string, mixed>>
     */
    private function eventRows(\Illuminate\Support\Collection $events, ?Carbon $from, ?Carbon $to): array
    {
        if ($events->isEmpty()) {
            return [];
        }
        $eventIds = $events->pluck('id')->all();

        $orders = Order::query()->whereIn('event_id', $eventIds)
            ->where('status', Order::STATUS_PAID)
            ->when($from !== null || $to !== null, fn ($q) => $this->inRange($q, $from, $to))
            ->get(['id', 'event_id', 'total_minor']);

        $categories = DB::table('order_items as oi')
            ->join('orders as o', 'o.id', '=', 'oi.order_id')
            ->join('ticket_types as tt', 'tt.id', '=', 'oi.ticket_type_id')
            ->whereIn('o.event_id', $eventIds)
            ->where('o.status', Order::STATUS_PAID)
            ->when($from !== null || $to !== null, fn ($q) => $this->inRange($q, $from, $to, 'o'))
            ->selectRaw('o.event_id, oi.ticket_type_id, tt.name as type_name, COALESCE(SUM(oi.quantity), 0) as tickets, COALESCE(SUM(oi.line_total_minor), 0) as gross_minor')
            ->groupBy('o.event_id', 'oi.ticket_type_id', 'tt.name')
            ->orderBy('tt.name')->get()->groupBy('event_id');

        // Brief N item 6/10: cleared payouts allocated to each event, same range:
        // disbursement rows (partial/full) + legacy sent requests with no disbursement rows.
        $paidOut = \App\Modules\Orders\Models\PayoutDisbursement::query()
            ->join('payout_requests', 'payout_requests.id', '=', 'payout_disbursements.payout_request_id')
            ->whereIn('payout_requests.event_id', $eventIds)
            ->when($from !== null || $to !== null, function ($q) use ($from, $to) {
                if ($from !== null) { $q->where('payout_disbursements.disbursed_at', '>=', $from); }
                if ($to !== null) { $q->where('payout_disbursements.disbursed_at', '<=', $to); }
            })
            ->selectRaw('payout_requests.event_id as event_id, COALESCE(SUM(payout_disbursements.amount_minor), 0) as paid_minor')
            ->groupBy('payout_requests.event_id')->pluck('paid_minor', 'event_id');
        $legacyPaid = PayoutRequest::query()->where('status', PayoutRequest::STATUS_SENT)
            ->whereIn('event_id', $eventIds)->doesntHave('disbursements')
            ->when($from !== null || $to !== null, fn ($q) => $this->sentInRange($q, $from, $to))
            ->selectRaw('event_id, COALESCE(SUM(amount_minor), 0) as paid_minor')
            ->groupBy('event_id')->pluck('paid_minor', 'event_id');
        foreach ($legacyPaid as $eid => $amt) { $paidOut[$eid] = (int) ($paidOut[$eid] ?? 0) + (int) $amt; }

        return $events->map(function (Event $event) use ($orders, $categories, $paidOut) {
            $mine = $orders->where('event_id', $event->id);
            $gross = (int) $mine->sum('total_minor');
            $commission = $mine->sum(fn (Order $o) => $this->commissionFor($event, (int) $o->total_minor));
            $cats = collect($categories[$event->id] ?? [])->map(fn ($c) => [
                'ticket_type' => ['id' => $c->ticket_type_id, 'name' => $c->type_name],
                'tickets_sold' => (int) $c->tickets,
                'gross_minor' => (int) $c->gross_minor,
            ])->values()->all();

            return [
                'event' => ['id' => $event->id, 'code' => $event->public_code, 'title' => $event->title, 'status' => $event->status],
                'organizer' => ['id' => $event->organizer_id],
                'orders_paid' => $mine->count(),
                'tickets_sold' => array_sum(array_column($cats, 'tickets_sold')),
                'gross_minor' => $gross,
                'commission_minor' => $commission,
                'net_minor' => $gross - $commission,
                'payouts_sent_minor' => (int) ($paidOut[$event->id] ?? 0),
                'remaining_minor' => $gross - $commission - (int) ($paidOut[$event->id] ?? 0),
                'fee_percent' => $this->effectiveFeePercent($event),
                'categories' => $cats,
            ];
        })->values()->all();
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function sumRows(array $rows): array
    {
        $gross = array_sum(array_column($rows, 'gross_minor'));
        $commission = array_sum(array_column($rows, 'commission_minor'));

        return [
            'orders_paid' => array_sum(array_column($rows, 'orders_paid')),
            'tickets_sold' => array_sum(array_column($rows, 'tickets_sold')),
            'gross_minor' => $gross,
            'commission_minor' => $commission,
            'net_minor' => $gross - $commission,
            'payouts_sent_minor' => 0,
            'payouts_disbursed_minor' => 0,
            'pending_reserved_minor' => 0,
            'available_minor' => $gross - $commission,
            'balance_minor' => $gross - $commission,
        ];
    }

    /**
     * @param  array<string, int>  $totals
     * @param  array{disbursed: int, reserved: int}  $figures
     */
    private function withPayouts(array $totals, array $figures): array
    {
        $totals['payouts_disbursed_minor'] = $figures['disbursed'];
        $totals['payouts_sent_minor'] = $figures['disbursed']; // legacy alias, same number
        $totals['pending_reserved_minor'] = $figures['reserved'];
        $totals['available_minor'] = $totals['net_minor'] - $figures['disbursed'] - $figures['reserved'];
        $totals['balance_minor'] = $totals['available_minor'];

        return $totals;
    }

    /**
     * Brief N item 6: cleared-payment history from the existing payout_requests
     * records — one row per SENT payout: when it cleared (sent_at, falling back
     * to created_at), how much, for which organizer/event. Pending/processing
     * requests have cleared nothing and are not listed. Newest first.
     *
     * @param  list<string>|null  $organizerIds
     * @return list<array<string, mixed>>
     */
    public function paymentHistory(?array $organizerIds, ?string $eventId, ?Carbon $from, ?Carbon $to): array
    {
        return PayoutRequest::query()->with(['organizer:id,name', 'event:id,public_code,title'])
            ->where('status', PayoutRequest::STATUS_SENT)
            ->when($organizerIds !== null, fn ($q) => $q->whereIn('organizer_id', $organizerIds))
            ->when($eventId !== null, fn ($q) => $q->where('event_id', $eventId))
            ->when($from !== null || $to !== null, fn ($q) => $this->sentInRange($q, $from, $to))
            ->orderByDesc('sent_at')->orderByDesc('created_at')->orderByDesc('id')
            ->limit(200)->get()
            ->map(fn (PayoutRequest $r) => [
                'id' => $r->id,
                'organizer' => ['id' => $r->organizer_id, 'name' => $r->organizer?->name],
                'event' => $r->event ? ['id' => $r->event->id, 'code' => $r->event->public_code, 'title' => $r->event->title] : null,
                'amount_minor' => (int) $r->amount_minor,
                'currency' => $r->currency,
                'method' => $r->method,
                'status' => $r->status,
                'requested_at' => $r->requested_at?->toIso8601ZuluString(),
                'cleared_at' => ($r->sent_at ?? $r->created_at)?->toIso8601ZuluString(),
            ])->all();
    }

    /** Sent-payout date range: sent_at when set, created_at otherwise. */
    private function sentInRange($query, ?Carbon $from, ?Carbon $to): void
    {
        $query->where(function ($w) use ($from, $to) {
            $w->where(function ($s) use ($from, $to) {
                $s->whereNotNull('sent_at');
                if ($from !== null) {
                    $s->where('sent_at', '>=', $from);
                }
                if ($to !== null) {
                    $s->where('sent_at', '<=', $to);
                }
            })->orWhere(function ($s) use ($from, $to) {
                $s->whereNull('sent_at');
                if ($from !== null) {
                    $s->where('created_at', '>=', $from);
                }
                if ($to !== null) {
                    $s->where('created_at', '<=', $to);
                }
            });
        });
    }

    /**
     * Disbursed + reserved for a scope. Disbursements are dated by
     * disbursed_at; legacy sent requests without disbursement rows count in
     * full, dated by sent_at (created_at fallback). Reserved is current
     * state: lifetime only (a date range reports 0 reserved).
     *
     * @param  list<string>|null  $organizerIds
     * @return array{disbursed: int, reserved: int}
     */
    private function payoutFigures(?array $organizerIds, ?string $eventId, ?Carbon $from, ?Carbon $to): array
    {
        $scope = function ($q, string $prefix) use ($organizerIds, $eventId) {
            if ($organizerIds !== null) {
                $q->whereIn($prefix.'organizer_id', $organizerIds);
            }
            if ($eventId !== null) {
                $q->where($prefix.'event_id', $eventId);
            }
        };
        $inWindow = function ($q, string $col) use ($from, $to) {
            if ($from !== null) {
                $q->where($col, '>=', $from);
            }
            if ($to !== null) {
                $q->where($col, '<=', $to);
            }
        };

        $disbursed = (int) DB::table('payout_disbursements as pd')
            ->join('payout_requests as pr', 'pr.id', '=', 'pd.payout_request_id')
            ->tap(fn ($q) => $scope($q, 'pr.'))
            ->when($from !== null || $to !== null, fn ($q) => $inWindow($q, 'pd.disbursed_at'))
            ->sum('pd.amount_minor');

        $legacy = PayoutRequest::query()->where('status', PayoutRequest::STATUS_SENT)
            ->whereDoesntHave('disbursements')
            ->tap(fn ($q) => $scope($q, ''));
        if ($from !== null || $to !== null) {
            $legacy->where(function ($w) use ($from, $to, $inWindow) {
                $w->where(function ($s) use ($inWindow) {
                    $s->whereNotNull('sent_at');
                    $inWindow($s, 'sent_at');
                })->orWhere(function ($s) use ($inWindow) {
                    $s->whereNull('sent_at');
                    $inWindow($s, 'created_at');
                });
            });
        }
        $disbursed += (int) $legacy->sum('amount_minor');

        $reserved = 0;
        if ($from === null && $to === null) {
            $rows = PayoutRequest::query()->whereIn('status', PayoutRequest::RESERVED_STATUSES)
                ->tap(fn ($q) => $scope($q, ''))
                ->withSum('disbursements', 'amount_minor')->get(['id', 'amount_minor']);
            $reserved = (int) $rows->sum(fn ($r) => max(0, (int) $r->amount_minor - (int) ($r->disbursements_sum_amount_minor ?? 0)));
        }

        return ['disbursed' => $disbursed, 'reserved' => $reserved];
    }

    /** Paid-date range on orders: paid_at when set, created_at otherwise. */
    private function inRange($query, ?Carbon $from, ?Carbon $to, string $alias = ''): void
    {
        $paid = $alias === '' ? 'paid_at' : $alias.'.paid_at';
        $created = $alias === '' ? 'created_at' : $alias.'.created_at';
        $query->where(function ($w) use ($paid, $created, $from, $to) {
            $w->where(function ($s) use ($paid, $from, $to) {
                $s->whereNotNull($paid);
                if ($from !== null) {
                    $s->where($paid, '>=', $from);
                }
                if ($to !== null) {
                    $s->where($paid, '<=', $to);
                }
            })->orWhere(function ($s) use ($paid, $created, $from, $to) {
                $s->whereNull($paid);
                if ($from !== null) {
                    $s->where($created, '>=', $from);
                }
                if ($to !== null) {
                    $s->where($created, '<=', $to);
                }
            });
        });
    }
}
