<?php

namespace App\Modules\Validation\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Gate;
use App\Modules\Events\Services\OrganizerEventAccess;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Validation\Models\ValidationEvent;
use App\Modules\Validation\Services\OverrideService;
use App\Modules\Validation\Services\ScanPresenter;
use App\Modules\Validation\Services\ScanScope;
use App\Modules\Validation\Services\ScopeDenied;
use App\Support\PublicCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Task 5: organizer scan history + stats, staff read-only ticket lookup, admin override. */
final class ValidationOpsController
{
    private const RESULTS = [
        ValidationEvent::RESULT_VALID, ValidationEvent::RESULT_ALREADY_USED, ValidationEvent::RESULT_INVALID,
        ValidationEvent::RESULT_WRONG_EVENT, ValidationEvent::RESULT_NOT_ACTIVE, ValidationEvent::RESULT_REVIEW,
        ValidationEvent::RESULT_EVENT_ENDED, // Task 16 (OD-032): filterable and counted in stats
    ];

    public function __construct(
        private readonly OrganizerEventAccess $events,
        private readonly ScanPresenter $presenter,
        private readonly ScanScope $scope,
        private readonly OverrideService $overrides,
        private readonly AccessControl $access,
        private readonly AuditLogger $audit,
    ) {}

    /** Every validation event of an own event, newest first, filterable by result and gate. */
    public function scans(Request $request, string $event): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'events.view', 'scans.list');
        $data = $request->validate([
            'result' => ['nullable', Rule::in(self::RESULTS)],
            'gate' => ['nullable', 'uuid'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $query = $this->presenter->baseQuery()->where('v.event_id', $model->id)->orderByDesc('v.server_received_at')->orderByDesc('v.id');
        if (! empty($data['result'])) {
            $query->where('v.result', $data['result']);
        }
        if (! empty($data['gate'])) {
            $query->where('v.gate_id', $data['gate']);
        }
        $page = $query->paginate($data['per_page'] ?? 50);

        return response()->json([
            'data' => collect($page->items())->map(fn ($r) => $this->presenter->row($r))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function stats(Request $request, string $event): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'events.view', 'scans.stats');

        $byResult = DB::table('validation_events')->where('event_id', $model->id)
            ->select('result', DB::raw('count(*) as n'))->groupBy('result')->pluck('n', 'result');
        $counts = ['total_scans' => (int) $byResult->sum()];
        foreach (self::RESULTS as $r) {
            $counts[$r === ValidationEvent::RESULT_VALID ? 'admitted' : $r] = (int) ($byResult[$r] ?? 0);
        }

        $perGate = DB::table('validation_events')->where('event_id', $model->id)->where('result', ValidationEvent::RESULT_VALID)
            ->select('gate_id', DB::raw('count(*) as n'))->groupBy('gate_id')->pluck('n', 'gate_id');
        $gates = Gate::query()->where('event_id', $model->id)->orderBy('name')->get(['id', 'name', 'status'])
            ->map(fn (Gate $g) => ['gate_id' => $g->id, 'name' => $g->name, 'status' => $g->status, 'admitted' => (int) ($perGate[$g->id] ?? 0)]);

        return response()->json(['data' => $counts + [
            'per_gate' => $gates->values()->all(),
            // Distinct tickets that got in (one authoritative row per ticket) vs units sold.
            'tickets_admitted' => DB::table('validation_events')->where('event_id', $model->id)->whereNotNull('authoritative_ticket_id')->count(),
            'tickets_sold' => (int) DB::table('ticket_types')->where('event_id', $model->id)->sum('sold_quantity'),
        ]]);
    }

    /**
     * Read-only ticket lookup for gate staff (same device + scope rules as a scan, for the given event+gate).
     * Never consumes, never writes a validation event, never returns the QR credential. Audited.
     */
    public function lookup(Request $request, string $code): JsonResponse
    {
        $data = $request->validate(['event_id' => ['required', 'uuid'], 'gate_id' => ['required', 'uuid']]);
        $staff = $request->user();
        /** @var Device $device */
        $device = $request->attributes->get('device');
        try {
            [$event] = $this->scope->authorize($staff, $device, $data['event_id'], $data['gate_id']);
        } catch (ScopeDenied $e) {
            $this->audit->record('validation.scope_denied', 'denied', $staff->id, 'event', $data['event_id'], ['action' => 'ticket_lookup', 'reason' => $e->reason], $device->id);

            return response()->json(['message' => 'Not allowed to look up tickets here.', 'reason' => $e->reason], 403);
        }

        $row = PublicCode::isValid('TK', 10, $code) ? DB::table('tickets as t')
            ->join('ticket_types as tt', 'tt.id', '=', 't.ticket_type_id')
            // Task 28 (OD-035): a guest ticket has no holder account. LEFT JOIN so staff can still look it up (an inner
            // join would answer "Not found" for a valid ticket); the name shown is the buyer's. Display only: the
            // scan path and its guarantees are untouched.
            ->leftJoin('users as u', 'u.id', '=', 't.holder_user_id')
            ->join('orders as o', 'o.id', '=', 't.order_id')
            ->join('events as e', 'e.id', '=', 't.event_id')
            ->where('t.public_code', $code)->where('t.event_id', $event->id) // another event's ticket looks like no ticket
            ->first(['t.id', 't.public_code', 't.status', 't.issued_at', 't.consumed_at', 'tt.name as ticket_type', DB::raw('COALESCE(u.name, o.buyer_name) as holder_name'), 'e.public_code as event_code', 'e.title as event_title'])
            : null;

        $this->audit->record('validation.ticket_lookup', $row ? 'info' : 'failure', $staff->id, 'ticket', $row?->id, [
            'ticket_code' => substr($code, 0, 20), 'event_id' => $event->id, 'gate_id' => $data['gate_id'], 'found' => (bool) $row,
        ], $device->id);
        if (! $row) {
            return response()->json(['message' => 'Not found.'], 404);
        }
        $iso = fn ($v) => $v ? Carbon::parse($v)->toIso8601ZuluString() : null;

        return response()->json(['data' => [
            'code' => $row->public_code,
            'event' => ['code' => $row->event_code, 'title' => $row->event_title],
            'ticket_type' => $row->ticket_type,
            'status' => $row->status,
            'holder_name' => $row->holder_name,
            'issued_at' => $iso($row->issued_at),
            'consumed_at' => $iso($row->consumed_at),
        ]]);
    }

    /** Super Admin, or Admin with an explicit validation.override grant (platform-wide or for the event's organizer). */
    public function override(Request $request, string $validationEvent): JsonResponse
    {
        abort_unless(Str::isUuid($validationEvent), 404);
        $original = ValidationEvent::query()->findOrFail($validationEvent);
        $user = $request->user();
        $organizerId = DB::table('events')->where('id', $original->event_id)->value('organizer_id');
        if (! $this->access->can($user, 'validation.override', $organizerId)) {
            $this->audit->record('validation.override_admit', 'denied', $user->id, 'validation_event', $original->id, ['reason' => 'missing_permission']);

            return response()->json(['message' => 'Forbidden.'], 403);
        }
        $data = $request->validate([
            'decision' => ['required', Rule::in(['admit'])], // v1: admit only; nothing un-consumes a ticket
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ]);

        $event = $this->overrides->admit($original, $user, $data['reason']);

        return response()->json(['data' => $this->presenter->find($event->id) + ['override_of' => $original->id]], 201);
    }
}
