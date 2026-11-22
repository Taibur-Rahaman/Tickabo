<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\Device;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates the scanner device on every request (X-Device-Id + X-Device-Token).
 * Status is read from the database each time, so a revocation stops the device on its next call.
 *
 * Usage: 'device' (approved only) or 'device:allow-revoked' (sync ingestion, which quarantines evidence).
 */
final class AuthenticateDevice
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        $id = (string) $request->header('X-Device-Id', '');
        $token = (string) $request->header('X-Device-Token', '');

        $device = Str::isUuid($id) ? Device::query()->find($id) : null;
        // Constant-time comparison; a dummy hash keeps timing similar when the device does not exist.
        $expected = $device?->token_hash ?? str_repeat('0', 64);
        if (! $device || $token === '' || ! hash_equals($expected, hash('sha256', $token))) {
            return response()->json(['message' => 'Device authentication failed.'], 401);
        }

        $allowRevoked = $mode === 'allow-revoked' && $device->status === Device::STATUS_REVOKED;
        if (! $device->isApproved() && ! $allowRevoked) {
            $this->audit->record('device.request_denied', 'denied', $request->user()?->id, 'device', $device->id,
                ['status' => $device->status, 'route' => $request->path()], $device->id);

            return response()->json(['message' => 'Device is not approved.', 'device_status' => $device->status], 403);
        }

        $device->forceFill(['last_seen_at' => now()])->saveQuietly();
        $request->attributes->set('device', $device);

        return $next($request);
    }
}
