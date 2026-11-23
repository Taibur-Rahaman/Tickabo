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
