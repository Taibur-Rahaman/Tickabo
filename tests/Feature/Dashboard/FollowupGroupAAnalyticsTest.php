<?php

namespace Tests\Feature\Dashboard;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\BuildsTickabo;
use Tests\TestCase;

/**
 * Brief E follow-up items 1-4 (group A): admin Orders filtered by organizer with per-organizer totals,
 * Analytics event view + organizer view, and the activity log without sign-in/sign-out noise.
 * Every number comes from real rows built in the test; no demo data.
 */
class FollowupGroupAAnalyticsTest extends TestCase
{
    use BuildsTickabo;
    use RefreshDatabase;

    public function test_admin_orders_filter_by_organizer_and_show_per_organizer_totals(): void
    {
        $alpha = $this->organizer('Alpha');
        [$eventA, , $typeA] = $this->publishedEvent($alpha, 100, 250000);
        $this->paidTicket($typeA);
        $this->order($this->user(Role::CUSTOMER), $typeA, 2); // pending, 2 tickets

        $bravo = $this->organizer('Bravo');
        [, , $typeB] = $this->publishedEvent($bravo, 100, 100000);
        $this->paidTicket($typeB);

        $super = $this->user(Role::SUPER_ADMIN);

        $all = $this->actingAs($super, 'sanctum')->getJson('/api/admin/orders?per_page=50')->assertOk();
        $this->assertSame(3, $all->json('meta.total'));
        $this->assertEqualsCanonicalizing(['Alpha', 'Alpha', 'Bravo'], collect($all->json('data'))->pluck('organizer.name')->all());
        $pendingRow = collect($all->json('data'))->first(fn ($o) => $o['status'] === 'pending_payment');
        $this->assertSame('Alpha', $pendingRow['organizer']['name']);
        $this->assertSame($eventA->public_code, $pendingRow['event']['code']);

        $totals = collect($all->json('organizer_totals'))->keyBy('organizer.name');
        $this->assertSame(['orders' => 2, 'orders_paid' => 1, 'gross_minor' => 250000, 'tickets' => 3],
            array_intersect_key($totals['Alpha'], array_flip(['orders', 'orders_paid', 'gross_minor', 'tickets'])));
        $this->assertSame(['orders' => 1, 'orders_paid' => 1, 'gross_minor' => 100000, 'tickets' => 1],
            array_intersect_key($totals['Bravo'], array_flip(['orders', 'orders_paid', 'gross_minor', 'tickets'])));

        // Filtered to Alpha: only Alpha's orders, but the totals still cover every organizer.
        $onlyA = $this->actingAs($super, 'sanctum')->getJson('/api/admin/orders?organizer_id='.$alpha->id)->assertOk();
        $this->assertSame(2, $onlyA->json('meta.total'));
        $this->assertTrue(collect($onlyA->json('data'))->every(fn ($o) => $o['organizer']['id'] === $alpha->id));
        $this->assertCount(2, $onlyA->json('organizer_totals'));

        $onlyB = $this->actingAs($super, 'sanctum')->getJson('/api/admin/orders?organizer_id='.$bravo->id)->assertOk();
        $this->assertSame(1, $onlyB->json('meta.total'));

        // The totals follow the other filters: paid-only totals drop Alpha's pending order.
        $paid = $this->actingAs($super, 'sanctum')->getJson('/api/admin/orders?status=paid')->assertOk();
        $paidTotals = collect($paid->json('organizer_totals'))->keyBy('organizer.name');
        $this->assertSame(1, $paidTotals['Alpha']['orders']);

        $this->actingAs($super, 'sanctum')->getJson('/api/admin/orders?organizer_id='.(string) Str::uuid())->assertUnprocessable();
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/orders?organizer_id=not-a-uuid')->assertUnprocessable();
    }

    public function test_analytics_event_view_has_real_sales_revenue_check_ins_and_gate_usage(): void
    {
        $org = $this->organizer('Alpha');
        [$event, $gate, $type] = $this->publishedEvent($org, 100, 250000);
        $this->paidTicket($type);
        [, $cred2] = $this->paidTicket($type);
        $this->order($this->user(Role::CUSTOMER), $type, 1); // pending: adds nothing to revenue or tickets sold

        $staff = $this->user(Role::STAFF);
        $dev = $this->device(Device::STATUS_APPROVED, $org->id);
        $this->assign($staff, $event, $gate, $dev['device']);
        $this->scan($staff, $dev, $event, $gate, $cred2)->assertOk();
        $this->scan($staff, $dev, $event, $gate, $cred2); // repeat: blocked, still a scan, not a second check-in

        [, , $typeB] = $this->publishedEvent($this->organizer('Bravo'), 100, 100000); // no sales at all

        $super = $this->user(Role::SUPER_ADMIN);
        $res = $this->actingAs($super, 'sanctum')->getJson('/api/admin/analytics?view=event&per_page=50')->assertOk();
        $this->assertSame('event', $res->json('view'));
        $rows = collect($res->json('data'))->keyBy('event.code');

        $a = $rows[$event->public_code];
        $this->assertSame(2, $a['tickets_sold']);
        $this->assertSame(500000, $a['revenue_minor']);
        $this->assertSame(2, $a['orders_paid']);
        $this->assertSame(1, $a['check_ins'], 'one ticket admitted; the repeat scan is not a second check-in');
        $this->assertSame([['id' => $gate->id, 'name' => 'Gate A', 'scans' => 2, 'admissions' => 1]], $a['gates']);
        $this->assertSame('Alpha', $a['organizer']['name']);

        $b = $rows->first(fn ($r) => $r['organizer']['name'] === 'Bravo');
        $this->assertSame(0, $b['tickets_sold']);
        $this->assertSame(0, $b['revenue_minor']);
        $this->assertSame(0, $b['check_ins']);
        $this->assertSame([], $b['gates']);
    }

    public function test_analytics_organizer_view_aggregates_events_sales_and_check_ins(): void
    {
        $alpha = $this->organizer('Alpha');
        [$event, $gate, $type] = $this->publishedEvent($alpha, 100, 250000);
        [, $cred] = $this->paidTicket($type);
        $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device(Device::STATUS_APPROVED, $alpha->id);
        $this->assign($staff, $event, $gate, $dev['device']);
        $this->scan($staff, $dev, $event, $gate, $cred)->assertOk();

        $this->publishedEvent($alpha, 50, 100000); // second Alpha event, no sales
        $this->organizer('Bravo'); // no events at all

        $super = $this->user(Role::SUPER_ADMIN);
        $res = $this->actingAs($super, 'sanctum')->getJson('/api/admin/analytics?view=organizer&per_page=50')->assertOk();
        $this->assertSame('organizer', $res->json('view'));
        $rows = collect($res->json('data'))->keyBy('organizer.name');

        $this->assertSame(['events' => 2, 'orders_paid' => 2, 'revenue_minor' => 500000, 'tickets_sold' => 2, 'check_ins' => 1],
            array_intersect_key($rows['Alpha'], array_flip(['events', 'orders_paid', 'revenue_minor', 'tickets_sold', 'check_ins'])));
        $this->assertSame(['events' => 0, 'orders_paid' => 0, 'revenue_minor' => 0, 'tickets_sold' => 0, 'check_ins' => 0],
            array_intersect_key($rows['Bravo'], array_flip(['events', 'orders_paid', 'revenue_minor', 'tickets_sold', 'check_ins'])));

        // Default view is the event view; an unknown view is rejected.
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/analytics')->assertOk()->assertJsonPath('view', 'event');
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/analytics?view=everything')->assertUnprocessable();
    }

    public function test_analytics_is_admin_only(): void
    {
        $org = $this->organizer('Alpha');
        $this->actingAs($this->user(Role::ORGANIZER, $org->id), 'sanctum')->getJson('/api/admin/analytics')->assertForbidden();
        $this->actingAs($this->user(Role::ADMIN), 'sanctum')->getJson('/api/admin/analytics')->assertForbidden();
        // actingAs() persists across requests in one test: drop it first, or this "guest"
        // request is still the plain admin above (and 403 is the right answer for them).
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/admin/analytics')->assertUnauthorized();
    }

    public function test_successful_sign_in_and_sign_out_leave_no_activity_rows_but_failed_sign_in_stays(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);
        $token = $this->postJson('/api/auth/login', ['email' => $super->email, 'password' => 'password'])->assertOk()->json('token');
        $this->withToken($token)->postJson('/api/auth/logout')->assertOk();
        $token2 = $this->postJson('/api/auth/login', ['email' => $super->email, 'password' => 'password'])->assertOk()->json('token');
        $this->withToken($token2)->postJson('/api/auth/logout/all')->assertOk()->assertJsonPath('tokens_revoked', 1);

        $this->assertSame(0, AuditLog::query()->where('action', 'auth.login')->where('result', 'success')->count());
        $this->assertSame(0, AuditLog::query()->whereIn('action', ['auth.logout', 'auth.logout_all'])->count());

        // A failed sign-in is a failed access attempt: still recorded, and still visible in admin activity.
        $this->postJson('/api/auth/login', ['email' => $super->email, 'password' => 'wrong-password'])->assertUnauthorized();
        $this->assertSame(1, AuditLog::query()->where('action', 'auth.login')->where('result', 'failure')->count());

        $rows = $this->actingAs($super, 'sanctum')->getJson('/api/admin/activity?per_page=100')->assertOk()->json('data');
        $actions = collect($rows)->pluck('action');
        $this->assertTrue($actions->contains('auth.login'));
        $this->assertTrue(collect($rows)->where('action', 'auth.login')->every(fn ($r) => $r['result'] === 'failure'));
        $this->assertFalse($actions->contains('auth.logout'));
        $this->assertFalse($actions->contains('auth.logout_all'));

        // Rows written before the change (old noise) are hidden from the listing too.
        AuditLog::create(['action' => 'auth.login', 'result' => 'success', 'actor_user_id' => $super->id, 'resource_type' => 'user', 'resource_id' => $super->id]);
        AuditLog::create(['action' => 'auth.logout', 'result' => 'success', 'actor_user_id' => $super->id, 'resource_type' => 'user', 'resource_id' => $super->id]);
        $again = $this->actingAs($super, 'sanctum')->getJson('/api/admin/activity?per_page=100')->assertOk()->json('data');
        $againActions = collect($again)->pluck('action');
        $this->assertFalse($againActions->contains('auth.logout'));
        $this->assertTrue(collect($again)->where('action', 'auth.login')->every(fn ($r) => $r['result'] === 'failure'));
    }
}
