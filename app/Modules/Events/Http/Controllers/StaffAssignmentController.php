<?php

namespace App\Modules\Events\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\StaffAssignment;
use App\Modules\Events\Services\OrganizerEventAccess;
use App\Modules\Events\Services\StaffAssignmentService;
use App\Modules\Events\Services\StaffFreezeService;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AccessControl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Organizer (own events) and Admin (platform-wide staff.manage grant) management of staff assignments. */
final class StaffAssignmentController
{
    public function __construct(
        private readonly OrganizerEventAccess $events,
        private readonly StaffAssignmentService $assignments,
        private readonly AccessControl $access,
        private readonly AuditLogger $audit,
        private readonly StaffFreezeService $freeze,
    ) {}

    public function index(Request $request, string $event): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'staff.manage', 'staff.list');
        $data = $request->validate(['per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);

        return $this->listing($this->query()->where('a.event_id', $model->id), $data['per_page'] ?? 50);
    }

    public function store(Request $request, string $event): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'staff.manage', 'staff.assign');
        $data = $request->validate([
            'user_id' => ['required', 'uuid'],
            'gate_id' => ['required', 'uuid'],
            'device_id' => ['required', 'uuid'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
        ]);
        $assignment = $this->assignments->assign($model, $request->user(), $data['user_id'], $data['gate_id'], $data['device_id'], $data['starts_at'] ?? null, $data['ends_at'] ?? null);

        return response()->json(['data' => $this->row($this->query()->where('a.id', $assignment->id)->first())], 201);
    }

    public function revoke(Request $request, string $event, string $assignment): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'staff.manage', 'staff.revoke');
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        abort_unless(Str::isUuid($assignment), 404);
        $target = StaffAssignment::query()->where('event_id', $model->id)->findOrFail($assignment); // other event's row => 404
        $this->assignments->revoke($target, $request->user(), $data['reason']);

        return response()->json(['data' => $this->row($this->query()->where('a.id', $target->id)->first())]);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        if ($denied = $this->requirePlatformGrant($request, 'staff.list')) {
            return $denied;
        }
        $data = $request->validate([
            'event' => ['nullable', 'uuid'],
            'user' => ['nullable', 'uuid'],
            'status' => ['nullable', 'in:active,revoked'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $query = $this->query();
        foreach (['event' => 'a.event_id', 'user' => 'a.user_id', 'status' => 'a.status'] as $param => $col) {
            if (! empty($data[$param])) {
                $query->where($col, $data[$param]);
            }
        }

        return $this->listing($query, $data['per_page'] ?? 50);
    }

    public function adminRevoke(Request $request, string $assignment): JsonResponse
    {
        abort_unless(Str::isUuid($assignment), 404);
        $target = StaffAssignment::query()->findOrFail($assignment);
        if ($denied = $this->requirePlatformGrant($request, 'staff.revoke', $target->id)) {
            return $denied;
        }
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $this->assignments->revoke($target, $request->user(), $data['reason']);

        return response()->json(['data' => $this->row($this->query()->where('a.id', $target->id)->first())]);
    }

    /** Brief M: organizer freezes/unfreezes staff of their OWN event only. Nothing is deleted. */
    public function freeze(Request $request, string $event, string $assignment): JsonResponse
    {
        return $this->setFrozen($request, $event, $assignment, true);
    }

    public function unfreeze(Request $request, string $event, string $assignment): JsonResponse
    {
        return $this->setFrozen($request, $event, $assignment, false);
    }

    private function setFrozen(Request $request, string $event, string $assignment, bool $freeze): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'staff.manage', $freeze ? 'staff.freeze' : 'staff.unfreeze');
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'auto_freeze_days' => ['nullable', 'integer', 'min:0', 'max:365'],
        ]);
        abort_unless(Str::isUuid($assignment), 404);
        $target = StaffAssignment::query()->where('event_id', $model->id)->findOrFail($assignment);
        if (array_key_exists('auto_freeze_days', $data)) {
            $target->forceFill(['auto_freeze_days' => $data['auto_freeze_days']])->save();
        }
        $staff = User::query()->findOrFail($target->user_id);
        $freeze
            ? $this->freeze->freeze($staff, $request->user(), $data['reason'] ?? 'Frozen by the organizer.')
            : $this->freeze->unfreeze($staff, $request->user());

        return response()->json(['data' => ['user_id' => $staff->id, 'staff_frozen' => $staff->refresh()->isStaffFrozen(),
            'auto_freeze_days' => $target->auto_freeze_days]]);
    }

    /** Brief M: admin freezes/unfreezes any staff account (platform staff.manage grant). */
    public function adminFreeze(Request $request, string $user): JsonResponse
    {
        return $this->adminSetFrozen($request, $user, true);
    }

    public function adminUnfreeze(Request $request, string $user): JsonResponse
    {
        return $this->adminSetFrozen($request, $user, false);
    }

    private function adminSetFrozen(Request $request, string $user, bool $freeze): JsonResponse
    {
        abort_unless(Str::isUuid($user), 404);
        if ($denied = $this->requirePlatformGrant($request, $freeze ? 'staff.freeze' : 'staff.unfreeze', $user)) {
            return $denied;
        }
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $staff = User::query()->findOrFail($user);
        $freeze
            ? $this->freeze->freeze($staff, $request->user(), $data['reason'] ?? 'Frozen by Tickabo admin.')
            : $this->freeze->unfreeze($staff, $request->user());

        return response()->json(['data' => ['user_id' => $staff->id, 'staff_frozen' => $staff->refresh()->isStaffFrozen()]]);
    }

    /** Admin routes need Super Admin or a PLATFORM-WIDE staff.manage grant; organizer-scoped grants don't count. */
    private function requirePlatformGrant(Request $request, string $action, ?string $resourceId = null): ?JsonResponse
    {
        if ($this->access->can($request->user(), 'staff.manage', null)) {
            return null;
        }
        $this->audit->record('admin.'.$action, 'denied', $request->user()->id, 'staff_assignment', $resourceId, ['reason' => 'missing_permission']);

        return response()->json(['message' => 'Forbidden.'], 403);
    }

    private function query()
    {
        return DB::table('staff_assignments as a')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->join('gates as g', 'g.id', '=', 'a.gate_id')
            ->leftJoin('devices as d', 'd.id', '=', 'a.device_id')
            ->join('events as e', 'e.id', '=', 'a.event_id')
            ->select(['a.id', 'a.status', 'a.starts_at', 'a.ends_at', 'a.revoked_at', 'a.created_at',
                'e.id as event_id', 'e.public_code as event_code', 'e.title as event_title',
                'u.id as user_id', 'u.name as user_name', 'u.email as user_email', 'u.staff_frozen_at', 'a.auto_freeze_days',
                'g.id as gate_id', 'g.name as gate_name', 'd.id as device_id', 'd.name as device_name', 'd.status as device_status'])
            ->orderByDesc('a.created_at')->orderBy('a.id');
    }

    private function listing($query, int $perPage): JsonResponse
    {
        $page = $query->paginate($perPage);

        return response()->json([
            'data' => collect($page->items())->map(fn ($r) => $this->row($r))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    private function row(object $r): array
    {
        $iso = fn ($v) => $v ? Carbon::parse($v)->toIso8601ZuluString() : null;

        return [
            'id' => $r->id,
            'status' => $r->status,
            'event' => ['id' => $r->event_id, 'code' => $r->event_code, 'title' => $r->event_title],
            'user' => ['id' => $r->user_id, 'name' => $r->user_name, 'email' => $r->user_email],
            'gate' => ['id' => $r->gate_id, 'name' => $r->gate_name],
            'device' => $r->device_id ? ['id' => $r->device_id, 'name' => $r->device_name, 'status' => $r->device_status] : null,
            'starts_at' => $iso($r->starts_at),
            'ends_at' => $iso($r->ends_at),
            'revoked_at' => $iso($r->revoked_at), 'staff_frozen' => ($r->staff_frozen_at ?? null) !== null, 'auto_freeze_days' => $r->auto_freeze_days ?? null,
        ];
    }
}
