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
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Identity\Services\DeviceService;
use App\Support\PublicCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * OD-047: staff connect requests. In the scanner app a signed-in person taps "connect me as staff"; an organizer
 * (for an own event) or an admin answers with an event + gate; the phone that asked then sets itself up.
 *
 * Who is allowed to do what:
 *  - Asking costs nothing and grants nothing. One open request per person.
 *  - An organizer sees a waiting request when it was sent from the staff link of one of the organizer's own
 *    events, when the person has worked one of the organizer's events before, when the organizer types the
 *    reference code shown on that person's phone, or — Brief H H-D1, DECISION-1 decided by the owner
 *    (voice call 2026-12-12 ~16:29) — when it is a first-timer's request from plain /scanner with no event
 *    named: it is listed in every organizer's inbox as an unaddressed request, and the organizer who answers
 *    it picks one of their own events + an active gate for it. An admin with the platform-wide staff.manage
 *    grant sees all.
 *    Brief H H-D1 v2 (owner decision 2026-12-13, PM judgment on his blanket order) puts two guards on the
 *    unaddressed pool: (1) an organizer declining an unaddressed request declines only for their own
 *    organizer scope (recorded in staff_connect_request_declines; the request stays pending for every other
 *    organizer until someone approves it), and (2) an unaddressed request shows the organizer a masked email
 *    and no device detail until it is approved, when the approving organizer sees the full details. The
 *    admin list is untouched by either guard.
 *  - Approving fixes the event and the gate and records who approved. Nothing else happens yet.
 *  - Only the phone that asked can finish: it proves it with a signature from its own device key over
 *    PROOF_LABEL + request id + account id. Finishing does what a Gate Code join does, in one transaction: staff
 *    role (if missing), device (this phone's current one, or a new one approved at once), assignment for the
 *    approved event + gate until the event ends. The raw device token goes to that phone once and nowhere else.
 *  - The approver must still hold staff.manage for the event when the phone finishes, the event must be open and
 *    the gate active. Otherwise the request is closed and nothing is granted.
 *  - Removing the person afterwards is the existing "remove staff" (organizer) / "revoke assignment" (admin).
 */
final class StaffConnectService
{
    public const CODE_PREFIX = 'SC';

    public const CODE_LENGTH = 6;

    /** First line of the text the phone signs to finish an approved request. */
    public const PROOF_LABEL = 'tickabo-staff-connect:v1';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly DeviceService $devices,
        private readonly AccessControl $access,
    ) {}

    // ---------------------------------------------------------------- reference code

    /** "sc-k7p 3qx" / "K7P3QX" -> "SC-K7P3QX"; anything that is not a reference code -> null. */
    public static function normalizeCode(?string $input): ?string
    {
        $s = strtoupper(preg_replace('/[\s\-]+/', '', (string) $input) ?? '');
        if (strlen($s) === self::CODE_LENGTH + strlen(self::CODE_PREFIX) && str_starts_with($s, self::CODE_PREFIX)) {
            $s = substr($s, strlen(self::CODE_PREFIX));
        }
        $code = self::CODE_PREFIX.'-'.$s;

        return PublicCode::isValid(self::CODE_PREFIX, self::CODE_LENGTH, $code) ? $code : null;
    }

    public static function proofText(string $requestId, string $userId): string
    {
        return self::PROOF_LABEL."\n".$requestId."\n".$userId;
    }

    // ---------------------------------------------------------------- the phone

    /**
     * Opens a request, or returns the one that is already open. A request that was approved for another phone
     * (another key) is replaced, because this phone could never finish it.
     *
     * @return array{0: StaffConnectRequest, 1: bool} [request, whether a new one was created]
     */
    public function request(User $staff, ?string $publicKey, ?string $deviceName, ?string $eventId): array
    {
        $key = $this->canonicalKey($publicKey);
        $hint = $this->eventHint($eventId);

        try {
            [$request, $created, $replaced] = DB::transaction(function () use ($staff, $key, $deviceName, $hint) {
                $open = StaffConnectRequest::query()->where('open_user_id', $staff->id)->lockForUpdate()->first();
                $replaced = null;
                if ($open) {
                    $usable = $open->expires_at->isFuture()
                        && ($open->status === StaffConnectRequest::STATUS_PENDING || $open->public_key === $key);
                    if ($usable) {
                        if ($open->status === StaffConnectRequest::STATUS_PENDING) {
                            $open->forceFill([
                                'public_key' => $key, 'device_name' => $deviceName ?? $open->device_name,
                                'requested_event_id' => $hint ?? $open->requested_event_id, 'expires_at' => $this->pendingExpiry(),
                            ])->save();
                            // Brief H H-D1 v2: a fresh ask is a fresh ask — an organizer who declined the
                            // earlier ask sees the request again (the person may now name that organizer's event).
                            DB::table('staff_connect_request_declines')->where('staff_connect_request_id', $open->id)->delete();
                        }

                        return [$open, false, null];
                    }
                    $expired = ! $open->expires_at->isFuture();
                    $open->forceFill([
                        'status' => $expired ? StaffConnectRequest::STATUS_EXPIRED : StaffConnectRequest::STATUS_CANCELLED, 'open_user_id' => null,
                    ])->save();
                    $replaced = [$open->id, $expired ? 'expired' : 'another_phone'];
                }
                $new = new StaffConnectRequest;
                $new->forceFill([
                    'user_id' => $staff->id, 'open_user_id' => $staff->id, 'status' => StaffConnectRequest::STATUS_PENDING,
                    'ref_code' => PublicCode::unique(self::CODE_PREFIX, self::CODE_LENGTH, fn ($c) => StaffConnectRequest::query()->where('ref_code', $c)->exists()),
                    'public_key' => $key, 'device_name' => $deviceName, 'requested_event_id' => $hint, 'expires_at' => $this->pendingExpiry(),
                ])->save();

                return [$new, true, $replaced];
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            // Two taps at the same moment: the other one created the request. Hand that one back.
            $request = StaffConnectRequest::query()->where('open_user_id', $staff->id)->firstOrFail();

            return [$request, false];
        }

        if ($replaced) {
            $this->audit->record('staff.connect_closed', 'info', $staff->id, 'staff_connect_request', $replaced[0], ['reason' => $replaced[1]]);
        }
        if ($created) {
            $this->audit->record('staff.connect_requested', 'success', $staff->id, 'staff_connect_request', $request->id, [
                'requested_event_id' => $hint, 'key_fingerprint' => $key ? substr($key, 0, 8) : null,
            ]);
        }

        return [$request->fresh(), $created];
    }

    /** The person's open request; when there is none, the latest one (so the phone can say what became of it). */
    public function current(User $staff): ?StaffConnectRequest
    {
        return StaffConnectRequest::query()->where('open_user_id', $staff->id)->first()
            ?? StaffConnectRequest::query()->where('user_id', $staff->id)->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /** The person withdraws the open request (waiting or already approved). Null when there was none. */
    public function cancel(User $staff): ?StaffConnectRequest
    {
        $closed = DB::transaction(function () use ($staff) {
            $open = StaffConnectRequest::query()->where('open_user_id', $staff->id)->lockForUpdate()->first();
            if (! $open) {
                return null;
            }
            $open->forceFill(['status' => StaffConnectRequest::STATUS_CANCELLED, 'open_user_id' => null])->save();

            return $open;
        });
        if ($closed) {
            $this->audit->record('staff.connect_cancelled', 'success', $staff->id, 'staff_connect_request', $closed->id, ['event_id' => $closed->event_id]);
        }

        return $closed;
    }

    /**
     * The phone finishes an approved request. Everything in one transaction; nothing is granted unless all of it holds.
     *
     * @return array{request: StaffConnectRequest, event: Event, gate: Gate, assignment: StaffAssignment, device: Device, device_token: ?string, already_assigned: bool}
     */
    public function complete(User $staff, ?string $publicKey, ?string $proof, ?string $deviceName, ?Device $currentDevice): array
    {
        $key = $this->canonicalKey($publicKey);

        $result = DB::transaction(fn () => $this->completeLocked($staff, $key, $proof, $deviceName, $currentDevice), attempts: 3);
        if (isset($result['refused'])) {
            $this->audit->record('staff.connect_complete_failed', 'denied', $staff->id, 'staff_connect_request', $result['id'] ?? null, ['reason' => $result['refused']]);

            throw ValidationException::withMessages([$result['field'] => $result['message']]);
        }
        $this->access->forget($staff);

        return $result;
    }

    private function completeLocked(User $staff, ?string $key, ?string $proof, ?string $deviceName, ?Device $currentDevice): array
    {
        $refuse = fn (string $reason, string $message, ?StaffConnectRequest $r = null, string $field = 'request') => ['refused' => $reason, 'message' => $message, 'field' => $field, 'id' => $r?->id];

        $request = StaffConnectRequest::query()->where('open_user_id', $staff->id)->lockForUpdate()->first();
        if (! $request || $request->status !== StaffConnectRequest::STATUS_APPROVED) {
            return $refuse('not_approved', 'There is no approved connect request for this account.', $request);
        }
        // The approval is for the phone that asked: same key, and a signature only that phone can make.
        if ($request->public_key !== null) {
            if ($key === null || ! hash_equals($request->public_key, $key)) {
                return $refuse('other_phone', 'This request was approved for another phone. Send a new request from this one.', $request, 'public_key');
            }
            $signature = is_string($proof) ? base64_decode($proof, true) : false;
            if ($signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
                || ! sodium_crypto_sign_verify_detached($signature, self::proofText($request->id, $staff->id), base64_decode($request->public_key, true))) {
                return $refuse('bad_proof', 'This phone could not prove it is the one that asked. Send a new request.', $request, 'proof');
            }
        }

        $event = Event::query()->find($request->event_id);
        $gate = Gate::query()->find($request->gate_id);
        $approver = $request->decided_by ? User::query()->find($request->decided_by) : null;
        $closed = match (true) {
            ! $event || $event->status === Event::STATUS_CANCELLED || ! $event->ends_at?->isFuture() => 'event_closed',
            ! $gate || $gate->event_id !== $event->id || ! $gate->isActive() => 'gate_closed',
            ! $approver || ! $this->access->can($approver, 'staff.manage', $event->organizer_id) => 'approver_no_longer_allowed',
            default => null,
        };
        if ($closed !== null) {
            // The approval can no longer be honoured: close the request so the person can ask again.
            $request->forceFill(['status' => StaffConnectRequest::STATUS_EXPIRED, 'open_user_id' => null])->save();

            return $refuse($closed, 'This approval can no longer be used. Send a new request.', $request);
        }

        // From here on everything is granted together or not at all (the key was already checked to be a valid one).
        $roleGranted = $this->ensureStaffRole($staff, $request);
        [$device, $token, $newDevice] = $this->deviceFor($staff, $event, $request, $currentDevice, $key, $deviceName);

        $existing = StaffAssignment::query()->where('user_id', $staff->id)->where('event_id', $event->id)
            ->where('gate_id', $gate->id)->where('device_id', $device->id)->lockForUpdate()->first();
        $already = $existing && $existing->status === StaffAssignment::STATUS_ACTIVE;
        if (! $already) {
            $values = [
                'status' => StaffAssignment::STATUS_ACTIVE, 'starts_at' => null, 'ends_at' => $event->ends_at,
                'assigned_by' => $request->decided_by, 'gate_code_id' => null, 'revoked_at' => null,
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
                'ends_at' => $event->ends_at->toIso8601ZuluString(), 'via' => 'connect_request', 'connect_request_id' => $request->id,
                'approved_by' => $request->decided_by, 'reactivated' => (bool) $existing,
            ]);
        } else {
            $assignment = $existing;
        }

        $request->forceFill([
            'status' => StaffConnectRequest::STATUS_CONNECTED, 'open_user_id' => null, 'assignment_id' => $assignment->id,
            'device_id' => $device->id, 'connected_at' => now(),
        ])->save();
        $this->audit->record('staff.connect_completed', 'success', $staff->id, 'staff_connect_request', $request->id, [
            'event_id' => $event->id, 'gate_id' => $gate->id, 'assignment_id' => $assignment->id, 'device_id' => $device->id,
            'new_device' => $newDevice, 'staff_role_granted' => $roleGranted, 'already_assigned' => $already, 'approved_by' => $request->decided_by,
        ]);

        return [
            'request' => $request, 'event' => $event, 'gate' => $gate, 'assignment' => $assignment->fresh(), 'device' => $device->fresh(),
            'device_token' => $token, 'already_assigned' => $already,
        ];
    }

    /** The approval covers the person: an account without the staff role gets it (it only allows scanning where assigned). */
    private function ensureStaffRole(User $staff, StaffConnectRequest $request): bool
    {
        $roleId = Role::idFor(Role::STAFF);
        $row = UserRoleAssignment::query()->where('user_id', $staff->id)->where('role_id', $roleId)
            ->whereNull('scope_type')->whereNull('scope_id')->lockForUpdate()->orderByDesc('created_at')->first();
        if ($row && $row->revoked_at === null) {
            return false;
        }
        if ($row) {
            $row->forceFill(['revoked_at' => null, 'granted_by' => $request->decided_by, 'permissions' => null])->save();
        } else {
            UserRoleAssignment::create(['user_id' => $staff->id, 'role_id' => $roleId, 'scope_type' => null, 'scope_id' => null, 'granted_by' => $request->decided_by]);
        }
        $this->audit->record('staff.role_granted', 'success', $staff->id, 'user', $staff->id, [
            'role' => Role::STAFF, 'via' => 'connect_request', 'connect_request_id' => $request->id, 'approved_by' => $request->decided_by,
        ]);

        return true;
    }

    /**
     * Same rule as a Gate Code join: keep the phone's current device when it is approved, usable for this organizer
     * and holds the key the phone sends now; otherwise register a new device for this organizer, approved at once.
     *
     * @return array{0: Device, 1: ?string, 2: bool}
     */
    private function deviceFor(User $staff, Event $event, StaffConnectRequest $request, ?Device $current, ?string $key, ?string $name): array
    {
        if ($current) {
            $locked = Device::query()->lockForUpdate()->find($current->id);
            $sameOrganizer = $locked && ($locked->organizer_id === null || $locked->organizer_id === $event->organizer_id);
            if ($locked && $locked->isApproved() && $sameOrganizer && $locked->public_key === $key) {
                return [$locked, null, false];
            }
        }
        [$device, $token] = $this->devices->registerViaConnectRequest(
            $name ?: ($request->device_name ?: mb_substr($staff->name, 0, 60)."'s phone"), $event->organizer_id, $key, $staff, $request->decided_by, $request->id,
        );

        return [$device, $token, true];
    }

    // ---------------------------------------------------------------- organizer / admin

    /** Open requests an organizer of this event may see (see the class comment), newest first. */
    public function visibleFor(Event $event, ?string $code = null): Builder
    {
        return StaffConnectRequest::query()->where(fn (Builder $q) => $this->visibility($q, $event, $code))
            ->orderByDesc('created_at')->orderByDesc('id');
    }

    /**
     * Open requests an organizer may see across ALL of their own events — the dashboard inbox (Phase 4, read-only).
     * The same visibility rule as visibleFor(), applied to the organizer's whole event set instead of one event:
     * addressed to one of their events, or from someone who worked for them (and did not ask for another
     * organizer's event), or found with the SC- code, or — Brief H H-D1 — a first-timer's request from plain
     * /scanner with no event named: it is listed as an unaddressed request ("No event yet") and the organizer
     * who answers it picks one of their own events + gate. Once approved for an event it belongs to that
     * event's organizer only. $organizerIds null is the platform-wide grant (same convention as
     * OrganizerEventController::index); an empty list sees nothing.
     */
    public function visibleForOrganizer(?array $organizerIds, ?string $code = null): Builder
    {
        return StaffConnectRequest::query()->where(fn (Builder $q) => $this->visibilityScoped($q, $organizerIds, null, $code))
            ->orderByDesc('created_at')->orderByDesc('id');
    }

    /** One request by id, only if this event's organizer may see it. */
    public function findVisible(Event $event, string $requestId, ?string $code = null): ?StaffConnectRequest
    {
        return Str::isUuid($requestId)
            ? StaffConnectRequest::query()->whereKey($requestId)->where(fn (Builder $q) => $this->visibility($q, $event, $code))->first()
            : null;
    }

    private function visibility(Builder $q, Event $event, ?string $code): void
    {
        $this->visibilityScoped($q, [$event->organizer_id], $event->id, $code);
    }

    /**
     * The one visibility rule, for one event ($eventId set) or for a whole organizer set ($eventId null, in which
     * case an addressed request counts when it names any of those organizers' events). $organizerIds null is the
     * platform-wide grant: every event is theirs. Kept as one method so the per-event list, the organizer inbox
     * and the admin-facing rule cannot drift apart. Brief H H-D1 adds the fourth arm: a pending request with no
     * event named (plain /scanner, first-timer) is visible to every organizer in scope until somebody answers it.
     * The arms sit in one nested OR group so the H-D1 v2 decline exclusion below ANDs over all of them — an
     * `and` written after an `orWhere` would bind to the last arm only.
     */
    private function visibilityScoped(Builder $q, ?array $organizerIds, ?string $eventId, ?string $code): void
    {
        $now = now();
        $ownEvents = DB::table('events')->select('id');
        if ($organizerIds !== null) {
            $ownEvents->whereIn('organizer_id', $organizerIds);
        }
        $knownPeople = DB::table('staff_assignments as sa')->join('events as se', 'se.id', '=', 'sa.event_id')
            ->select('sa.user_id');
        if ($organizerIds !== null) {
            $knownPeople->whereIn('se.organizer_id', $organizerIds);
        }

        $q->where(function (Builder $g) use ($now, $ownEvents, $knownPeople, $eventId, $organizerIds, $code) {
            // Waiting, and addressed to this event (or one of these organizers' events), or sent by someone who has
            // worked for this organizer (and did not ask for another organizer's event).
            $g->where(fn (Builder $w) => $w->where('status', StaffConnectRequest::STATUS_PENDING)->where('expires_at', '>', $now)
                ->where(fn (Builder $v) => $v
                    ->where(fn (Builder $a) => $eventId !== null ? $a->where('requested_event_id', $eventId) : $a->whereIn('requested_event_id', $ownEvents))
                    ->orWhere(fn (Builder $k) => $k->whereIn('user_id', $knownPeople)
                        ->where(fn (Builder $h) => $h->whereNull('requested_event_id')->orWhereIn('requested_event_id', $ownEvents)))));
            // Brief H H-D1 (DECISION-1 decided): a first-timer's request from plain /scanner names no event, so no
            // single organizer owns it — it is listed for every organizer in scope as an unaddressed request, and the
            // organizer who answers it picks one of their own events + gate (the per-event approve/decline endpoints
            // still enforce own-event access, and approve() still needs an active gate of an open event, so an
            // organizer can only ever claim the person for their own event). An empty scope still sees nothing.
            if ($organizerIds !== []) {
                $g->orWhere(fn (Builder $w) => $w->where('status', StaffConnectRequest::STATUS_PENDING)->where('expires_at', '>', $now)
                    ->whereNull('requested_event_id'));
            }
            // Approved for this event (or one of these organizers' events) and not finished by the phone yet.
            $g->orWhere(fn (Builder $w) => $w->where('status', StaffConnectRequest::STATUS_APPROVED)->where('expires_at', '>', $now)
                ->where(fn (Builder $a) => $eventId !== null ? $a->where('event_id', $eventId) : $a->whereIn('event_id', $ownEvents)));
            // The person showed their phone: the reference code finds a waiting request whoever it was addressed to.
            $normalized = self::normalizeCode($code);
            if ($normalized !== null) {
                $g->orWhere(fn (Builder $w) => $w->where('status', StaffConnectRequest::STATUS_PENDING)->where('expires_at', '>', $now)->where('ref_code', $normalized));
            }
        });
        // Brief H H-D1 v2 (guard 1): a pending unaddressed request an organizer in scope has declined is
        // invisible to that organizer — for every arm above (addressed, known-person, code, unaddressed).
        // It stays visible to every other organizer until someone approves it. The exclusion is scoped to
        // pending + unaddressed rows, so an approval — including an admin approving for an event whose
        // organizer declined — still reaches that event's organizer. The platform-wide grant (null scope)
        // is untouched: an admin sees all.
        if ($organizerIds !== null) {
            // whereNotExists hands the closure the base query builder, not the Eloquent one.
            $q->whereNotExists(fn (QueryBuilder $sub) => $sub->select(DB::raw(1))->from('staff_connect_request_declines as d')
                ->whereColumn('d.staff_connect_request_id', 'staff_connect_requests.id')
                ->whereIn('d.organizer_id', $organizerIds)
                ->where('staff_connect_requests.status', StaffConnectRequest::STATUS_PENDING)
                ->whereNull('staff_connect_requests.requested_event_id'));
        }
    }

    /** Every open request, for an admin with the platform-wide grant. */
    public function openForAdmin(): Builder
    {
        return StaffConnectRequest::query()->whereIn('status', StaffConnectRequest::OPEN)->where('expires_at', '>', now())
            ->orderByDesc('created_at')->orderByDesc('id');
    }

    public function approve(StaffConnectRequest $request, User $actor, Event $event, string $gateId, bool $byAdmin): StaffConnectRequest
    {
        if ($event->status === Event::STATUS_CANCELLED) {
            throw ValidationException::withMessages(['event' => 'Staff cannot be connected to a cancelled event.']);
        }
        if (! $event->ends_at?->isFuture()) {
            throw ValidationException::withMessages(['event' => 'This event has already ended.']);
        }
        $gate = Str::isUuid($gateId) ? Gate::query()->whereKey($gateId)->where('event_id', $event->id)->first() : null;
        if (! $gate || ! $gate->isActive()) {
            throw ValidationException::withMessages(['gate_id' => 'The gate must be an active gate of this event.']);
        }

        $approved = DB::transaction(function () use ($request, $actor, $event, $gate) {
            $locked = StaffConnectRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($locked->status !== StaffConnectRequest::STATUS_PENDING || ! $locked->expires_at->isFuture()) {
                throw ValidationException::withMessages(['request' => 'This request is no longer waiting for an answer.']);
            }
            $person = User::query()->find($locked->user_id);
            if (! $person || ! $person->isActive()) {
                throw ValidationException::withMessages(['request' => 'This account is not active.']);
            }
            $locked->forceFill([
                'status' => StaffConnectRequest::STATUS_APPROVED, 'event_id' => $event->id, 'gate_id' => $gate->id,
                'decided_by' => $actor->id, 'decided_at' => now(), 'decline_reason' => null,
                // The phone may finish until the event ends; after that the approval is worth nothing.
                'expires_at' => $event->ends_at,
            ])->save();

            return $locked;
        });

        $this->audit->record('staff.connect_approved', 'success', $actor->id, 'staff_connect_request', $approved->id, [
            'event_id' => $event->id, 'gate_id' => $gate->id, 'user_id' => $approved->user_id, 'by_admin' => $byAdmin,
        ]);

        return $approved->fresh();
    }

    /**
     * Refuses a waiting request, or takes back an approval the phone has not used yet.
     *
     * Brief H H-D1 v2 (guard 1): when an organizer declines a PENDING request that names no event, the decline
     * is theirs alone — one row in staff_connect_request_declines for their organizer scope, and the request
     * stays pending for every other organizer. $organizerId is the declining organizer scope (the event's
     * organizer_id on the organizer route; null on the admin route, which always closes the shared record).
     * Addressed requests and approvals taken back still close the shared record.
     */
    public function decline(StaffConnectRequest $request, User $actor, ?string $reason, bool $byAdmin, ?string $organizerId = null): StaffConnectRequest
    {
        $declined = DB::transaction(function () use ($request, $actor, $reason, $byAdmin, $organizerId) {
            $locked = StaffConnectRequest::query()->lockForUpdate()->findOrFail($request->id);
            if (! $locked->isOpen()) {
                throw ValidationException::withMessages(['request' => 'This request is already closed.']);
            }
            if (! $byAdmin && $organizerId !== null && $locked->status === StaffConnectRequest::STATUS_PENDING
                && $locked->requested_event_id === null) {
                DB::table('staff_connect_request_declines')->insertOrIgnore([
                    'id' => (string) Str::uuid(), 'staff_connect_request_id' => $locked->id, 'organizer_id' => $organizerId,
                    'declined_by' => $actor->id, 'decline_reason' => $reason, 'created_at' => now(), 'updated_at' => now(),
                ]);

                return $locked;
            }
            $locked->forceFill([
                'status' => StaffConnectRequest::STATUS_DECLINED, 'open_user_id' => null,
                'decided_by' => $actor->id, 'decided_at' => now(), 'decline_reason' => $reason,
            ])->save();

            return $locked;
        });

        $this->audit->record('staff.connect_declined', 'success', $actor->id, 'staff_connect_request', $declined->id, [
            'event_id' => $declined->event_id, 'user_id' => $declined->user_id, 'reason' => $reason, 'by_admin' => $byAdmin,
            'organizer_id' => $organizerId,
        ]);

        return $declined->fresh();
    }

    // ---------------------------------------------------------------- presenting

    /**
     * For the organizer and admin lists: who asked, from which phone, for what. Never a key or a token.
     *
     * Brief H H-D1 v2 (guard 2): with $maskUnaddressed, an unaddressed request that is still pending shows
     * the organizer the applicant's name and a masked email (first character + *** + @domain) and no device
     * detail. Once approved, the approving organizer sees the full email and device. The admin list never
     * masks (it calls this without the flag).
     */
    public static function presentMany(iterable $requests, bool $maskUnaddressed = false): array
    {
        $rows = collect($requests);
        $users = DB::table('users')->whereIn('id', $rows->pluck('user_id')->merge($rows->pluck('decided_by'))->filter()->unique()->all())->get(['id', 'name', 'email'])->keyBy('id');
        $events = DB::table('events')->whereIn('id', $rows->pluck('requested_event_id')->merge($rows->pluck('event_id'))->filter()->unique()->all())
            ->get(['id', 'public_code', 'title'])->keyBy('id');
        $gates = DB::table('gates')->whereIn('id', $rows->pluck('gate_id')->filter()->unique()->all())->pluck('name', 'id');
        $event = fn (?string $id) => $id && isset($events[$id]) ? ['id' => $id, 'code' => $events[$id]->public_code, 'title' => $events[$id]->title] : null;

        return $rows->map(function (StaffConnectRequest $r) use ($maskUnaddressed, $users, $gates, $event) {
            $masked = $maskUnaddressed && $r->requested_event_id === null && $r->status === StaffConnectRequest::STATUS_PENDING;
            $email = $users[$r->user_id]->email ?? null;

            return [
                'id' => $r->id,
                'code' => $r->ref_code,
                'status' => $r->state(),
                'user' => ['id' => $r->user_id, 'name' => $users[$r->user_id]->name ?? null, 'email' => $masked ? self::maskEmail($email) : $email],
                'device_name' => $masked ? null : $r->device_name,
                'has_device_key' => $masked ? false : $r->public_key !== null,
                'requested_event' => $event($r->requested_event_id),
                'event' => $event($r->event_id),
                'gate' => $r->gate_id ? ['id' => $r->gate_id, 'name' => $gates[$r->gate_id] ?? null] : null,
                'decided_by' => $r->decided_by ? ($users[$r->decided_by]->name ?? null) : null,
                'decided_at' => $r->decided_at?->toIso8601ZuluString(),
                'created_at' => $r->created_at?->toIso8601ZuluString(),
                'expires_at' => $r->expires_at->toIso8601ZuluString(),
            ];
        })->values()->all();
    }

    /** First character of the local part, then ***, then the domain: taibur.trial@gmail.com -> t***@gmail.com. */
    public static function maskEmail(?string $email): ?string
    {
        if ($email === null || ! str_contains($email, '@')) {
            return $email;
        }
        [$local, $domain] = explode('@', $email, 2);

        return mb_substr($local, 0, 1).'***@'.$domain;
    }

    /** For the phone that asked: its own request. No names of other people, no reason text. */
    public static function presentForStaff(StaffConnectRequest $r): array
    {
        $event = $r->event_id ? DB::table('events')->where('id', $r->event_id)->first(['id', 'public_code', 'title', 'status']) : null;
        $gate = $r->gate_id ? DB::table('gates')->where('id', $r->gate_id)->first(['id', 'name']) : null;

        return [
            'id' => $r->id,
            'code' => $r->ref_code,
            'status' => $r->state(),
            'has_device_key' => $r->public_key !== null,
            'event' => $event ? ['id' => $event->id, 'code' => $event->public_code, 'title' => $event->title, 'status' => $event->status] : null,
            'gate' => $gate ? ['id' => $gate->id, 'name' => $gate->name] : null,
            'created_at' => $r->created_at?->toIso8601ZuluString(),
            'expires_at' => $r->expires_at->toIso8601ZuluString(),
        ];
    }

    // ---------------------------------------------------------------- helpers

    private function pendingExpiry(): Carbon
    {
        return now()->addHours(max(1, (int) config('tickabo.staff_connect.pending_ttl_hours', 24)));
    }

    private function canonicalKey(?string $publicKey): ?string
    {
        if ($publicKey === null || trim($publicKey) === '') {
            return null;
        }
        $raw = base64_decode(trim($publicKey), true);
        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw ValidationException::withMessages(['public_key' => 'public_key must be base64 that decodes to exactly 32 bytes (an Ed25519 public key).']);
        }

        return base64_encode($raw);
    }

    /** The event named by the staff link, when it is an event a person could still be connected to. Otherwise no hint. */
    private function eventHint(?string $eventId): ?string
    {
        if (! is_string($eventId) || ! Str::isUuid($eventId)) {
            return null;
        }
        $event = Event::query()->find($eventId);

        return $event && $event->status !== Event::STATUS_CANCELLED && $event->ends_at?->isFuture() ? $event->id : null;
    }
}
