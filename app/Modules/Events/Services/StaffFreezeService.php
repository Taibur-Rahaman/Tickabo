<?php

namespace App\Modules\Events\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Brief M: staff account freeze / unfreeze / auto-freeze.
 *
 * Freezing blocks the Staff tab and the scanner only; it deletes NOTHING. Assignments,
 * gates and scan history stay permanently (which gate, which staff, whom they admitted).
 * Admin freezes anyone; an organizer freezes only staff of their own events (enforced by
 * the controller's event access check before calling here).
 *
 * Auto-freeze: once every assignment's event has ended + its grace days
 * (staff_assignments.auto_freeze_days, else config tickabo.staff_auto_freeze_days),
 * the account freezes itself. Checked lazily at staff sign-in and by tickabo:run-due.
 */
final class StaffFreezeService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function freeze(User $staff, ?User $actor, string $reason): void
    {
        if ($staff->isStaffFrozen()) {
            return;
        }
        $staff->forceFill([
            'staff_frozen_at' => now(),
            'staff_frozen_by' => $actor?->id,
            'staff_freeze_reason' => $reason,
        ])->save();
        $this->audit->record('staff.frozen', 'success', $actor?->id, 'user', $staff->id, ['reason' => $reason]);
    }

    public function unfreeze(User $staff, ?User $actor): void
    {
        if (! $staff->isStaffFrozen()) {
            return;
        }
        $staff->forceFill(['staff_frozen_at' => null, 'staff_frozen_by' => null, 'staff_freeze_reason' => null])->save();
        $this->audit->record('staff.unfrozen', 'success', $actor?->id, 'user', $staff->id, []);
    }

    /** Freeze $staff if all their assignments are past event-end + grace. Returns true when frozen now. */
    public function autoFreezeIfDue(User $staff): bool
    {
        if ($staff->isStaffFrozen()) {
            return true;
        }
        $rows = DB::table('staff_assignments as a')
            ->join('events as e', 'e.id', '=', 'a.event_id')
            ->where('a.user_id', $staff->id)
            ->where('a.status', 'active')
            ->select(['e.ends_at', 'e.starts_at', 'a.auto_freeze_days'])
            ->get();
        if ($rows->isEmpty()) {
            return false; // no assignment on record: nothing to auto-freeze from
        }
        $default = max(0, (int) config('tickabo.staff_auto_freeze_days', 1));
        foreach ($rows as $row) {
            $end = $row->ends_at ?? $row->starts_at;
            if ($end === null) {
                return false;
            }
            $due = \Illuminate\Support\Carbon::parse($end)->addDays($row->auto_freeze_days ?? $default);
            if ($due->isFuture()) {
                return false; // still within grace for at least one event
            }
        }
        $this->freeze($staff, null, 'auto-freeze: event ended and the grace period is over');

        return true;
    }

    /** Sweep every unfrozen staff account (tickabo:run-due). Returns how many froze. */
    public function autoFreezeSweep(): int
    {
        $frozen = 0;
        User::query()->whereNull('staff_frozen_at')
            ->whereIn('id', DB::table('staff_assignments')->where('status', 'active')->select('user_id'))
            ->chunkById(100, function ($users) use (&$frozen) {
                foreach ($users as $user) {
                    if ($this->autoFreezeIfDue($user)) {
                        $frozen++;
                    }
                }
            });

        return $frozen;
    }
}
