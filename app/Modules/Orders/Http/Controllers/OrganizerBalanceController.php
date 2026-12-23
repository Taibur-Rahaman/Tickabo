<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Orders\Services\BalanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Brief F point 25 (Group E), organizer side: the Balance option inside
 * Payments (Revenue & payouts page).
 *
 *  GET /api/organizer/balance
 *      The organizer's TOTAL money AFTER Tickabo's share is deducted
 *      (how much goes to them), plus the per-event breakdown: per event how
 *      much money came in, how much Tickabo's share was, and after that
 *      the total that should go to them — and per category how many tickets
 *      sold. Own events ONLY: the scope is the signed-in organizer's
 *      organizerScope('orders.view'); another organizer's events can never
 *      appear. A Super Admin's scope is platform-wide, as on
 *      GET /api/organizer/stats.
 *
 *  Owner rule (2026-11-26): organizer pricing terms never reach a public
 *  page — the organizer panel must not carry the words "commission" or
 *  "fee" anywhere (OrganizerDashboardTest scans the shell, script and
 *  stylesheet for them). The balance is therefore expressed in the panel's
 *  own vocabulary: "Tickabo's share". The response keys below are renamed
 *  accordingly (platform_share_minor / platform_share_percent); the admin
 *  API keeps the commission wording, which is admin-only.
 */
final class OrganizerBalanceController
{
    public function __construct(
        private readonly AccessControl $access,
        private readonly AuditLogger $audit,
        private readonly BalanceService $balance,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $scope = $this->access->organizerScope($user, 'orders.view');
        if ($scope === []) {
            $this->audit->record('organizer.access_denied', 'denied', $user->id, 'organizer', null, ['action' => 'balance.view']);

            return response()->json(['message' => 'Forbidden.'], 403);
        }

        if ($scope === null) {
            $out = $this->balance->platformBalance(null, null, null);
            $events = [];
            foreach ($out['organizers'] as $orgRow) {
                $org = $this->balance->organizerBalance($orgRow['organizer']['id'], null, null);
                foreach ($org['events'] as $eventRow) {
                    $eventRow['organizer'] = $orgRow['organizer'];
                    $events[] = $this->presentEvent($eventRow);
                }
            }

            return response()->json(['data' => [
                'currency' => 'BDT',
                'totals' => $this->presentTotals($out['totals']),
                'events' => $events,
            ]]);
        }

        $totals = ['orders_paid' => 0, 'tickets_sold' => 0, 'gross_minor' => 0, 'commission_minor' => 0, 'net_minor' => 0, 'payouts_sent_minor' => 0, 'payouts_disbursed_minor' => 0, 'pending_reserved_minor' => 0, 'available_minor' => 0, 'balance_minor' => 0];
        $events = [];
        foreach ($scope as $organizerId) {
            $org = $this->balance->organizerBalance($organizerId, null, null);
            foreach (array_keys($totals) as $key) {
                $totals[$key] += $org['totals'][$key];
            }
            foreach ($org['events'] as $eventRow) {
                $eventRow['organizer'] = $org['organizer'];
                $events[] = $this->presentEvent($eventRow);
            }
        }

        return response()->json(['data' => [
            'currency' => 'BDT',
            'totals' => $this->presentTotals($totals),
            'events' => $events,
        ]]);
    }

    /**
     * Owner rule (2026-11-26): the organizer panel must never carry the
     * words "commission" or "fee". The internal figures are the same —
     * only the keys the panel reads are renamed to "Tickabo's share".
     *
     * @param  array<string, int>  $totals
     * @return array<string, int>
     */
    private function presentTotals(array $totals): array
    {
        return [
            'orders_paid' => $totals['orders_paid'],
            'tickets_sold' => $totals['tickets_sold'],
            'gross_minor' => $totals['gross_minor'],
            'platform_share_minor' => $totals['commission_minor'],
            'net_minor' => $totals['net_minor'],
            'payouts_sent_minor' => $totals['payouts_sent_minor'],
            'payouts_disbursed_minor' => $totals['payouts_disbursed_minor'],
            'pending_reserved_minor' => $totals['pending_reserved_minor'],
            'available_minor' => $totals['available_minor'],
            'balance_minor' => $totals['balance_minor'],
        ];
    }

    /** @param  array<string, mixed>  $row */
    private function presentEvent(array $row): array
    {
        $row['platform_share_minor'] = $row['commission_minor'];
        unset($row['commission_minor']);
        $row['platform_share_percent'] = $row['fee_percent'];
        unset($row['fee_percent']);

        return $row;
    }
}
