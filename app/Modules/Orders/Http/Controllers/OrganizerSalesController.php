<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Orders\Services\SalesReadModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Phase 4 wholesale organizer dashboard (Brief B §3B): the overview's sales chart, category breakdown and gate scan
 * activity, for the signed-in organizer's OWN events only. Same SalesReadModel the admin panel reads, so a sale or a
 * scan shows the same in both panels.
 *
 *  GET /api/organizer/sales          ?days=1..90 (default 30): daily gross from PAID orders (every day present, 0 when
 *                                    nothing sold) + ticket categories with capacity and sold. Scope: orders.view.
 *                                    Brief F point 1: ?event=<uuid> narrows the series and the categories to that
 *                                    one own event (day-wise view for one event).
 *  GET /api/organizer/analytics      ?view=event (default): per-event rows — tickets sold, revenue (paid orders
 *                                    only), check-ins and gate usage — for the organizer's own events (Brief F
 *                                    point 1, event-wise view). Same read model as GET /api/admin/analytics.
 *  GET /api/organizer/recent-scans   ?limit=1..50 (default 10): the latest gate scans. Scope: events.view.
 *
 * An organizer with no active membership gets 403 + an audit row, like the orders list. A Super Admin's scope is
 * platform-wide (null), as on GET /api/organizer/stats.
 */
final class OrganizerSalesController
{
    public function __construct(
        private readonly AccessControl $access,
        private readonly AuditLogger $audit,
        private readonly SalesReadModel $sales,
    ) {}

    public function sales(Request $request): JsonResponse
    {
        $user = $request->user();
        $scope = $this->access->organizerScope($user, 'orders.view');
        if ($scope === []) {
            $this->audit->record('organizer.access_denied', 'denied', $user->id, 'order', null, ['action' => 'sales.view']);

            return response()->json(['message' => 'Forbidden.'], 403);
        }
        $data = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:90'],
            'event' => ['nullable', 'uuid', Rule::exists('events', 'id')],
        ]);
        $days = (int) ($data['days'] ?? 30);
        $eventId = $this->ownEventId($scope, $data['event'] ?? null);
        if ($eventId === false) {
            $this->audit->record('organizer.access_denied', 'denied', $user->id, 'event', $data['event'], ['action' => 'sales.view']);

            return response()->json(['message' => 'Forbidden.'], 403);
        }
        $series = $this->sales->dailyGross($scope, $days, $eventId);

        return response()->json(['data' => [
            'days' => $days,
            'event_id' => $eventId,
            'time_zone' => SalesReadModel::ZONE,
            'currency' => 'BDT',
            'series' => $series,
            'total_minor' => array_sum(array_column($series, 'gross_minor')),
            'categories' => $this->sales->categories($scope, 50, $eventId),
            'source' => 'paid orders (orders.status = paid), bucketed by paid date',
        ]]);
    }

    public function analytics(Request $request): JsonResponse
    {
        $user = $request->user();
        $scope = $this->access->organizerScope($user, 'orders.view');
        if ($scope === []) {
            $this->audit->record('organizer.access_denied', 'denied', $user->id, 'order', null, ['action' => 'analytics.view']);

            return response()->json(['message' => 'Forbidden.'], 403);
        }
        $data = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $out = $this->sales->analyticsByEvent($scope, (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 25));

        return response()->json([
            'view' => 'event',
            'data' => $out['data'],
            'meta' => $out['meta'],
        ]);
    }

    /**
     * Resolve an ?event= uuid to an event id the caller may see, or null when no event was asked for.
     * Returns false when the event belongs to another organizer (403, not 404: the id came from the
     * caller's own event list, so there is nothing to hide — the same rule the orders list uses).
     * A uuid that names no event at all is rejected by validation before this runs.
     */
    private function ownEventId(?array $scope, ?string $eventId): string|false|null
    {
        if ($eventId === null || $scope === null) {
            return $eventId;
        }
        $organizerId = \App\Modules\Events\Models\Event::query()->whereKey($eventId)->value('organizer_id');

        return $organizerId !== null && in_array($organizerId, $scope, true) ? $eventId : false;
    }

    public function recentScans(Request $request): JsonResponse
    {
        $user = $request->user();
        $scope = $this->access->organizerScope($user, 'events.view');
        if ($scope === []) {
            $this->audit->record('organizer.access_denied', 'denied', $user->id, 'organizer', null, ['action' => 'scans.recent']);

            return response()->json(['message' => 'Forbidden.'], 403);
        }
        $data = $request->validate(['limit' => ['nullable', 'integer', 'min:1', 'max:50']]);

        return response()->json(['data' => $this->sales->recentScans($scope, (int) ($data['limit'] ?? 10))]);
    }
}
