<?php

namespace Tests\Feature\Events;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Organizer;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EventLifecycleTest extends TestCase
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

    private function addSellableType(User $owner, Event $event, int $qty = 10): TicketType
    {
        $id = $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/ticket-types", [
            'name' => 'General', 'price_minor' => 50000, 'total_quantity' => $qty,
            'sale_starts_at' => now()->subDay()->toIso8601String(), 'sale_ends_at' => now()->addDays(29)->toIso8601String(),
        ])->assertCreated()->json('data.id');

        return TicketType::findOrFail($id);
    }

    public function test_publish_needs_an_active_ticket_type_with_quantity_and_sale_window(): void
    {
        [$owner, $event] = $this->draftEvent();
        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/publish")->assertStatus(422);

        // A type without a sale window is not enough.
        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/ticket-types", ['name' => 'No window', 'price_minor' => 1000, 'total_quantity' => 5])->assertCreated();
        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/publish")->assertStatus(422);

        $this->addSellableType($owner, $event);
        $this->requestAndApprove($owner, $event);
        $this->bindGates($owner, $event); // OD-049: every sellable category needs a gate before publishing
        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/publish")->assertOk()->assertJsonPath('data.status', 'published');
        $this->getJson('/api/events')->assertJsonPath('data.0.public_code', $event->public_code);
        $this->assertDatabaseHas('audit_logs', ['action' => 'event.published', 'resource_id' => $event->id, 'actor_user_id' => $owner->id]);
    }

    public function test_unpublish_works_before_sales_and_fails_after_a_sale(): void
    {
        [$owner, $event] = $this->draftEvent();
        $type = $this->addSellableType($owner, $event);
        $this->requestAndApprove($owner, $event);
        $this->bindGates($owner, $event); // OD-049
        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/publish")->assertOk();
        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/unpublish")->assertOk()->assertJsonPath('data.status', 'draft');
        $this->assertDatabaseHas('audit_logs', ['action' => 'event.unpublished', 'resource_id' => $event->id]);
        $this->assertSame([], $this->getJson('/api/events')->json('data'));

        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/publish")->assertOk();
        $this->paidTicket($type->fresh()); // real order + verified simulated payment
        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/unpublish")->assertStatus(422);
        $this->assertSame(Event::STATUS_PUBLISHED, $event->fresh()->status);
    }

    public function test_cancel_rules_and_cancelled_is_terminal(): void
    {
        [$owner, $event] = $this->draftEvent();
        $type = $this->addSellableType($owner, $event);
        $this->requestAndApprove($owner, $event);
        $this->bindGates($owner, $event); // OD-049
        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/publish")->assertOk();

        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/cancel", ['reason' => 'Venue flooded'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertDatabaseHas('audit_logs', ['action' => 'event.cancelled', 'resource_id' => $event->id]);
        $this->assertSame([], $this->getJson('/api/events')->json('data'));
        $this->getJson("/api/events/{$event->public_code}")->assertNotFound();
        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/publish")->assertStatus(422);
        $this->actingAs($owner, 'sanctum')->patchJson("/api/organizer/events/{$event->id}", ['title' => 'Back!'])->assertStatus(422);
        $this->assertSame(Event::STATUS_CANCELLED, $event->fresh()->status);
        // No sale can start on a cancelled event.
        $this->actingAs($this->user(Role::CUSTOMER), 'sanctum')->postJson('/api/orders', ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $type->id, 'quantity' => 1]]])->assertStatus(422);
    }

    public function test_cancel_fails_when_tickets_are_sold_or_reserved(): void
    {
        [$owner, $event] = $this->draftEvent();
        $type = $this->addSellableType($owner, $event);
        $this->requestAndApprove($owner, $event);
        $this->bindGates($owner, $event); // OD-049
        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/publish")->assertOk();

        $this->order($this->user(Role::CUSTOMER), $type->fresh(), 1); // pending payment
        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/cancel")->assertStatus(422);

        $this->paidTicket($type->fresh());
        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/cancel")->assertStatus(422);
        $this->assertSame(Event::STATUS_PUBLISHED, $event->fresh()->status);
    }

    public function test_edit_rules_before_and_after_sales(): void
    {
        [$owner, $event] = $this->draftEvent();
        $type = $this->addSellableType($owner, $event);
        $url = "/api/organizer/events/{$event->id}";

        $this->actingAs($owner, 'sanctum')->patchJson($url, ['starts_at' => now()->addDays(40)->toIso8601String()])->assertStatus(422); // after ends_at
        $this->actingAs($owner, 'sanctum')->patchJson($url, ['title' => 'Dhaka Jazz Night 2027'])->assertOk()->assertJsonPath('data.title', 'Dhaka Jazz Night 2027');
        $this->assertDatabaseHas('audit_logs', ['action' => 'event.updated', 'resource_id' => $event->id]);

        $this->requestAndApprove($owner, $event);
        $this->bindGates($owner, $event); // OD-049
        $this->actingAs($owner, 'sanctum')->postJson("{$url}/publish")->assertOk();
        $this->actingAs($owner, 'sanctum')->patchJson($url, ['starts_at' => now()->subDay()->toIso8601String()])->assertStatus(422); // into the past

        $this->paidTicket($type->fresh());
        $this->actingAs($owner, 'sanctum')->patchJson($url, ['title' => 'Renamed after sale'])->assertStatus(422);
        $this->actingAs($owner, 'sanctum')->patchJson($url, ['starts_at' => now()->addDays(31)->toIso8601String()])->assertStatus(422);
        $this->actingAs($owner, 'sanctum')->patchJson($url, ['venue' => 'Bashundhara Arena', 'timezone' => 'Asia/Dhaka'])->assertOk()->assertJsonPath('data.venue', 'Bashundhara Arena');
    }

    public function test_times_with_an_offset_are_stored_in_utc(): void
    {
        // Task 1 bug found in Task 3: "19:00+06:00" used to be stored as 19:00 instead of 13:00 UTC.
        $org = $this->organizer();
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $id = $this->actingAs($owner, 'sanctum')->postJson('/api/organizer/events', [
            'organizer_id' => $org->id, 'title' => 'Offset', 'starts_at' => '2027-01-10T19:00:00+06:00', 'ends_at' => '2027-01-10T23:00:00+06:00',
        ])->assertCreated()->json('data.id');
        $this->assertSame('2027-01-10 13:00:00', DB::table('events')->where('id', $id)->value('starts_at'));

        $this->actingAs($owner, 'sanctum')->patchJson("/api/organizer/events/{$id}", ['ends_at' => '2027-01-11T01:30:00+06:00'])->assertOk()
            ->assertJsonPath('data.ends_at', '2027-01-10T19:30:00Z');
        $this->assertSame('2027-01-10 19:30:00', DB::table('events')->where('id', $id)->value('ends_at'));

        $typeId = $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$id}/ticket-types", [
            'name' => 'GA', 'price_minor' => 1000, 'total_quantity' => 5, 'sale_starts_at' => '2026-12-01T10:00:00+06:00', 'sale_ends_at' => '2027-01-10T18:00:00+06:00',
        ])->json('data.id');
        $this->assertSame('2026-12-01 04:00:00', DB::table('ticket_types')->where('id', $typeId)->value('sale_starts_at'));
    }
}
