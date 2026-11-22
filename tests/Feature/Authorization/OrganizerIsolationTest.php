<?php

namespace Tests\Feature\Authorization;

use App\Modules\Identity\Models\Role;
use App\Modules\Inventory\Models\TicketType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizerIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_organizer_a_cannot_read_organizer_b_event(): void
    {
        $orgA = $this->organizer('A');
        $orgB = $this->organizer('B');
        [$eventB] = $this->publishedEvent($orgB);
        $userA = $this->user(Role::ORGANIZER, $orgA->id);
        $userB = $this->user(Role::ORGANIZER, $orgB->id);

        $this->actingAs($userB, 'sanctum')->getJson("/api/organizer/events/{$eventB->id}")->assertOk();
        // 404, not 403: A must not even learn the event exists.
        $this->actingAs($userA, 'sanctum')->getJson("/api/organizer/events/{$eventB->id}")->assertNotFound();
    }

    public function test_organizer_a_cannot_modify_organizer_b_inventory_or_create_events_for_b(): void
    {
        $orgA = $this->organizer('A');
        $orgB = $this->organizer('B');
        [$eventB] = $this->publishedEvent($orgB);
        $userA = $this->user(Role::ORGANIZER, $orgA->id);

        $this->actingAs($userA, 'sanctum')->postJson("/api/organizer/events/{$eventB->id}/ticket-types", [
            'name' => 'Hijack', 'price_minor' => 100, 'total_quantity' => 9999,
        ])->assertNotFound();
        $this->assertSame(0, TicketType::query()->where('name', 'Hijack')->count());

        $this->actingAs($userA, 'sanctum')->postJson('/api/organizer/events', [
            'organizer_id' => $orgB->id, 'title' => 'Fake', 'starts_at' => now()->addDay()->toIso8601String(), 'ends_at' => now()->addDays(2)->toIso8601String(),
        ])->assertForbidden();
    }

    public function test_organizer_event_list_only_contains_own_events(): void
    {
        $orgA = $this->organizer('A');
        $orgB = $this->organizer('B');
        [$eventA] = $this->publishedEvent($orgA);
        [$eventB] = $this->publishedEvent($orgB);
        $userA = $this->user(Role::ORGANIZER, $orgA->id);

        $ids = collect($this->actingAs($userA, 'sanctum')->getJson('/api/organizer/events')->assertOk()->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($eventA->id));
        $this->assertFalse($ids->contains($eventB->id));
    }

    public function test_admin_without_explicit_grant_has_no_power_and_customer_has_no_organizer_access(): void
    {
        $org = $this->organizer();
        [$event] = $this->publishedEvent($org);
        $admin = $this->user(Role::ADMIN);
        $customer = $this->user(Role::CUSTOMER);

        $this->actingAs($admin, 'sanctum')->getJson("/api/organizer/events/{$event->id}")->assertNotFound();
        $this->assertSame([], $this->actingAs($customer, 'sanctum')->getJson('/api/organizer/events')->json('data'));

        $granted = $this->user(Role::ADMIN, null, ['events.view']);
        $this->actingAs($granted, 'sanctum')->getJson("/api/organizer/events/{$event->id}")->assertOk();
    }

    public function test_revoked_role_assignment_takes_effect_immediately(): void
    {
        $org = $this->organizer();
        [$event] = $this->publishedEvent($org);
        $user = $this->user(Role::ORGANIZER, $org->id);
        $this->actingAs($user, 'sanctum')->getJson("/api/organizer/events/{$event->id}")->assertOk();

        $user->roleAssignments()->update(['revoked_at' => now()]);
        $this->app->forgetScopedInstances();
        $this->actingAs($user, 'sanctum')->getJson("/api/organizer/events/{$event->id}")->assertNotFound();
    }
}
