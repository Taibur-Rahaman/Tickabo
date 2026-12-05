<?php

namespace App\Modules\Events\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Orders\Models\Order;
use App\Modules\Validation\Models\ValidationEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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
    public function __construct(private readonly AccessControl $access, private readonly AuditLogger $audit) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $scope = $this->access->organizerScope($user, 'events.view');
        if ($scope === []) {
            $this->audit->record('organizer.access_denied', 'denied', $user->id, 'organizer', null, ['action' => 'stats.view']);

            return response()->json(['message' => 'Forbidden.'], 403);
        }

        // One subquery carries the scope into every count, so no count can leak
        // another organizer's events. Null scope (super admin) means "all events".
        $events = Event::query()->when($scope !== null, fn ($q) => $q->whereIn('organizer_id', $scope));
        $eventIds = (clone $events)->select('id');

        $total = (clone $events)->count();
        $published = (clone $events)->where('status', Event::STATUS_PUBLISHED)->count();
        $draft = (clone $events)->where('status', Event::STATUS_DRAFT)->count();
        $upcoming = (clone $events)
            ->where('status', Event::STATUS_PUBLISHED)
            ->where('starts_at', '>', now())
            ->count();

        $sold = (int) DB::table('ticket_types')->whereIn('event_id', $eventIds)->sum('sold_quantity');
        $revenue = (int) DB::table('orders')
            ->whereIn('event_id', $eventIds)
            ->where('status', Order::STATUS_PAID)
            ->sum('total_minor');
        $admitted = (int) DB::table('validation_events')
            ->whereIn('event_id', $eventIds)
            ->where('result', ValidationEvent::RESULT_VALID)
            ->whereNotNull('authoritative_ticket_id')
            ->distinct()
            ->count('authoritative_ticket_id');

        return response()->json(['data' => [
            'events_total' => $total,
            'events_published' => $published,
            'events_draft' => $draft,
            'events_upcoming' => $upcoming,
            'tickets_sold' => $sold,
            'revenue_paid_minor' => $revenue,
            'revenue_currency' => 'BDT',
            'tickets_admitted' => $admitted,
            // Null while nothing is sold: no rate exists yet, so none is shown.
            'check_in_rate' => $sold > 0 ? round($admitted / $sold, 4) : null,
        ]]);
    }
}
