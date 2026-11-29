<?php

namespace App\Modules\Audit\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Task 17: turns OD-027 activity rows (ActivityQuery's row shape) into plain-language history entries.
 * The page and the CSV export use the same COLUMNS and the same values. Read-only: only SELECTs, in one batch
 * per kind of name (events, users, gates, ticket types, devices, orders, tickets) for the whole page.
 *
 * Only what the audit row recorded is shown. When a row lacks a detail (older rows, or a field the action does
 * not record) the entry says less rather than guessing.
 */
final class HistoryPresenter
{
    /** Column key => label. Same columns, same order, on the page and in the CSV. */
    public const COLUMNS = [
        'when' => 'When (UTC)',
        'event' => 'Event',
        'type' => 'Type',
        'summary' => 'What happened',
        'actor' => 'Who',
        'approved_by' => 'Approved by',
        'amount' => 'Amount',
        'status' => 'Status',
        'change' => 'Change (old → new)',
    ];

    public const CATEGORY_LABELS = [
        'event' => 'Event', 'tickets' => 'Ticket change', 'money' => 'Money', 'staff' => 'Staff & devices', 'scans' => 'Scans',
    ];

    private const RESULT_LABELS = ['success' => 'Done', 'denied' => 'Denied', 'failure' => 'Refused', 'info' => 'Recorded'];

    private const EVENT_FIELDS = [
        'title' => 'title', 'description' => 'description', 'venue' => 'venue', 'timezone' => 'time zone',
        'starts_at' => 'start time', 'ends_at' => 'end time',
    ];

    /** @var array<string, array<string, mixed>> */
    private array $names = [];

    /**
     * @param  list<array<string, mixed>>  $rows  ActivityQuery rows
     * @return list<array<string, mixed>>
     */
    public function present(array $rows): array
    {
        $this->load(collect($rows));

        return array_map(fn (array $r) => $this->entry($r), $rows);
    }

    /** One entry as a CSV line, in COLUMNS order. */
    public static function csvRow(array $entry): array
    {
        return array_map(fn (string $k) => self::csvSafe((string) ($entry['columns'][$k] ?? '')), array_keys(self::COLUMNS));
    }

    /** Spreadsheet formula injection guard: a cell must never start with = + - @ (or tab/CR). */
    public static function csvSafe(string $v): string
    {
        return $v !== '' && str_contains("=+-@\t\r", $v[0]) ? "'".$v : $v;
    }

    // ------------------------------------------------------------------ entry

    private function entry(array $r): array
    {
        $m = $r['metadata'] ?? [];
        $m = is_array($m) ? $m : [];
        $action = $r['action'];
        $category = OrganizerHistory::category($action);
        $isApproval = (bool) ($r['is_approval'] ?? false);

        $d = $this->describe($action, $r, $m) + ['amount_minor' => null, 'currency' => null, 'change' => null, 'status' => null, 'approved_by' => null];
        $status = $d['status'] ?? self::RESULT_LABELS[$r['result']] ?? $r['result'];
        $approvedBy = $isApproval ? ($d['approved_by'] ?? ($r['result'] === 'success' ? $this->actorName($r) : null)) : null;
        $event = $r['event_id'] ? ['id' => $r['event_id'], 'code' => $r['event_code'], 'title' => $this->names['events'][$r['event_id']] ?? null] : null;
        $amount = $d['amount_minor'] !== null ? $this->money((int) $d['amount_minor'], $d['currency']) : null;
        $type = (self::CATEGORY_LABELS[$category] ?? $category).($isApproval ? ' · approval' : '');

        return [
            'id' => $r['id'],
            'created_at' => $r['created_at'],
            'action' => $action,
            'result' => $r['result'],
            'category' => $category,
            'type' => $type,
            'is_approval' => $isApproval,
            'event' => $event,
            'summary' => $d['summary'],
            'actor' => $this->actorName($r),
            'approved_by' => $approvedBy,
            'amount' => $amount,
            'amount_minor' => $d['amount_minor'] !== null ? (int) $d['amount_minor'] : null,
            'currency' => $d['amount_minor'] !== null ? ($d['currency'] ?: config('tickabo.currency')) : null,
            'status' => $status,
            'change' => $d['change'],
            'columns' => [
                'when' => $r['created_at'],
                'event' => $event ? trim(($event['code'] ?? '').' · '.($event['title'] ?? ''), ' ·') : '',
                'type' => $type,
                'summary' => $d['summary'],
                'actor' => $this->actorName($r),
                'approved_by' => $approvedBy ?? '',
                'amount' => $amount ?? '',
                'status' => $status,
                'change' => $d['change'] ?? '',
            ],
        ];
    }

    /** @return array{summary:string, amount_minor?:?int, currency?:?string, change?:?string, status?:?string, approved_by?:?string} */
    private function describe(string $action, array $r, array $m): array
    {
        $rid = $r['resource_id'];
        $reason = isset($m['reason']) && is_string($m['reason']) && $m['reason'] !== '' ? ' Reason: '.$m['reason'].'.' : '';

        switch ($action) {
            case 'event.created':
                return ['summary' => 'Created the event.'];
            case 'event.updated':
                $fields = array_map(fn ($f) => self::EVENT_FIELDS[$f] ?? str_replace('_', ' ', (string) $f), (array) ($m['fields'] ?? []));

                return ['summary' => 'Edited the event'.($fields ? ' ('.implode(', ', $fields).')' : '').'.'];
            case 'event.published':
                return ['summary' => 'Published the event (tickets on sale).'];
            case 'event.unpublished':
                return ['summary' => 'Unpublished the event (taken off sale).'];
            case 'event.cancelled':
                return ['summary' => 'Cancelled the event.'.$reason];

            case 'gate.created':
                return ['summary' => 'Added gate '.$this->q($m['name'] ?? $this->gate($rid)).'.'];
            case 'gate.updated':
                return ['summary' => 'Renamed gate '.$this->q($m['from'] ?? null).' to '.$this->q($m['to'] ?? null).'.',
                    'change' => isset($m['from'], $m['to']) ? 'name '.$m['from'].' → '.$m['to'] : null];
            case 'gate.deactivated':
                return ['summary' => 'Closed gate '.$this->q($this->gate($rid)).'.'];
            case 'gate.deleted':
                return ['summary' => 'Deleted unused gate '.$this->q($m['name'] ?? null).'.'];

            case 'ticket_type.created':
                $free = (bool) ($m['is_complimentary'] ?? (isset($m['price_minor']) && (int) $m['price_minor'] === 0));
                $price = $free ? 'complimentary (free)' : (isset($m['price_minor']) ? 'price '.$this->money((int) $m['price_minor'], null) : null);
                $qty = isset($m['total_quantity']) ? (int) $m['total_quantity'].' tickets' : null;
                $bits = implode(', ', array_filter([$price, $qty]));

                return ['summary' => 'Created '.($free ? 'complimentary ' : '').'ticket type '.$this->q($this->ticketType($rid)).($bits ? ': '.$bits : '').'.'];
            case 'ticket_type.updated':
                $changes = $this->ticketTypeChanges($m);

                return ['summary' => 'Changed ticket type '.$this->q($this->ticketType($rid)).($changes ? ': '.implode('; ', $changes) : '').'.',
                    'change' => $changes ? implode('; ', $changes) : null];
            case 'ticket_type.deactivated':
                return ['summary' => 'Stopped sales of ticket type '.$this->q($this->ticketType($rid)).'.'];

            case 'order.refunded':
                $mode = match ($m['refund_mode'] ?? null) {
                    'provider' => ' through the payment provider', 'manual' => ' (money returned manually)', default => '',
                };
                $tickets = isset($m['tickets_refunded']) ? ', '.(int) $m['tickets_refunded'].' ticket(s) cancelled' : '';

                return ['summary' => 'Refunded order '.($this->names['orders'][$rid] ?? 'order').$mode.$tickets.'.'.$reason,
                    'amount_minor' => $m['amount_minor'] ?? null, 'currency' => $m['currency'] ?? null,
                    'status' => $r['result'] === 'success' ? 'Refunded' : null];

            case 'refund.request.approved':
                return ['summary' => 'Approved the refund request for order '.($m['order_code'] ?? 'order').' (refund executed).'.$reason,
                    'status' => $r['result'] === 'success' ? 'Approved' : null];
            case 'refund.request.rejected':
                return ['summary' => 'Rejected the refund request for order '.($m['order_code'] ?? 'order').' (order stays paid).'.$reason,
                    'status' => $r['result'] === 'success' ? 'Rejected' : null];

            case 'staff.assigned':
                $staff = $this->user($m['user_id'] ?? $this->names['assignments'][$rid]['user_id'] ?? null) ?? 'a staff member';
                $gate = $this->gate($m['gate_id'] ?? $this->names['assignments'][$rid]['gate_id'] ?? null);
                if (($m['via'] ?? null) === 'gate_code') {
                    return ['summary' => $staff.' joined gate '.$this->q($gate).' with a Gate Code.',
                        'approved_by' => $this->user($m['approved_by'] ?? null)];
                }
                if (($m['via'] ?? null) === 'connect_request') { // OD-047
                    return ['summary' => $staff.' was connected to gate '.$this->q($gate).' with a staff connect request.',
                        'approved_by' => $this->user($m['approved_by'] ?? null)];
                }

                return ['summary' => 'Assigned '.$staff.' to gate '.$this->q($gate).'.'];
            case 'staff.revoked':
                $staff = $this->user($m['user_id'] ?? $this->names['assignments'][$rid]['user_id'] ?? null) ?? 'a staff member';
                $gate = $this->gate($this->names['assignments'][$rid]['gate_id'] ?? null);
                if (($m['reason'] ?? null) === 'gate_code_revoked') {
                    return ['summary' => 'Removed '.$staff.' from gate '.$this->q($gate).' (their Gate Code was revoked).'];
                }

                return ['summary' => 'Removed '.$staff.' from gate '.$this->q($gate).'.'.$reason];

            case 'gate_code.issued':
                $until = isset($m['expires_at']) ? ', valid until '.$m['expires_at'] : '';

                return ['summary' => 'Issued a Gate Code for gate '.$this->q($this->gate($m['gate_id'] ?? $this->names['gate_codes'][$rid] ?? null)).$until
                    .(! empty($m['replaced_gate_code_id']) ? ' (replaces the previous code)' : '').'.'];
            case 'gate_code.revoked':
                $n = isset($m['assignments_revoked']) ? '; '.(int) $m['assignments_revoked'].' staff removed with it' : '';

                return ['summary' => 'Revoked the Gate Code for gate '.$this->q($this->gate($m['gate_id'] ?? $this->names['gate_codes'][$rid] ?? null)).$n.'.'.$reason];

            case 'device.registered':
                return ['summary' => 'Registered scanner device '.$this->q($this->device($rid))
                    .(($m['via'] ?? null) === 'gate_code' ? ' (staff joining with a Gate Code)' : '')
                    .(($m['via'] ?? null) === 'connect_request' ? ' (staff connect request)' : '').'.'];
            case 'device.approved':
                if (! empty($m['automatic']) && ($m['via'] ?? null) === 'connect_request') { // OD-047
                    return ['summary' => 'Scanner device '.$this->q($this->device($rid)).' was approved automatically by a staff connect request.',
                        'approved_by' => $this->user($m['approved_by'] ?? null)];
                }
                if (! empty($m['automatic'])) {
                    return ['summary' => 'Scanner device '.$this->q($this->device($rid)).' was approved automatically by a Gate Code.',
                        'approved_by' => $this->user($m['code_issued_by'] ?? null)];
                }

                return ['summary' => 'Approved scanner device '.$this->q($this->device($rid)).'.'];
            case 'device.revoked':
                return ['summary' => 'Revoked scanner device '.$this->q($this->device($rid)).'.'.$reason];
            case 'device.key_updated':
                $what = array_filter([! empty($m['key_changed']) ? 'new signing key' : null, ! empty($m['name_changed']) ? 'new name' : null]);

                return ['summary' => 'Updated scanner device '.$this->q($this->device($rid)).($what ? ' ('.implode(', ', $what).')' : '').'.',
                    'change' => ! empty($m['key_changed']) && isset($m['new_key_fingerprint'])
                        ? 'key '.($m['old_key_fingerprint'] ?? 'none').' → '.$m['new_key_fingerprint'] : null];

            case 'validation.override_admit':
                if ($r['result'] === 'success') {
                    return ['summary' => 'Admitted ticket '.($m['ticket_code'] ?? '').' by manual override.'.$reason];
                }

                return ['summary' => 'A manual override was refused'.(isset($m['refused']) ? ' ('.str_replace('_', ' ', (string) $m['refused']).')' : '').'.'.$reason];
            case 'validation.offline_conflict':
                return ['summary' => 'Duplicate entry blocked: ticket '.($this->names['tickets'][$rid] ?? '').' was scanned offline at gate '
                    .$this->q($this->gate($m['gate_id'] ?? null)).' after it had already been admitted.', 'status' => 'Blocked'];
            case 'sync.quarantined_revoked_device':
                return ['summary' => 'A revoked scanner uploaded '.(int) ($m['events'] ?? 0).' offline scan(s); kept as evidence, none admitted.', 'status' => 'Quarantined'];
        }

        if (str_starts_with($action, 'payout.')) {
            // Task 13 shape is not known yet: show what the row recorded, nothing more.
            $step = str_replace('_', ' ', substr($action, strlen('payout.')));
            $status = isset($m['status']) && is_string($m['status']) ? ucfirst(str_replace('_', ' ', $m['status'])) : ucfirst($step);

            return ['summary' => 'Payout request '.$step.'.'.$reason,
                'amount_minor' => $m['amount_minor'] ?? null, 'currency' => $m['currency'] ?? null, 'status' => $status];
        }

        return ['summary' => ucfirst(str_replace(['.', '_'], ' ', $action)).'.'];
    }

    /** @return list<string> e.g. "quantity 100 → 150", "price BDT 500.00 → BDT 600.00" */
    private function ticketTypeChanges(array $m): array
    {
        $out = [];
        if (array_key_exists('total_quantity', $m)) {
            $out[] = 'quantity '.($m['previous_total_quantity'] ?? '?').' → '.$m['total_quantity'];
        }
        if (array_key_exists('price_minor', $m)) {
            $old = isset($m['previous_price_minor']) ? $this->money((int) $m['previous_price_minor'], null) : '?';
            $out[] = 'price '.$old.' → '.$this->money((int) $m['price_minor'], null);
        }
        if (array_key_exists('is_complimentary', $m)) {
            $out[] = $m['is_complimentary'] ? 'now complimentary (free)' : 'now paid';
        }
        if (array_key_exists('sale_starts_at', $m)) {
            $out[] = 'sale opens '.($m['sale_starts_at'] ?? 'immediately');
        }
        if (array_key_exists('sale_ends_at', $m)) {
            $out[] = 'sale closes '.($m['sale_ends_at'] ?? 'with no end');
        }
        if (array_key_exists('max_per_order', $m)) {
            $out[] = 'max per order '.$m['max_per_order'];
        }

        return $out;
    }

    // ------------------------------------------------------------------ names

    private function load(Collection $rows): void
    {
        $byType = fn (string $t) => $rows->where('resource_type', $t)->pluck('resource_id')->filter()->unique()->values()->all();
        $meta = $rows->map(fn ($r) => is_array($r['metadata'] ?? null) ? $r['metadata'] : []);

        $assignments = $this->pluck('staff_assignments', $byType('staff_assignment'), fn ($q) => $q->get(['id', 'user_id', 'gate_id']))
            ->mapWithKeys(fn ($a) => [$a->id => ['user_id' => $a->user_id, 'gate_id' => $a->gate_id]])->all();
        $gateCodes = $this->pluck('gate_codes', $byType('gate_code'), fn ($q) => $q->pluck('gate_id', 'id'))->all();

        $userIds = $meta->flatMap(fn ($m) => [$m['user_id'] ?? null, $m['approved_by'] ?? null, $m['code_issued_by'] ?? null])
            ->merge(array_column($assignments, 'user_id'))->filter(fn ($v) => is_string($v))->unique()->values()->all();
        $gateIds = $meta->map(fn ($m) => $m['gate_id'] ?? null)->merge($byType('gate'))->merge(array_column($assignments, 'gate_id'))
            ->merge(array_values($gateCodes))->filter(fn ($v) => is_string($v))->unique()->values()->all();
        $deviceIds = collect($byType('device'))->merge($rows->pluck('actor_device_id'))->filter()->unique()->values()->all();

        $this->names = [
            'events' => $this->pluck('events', $rows->pluck('event_id')->filter()->unique()->values()->all(), fn ($q) => $q->pluck('title', 'id'))->all(),
            'users' => $this->pluck('users', $userIds, fn ($q) => $q->pluck('name', 'id'))->all(),
            'gates' => $this->pluck('gates', $gateIds, fn ($q) => $q->pluck('name', 'id'))->all(),
            'ticket_types' => $this->pluck('ticket_types', $byType('ticket_type'), fn ($q) => $q->pluck('name', 'id'))->all(),
            'devices' => $this->pluck('devices', $deviceIds, fn ($q) => $q->pluck('name', 'id'))->all(),
            'orders' => $this->pluck('orders', $byType('order'), fn ($q) => $q->pluck('public_code', 'id'))->all(),
            'tickets' => $this->pluck('tickets', $byType('ticket'), fn ($q) => $q->pluck('public_code', 'id'))->all(),
            'assignments' => $assignments,
            'gate_codes' => $gateCodes,
        ];
    }

    private function pluck(string $table, array $ids, callable $get): Collection
    {
        return $ids ? collect($get(DB::table($table)->whereIn('id', $ids))) : collect();
    }

    private function actorName(array $r): string
    {
        if (! empty($r['actor']['name'])) {
            return $r['actor']['name'];
        }
        if (! empty($r['actor_device_id'])) {
            return 'Scanner device '.$this->q($this->names['devices'][$r['actor_device_id']] ?? null);
        }

        return $r['actor'] ? 'Unknown user' : 'System';
    }

    private function user(mixed $id): ?string
    {
        return is_string($id) ? ($this->names['users'][$id] ?? null) : null;
    }

    private function gate(mixed $id): ?string
    {
        return is_string($id) ? ($this->names['gates'][$id] ?? null) : null;
    }

    private function ticketType(mixed $id): ?string
    {
        return is_string($id) ? ($this->names['ticket_types'][$id] ?? null) : null;
    }

    private function device(mixed $id): ?string
    {
        return is_string($id) ? ($this->names['devices'][$id] ?? null) : null;
    }

    /** Quoted name, or a neutral placeholder when the name is not known. */
    private function q(mixed $name): string
    {
        return is_string($name) && $name !== '' ? '"'.$name.'"' : '(unnamed)';
    }

    private function money(int $minor, ?string $currency): string
    {
        return ($currency ?: config('tickabo.currency')).' '.number_format($minor / 100, 2);
    }
}
