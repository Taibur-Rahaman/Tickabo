<?php

namespace App\Modules\Events\Http\Controllers;

use App\Modules\Events\Models\GateCode;
use App\Modules\Events\Services\GateCodeService;
use App\Modules\Events\Services\OrganizerEventAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * OD-030 (Task 14): organizer issues and revokes Gate Codes for its own events (staff.manage, same
 * access rule and 403 convention as the Task 5 staff endpoints). Brief E §7: the list shows each active code
 * (organizer only, never cached), so the organizer can copy it again at any time.
 */
final class GateCodeController
{
    public function __construct(private readonly OrganizerEventAccess $events, private readonly GateCodeService $codes) {}

    public function index(Request $request, string $event): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'staff.manage', 'gate_code.list');
        $rows = GateCode::query()->where('event_id', $model->id)->orderByDesc('created_at')->get();

        return response()->json(['data' => $rows->map(fn (GateCode $c) => GateCodeService::presentForOrganizer($c))->all()])
            ->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request, string $event): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'staff.manage', 'gate_code.issue');
        $data = $request->validate([
            'gate_id' => ['required', 'uuid'],
            'expires_at' => ['nullable', 'date'],
        ]);
        [$code, $plain] = $this->codes->issue($model, $request->user(), $data['gate_id'], $data['expires_at'] ?? null);

        $out = GateCodeService::presentForOrganizer($code);
        $out['code'] = GateCodeService::display($plain); // also in the list from now on (Brief E §7)
        $out['scanner_url'] = rtrim((string) config('app.url'), '/').'/scanner';

        return response()->json(['data' => $out], 201)->header('Cache-Control', 'no-store');
    }

    public function revoke(Request $request, string $event, string $gateCode): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'staff.manage', 'gate_code.revoke');
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        abort_unless(Str::isUuid($gateCode), 404);
        $code = GateCode::query()->where('event_id', $model->id)->findOrFail($gateCode); // another event's code => 404
        $revoked = $this->codes->revoke($code, $request->user(), $data['reason']);

        return response()->json(['data' => GateCodeService::presentForOrganizer($code->fresh()) + ['assignments_revoked' => $revoked]]);
    }
}
