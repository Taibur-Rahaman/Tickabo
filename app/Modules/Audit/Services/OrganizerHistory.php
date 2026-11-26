<?php

namespace App\Modules\Audit\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Task 17: the organizer's readable history. A view over the OD-027 activity query (audit_logs), nothing more:
 * no second log, no writes. Own-scope comes from ActivityQuery::ownedByOrganizers(), exactly as on
 * GET /api/organizer/activity, and every filter here only narrows that scope.
 *
 * Which rows count as "history": the organizer-meaningful actions below. The raw API keeps returning every
 * row (logins aside); this page leaves out customer checkout noise (order.created, payment callbacks,
 * snapshot downloads, denied access probes) so the organizer can read what was done to their events.
 *
 * Scans are not in the audit log (they live in validation_events). They appear here only as the per-event
 * scan summary, plus the few scan incidents that are audited (overrides, offline duplicate-entry conflicts,
 * quarantined uploads from revoked devices).
 */
final class OrganizerHistory
{
    /** Action groups offered by the page's "type of action" filter. */
    public const GROUPS = ['approvals', 'tickets', 'money', 'staff', 'scans'];

    private const EVENT = ['event.created', 'event.updated', 'event.published', 'event.unpublished', 'event.cancelled',
        'gate.created', 'gate.updated', 'gate.deactivated', 'gate.deleted'];

    private const TICKETS = ['ticket_type.created', 'ticket_type.updated', 'ticket_type.deactivated'];

    private const MONEY = ['order.refunded', 'refund.request.approved', 'refund.request.rejected'];

    private const STAFF = ['staff.assigned', 'staff.revoked', 'gate_code.issued', 'gate_code.revoked',
        'device.registered', 'device.approved', 'device.revoked', 'device.key_updated'];

    private const SCANS = ['validation.override_admit', 'validation.offline_conflict', 'sync.quarantined_revoked_device'];

    /**
     * Task 13 (payout requests) is not in this codebase yet. Whatever it records under "payout.*" is read from the
     * audit log as it is; nothing is synthesised for actions that have not happened.
     */
    private const MONEY_PREFIXES = ['payout.'];

    /** Upper bound for one CSV export; the response says so if the filtered history is longer. */
    public const CSV_MAX_ROWS = 10000;

    /** Upper bound for the per-event scan summary list (most recent events first). */
    private const SUMMARY_MAX_EVENTS = 200;

    public function __construct(private readonly ActivityQuery $activity) {}

    /** @return list<string> every history action (without prefix-matched ones) */
    public static function actions(): array
    {
        return array_merge(self::EVENT, self::TICKETS, self::MONEY, self::STAFF, self::SCANS);
    }

    public static function category(string $action): string
    {
        return match (true) {
            in_array($action, self::TICKETS, true) => 'tickets',
            in_array($action, self::MONEY, true), self::hasPrefix($action, self::MONEY_PREFIXES) => 'money',
            in_array($action, self::STAFF, true) => 'staff',
            in_array($action, self::SCANS, true) => 'scans',
            default => 'event',
        };
    }

    /**
     * The organizer's (or, for scope null, the whole platform's) history query, filtered.
     *
     * @param  list<string>|null  $scope  organizer ids; null = platform-wide (Super Admin)
     * @param  array{event_id?:?string, group?:?string, from?:?string, to?:?string}  $f
     */
    public function query(?array $scope, array $f): Builder
    {
        $q = $this->activity->base();
        if ($scope !== null) {
            $this->activity->ownedByOrganizers($q, $scope);
        }

        [$actions, $prefixes] = $this->groupActions($f['group'] ?? null);
        $q->where(function (Builder $w) use ($actions, $prefixes) {
            $w->whereIn('a.action', $actions);
            foreach ($prefixes as $p) {
                $w->orWhere('a.action', 'like', $p.'%');
            }
        });

        // Event + date filters reuse OD-027's own filter (event filter is ANDed with the scope above).
        return $this->activity->filter($q, array_filter([
            'event_id' => $f['event_id'] ?? null, 'from' => $f['from'] ?? null, 'to' => $f['to'] ?? null,
        ]));
    }

    /** @return array{0: list<string>, 1: list<string>} */
    private function groupActions(?string $group): array
    {
        return match ($group) {
            'approvals' => [ActivityQuery::APPROVAL_ACTIONS, []],
            'tickets' => [self::TICKETS, []],
            'money' => [self::MONEY, self::MONEY_PREFIXES],
            'staff' => [self::STAFF, []],
            'scans' => [self::SCANS, []],
            default => [self::actions(), self::MONEY_PREFIXES],
        };
    }

    /**
     * Per event: tickets sold, tickets validated (got in), still unused, and total scans. Same definitions as
     * GET /api/organizer/events/{event}/validation-stats: sold = sum of ticket_types.sold_quantity,
     * validated = distinct tickets with an authoritative admit in validation_events.
     *
     * @param  list<string>|null  $scope
     * @return list<array<string, mixed>>
     */
    public function scanSummary(?array $scope, ?string $eventId): array
    {
        if ($scope === []) {
            return [];
        }
        $events = DB::table('events')
            ->when($scope !== null, fn ($q) => $q->whereIn('organizer_id', $scope))
            ->when($eventId, fn ($q) => $q->where('id', $eventId))
            ->orderByDesc('starts_at')->orderByDesc('id')
            ->limit(self::SUMMARY_MAX_EVENTS)
            ->get(['id', 'public_code', 'title', 'status', 'starts_at']);
        if ($events->isEmpty()) {
            return [];
        }
        $ids = $events->pluck('id')->all();

        $sold = DB::table('ticket_types')->whereIn('event_id', $ids)->groupBy('event_id')
            ->select('event_id', DB::raw('sum(sold_quantity) as n'))->pluck('n', 'event_id');
        $validated = DB::table('validation_events')->whereIn('event_id', $ids)->whereNotNull('authoritative_ticket_id')
            ->groupBy('event_id')->select('event_id', DB::raw('count(*) as n'))->pluck('n', 'event_id');
        $scans = DB::table('validation_events')->whereIn('event_id', $ids)
            ->groupBy('event_id')->select('event_id', DB::raw('count(*) as n'))->pluck('n', 'event_id');

        return $events->map(function ($e) use ($sold, $validated, $scans) {
            $s = (int) ($sold[$e->id] ?? 0);
            $v = (int) ($validated[$e->id] ?? 0);

            return [
                'event_id' => $e->id,
                'event_code' => $e->public_code,
                'title' => $e->title,
                'status' => $e->status,
                'tickets_sold' => $s,
                'tickets_validated' => $v,
                // A ticket that got in and was refunded afterwards stays counted as validated; never show a negative.
                'tickets_unused' => max(0, $s - $v),
                'total_scans' => (int) ($scans[$e->id] ?? 0),
            ];
        })->values()->all();
    }

    /** @param  list<string>  $prefixes */
    private static function hasPrefix(string $action, array $prefixes): bool
    {
        foreach ($prefixes as $p) {
            if (str_starts_with($action, $p)) {
                return true;
            }
        }

        return false;
    }
}
