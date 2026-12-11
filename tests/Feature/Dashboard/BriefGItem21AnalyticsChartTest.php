<?php

namespace Tests\Feature\Dashboard;

use App\Modules\Identity\Models\Role;
use App\Modules\Orders\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\BuildsTickabo;
use Tests\TestCase;

/**
 * Brief G item 21 (§N1): the admin #analytics page was missing the graph/bar chart and the day-wise
 * view (only By event / By organizer existed). GET /api/admin/sales is the platform-wide daily series
 * behind both: daily gross from PAID orders only, bucketed by paid date in Asia/Dhaka, every day of
 * the window present (0 when nothing sold). Same read model and definitions as GET /api/organizer/sales.
 * Every number comes from real rows built in the test; no demo data.
 */
class BriefGItem21AnalyticsChartTest extends TestCase
{
    use BuildsTickabo;
    use RefreshDatabase;

    public function test_admin_sales_returns_daily_series_from_paid_orders_only(): void
    {
        $org = $this->organizer('Alpha');
        [, , $type] = $this->publishedEvent($org, 100, 250000);
        $this->paidTicket($type);
        $this->paidTicket($type);
        $this->order($this->user(Role::CUSTOMER), $type, 1); // pending: adds nothing

        $super = $this->user(Role::SUPER_ADMIN);
        $res = $this->actingAs($super, 'sanctum')->getJson('/api/admin/sales?days=7')->assertOk();
        $d = $res->json('data');

        $this->assertSame(7, $d['days']);
        $this->assertSame('Asia/Dhaka', $d['time_zone']);
        $this->assertSame('BDT', $d['currency']);
        $this->assertCount(7, $d['series']);
        $this->assertSame(500000, $d['total_minor']);
        // The two paid orders land on one day; the pending order adds nothing anywhere.
        $nonZero = collect($d['series'])->filter(fn ($s) => $s['gross_minor'] > 0)->values()->all();
        $this->assertCount(1, $nonZero);
        $this->assertSame(['gross_minor' => 500000, 'orders' => 2, 'tickets' => 2],
            array_intersect_key($nonZero[0], array_flip(['gross_minor', 'orders', 'tickets'])));
        $this->assertTrue(collect($d['series'])->where('gross_minor', 0)->count() === 6);
        // Every day of the window is present, oldest first, one entry per calendar day.
        $dates = collect($d['series'])->pluck('date')->all();
        $this->assertSame(array_values(array_unique($dates)), $dates);
        $this->assertSame($dates[0], now('Asia/Dhaka')->subDays(6)->format('Y-m-d'));
        $this->assertSame($dates[6], now('Asia/Dhaka')->format('Y-m-d'));
    }

    public function test_admin_sales_groups_by_paid_day_and_event_filter_narrows_the_series(): void
    {
        $org = $this->organizer('Alpha');
        [$eventA, , $typeA] = $this->publishedEvent($org, 100, 250000);
        [$ticket] = $this->paidTicket($typeA);
        // Move this payment three days back: the day-wise view must bucket it on that day, not today.
        Order::query()->whereKey($ticket->order_id)->update(['paid_at' => now()->subDays(3)]);

        [, , $typeB] = $this->publishedEvent($org, 100, 100000);
        $this->paidTicket($typeB);

        $super = $this->user(Role::SUPER_ADMIN);
        $all = $this->actingAs($super, 'sanctum')->getJson('/api/admin/sales?days=7')->assertOk()->json('data');
        $this->assertSame(350000, $all['total_minor']);
        $nonZero = collect($all['series'])->filter(fn ($s) => $s['gross_minor'] > 0)->values()->all();
        $this->assertCount(2, $nonZero);
        $this->assertSame(100000, $nonZero[1]['gross_minor']); // today's payment (event B)
        $this->assertSame(250000, $nonZero[0]['gross_minor']); // the payment moved 3 days back (event A)

        $onlyA = $this->actingAs($super, 'sanctum')->getJson('/api/admin/sales?days=7&event='.$eventA->id)->assertOk()->json('data');
        $this->assertSame($eventA->id, $onlyA['event_id']);
        $this->assertSame(250000, $onlyA['total_minor']);
        $this->assertCount(1, collect($onlyA['series'])->filter(fn ($s) => $s['gross_minor'] > 0)->all());

        $this->actingAs($super, 'sanctum')->getJson('/api/admin/sales?days=7&event='.(string) Str::uuid())->assertUnprocessable();
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/sales?days=0')->assertUnprocessable();
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/sales?days=91')->assertUnprocessable();
    }

    public function test_admin_sales_is_admin_only(): void
    {
        $org = $this->organizer('Alpha');
        $this->actingAs($this->user(Role::ORGANIZER, $org->id), 'sanctum')->getJson('/api/admin/sales')->assertForbidden();
        $this->actingAs($this->user(Role::ADMIN), 'sanctum')->getJson('/api/admin/sales')->assertForbidden();
        // actingAs() persists across requests in one test: drop it first, or this "guest"
        // request is still the plain admin above (and 403 is the right answer for them).
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/admin/sales')->assertUnauthorized();
    }
}
