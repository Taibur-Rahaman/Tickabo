<?php

namespace App\Modules\Validation\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\Device;
use App\Modules\Validation\Services\OfflineSyncService;
use App\Modules\Validation\Services\ScanPresenter;
use App\Modules\Validation\Services\ScanScope;
use App\Modules\Validation\Services\ScanService;
use App\Modules\Validation\Services\ScopeDenied;
use App\Modules\Validation\Services\SnapshotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Scanner API. Every route requires: active staff token + approved device + staff ∩ device ∩ event ∩ gate. */
final class ScannerController
{
    public function __construct(
        private readonly ScanService $scans,
        private readonly ScanScope $scope,
        private readonly ScanPresenter $presenter,
        private readonly SnapshotService $snapshots,
        private readonly OfflineSyncService $sync,
        private readonly AuditLogger $audit,
    ) {}

    public function scan(Request $request): JsonResponse
    {
        $data = $request->validate([
            'event_id' => ['required', 'uuid'],
            'gate_id' => ['required', 'uuid'],
            'credential' => ['required', 'string', 'max:200'], // the raw QR content; only its hash is stored
            'client_event_id' => ['required', 'uuid'],
        ]);

        try {
            $result = $this->scans->scan($request->user(), $this->device($request), $data['event_id'], $data['gate_id'], $data['credential'], $data['client_event_id']);
        } catch (ScopeDenied $e) {
            return response()->json(['message' => 'Not allowed to validate here.', 'reason' => $e->reason], 403);
        }

        return response()->json($result);
    }

    /** ALL scans for the event, newest first, each with time, ticket, gate, staff, device, result. Cursor-paginated; no time cutoff. */
    public function recentScans(Request $request, string $event): JsonResponse
    {
        $data = $request->validate([
            'gate_id' => ['nullable', 'uuid'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        try {
            $this->scope->authorizeEvent($request->user(), $this->device($request), $event);
        } catch (ScopeDenied $e) {
            return response()->json(['message' => 'Not allowed for this event.', 'reason' => $e->reason], 403);
        }

        $query = $this->presenter->baseQuery()->where('v.event_id', $event)
            ->orderByDesc('v.server_received_at')->orderByDesc('v.id');
        if (! empty($data['gate_id'])) {
            $query->where('v.gate_id', $data['gate_id']);
        }
        $page = $query->cursorPaginate($data['per_page'] ?? config('tickabo.scanner.recent_scans_page_size'));

        return response()->json([
            'data' => collect($page->items())->map(fn ($r) => $this->presenter->row($r))->all(),
            'next_cursor' => $page->nextCursor()?->encode(),
        ]);
    }

    public function snapshot(Request $request): JsonResponse
    {
        $data = $request->validate(['event_id' => ['required', 'uuid'], 'gate_id' => ['required', 'uuid']]);
        try {
            [$event, $gate] = $this->scope->authorize($request->user(), $this->device($request), $data['event_id'], $data['gate_id']);
        } catch (ScopeDenied $e) {
            return response()->json(['message' => 'Not allowed for this event/gate.', 'reason' => $e->reason], 403);
        }
        $snapshot = $this->snapshots->issue($request->user(), $this->device($request), $event, $gate);
        $this->audit->record('snapshot.issued', 'success', $request->user()->id, 'event', $event->id, ['gate_id' => $gate->id, 'expires_at' => $snapshot['expires_at']], $this->device($request)->id);

        return response()->json($snapshot);
    }

    public function sync(Request $request): JsonResponse
    {
        $max = config('tickabo.offline.max_events_per_batch');
        $data = $request->validate([
            'client_batch_id' => ['required', 'uuid'],
            'snapshot.payload' => ['required', 'string', 'max:20000000'],
            'snapshot.signature' => ['required', 'string', 'max:200'],
            'events' => ['required', 'array', 'min:1', "max:{$max}"],
            'events.*.client_event_id' => ['required', 'uuid', 'distinct'],
            'events.*.event_id' => ['required', 'uuid', 'exists:events,id'],
            'events.*.gate_id' => ['required', 'uuid', 'exists:gates,id'],
            'events.*.staff_user_id' => ['required', 'uuid', 'exists:users,id'],
            'events.*.credential_hash' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'events.*.local_result' => ['required', 'in:accepted,already_used,invalid,event_ended'], // event_ended: OD-032, additive
            'events.*.device_sequence' => ['required', 'integer', 'min:0'],
            'events.*.device_occurred_at' => ['required', 'date'],
            'events.*.signature' => ['required', 'string', 'max:200'],
        ]);

        return response()->json($this->sync->ingest($request->user(), $this->device($request), $data));
    }

    private function device(Request $request): Device
    {
        return $request->attributes->get('device');
    }
}
