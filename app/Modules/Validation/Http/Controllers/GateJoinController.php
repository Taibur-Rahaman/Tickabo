<?php

namespace App\Modules\Validation\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Services\GateCodeService;
use App\Modules\Identity\Models\Device;
use App\Modules\Validation\Services\SnapshotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * OD-030 (Task 14): POST /api/scanner/join. A signed-in person enters a Gate Code once; the server links
 * the account, registers (or reuses) this phone's device with the key the phone generated, assigns the
 * person to the code's event + gate, and returns the device credentials and a signed snapshot.
 */
final class GateJoinController
{
    public function __construct(
        private readonly GateCodeService $codes,
        private readonly SnapshotService $snapshots,
        private readonly AuditLogger $audit,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:32'],
            'public_key' => ['nullable', 'string', 'max:100'],
            'device_name' => ['nullable', 'string', 'min:2', 'max:60'],
            'event_id' => ['nullable', 'uuid'],
            'gate_id' => ['nullable', 'uuid'],
        ]);
        $staff = $request->user();

        $r = $this->codes->join($staff, $data['code'], $data['public_key'] ?? null, $data['device_name'] ?? null,
            $this->currentDevice($request), $data['event_id'] ?? null, $data['gate_id'] ?? null);

        $snapshot = null;
        if ($r['event']->isPublished()) {
            // OD-050: the join above is already saved and the device token below exists nowhere else, so a
            // ticket list that cannot be issued (no signing key on this server) must not turn the answer
            // into an error — same as StaffConnectController::complete(). The phone is then set up for
            // online scanning, and fetches a ticket list later like any other phone.
            try {
                $snapshot = $this->snapshots->issue($staff, $r['device'], $r['event'], $r['gate']);
                $this->audit->record('snapshot.issued', 'success', $staff->id, 'event', $r['event']->id,
                    ['gate_id' => $r['gate']->id, 'expires_at' => $snapshot['expires_at'], 'via' => 'gate_code'], $r['device']->id);
            } catch (RuntimeException $e) {
                $this->audit->record('snapshot.issue_failed', 'failure', $staff->id, 'event', $r['event']->id,
                    ['gate_id' => $r['gate']->id, 'via' => 'gate_code'], $r['device']->id);
            }
        }

        return response()->json(['data' => [
            'assignment_id' => $r['assignment']->id,
            'already_joined' => $r['already_joined'],
            'event' => ['id' => $r['event']->id, 'code' => $r['event']->public_code, 'title' => $r['event']->title, 'status' => $r['event']->status],
            'gate' => ['id' => $r['gate']->id, 'name' => $r['gate']->name],
            'device' => ['id' => $r['device']->id, 'name' => $r['device']->name, 'status' => $r['device']->status],
            // Only when a new device was registered. Shown once; the server keeps only its hash.
            'device_token' => $r['device_token'],
            'assignment_ends_at' => $r['assignment']->ends_at?->toIso8601ZuluString(),
            'snapshot' => $snapshot,
        ]], $r['already_joined'] ? 200 : 201)->header('Cache-Control', 'no-store');
    }

    /** The phone's existing device, if it sent valid device credentials. Anything else: none (a new device is registered). */
    private function currentDevice(Request $request): ?Device
    {
        $id = (string) $request->header('X-Device-Id', '');
        $token = (string) $request->header('X-Device-Token', '');
        if (! Str::isUuid($id) || $token === '') {
            return null;
        }
        $device = Device::query()->find($id);

        return $device && hash_equals($device->token_hash, hash('sha256', $token)) ? $device : null;
    }
}
