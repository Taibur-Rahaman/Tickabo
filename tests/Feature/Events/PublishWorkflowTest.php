<?php

namespace Tests\Feature\Events;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventApprovalRequest;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * MISMATCH-047 (CRITICAL): the event publish workflow end to end, on the existing APIs.
 *
 * Creating an event files its approval request automatically; the admin queue shows it;
 * the organizer can publish only after approval; a published event appears on the public
 * home page and an unapproved one never does; the organizer event list carries the
 * approval state each card acts on. No new endpoint is added by this patch.
 */
class PublishWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function guest(): static
    {
        $this->app['auth']->forgetGuards();

        return $this;
    }

    /** @return array{0: User, 1: Event} a draft event created through the API (auto-filed) */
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

    /** A free sellable type, so publish never trips the paid-gateway check (Task 27). */
    private function addFreeType(User $owner, Event $event): void
    {
        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/ticket-types", [
            'name' => 'General', 'price_minor' => 0, 'total_quantity' => 10,
            'sale_starts_at' => now()->subDay()->toIso8601String(), 'sale_ends_at' => now()->addDays(29)->toIso8601String(),
        ])->assertCreated();
    }

    public function test_creating_an_event_files_its_approval_request_automatically(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);
        $this->actingAs($super, 'sanctum')
            ->putJson('/api/admin/platform-settings', ['event_opening_fee_bdt' => 2500])->assertOk();

        $org = $this->organizer();
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $created = $this->actingAs($owner, 'sanctum')->postJson('/api/organizer/events', [
            'organizer_id' => $org->id, 'title' => 'Auto Filed Gig', 'venue' => 'ICCB',
            'starts_at' => now()->addDays(30)->toIso8601String(), 'ends_at' => now()->addDays(30)->addHours(4)->toIso8601String(),
        ])->assertCreated()->json('data');

        // The create response itself carries the filed request, so the dashboard card can act on it.
        $this->assertSame('pending', $created['approval_request']['status']);

        $event = Event::findOrFail($created['id']);
        $this->assertDatabaseHas('event_approval_requests', [
            'event_id' => $event->id, 'organizer_id' => $org->id, 'status' => 'pending', 'fee_amount_bdt' => 2500,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'event.approval.requested', 'actor_user_id' => $owner->id,
            'resource_type' => 'event', 'resource_id' => $event->id, 'result' => 'success',
        ]);

        // The admin queue shows it, pending first.
        $queue = $this->actingAs($super, 'sanctum')
            ->getJson('/api/admin/event-approval-requests')->assertOk()->json('data');
        $this->assertContains($event->id, array_column(array_column($queue, 'event'), 'id'));
        $this->assertSame('Auto Filed Gig', collect($queue)->firstWhere('event.id', $event->id)['event']['title']);

        // The organizer list carries the same state on every event.
        $listed = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/organizer/events')->assertOk()->json('data');
        $this->assertSame('pending', collect($listed)->firstWhere('id', $event->id)['approval_request']['status']);
    }

    public function test_admin_created_event_files_no_request(): void
    {
        $admin = $this->user(Role::SUPER_ADMIN);
        $org = $this->organizer();
        $created = $this->actingAs($admin, 'sanctum')->postJson('/api/organizer/events', [
            'organizer_id' => $org->id, 'title' => 'Admin Gig', 'venue' => 'ICCB',
            'starts_at' => now()->addDays(30)->toIso8601String(), 'ends_at' => now()->addDays(30)->addHours(4)->toIso8601String(),
        ])->assertCreated()->json('data');

        $this->assertNull($created['approval_request']);
        $this->assertDatabaseMissing('event_approval_requests', ['event_id' => $created['id']]);
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/organizer/events/{$created['id']}/approval-request")
            ->assertOk()->assertJsonPath('data', null);
    }

    public function test_manual_request_while_one_is_open_is_409_and_re_request_after_rejection_is_201(): void
    {
        [$owner, $event] = $this->draftEvent();
        $super = $this->user(Role::SUPER_ADMIN);

        // The auto-filed request is already open.
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/approval-request")->assertStatus(409);

        $id = $this->actingAs($owner, 'sanctum')
            ->getJson("/api/organizer/events/{$event->id}/approval-request")->assertOk()->json('data.id');
        $this->actingAs($super, 'sanctum')
            ->postJson("/api/admin/event-approval-requests/{$id}/reject", ['reason' => 'Venue not verified'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');

        // After a rejection the organizer files again by hand.
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/approval-request")
            ->assertCreated()->assertJsonPath('data.status', 'pending');
        $this->assertSame(2, EventApprovalRequest::query()->where('event_id', $event->id)->count());
    }

    public function test_publish_is_blocked_until_approval_then_the_event_appears_on_the_homepage(): void
    {
        [$owner, $event] = $this->draftEvent();
        $this->addFreeType($owner, $event);
        $this->bindGates($owner, $event); // OD-049: bound first, so the refusal below is the approval error

        // Unapproved: publish is refused and the event is invisible to the public.
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/publish")
            ->assertStatus(422)->assertJsonValidationErrors('event');
        $this->assertSame(Event::STATUS_DRAFT, $event->fresh()->status);
        $this->guest()->getJson('/api/events/'.$event->public_code)->assertNotFound();
        $this->assertNotContains(
            $event->public_code,
            array_column($this->guest()->getJson('/api/events')->assertOk()->json('data'), 'public_code')
        );

        // Approved: publish works and the event appears in the public list + page.
        $this->requestAndApprove($owner, $event);
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/publish")
            ->assertOk()->assertJsonPath('data.status', 'published');
        $this->assertContains(
            $event->public_code,
            array_column($this->guest()->getJson('/api/events')->assertOk()->json('data'), 'public_code')
        );
        $this->guest()->getJson('/api/events/'.$event->public_code)->assertOk()
            ->assertJsonPath('data.public_code', $event->public_code);

        // The organizer list now carries the approved request + published status together.
        $listed = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/organizer/events')->assertOk()->json('data');
        $row = collect($listed)->firstWhere('id', $event->id);
        $this->assertSame('published', $row['status']);
        $this->assertSame('approved', $row['approval_request']['status']);
    }

    public function test_unpublish_removes_the_event_from_the_homepage(): void
    {
        [$owner, $event] = $this->draftEvent();
        $this->addFreeType($owner, $event);
        $this->requestAndApprove($owner, $event);
        $this->bindGates($owner, $event); // OD-049
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/publish")->assertOk();

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/unpublish")
            ->assertOk()->assertJsonPath('data.status', 'draft');
        $this->assertNotContains(
            $event->public_code,
            array_column($this->guest()->getJson('/api/events')->assertOk()->json('data'), 'public_code')
        );
        $this->guest()->getJson('/api/events/'.$event->public_code)->assertNotFound();
    }
}
