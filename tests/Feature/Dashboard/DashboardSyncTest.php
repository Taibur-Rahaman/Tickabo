<?php

namespace Tests\Feature\Dashboard;

use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsTickabo;
use Tests\TestCase;

/**
 * Phase 4 (Brief B §3C, acceptance 3 + 4): admin console and organizer dashboard read the SAME records through the same
 * read model. After a change on either side, both sides show the new state on their next read — proven per shared
 * record type here (orders/revenue, scans, events, staff connect requests); approvals, payouts and refunds are also
 * covered by AdminOrganizerSyncTest.
 */
class DashboardSyncTest extends TestCase
{
    use BuildsTickabo;
    use RefreshDatabase;

    private User $super;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->super = $this->user(Role::SUPER_ADMIN);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    public function test_a_sale_and_its_refund_show_the_same_in_both_dashboards(): void
    {
        $org = $this->organizer('Dhaka Live');
        $this->owner = $this->user(Role::ORGANIZER, $org->id);
        [, , $type] = $this->publishedEvent($org, 100, 250000);
        [$ticket] = $this->paidTicket($type);
        $this->paidTicket($type);
        $code = Order::query()->findOrFail($ticket->order_id)->public_code;

        $admin = $this->as($this->super)->getJson('/api/admin/stats')->assertOk()->json('data');
        $mine = $this->as($this->owner)->getJson('/api/organizer/stats')->assertOk()->json('data');
        $this->assertSame([2, 500000], [$admin['orders_paid'], $admin['gross_revenue_minor']]);
        $this->assertSame([2, 500000], [$mine['orders_paid'], $mine['revenue_paid_minor']]);
        $this->assertSame(500000, $this->as($this->owner)->getJson('/api/organizer/sales')->assertOk()->json('data.total_minor'));

        // The admin console refunds one order: the organizer's numbers and lists follow on the next read.
        $this->as($this->super)->postJson("/api/admin/orders/{$code}/refund", ['reason' => 'Buyer asked'])->assertOk();
        $mine = $this->as($this->owner)->getJson('/api/organizer/stats')->assertOk()->json('data');
        $this->assertSame([1, 250000], [$mine['orders_paid'], $mine['revenue_paid_minor']]);
        $this->assertSame(250000, $this->as($this->owner)->getJson('/api/organizer/sales')->assertOk()->json('data.total_minor'));
        $organizerRow = collect($this->as($this->owner)->getJson('/api/organizer/orders')->assertOk()->json('data'))->firstWhere('code', $code);
        $adminRow = collect($this->as($this->super)->getJson('/api/admin/orders')->assertOk()->json('data'))->firstWhere('code', $code);
        $this->assertSame('refunded', $organizerRow['status']);
        $this->assertSame($organizerRow, $adminRow, 'one record, presented the same way in both panels');
        $this->assertSame(250000, $this->as($this->super)->getJson('/api/admin/stats')->json('data.gross_revenue_minor'));
    }

    public function test_gate_scans_are_the_same_rows_in_both_dashboards(): void
    {
        $org = $this->organizer();
        $this->owner = $this->user(Role::ORGANIZER, $org->id);
        [$event, $gate, $type] = $this->publishedEvent($org);
        [, $cred] = $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device(Device::STATUS_APPROVED, $org->id);
        $this->assign($staff, $event, $gate, $dev['device']);
        $this->scan($staff, $dev, $event, $gate, $cred)->assertOk();
        $this->scan($staff, $dev, $event, $gate, $cred); // the repeat is blocked (single admission)

        $admin = $this->as($this->super)->getJson('/api/admin/scans')->assertOk()->json('data');
        $mine = $this->as($this->owner)->getJson('/api/organizer/recent-scans')->assertOk()->json('data');
        $this->assertSame($admin, $mine);
        $this->assertSame(1, $this->as($this->owner)->getJson('/api/organizer/stats')->json('data.tickets_admitted'), 'one ticket, admitted once');
    }

    public function test_an_organizer_draft_appears_in_the_admin_events_list_and_its_approval_shows_on_both_sides(): void
    {
        $org = $this->organizer();
        $this->owner = $this->user(Role::ORGANIZER, $org->id);
        $id = $this->as($this->owner)->postJson('/api/organizer/events', [
            'organizer_id' => $org->id, 'title' => 'Winter Jazz', 'venue' => 'ICCB',
            'starts_at' => now()->addDays(20)->toIso8601String(), 'ends_at' => now()->addDays(20)->addHours(3)->toIso8601String(),
        ])->assertCreated()->json('data.id');

        $row = collect($this->as($this->super)->getJson('/api/admin/events')->assertOk()->json('data'))->firstWhere('id', $id);
        $this->assertSame(['draft', 'pending'], [$row['status'], $row['approval_status']]);

        $reqId = $this->as($this->owner)->getJson("/api/organizer/events/{$id}/approval-request")->json('data.id');
        $this->as($this->super)->postJson("/api/admin/event-approval-requests/{$reqId}/approve")->assertOk();
        $row = collect($this->as($this->super)->getJson('/api/admin/events')->json('data'))->firstWhere('id', $id);
        $this->assertSame('approved', $row['approval_status']);
        $this->assertSame('approved', $this->as($this->owner)->getJson("/api/organizer/events/{$id}/approval-request")->json('data.status'));
    }

    public function test_a_staff_connect_request_reaches_the_organizer_inbox_and_the_admin_list_and_one_answer_updates_both(): void
    {
        $org = $this->organizer();
        $this->owner = $this->user(Role::ORGANIZER, $org->id);
        [$event, $gate] = $this->publishedEvent($org);
        $staff = $this->user(Role::STAFF);

        // The staff member opened this event's staff link (Brief H H-D1: an unaddressed request from plain
        // /scanner reaches the inbox the same way; this one names the event).
        $this->as($staff)->postJson('/api/scanner/connect-requests', ['device_name' => 'Gate phone', 'event_id' => $event->id])->assertCreated();
        $inbox = $this->as($this->owner)->getJson('/api/organizer/connect-requests')->assertOk()->json('data');
        $admin = $this->as($this->super)->getJson('/api/admin/staff-connect-requests')->assertOk()->json('data');
        $this->assertCount(1, $inbox);
        $this->assertSame($inbox[0]['id'], $admin[0]['id'], 'the same record on both sides');

        // The organizer answers from the inbox (the per-event approve endpoint the inbox calls).
        $this->as($this->owner)->postJson("/api/organizer/events/{$event->id}/connect-requests/{$inbox[0]['id']}/approve", ['gate_id' => $gate->id])->assertOk();
        $admin = collect($this->as($this->super)->getJson('/api/admin/staff-connect-requests')->json('data'))->firstWhere('id', $inbox[0]['id']);
        $this->assertSame('approved', $admin['status']);
        $this->assertSame($gate->id, $admin['gate']['id']);
        $this->assertSame('approved', $this->as($this->owner)->getJson('/api/organizer/connect-requests')->json('data.0.status'));
    }
}
