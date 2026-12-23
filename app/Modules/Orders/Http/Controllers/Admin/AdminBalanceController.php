<?php

namespace App\Modules\Orders\Http\Controllers\Admin;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Orders\Services\BalanceService;
use App\Modules\Orders\Services\SalesReadModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Brief F point 25 (Group E), admin side: the full money dashboard.
 *
 *  GET /api/admin/balance
 *      ?range=this_month|lifetime|custom (&from=YYYY-MM-DD &to=YYYY-MM-DD for custom)
 *      Top level: TOTAL commission that came to Tickabo + TOTAL money that
 *      entered the platform account, then one row PER ORGANIZER.
 *      ?organizer_id=… drills into that organizer: their events, how much
 *      from which event, TOTAL, commissions shown SEPARATELY.
 *      ?event_id=… drills into one event: how many of WHICH ticket sold
 *      (VIP how many, General how many) and how much money those make.
 *      Full breakdown at every level: total money in, commission, event by
 *      event, ticket by ticket. All figures from PAID orders only, through
 *      BalanceService (the one fee helper: Group D's PlatformFeeResolver
 *      when present, flat 10% otherwise).
 */
final class AdminBalanceController
{
    public function __construct(
        private readonly AccessControl $access,
        private readonly AuditLogger $audit,
        private readonly BalanceService $balance,
        private readonly SalesReadModel $sales,
    ) {}

    public function show(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'admin.balance.view')) {
            return $denied;
        }
        $data = $request->validate([
            'range' => ['nullable', Rule::in(['this_month', 'lifetime', 'custom'])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'organizer_id' => ['nullable', 'uuid', Rule::exists('organizers', 'id')],
            // Brief N item 6: typed organizer search (name/email) narrowing the dropdown.
            'organizer_q' => ['nullable', 'string', 'max:100'],
            'event_id' => ['nullable', 'uuid', Rule::exists('events', 'id')],
        ]);
        $range = $data['range'] ?? 'lifetime';
        if ($range === 'custom' && (empty($data['from']) || empty($data['to']))) {
            return response()->json(['message' => 'A custom range needs both from and to dates.'], 422);
        }
        if ($range === 'custom' && $data['from'] > $data['to']) {
            return response()->json(['message' => 'The from date must be on or before the to date.'], 422);
        }
        [$from, $to, $range] = $this->balance->rangeFrom($range, $data['from'] ?? null, $data['to'] ?? null);

        if (! empty($data['event_id'])) {
            $event = Event::query()->findOrFail($data['event_id']);
            if (! empty($data['organizer_id']) && $event->organizer_id !== $data['organizer_id']) {
                return response()->json(['message' => 'Event does not belong to this organizer.'], 422);
            }

            return response()->json(['data' => array_merge(
                ['range' => $range, 'currency' => 'BDT', 'organizer_options' => empty($data['organizer_id']) && empty($data['event_id']) ? $this->sales->organizerOptions($data['organizer_q'] ?? null) : null],
                $this->balance->eventBalance($event, $from, $to),
            )]);
        }

        if (! empty($data['organizer_id'])) {
            return response()->json(['data' => array_merge(
                ['range' => $range, 'currency' => 'BDT', 'organizer_options' => empty($data['organizer_id']) && empty($data['event_id']) ? $this->sales->organizerOptions($data['organizer_q'] ?? null) : null],
                $this->balance->organizerBalance($data['organizer_id'], $from, $to),
            )]);
        }

        return response()->json(['data' => array_merge(
            ['range' => $range, 'currency' => 'BDT', 'organizer_options' => empty($data['organizer_id']) && empty($data['event_id']) ? $this->sales->organizerOptions($data['organizer_q'] ?? null) : null],
            $this->balance->platformBalance(null, $from, $to),
        )]);
    }

    private function deny(Request $request, string $action): ?JsonResponse
    {
        $user = $request->user();
        // Same admin gate as AdminSalesController: Super Admin, or an Admin
        // holding the named grant at platform scope.
        $admin = $this->access->isSuperAdmin($user) || $this->access->hasRole($user, Role::ADMIN);
        if ($admin && $this->access->can($user, 'orders.view', null)) {
            return null;
        }
        $this->audit->record('admin.access_denied', 'denied', $user->id, 'admin', null, [
            'reason' => 'admin_grant_required', 'action' => $action, 'grant' => 'orders.view',
        ]);

        return response()->json(['message' => 'Forbidden.'], 403);
    }
}
