<?php

namespace App\Modules\Events\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Events\Models\StaffAssignment;
use App\Modules\Events\Models\StaffTeamRequest;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRoleAssignment;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Identity\Services\DeviceService;
use App\Support\BdMobile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Brief N item 11 — Team/staff, BOTH processes:
 *
 * (a) Organizer creates staff per gate/event: the system generates the staff
 *     login ID (email) and a strong password. The plain password exists only in
 *     the one response that creates/resets it (shown once + printable slip);
 *     the database keeps the hash only (User 'password' => 'hashed' cast) and
 *     it is never written to audit/logs. The gate assignment is ready
 *     beforehand with no device yet; the staff phone binds its device on
 *     first scanner sign-in (claimDevice).
 * (b) Backup: staff self-register (name/phone/email/password + event code,
 *     optional requested gate) -> PENDING request, no staff role, so the
 *     Staff tab/scanner refuses them. The organizer accepts (assigns a gate:
 *     staff role + ready assignment) or rejects (still no role). Like
 *     organizer onboarding approval.
 *
 * Brief M is preserved: freeze/auto-freeze still block sign-in, and nothing
 * here ever deletes an account, assignment or request.
 */
final class StaffTeamService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly AccessControl $access,
        private readonly DeviceService $devices,
    ) {}

    public static function loginUrl(): string
    {
        return url('/login?tab=staff&next=/scanner');
    }

    /** Strong generated password (16 chars, mixed case + digits + symbols). Shown once, never stored/logged. */
    private static function generatePassword(): string
    {
        $sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghjkmnpqrstuvwxyz', '23456789', '!@#$%*-_'];
        $all = implode('', $sets);
        $chars = [];
        foreach ($sets as $set) {
            $chars[] = $set[random_int(0, strlen($set) - 1)];
        }
        while (count($chars) < 16) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }
        // Fisher-Yates with random_int (shuffle() is not CSPRNG-backed everywhere).
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }

    private static function generateLoginId(): string
    {
        do {
            $id = 'staff-'.strtolower(\Illuminate\Support\Str::random(8)).'@staff.tickabo.local';
        } while (User::query()->where('email', $id)->exists());

        return $id;
    }

    private function gateFor(Event $event, string $gateId): Gate
    {
        $gate = Gate::query()->whereKey($gateId)->where('event_id', $event->id)->first();
        if (! $gate || ! $gate->isActive()) {
            throw ValidationException::withMessages(['gate_id' => 'The gate must be an active gate of this event.']);
        }
        if ($event->status === Event::STATUS_CANCELLED) {
            throw ValidationException::withMessages(['event' => 'Staff cannot be added to a cancelled event.']);
        }

        return $gate;
    }

    private function ensureStaffRole(User $staff, ?User $grantedBy): void
    {
        $roleId = Role::idFor(Role::STAFF);
        $row = UserRoleAssignment::query()->where('user_id', $staff->id)->where('role_id', $roleId)
            ->whereNull('scope_type')->whereNull('scope_id')->lockForUpdate()->orderByDesc('created_at')->first();
        if ($row && $row->revoked_at === null) {
            return;
        }
        if ($row) {
            $row->forceFill(['revoked_at' => null, 'granted_by' => $grantedBy?->id, 'permissions' => null])->save();
        } else {
            UserRoleAssignment::create(['user_id' => $staff->id, 'role_id' => $roleId, 'granted_by' => $grantedBy?->id]);
        }
        $this->access->forget($staff);
    }

    /** Ready-beforehand assignment: active, event+gate set, device bound later by the staff phone. */
    private function readyAssignment(Event $event, Gate $gate, User $staff, User $actor, ?int $autoFreezeDays): StaffAssignment
    {
        $existing = StaffAssignment::query()->where('user_id', $staff->id)->where('event_id', $event->id)
            ->where('gate_id', $gate->id)->lockForUpdate()->orderByDesc('created_at')->first();
        $values = ['status' => StaffAssignment::STATUS_ACTIVE, 'starts_at' => null, 'ends_at' => $event->ends_at,
            'assigned_by' => $actor->id, 'revoked_at' => null, 'auto_freeze_days' => $autoFreezeDays];
        if ($existing) {
            $existing->forceFill($values)->save();

            return $existing;
        }

        return StaffAssignment::query()->forceCreate($values + [
            'user_id' => $staff->id, 'event_id' => $event->id, 'gate_id' => $gate->id, 'device_id' => null,
        ]);
    }

    /**
     * (a) Create $count staff accounts for one gate. Returns printable slips;
     * each slip's password is shown ONCE (this response) and stored hashed only.
     *
     * @return list<array<string,mixed>>
     */
    public function createStaff(Event $event, User $actor, string $gateId, ?string $name, int $count, ?int $autoFreezeDays): array
    {
        $gate = $this->gateFor($event, $gateId);
        $slips = DB::transaction(function () use ($event, $actor, $gate, $name, $count, $autoFreezeDays) {
            $slips = [];
            for ($i = 1; $i <= $count; $i++) {
                $loginId = self::generateLoginId();
                $password = self::generatePassword();
                $staff = new User([
                    'name' => $name ? ($count > 1 ? $name.' '.$i : $name) : $gate->name.' staff '.$i,
                    'email' => $loginId,
                    'password' => $password, // hashed by cast; plain never persisted
                ]);
                $staff->forceFill(['email_verified_at' => now()])->save();
                $this->ensureStaffRole($staff, $actor);
                $assignment = $this->readyAssignment($event, $gate, $staff, $actor, $autoFreezeDays);
                StaffTeamRequest::create([
                    'user_id' => $staff->id, 'organizer_id' => $event->organizer_id, 'event_id' => $event->id,
                    'gate_id' => $gate->id, 'source' => StaffTeamRequest::SOURCE_ORGANIZER,
                    'status' => StaffTeamRequest::STATUS_ACTIVE, 'assignment_id' => $assignment->id,
                    'created_by' => $actor->id, 'decided_by' => $actor->id, 'decided_at' => now(),
                ]);
                $slips[] = $this->slip($event, $gate, $staff, $assignment, $password);
            }

            return $slips;
        }, attempts: 3);

        foreach ($slips as $slip) {
            // Audit carries ids only — never the generated password.
            $this->audit->record('staff.team_created', 'success', $actor->id, 'user', $slip['user_id'], [
                'event_id' => $event->id, 'gate_id' => $gate->id, 'assignment_id' => $slip['assignment_id'],
            ]);
        }

        return $slips;
    }

    private function slip(Event $event, Gate $gate, User $staff, StaffAssignment $assignment, string $plainPassword): array
    {
        return [
            'user_id' => $staff->id,
            'assignment_id' => $assignment->id,
            'name' => $staff->name,
            'login_id' => $staff->email,
            'password' => $plainPassword, // shown once to the organizer; hash-only at rest
            'event' => ['id' => $event->id, 'code' => $event->public_code, 'title' => $event->title],
            'gate' => ['id' => $gate->id, 'name' => $gate->name],
            'login_url' => self::loginUrl(),
        ];
    }

    /**
     * Organizer resets/regenerates an organizer-created staff password (shown
     * once). Self-registered staff keep their own password — never reset here.
     */
    public function resetPassword(Event $event, User $actor, string $assignmentId): array
    {
        $assignment = StaffAssignment::query()->where('event_id', $event->id)->find($assignmentId);
        if (! $assignment) {
            throw ValidationException::withMessages(['assignment' => 'That staff assignment is not on this event.']);
        }
        $team = StaffTeamRequest::query()->where('assignment_id', $assignment->id)
            ->where('organizer_id', $event->organizer_id)->first();
        if (! $team || $team->source !== StaffTeamRequest::SOURCE_ORGANIZER) {
            throw ValidationException::withMessages(['assignment' => 'Only staff accounts created by the organizer can have their password regenerated here.']);
        }
        $staff = User::query()->findOrFail($assignment->user_id);
        $gate = Gate::query()->findOrFail($assignment->gate_id);
        $password = self::generatePassword();
        DB::transaction(function () use ($staff, $password) {
            $staff->forceFill(['password' => $password])->setRememberToken(null);
            $staff->save();
            $staff->tokens()->delete(); // old sign-ins end; the slip is the way back in
        });
        $this->audit->record('staff.team_password_reset', 'success', $actor->id, 'user', $staff->id, [
            'event_id' => $event->id, 'gate_id' => $gate->id, 'assignment_id' => $assignment->id,
        ]);

        return $this->slip($event, $gate, $staff, $assignment, $password);
    }

    /**
     * (b) Staff self-register -> pending request to the event's organizer.
     * No staff role is granted, so Staff-tab/scanner sign-in is refused until
     * the organizer accepts. Returns the pending request.
     */
    public function selfRegister(array $data): StaffTeamRequest
    {
        $code = strtoupper(trim((string) $data['event_code']));
        $event = Event::query()->where('public_code', $code)->first();
        if (! $event || $event->status !== Event::STATUS_PUBLISHED) {
            throw ValidationException::withMessages(['event_code' => 'That event code was not found. Check the code from the organizer (like EV-XXXXXX).']);
        }
        $requestedGate = null;
        if (! empty($data['gate_id'])) {
            $requestedGate = Gate::query()->whereKey($data['gate_id'])->where('event_id', $event->id)->first();
            if (! $requestedGate || ! $requestedGate->isActive()) {
                throw ValidationException::withMessages(['gate_id' => 'That gate is not an active gate of this event.']);
            }
        }
        $phone = BdMobile::normalize((string) $data['phone']);
        if ($phone === null) {
            throw ValidationException::withMessages(['phone' => 'Enter a valid Bangladeshi mobile number, e.g. 01712345678.']);
        }
        $email = strtolower(trim((string) $data['email']));
        if (User::query()->where('email', $email)->exists()) {
            throw ValidationException::withMessages(['email' => 'This email is already registered — sign in or reset your password.']);
        }

        $request = DB::transaction(function () use ($data, $email, $phone, $event, $requestedGate) {
            $user = new User(['name' => $data['name'], 'email' => $email, 'phone' => $phone, 'password' => $data['password']]);
            $user->save();
            // Customer role only: pending/rejected staff cannot enter Staff/scanner.
            UserRoleAssignment::create(['user_id' => $user->id, 'role_id' => Role::idFor(Role::CUSTOMER)]);

            return StaffTeamRequest::create([
                'user_id' => $user->id, 'organizer_id' => $event->organizer_id, 'event_id' => $event->id,
                'requested_gate_id' => $requestedGate?->id, 'source' => StaffTeamRequest::SOURCE_SELF,
                'status' => StaffTeamRequest::STATUS_PENDING,
            ]);
        });

        $this->audit->record('staff.team_requested', 'success', $request->user_id, 'staff_team_request', $request->id, [
            'event_id' => $event->id, 'requested_gate_id' => $requestedGate?->id,
        ]);

        return $request->fresh();
    }

    /** Organizer accepts a pending self-registration and assigns the gate. Freeze state is NOT cleared. */
    public function accept(Event $event, User $actor, string $requestId, string $gateId, ?int $autoFreezeDays): StaffTeamRequest
    {
        $gate = $this->gateFor($event, $gateId);
        $request = StaffTeamRequest::query()->where('event_id', $event->id)
            ->where('organizer_id', $event->organizer_id)->find($requestId);
        if (! $request) {
            throw ValidationException::withMessages(['request' => 'That staff request is not on this event.']);
        }
        DB::transaction(function () use ($request, $event, $actor, $gate, $autoFreezeDays) {
            $locked = StaffTeamRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($locked->status !== StaffTeamRequest::STATUS_PENDING) {
                throw ValidationException::withMessages(['request' => 'This staff request has already been decided.']);
            }
            $staff = User::query()->findOrFail($locked->user_id);
            $this->ensureStaffRole($staff, $actor);
            $assignment = $this->readyAssignment($event, $gate, $staff, $actor, $autoFreezeDays);
            $locked->forceFill([
                'status' => StaffTeamRequest::STATUS_ACTIVE, 'gate_id' => $gate->id,
                'assignment_id' => $assignment->id, 'decided_by' => $actor->id, 'decided_at' => now(),
                'reject_reason' => null,
            ])->save();
        }, attempts: 3);
        $this->audit->record('staff.team_accepted', 'success', $actor->id, 'staff_team_request', $request->id, [
            'event_id' => $event->id, 'gate_id' => $gate->id, 'user_id' => $request->user_id,
        ]);

        return $request->fresh();
    }

    /** Organizer rejects a pending self-registration. No role, no assignment; the record stays. */
    public function reject(Event $event, User $actor, string $requestId, ?string $reason): StaffTeamRequest
    {
        $request = StaffTeamRequest::query()->where('event_id', $event->id)
            ->where('organizer_id', $event->organizer_id)->find($requestId);
        if (! $request) {
            throw ValidationException::withMessages(['request' => 'That staff request is not on this event.']);
        }
        DB::transaction(function () use ($request, $actor, $reason) {
            $locked = StaffTeamRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($locked->status !== StaffTeamRequest::STATUS_PENDING) {
                throw ValidationException::withMessages(['request' => 'This staff request has already been decided.']);
            }
            $locked->forceFill([
                'status' => StaffTeamRequest::STATUS_REJECTED, 'decided_by' => $actor->id,
                'decided_at' => now(), 'reject_reason' => $reason,
            ])->save();
        });
        $this->audit->record('staff.team_rejected', 'success', $actor->id, 'staff_team_request', $request->id, [
            'event_id' => $event->id, 'user_id' => $request->user_id,
        ]);

        return $request->fresh();
    }

    /** Team list for one event: created + self-registered, pending first. No passwords, ever. */
    public function teamFor(Event $event): array
    {
        $rows = DB::table('staff_team_requests as t')
            ->join('users as u', 'u.id', '=', 't.user_id')
            ->leftJoin('gates as g', 'g.id', '=', 't.gate_id')
            ->leftJoin('gates as rg', 'rg.id', '=', 't.requested_gate_id')
            ->leftJoin('staff_assignments as a', 'a.id', '=', 't.assignment_id')
            ->where('t.event_id', $event->id)
            ->orderByRaw("CASE WHEN t.status = 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc('t.created_at')->orderBy('t.id')
            ->get(['t.id', 't.source', 't.status', 't.assignment_id', 't.reject_reason', 't.created_at', 't.decided_at',
                'u.id as user_id', 'u.name as user_name', 'u.email as user_email', 'u.phone as user_phone', 'u.staff_frozen_at',
                'g.id as gate_id', 'g.name as gate_name', 'rg.id as requested_gate_id', 'rg.name as requested_gate_name',
                'a.status as assignment_status', 'a.device_id', 'a.auto_freeze_days']);

        return $rows->map(fn ($r) => [
            'id' => $r->id, 'source' => $r->source, 'status' => $r->status,
            'user' => ['id' => $r->user_id, 'name' => $r->user_name, 'email' => $r->user_email, 'phone' => $r->user_phone],
            'gate' => $r->gate_id ? ['id' => $r->gate_id, 'name' => $r->gate_name] : null,
            'requested_gate' => $r->requested_gate_id ? ['id' => $r->requested_gate_id, 'name' => $r->requested_gate_name] : null,
            'assignment_id' => $r->assignment_id, 'assignment_status' => $r->assignment_status,
            'device_bound' => $r->device_id !== null, 'auto_freeze_days' => $r->auto_freeze_days,
            'staff_frozen' => $r->staff_frozen_at !== null,
            'reject_reason' => $r->reject_reason,
            'created_at' => $r->created_at, 'decided_at' => $r->decided_at,
        ])->all();
    }

    /**
     * First scanner sign-in: the staff phone binds itself to its ready
     * assignment (device registered + approved at once, like gate-code join).
     * Only the assignment's own staff, only while active and unfrozen, only
     * once (a bound assignment cannot be re-claimed by another phone).
     *
     * @return array{event: Event, gate: Gate, assignment: StaffAssignment, device: Device, device_token: string}
     */
    public function claimDevice(User $staff, string $assignmentId, ?string $publicKey, ?string $deviceName): array
    {
        if ($staff->isStaffFrozen()) {
            throw ValidationException::withMessages(['assignment' => 'Your staff account is frozen. Please contact the organizer.']);
        }
        $result = DB::transaction(function () use ($staff, $assignmentId, $publicKey, $deviceName) {
            $assignment = StaffAssignment::query()->where('user_id', $staff->id)
                ->where('status', StaffAssignment::STATUS_ACTIVE)->lockForUpdate()->find($assignmentId);
            if (! $assignment) {
                throw ValidationException::withMessages(['assignment' => 'That assignment is not active for your account.']);
            }
            if ($assignment->device_id !== null) {
                throw ValidationException::withMessages(['assignment' => 'This assignment is already connected to a phone. Ask the organizer if you changed phones.']);
            }
            $event = Event::query()->findOrFail($assignment->event_id);
            $gate = Gate::query()->findOrFail($assignment->gate_id);
            if ($event->status === Event::STATUS_CANCELLED || ! $gate->isActive()) {
                throw ValidationException::withMessages(['assignment' => 'This event or gate is closed.']);
            }
            try {
                [$device, $token] = $this->devices->registerViaStaffTeam(
                    $deviceName ?: mb_substr($staff->name, 0, 60)."'s phone",
                    $event->organizer_id, $publicKey, $staff, $assignment->assigned_by, $assignment->id,
                );
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages(['public_key' => $e->getMessage()]);
            }
            $assignment->forceFill(['device_id' => $device->id])->save();

            return ['event' => $event, 'gate' => $gate, 'assignment' => $assignment->fresh(), 'device' => $device, 'device_token' => $token];
        }, attempts: 3);
        $this->audit->record('staff.team_device_claimed', 'success', $staff->id, 'staff_assignment', $assignmentId, [
            'event_id' => $result['event']->id, 'gate_id' => $result['gate']->id, 'device_id' => $result['device']->id,
        ]);

        return $result;
    }
}
