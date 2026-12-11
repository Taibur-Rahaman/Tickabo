<?php

namespace Tests\Feature\Admin;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\UserRoleAssignment;
use App\Modules\Orders\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Phase 4 slice 1 — GET /api/admin/stats behind the dashboard's "At a glance" cards.
 * Real counts only, each metric gated on its own grant: a metric the caller may not
 * see comes back null, and a caller with none of the four grants gets 403. No orders
 * or revenue figure exists here (D-A16: no admin orders endpoint), so none is returned.
 */
class AdminStatsTest extends TestCase
{
    use RefreshDatabase;

    private function draftEvent(): array
    {
        $org = $this->organizer();
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $id = $this->actingAs($owner, 'sanctum')->postJson('/api/organizer/events', [
            'organizer_id' => $org->id, 'title' => 'Dhaka Jazz Night', 'venue' => 'ICCB',
            'starts_at' => now()->addDays(30)->toIso8601String(), 'ends_at' => now()->addDays(30)->addHours(4)->toIso8601String(),
        ])->assertCreated()->json('data.id');

        return [$owner, Event::findOrFail($id)];
    }

    public function test_super_admin_sees_all_four_real_counts(): void
    {
        Storage::fake('local');
        [, $event] = $this->draftEvent(); // files its own pending approval request
        $this->user(Role::ORGANIZER); // a second organizer-role account
        $applicant = $this->user(Role::CUSTOMER);
        $this->actingAs($applicant, 'sanctum')->postJson('/api/organizer-applications', [
            'document_type' => 'nid',
            'document' => UploadedFile::fake()->createWithContent('nid.pdf', "%PDF-1.4\n%fake id proof\n"),
        ])->assertCreated();

        $super = $this->user(Role::SUPER_ADMIN);
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/stats')->assertOk()
            ->assertJsonPath('data.events', 1)
            // Brief G item 23 (§N3): the KPI counts organizer accounts (rows of the organizers
            // table) — one here (draftEvent's organizer). The second organizer-role account has
            // no organizer row, so it is not counted.
            ->assertJsonPath('data.organizers', 1)
            ->assertJsonPath('data.pending_event_approvals', 1)
            ->assertJsonPath('data.pending_organizer_applications', 1);
    }

    /**
     * Brief G item 23 (§N3): the dashboard organizers KPI must count the same set the All
     * Organizers table lists. The old definition (distinct users with an active organizer
     * role) undercounted it: a row with no assignment, a row whose assignment was revoked,
     * and two assignments held by one user all diverge from the table's row count.
     */
    public function test_organizers_kpi_counts_the_same_rows_the_organizers_table_lists(): void
    {
        $orgA = $this->organizer('Alpha Org');
        $this->user(Role::ORGANIZER, $orgA->id);
        $this->user(Role::ORGANIZER, $orgA->id); // second user, same organizer row
        $this->organizer('Beta Org'); // no role assignment at all
        $orgC = $this->organizer('Gamma Org');
        $ownerC = $this->user(Role::ORGANIZER, $orgC->id);
        // Revoking the role leaves the organizer row listed (the old KPI dropped it).
        UserRoleAssignment::query()->where('user_id', $ownerC->id)->update(['revoked_at' => now()]);

        $super = $this->user(Role::SUPER_ADMIN);
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/stats')->assertOk()
            ->assertJsonPath('data.organizers', 3);
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/organizers')->assertOk()
            ->assertJsonPath('meta.total', 3);
    }

    public function test_cancelled_events_are_not_counted(): void
    {
        [, $event] = $this->draftEvent();
        Event::query()->whereKey($event->id)->update(['status' => Event::STATUS_CANCELLED]);

        $super = $this->user(Role::SUPER_ADMIN);
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/stats')->assertOk()
            ->assertJsonPath('data.events', 0);
    }

    /**
     * Brief G item 24 (§N defect 4): the dashboard "Total orders" KPI must be the
     * ALL-orders total — the same definition as the Orders page header
     * (GET /api/admin/orders `summary.orders`) — not the paid-only count. With 2 paid,
     * 1 expired and 1 failed order, the KPI reads 4 while orders_paid reads 2, and both
     * numbers equal the Orders page summary taken at the same instant.
     */
    public function test_total_orders_kpi_counts_all_orders_like_the_orders_page(): void
    {
        $org = $this->organizer('Dhaka Live');
        [, , $type] = $this->publishedEvent($org, 100, 50000);
        $this->paidTicket($type);
        $this->paidTicket($type);
        $customer = $this->user(Role::CUSTOMER);
        $expired = $this->order($customer, $type);
        $expired->forceFill(['status' => Order::STATUS_EXPIRED])->save();
        $failed = $this->order($customer, $type);
        $failed->forceFill(['status' => Order::STATUS_PAYMENT_FAILED])->save();

        $super = $this->user(Role::SUPER_ADMIN);
        $stats = $this->actingAs($super, 'sanctum')->getJson('/api/admin/stats')->assertOk()->json('data');
        $summary = $this->actingAs($super, 'sanctum')->getJson('/api/admin/orders')->assertOk()->json('summary');

        $this->assertSame(4, $stats['orders_total']);
        $this->assertSame(2, $stats['orders_paid']);
        $this->assertSame(100000, $stats['gross_revenue_minor']);
        $this->assertSame(4, $summary['orders']);
        $this->assertSame(2, $summary['orders_paid']);
        $this->assertSame($summary['orders'], $stats['orders_total'], 'KPI total equals the Orders page total');
        $this->assertSame($summary['orders_paid'], $stats['orders_paid']);
    }

    public function test_admin_with_only_the_approval_grant_sees_only_that_metric(): void
    {
        $this->draftEvent();
        $admin = $this->user(Role::ADMIN, null, ['events.approval']);

        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/stats')->assertOk()
            ->assertJsonPath('data.events', null)
            ->assertJsonPath('data.organizers', null)
            ->assertJsonPath('data.pending_event_approvals', 1)
            ->assertJsonPath('data.pending_organizer_applications', null);
    }

    public function test_admin_with_no_grant_and_non_admins_get_403(): void
    {
        $this->actingAs($this->user(Role::ADMIN), 'sanctum')->getJson('/api/admin/stats')->assertForbidden();
        $this->actingAs($this->user(Role::ORGANIZER), 'sanctum')->getJson('/api/admin/stats')->assertForbidden();
        $this->actingAs($this->user(Role::CUSTOMER), 'sanctum')->getJson('/api/admin/stats')->assertForbidden();
    }
}
