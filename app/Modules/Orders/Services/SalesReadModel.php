<?php

namespace App\Modules\Orders\Services;

use App\Modules\Events\Models\Event;
use App\Modules\Orders\Models\Order;
use App\Modules\Validation\Models\ValidationEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Phase 4 (Brief B §3C): the shared read spine behind both dashboards.
 *
 * The admin panel and the organizer dashboard read events, orders, revenue, ticket sales and gate scans through
 * this one class, so the two panels can never compute the same number two different ways. Every method takes an
 * organizer scope: null = platform-wide (Super Admin / Admin with a platform-wide grant), a list of organizer ids
 * = only those organizers' events. Callers decide the scope from AccessControl; this class never decides access.
 *
 * Rules (the same ones OrganizerStatsController used before it moved here):
 *  - revenue is the sum of PAID orders only (pending, failed, expired, review, cancelled and refunded add nothing);
 *  - tickets sold is the inventory sold_quantity sum;
 *  - tickets checked in is the count of distinct tickets with an authoritative valid scan (single admission);
 *  - no number is ever invented: an empty platform reads as zeros, never as sample data.
 * Read-only: nothing here writes, caches or copies state, so a change made in one panel shows in the other on its
 * next read.
 */
final class SalesReadModel
{
    /** The time zone daily sales buckets use (the platform's events default to it). */
    public const ZONE = 'Asia/Dhaka';

    /**
     * Headline counts for the scope.
     *
     * @param  list<string>|null  $scope
     * @return array<string, int>
     */
    public function totals(?array $scope): array
    {
        $events = $this->events($scope);
        $eventIds = (clone $events)->select('id');

        $paid = DB::table('orders')->whereIn('event_id', $eventIds)->where('status', Order::STATUS_PAID);

        return [
            'events_total' => (clone $events)->count(),
            'events_published' => (clone $events)->where('status', Event::STATUS_PUBLISHED)->count(),
            'events_draft' => (clone $events)->where('status', Event::STATUS_DRAFT)->count(),
            'events_cancelled' => (clone $events)->where('status', Event::STATUS_CANCELLED)->count(),
            'events_upcoming' => (clone $events)->where('status', Event::STATUS_PUBLISHED)->where('starts_at', '>', now())->count(),
            // Brief F point 6c: the sidebar Orders badge must match the page header count (ALL orders),
            // not the paid count — so the total lives here next to orders_paid.
            'orders_total' => DB::table('orders')->whereIn('event_id', $eventIds)->count(),
            'orders_paid' => (clone $paid)->count(),
            'revenue_paid_minor' => (int) (clone $paid)->sum('total_minor'),
            'tickets_sold' => (int) DB::table('ticket_types')->whereIn('event_id', $eventIds)->sum('sold_quantity'),
            'tickets_admitted' => (int) DB::table('validation_events')
                ->whereIn('event_id', $eventIds)
                ->where('result', ValidationEvent::RESULT_VALID)
                ->whereNotNull('authoritative_ticket_id')
                ->distinct()
                ->count('authoritative_ticket_id'),
        ];
    }

    /**
     * Brief N items 3+6: organizer dropdown options for the admin panel, optionally
     * narrowed by a typed search matching the organizer name or the name/email of a
     * user holding an active organizer-scoped assignment for it. Email is that
     * account's email (organizers themselves carry no email column); null when none.
     *
     * @return list<array{id: string, name: string, email: ?string}>
     */
    public function organizerOptions(?string $search = null, int $limit = 100): array
    {
        $email = DB::table('user_role_assignments as ura')
            ->join('users as u', 'u.id', '=', 'ura.user_id')
            ->whereColumn('ura.scope_id', 'org.id')
            ->where('ura.scope_type', 'organizer')
            ->whereNull('ura.revoked_at')
            ->orderBy('ura.created_at')->orderBy('u.id')
            ->select('u.email')->limit(1);
        $query = DB::table('organizers as org')
            ->select(['org.id', 'org.name'])->selectSub($email, 'email')
            ->orderBy('org.name')->orderBy('org.id')->limit($limit);
        $q = trim((string) $search);
        if ($q !== '') {
            $like = '%'.$q.'%'; // bound parameter; a typed %/_ only widens the admin search
            $query->where(function ($w) use ($like) {
                $w->where('org.name', 'like', $like)
                    ->orWhereExists(function ($s) use ($like) {
                        $s->from('user_role_assignments as ura2')
                            ->join('users as u2', 'u2.id', '=', 'ura2.user_id')
                            ->whereColumn('ura2.scope_id', 'org.id')
                            ->where('ura2.scope_type', 'organizer')
                            ->whereNull('ura2.revoked_at')
                            ->where(function ($x) use ($like) {
                                $x->where('u2.name', 'like', $like)->orWhere('u2.email', 'like', $like);
                            });
                    });
            });
        }

        return $query->get()->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'email' => $r->email])->all();
    }

    /**
     * The order rows both panels list (newest first), with the ticket count per order. The organizer list
     * (GET /api/organizer/orders) and the admin list (GET /api/admin/orders) both use this query.
     *
     * @param  list<string>|null  $scope
     */
    public function ordersQuery(?array $scope): Builder
    {
        $tickets = DB::table('order_items')->selectRaw('COALESCE(SUM(quantity), 0)')->whereColumn('order_items.order_id', 'o.id');

        return DB::table('orders as o')
            ->join('events as e', 'e.id', '=', 'o.event_id')
            // LEFT JOIN: an order must still list even if its organizer row is gone.
            ->leftJoin('organizers as org', 'org.id', '=', 'e.organizer_id')
            // Task 28 (OD-035): a guest order has no users row. LEFT JOIN so it still lists, with the buyer's name and
            // email in the same two fields an account order shows (the phone is not exposed here).
            ->leftJoin('users as u', 'u.id', '=', 'o.user_id')
            ->select(['o.id', 'o.public_code', 'o.status', 'o.total_minor', 'o.platform_fee_minor', 'o.currency', 'o.created_at', 'o.paid_at',
                'e.id as event_id', 'e.public_code as event_code', 'e.title as event_title',
                // Brief F point 16: the event's discount columns, so an order placed before the fee snapshot
                // existed can still show its fee (computed live through the resolver, never invented).
                'e.platform_fee_percent_override', 'e.platform_fee_discount_amount_minor',
                'e.organizer_id as organizer_id', 'org.name as organizer_name',
                DB::raw('COALESCE(u.name, o.buyer_name) as customer_name'), DB::raw('COALESCE(u.email, o.buyer_email) as customer_email')])
            ->selectSub($tickets, 'ticket_count')
            ->when($scope !== null, fn ($q) => $q->whereIn('e.organizer_id', $scope))
            ->orderByDesc('o.created_at')->orderBy('o.id');
    }

    /** One order row as both panels present it. Never a QR credential, never the buyer's phone. */
    public static function presentOrder(object $r): array
    {
        // Brief F point 16: the platform fee is the snapshot taken at placement; orders placed before the
        // snapshot existed fall back to the resolver's live computation for their event (same rule, same
        // numbers — the discount can only have been set after the snapshot existed).
        $fee = $r->platform_fee_minor ?? null;
        if ($fee === null) {
            $fee = app(PlatformFeeResolver::class)->feeFor([
                'platform_fee_percent_override' => $r->platform_fee_percent_override ?? null,
                'platform_fee_discount_amount_minor' => $r->platform_fee_discount_amount_minor ?? null,
            ], (int) $r->total_minor);
        }

        return [
            'code' => $r->public_code, 'status' => $r->status, 'total_minor' => (int) $r->total_minor, 'currency' => $r->currency,
            'platform_fee_minor' => (int) $fee,
            'tickets' => (int) ($r->ticket_count ?? 0),
            'event' => ['id' => $r->event_id, 'code' => $r->event_code, 'title' => $r->event_title],
            'organizer' => ['id' => $r->organizer_id, 'name' => $r->organizer_name],
            'customer' => ['name' => $r->customer_name, 'email' => $r->customer_email],
            'created_at' => self::iso($r->created_at), 'paid_at' => self::iso($r->paid_at),
        ];
    }

    /**
     * Brief F point 13: one summary over the EXACT row set a list call returns — the same filtered query,
     * after every filter (status, search, organizer, event, date) and before pagination. The dropdown
     * per-organizer totals are deliberately computed before the organizer filter (they feed the dropdown),
     * so they can describe a wider set than the rows; this summary never can. The displayed breakdown
     * (Brief G item 5) is computed from this same exact query, so it agrees with the summary too.
     *
     * @return array{orders: int, orders_paid: int, gross_minor: int, tickets: int}
     */
    public function ordersSummary(Builder $filteredOrdersQuery): array
    {
        $row = DB::query()->fromSub($filteredOrdersQuery, 'o')
            ->selectRaw('COUNT(*) as orders_count')
            ->selectRaw("SUM(CASE WHEN o.status = ? THEN 1 ELSE 0 END) as orders_paid", [Order::STATUS_PAID])
            ->selectRaw("SUM(CASE WHEN o.status = ? THEN o.total_minor ELSE 0 END) as gross_minor", [Order::STATUS_PAID])
            ->selectRaw('COALESCE(SUM(o.ticket_count), 0) as tickets')
            ->first();

        return [
            'orders' => (int) ($row->orders_count ?? 0),
            'orders_paid' => (int) ($row->orders_paid ?? 0),
            'gross_minor' => (int) ($row->gross_minor ?? 0),
            'tickets' => (int) ($row->tickets ?? 0),
        ];
    }

    /**
     * Per-organizer totals over a filtered orders query (Brief E follow-up item 1): one row per organizer that has
     * at least one order in the filtered set, with order count, paid orders, paid gross and ticket count. Which
     * filters the query carries is the caller's choice: before the organizer filter the totals describe every
     * organizer the other filters match (the organizer dropdown source); after every filter — event, dates,
     * organizer included — they describe exactly the row set the summary covers (Brief G item 5, §F defect 1:
     * the displayed breakdown, so it can never contradict the header total).
     *
     * @return list<array{organizer: array{id: string, name: string}, orders: int, orders_paid: int, gross_minor: int, tickets: int}>
     */
    public function organizerTotals(Builder $filteredOrdersQuery): array
    {
        return DB::query()->fromSub($filteredOrdersQuery, 'o')
            ->select(['o.organizer_id', 'o.organizer_name'])
            ->selectRaw('COUNT(*) as orders_count')
            ->selectRaw("SUM(CASE WHEN o.status = ? THEN 1 ELSE 0 END) as orders_paid", [Order::STATUS_PAID])
            ->selectRaw("SUM(CASE WHEN o.status = ? THEN o.total_minor ELSE 0 END) as gross_minor", [Order::STATUS_PAID])
            ->selectRaw('COALESCE(SUM(o.ticket_count), 0) as tickets')
            ->groupBy('o.organizer_id', 'o.organizer_name')
            ->orderBy('o.organizer_name')
            ->get()
            ->map(fn ($r) => [
                'organizer' => ['id' => $r->organizer_id, 'name' => $r->organizer_name],
                'orders' => (int) $r->orders_count, 'orders_paid' => (int) $r->orders_paid,
                'gross_minor' => (int) $r->gross_minor, 'tickets' => (int) $r->tickets,
            ])->values()->all();
    }

    /**
     * Analytics, event view (Brief E follow-up item 3): one row per event — tickets sold, revenue from paid orders
     * only, check-ins (distinct tickets with an authoritative valid scan), and gate usage (scans + admissions per
     * gate). Real numbers from the live records; an event with no sales or scans reads as zeros.
     *
     * @param  list<string>|null  $scope
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
     */
    public function analyticsByEvent(?array $scope, int $page, int $perPage): array
    {
        $paginator = $this->eventsQuery($scope)->paginate($perPage, ['*'], 'page', $page);
        $rows = collect($paginator->items());
        $ids = $rows->pluck('id')->all();

        $money = $ids === [] ? collect() : DB::table('orders')
            ->whereIn('event_id', $ids)->where('status', Order::STATUS_PAID)
            ->selectRaw('event_id, COUNT(*) as orders_paid, COALESCE(SUM(total_minor), 0) as revenue_minor')
            ->groupBy('event_id')->get()->keyBy('event_id');
        $checkIns = $ids === [] ? collect() : DB::table('validation_events')
            ->whereIn('event_id', $ids)->where('result', ValidationEvent::RESULT_VALID)->whereNotNull('authoritative_ticket_id')
            ->selectRaw('event_id, COUNT(DISTINCT authoritative_ticket_id) as check_ins')
            ->groupBy('event_id')->get()->keyBy('event_id');
        $gates = $ids === [] ? collect() : DB::table('validation_events as v')
            ->leftJoin('gates as g', 'g.id', '=', 'v.gate_id')
            ->whereIn('v.event_id', $ids)
            ->selectRaw('v.event_id, v.gate_id, g.name as gate_name, COUNT(*) as scans')
            ->selectRaw("SUM(CASE WHEN v.result = ? THEN 1 ELSE 0 END) as admissions", [ValidationEvent::RESULT_VALID])
            ->groupBy('v.event_id', 'v.gate_id', 'g.name')
            ->orderBy('g.name')->get()->groupBy('event_id');

        return [
            'data' => $rows->map(function ($r) use ($money, $checkIns, $gates) {
                $m = $money[$r->id] ?? null;
                $c = $checkIns[$r->id] ?? null;

                return [
                    'event' => ['id' => $r->id, 'code' => $r->public_code, 'title' => $r->title, 'status' => $r->status],
                    'organizer' => ['id' => $r->organizer_id, 'name' => $r->organizer_name],
                    'tickets_sold' => (int) $r->sold, 'capacity' => (int) $r->capacity,
                    'orders_paid' => (int) ($m->orders_paid ?? 0), 'revenue_minor' => (int) ($m->revenue_minor ?? 0),
                    'check_ins' => (int) ($c->check_ins ?? 0),
                    'gates' => collect($gates[$r->id] ?? [])->map(fn ($g) => [
                        'id' => $g->gate_id, 'name' => $g->gate_name ?? 'Unknown gate',
                        'scans' => (int) $g->scans, 'admissions' => (int) $g->admissions,
                    ])->values()->all(),
                ];
            })->values()->all(),
            'meta' => ['current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total()],
        ];
    }

    /**
     * Analytics, organizer view (Brief E follow-up item 4): one row per organizer — events, tickets sold, revenue
     * from paid orders only, and check-ins (distinct tickets with an authoritative valid scan).
     *
     * @param  list<string>|null  $scope
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
     */
    public function analyticsByOrganizer(?array $scope, int $page, int $perPage): array
    {
        $events = DB::table('events')->selectRaw('COUNT(*)')->whereColumn('events.organizer_id', 'org.id');
        $paidOrders = DB::table('orders')->join('events', 'events.id', '=', 'orders.event_id')
            ->whereColumn('events.organizer_id', 'org.id')->where('orders.status', Order::STATUS_PAID);
        $sold = DB::table('ticket_types as tt')->join('events as e', 'e.id', '=', 'tt.event_id')
            ->whereColumn('e.organizer_id', 'org.id')->selectRaw('COALESCE(SUM(tt.sold_quantity), 0)');
        $admitted = DB::table('validation_events as v')->join('events as e', 'e.id', '=', 'v.event_id')
            ->whereColumn('e.organizer_id', 'org.id')->where('v.result', ValidationEvent::RESULT_VALID)
            ->whereNotNull('v.authoritative_ticket_id')->selectRaw('COUNT(DISTINCT v.authoritative_ticket_id)');

        $query = DB::table('organizers as org')
            ->select(['org.id', 'org.name', 'org.status'])
            ->selectSub($events, 'events_count')
            ->selectSub((clone $paidOrders)->selectRaw('COUNT(*)'), 'orders_paid')
            ->selectSub((clone $paidOrders)->selectRaw('COALESCE(SUM(orders.total_minor), 0)'), 'revenue_minor')
            ->selectSub($sold, 'tickets_sold')
            ->selectSub($admitted, 'check_ins')
            ->when($scope !== null, fn ($q) => $q->whereIn('org.id', $scope))
            ->orderBy('org.name')->orderBy('org.id');
        $total = (clone $query)->count();
        $rows = $query->forPage($page, $perPage)->get();

        return [
            'data' => $rows->map(fn ($r) => [
                'organizer' => ['id' => $r->id, 'name' => $r->name, 'status' => $r->status],
                'events' => (int) $r->events_count, 'orders_paid' => (int) $r->orders_paid,
                'revenue_minor' => (int) $r->revenue_minor, 'tickets_sold' => (int) $r->tickets_sold,
                'check_ins' => (int) $r->check_ins,
            ])->values()->all(),
            'meta' => ['current_page' => $page, 'last_page' => max(1, (int) ceil($total / $perPage)), 'per_page' => $perPage, 'total' => $total],
        ];
    }

    /**
     * Gross from paid orders per day for the last $days days (Asia/Dhaka calendar days, oldest first). Every day of
     * the window is present, so a day with no sales reads 0 rather than being left out.
     *
     * Brief F point 1: an optional event narrows the series to that one event (day-wise view for one event).
     *
     * @param  list<string>|null  $scope
     * @return list<array{date: string, gross_minor: int, orders: int, tickets: int}>
     */
    public function dailyGross(?array $scope, int $days, ?string $eventId = null): array
    {
        $days = max(1, min(90, $days));
        $today = CarbonImmutable::now(self::ZONE)->startOfDay();
        $from = $today->subDays($days - 1);
        $series = [];
        for ($d = $from; $d <= $today; $d = $d->addDay()) {
            $series[$d->format('Y-m-d')] = ['date' => $d->format('Y-m-d'), 'gross_minor' => 0, 'orders' => 0, 'tickets' => 0];
        }

        $rows = $this->ordersQuery($scope)
            ->when($eventId !== null, fn ($q) => $q->where('o.event_id', $eventId))
            ->where('o.status', Order::STATUS_PAID)
            ->whereRaw('COALESCE(o.paid_at, o.created_at) >= ?', [$from->utc()->format('Y-m-d H:i:s')])
            ->get();
        foreach ($rows as $r) {
            // Bucketed in PHP so SQLite and MariaDB agree on the calendar day.
            $day = Carbon::parse($r->paid_at ?? $r->created_at, 'UTC')->setTimezone(self::ZONE)->format('Y-m-d');
            if (! isset($series[$day])) {
                continue;
            }
            $series[$day]['gross_minor'] += (int) $r->total_minor;
            $series[$day]['orders']++;
            $series[$day]['tickets'] += (int) $r->ticket_count;
        }

        return array_values($series);
    }

    /**
     * Ticket categories (ticket types) with their capacity and sales, per event, newest event first.
     * Brief F point 1: an optional event narrows the list to that one event.
     *
     * @param  list<string>|null  $scope
     * @return list<array<string, mixed>>
     */
    public function categories(?array $scope, int $limit = 50, ?string $eventId = null): array
    {
        return DB::table('ticket_types as tt')
            ->join('events as e', 'e.id', '=', 'tt.event_id')
            ->when($scope !== null, fn ($q) => $q->whereIn('e.organizer_id', $scope))
            ->when($eventId !== null, fn ($q) => $q->where('e.id', $eventId))
            ->where('e.status', '!=', Event::STATUS_CANCELLED)
            ->orderByDesc('e.starts_at')->orderBy('tt.name')
            ->limit($limit)
            ->get(['tt.id', 'tt.name', 'tt.status', 'tt.price_minor', 'tt.total_quantity', 'tt.sold_quantity', 'e.id as event_id', 'e.public_code', 'e.title'])
            ->map(fn ($r) => [
                'id' => $r->id, 'name' => $r->name, 'status' => $r->status, 'price_minor' => (int) $r->price_minor,
                'total' => (int) $r->total_quantity, 'sold' => (int) $r->sold_quantity,
                'event' => ['id' => $r->event_id, 'code' => $r->public_code, 'title' => $r->title],
            ])->values()->all();
    }

    /**
     * The latest gate scans (newest first). Ticket code, gate, result and mode — never a credential.
     *
     * @param  list<string>|null  $scope
     * @return list<array<string, mixed>>
     */
    public function recentScans(?array $scope, int $limit = 10): array
    {
        return DB::table('validation_events as v')
            ->join('events as e', 'e.id', '=', 'v.event_id')
            ->join('gates as g', 'g.id', '=', 'v.gate_id')
            ->leftJoin('tickets as t', 't.id', '=', 'v.ticket_id')
            ->leftJoin('ticket_types as tt', 'tt.id', '=', 't.ticket_type_id')
            ->when($scope !== null, fn ($q) => $q->whereIn('e.organizer_id', $scope))
            ->orderByDesc('v.server_received_at')->orderBy('v.id')
            ->limit(max(1, min(50, $limit)))
            ->get(['v.id', 'v.result', 'v.mode', 'v.server_received_at', 'v.authoritative_ticket_id', 't.public_code as ticket_code',
                'tt.name as ticket_type', 'g.name as gate_name', 'e.public_code as event_code', 'e.title as event_title'])
            ->map(fn ($r) => [
                'id' => $r->id,
                'ticket' => $r->ticket_code,
                'ticket_type' => $r->ticket_type,
                'result' => $r->result,
                'admitted' => $r->authoritative_ticket_id !== null,
                'mode' => $r->mode,
                'gate' => $r->gate_name,
                'event' => ['code' => $r->event_code, 'title' => $r->event_title],
                'at' => self::iso($r->server_received_at),
            ])->values()->all();
    }

    /**
     * Every organizer with its event count, paid orders and paid gross (admin only: platform-wide).
     *
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function organizers(int $page, int $perPage): array
    {
        $events = DB::table('events')->selectRaw('COUNT(*)')->whereColumn('events.organizer_id', 'org.id');
        $orders = DB::table('orders')->join('events', 'events.id', '=', 'orders.event_id')
            ->whereColumn('events.organizer_id', 'org.id')->where('orders.status', Order::STATUS_PAID);
        $query = DB::table('organizers as org')
            ->select(['org.id', 'org.name', 'org.status', 'org.created_at'])
            ->selectSub($events, 'events_count')
            ->selectSub((clone $orders)->selectRaw('COUNT(*)'), 'orders_paid')
            ->selectSub((clone $orders)->selectRaw('COALESCE(SUM(orders.total_minor), 0)'), 'gross_minor')
            ->orderBy('org.created_at')->orderBy('org.id');
        $total = (clone $query)->count();
        $rows = $query->forPage($page, $perPage)->get();

        return ['total' => $total, 'data' => $rows->map(fn ($r) => [
            'id' => $r->id, 'name' => $r->name, 'status' => $r->status,
            'events' => (int) $r->events_count, 'orders_paid' => (int) $r->orders_paid,
            'gross_minor' => (int) $r->gross_minor, 'created_at' => self::iso($r->created_at),
        ])->values()->all()];
    }

    /**
     * Events with their organizer, capacity and sales. Unlike GET /api/admin/homepage/events this list INCLUDES
     * cancelled events (with their status), so the admin's All Events page shows every event that exists.
     *
     * @param  list<string>|null  $scope
     */
    public function eventsQuery(?array $scope): Builder
    {
        $capacity = DB::table('ticket_types')->selectRaw('COALESCE(SUM(total_quantity), 0)')->whereColumn('ticket_types.event_id', 'e.id');
        $sold = DB::table('ticket_types')->selectRaw('COALESCE(SUM(sold_quantity), 0)')->whereColumn('ticket_types.event_id', 'e.id');
        $approval = DB::table('event_approval_requests')->select('status')->whereColumn('event_approval_requests.event_id', 'e.id')
            ->orderByDesc('created_at')->limit(1);
        $gates = DB::table('gates')->selectRaw('COUNT(*)')->whereColumn('gates.event_id', 'e.id')->where('gates.status', 'active');

        return DB::table('events as e')
            ->join('organizers as org', 'org.id', '=', 'e.organizer_id')
            ->select(['e.id', 'e.public_code', 'e.title', 'e.venue', 'e.status', 'e.starts_at', 'e.ends_at', 'e.category', 'org.id as organizer_id', 'org.name as organizer_name'])
            ->selectSub($capacity, 'capacity')
            ->selectSub($sold, 'sold')
            ->selectSub($approval, 'approval_status')
            ->selectSub($gates, 'active_gates')
            ->when($scope !== null, fn ($q) => $q->whereIn('e.organizer_id', $scope))
            ->orderByDesc('e.starts_at')->orderBy('e.id');
    }

    public static function presentEvent(object $r): array
    {
        $ends = $r->ends_at ? Carbon::parse($r->ends_at, 'UTC') : null;

        return [
            'id' => $r->id, 'code' => $r->public_code, 'title' => $r->title, 'venue' => $r->venue,
            'status' => $r->status, 'ended' => $ends !== null && $ends->isPast(), 'category' => $r->category,
            'starts_at' => self::iso($r->starts_at), 'ends_at' => self::iso($r->ends_at),
            'organizer' => ['id' => $r->organizer_id, 'name' => $r->organizer_name],
            'capacity' => (int) $r->capacity, 'sold' => (int) $r->sold, 'active_gates' => (int) $r->active_gates,
            'approval_status' => $r->approval_status,
        ];
    }

    /** @param  list<string>|null  $scope */
    private function events(?array $scope): \Illuminate\Database\Eloquent\Builder
    {
        return Event::query()->when($scope !== null, fn ($q) => $q->whereIn('organizer_id', $scope));
    }

    private static function iso(mixed $v): ?string
    {
        return $v ? Carbon::parse($v, 'UTC')->toIso8601ZuluString() : null;
    }
}
