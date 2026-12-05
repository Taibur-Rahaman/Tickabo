<?php

namespace Tests\Feature\Dashboard;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\Role;
use App\Modules\Orders\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsTickabo;
use Tests\TestCase;

/**
 * Phase 4 wholesale admin panel (Brief B §3A): the platform-wide read lists the new admin console needs —
 * GET /api/admin/orders, /events, /organizers, /scans — and the orders + revenue KPI on /api/admin/stats.
 * Real rows only; grant-checked server-side (the console is never the only guard).
 */
class AdminSalesApiTest extends TestCase
{
    use BuildsTickabo;
    use RefreshDatabase;

    public function test_super_admin_lists_every_order_with_ticket_counts_and_searches_by_order_or_ticket_code(): void
    {
        [$event, , $type] = $this->publishedEvent($this->organizer('Dhaka Live'), 100, 250000);
        [$t1] = $this->paidTicket($type);
        $this->paidTicket($type);
        $pending = $this->order($this->user(Role::CUSTOMER), $type, 2);
        $super = $this->user(Role::SUPER_ADMIN);

        $all = $this->actingAs($super, 'sanctum')->getJson('/api/admin/orders?per_page=50')->assertOk();
        $this->assertSame(3, $all->json('meta.total'));
        $this->assertSame($event->public_code, $all->json('data.0.event.code'));
        $byCode = collect($all->json('data'))->keyBy('code');
        $this->assertSame(2, $byCode[$pending->public_code]['tickets']);
        $this->assertSame('pending_payment', $byCode[$pending->public_code]['status']);
        $this->assertStringNotContainsString('credential', $all->getContent());

        $this->actingAs($super, 'sanctum')->getJson('/api/admin/orders?status=paid')->assertOk()->assertJsonPath('meta.total', 2);
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/orders?q='.$pending->public_code)->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.code', $pending->public_code);
        $orderOfTicket = Order::query()->findOrFail($t1->order_id)->public_code;
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/orders?q='.strtolower($t1->public_code))->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.code', $orderOfTicket);
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/orders?q=OR-ZZZZZZZZZZ')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_stats_carry_paid_orders_and_gross_revenue_for_platform_wide_order_grants_only(): void
    {
        [, , $type] = $this->publishedEvent(null, 100, 250000);
        $this->paidTicket($type);
        $this->paidTicket($type);
        $this->order($this->user(Role::CUSTOMER), $type, 1); // unpaid: counts nowhere

        $this->actingAs($this->user(Role::SUPER_ADMIN), 'sanctum')->getJson('/api/admin/stats')->assertOk()
            ->assertJsonPath('data.orders_paid', 2)
            ->assertJsonPath('data.gross_revenue_minor', 500000)
            ->assertJsonPath('data.tickets_sold', 2);

        // An admin with only the approval grant sees no money figure at all (null, the card hides).
        $this->actingAs($this->user(Role::ADMIN, null, ['events.approval']), 'sanctum')->getJson('/api/admin/stats')->assertOk()
            ->assertJsonPath('data.orders_paid', null)->assertJsonPath('data.gross_revenue_minor', null);
        $this->actingAs($this->user(Role::ADMIN, null, ['orders.view']), 'sanctum')->getJson('/api/admin/stats')->assertOk()
            ->assertJsonPath('data.gross_revenue_minor', 500000);
    }

    public function test_events_list_includes_cancelled_events_with_organizer_and_sales(): void
    {
        $org = $this->organizer('Dhaka Live');
        [$live, , $type] = $this->publishedEvent($org);
        $this->paidTicket($type);
        $gone = Event::create(['organizer_id' => $org->id, 'title' => 'Called Off', 'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHour(), 'status' => Event::STATUS_CANCELLED]);
        $super = $this->user(Role::SUPER_ADMIN);

        $res = $this->actingAs($super, 'sanctum')->getJson('/api/admin/events')->assertOk();
        $this->assertSame(2, $res->json('meta.total'));
        $this->assertSame(1, $res->json('meta.published_now'));
        $rows = collect($res->json('data'))->keyBy('code');
        $this->assertSame('cancelled', $rows[$gone->public_code]['status']);
        $this->assertSame('Dhaka Live', $rows[$live->public_code]['organizer']['name']);
        $this->assertSame(1, $rows[$live->public_code]['sold']);
        $this->assertSame(100, $rows[$live->public_code]['capacity']);

        $this->actingAs($super, 'sanctum')->getJson('/api/admin/events?status=cancelled')->assertOk()->assertJsonPath('meta.total', 1);
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/events?q=called')->assertOk()->assertJsonPath('data.0.code', $gone->public_code);
        // The old homepage source still excludes cancelled events; the console says which source it used.
        $this->assertStringContainsString('cancelled included', $res->json('meta.source'));
    }

    public function test_organizers_list_counts_events_paid_orders_and_gross(): void
    {
        $a = $this->organizer('Alpha');
        [, , $type] = $this->publishedEvent($a, 100, 250000);
        $this->paidTicket($type);
        $this->organizer('Bravo');

        $res = $this->actingAs($this->user(Role::SUPER_ADMIN), 'sanctum')->getJson('/api/admin/organizers')->assertOk();
        $rows = collect($res->json('data'))->keyBy('name');
        $this->assertSame(2, $res->json('meta.total'));
        $this->assertSame(['events' => 1, 'orders_paid' => 1, 'gross_minor' => 250000],
            array_intersect_key($rows['Alpha'], array_flip(['events', 'orders_paid', 'gross_minor'])));
        $this->assertSame(0, $rows['Bravo']['gross_minor']);
    }

    public function test_scans_list_shows_admissions_and_blocked_repeats_never_credentials(): void
    {
        $org = $this->organizer();
        [$event, $gate, $type] = $this->publishedEvent($org);
        [$ticket, $cred] = $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device(Device::STATUS_APPROVED, $org->id);
        $this->assign($staff, $event, $gate, $dev['device']);
        $this->scan($staff, $dev, $event, $gate, $cred)->assertOk();
        $this->scan($staff, $dev, $event, $gate, $cred);

        $res = $this->actingAs($this->user(Role::SUPER_ADMIN), 'sanctum')->getJson('/api/admin/scans')->assertOk();
        $this->assertCount(2, $res->json('data'));
        $this->assertSame([1, 1], [collect($res->json('data'))->where('result', 'valid')->count(), collect($res->json('data'))->where('result', 'already_used')->count()]);
        $this->assertSame($ticket->public_code, $res->json('data.0.ticket'));
        $this->assertStringNotContainsString($cred, $res->getContent());
    }

    public function test_everyone_without_the_platform_grant_gets_403_and_an_audit_row(): void
    {
        $org = $this->organizer();
        $cases = [
            'plain admin' => $this->user(Role::ADMIN),
            'organizer' => $this->user(Role::ORGANIZER, $org->id),
            'unscoped organizer' => $this->user(Role::ORGANIZER),
            'customer' => $this->user(Role::CUSTOMER),
            'staff' => $this->user(Role::STAFF),
        ];
        foreach ($cases as $who => $user) {
            foreach (['/api/admin/orders', '/api/admin/events', '/api/admin/organizers', '/api/admin/scans'] as $url) {
                $this->actingAs($user, 'sanctum')->getJson($url)->assertForbidden();
            }
            $this->assertSame(4, AuditLog::query()->where('actor_user_id', $user->id)->where('action', 'admin.access_denied')->count(), $who);
        }
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/admin/orders')->assertUnauthorized();
        // Grants open exactly their own list.
        $granted = $this->user(Role::ADMIN, null, ['orders.view']);
        $this->actingAs($granted, 'sanctum')->getJson('/api/admin/orders')->assertOk();
        $this->actingAs($granted, 'sanctum')->getJson('/api/admin/organizers')->assertForbidden();
    }
}
