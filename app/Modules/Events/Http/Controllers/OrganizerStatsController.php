<?php

namespace App\Modules\Events\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Orders\Services\SalesReadModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 4 first slice (organizer dashboard): the KPI cards on GET /organizer.
 *
 * GET /api/organizer/stats — real counts only, scoped to the signed-in organizer's
 * own events (the same organizerScope rule as the event list). No demo data, no
 * invented balance: revenue is the sum of PAID orders only (pending, failed,
 * expired, review, cancelled and refunded orders contribute nothing), tickets sold
 * is the inventory sold_quantity sum, and the check-in rate is admitted distinct
 * tickets over tickets sold — null while nothing is sold, never a made-up percent.
 * v1 is BDT-only, so revenue_currency is always 'BDT'.
 *
 * A super admin (scope null) sees platform-wide numbers; an organizer with no
 * active membership gets 403 + an audit row, like the orders list.
 */
final class OrganizerStatsController
{
    public function __construct(
        private readonly AccessControl $access,
        private readonly AuditLogger $audit,
        private readonly SalesReadModel $sales,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $scope = $this->access->organizerScope($user, 'events.view');
        if ($scope === []) {
            $this->audit->record('organizer.access_denied', 'denied', $user->id, 'organizer', null, ['action' => 'stats.view']);

            return response()->json(['message' => 'Forbidden.'], 403);
        }

        // Phase 4 (Brief B §3C): the counts come from the shared read model the admin panel uses too, so both
        // dashboards compute every number the same way. The scope carries into every count (null = all events).
        $t = $this->sales->totals($scope);
        $sold = $t['tickets_sold'];
        $admitted = $t['tickets_admitted'];

        return response()->json(['data' => [
            'events_total' => $t['events_total'],
            'events_published' => $t['events_published'],
            'events_draft' => $t['events_draft'],
            'events_upcoming' => $t['events_upcoming'],
            // Brief F point 6c: every order, not just paid ones — the sidebar Orders badge
            // shows this number so it matches the Orders page header count.
            'orders_total' => $t['orders_total'],
            'orders_paid' => $t['orders_paid'],
            'tickets_sold' => $sold,
            'revenue_paid_minor' => $t['revenue_paid_minor'],
            'revenue_currency' => 'BDT',
            'tickets_admitted' => $admitted,
            // Null while nothing is sold: no rate exists yet, so none is shown.
            'check_in_rate' => $sold > 0 ? round($admitted / $sold, 4) : null,
        ]]);
    }
}
