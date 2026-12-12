<?php

namespace Tests\Feature\Events;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventApprovalRequest;
use App\Modules\Events\Models\PlatformSetting;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 3.1 (OD-037) slice 2: the approval request + admin queue. The organizer requests
 * for their own draft event; the admin records the manual fee payment and approves.
 * Approval is still required when the fee is 0 — only the payment step is skipped.
 */
class EventApprovalRequestTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: Event} a draft event created through the API */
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

    private function requestApproval(User $owner, Event $event): string
    {
        // MISMATCH-047: creating the event already files its approval request, so read
        // the open one back. After a rejection there is no open request, so file again.
        $latest = $this->actingAs($owner, 'sanctum')
            ->getJson("/api/organizer/events/{$event->id}/approval-request")->assertOk()->json('data');
        if (($latest['status'] ?? null) === EventApprovalRequest::STATUS_PENDING) {
            return $latest['id'];
        }

        return $this->actingAs($owner, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/approval-request")
            ->assertCreated()->json('data.id');
    }

    /** A free sellable type, so publish never trips the paid-gateway check (Task 27). */
    private function addFreeType(User $owner, Event $event): void
    {
        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/ticket-types", [
            'name' => 'General', 'price_minor' => 0, 'total_quantity' => 10,
            'sale_starts_at' => now()->subDay()->toIso8601String(), 'sale_ends_at' => now()->addDays(29)->toIso8601String(),
        ])->assertCreated();
    }

    public function test_publish_is_422_without_approval_and_200_after_it(): void
    {
        [$owner, $event] = $this->draftEvent();
        $this->addFreeType($owner, $event);
        $this->bindGates($owner, $event); // OD-049: bound first, so the refusal below is the approval error

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/publish")
            ->assertStatus(422)->assertJsonValidationErrors('event');
        $this->assertSame(Event::STATUS_DRAFT, $event->fresh()->status);

        $this->requestAndApprove($owner, $event);
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/publish")
            ->assertOk()->assertJsonPath('data.status', 'published');
    }

    public function test_admin_created_event_publishes_without_a_request(): void
    {
        $admin = $this->user(Role::SUPER_ADMIN);
        $org = $this->organizer();
        $event = Event::create([
            'organizer_id' => $org->id, 'title' => 'Admin Gig', 'venue' => 'ICCB',
            'starts_at' => now()->addDays(10), 'ends_at' => now()->addDays(10)->addHours(4),
            'status' => Event::STATUS_DRAFT, 'created_by' => $admin->id,
        ]);
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $this->addFreeType($owner, $event);
        $this->bindGates($owner, $event); // OD-049: every sellable category needs a gate before publishing

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/publish")
            ->assertOk()->assertJsonPath('data.status', 'published');
        $this->assertDatabaseMissing('event_approval_requests', ['event_id' => $event->id]);
    }

    public function test_organizer_requests_for_own_draft_and_fee_is_snapshotted(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);
        $this->actingAs($super, 'sanctum')
            ->putJson('/api/admin/platform-settings', ['event_opening_fee_bdt' => 5000])->assertOk();

        // MISMATCH-047: creating the draft files its approval request automatically, and
        // the fee is snapshotted from the platform setting at creation time.
        [$owner, $event] = $this->draftEvent();
        $id = $this->actingAs($owner, 'sanctum')
            ->getJson("/api/organizer/events/{$event->id}/approval-request")
            ->assertOk()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.fee_amount_bdt', 5000)
            ->json('data.id');

        $this->assertDatabaseHas('event_approval_requests', [
            'id' => $id, 'event_id' => $event->id, 'status' => 'pending', 'fee_amount_bdt' => 5000,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'event.approval.requested', 'actor_user_id' => $owner->id,
            'resource_type' => 'event', 'resource_id' => $event->id, 'result' => 'success',
        ]);

        // A second request while one is open is 409; the open request is readable back.
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/approval-request")->assertStatus(409);
        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/organizer/events/{$event->id}/approval-request")
            ->assertOk()->assertJsonPath('data.id', $id);
        $this->assertSame(5000, PlatformSetting::feeBdt());
    }

    public function test_another_organizer_gets_403_and_second_open_request_is_409(): void
    {
        [$owner, $event] = $this->draftEvent();
        $other = $this->user(Role::ORGANIZER, $this->organizer('Other')->id);

        $this->actingAs($other, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/approval-request")->assertForbidden();
        $this->actingAs($other, 'sanctum')
            ->getJson("/api/organizer/events/{$event->id}/approval-request")->assertForbidden();

        $this->requestApproval($owner, $event);
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/approval-request")->assertStatus(409);
    }

    public function test_published_event_cannot_request_and_rejected_request_can_be_resubmitted(): void
    {
        [$published] = $this->publishedEvent();
        $owner = $this->user(Role::ORGANIZER, $published->organizer_id);
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/organizer/events/{$published->id}/approval-request")->assertStatus(422);

        [$owner2, $event] = $this->draftEvent();
        $id = $this->requestApproval($owner2, $event);
        $super = $this->user(Role::SUPER_ADMIN);
        $this->actingAs($super, 'sanctum')
            ->postJson("/api/admin/event-approval-requests/{$id}/reject", ['reason' => 'Incomplete details'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');

        $this->actingAs($owner2, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/approval-request")
            ->assertCreated()->assertJsonPath('data.status', 'pending');
    }

    public function test_approve_needs_fee_paid_when_fee_positive_but_not_when_zero(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);
        $this->actingAs($super, 'sanctum')
            ->putJson('/api/admin/platform-settings', ['event_opening_fee_bdt' => 2000])->assertOk();

        [$owner, $event] = $this->draftEvent();
        $id = $this->requestApproval($owner, $event);

        $this->actingAs($super, 'sanctum')
            ->postJson("/api/admin/event-approval-requests/{$id}/approve")->assertStatus(422);
        $this->actingAs($super, 'sanctum')
            ->postJson("/api/admin/event-approval-requests/{$id}/record-payment", ['fee_payment_note' => 'bKash TrxID 9HX1234567'])
            ->assertOk()->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.fee_payment_note', 'bKash TrxID 9HX1234567');
        $this->assertNotNull($this->actingAs($super, 'sanctum')
            ->getJson("/api/organizer/events/{$event->id}/approval-request")->json('data.fee_paid_at'));
        $this->actingAs($super, 'sanctum')
            ->postJson("/api/admin/event-approval-requests/{$id}/approve")
            ->assertOk()->assertJsonPath('data.status', 'approved');

        // A second decision on the same request is 422.
        $this->actingAs($super, 'sanctum')
            ->postJson("/api/admin/event-approval-requests/{$id}/reject", ['reason' => 'Too late now'])
            ->assertStatus(422);

        // Fee 0: approve directly, no record-payment needed.
        // Re-base note: the fee is snapshotted when the event is created (auto-filed
        // request, MISMATCH-047), so the fee must be 0 BEFORE the event is created —
        // setting it after creation would leave the auto-filed request at 2000.
        $this->actingAs($super, 'sanctum')
            ->putJson('/api/admin/platform-settings', ['event_opening_fee_bdt' => 0])->assertOk();
        [$owner2, $event2] = $this->draftEvent();
        $id2 = $this->requestApproval($owner2, $event2);
        $this->actingAs($super, 'sanctum')
            ->postJson("/api/admin/event-approval-requests/{$id2}/approve")
            ->assertOk()->assertJsonPath('data.status', 'approved');
    }

    public function test_reject_requires_a_reason_and_record_payment_needs_a_note(): void
    {
        [$owner, $event] = $this->draftEvent();
        $id = $this->requestApproval($owner, $event);
        $super = $this->user(Role::SUPER_ADMIN);

        $this->actingAs($super, 'sanctum')
            ->postJson("/api/admin/event-approval-requests/{$id}/reject", [])->assertStatus(422);
        $this->actingAs($super, 'sanctum')
            ->postJson("/api/admin/event-approval-requests/{$id}/reject", ['reason' => 'no'])
            ->assertStatus(422);
        $this->actingAs($super, 'sanctum')
            ->postJson("/api/admin/event-approval-requests/{$id}/record-payment", [])->assertStatus(422);
        $this->actingAs($super, 'sanctum')
            ->postJson("/api/admin/event-approval-requests/{$id}/reject", ['reason' => 'Venue not verified'])
            ->assertOk()->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.review_reason', 'Venue not verified');
    }

    public function test_admin_queue_lists_pending_first_and_grant_rules_apply(): void
    {
        [$owner, $event] = $this->draftEvent();
        $id = $this->requestApproval($owner, $event);
        [$owner2, $event2] = $this->draftEvent();
        $id2 = $this->requestApproval($owner2, $event2);
        $super = $this->user(Role::SUPER_ADMIN);
        $this->actingAs($super, 'sanctum')
            ->postJson("/api/admin/event-approval-requests/{$id2}/reject", ['reason' => 'Duplicate'])
            ->assertOk();

        $list = $this->actingAs($super, 'sanctum')
            ->getJson('/api/admin/event-approval-requests')->assertOk()->json('data');
        $this->assertSame([$id, $id2], array_column($list, 'id'));
        $this->assertSame('Dhaka Jazz Night', $list[0]['event']['title']);
        // Brief H item H-G: the list row carries the event UID the queue displays (its public
        // code) plus the internal event id the Details expansion shows.
        $this->assertSame($event->public_code, $list[0]['event']['public_code']);
        $this->assertSame($event->id, $list[0]['event']['id']);

        $granted = $this->user(Role::ADMIN, null, ['events.approval']);
        $this->actingAs($granted, 'sanctum')
            ->getJson('/api/admin/event-approval-requests')->assertOk();
        $this->actingAs($granted, 'sanctum')
            ->postJson("/api/admin/event-approval-requests/{$id}/approve")->assertOk();

        $plain = $this->user(Role::ADMIN);
        $this->actingAs($plain, 'sanctum')
            ->getJson('/api/admin/event-approval-requests')->assertForbidden();
        $this->actingAs($plain, 'sanctum')
            ->postJson("/api/admin/event-approval-requests/{$id}/approve")->assertForbidden();
        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/admin/event-approval-requests')->assertForbidden();
    }

    public function test_all_four_decisions_are_audited_and_visible_in_organizer_history(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);
        $this->actingAs($super, 'sanctum')
            ->putJson('/api/admin/platform-settings', ['event_opening_fee_bdt' => 1000])->assertOk();

        [$owner, $event] = $this->draftEvent();
        $id = $this->requestApproval($owner, $event);
        $this->actingAs($super, 'sanctum')
            ->postJson("/api/admin/event-approval-requests/{$id}/record-payment", ['fee_payment_note' => 'cash/manual'])
            ->assertOk();
        $this->actingAs($super, 'sanctum')
            ->postJson("/api/admin/event-approval-requests/{$id}/approve")->assertOk();

        [$owner2, $event2] = $this->draftEvent();
        $id2 = $this->requestApproval($owner2, $event2);
        $this->actingAs($super, 'sanctum')
            ->postJson("/api/admin/event-approval-requests/{$id2}/reject", ['reason' => 'Not eligible'])
            ->assertOk();

        foreach (['event.approval.requested', 'event.approval.fee_paid', 'event.approval.approved', 'event.approval.rejected'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['action' => $action, 'result' => 'success']);
        }

        $rows = collect($this->actingAs($owner, 'sanctum')
            ->getJson('/api/organizer/history?group=approvals')->assertOk()->json('data'));
        $actions = $rows->pluck('action')->all();
        $this->assertContains('event.approval.requested', $actions);
        $this->assertContains('event.approval.fee_paid', $actions);
        $this->assertContains('event.approval.approved', $actions);
        $this->assertNotContains('event.approval.rejected', $actions);

        $rows2 = collect($this->actingAs($owner2, 'sanctum')
            ->getJson('/api/organizer/history?group=approvals')->assertOk()->json('data'));
        $this->assertContains('event.approval.rejected', $rows2->pluck('action')->all());
    }
}
