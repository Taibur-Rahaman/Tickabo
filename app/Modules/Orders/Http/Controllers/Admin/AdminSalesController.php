<?php

namespace App\Modules\Orders\Http\Controllers\Admin;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\SalesReadModel;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Phase 4 wholesale admin panel (Brief B §3A): the platform-wide lists the new admin panel needs and the backend
 * did not have. All four read through SalesReadModel, the same read spine the organizer dashboard uses, so an
 * order, event or scan shows the same state in both panels. Read-only: no route here changes anything.
 *
 *  GET /api/admin/orders       every order (newest first). Platform-wide orders.view grant.
 *                               ?status= one order status, ?q= an order code (OR-…) or a ticket code (TK-…),
 *                               ?organizer_id= one organizer (Brief E follow-up item 1). The response also
 *                               carries organizer_totals: per-organizer order count, paid orders, paid gross and
 *                               ticket count over the same status/search filters (before the organizer filter)
 *                               — the organizer dropdown source, so it still offers every organizer the other
 *                               filters match. Brief G item 5 (§F defect 1): `organizer_breakdown` is the same
 *                               four numbers per organizer over the EXACT row set the call returns (after every
 *                               filter, like `summary`), so the displayed breakdown can never contradict the
 *                               header total the way organizer_totals did under an event/date filter.
 *                               Brief F point 13: ?event_id= one event and ?from=/?to= (dates, UTC days) narrow
 *                               the rows further; `summary` is the same four numbers over the EXACT row set the
 *                               call returns (after every filter), so the summary can never disagree with the
 *                               rows the way organizer_totals could once an organizer was picked.
 *  GET /api/admin/analytics    (Brief E follow-up items 3-4) ?view=event|organizer, platform-wide orders.view grant.
 *                               Event view: per event tickets sold, revenue (paid orders only), check-ins and gate
 *                               usage. Organizer view: per organizer events, tickets sold, revenue, check-ins.
 *                               Real numbers from the live records; nothing is invented.
 *  GET /api/admin/sales         (Brief G item 21, §N1) ?days=1..90 (default 30), ?event=<uuid>: daily gross
 *                               from PAID orders, platform-wide (every day present, 0 when nothing sold) — the
 *                               day-wise view + bar chart the #analytics page was missing. Same SalesReadModel
 *                               dailyGross the organizer sales endpoint reads, so the numbers agree.
 *  GET /api/admin/events       every event INCLUDING cancelled ones (the homepage events source excludes them).
 *                               Platform-wide events.search grant. ?status=draft|published|cancelled, ?q= title or EV code.
 *  GET /api/admin/organizers   every organizer with events, paid orders and paid gross. admin.users.view grant.
 *  GET /api/admin/scans        the latest gate scans. Platform-wide events.view grant.
 *
 * Super Admin passes every check; an Admin needs the named grant at platform scope (an organizer-scoped grant never
 * counts here). Everyone else gets 403 + an audit row.
 */
final class AdminSalesController
{
    public function __construct(
        private readonly AccessControl $access,
        private readonly AuditLogger $audit,
        private readonly SalesReadModel $sales,
    ) {}

    public function orders(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'orders.view', 'admin.orders.list')) {
            return $denied;
        }
        $data = $request->validate([
            'status' => ['nullable', Rule::in([Order::STATUS_PENDING_PAYMENT, Order::STATUS_PAID, Order::STATUS_PAYMENT_FAILED, Order::STATUS_EXPIRED, Order::STATUS_PAYMENT_REVIEW, Order::STATUS_CANCELLED, Order::STATUS_REFUNDED])],
            'q' => ['nullable', 'string', 'max:20'],
            'organizer_id' => ['nullable', 'uuid', Rule::exists('organizers', 'id')],
            'event_id' => ['nullable', 'uuid', Rule::exists('events', 'id')],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $query = $this->sales->ordersQuery(null);
        if (! empty($data['status'])) {
            $query->where('o.status', $data['status']);
        }
        $q = strtoupper(trim((string) ($data['q'] ?? '')));
        if ($q !== '') {
            // An exact code is the search: an order code, or a ticket code that belongs to the order.
            $query->where(fn ($w) => $w->where('o.public_code', $q)
                ->orWhereExists(fn ($t) => $t->from('tickets')->whereColumn('tickets.order_id', 'o.id')->where('tickets.public_code', $q)));
        }
        // Per-organizer totals over the status/search filters, before the organizer filter narrows the list:
        // the dropdown source — it must still offer every organizer the other filters match.
        $totals = $this->sales->organizerTotals(clone $query);
        if (! empty($data['organizer_id'])) {
            $query->where('e.organizer_id', $data['organizer_id']);
        }
        if (! empty($data['event_id'])) {
            $query->where('o.event_id', $data['event_id']);
        }
        if (! empty($data['from'])) {
            $query->where('o.created_at', '>=', self::dateBound($data['from'], false));
        }
        if (! empty($data['to'])) {
            $query->where('o.created_at', '<=', self::dateBound($data['to'], true));
        }
        // Brief F point 13: the summary is computed from this exact filtered query, so it always
        // matches the rows below it — whatever filters are on.
        $summary = $this->sales->ordersSummary(clone $query);
        // Brief G item 5 (§F defect 1): the displayed per-organizer breakdown is computed from the
        // SAME exact filtered query as the summary — not the wider dropdown set above — so the
        // breakdown can never contradict the header total under an event/date/organizer filter.
        $breakdown = $this->sales->organizerTotals(clone $query);
        $page = $query->paginate($data['per_page'] ?? 25);

        return response()->json([
            'data' => collect($page->items())->map(fn ($r) => SalesReadModel::presentOrder($r))->all(),
            'organizer_totals' => $totals,
            'organizer_breakdown' => $breakdown,
            'summary' => $summary,
            'meta' => $this->meta($page),
        ]);
    }

    public function analytics(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'orders.view', 'admin.analytics.list')) {
            return $denied;
        }
        $data = $request->validate([
            'view' => ['nullable', Rule::in(['event', 'organizer'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $view = $data['view'] ?? 'event';
        $perPage = (int) ($data['per_page'] ?? 25);
        $page = (int) ($data['page'] ?? 1);
        $out = $view === 'organizer'
            ? $this->sales->analyticsByOrganizer(null, $page, $perPage)
            : $this->sales->analyticsByEvent(null, $page, $perPage);

        return response()->json([
            'view' => $view,
            'data' => $out['data'],
            'meta' => $out['meta'],
        ]);
    }

    /**
     * Brief G item 21 (§N1): the platform-wide daily sales series behind the admin #analytics day-wise view
     * and bar chart. Same read model and same definitions as GET /api/organizer/sales (daily gross from
     * PAID orders only, bucketed by paid date in Asia/Dhaka, every day of the window present); the scope
     * here is platform-wide (null) and an optional ?event= narrows the series to that one event.
     */
    public function sales(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'orders.view', 'admin.sales.list')) {
            return $denied;
        }
        $data = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:90'],
            'event' => ['nullable', 'uuid', Rule::exists('events', 'id')],
        ]);
        $days = (int) ($data['days'] ?? 30);
        $eventId = $data['event'] ?? null;
        $series = $this->sales->dailyGross(null, $days, $eventId);

        return response()->json(['data' => [
            'days' => $days,
            'event_id' => $eventId,
            'time_zone' => SalesReadModel::ZONE,
            'currency' => 'BDT',
            'series' => $series,
            'total_minor' => array_sum(array_column($series, 'gross_minor')),
            'source' => 'paid orders (orders.status = paid), bucketed by paid date',
        ]]);
    }

    public function events(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'events.search', 'admin.events.list')) {
            return $denied;
        }
        $data = $request->validate([
            'status' => ['nullable', Rule::in([Event::STATUS_DRAFT, Event::STATUS_PUBLISHED, Event::STATUS_CANCELLED])],
            'q' => ['nullable', 'string', 'max:100'],
            // Brief N item 3: organizer filter — dropdown id and/or typed name/email search.
            'organizer_id' => ['nullable', 'uuid', Rule::exists('organizers', 'id')],
            'organizer_q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $query = $this->sales->eventsQuery(null);
        if (! empty($data['organizer_id'])) {
            $query->where('e.organizer_id', $data['organizer_id']);
        } elseif (trim((string) ($data['organizer_q'] ?? '')) !== '') {
            // Search without a picked organizer narrows to every organizer it matches.
            $ids = array_column($this->sales->organizerOptions($data['organizer_q']), 'id');
            $query->whereIn('e.organizer_id', $ids ?: ['']);
        }
        if (! empty($data['status'])) {
            $query->where('e.status', $data['status']);
        }
        $q = trim((string) ($data['q'] ?? ''));
        if ($q !== '') {
            // Bound parameter, read-only admin search: a % or _ typed here only widens the match.
            $like = '%'.$q.'%';
            $query->where(fn ($w) => $w->where('e.title', 'like', $like)->orWhere('e.public_code', strtoupper($q)));
        }
        $page = $query->paginate($data['per_page'] ?? 25);

        return response()->json([
            'data' => collect($page->items())->map(fn ($r) => SalesReadModel::presentEvent($r))->all(),
            // Dropdown source: organizers matching the typed search (all when blank).
            'organizers' => $this->sales->organizerOptions($data['organizer_q'] ?? null),
            'meta' => $this->meta($page) + [
                'published_now' => Event::query()->where('status', Event::STATUS_PUBLISHED)->where('ends_at', '>', now())->count(),
                'source' => 'GET /api/admin/events (all events, cancelled included)',
            ],
        ]);
    }

    public function organizers(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'admin.users.view', 'admin.organizers.list')) {
            return $denied;
        }
        $data = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($data['per_page'] ?? 25);
        $current = (int) ($data['page'] ?? 1);
        $out = $this->sales->organizers($current, $perPage);

        return response()->json([
            'data' => $out['data'],
            'meta' => ['current_page' => $current, 'last_page' => max(1, (int) ceil($out['total'] / $perPage)), 'per_page' => $perPage, 'total' => $out['total']],
        ]);
    }

    public function scans(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'events.view', 'admin.scans.list')) {
            return $denied;
        }
        $data = $request->validate(['limit' => ['nullable', 'integer', 'min:1', 'max:50']]);

        return response()->json(['data' => $this->sales->recentScans(null, (int) ($data['limit'] ?? 10))]);
    }

    private function deny(Request $request, string $grant, string $action): ?JsonResponse
    {
        $user = $request->user();
        // Admin-role accounts only: orders.view / events.view are organizer defaults too, so the platform-wide
        // grant alone is not enough — the account must also be a Super Admin or hold the Admin role.
        $admin = $this->access->isSuperAdmin($user) || $this->access->hasRole($user, Role::ADMIN);
        if ($admin && $this->access->can($user, $grant, null)) {
            return null;
        }
        $this->audit->record('admin.access_denied', 'denied', $user->id, 'admin', null, [
            'reason' => 'admin_grant_required', 'action' => $action, 'grant' => $grant,
        ]);

        return response()->json(['message' => 'Forbidden.'], 403);
    }

    private function meta(LengthAwarePaginator $page): array
    {
        return ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()];
    }

    /**
     * A date filter bound: a date-only value covers that whole UTC day (the same convention
     * ActivityQuery uses for audit dates); a datetime with an offset is converted to UTC.
     */
    private static function dateBound(string $value, bool $end): string
    {
        $dateOnly = (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $value);
        $at = $dateOnly ? Carbon::parse($value, 'UTC') : \App\Support\Utc::parse($value);
        if ($dateOnly) {
            $at = $end ? $at->endOfDay() : $at->startOfDay();
        }

        return $at->format('Y-m-d H:i:s');
    }
}
