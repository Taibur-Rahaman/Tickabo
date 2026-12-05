<?php

namespace App\Modules\Identity\Http\Controllers\Admin;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventApprovalRequest;
use App\Modules\Identity\Models\OrganizerApplication;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\UserRoleAssignment;
use App\Modules\Identity\Services\AccessControl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 4 slice 1 — admin dashboard KPI counts (real counts only).
 * One small endpoint behind the dashboard's "At a glance" cards. Each metric is
 * returned only when the caller holds that metric's own grant (the same grant its
 * source list endpoint requires); a metric the caller may not see comes back null
 * and the dashboard hides that card. No orders or revenue figure is returned here:
 * there is no admin orders endpoint (D-A16), so that card is left out rather than
 * faked. The caller needs at least one of the four grants, else 403.
 *
 *  GET /api/admin/stats
 */
final class AdminStatsController
{
    public function __construct(
        private readonly AccessControl $access,
        private readonly AuditLogger $audit,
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
        ];

        if (! in_array(true, array_map(fn ($v) => $v !== null, array_values($data)), true)) {
            $this->audit->record('admin.stats', 'denied', $user->id, 'admin_stats', null,
                ['reason' => 'missing_permission', 'action' => 'admin.stats.show']);

            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return response()->json(['data' => $data]);
    }
}
