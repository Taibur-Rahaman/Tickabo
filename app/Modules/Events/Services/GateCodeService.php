<?php

namespace App\Modules\Events\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Events\Models\GateCode;
use App\Modules\Events\Models\StaffAssignment;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRoleAssignment;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Identity\Services\DeviceService;
use App\Support\Utc;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * OD-030 (Task 14): one-step gate staff onboarding.
 *
 * Code: 10 characters from Crockford's base32 alphabet (no I, L, O, U), shown as XXXXX-XXXXX, about
 * 50 bits of randomness. Typing is forgiving: case, spaces and dashes are ignored, and O/I/L are read
 * as 0/1/1. Only HMAC-SHA256(code) keyed from APP_KEY is stored, so a database copy alone cannot be
 * used to recover or brute-force codes offline.
 *
 * Expiry: by default the end of the event; the organizer may choose an earlier time, never a later one.
 * Expiry stops NEW joins. Staff who already joined keep their assignment until the event ends (its
 * window ends at the event's end), until the organizer removes them, or until the code is revoked.
 *
 * Revoking a code stops it at once AND revokes every assignment created through it (validation stops
 * on the next scan or sync). Issuing a new code for a gate retires the old one for new joins but keeps
 * the staff who already joined with it.
 */
final class GateCodeService
{
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly DeviceService $devices,
        private readonly AccessControl $access,
    ) {}

    // ---------------------------------------------------------------- code format

    public static function normalize(string $input): ?string
    {
        $s = strtoupper(preg_replace('/[\s\-]+/', '', $input) ?? '');
        $s = strtr($s, ['O' => '0', 'I' => '1', 'L' => '1']);

        return preg_match('/^['.self::ALPHABET.']{10}$/', $s) ? $s : null;
    }

    public static function hash(string $normalized): string
    {
        return hash_hmac('sha256', $normalized, hash_hmac('sha256', 'tickabo:gate-code:v1', (string) config('app.key'), true));
    }

    private static function generate(): string
    {
        $c = '';
        for ($i = 0; $i < 10; $i++) {
            $c .= self::ALPHABET[random_int(0, 31)];
        }

        return $c;
    }

    public static function display(string $normalized): string
    {
        return substr($normalized, 0, 5).'-'.substr($normalized, 5);
    }

    // ---------------------------------------------------------------- organizer

    /** @return array{0: GateCode, 1: string} [code row, plain code shown once] */
    public function issue(Event $event, User $actor, string $gateId, ?string $expiresAt): array
    {
        if ($event->status === Event::STATUS_CANCELLED) {
            throw ValidationException::withMessages(['event' => 'Gate codes cannot be issued for a cancelled event.']);
        }
        if (! $event->ends_at->isFuture()) {
            throw ValidationException::withMessages(['event' => 'This event has already ended.']);
        }
        $gate = Gate::query()->whereKey($gateId)->where('event_id', $event->id)->first();
        if (! $gate || ! $gate->isActive()) {
            throw ValidationException::withMessages(['gate_id' => 'The gate must be an active gate of this event.']);
        }
        $expires = $expiresAt !== null ? Utc::parse($expiresAt) : $event->ends_at->copy();
        if (! $expires->isFuture() || $expires->gt($event->ends_at)) {
            throw ValidationException::withMessages(['expires_at' => 'The code must expire in the future and no later than the end of the event.']);
        }

        $plain = self::generate();
        [$code, $replaced] = DB::transaction(function () use ($event, $gate, $actor, $expires, $plain) {
            $old = GateCode::query()->where('active_gate_id', $gate->id)->lockForUpdate()->first();
            if ($old) {
                $old->forceFill(['status' => GateCode::STATUS_REPLACED, 'active_gate_id' => null])->save();
            }
            $code = new GateCode;
            $code->forceFill([
                'event_id' => $event->id, 'gate_id' => $gate->id, 'code_hash' => self::hash($plain), 'code_encrypted' => $plain,
                'status' => GateCode::STATUS_ACTIVE, 'active_gate_id' => $gate->id, 'expires_at' => $expires, 'issued_by' => $actor->id,
            ])->save();

            return [$code, $old];
        }, attempts: 3);

        $this->audit->record('gate_code.issued', 'success', $actor->id, 'gate_code', $code->id, [
            'event_id' => $event->id, 'gate_id' => $gate->id, 'expires_at' => $code->expires_at->toIso8601ZuluString(),
            'replaced_gate_code_id' => $replaced?->id,
        ]);

        return [$code->fresh(), $plain];
    }

    /** @return int assignments revoked with it */
    public function revoke(GateCode $code, User $actor, string $reason): int
    {
        $revokedIds = DB::transaction(function () use ($code, $actor) {
            $locked = GateCode::query()->lockForUpdate()->findOrFail($code->id);
            if ($locked->status === GateCode::STATUS_REVOKED) {
                throw ValidationException::withMessages(['gate_code' => 'This gate code is already revoked.']);
            }
            $locked->forceFill(['status' => GateCode::STATUS_REVOKED, 'active_gate_id' => null, 'revoked_by' => $actor->id, 'revoked_at' => now()])->save();
            $ids = StaffAssignment::query()->where('gate_code_id', $locked->id)->where('status', StaffAssignment::STATUS_ACTIVE)
                ->lockForUpdate()->pluck('id')->all();
            if ($ids) {
                StaffAssignment::query()->whereIn('id', $ids)->update(['status' => StaffAssignment::STATUS_REVOKED, 'revoked_at' => now(), 'updated_at' => now()]);
            }

            return $ids;
        });

        $this->audit->record('gate_code.revoked', 'success', $actor->id, 'gate_code', $code->id, [
            'event_id' => $code->event_id, 'gate_id' => $code->gate_id, 'reason' => $reason, 'assignments_revoked' => count($revokedIds),
        ]);
        foreach ($revokedIds as $id) {
            $this->audit->record('staff.revoked', 'success', $actor->id, 'staff_assignment', $id, [
                'event_id' => $code->event_id, 'reason' => 'gate_code_revoked', 'gate_code_id' => $code->id,
            ]);
        }

        return count($revokedIds);
    }

    // ---------------------------------------------------------------- staff

    /**
     * Everything in one transaction: staff role (if missing), device (new or this phone's existing one),
     * assignment for the code's event + gate. The event and gate always come from the code.
     *
     * @return array{code: GateCode, event: Event, gate: Gate, assignment: StaffAssignment, device: Device, device_token: ?string, already_joined: bool}
     */
    public function join(User $staff, string $input, ?string $publicKey, ?string $deviceName, ?Device $currentDevice, ?string $expectEventId, ?string $expectGateId): array
    {
        $normalized = self::normalize($input);
        $known = $normalized ? GateCode::query()->where('code_hash', self::hash($normalized))->first() : null;
        if (! $known) {
            $this->refuse($staff, null, 'unknown_code');
        }

        try {
            $result = DB::transaction(fn () => $this->joinLocked($staff, $known->id, $publicKey, $deviceName, $currentDevice, $expectEventId, $expectGateId), attempts: 3);
        } catch (JoinRefused $e) {
            $this->refuse($staff, $known->id, $e->reason, $e->field, $e->getMessage() ?: null);
        }
        $this->access->forget($staff);

        return $result;
    }

    private function joinLocked(User $staff, string $codeId, ?string $publicKey, ?string $deviceName, ?Device $currentDevice, ?string $expectEventId, ?string $expectGateId): array
    {
        $code = GateCode::query()->lockForUpdate()->findOrFail($codeId);
        if ($code->status === GateCode::STATUS_REVOKED) {
            throw new JoinRefused('code_revoked');
        }
        if ($code->status === GateCode::STATUS_REPLACED) {
            throw new JoinRefused('code_replaced');
        }
        if (! $code->expires_at->isFuture()) {
            throw new JoinRefused('code_expired');
        }
        $event = Event::query()->findOrFail($code->event_id);
        $gate = Gate::query()->findOrFail($code->gate_id);
        if ($event->status === Event::STATUS_CANCELLED || ! $event->ends_at->isFuture()) {
            throw new JoinRefused('event_closed');
        }
        if (! $gate->isActive()) {
            throw new JoinRefused('gate_closed');
        }
        // The code decides the event and gate. A client that names another one is refused, never re-pointed.
        if ($expectEventId !== null && $expectEventId !== $event->id) {
            throw new JoinRefused('code_for_other_event', 'event_id', 'This code is for a different event.');
        }
        if ($expectGateId !== null && $expectGateId !== $gate->id) {
            throw new JoinRefused('code_for_other_gate', 'gate_id', 'This code is for a different gate.');
        }
        // Removal by the organizer sticks: the same code cannot bring the person back (a new code can).
        $removed = StaffAssignment::query()->where('user_id', $staff->id)->where('event_id', $event->id)->where('gate_id', $gate->id)
            ->where('gate_code_id', $code->id)->where('status', StaffAssignment::STATUS_REVOKED)->exists();
        if ($removed) {
            throw new JoinRefused('removed_by_organizer', 'code', 'You were removed from this gate. Ask the organizer for a new code.');
        }

        $roleGranted = $this->ensureStaffRole($staff, $code);
        [$device, $token, $newDevice] = $this->deviceFor($staff, $event, $code, $currentDevice, $publicKey, $deviceName);

        $existing = StaffAssignment::query()->where('user_id', $staff->id)->where('event_id', $event->id)
            ->where('gate_id', $gate->id)->where('device_id', $device->id)->lockForUpdate()->first();
        $already = $existing && $existing->status === StaffAssignment::STATUS_ACTIVE;
        if (! $already) {
            $values = [
                'status' => StaffAssignment::STATUS_ACTIVE, 'starts_at' => null, 'ends_at' => $event->ends_at,
                'assigned_by' => $code->issued_by, 'gate_code_id' => $code->id, 'revoked_at' => null,
            ];
            if ($existing) {
                $existing->forceFill($values)->save();
                $assignment = $existing;
            } else {
                $assignment = StaffAssignment::query()->forceCreate($values + [
                    'user_id' => $staff->id, 'event_id' => $event->id, 'gate_id' => $gate->id, 'device_id' => $device->id,
                ]);
            }
            $this->audit->record('staff.assigned', 'success', $staff->id, 'staff_assignment', $assignment->id, [
                'event_id' => $event->id, 'user_id' => $staff->id, 'gate_id' => $gate->id, 'device_id' => $device->id,
                'ends_at' => $event->ends_at->toIso8601ZuluString(), 'via' => 'gate_code', 'gate_code_id' => $code->id,
                'approved_by' => $code->issued_by, 'reactivated' => (bool) $existing,
            ]);
            $code->forceFill(['join_count' => $code->join_count + 1])->save();
        } else {
            $assignment = $existing;
        }

        $this->audit->record('gate_code.joined', 'success', $staff->id, 'gate_code', $code->id, [
            'event_id' => $event->id, 'gate_id' => $gate->id, 'assignment_id' => $assignment->id, 'device_id' => $device->id,
            'new_device' => $newDevice, 'staff_role_granted' => $roleGranted, 'already_joined' => $already,
        ]);

        return ['code' => $code, 'event' => $event, 'gate' => $gate, 'assignment' => $assignment->fresh(), 'device' => $device->fresh(), 'device_token' => $token, 'already_joined' => $already];
    }

    /** The code approves the person: an account without the staff role gets it (it only allows scanning where assigned). */
    private function ensureStaffRole(User $staff, GateCode $code): bool
    {
        $roleId = Role::idFor(Role::STAFF);
        $row = UserRoleAssignment::query()->where('user_id', $staff->id)->where('role_id', $roleId)
            ->whereNull('scope_type')->whereNull('scope_id')->lockForUpdate()->orderByDesc('created_at')->first();
        if ($row && $row->revoked_at === null) {
            return false;
        }
        if ($row) {
            $row->forceFill(['revoked_at' => null, 'granted_by' => $code->issued_by, 'permissions' => null])->save();
        } else {
            UserRoleAssignment::create(['user_id' => $staff->id, 'role_id' => $roleId, 'scope_type' => null, 'scope_id' => null, 'granted_by' => $code->issued_by]);
        }
        $this->audit->record('staff.role_granted', 'success', $staff->id, 'user', $staff->id, [
            'role' => Role::STAFF, 'via' => 'gate_code', 'gate_code_id' => $code->id, 'code_issued_by' => $code->issued_by,
        ]);

        return true;
    }

    /**
     * Reuses the phone's current device when it is approved, usable for this organizer and holds the same key
     * the phone sends now. Otherwise registers a new, automatically approved device for this organizer.
     *
     * @return array{0: Device, 1: ?string, 2: bool}
     */
    private function deviceFor(User $staff, Event $event, GateCode $code, ?Device $current, ?string $publicKey, ?string $name): array
    {
        $canonical = null;
        if ($publicKey !== null) {
            $raw = base64_decode(trim($publicKey), true);
            if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                throw new JoinRefused('bad_public_key', 'public_key', 'public_key must be base64 that decodes to exactly 32 bytes (an Ed25519 public key).');
            }
            $canonical = base64_encode($raw);
        }
        if ($current) {
            $locked = Device::query()->lockForUpdate()->find($current->id);
            $sameOrganizer = $locked && ($locked->organizer_id === null || $locked->organizer_id === $event->organizer_id);
            if ($locked && $locked->isApproved() && $sameOrganizer && $locked->public_key === $canonical) {
                return [$locked, null, false];
            }
        }
        try {
            [$device, $token] = $this->devices->registerViaGateCode(
                $name ?: mb_substr($staff->name, 0, 60)."'s phone", $event->organizer_id, $canonical, $staff, $code->issued_by, $code->id,
            );
        } catch (InvalidArgumentException $e) {
            throw new JoinRefused('bad_public_key', 'public_key', $e->getMessage());
        }

        return [$device, $token, true];
    }

    /** One message for every unusable code, so the reply never tells a guesser which codes exist. */
    private function refuse(User $staff, ?string $codeId, string $reason, string $field = 'code', ?string $message = null): never
    {
        $this->audit->record('gate_code.join_failed', 'denied', $staff->id, $codeId ? 'gate_code' : null, $codeId, ['reason' => $reason]);

        throw ValidationException::withMessages([$field => $message ?? 'This gate code is not valid. Check it, or ask the organizer for a new one.']);
    }

    public static function presentForOrganizer(GateCode $c): array
    {
        return [
            'id' => $c->id, 'event_id' => $c->event_id, 'gate_id' => $c->gate_id, 'status' => $c->state(),
            'expires_at' => $c->expires_at->toIso8601ZuluString(), 'issued_by' => $c->issued_by,
            'revoked_at' => $c->revoked_at?->toIso8601ZuluString(), 'join_count' => $c->join_count,
            'created_at' => $c->created_at?->toIso8601ZuluString(),
            // Brief E §7: the code itself, always visible to the organizer while it can still be used to join.
            // A replaced, revoked or expired code is never shown again. null = issued before codes were kept.
            'code' => $c->state() === GateCode::STATUS_ACTIVE ? self::storedCode($c) : null,
        ];
    }

    /** The stored code in its display form (XXXXX-XXXXX), or null when there is no readable copy. */
    private static function storedCode(GateCode $c): ?string
    {
        try {
            $plain = $c->code_encrypted;
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            return null; // the app key changed since: the code cannot be read, issue a new one
        }

        return is_string($plain) && self::normalize($plain) !== null ? self::display(self::normalize($plain)) : null;
    }
}
