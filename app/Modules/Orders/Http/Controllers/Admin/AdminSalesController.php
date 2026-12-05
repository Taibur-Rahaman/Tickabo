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
use Illuminate\Validation\Rule;

/**
 * Phase 4 wholesale admin panel (Brief B §3A): the platform-wide lists the new admin panel needs and the backend
 * did not have. All four read through SalesReadModel, the same read spine the organizer dashboard uses, so an
 * order, event or scan shows the same state in both panels. Read-only: no route here changes anything.
 *
 *  GET /api/admin/orders       every order (newest first). Platform-wide orders.view grant.
 *                               ?status= one order status, ?q= an order code (OR-…) or a ticket code (TK-…).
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
        $page = $query->paginate($data['per_page'] ?? 25);

        return response()->json([
            'data' => collect($page->items())->map(fn ($r) => SalesReadModel::presentOrder($r))->all(),
            'meta' => $this->meta($page),
        ]);
    }

    public function events(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'events.search', 'admin.events.list')) {
            return $denied;
        }
        $data = $request->validate([
            'status' => ['nullable', Rule::in([Event::STATUS_DRAFT, Event::STATUS_PUBLISHED, Event::STATUS_CANCELLED])],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $query = $this->sales->eventsQuery(null);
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
}
