<?php

namespace App\Modules\Events\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Events\Models\StaffAssignment;
use App\Modules\Events\Services\OrganizerEventAccess;
use App\Modules\Inventory\Models\TicketTypeGate;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Gates of an organizer's own event. A gate that has staff assignments or scans is evidence for
 * validation history, so it can only be deactivated, never deleted.
 */
final class GateController
{
    public function __construct(private readonly OrganizerEventAccess $access, private readonly AuditLogger $audit) {}

    public function index(Request $request, string $event): JsonResponse
    {
        $model = $this->access->event($request->user(), $event, 'events.view', 'gate.list');

        return response()->json(['data' => Gate::query()->where('event_id', $model->id)->orderBy('name')->get()->map(fn (Gate $g) => $this->present($g))]);
    }

    public function store(Request $request, string $event): JsonResponse
    {
        $model = $this->access->event($request->user(), $event, 'events.update', 'gate.create');
        $this->assertEditable($model);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:100', Rule::unique('gates', 'name')->where('event_id', $model->id)],
        ]);

        try {
            $gate = Gate::create(['event_id' => $model->id, 'name' => trim($data['name']), 'status' => Gate::STATUS_ACTIVE]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'A gate with this name already exists for this event.']);
        }
        $this->audit->record('gate.created', 'success', $request->user()->id, 'gate', $gate->id, ['event_id' => $model->id, 'name' => $gate->name]);

        return response()->json(['data' => $this->present($gate)], 201);
    }

    public function update(Request $request, string $event, string $gate): JsonResponse
    {
        $model = $this->access->event($request->user(), $event, 'events.update', 'gate.update');
        $this->assertEditable($model);
        $g = $this->gate($model, $gate);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:100', Rule::unique('gates', 'name')->where('event_id', $model->id)->ignore($g->id)],
        ]);

        $old = $g->name;
        try {
            $g->forceFill(['name' => trim($data['name'])])->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'A gate with this name already exists for this event.']);
        }
        $this->audit->record('gate.updated', 'success', $request->user()->id, 'gate', $g->id, ['event_id' => $model->id, 'from' => $old, 'to' => $g->name]);

        return response()->json(['data' => $this->present($g)]);
    }

    public function deactivate(Request $request, string $event, string $gate): JsonResponse
    {
        $model = $this->access->event($request->user(), $event, 'events.update', 'gate.deactivate');
        $g = $this->gate($model, $gate);
        if ($g->status !== Gate::STATUS_INACTIVE) {
            $g->forceFill(['status' => Gate::STATUS_INACTIVE])->save();
            $this->audit->record('gate.deactivated', 'success', $request->user()->id, 'gate', $g->id, ['event_id' => $model->id]);
        }

        return response()->json(['data' => $this->present($g)]);
    }

    /** Only an unused gate (no staff assignments, no scans, no category bindings) can be deleted. */
    public function destroy(Request $request, string $event, string $gate): JsonResponse
    {
        $model = $this->access->event($request->user(), $event, 'events.update', 'gate.delete');
        $g = $this->gate($model, $gate);

        $deleted = DB::transaction(function () use ($g) {
            $locked = Gate::query()->lockForUpdate()->findOrFail($g->id);
            if (StaffAssignment::query()->where('gate_id', $locked->id)->exists()
                || DB::table('validation_events')->where('gate_id', $locked->id)->exists()
                || TicketTypeGate::query()->where('gate_id', $locked->id)->exists()) {
                return false;
            }
            $locked->delete();

            return true;
        });
        if (! $deleted) {
            return response()->json(['message' => 'This gate has staff assignments, scans, or ticket category bindings and cannot be deleted. Deactivate it instead.'], 422);
        }
        $this->audit->record('gate.deleted', 'success', $request->user()->id, 'gate', $g->id, ['event_id' => $model->id, 'name' => $g->name]);

        return response()->json(['message' => 'Gate deleted.']);
    }

    private function gate(Event $event, string $id): Gate
    {
        abort_unless(Str::isUuid($id), 404);

        return Gate::query()->where('event_id', $event->id)->findOrFail($id); // gate of another event => 404
    }

    private function assertEditable(Event $event): void
    {
        if ($event->status === Event::STATUS_CANCELLED) {
            throw ValidationException::withMessages(['event' => 'A cancelled event cannot be changed.']);
        }
    }

    private function present(Gate $g): array
    {
        return ['id' => $g->id, 'event_id' => $g->event_id, 'name' => $g->name, 'status' => $g->status];
    }
}
