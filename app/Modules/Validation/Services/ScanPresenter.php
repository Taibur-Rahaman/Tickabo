<?php

namespace App\Modules\Validation\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Builds the scan-list rows the scanner shows: every scan with its time, ticket, gate, staff,
 * device and result. No time-window cutoff: a repeat scan of a used ticket is rejected for entry
 * but still listed with its own timestamp.
 */
final class ScanPresenter
{
    public function baseQuery(): Builder
    {
        return DB::table('validation_events as v')
            ->join('gates as g', 'g.id', '=', 'v.gate_id')
            ->join('users as u', 'u.id', '=', 'v.staff_user_id')
            ->join('devices as d', 'd.id', '=', 'v.device_id')
            ->leftJoin('tickets as t', 't.id', '=', 'v.ticket_id')
            ->select([
                'v.id', 'v.client_event_id', 'v.result', 'v.reason', 'v.mode', 'v.reconciliation_status', 'v.needs_review',
                'v.server_received_at', 'v.device_occurred_at', 'v.event_id',
                't.public_code as ticket_code',
                'g.id as gate_id', 'g.name as gate_name',
                'u.id as staff_id', 'u.name as staff_name',
                'd.id as device_id', 'd.name as device_name',
            ]);
    }

    public function row(object $r): array
    {
        return [
            'scan_id' => $r->id,
            'client_event_id' => $r->client_event_id,
            'scanned_at' => $this->iso($r->server_received_at),
            'device_time' => $r->device_occurred_at ? $this->iso($r->device_occurred_at) : null,
            'ticket_code' => $r->ticket_code,
            'gate' => ['id' => $r->gate_id, 'name' => $r->gate_name],
            'staff' => ['id' => $r->staff_id, 'name' => $r->staff_name],
            'device' => ['id' => $r->device_id, 'name' => $r->device_name],
            'result' => $r->result,
            'reason' => $r->reason,
            'mode' => $r->mode,
            'reconciliation_status' => $r->reconciliation_status,
            'needs_review' => (bool) $r->needs_review,
        ];
    }

    /** All scans of one ticket, oldest first (the first 'valid' one is the entry that counted). */
    public function ticketHistory(string $ticketId): array
    {
        return $this->baseQuery()->where('v.ticket_id', $ticketId)
            ->orderBy('v.server_received_at')->orderBy('v.id')
            ->get()->map(fn ($r) => $this->row($r))->all();
    }

    public function find(string $validationEventId): array
    {
        return $this->row($this->baseQuery()->where('v.id', $validationEventId)->first());
    }

    private function iso($value): string
    {
        return \Illuminate\Support\Carbon::parse($value)->toIso8601ZuluString('millisecond');
    }
}
