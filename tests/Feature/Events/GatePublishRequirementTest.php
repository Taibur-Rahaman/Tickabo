<?php

namespace Tests\Feature\Events;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 3A BASE gates (2026-12-05): an event cannot publish without a gate.
 *
 * Everything else in the BASE gate story already exists and is tested elsewhere, so this
 * file pins only the genuine gap: gates CRUD (GateManagementTest), one Gate Code per
 * event+gate (GateCodeOnboardingTest), staff-to-gate assignment and scan-scope enforcement
 * (StaffAssignmentApiTest, StaffConnectRequestTest, ScanScopeTest) all predate this patch.
 *
 * Seam with OD-049 (landed in this tree before this patch): publish needs every
 * sellable ticket category bound to at least one ACTIVE gate, which strictly
 * implies the BASE rule (at least one active gate). OD-049's per-category check
 * runs first in EventLifecycleService::publish(), so the two refusal tests below
 * assert the 'ticket_type_gates' error the tree actually returns; the BASE
 * 'gates' check in the service stays as defence in depth (it can never fire
 * while OD-049 stands — no active gate means no category can be bound to one).
 * The success test below therefore binds the category to its gate.
 */
class GatePublishRequirementTest extends TestCase
{
    use RefreshDatabase;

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

    private function addGate(User $owner, Event $event, string $name = 'Gate A'): string
    {
        return $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/gates", ['name' => $name])
            ->assertCreated()->json('data.id');
    }

    public function test_publish_is_refused_without_any_gate(): void
    {
        [$owner, $event] = $this->draftEvent();
        $this->addFreeType($owner, $event);
        $this->requestAndApprove($owner, $event);

        // Approved and sellable, but no gate exists anywhere on the event.
        // Rebased (OD-049 already in tree): the per-category check runs before the
        // BASE 'gates' check, so the refusal surfaces as 'ticket_type_gates' — the
        // free category has no active-gate binding. Publish is still refused.
        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/publish")
            ->assertStatus(422)->assertJsonValidationErrors('ticket_type_gates');
        $this->assertSame(Event::STATUS_DRAFT, $event->fresh()->status);
    }

    public function test_publish_is_refused_when_the_only_gate_is_deactivated(): void
    {
        [$owner, $event] = $this->draftEvent();
        $this->addFreeType($owner, $event);
        $gate = $this->addGate($owner, $event);
        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/gates/{$gate}/deactivate")->assertOk();
        $this->requestAndApprove($owner, $event);

        // Rebased (OD-049 already in tree): the deactivated gate cannot carry a
        // binding, so the per-category check refuses first ('ticket_type_gates').
        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/publish")
            ->assertStatus(422)->assertJsonValidationErrors('ticket_type_gates');
        $this->assertSame(Event::STATUS_DRAFT, $event->fresh()->status);
    }

    public function test_publish_succeeds_with_one_active_gate_bound_to_its_category(): void
    {
        // Rebased: OD-049 has landed, so one active gate alone is no longer enough —
        // the category must be bound to it. One gate bound to the single category
        // still satisfies both the BASE rule and OD-049.
        [$owner, $event] = $this->draftEvent();
        $this->addFreeType($owner, $event);
        $this->bindGates($owner, $event); // OD-049 helper: creates Gate A + binds every type to it
        $this->requestAndApprove($owner, $event);

        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/publish")
            ->assertOk()->assertJsonPath('data.status', 'published');
    }

    public function test_organizer_can_create_a_gate_and_issue_a_code_on_a_draft_event(): void
    {
        // The EV-GJW74F path (live, 2026-12-05): a draft event has no gate, so a staff
        // connect request (SC-746B3G) cannot be approved until the organizer adds one.
        // Gate creation and Gate Code issue both work on a draft; nothing here waits
        // for approval or publish first.
        [$owner, $event] = $this->draftEvent();
        $gate = $this->addGate($owner, $event, 'Main Entrance');

        $issued = $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/gate-codes", ['gate_id' => $gate])
            ->assertCreated()->json('data');
        $this->assertSame('active', $issued['status']);
        $this->assertMatchesRegularExpression('/^[0-9A-Z]{5}-[0-9A-Z]{5}$/', $issued['code']);
        $this->assertDatabaseHas('gate_codes', ['event_id' => $event->id, 'gate_id' => $gate, 'status' => 'active']);
    }
}
