<?php

namespace App\Modules\Validation\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Services\StaffConnectService;
use App\Modules\Identity\Models\Device;
use App\Modules\Validation\Services\SnapshotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * OD-047: the scanner app's side of a staff connect request. Every route answers only about the caller's own
 * request (there is no id in any URL), so there is nothing to tamper with.
 *
 *  POST   /api/scanner/connect-requests                  ask to be connected as staff (or get the open request back)
 *  GET    /api/scanner/connect-requests/current          has someone answered yet?
 *  POST   /api/scanner/connect-requests/current/complete after approval: staff role, device, assignment, snapshot
 *  DELETE /api/scanner/connect-requests/current          withdraw
 *
 * `complete` answers in the same shape as POST /api/scanner/join, so the app handles both the same way.
 */
final class StaffConnectController
{
    public function __construct(
        private readonly StaffConnectService $connect,
        private readonly SnapshotService $snapshots,
        private readonly AuditLogger $audit,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'public_key' => ['nullable', 'string', 'max:100'],
            'device_name' => ['nullable', 'string', 'min:2', 'max:60'],
            // From the organizer's staff link. A hint only: anything that is not an open event's id is ignored.
            'event_id' => ['nullable', 'string', 'max:64'],
        ]);
        [$connectRequest, $created] = $this->connect->request(
            $request->user(), $data['public_key'] ?? null, $data['device_name'] ?? null, $data['event_id'] ?? null,
        );

        return response()->json(['data' => StaffConnectService::presentForStaff($connectRequest)], $created ? 201 : 200)
            ->header('Cache-Control', 'no-store');
    }

    public function current(Request $request): JsonResponse
    {
        $connectRequest = $this->connect->current($request->user());

        return response()->json(['data' => $connectRequest ? StaffConnectService::presentForStaff($connectRequest) : null])
            ->header('Cache-Control', 'no-store');
    }

    public function cancel(Request $request): JsonResponse
    {
        $closed = $this->connect->cancel($request->user());

        return response()->json(['data' => $closed ? StaffConnectService::presentForStaff($closed) : null]);
    }

    public function complete(Request $request): JsonResponse
    {
        $data = $request->validate([
            'public_key' => ['nullable', 'string', 'max:100'],
            // The phone's signature over StaffConnectService::proofText(), base64. Required when the request carries a key.
            'proof' => ['nullable', 'string', 'max:120'],
            'device_name' => ['nullable', 'string', 'min:2', 'max:60'],
        ]);
        $staff = $request->user();
        $r = $this->connect->complete($staff, $data['public_key'] ?? null, $data['proof'] ?? null, $data['device_name'] ?? null, $this->currentDevice($request));

        // The setup above is already saved and the device token below exists nowhere else, so a ticket list that
        // cannot be issued (no signing key on this server) must not turn the answer into an error: the phone is
        // then set up for online scanning, and fetches a ticket list later like any other phone.
        $snapshot = null;
        if ($r['event']->isPublished()) {
            try {
                $snapshot = $this->snapshots->issue($staff, $r['device'], $r['event'], $r['gate']);
                $this->audit->record('snapshot.issued', 'success', $staff->id, 'event', $r['event']->id,
                    ['gate_id' => $r['gate']->id, 'expires_at' => $snapshot['expires_at'], 'via' => 'connect_request'], $r['device']->id);
            } catch (RuntimeException $e) {
                $this->audit->record('snapshot.issue_failed', 'failure', $staff->id, 'event', $r['event']->id,
                    ['gate_id' => $r['gate']->id, 'via' => 'connect_request'], $r['device']->id);
            }
        }

        return response()->json(['data' => [
            'assignment_id' => $r['assignment']->id,
            'already_joined' => $r['already_assigned'],
            'event' => ['id' => $r['event']->id, 'code' => $r['event']->public_code, 'title' => $r['event']->title, 'status' => $r['event']->status],
            'gate' => ['id' => $r['gate']->id, 'name' => $r['gate']->name],
            'device' => ['id' => $r['device']->id, 'name' => $r['device']->name, 'status' => $r['device']->status],
            // Only when a new device was registered. Shown once; the server keeps only its hash.
            'device_token' => $r['device_token'],
            'assignment_ends_at' => $r['assignment']->ends_at?->toIso8601ZuluString(),
            'snapshot' => $snapshot,
        ]], $r['already_assigned'] ? 200 : 201)->header('Cache-Control', 'no-store');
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
