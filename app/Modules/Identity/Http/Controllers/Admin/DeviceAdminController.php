<?php

namespace App\Modules\Identity\Http\Controllers\Admin;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Identity\Services\DeviceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Device lifecycle over HTTP, on top of the Task 1 DeviceService.
 * OD-013 (PM decision 2026-11-23): an Organizer may register (request) devices for their own organizer only;
 * approval and revocation need devices.manage, which only Super Admin or an explicitly granted Admin holds.
 */
final class DeviceAdminController
{
    public function __construct(
        private readonly AccessControl $access,
        private readonly DeviceService $devices,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['nullable', 'in:pending,approved,revoked'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $actor = $request->user();
        $view = $this->access->organizerScope($actor, 'devices.view');
        $manage = $this->access->organizerScope($actor, 'devices.manage');
        $scope = ($view === null || $manage === null) ? null : array_values(array_unique(array_merge($view, $manage)));
        if ($scope === []) {
            return $this->deny($actor->id, 'devices_list', null, 'missing_permission');
        }

        $query = Device::query()->orderByDesc('created_at')->orderBy('id');
        if ($scope !== null) {
            $query->whereIn('organizer_id', $scope); // platform devices (organizer_id NULL) need a platform-wide grant
        }
        if (! empty($data['status'])) {
            $query->where('status', $data['status']);
        }
        $page = $query->paginate($data['per_page'] ?? 25);

        return response()->json([
            'data' => collect($page->items())->map(fn (Device $d) => $this->present($d))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /** Registers a PENDING device. The raw device token is returned once in this response and never again. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'organizer_id' => ['nullable', 'uuid', 'exists:organizers,id'],
            'public_key' => ['nullable', 'string', 'max:64'],
        ]);
        $actor = $request->user();
        $organizerId = $data['organizer_id'] ?? null;
        if (! $this->access->can($actor, 'devices.register', $organizerId)) {
            return $this->deny($actor->id, 'device_register', null, 'missing_permission', ['organizer_id' => $organizerId]);
        }

        try {
            [$device, $token] = $this->devices->register($data['name'], $organizerId, $data['public_key'] ?? null, $actor);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['public_key' => [$e->getMessage()]]], 422);
        }

        return response()->json([
            'data' => $this->present($device->fresh()),
            'device_token' => $token,
            'notice' => 'Store this device token now. It cannot be shown again.',
        ], 201);
    }

    /**
     * Task 7: set or replace the device's Ed25519 public key (and optionally its name). Super Admin or an Admin
     * with devices.manage. Anyone else: 403 + audit (resolved after loading the device).
     */
    public function update(Request $request, string $device): JsonResponse
    {
        abort_unless(Str::isUuid($device), 404);
        $model = Device::query()->findOrFail($device);
        $actor = $request->user();
        if (! $this->access->can($actor, 'devices.manage', $model->organizer_id)) {
            return $this->deny($actor->id, 'device_update', $model->id, 'missing_permission');
        }
        $data = $request->validate([
            'public_key' => ['required', 'string', 'max:64'],
            'name' => ['sometimes', 'string', 'min:2', 'max:100'],
        ]);
        if ($model->status === Device::STATUS_REVOKED) {
            return response()->json(['message' => 'A revoked device cannot get a new key. Register a new device.'], 409);
        }
        try {
            $this->devices->updateKey($model, $actor, $data['public_key'], $data['name'] ?? null);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['public_key' => [$e->getMessage()]]], 422);
        }

        return response()->json([
            'data' => $this->present($model->fresh()),
            'warning' => 'Queued offline events signed with the previous key will fail verification on sync.',
        ]);
    }

    public function approve(Request $request, string $device): JsonResponse
    {
        $actor = $request->user();
        $model = $this->findVisible($request, $device);
        if (! $this->access->can($actor, 'devices.manage', $model->organizer_id)) {
            return $this->deny($actor->id, 'device_approve', $model->id, 'missing_permission');
        }
        if ($model->status === Device::STATUS_REVOKED) {
            $this->audit->record('device.approve_rejected', 'denied', $actor->id, 'device', $model->id, ['reason' => 'revoked']);

            return response()->json(['message' => 'A revoked device cannot be re-approved. Register a new device.'], 409);
        }
        if ($model->status !== Device::STATUS_APPROVED) {
            $this->devices->approve($model, $actor);
        }

        return response()->json(['data' => $this->present($model->fresh())]);
    }

    public function revoke(Request $request, string $device): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $actor = $request->user();
        $model = $this->findVisible($request, $device);
        if (! $this->access->can($actor, 'devices.manage', $model->organizer_id)) {
            return $this->deny($actor->id, 'device_revoke', $model->id, 'missing_permission');
        }
        if ($model->status === Device::STATUS_REVOKED) {
            return response()->json(['message' => 'Device is already revoked.', 'data' => $this->present($model)], 409);
        }
        $this->devices->revoke($model, $actor, $data['reason']);

        return response()->json(['data' => $this->present($model->fresh())]);
    }

    /** Devices outside the caller's visibility answer 404 so other organizers' devices are not disclosed. */
    private function findVisible(Request $request, string $id): Device
    {
        abort_unless(Str::isUuid($id), 404);
        $device = Device::query()->findOrFail($id);
        $actor = $request->user();
        abort_unless(
            $this->access->can($actor, 'devices.view', $device->organizer_id) || $this->access->can($actor, 'devices.manage', $device->organizer_id),
            404,
        );

        return $device;
    }

    private function deny(string $actorId, string $what, ?string $deviceId, string $reason, array $meta = []): JsonResponse
    {
        $this->audit->record('admin.'.$what, 'denied', $actorId, 'device', $deviceId, ['reason' => $reason] + $meta);

        return response()->json(['message' => 'Forbidden.'], 403);
    }

    private function present(Device $d): array
    {
        // token_hash is never returned; public_key is a public value and only reported as present/absent.
        return [
            'id' => $d->id,
            'name' => $d->name,
            'organizer_id' => $d->organizer_id,
            'status' => $d->status,
            'has_public_key' => $d->public_key !== null,
            'approved_at' => $d->approved_at?->toIso8601String(),
            'revoked_at' => $d->revoked_at?->toIso8601String(),
            'last_seen_at' => $d->last_seen_at?->toIso8601String(),
            'created_at' => $d->created_at?->toIso8601String(),
        ];
    }
}
