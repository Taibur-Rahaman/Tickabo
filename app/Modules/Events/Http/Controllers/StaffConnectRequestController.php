<?php

namespace App\Modules\Events\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Events\Models\StaffConnectRequest;
use App\Modules\Events\Services\OrganizerEventAccess;
use App\Modules\Events\Services\StaffConnectService;
use App\Modules\Identity\Services\AccessControl;
use App\Support\PublicCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * OD-047: answering staff connect requests.
 *
 * Organizer (own events, staff.manage; same access rule and 403 convention as the staff endpoints):
 *  GET  /api/organizer/connect-requests[?code=SC-XXXXXX]
 *       the dashboard inbox: the same visible rows as the per-event list, across ALL of the organizer's own
 *       events, read-only. Brief H H-D1: a first-timer's request from plain /scanner (no event named) is listed
 *       here as an unaddressed request — the organizer picks one of their own events + a gate to answer it
 *       (the inbox already has the event/gate pickers for "No event yet"). Answering still happens through
 *       the per-event approve/decline endpoints below.
 *       Brief H H-D1 v2: two guards on the unaddressed pool — an organizer declining an unaddressed request
 *       declines only for their own scope (the request stays pending for every other organizer), and an
 *       unaddressed request shows a masked email and no device detail until it is approved. The admin list
 *       is untouched by either guard.
 *  GET  /api/organizer/events/{event}/connect-requests[?code=SC-XXXXXX]
 *       also lists unaddressed requests (Brief H H-D1), so the organizer can claim one from the event's
 *       Staff tab with that event's gate.
 *  POST /api/organizer/events/{event}/connect-requests/{connectRequest}/approve   { gate_id, code? }
 *  POST /api/organizer/events/{event}/connect-requests/{connectRequest}/decline   { reason?, code? }
 * A request the organizer may not see answers 404, exactly like one that does not exist.
 *
 * Admin (Super Admin, or an Admin with the PLATFORM-WIDE staff.manage grant; 403 + audit otherwise):
 *  GET  /api/admin/staff-connect-requests
 *  GET  /api/admin/staff-connect-requests/gates?event=EV-XXXXXX      the event's gates, to pick one
 *  POST /api/admin/staff-connect-requests/{connectRequest}/approve   { event, gate_id }
 *  POST /api/admin/staff-connect-requests/{connectRequest}/decline   { reason? }
 */
final class StaffConnectRequestController
{
    public function __construct(
        private readonly OrganizerEventAccess $events,
        private readonly StaffConnectService $connect,
        private readonly AccessControl $access,
        private readonly AuditLogger $audit,
    ) {}

    // ---- Organizer: own events only ----

    /** The dashboard inbox (Phase 4, read-only): visible requests across all of the organizer's own events. */
    public function inbox(Request $request): JsonResponse
    {
        $user = $request->user();
        // The organizer's grant is staff.manage (same permission as the per-event list; 'staff.connect.list'
        // is only the audit action label there, not a permission the role holds).
        $scope = $this->access->organizerScope($user, 'staff.manage');
        if ($scope === []) {
            $this->audit->record('organizer.access_denied', 'denied', $user->id, 'staff_connect_request', null, ['action' => 'staff.connect.inbox']);

            return response()->json(['message' => 'Forbidden.'], 403);
        }
        $data = $request->validate(['code' => ['nullable', 'string', 'max:20']]);
        $code = $data['code'] ?? null;
        $rows = $this->connect->visibleForOrganizer($scope, $code)->limit(100)->get();
        $normalized = StaffConnectService::normalizeCode($code);

        return response()->json([
            'data' => StaffConnectService::presentMany($rows, true),
            'meta' => [
                // Null when no code was sent; otherwise whether that code found a waiting request.
                'code_found' => $code === null ? null : ($normalized !== null && $rows->contains('ref_code', $normalized)),
            ],
        ]);
    }

    public function index(Request $request, string $event): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'staff.manage', 'staff.connect.list');
        $data = $request->validate(['code' => ['nullable', 'string', 'max:20']]);
        $code = $data['code'] ?? null;
        $rows = $this->connect->visibleFor($model, $code)->limit(100)->get();
        $normalized = StaffConnectService::normalizeCode($code);

        return response()->json([
            'data' => StaffConnectService::presentMany($rows, true),
            'meta' => [
                // Null when no code was sent; otherwise whether that code found a waiting request.
                'code_found' => $code === null ? null : ($normalized !== null && $rows->contains('ref_code', $normalized)),
                // The scanner link that addresses a person's request to this event (ids are not secrets).
                'staff_link' => rtrim((string) config('app.url'), '/').'/scanner?event='.$model->id,
            ],
        ]);
    }

    public function approve(Request $request, string $event, string $connectRequest): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'staff.manage', 'staff.connect.approve');
        $data = $request->validate(['gate_id' => ['required', 'uuid'], 'code' => ['nullable', 'string', 'max:20']]);
        $target = $this->connect->findVisible($model, $connectRequest, $data['code'] ?? null);
        abort_unless($target !== null, 404);
        $approved = $this->connect->approve($target, $request->user(), $model, $data['gate_id'], false);

        return response()->json(['data' => StaffConnectService::presentMany([$approved], true)[0]]);
    }

    public function decline(Request $request, string $event, string $connectRequest): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'staff.manage', 'staff.connect.decline');
        $data = $request->validate(['reason' => ['nullable', 'string', 'min:3', 'max:500'], 'code' => ['nullable', 'string', 'max:20']]);
        $target = $this->connect->findVisible($model, $connectRequest, $data['code'] ?? null);
        abort_unless($target !== null, 404);
        // Brief H H-D1 v2: the declining organizer scope is this event's organizer — an unaddressed request
        // declined here is hidden only for that organizer.
        $declined = $this->connect->decline($target, $request->user(), $data['reason'] ?? null, false, $model->organizer_id);

        return response()->json(['data' => StaffConnectService::presentMany([$declined], true)[0]]);
    }

    // ---- Admin: every request ----

    public function adminIndex(Request $request): JsonResponse
    {
        if ($denied = $this->requirePlatformGrant($request, 'staff.connect.list')) {
            return $denied;
        }
        $data = $request->validate(['per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $page = $this->connect->openForAdmin()->paginate($data['per_page'] ?? 25);

        return response()->json([
            'data' => StaffConnectService::presentMany($page->items()),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function adminGates(Request $request): JsonResponse
    {
        if ($denied = $this->requirePlatformGrant($request, 'staff.connect.gates')) {
            return $denied;
        }
        $data = $request->validate(['event' => ['required', 'string', 'max:64']]);
        $event = $this->adminEvent($data['event']);
        $gates = Gate::query()->where('event_id', $event->id)->orderBy('name')->get(['id', 'name', 'status']);

        return response()->json(['data' => [
            'event' => ['id' => $event->id, 'code' => $event->public_code, 'title' => $event->title, 'status' => $event->status, 'ends_at' => $event->ends_at?->toIso8601ZuluString()],
            'gates' => $gates->map(fn (Gate $g) => ['id' => $g->id, 'name' => $g->name, 'status' => $g->status])->all(),
        ]]);
    }

    public function adminApprove(Request $request, string $connectRequest): JsonResponse
    {
        if ($denied = $this->requirePlatformGrant($request, 'staff.connect.approve', $connectRequest)) {
            return $denied;
        }
        $data = $request->validate(['event' => ['required', 'string', 'max:64'], 'gate_id' => ['required', 'uuid']]);
        $target = $this->adminRequest($connectRequest);
        $approved = $this->connect->approve($target, $request->user(), $this->adminEvent($data['event']), $data['gate_id'], true);

        return response()->json(['data' => StaffConnectService::presentMany([$approved])[0]]);
    }

    public function adminDecline(Request $request, string $connectRequest): JsonResponse
    {
        if ($denied = $this->requirePlatformGrant($request, 'staff.connect.decline', $connectRequest)) {
            return $denied;
        }
        $data = $request->validate(['reason' => ['nullable', 'string', 'min:3', 'max:500']]);
        $declined = $this->connect->decline($this->adminRequest($connectRequest), $request->user(), $data['reason'] ?? null, true);

        return response()->json(['data' => StaffConnectService::presentMany([$declined])[0]]);
    }

    /** Admin routes need Super Admin or a PLATFORM-WIDE staff.manage grant; organizer-scoped grants don't count. */
    private function requirePlatformGrant(Request $request, string $action, ?string $resourceId = null): ?JsonResponse
    {
        if ($this->access->can($request->user(), 'staff.manage', null)) {
            return null;
        }
        $this->audit->record('admin.'.$action, 'denied', $request->user()->id, 'staff_connect_request', Str::isUuid((string) $resourceId) ? $resourceId : null, ['reason' => 'missing_permission']);

        return response()->json(['message' => 'Forbidden.'], 403);
    }

    private function adminRequest(string $id): StaffConnectRequest
    {
        abort_unless(Str::isUuid($id), 404);

        return StaffConnectRequest::query()->findOrFail($id);
    }

    /** The admin names the event by its public code (EV-XXXXXX, any letter case) or by its id. Unknown: 404. */
    private function adminEvent(string $event): Event
    {
        $code = strtoupper(trim($event));
        if (PublicCode::isValid('EV', 6, $code)) {
            return Event::query()->where('public_code', $code)->firstOrFail();
        }
        abort_unless(Str::isUuid($event), 404);

        return Event::query()->findOrFail($event);
    }
}
