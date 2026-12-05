<?php

namespace App\Modules\Events\Services;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Inventory\Models\TicketTypeGate;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Support\Facades\DB;

/**
 * OD-049 — gate–category binding: which gates admit which ticket categories ("category" is
 * TicketType.name, e.g. VIP, General; there is no category column).
 *
 * Staff permission, no second table: a gate admitting several categories IS the organizer's
 * permission — the binding rows for that gate — and the staff/scanner account assigned to that
 * gate (a StaffAssignment row, already enforced by ScanScope) holds that permission. Nothing
 * else grants entry through a gate.
 *
 * Active gates only, everywhere except eventHasBindings(): a type bound only to a deactivated
 * gate counts as bound (so the legacy bypass below does not open) but admits nobody and fails
 * the publish check — fail-closed, since staff cannot scan at a deactivated gate anyway.
 */
final class TicketTypeGateService
{
    /** Active gates bound to one ticket type, ordered by name. */
    public function gatesForTicketType(string $ticketTypeId): array
    {
        return Gate::query()
            ->join('ticket_type_gates as ttg', 'ttg.gate_id', '=', 'gates.id')
            ->where('ttg.ticket_type_id', $ticketTypeId)
            ->where('gates.status', Gate::STATUS_ACTIVE)
            ->orderBy('gates.name')
            ->get(['gates.*'])->all();
    }

    /**
     * @return array<string, list<string>> ticket_type_id => active gate ids (only types that have bindings)
     */
    public function gateMapForEvent(string $eventId): array
    {
        $rows = TicketTypeGate::query()
            ->join('gates as g', 'g.id', '=', 'ticket_type_gates.gate_id')
            ->where('ticket_type_gates.event_id', $eventId)
            ->where('g.status', Gate::STATUS_ACTIVE)
            ->get(['ticket_type_gates.ticket_type_id', 'ticket_type_gates.gate_id']);
        $map = [];
        foreach ($rows as $row) {
            $map[$row->ticket_type_id][] = $row->gate_id;
        }

        return $map;
    }

    /**
     * One query for a whole order: ticket_type_id => comma-joined active gate names (name order),
     * only for types that have bindings. The entry pass prints this per ticket.
     *
     * @return array<string, string>
     */
    public function gateNamesByTicketType(string $eventId): array
    {
        $rows = DB::table('ticket_type_gates as ttg')
            ->join('gates as g', 'g.id', '=', 'ttg.gate_id')
            ->where('ttg.event_id', $eventId)
            ->where('g.status', Gate::STATUS_ACTIVE)
            ->orderBy('g.name')
            ->get(['ttg.ticket_type_id', 'g.name']);
        $names = [];
        foreach ($rows as $row) {
            $names[$row->ticket_type_id][] = $row->name;
        }

        return array_map(fn (array $list) => implode(', ', $list), $names);
    }

    /** True when the event has any binding rows at all (legacy events have none and keep scanning). */
    public function eventHasBindings(string $eventId): bool
    {
        return TicketTypeGate::query()->where('event_id', $eventId)->exists();
    }

    /**
     * True when this ticket may enter through this gate. Legacy events (no bindings at all)
     * admit every ticket at every gate, as before OD-049.
     */
    public function allowsGate(Ticket $ticket, string $gateId): bool
    {
        if (! $this->eventHasBindings($ticket->event_id)) {
            return true;
        }
        $map = $this->gateMapForEvent($ticket->event_id);

        return in_array($gateId, $map[$ticket->ticket_type_id] ?? [], true);
    }

    /**
     * Names of sellable ticket types (the same set as the publish sellable query: on sale,
     * quantity above zero, sale window set) with no ACTIVE gate bound. Empty = ready to publish.
     *
     * @return list<string>
     */
    public function missingBindings(Event $event): array
    {
        $types = TicketType::query()->where('event_id', $event->id)
            ->where('status', TicketType::STATUS_ON_SALE)
            ->where('total_quantity', '>', 0)
            ->whereNotNull('sale_starts_at')->whereNotNull('sale_ends_at')
            ->whereColumn('sale_starts_at', '<', 'sale_ends_at')
            ->get(['id', 'name']);
        if ($types->isEmpty()) {
            return [];
        }
        $bound = TicketTypeGate::query()
            ->join('gates as g', 'g.id', '=', 'ticket_type_gates.gate_id')
            ->where('ticket_type_gates.event_id', $event->id)
            ->where('g.status', Gate::STATUS_ACTIVE)
            ->distinct()->pluck('ticket_type_gates.ticket_type_id')->all();

        return $types->reject(fn (TicketType $t) => in_array($t->id, $bound, true))
            ->map(fn (TicketType $t) => $t->name)->values()->all();
    }
}
