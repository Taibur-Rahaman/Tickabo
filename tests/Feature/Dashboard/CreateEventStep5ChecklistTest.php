<?php

namespace Tests\Feature\Dashboard;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Brief E follow-up item 8: Create Event step 5 (Review & publish) as a checklist a beginner can read —
 * tickets, gates, payment, approval — each showing what is ready or exactly what is still missing.
 * The checklist states are rendered by dashboard.js from the APIs below, so this test pins the shipped
 * markup (the four rows, the five steps in order) and proves every data source the checklist reads
 * reports "ready" on a complete, approved event.
 */
class CreateEventStep5ChecklistTest extends TestCase
{
    use RefreshDatabase;

    private function as(User $user): static
    {
        $this->app->forgetScopedInstances();

        return $this->actingAs($user, 'sanctum');
    }

    public function test_step_5_checklist_is_on_the_event_page_with_the_five_steps_in_order(): void
    {
        $org = $this->organizer();
        $owner = $this->user(Role::ORGANIZER, $org->id);
        [$event] = $this->publishedEvent($org);

        $html = $this->panelPage("/organizer/events/{$event->public_code}", $owner)->assertOk()->getContent();

        // The five steps, in order (the "All" wording is untouched — never "Everything").
        $this->assertStringContainsString('1 · Basic info', $html);
        $this->assertStringContainsString('2 · Tickets', $html);
        $this->assertStringContainsString('3 · Gates', $html);
        $this->assertStringContainsString('4 · Payment', $html);
        $this->assertStringContainsString('5 · Review &amp; publish', $html);

        // The checklist: four rows, each labelled, with a state slot the script fills in.
        $this->assertStringContainsString('id="publishChecklist"', $html);
        foreach (['tickets', 'gates', 'payment', 'approval'] as $key) {
            $this->assertStringContainsString('data-check="'.$key.'"', $html);
        }
        $this->assertStringContainsString('<b>Tickets</b>', $html);
        $this->assertStringContainsString('<b>Gates</b>', $html);
        $this->assertStringContainsString('<b>Payment</b>', $html);
        $this->assertStringContainsString('<b>Approval</b>', $html);
    }

    public function test_everything_the_checklist_reads_reports_ready_on_a_complete_approved_event(): void
    {
        $org = $this->organizer();
        $owner = $this->user(Role::ORGANIZER, $org->id);
        // Build the event through the real flow: a draft (approval auto-filed on create),
        // a sellable ticket type, a gate bound to it, a gateway, approval, then publish.
        // publishedEvent() cannot be used here: it writes a published event straight to the
        // database, so no approval can ever be requested for it ("Only a draft event can
        // request approval") and it already owns 'Gate A' and 'Gate B'.
        $id = $this->as($owner)->postJson('/api/organizer/events', [
            'organizer_id' => $org->id, 'title' => 'Dhaka Live', 'venue' => 'ICCB',
            'starts_at' => now()->addDays(10)->toIso8601String(), 'ends_at' => now()->addDays(10)->addHours(5)->toIso8601String(),
        ])->assertCreated()->json('data.id');
        $event = Event::findOrFail($id);
        $this->as($owner)->postJson("/api/organizer/events/{$event->id}/ticket-types", [
            // Free type: publish then needs no globally configured gateway (paystation is not
            // configured in the test env), while the paystation selection below is still
            // recorded, so the payment row reports ready either way (dashboard.js: a free
            // event needs no payment method; a paid one needs a selected gateway).
            'name' => 'General', 'price_minor' => 0, 'total_quantity' => 100,
            'sale_starts_at' => now()->subDay()->toIso8601String(), 'sale_ends_at' => now()->addDays(9)->toIso8601String(),
        ])->assertCreated();
        $this->bindGates($owner, $event);
        $this->offerGateways($event, 'paystation');
        $this->requestAndApprove($owner, $event);
        $this->as($owner)->postJson("/api/organizer/events/{$event->id}/publish")->assertOk()->assertJsonPath('data.status', 'published');

        // Tickets: a ticket type is on sale.
        $inventory = $this->as($owner)->getJson("/api/organizer/events/{$event->id}/inventory")->assertOk()->json('data');
        $this->assertNotEmpty($inventory);
        $this->assertSame('on_sale', $inventory[0]['status']);

        // Gates: every ticket category has an open gate.
        $bindings = $this->as($owner)->getJson("/api/organizer/events/{$event->id}/ticket-type-gates")->assertOk()->json('data');
        $this->assertNotEmpty($bindings);
        foreach ($bindings as $binding) {
            $this->assertNotEmpty($binding['gates'], 'every ticket category needs a gate');
        }

        // Payment: a gateway is chosen for the event.
        $gateways = $this->as($owner)->getJson("/api/organizer/events/{$event->id}/payment-gateways")->assertOk()->json('data');
        $this->assertNotEmpty($gateways['selected']);

        // Approval: approved.
        $this->assertSame('approved', $this->as($owner)->getJson("/api/organizer/events/{$event->id}/approval-request")->assertOk()->json('data.status'));
    }

    public function test_a_bare_draft_reports_nothing_ready_for_the_checklist(): void
    {
        $org = $this->organizer();
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $id = $this->as($owner)->postJson('/api/organizer/events', [
            'organizer_id' => $org->id, 'title' => 'Bare Draft', 'venue' => 'ICCB',
            'starts_at' => now()->addDays(20)->toIso8601String(), 'ends_at' => now()->addDays(20)->addHours(3)->toIso8601String(),
        ])->assertCreated()->json('data.id');

        // Tickets: none. Gates: none bound. Payment: none chosen. Approval: only pending.
        $this->assertSame([], $this->as($owner)->getJson("/api/organizer/events/{$id}/inventory")->assertOk()->json('data'));
        $this->assertSame([], $this->as($owner)->getJson("/api/organizer/events/{$id}/ticket-type-gates")->assertOk()->json('data'));
        $this->assertSame([], $this->as($owner)->getJson("/api/organizer/events/{$id}/payment-gateways")->assertOk()->json('data.selected'));
        $this->assertSame('pending', $this->as($owner)->getJson("/api/organizer/events/{$id}/approval-request")->assertOk()->json('data.status'));
    }
}
