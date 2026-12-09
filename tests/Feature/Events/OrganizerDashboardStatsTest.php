<?php

namespace Tests\Feature\Events;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 4 first slice: the KPI cards on the organizer dashboard home
 * (GET /organizer) read GET /api/organizer/stats — real counts only, scoped to
 * the signed-in organizer's own events. No demo numbers anywhere: revenue counts
 * PAID orders only, the check-in rate is null while nothing is sold.
 */
class OrganizerDashboardStatsTest extends TestCase
{
    use RefreshDatabase;

    private User $hostA;

    private User $hostB;

    private Event $eventA;

    private Event $eventB;

    private Gate $gateA;

    private TicketType $typeA;

    private TicketType $typeB;

    private string $orgA;

    private string $orgB;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->eventA, $this->gateA, $this->typeA] = $this->publishedEvent($a = $this->organizer('Host A'));
        [$this->eventB, , $this->typeB] = $this->publishedEvent($b = $this->organizer('Host B'));
        [$this->orgA, $this->orgB] = [$a->id, $b->id];
        $this->hostA = $this->user(Role::ORGANIZER, $a->id);
        $this->hostB = $this->user(Role::ORGANIZER, $b->id);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    private function stats(User $u): array
    {
        return $this->as($u)->getJson('/api/organizer/stats')->assertOk()->json('data');
    }

    public function test_guest_gets_401_and_customer_gets_403_with_an_audit_row(): void
    {
        $this->getJson('/api/organizer/stats')->assertUnauthorized();
        $customer = $this->user(Role::CUSTOMER);
        $this->as($customer)->getJson('/api/organizer/stats')->assertForbidden();
        $this->assertSame(1, AuditLog::query()->where('action', 'organizer.access_denied')
            ->where('result', 'denied')->where('actor_user_id', $customer->id)->count());
    }

    public function test_empty_organizer_sees_zeros_and_a_null_check_in_rate(): void
    {
        // A fresh organizer with no events at all: zeros, never invented numbers.
        $fresh = $this->user(Role::ORGANIZER, $this->organizer('Fresh')->id);
        $s = $this->stats($fresh);
        $this->assertSame([
            'events_total' => 0, 'events_published' => 0, 'events_draft' => 0, 'events_upcoming' => 0,
            'orders_total' => 0, 'orders_paid' => 0, 'tickets_sold' => 0, 'revenue_paid_minor' => 0, 'revenue_currency' => 'BDT',
            'tickets_admitted' => 0, 'check_in_rate' => null,
        ], $s);
    }

    public function test_counts_are_scoped_to_the_organizer_and_paid_orders_only(): void
    {
        // A: 1 paid ticket (50000 minor) + 1 pending order (unpaid, reserves only).
        $this->paidTicket($this->typeA);
        $this->order($this->user(Role::CUSTOMER), $this->typeA, 1);
        // B: 1 paid ticket — must never leak into A's numbers.
        $this->paidTicket($this->typeB);
        // A: one more draft (future, not upcoming until published).
        Event::create([
            'organizer_id' => $this->orgA, 'title' => 'Draft Night', 'venue' => 'ICCB', 'timezone' => 'Asia/Dhaka',
            'starts_at' => now()->addDays(20), 'ends_at' => now()->addDays(20)->addHours(3),
            'status' => Event::STATUS_DRAFT,
        ]);

        $s = $this->stats($this->hostA);
        $this->assertSame(2, $s['events_total']);
        $this->assertSame(1, $s['events_published']);
        $this->assertSame(1, $s['events_draft']);
        $this->assertSame(1, $s['events_upcoming']); // the published event starts in 10 days
        $this->assertSame(1, $s['tickets_sold']); // the pending order did not sell
        $this->assertSame(50000, $s['revenue_paid_minor']); // the pending order paid nothing
        $this->assertSame('BDT', $s['revenue_currency']);
        $this->assertSame(0, $s['tickets_admitted']);
        $this->assertEquals(0.0, $s['check_in_rate']); // sold but none admitted yet: the rate is 0, not null

        // B sees only their own event and sale.
        $sb = $this->stats($this->hostB);
        $this->assertSame(1, $sb['events_total']);
        $this->assertSame(1, $sb['tickets_sold']);
        $this->assertSame(50000, $sb['revenue_paid_minor']);
    }

    public function test_check_in_rate_counts_distinct_admitted_tickets_over_sold(): void
    {
        $staff = $this->user(Role::STAFF);
        $device = $this->device(Device::STATUS_APPROVED, $this->orgA);
        $this->assign($staff, $this->eventA, $this->gateA, $device['device']);
        [, $credential] = $this->paidTicket($this->typeA);
        $this->paidTicket($this->typeA); // second sale, never scanned
        $this->scan($staff, $device, $this->eventA, $this->gateA, $credential)->assertOk();
        $this->scan($staff, $device, $this->eventA, $this->gateA, $credential)->assertOk(); // already used: no second admission

        $s = $this->stats($this->hostA);
        $this->assertSame(2, $s['tickets_sold']);
        $this->assertSame(1, $s['tickets_admitted']);
        $this->assertEquals(0.5, $s['check_in_rate']);
    }

    public function test_super_admin_sees_platform_wide_numbers(): void
    {
        $this->paidTicket($this->typeA);
        $this->paidTicket($this->typeB);
        $s = $this->stats($this->user(Role::SUPER_ADMIN));
        $this->assertSame(2, $s['events_total']);
        $this->assertSame(2, $s['tickets_sold']);
        $this->assertSame(100000, $s['revenue_paid_minor']);
    }

    public function test_dashboard_home_carries_the_kpi_tiles_and_fetches_the_stats_endpoint(): void
    {
        $html = $this->as($this->hostA)->get('/organizer')->assertOk()->getContent();
        foreach (['kpiRevenue', 'kpiSold', 'kpiUpcoming', 'kpiCheckin'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $html, "dashboard home is missing the {$id} KPI tile");
        }
        $js = file_get_contents(public_path('organizer-assets/dashboard.js'));
        $this->assertStringContainsString("'/organizer/stats'", $js, 'dashboard.js never reads the stats endpoint');
        $this->assertStringContainsString('loadStats', $js);
    }
}
