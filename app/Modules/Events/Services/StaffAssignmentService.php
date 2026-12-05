<?php

namespace App\Modules\Events\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Events\Models\StaffAssignment;
use App\Modules\Events\Models\StaffConnectRequest;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRoleAssignment;
use App\Support\Utc;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * OD-020 (PM decision 2026-11-23): one assignment = one staff user + one event + one gate + one device,
 * optional shift window; a staff user may hold assignments on several events/gates (one row each).
 * The scan scope (ScanScope) re-reads status and window on every scan, so a revoke takes effect on the next scan.
 */
final class StaffAssignmentService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function assign(Event $event, User $actor, string $userId, string $gateId, string $deviceId, ?string $startsAt, ?string $endsAt): StaffAssignment
    {
        if ($event->status === Event::STATUS_CANCELLED) {
            throw ValidationException::withMessages(['event' => 'Staff cannot be assigned to a cancelled event.']);
        }
        $staff = User::query()->find($userId);
        $isStaff = $staff && $staff->isActive() && UserRoleAssignment::query()->active()
            ->where('user_id', $staff->id)->where('role_id', Role::idFor(Role::STAFF))->exists();
        if (! $isStaff) {
            throw ValidationException::withMessages(['user_id' => 'The user must be an active account holding the staff role.']);
        }
        $gate = Gate::query()->whereKey($gateId)->where('event_id', $event->id)->first();
        if (! $gate || ! $gate->isActive()) {
            throw ValidationException::withMessages(['gate_id' => 'The gate must be an active gate of this event.']);
        }
        $device = Device::query()->find($deviceId);
        if (! $device || ! $device->isApproved() || ($device->organizer_id !== null && $device->organizer_id !== $event->organizer_id)) {
            throw ValidationException::withMessages(['device_id' => 'The device must be approved and belong to this event\'s organizer (or the platform).']);
        }
        $starts = Utc::parse($startsAt);
        $ends = Utc::parse($endsAt);
        if ($starts && $ends && $starts->gte($ends)) {
            throw ValidationException::withMessages(['ends_at' => 'The shift must end after it starts.']);
        }

        [$assignment, $reactivated] = DB::transaction(function () use ($event, $actor, $staff, $gate, $device, $starts, $ends) {
            $existing = StaffAssignment::query()->where('user_id', $staff->id)->where('event_id', $event->id)
                ->where('gate_id', $gate->id)->where('device_id', $device->id)->lockForUpdate()->first();
            if ($existing && $existing->status === StaffAssignment::STATUS_ACTIVE) {
                throw ValidationException::withMessages(['user_id' => 'This staff member already has an active assignment for this gate and device.']);
            }
            $values = ['status' => StaffAssignment::STATUS_ACTIVE, 'starts_at' => $starts, 'ends_at' => $ends, 'assigned_by' => $actor->id, 'revoked_at' => null];
            if ($existing) { // a revoked row: the (user, event, gate, device) unique index means we reactivate it
                $existing->forceFill($values)->save();

                return [$existing, true];
            }

            return [StaffAssignment::query()->forceCreate($values + [
                'user_id' => $staff->id, 'event_id' => $event->id, 'gate_id' => $gate->id, 'device_id' => $device->id,
            ]), false];
        }, attempts: 3);

        $this->audit->record('staff.assigned', 'success', $actor->id, 'staff_assignment', $assignment->id, [
            'event_id' => $event->id, 'user_id' => $staff->id, 'gate_id' => $gate->id, 'device_id' => $device->id,
            'starts_at' => $starts?->toIso8601ZuluString(), 'ends_at' => $ends?->toIso8601ZuluString(), 'reactivated' => $reactivated,
        ]);

        return $assignment->fresh();
    }

    public function revoke(StaffAssignment $assignment, User $actor, string $reason): StaffAssignment
    {
        // The connect requests the revoked assignment came from, if any: a request that produced this assignment
        // ends with it, so the shared record stops saying "connected" once the person can no longer scan.
        $revokedRequests = DB::transaction(function () use ($assignment) {
            $locked = StaffAssignment::query()->lockForUpdate()->findOrFail($assignment->id);
            if ($locked->status === StaffAssignment::STATUS_REVOKED) {
                return null;
            }
            $locked->forceFill(['status' => StaffAssignment::STATUS_REVOKED, 'revoked_at' => now()])->save();
            $requests = StaffConnectRequest::query()->where('assignment_id', $locked->id)
                ->where('status', StaffConnectRequest::STATUS_CONNECTED)->lockForUpdate()->get(['id', 'user_id']);
            foreach ($requests as $request) {
                $request->forceFill(['status' => StaffConnectRequest::STATUS_REVOKED, 'open_user_id' => null])->save();
            }

            return $requests;
        });
        if ($revokedRequests === null) {
            throw ValidationException::withMessages(['assignment' => 'This assignment is already revoked.']);
        }
        $this->audit->record('staff.revoked', 'success', $actor->id, 'staff_assignment', $assignment->id, [
            'event_id' => $assignment->event_id, 'user_id' => $assignment->user_id, 'reason' => $reason,
        ]);
        foreach ($revokedRequests as $request) {
            $this->audit->record('staff.connect_revoked', 'success', $actor->id, 'staff_connect_request', $request->id, [
                'event_id' => $assignment->event_id, 'user_id' => $request->user_id, 'assignment_id' => $assignment->id, 'reason' => $reason,
            ]);
        }

        return $assignment->fresh();
    }
}
