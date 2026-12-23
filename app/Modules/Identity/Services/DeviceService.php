<?php

namespace App\Modules\Identity\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Device lifecycle. Enrollment UI/approval workflow is OD-013 and not built in Task 1; these service
 * methods are the server-side primitives the future admin flow will call.
 */
final class DeviceService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Registers a pending device. Returns [Device, rawToken]. The raw token is never stored or logged.
     *
     * @return array{0: Device, 1: string}
     */
    public function register(string $name, ?string $organizerId, ?string $publicKeyB64, User $actor): array
    {
        if ($publicKeyB64 !== null) {
            $raw = base64_decode($publicKeyB64, true);
            if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                throw new InvalidArgumentException('Device public key must be a base64 Ed25519 public key.');
            }
        }
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $device = Device::create([
            'organizer_id' => $organizerId,
            'name' => $name,
            'status' => Device::STATUS_PENDING,
            'token_hash' => hash('sha256', $token),
            'public_key' => $publicKeyB64,
        ]);
        $this->audit->record('device.registered', 'success', $actor->id, 'device', $device->id);

        return [$device, $token];
    }

    /**
     * OD-030 (Task 14): a device registered by a staff member joining with an organizer's Gate Code.
     * It is approved at once: the organizer approved the person (by issuing the code) and the device is
     * bound to that signed-in person and the event's organizer. The phone's own Ed25519 public key is
     * stored; signatures are verified on every sync exactly as for any other device.
     *
     * @return array{0: Device, 1: string} [device, raw token shown once]
     */
    public function registerViaGateCode(string $name, string $organizerId, ?string $publicKeyB64, User $staff, ?string $approvedBy, string $gateCodeId): array
    {
        $canonical = null;
        if ($publicKeyB64 !== null) {
            $raw = base64_decode(trim($publicKeyB64), true);
            if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                throw new InvalidArgumentException('public_key must be base64 that decodes to exactly 32 bytes (an Ed25519 public key).');
            }
            $canonical = base64_encode($raw);
        }
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $device = Device::create([
            'organizer_id' => $organizerId, 'name' => $name, 'status' => Device::STATUS_PENDING,
            'token_hash' => hash('sha256', $token), 'public_key' => $canonical,
        ]);
        $this->audit->record('device.registered', 'success', $staff->id, 'device', $device->id, [
            'via' => 'gate_code', 'gate_code_id' => $gateCodeId, 'key_fingerprint' => $canonical ? substr($canonical, 0, 8) : null,
        ]);
        $device->forceFill(['status' => Device::STATUS_APPROVED, 'approved_by' => $approvedBy, 'approved_at' => now()])->save();
        $this->audit->record('device.approved', 'success', $staff->id, 'device', $device->id, [
            'automatic' => true, 'via' => 'gate_code', 'gate_code_id' => $gateCodeId, 'code_issued_by' => $approvedBy,
        ]);

        return [$device, $token];
    }

    /**
     * OD-047: a device registered when a phone finishes an approved staff connect request. Like a Gate Code
     * join, it is approved at once: an organizer (own event) or an admin approved this person for the event, and
     * the device is bound to that signed-in person and the event's organizer with the phone's own public key.
     *
     * @return array{0: Device, 1: string} [device, raw token shown once]
     */
    public function registerViaConnectRequest(string $name, string $organizerId, ?string $publicKeyB64, User $staff, ?string $approvedBy, string $requestId): array
    {
        $canonical = null;
        if ($publicKeyB64 !== null) {
            $raw = base64_decode(trim($publicKeyB64), true);
            if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                throw new InvalidArgumentException('public_key must be base64 that decodes to exactly 32 bytes (an Ed25519 public key).');
            }
            $canonical = base64_encode($raw);
        }
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $device = Device::create([
            'organizer_id' => $organizerId, 'name' => $name, 'status' => Device::STATUS_PENDING,
            'token_hash' => hash('sha256', $token), 'public_key' => $canonical,
        ]);
        $this->audit->record('device.registered', 'success', $staff->id, 'device', $device->id, [
            'via' => 'connect_request', 'connect_request_id' => $requestId, 'key_fingerprint' => $canonical ? substr($canonical, 0, 8) : null,
        ]);
        $device->forceFill(['status' => Device::STATUS_APPROVED, 'approved_by' => $approvedBy, 'approved_at' => now()])->save();
        $this->audit->record('device.approved', 'success', $staff->id, 'device', $device->id, [
            'automatic' => true, 'via' => 'connect_request', 'connect_request_id' => $requestId, 'approved_by' => $approvedBy,
        ]);

        return [$device, $token];
    }

    /**
     * Brief N item 11: a device bound when staff first sign in to a ready-made
     * assignment (organizer-created account or accepted self-registration).
     * Approved at once: the organizer already approved this person for the gate.
     *
     * @return array{0: Device, 1: string} [device, raw token shown once]
     */
    public function registerViaStaffTeam(string $name, string $organizerId, ?string $publicKeyB64, User $staff, ?string $approvedBy, string $assignmentId): array
    {
        $canonical = null;
        if ($publicKeyB64 !== null) {
            $raw = base64_decode(trim($publicKeyB64), true);
            if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                throw new InvalidArgumentException('public_key must be base64 that decodes to exactly 32 bytes (an Ed25519 public key).');
            }
            $canonical = base64_encode($raw);
        }
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $device = Device::create([
            'organizer_id' => $organizerId, 'name' => $name, 'status' => Device::STATUS_PENDING,
            'token_hash' => hash('sha256', $token), 'public_key' => $canonical,
        ]);
        $this->audit->record('device.registered', 'success', $staff->id, 'device', $device->id, [
            'via' => 'staff_team', 'assignment_id' => $assignmentId, 'key_fingerprint' => $canonical ? substr($canonical, 0, 8) : null,
        ]);
        $device->forceFill(['status' => Device::STATUS_APPROVED, 'approved_by' => $approvedBy, 'approved_at' => now()])->save();
        $this->audit->record('device.approved', 'success', $staff->id, 'device', $device->id, [
            'automatic' => true, 'via' => 'staff_team', 'assignment_id' => $assignmentId, 'approved_by' => $approvedBy,
        ]);

        return [$device, $token];
    }

    /**
     * Task 7. Stores (or replaces) the device's Ed25519 public key, e.g. when the phone generated its keypair
     * after the device was registered. Optionally renames the device. Status is never touched here.
     * The key is stored in canonical base64. The audit trail gets 8-char fingerprints only, never full keys.
     * Offline events already signed with the previous key will fail verification on their next sync,
     * because the server always verifies against the CURRENT key.
     *
     * @return bool whether anything changed
     */
    public function updateKey(Device $device, User $actor, string $publicKeyB64, ?string $name = null): bool
    {
        $raw = base64_decode(trim($publicKeyB64), true);
        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new InvalidArgumentException('public_key must be base64 that decodes to exactly 32 bytes (an Ed25519 public key).');
        }
        $canonical = base64_encode($raw);

        return DB::transaction(function () use ($device, $actor, $canonical, $name) {
            $locked = Device::query()->lockForUpdate()->findOrFail($device->id);
            if ($locked->status === Device::STATUS_REVOKED) {
                throw new InvalidArgumentException('A revoked device cannot get a new key. Register a new device.');
            }
            $old = $locked->public_key;
            $changes = [];
            if ($old !== $canonical) {
                $changes['public_key'] = $canonical;
            }
            if ($name !== null && $name !== $locked->name) {
                $changes['name'] = $name;
            }
            if (! $changes) {
                return false;
            }
            $locked->forceFill($changes)->save();
            $this->audit->record('device.key_updated', 'success', $actor->id, 'device', $locked->id, [
                'old_key_fingerprint' => $old ? substr($old, 0, 8) : null,
                'new_key_fingerprint' => substr($canonical, 0, 8),
                'key_changed' => isset($changes['public_key']),
                'name_changed' => isset($changes['name']),
            ]);

            return true;
        });
    }

    public function approve(Device $device, User $actor): void
    {
        DB::transaction(function () use ($device, $actor) {
            $device = Device::query()->lockForUpdate()->findOrFail($device->id);
            if ($device->status === Device::STATUS_REVOKED) {
                throw new InvalidArgumentException('A revoked device cannot be re-approved; register a new device.');
            }
            $device->forceFill(['status' => Device::STATUS_APPROVED, 'approved_by' => $actor->id, 'approved_at' => now()])->save();
            $this->audit->record('device.approved', 'success', $actor->id, 'device', $device->id);
        });
    }

    /** Takes effect on the device's very next request: status is checked on every scanner call. */
    public function revoke(Device $device, User $actor, string $reason): void
    {
        DB::transaction(function () use ($device, $actor, $reason) {
            $device = Device::query()->lockForUpdate()->findOrFail($device->id);
            $device->forceFill(['status' => Device::STATUS_REVOKED, 'revoked_by' => $actor->id, 'revoked_at' => now()])->save();
            $this->audit->record('device.revoked', 'success', $actor->id, 'device', $device->id, ['reason' => $reason]);
        });
    }
}
