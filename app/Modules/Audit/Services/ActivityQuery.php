<?php

namespace App\Modules\Audit\Services;

use App\Support\Utc;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Read-only activity history over audit_logs (OD-027). Nothing here writes, updates or deletes audit rows.
 *
 * Organizer visibility is decided at query time from the row's resource, never from metadata:
 * a row is visible only if (resource_type, resource_id) resolves to something owned by one of the
 * caller's organizers. Rows whose resource cannot be resolved to an organizer (user rows, platform
 * devices, rows with no resource id, rows naming a deleted or unknown id) are never shown to organizers.
 */
final class ActivityQuery
{
    /**
     * State changes that are approvals/decisions about access, sale or money, as AuditLogger records them today.
     * Everything else is general activity. The flag describes the kind of action; `result` says whether it went through
     * (a refused override attempt is an approval-kind row with result=denied).
     */
    public const APPROVAL_ACTIONS = [
        'device.approved', 'device.revoked', 'device.key_updated',
        'staff.assigned', 'staff.revoked',
        'event.published', 'event.unpublished', 'event.cancelled',
        'event.approval.requested', 'event.approval.fee_paid', 'event.approval.approved', 'event.approval.rejected', // Phase 3.1 (OD-037): event fee + approval decisions
        'order.refunded',
        'refund.request.approved', 'refund.request.rejected', // refund-request queue decisions (money)
        'validation.override_admit',
        'gate_code.issued', 'gate_code.revoked', // Task 14 (OD-030): issuing a Gate Code approves its holders
    ];

    /** Tables whose rows belong to exactly one event via event_id. */
    private const EVENT_CHILDREN = [
        'ticket_type' => 'ticket_types',
        'gate' => 'gates',
        'staff_assignment' => 'staff_assignments',
        'order' => 'orders',
        'ticket' => 'tickets',
        'validation_event' => 'validation_events',
        'gate_code' => 'gate_codes', // Task 14
    ];

    public const RESOURCE_TYPES = [
        'organizer', 'event', 'ticket_type', 'gate', 'staff_assignment', 'order', 'ticket',
        'validation_event', 'payment', 'device', 'sync_batch', 'user', 'gate_code',
    ];

    public const RESULTS = ['success', 'denied', 'failure', 'info'];

    public function base(): Builder
    {
        // Brief E follow-up item 2: successful sign-ins and sign-outs are noise, not security history. They are no
        // longer recorded (AuthController), and rows written before that change are hidden here too, so every
        // activity listing agrees. A FAILED sign-in (auth.login with result=failure) is a failed access attempt
        // and stays visible.
        // Brief F point 21: the same treatment for the rest of the retention drop-list (payment fail/success,
        // order-created, per-ticket issuance) — no longer written (AuditLogger), and rows written before the
        // change are hidden here too, so old rows cannot reappear in the log.
        return DB::table('audit_logs as a')
            ->whereNot(fn (Builder $w) => $w
                ->where(fn (Builder $b) => $b->where('a.action', 'auth.login')->where('a.result', 'success'))
                ->orWhereIn('a.action', ['auth.logout', 'auth.logout_all']))
            ->whereNotIn('a.action', ['payment.failed', 'payment.succeeded', 'order.created', 'tickets.issued']);
    }

    /** Restrict to rows about resources owned by these organizers. */
    public function ownedByOrganizers(Builder $q, array $organizerIds): Builder
    {
        if ($organizerIds === []) {
            return $q->whereRaw('1 = 0');
        }
        $eventIds = DB::table('events')->select('id')->whereIn('organizer_id', $organizerIds);

        return $q->where(function (Builder $w) use ($organizerIds, $eventIds) {
            $w->orWhere(fn (Builder $b) => $b->where('a.resource_type', 'organizer')->whereIn('a.resource_id', $organizerIds));
            $this->eventBranches($w, $eventIds);
            $w->orWhere(fn (Builder $b) => $b->where('a.resource_type', 'device')
                ->whereIn('a.resource_id', DB::table('devices')->select('id')->whereIn('organizer_id', $organizerIds)));
            $w->orWhere(fn (Builder $b) => $b->where('a.resource_type', 'sync_batch')
                ->whereIn('a.resource_id', DB::table('sync_batches as sb')->join('devices as d', 'd.id', '=', 'sb.device_id')
                    ->select('sb.id')->whereIn('d.organizer_id', $organizerIds)));
        });
    }

    /** Restrict to rows about one event and the things inside it (ticket types, gates, staff, orders, payments, tickets, scans). */
    public function aboutEvent(Builder $q, string $eventId): Builder
    {
        return $q->where(fn (Builder $w) => $this->eventBranches($w, [$eventId]));
    }

    /** @param  Builder|array<int,string>  $eventIds */
    private function eventBranches(Builder $w, Builder|array $eventIds): void
    {
        $w->orWhere(fn (Builder $b) => $b->where('a.resource_type', 'event')->whereIn('a.resource_id', $eventIds));
        foreach (self::EVENT_CHILDREN as $type => $table) {
            $w->orWhere(fn (Builder $b) => $b->where('a.resource_type', $type)
                ->whereIn('a.resource_id', DB::table($table)->select('id')->whereIn('event_id', $eventIds)));
        }
        $w->orWhere(fn (Builder $b) => $b->where('a.resource_type', 'payment')
            ->whereIn('a.resource_id', DB::table('payments as p')->join('orders as o', 'o.id', '=', 'p.order_id')
                ->select('p.id')->whereIn('o.event_id', $eventIds)));
    }

    /** @param  array{action?:string, approvals?:bool, resource_type?:string, event_id?:string, actor_user_id?:string, from?:string, to?:string, result?:string}  $f */
    public function filter(Builder $q, array $f): Builder
    {
        if (! empty($f['action'])) {
            $q->whereIn('a.action', self::actionList($f['action']));
        }
        if (! empty($f['approvals'])) {
            $q->whereIn('a.action', self::APPROVAL_ACTIONS);
        }
        if (! empty($f['resource_type'])) {
            $q->where('a.resource_type', $f['resource_type']);
        }
        if (! empty($f['event_id'])) {
            $this->aboutEvent($q, $f['event_id']); // ANDed with the caller's scope: another organizer's event yields nothing
        }
        if (! empty($f['actor_user_id'])) {
            $q->where('a.actor_user_id', $f['actor_user_id']);
        }
        if (! empty($f['result'])) {
            $q->where('a.result', $f['result']);
        }
        if (! empty($f['from'])) {
            $q->where('a.created_at', '>=', self::bound($f['from'], false));
        }
        if (! empty($f['to'])) {
            $q->where('a.created_at', '<=', self::bound($f['to'], true));
        }

        return $q;
    }

    /** @return list<string> */
    public static function actionList(string $raw): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', $raw)))));
    }

    /** A date-only "to" covers that whole UTC day; datetimes with an offset are converted to UTC. */
    private static function bound(string $value, bool $end): string
    {
        $dateOnly = (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $value);
        $at = $dateOnly ? Carbon::parse($value, 'UTC') : Utc::parse($value);
        if ($dateOnly) {
            $at = $end ? $at->endOfDay() : $at->startOfDay();
        }

        return $at->format('Y-m-d H:i:s'); // the storage format of audit_logs.created_at
    }

    public function paginate(Builder $q, int $perPage, bool $withOrganizer = false): array
    {
        $page = $this->ordered($q)->paginate($perPage);

        return [
            'data' => $this->present($page, $withOrganizer),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ];
    }

    /** Task 17: the same row shape as paginate(), for a plain offset/limit slice (CSV export walks the history in chunks). */
    public function slice(Builder $q, int $offset, int $limit, bool $withOrganizer = false): array
    {
        return $this->presentRows(collect($this->ordered($q)->offset($offset)->limit($limit)->get()->all()), $withOrganizer);
    }

    /** Selected columns + newest-first order, shared by paginate() and slice(). */
    private function ordered(Builder $q): Builder
    {
        return $q->leftJoin('users as u', 'u.id', '=', 'a.actor_user_id')
            ->select(['a.id', 'a.action', 'a.result', 'a.actor_user_id', 'a.actor_device_id', 'a.resource_type', 'a.resource_id', 'a.metadata', 'a.created_at', 'u.name as actor_name'])
            ->orderByDesc('a.created_at')->orderByDesc('a.id');
    }

    private function present(LengthAwarePaginator $page, bool $withOrganizer): array
    {
        return $this->presentRows(collect($page->items()), $withOrganizer);
    }

    private function presentRows($rows, bool $withOrganizer): array
    {
        $events = $this->resolveEvents($rows);

        return $rows->map(function ($r) use ($events, $withOrganizer) {
            $ev = $events[$r->resource_type.':'.$r->resource_id] ?? null;
            $meta = is_string($r->metadata) ? json_decode($r->metadata, true) : $r->metadata;
            $out = [
                'id' => $r->id,
                'action' => $r->action,
                'result' => $r->result,
                'is_approval' => in_array($r->action, self::APPROVAL_ACTIONS, true),
                'actor' => $r->actor_user_id ? ['id' => $r->actor_user_id, 'name' => $r->actor_name] : null,
                'actor_device_id' => $r->actor_device_id,
                'resource_type' => $r->resource_type,
                'resource_id' => $r->resource_id,
                'event_id' => $ev['event_id'] ?? null,
                'event_code' => $ev['event_code'] ?? null,
                'metadata' => is_array($meta) ? AuditLogger::redact($meta) : null,
                'created_at' => Carbon::parse($r->created_at, 'UTC')->toIso8601ZuluString(),
            ];
            if ($withOrganizer) {
                $out['organizer_id'] = $ev['organizer_id'] ?? null;
            }

            return $out;
        })->all();
    }

    /**
     * One query per resource type present on the page: resource => event id/code + organizer id.
     *
     * @return array<string, array{event_id:?string, event_code:?string, organizer_id:?string}>
     */
    private function resolveEvents($rows): array
    {
        $out = [];
        foreach ($rows->groupBy('resource_type') as $type => $group) {
            $ids = $group->pluck('resource_id')->filter()->unique()->values()->all();
            if (! $ids) {
                continue;
            }
            $found = match (true) {
                $type === 'event' => DB::table('events as e')->whereIn('e.id', $ids)
                    ->get(['e.id as rid', 'e.id as event_id', 'e.public_code as event_code', 'e.organizer_id']),
                isset(self::EVENT_CHILDREN[$type]) => DB::table(self::EVENT_CHILDREN[$type].' as c')->join('events as e', 'e.id', '=', 'c.event_id')
                    ->whereIn('c.id', $ids)->get(['c.id as rid', 'e.id as event_id', 'e.public_code as event_code', 'e.organizer_id']),
                $type === 'payment' => DB::table('payments as p')->join('orders as o', 'o.id', '=', 'p.order_id')->join('events as e', 'e.id', '=', 'o.event_id')
                    ->whereIn('p.id', $ids)->get(['p.id as rid', 'e.id as event_id', 'e.public_code as event_code', 'e.organizer_id']),
                $type === 'device' => DB::table('devices')->whereIn('id', $ids)
                    ->get(['id as rid', DB::raw('NULL as event_id'), DB::raw('NULL as event_code'), 'organizer_id']),
                $type === 'sync_batch' => DB::table('sync_batches as sb')->join('devices as d', 'd.id', '=', 'sb.device_id')->whereIn('sb.id', $ids)
                    ->get(['sb.id as rid', DB::raw('NULL as event_id'), DB::raw('NULL as event_code'), 'd.organizer_id']),
                $type === 'organizer' => DB::table('organizers')->whereIn('id', $ids)
                    ->get(['id as rid', DB::raw('NULL as event_id'), DB::raw('NULL as event_code'), 'id as organizer_id']),
                default => collect(),
            };
            foreach ($found as $f) {
                $out[$type.':'.$f->rid] = ['event_id' => $f->event_id, 'event_code' => $f->event_code, 'organizer_id' => $f->organizer_id];
            }
        }

        return $out;
    }
}
