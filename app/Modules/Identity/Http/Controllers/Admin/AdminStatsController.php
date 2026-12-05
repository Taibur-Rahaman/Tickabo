<?php

namespace App\Modules\Identity\Http\Controllers\Admin;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventApprovalRequest;
use App\Modules\Identity\Models\OrganizerApplication;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\UserRoleAssignment;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Orders\Services\SalesReadModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 4 slice 1 — admin dashboard KPI counts (real counts only).
 * One small endpoint behind the dashboard's KPI cards. Each metric is returned only when
 * the caller holds that metric's own grant (the same grant its source list endpoint
 * requires); a metric the caller may not see comes back null and the dashboard hides that
 * card. The caller needs at least one of the grants, else 403.
 *
 * Phase 4 wholesale panel (Brief B §3A): orders + gross revenue now come from the shared
 * SalesReadModel (the same read the organizer dashboard uses, and the same rows GET
 * /api/admin/orders lists). They need a PLATFORM-WIDE orders.view grant; an organizer's
 * scoped orders.view does not count. Gross revenue = paid orders only.
 *
 *  GET /api/admin/stats
 */
final class AdminStatsController
{
    public function __construct(
        private readonly AccessControl $access,
        private readonly AuditLogger $audit,
        private readonly SalesReadModel $sales,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = [
            // Events the admin list can show: everything except cancelled (same
            // source rule as GET /api/admin/homepage/events, MISMATCH-018).
            'events' => $this->access->can($user, 'events.search', null)
                ? Event::query()->where('status', '!=', Event::STATUS_CANCELLED)->count()
                : null,
            // People holding an active organizer role (same grant as the users list).
            'organizers' => $this->access->can($user, 'admin.users.view', null)
                ? UserRoleAssignment::query()->active()
                    ->whereHas('role', fn ($q) => $q->where('key', Role::ORGANIZER))
                    ->distinct()->count('user_id')
                : null,
            'pending_event_approvals' => $this->access->can($user, 'events.approval', null)
                ? EventApprovalRequest::query()->where('status', EventApprovalRequest::STATUS_PENDING)->count()
                : null,
            'pending_organizer_applications' => $this->access->can($user, 'organizer.applications.review', null)
                ? OrganizerApplication::query()->where('status', OrganizerApplication::STATUS_PENDING)->count()
                : null,
            'orders_paid' => null,
            'gross_revenue_minor' => null,
            'tickets_sold' => null,
        ];
        // An Admin-role grant only: orders.view is an organizer default too, so the role is checked as well.
        if (($this->access->isSuperAdmin($user) || $this->access->hasRole($user, Role::ADMIN)) && $this->access->can($user, 'orders.view', null)) {
            $t = $this->sales->totals(null);
            $data['orders_paid'] = $t['orders_paid'];
            $data['gross_revenue_minor'] = $t['revenue_paid_minor'];
            $data['tickets_sold'] = $t['tickets_sold'];
        }

        if (! in_array(true, array_map(fn ($v) => $v !== null, array_values($data)), true)) {
            $this->audit->record('admin.stats', 'denied', $user->id, 'admin_stats', null,
                ['reason' => 'missing_permission', 'action' => 'admin.stats.show']);

            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return response()->json(['data' => $data]);
    }
}
