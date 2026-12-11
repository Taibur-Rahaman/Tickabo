<?php

namespace Tests\Feature\BriefG;

use App\Modules\Identity\Models\Role;
use App\Modules\Orders\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsTickabo;
use Tests\TestCase;

/**
 * Brief G item 5 (§F defect 1): the Admin Orders per-organizer breakdown must be computed from the SAME
 * filtered set as the header summary. Under any event/date/organizer filter the old `organizer_totals`
 * still showed the unfiltered numbers, so the totals line contradicted itself (e.g. a filtered header
 * "5 orders · 5 paid · ৳15,000" next to "Tickabo Test Organizer: 14 orders · 7 paid · ৳15,002").
 *
 * The fix adds `organizer_breakdown` — the same per-organizer numbers over the exact filtered query —
 * and the page displays that. `organizer_totals` is unchanged: it still feeds the organizer dropdown,
 * so under an organizer filter it still covers every organizer. Every number comes from real rows
 * built in the test; no demo data.
 */
class BriefGItem5OrdersFilteredBreakdownTest extends TestCase
{
    use BuildsTickabo;
    use RefreshDatabase;

    public function test_breakdown_follows_event_date_and_organizer_filters(): void
    {
        $alpha = $this->organizer('Alpha');
        [$eventA1, , $typeA1] = $this->publishedEvent($alpha, 100, 250000);
        $this->paidTicket($typeA1); // Alpha / A1: paid 250000, 1 ticket
        $this->order($this->user(Role::CUSTOMER), $typeA1, 2); // Alpha / A1: pending, 2 tickets
        [$eventA2, , $typeA2] = $this->publishedEvent($alpha, 100, 100000);
        $this->paidTicket($typeA2); // Alpha / A2: paid 100000, 1 ticket

        $bravo = $this->organizer('Bravo');
        [, , $typeB] = $this->publishedEvent($bravo, 100, 100000);
        [$ticketB] = $this->paidTicket($typeB); // Bravo: paid 100000, 1 ticket
        $bravoOrder = Order::query()->findOrFail($ticketB->order_id);
        // Bravo's order is three days old, so a "today" date filter must drop it.
        $past = now('UTC')->subDays(3);
        Order::query()->whereKey($bravoOrder->id)->update(['created_at' => $past, 'updated_at' => $past]);

        $super = $this->user(Role::SUPER_ADMIN);
        $get = fn (string $qs) => $this->actingAs($super, 'sanctum')->getJson('/api/admin/orders?per_page=50&'.$qs)->assertOk();

        // Unfiltered: Alpha 3 orders / 2 paid / 350000 / 4 tickets; Bravo 1 / 1 / 100000 / 1.
        $all = $get('');
        $this->assertSame(['orders' => 4, 'orders_paid' => 3, 'gross_minor' => 450000, 'tickets' => 5], $all->json('summary'));
        $this->assertBreakdownMatchesSummary($all);
        $totals = collect($all->json('organizer_breakdown'))->keyBy('organizer.name');
        $this->assertSame(['orders' => 3, 'orders_paid' => 2, 'gross_minor' => 350000, 'tickets' => 4],
            array_intersect_key($totals['Alpha'], array_flip(['orders', 'orders_paid', 'gross_minor', 'tickets'])));
        $this->assertSame(['orders' => 1, 'orders_paid' => 1, 'gross_minor' => 100000, 'tickets' => 1],
            array_intersect_key($totals['Bravo'], array_flip(['orders', 'orders_paid', 'gross_minor', 'tickets'])));

        // Event filter: only that event's orders — the old defect showed 14/7/15002 here.
        $onlyA1 = $get('event_id='.$eventA1->id);
        $this->assertSame(['orders' => 2, 'orders_paid' => 1, 'gross_minor' => 250000, 'tickets' => 3], $onlyA1->json('summary'));
        $this->assertBreakdownMatchesSummary($onlyA1);
        $this->assertSame(['Alpha'], collect($onlyA1->json('organizer_breakdown'))->pluck('organizer.name')->all());

        $onlyA2 = $get('event_id='.$eventA2->id);
        $this->assertSame(['orders' => 1, 'orders_paid' => 1, 'gross_minor' => 100000, 'tickets' => 1], $onlyA2->json('summary'));
        $this->assertBreakdownMatchesSummary($onlyA2);

        // Date filter: today covers Alpha only; three days ago covers Bravo only.
        $today = now('UTC')->format('Y-m-d');
        $todayRes = $get('from='.$today.'&to='.$today);
        $this->assertSame(['orders' => 3, 'orders_paid' => 2, 'gross_minor' => 350000, 'tickets' => 4], $todayRes->json('summary'));
        $this->assertBreakdownMatchesSummary($todayRes);
        $this->assertSame(['Alpha'], collect($todayRes->json('organizer_breakdown'))->pluck('organizer.name')->all());

        $pastDay = $past->format('Y-m-d');
        $pastRes = $get('from='.$pastDay.'&to='.$pastDay);
        $this->assertSame(['orders' => 1, 'orders_paid' => 1, 'gross_minor' => 100000, 'tickets' => 1], $pastRes->json('summary'));
        $this->assertBreakdownMatchesSummary($pastRes);
        $this->assertSame(['Bravo'], collect($pastRes->json('organizer_breakdown'))->pluck('organizer.name')->all());

        // Organizer filter: the breakdown narrows to that organizer and matches the summary,
        // while organizer_totals (the dropdown source) still covers every organizer.
        $onlyAlpha = $get('organizer_id='.$alpha->id);
        $this->assertSame(['orders' => 3, 'orders_paid' => 2, 'gross_minor' => 350000, 'tickets' => 4], $onlyAlpha->json('summary'));
        $this->assertBreakdownMatchesSummary($onlyAlpha);
        $this->assertSame(['Alpha'], collect($onlyAlpha->json('organizer_breakdown'))->pluck('organizer.name')->all());
        $this->assertCount(2, $onlyAlpha->json('organizer_totals'));

        // Status filter and code search: the breakdown follows those too.
        $paid = $get('status=paid');
        $this->assertSame(['orders' => 3, 'orders_paid' => 3, 'gross_minor' => 450000, 'tickets' => 3], $paid->json('summary'));
        $this->assertBreakdownMatchesSummary($paid);
        $paidTotals = collect($paid->json('organizer_breakdown'))->keyBy('organizer.name');
        $this->assertSame(2, $paidTotals['Alpha']['orders']);

        $byCode = $get('q='.$bravoOrder->public_code);
        $this->assertSame(1, $byCode->json('meta.total'));
        $this->assertSame(['orders' => 1, 'orders_paid' => 1, 'gross_minor' => 100000, 'tickets' => 1], $byCode->json('summary'));
        $this->assertBreakdownMatchesSummary($byCode);
        $this->assertSame(['Bravo'], collect($byCode->json('organizer_breakdown'))->pluck('organizer.name')->all());

        // A filter matching nothing: empty breakdown, zero summary — no contradiction possible.
        $none = $get('from=2999-01-01');
        $this->assertSame(['orders' => 0, 'orders_paid' => 0, 'gross_minor' => 0, 'tickets' => 0], $none->json('summary'));
        $this->assertSame([], $none->json('organizer_breakdown'));
    }

    /** The breakdown rows must sum to the header summary — that is the whole defect. */
    private function assertBreakdownMatchesSummary(TestResponse $res): void
    {
        $summary = $res->json('summary');
        $summed = ['orders' => 0, 'orders_paid' => 0, 'gross_minor' => 0, 'tickets' => 0];
        foreach ($res->json('organizer_breakdown') as $row) {
            foreach ($summed as $key => $value) {
                $summed[$key] += (int) $row[$key];
            }
        }
        $this->assertSame($summary, $summed, 'organizer_breakdown must sum to summary');
    }
}
