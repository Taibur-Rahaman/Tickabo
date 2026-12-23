<?php

namespace App\Modules\Validation\Http\Controllers;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Events\Models\StaffAssignment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Task 7: the signed-in user's OWN active staff assignments, for the scanner's event/gate picker.
 * Scoped only by user_id = caller (no parameters to tamper with). A user without assignments (e.g. a
 * customer) gets an empty list, not a 403. No device token is needed: setup happens before the device
 * is saved. Contains no tokens, keys or other staff.
 *
 * "Active" = assignment active, shift not ended, event not cancelled, gate active. Upcoming shifts are
 * included so a phone can be set up before the doors open; scanning itself still enforces the window.
 */
final class MyAssignmentsController
{
    public function __invoke(Request $request): JsonResponse
    {
        $now = now();
        $rows = DB::table('staff_assignments as a')
            ->join('events as e', 'e.id', '=', 'a.event_id')
            ->join('gates as g', 'g.id', '=', 'a.gate_id')
            ->leftJoin('devices as d', 'd.id', '=', 'a.device_id')
            ->where('a.user_id', $request->user()->id)
            ->where('a.status', StaffAssignment::STATUS_ACTIVE)
            ->where(fn ($q) => $q->whereNull('a.ends_at')->orWhere('a.ends_at', '>', $now))
            ->where('e.status', '!=', Event::STATUS_CANCELLED)
            ->where('g.status', Gate::STATUS_ACTIVE)
            ->orderBy('e.starts_at')->orderBy('e.title')->orderBy('g.name')->orderBy('a.id')
            ->get(['a.id', 'a.starts_at', 'a.ends_at', 'e.id as event_id', 'e.public_code', 'e.title', 'e.starts_at as event_starts_at', 'e.status as event_status',
                'g.id as gate_id', 'g.name as gate_name', 'd.id as device_id', 'd.name as device_name', 'd.status as device_status']);

        $iso = fn ($v) => $v ? Carbon::parse($v)->toIso8601ZuluString() : null;

        return response()->json(['data' => $rows->map(fn ($r) => [
            'assignment_id' => $r->id,
            'event' => ['id' => $r->event_id, 'code' => $r->public_code, 'title' => $r->title, 'starts_at' => $iso($r->event_starts_at), 'status' => $r->event_status],
            'gate' => ['id' => $r->gate_id, 'name' => $r->gate_name],
            'device' => $r->device_id ? ['id' => $r->device_id, 'name' => $r->device_name, 'status' => $r->device_status] : null, // Brief N: ready assignment, phone binds on first sign-in
            'shift' => ['starts_at' => $iso($r->starts_at), 'ends_at' => $iso($r->ends_at)],
        ])->values()]);
    }
}
