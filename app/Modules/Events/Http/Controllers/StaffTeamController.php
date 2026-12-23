<?php

namespace App\Modules\Events\Http\Controllers;

use App\Modules\Events\Services\OrganizerEventAccess;
use App\Modules\Events\Services\StaffFreezeService;
use App\Modules\Events\Services\StaffTeamService;
use App\Modules\Identity\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * Brief N item 11 — Organizer Team (own events only; another organizer gets
 * 403 + audit via OrganizerEventAccess) and the public staff self-register.
 * Generated passwords appear ONLY in create/reset responses (shown once,
 * no-store), never in listings.
 */
final class StaffTeamController
{
    /** Public staff self-register page (backup process); posts to POST /api/staff/register. */
    public function page(): Response
    {
        return response()->view('staff-register', ['apiBase' => rtrim(url('/api'), '/')])->withHeaders([
            'Content-Security-Policy' => "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
            'X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer', 'Cache-Control' => 'no-cache, no-store',
        ]);
    }

    public function __construct(
        private readonly OrganizerEventAccess $events,
        private readonly StaffTeamService $team,
        private readonly StaffFreezeService $freeze,
    ) {}

    public function index(Request $request, string $event): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'staff.manage', 'staff.team.list');

        return response()->json(['data' => $this->team->teamFor($model),
            'meta' => ['login_url' => StaffTeamService::loginUrl(), 'event_code' => $model->public_code]]);
    }

    /** + Create staff: generated login ID + password per person, slips shown once. */
    public function store(Request $request, string $event): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'staff.manage', 'staff.team.create');
        $data = $request->validate([
            'gate_id' => ['required', 'uuid'],
            'name' => ['nullable', 'string', 'min:2', 'max:100'],
            'count' => ['nullable', 'integer', 'min:1', 'max:50'],
            'auto_freeze_days' => ['nullable', 'integer', 'min:0', 'max:365'],
        ]);
        $slips = $this->team->createStaff($model, $request->user(), $data['gate_id'], $data['name'] ?? null,
            $data['count'] ?? 1, $data['auto_freeze_days'] ?? null);

        return response()->json(['data' => ['slips' => $slips]], 201)
            ->header('Cache-Control', 'no-store, private');
    }

    /** Regenerate an organizer-created staff password; the new one is shown once. */
    public function resetPassword(Request $request, string $event, string $assignment): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'staff.manage', 'staff.team.reset');
        abort_unless(Str::isUuid($assignment), 404);
        $slip = $this->team->resetPassword($model, $request->user(), $assignment);

        return response()->json(['data' => ['slip' => $slip]])
            ->header('Cache-Control', 'no-store, private');
    }

    /** Freeze/unfreeze a team member by user id (Brief M; records kept). Own-event team only. */
    public function freeze(Request $request, string $event, string $user): JsonResponse
    {
        return $this->setFrozen($request, $event, $user, true);
    }

    public function unfreeze(Request $request, string $event, string $user): JsonResponse
    {
        return $this->setFrozen($request, $event, $user, false);
    }

    private function setFrozen(Request $request, string $event, string $user, bool $freeze): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'staff.manage', $freeze ? 'staff.freeze' : 'staff.unfreeze');
        abort_unless(Str::isUuid($user), 404);
        $member = collect($this->team->teamFor($model))->firstWhere('user.id', $user);
        abort_unless($member !== null, 404);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $staff = User::query()->findOrFail($user);
        $freeze
            ? $this->freeze->freeze($staff, $request->user(), $data['reason'] ?? 'Frozen by the organizer.')
            : $this->freeze->unfreeze($staff, $request->user());

        return response()->json(['data' => ['user_id' => $staff->id, 'staff_frozen' => $staff->refresh()->isStaffFrozen()]]);
    }

    /** Accept a pending self-registration, assigning the gate. */
    public function accept(Request $request, string $event, string $teamRequest): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'staff.manage', 'staff.team.accept');
        abort_unless(Str::isUuid($teamRequest), 404);
        $data = $request->validate([
            'gate_id' => ['required', 'uuid'],
            'auto_freeze_days' => ['nullable', 'integer', 'min:0', 'max:365'],
        ]);
        $row = $this->team->accept($model, $request->user(), $teamRequest, $data['gate_id'], $data['auto_freeze_days'] ?? null);

        return response()->json(['data' => ['id' => $row->id, 'status' => $row->status, 'gate_id' => $row->gate_id, 'assignment_id' => $row->assignment_id]]);
    }

    /** Reject a pending self-registration; they stay unable to enter Staff/scanner. */
    public function reject(Request $request, string $event, string $teamRequest): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'staff.manage', 'staff.team.reject');
        abort_unless(Str::isUuid($teamRequest), 404);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $row = $this->team->reject($model, $request->user(), $teamRequest, $data['reason'] ?? null);

        return response()->json(['data' => ['id' => $row->id, 'status' => $row->status]]);
    }

    /**
     * Backup process, public: staff self-register with the event code.
     * Pending until the organizer accepts; no token, no staff role.
     */
    public function selfRegister(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'phone' => ['required', 'string', 'max:20'],
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'password' => ['required', 'string', Password::defaults()],
            'event_code' => ['required', 'string', 'max:20'],
            'gate_id' => ['nullable', 'uuid'],
        ]);
        $row = $this->team->selfRegister($data);

        return response()->json(['data' => [
            'id' => $row->id, 'status' => $row->status,
            'message' => 'Your staff request is pending. The organizer will accept it and assign your gate; then sign in on the Staff tab.',
            'login_url' => StaffTeamService::loginUrl(),
        ]], 201)->header('Cache-Control', 'no-store, private');
    }

    /** Scanner: bind this phone to my ready assignment (first sign-in). */
    public function claimDevice(Request $request, string $assignment): JsonResponse
    {
        abort_unless(Str::isUuid($assignment), 404);
        $data = $request->validate([
            'public_key' => ['nullable', 'string', 'max:200'],
            'device_name' => ['nullable', 'string', 'max:60'],
        ]);
        $r = $this->team->claimDevice($request->user(), $assignment, $data['public_key'] ?? null, $data['device_name'] ?? null);

        return response()->json(['data' => [
            'event' => ['id' => $r['event']->id, 'code' => $r['event']->public_code, 'title' => $r['event']->title, 'status' => $r['event']->status],
            'gate' => ['id' => $r['gate']->id, 'name' => $r['gate']->name],
            'assignment_id' => $r['assignment']->id,
            'device' => ['id' => $r['device']->id, 'name' => $r['device']->name, 'status' => $r['device']->status],
            'device_token' => $r['device_token'], // shown once to this phone
            'snapshot' => null,
        ]])->header('Cache-Control', 'no-store, private');
    }
}
