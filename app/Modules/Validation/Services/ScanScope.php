<?php

namespace App\Modules\Validation\Services;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Events\Models\StaffAssignment;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AccessControl;
use Illuminate\Support\Str;

/**
 * The validation scope rule: staff ∩ device ∩ event ∩ gate. Any failed condition denies.
 * Every input id is re-resolved from the database; nothing the client says is trusted.
 * Assignments are required for EVERY role, Super Admin included (deny by default).
 */
final class ScanScope
{
    public function __construct(private readonly AccessControl $access) {}

    /** @return array{0: Event, 1: Gate} */
    public function authorize(User $staff, Device $device, string $eventId, string $gateId): array
    {
        [$event] = $this->authorizeEvent($staff, $device, $eventId);

        $gate = Str::isUuid($gateId) ? Gate::query()->find($gateId) : null;
        if (! $gate || $gate->event_id !== $event->id) {
            throw new ScopeDenied('gate_not_in_event');
        }
        if (! $gate->isActive()) {
            throw new ScopeDenied('gate_closed');
        }
        if (! $this->activeAssignments($staff, $device, $event)->contains('gate_id', $gate->id)) {
            throw new ScopeDenied('no_assignment_for_gate');
        }

        return [$event, $gate];
    }

    /**
     * Event-level scope (used for the recent-scans list): the staff member must hold an active
     * assignment for this event on THIS device, at any gate.
     *
     * @return array{0: Event}
     */
    public function authorizeEvent(User $staff, Device $device, string $eventId): array
    {
        if (! $staff->isActive()) {
            throw new ScopeDenied('staff_inactive');
        }
        if (! $device->isApproved()) {
            throw new ScopeDenied('device_not_approved');
        }
        $event = Str::isUuid($eventId) ? Event::query()->find($eventId) : null;
        if (! $event) {
            throw new ScopeDenied('event_not_found');
        }
        if (! $event->isPublished()) {
            throw new ScopeDenied('event_not_published');
        }
        if ($device->organizer_id !== null && $device->organizer_id !== $event->organizer_id) {
            throw new ScopeDenied('device_not_for_organizer');
        }
        if (! $this->access->can($staff, 'tickets.validate', $event->organizer_id)) {
            throw new ScopeDenied('missing_permission');
        }
        if ($this->activeAssignments($staff, $device, $event)->isEmpty()) {
            throw new ScopeDenied('no_assignment_for_event');
        }

        return [$event];
    }

    public function hasAssignment(string $staffUserId, Device $device, string $eventId, string $gateId): bool
    {
        return StaffAssignment::query()
            ->where('user_id', $staffUserId)->where('device_id', $device->id)
            ->where('event_id', $eventId)->where('gate_id', $gateId)
            ->where('status', 'active')
            ->exists();
    }

    private function activeAssignments(User $staff, Device $device, Event $event)
    {
        $now = now();

        return StaffAssignment::query()
            ->where('user_id', $staff->id)
            ->where('device_id', $device->id)
            ->where('event_id', $event->id)
            ->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->get(['id', 'gate_id']);
    }
}
