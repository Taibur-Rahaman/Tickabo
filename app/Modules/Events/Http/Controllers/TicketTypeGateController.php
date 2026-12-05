<?php

namespace App\Modules\Events\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Events\Services\OrganizerEventAccess;
use App\Modules\Events\Services\TicketTypeGateService;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Inventory\Models\TicketTypeGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * OD-049: the organizer assigns gates per ticket category (TicketType.name) before publishing.
 * One gate may admit several categories and one category may use several gates — the binding
 * rows for a gate ARE that gate's permission (see TicketTypeGateService); the staff account
 * assigned to the gate holds it. No second permission table.
 */
final class TicketTypeGateController
{
    public function __construct(
        private readonly OrganizerEventAccess $access,
        private readonly TicketTypeGateService $gates,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request, string $event): JsonResponse
    {
        $model = $this->access->event($request->user(), $event, 'events.view', 'gate.list');

        return response()->json(['data' => $this->present($model)]);
    }

    /** @return list<array{ticket_type: array{id: string, name: string}, gates: list<array{id: string, name: string}>}> */
    private function present(Event $model): array
    {
        $map = $this->gates->gateMapForEvent($model->id);
        $gateNames = Gate::query()->where('event_id', $model->id)->pluck('name', 'id');

        return TicketType::query()->where('event_id', $model->id)->orderBy('name')->get()
            ->map(fn (TicketType $t) => [
                'ticket_type' => ['id' => $t->id, 'name' => $t->name],
                'gates' => array_map(
                    fn (string $id) => ['id' => $id, 'name' => (string) ($gateNames[$id] ?? '')],
                    $map[$t->id] ?? [],
                ),
            ])->values()->all();
    }

    public function update(Request $request, string $event): JsonResponse
    {
        $model = $this->access->event($request->user(), $event, 'events.update', 'gate.update');
        $this->assertEditable($model);
        // `present` (not `required`): an empty bindings list clears every binding, and an entry
        // with an empty gate_ids list unbinds that type. Laravel's `required` fails empty arrays.
        $data = $request->validate([
            'bindings' => ['present', 'array'],
            'bindings.*.ticket_type_id' => ['required', 'string', 'uuid'],
            'bindings.*.gate_ids' => ['present', 'array'],
            'bindings.*.gate_ids.*' => ['required', 'string', 'uuid'],
        ]);

        $typeIds = TicketType::query()->where('event_id', $model->id)->pluck('id')->all();
        $activeGates = Gate::query()->where('event_id', $model->id)
            ->where('status', Gate::STATUS_ACTIVE)->pluck('id')->all();
        $eventGates = Gate::query()->where('event_id', $model->id)->pluck('id')->all();

        // Duplicate ticket-type entries in one body merge (union of their gate lists).
        $bindings = [];
        foreach ($data['bindings'] as $binding) {
            $typeId = $binding['ticket_type_id'];
            if (! in_array($typeId, $typeIds, true)) {
                throw ValidationException::withMessages(['bindings' => 'A ticket type does not belong to this event.']);
            }
            foreach ($binding['gate_ids'] as $gateId) {
                if (! in_array($gateId, $eventGates, true)) {
                    throw ValidationException::withMessages(['bindings' => 'A gate does not belong to this event.']);
                }
                if (! in_array($gateId, $activeGates, true)) {
                    throw ValidationException::withMessages(['bindings' => 'A gate is not active.']);
                }
            }
            $bindings[$typeId] = array_values(array_unique([...($bindings[$typeId] ?? []), ...$binding['gate_ids']]));
        }

        DB::transaction(function () use ($model, $bindings) {
            TicketTypeGate::query()->where('event_id', $model->id)->delete();
            foreach ($bindings as $typeId => $gateIds) {
                foreach ($gateIds as $gateId) {
                    TicketTypeGate::create(['event_id' => $model->id, 'ticket_type_id' => $typeId, 'gate_id' => $gateId]);
                }
            }
        });
        $this->audit->record('ticket_type_gates.updated', 'success', $request->user()->id, 'event', $model->id,
            ['ticket_types' => count($bindings)]);

        return response()->json(['data' => $this->present($model)]);
    }

    private function assertEditable(Event $event): void
    {
        if ($event->status === Event::STATUS_CANCELLED) {
            throw ValidationException::withMessages(['event' => 'A cancelled event cannot be changed.']);
        }
    }
}
