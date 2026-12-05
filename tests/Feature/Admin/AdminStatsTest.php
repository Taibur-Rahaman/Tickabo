<?php

namespace Tests\Feature\Admin;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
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
            ->assertJsonPath('data.organizers', 2)
            ->assertJsonPath('data.pending_event_approvals', 1)
            ->assertJsonPath('data.pending_organizer_applications', 1);
    }

    public function test_cancelled_events_are_not_counted(): void
    {
        [, $event] = $this->draftEvent();
        Event::query()->whereKey($event->id)->update(['status' => Event::STATUS_CANCELLED]);

        $super = $this->user(Role::SUPER_ADMIN);
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/stats')->assertOk()
            ->assertJsonPath('data.events', 0);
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
