<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Orders\Services\SalesReadModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 4 wholesale organizer dashboard (Brief B §3B): the overview's sales chart, category breakdown and gate scan
 * activity, for the signed-in organizer's OWN events only. Same SalesReadModel the admin panel reads, so a sale or a
 * scan shows the same in both panels.
 *
 *  GET /api/organizer/sales          ?days=1..90 (default 30): daily gross from PAID orders (every day present, 0 when
 *                                    nothing sold) + ticket categories with capacity and sold. Scope: orders.view.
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
        $data = $request->validate(['days' => ['nullable', 'integer', 'min:1', 'max:90']]);
        $days = (int) ($data['days'] ?? 30);
        $series = $this->sales->dailyGross($scope, $days);

        return response()->json(['data' => [
            'days' => $days,
            'time_zone' => SalesReadModel::ZONE,
            'currency' => 'BDT',
            'series' => $series,
            'total_minor' => array_sum(array_column($series, 'gross_minor')),
            'categories' => $this->sales->categories($scope),
            'source' => 'paid orders (orders.status = paid), bucketed by paid date',
        ]]);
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
