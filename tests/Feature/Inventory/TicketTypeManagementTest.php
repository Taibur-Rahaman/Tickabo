<?php

namespace Tests\Feature\Inventory;

use App\Modules\Identity\Models\Role;
use App\Modules\Inventory\Exceptions\SaleConditionsChanged;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Inventory\Services\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class TicketTypeManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_total_can_increase_and_only_decrease_down_to_sold_plus_reserved(): void
    {
        $org = $this->organizer();
        [$event, , $type] = $this->publishedEvent($org, capacity: 10);
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $this->paidTicket($type);                                    // sold 1
        $this->order($this->user(Role::CUSTOMER), $type->fresh(), 2); // reserved 2
        $url = "/api/organizer/events/{$event->id}/ticket-types/{$type->id}";

        $this->actingAs($owner, 'sanctum')->patchJson($url, ['total_quantity' => 2])->assertStatus(422)->assertJsonValidationErrors('total_quantity');
        $this->assertSame(10, $type->fresh()->total_quantity);
        $this->actingAs($owner, 'sanctum')->patchJson($url, ['total_quantity' => 3])->assertOk()->assertJsonPath('data.available', 0);
        $this->actingAs($owner, 'sanctum')->patchJson($url, ['total_quantity' => 50])->assertOk()
            ->assertJsonPath('data.total_quantity', 50)->assertJsonPath('data.sold_quantity', 1)->assertJsonPath('data.reserved_quantity', 2)->assertJsonPath('data.available', 47);
        $this->assertDatabaseHas('audit_logs', ['action' => 'ticket_type.updated', 'resource_id' => $type->id]);

        $this->actingAs($owner, 'sanctum')->getJson("/api/organizer/events/{$event->id}/inventory")->assertOk()
            ->assertJsonPath('data.0.total_quantity', 50)->assertJsonPath('data.0.sold_quantity', 1)->assertJsonPath('data.0.reserved_quantity', 2)
            ->assertJsonPath('data.0.available', 47)->assertJsonPath('totals.available', 47);
    }

    public function test_price_and_sale_window_lock_after_first_sale_but_max_per_order_stays_editable(): void
    {
        $org = $this->organizer();
        [$event, , $type] = $this->publishedEvent($org, capacity: 10);
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $url = "/api/organizer/events/{$event->id}/ticket-types/{$type->id}";

        $this->actingAs($owner, 'sanctum')->patchJson($url, ['price_minor' => 75000])->assertOk()->assertJsonPath('data.price_minor', 75000);
        $this->actingAs($owner, 'sanctum')->patchJson($url, ['price_minor' => 750.50])->assertStatus(422);  // never a float
        $this->actingAs($owner, 'sanctum')->patchJson($url, ['price_minor' => '80000'])->assertStatus(422); // never a string
        $this->actingAs($owner, 'sanctum')->patchJson($url, ['sale_starts_at' => now()->addDays(2)->toIso8601String(), 'sale_ends_at' => now()->addDay()->toIso8601String()])->assertStatus(422);

        $this->paidTicket($type->fresh());
        $this->actingAs($owner, 'sanctum')->patchJson($url, ['price_minor' => 10000])->assertStatus(422);
        $this->actingAs($owner, 'sanctum')->patchJson($url, ['sale_ends_at' => now()->addDays(3)->toIso8601String()])->assertStatus(422);
        $this->assertSame(75000, $type->fresh()->price_minor);
        $this->actingAs($owner, 'sanctum')->patchJson($url, ['max_per_order' => 4])->assertOk()->assertJsonPath('data.max_per_order', 4);
    }

    public function test_deactivate_fails_with_sales_or_reservations_and_hides_the_type_otherwise(): void
    {
        $org = $this->organizer();
        [$event, , $sold] = $this->publishedEvent($org, capacity: 10);
        $reserved = TicketType::create(['event_id' => $event->id, 'name' => 'VIP', 'price_minor' => 200000, 'total_quantity' => 5]);
        $unused = TicketType::create(['event_id' => $event->id, 'name' => 'Balcony', 'price_minor' => 30000, 'total_quantity' => 5]);
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $this->paidTicket($sold);
        $this->order($this->user(Role::CUSTOMER), $reserved, 1);
        $base = "/api/organizer/events/{$event->id}/ticket-types";

        $this->actingAs($owner, 'sanctum')->postJson("{$base}/{$sold->id}/deactivate")->assertStatus(422);
        $this->actingAs($owner, 'sanctum')->postJson("{$base}/{$reserved->id}/deactivate")->assertStatus(422);
        $this->actingAs($owner, 'sanctum')->postJson("{$base}/{$unused->id}/deactivate")->assertOk()->assertJsonPath('data.status', 'inactive');
        $this->assertDatabaseHas('audit_logs', ['action' => 'ticket_type.deactivated', 'resource_id' => $unused->id]);

        $public = array_column($this->getJson("/api/events/{$event->public_code}/ticket-types")->json('data'), 'id');
        $this->assertNotContains($unused->id, $public);
        $this->actingAs($this->user(Role::CUSTOMER), 'sanctum')->postJson('/api/orders', ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $unused->id, 'quantity' => 1]]])->assertStatus(422);
    }

    public function test_reservation_rechecks_terms_on_the_locked_row(): void
    {
        // Guards the window between a customer loading the price and the reservation lock being taken.
        [, , $type] = $this->publishedEvent();
        $this->expectException(SaleConditionsChanged::class);
        DB::transaction(fn () => app(InventoryService::class)->reserve(
            (string) Str::uuid(), [$type->id => 1], now()->addMinutes(15), [$type->id => $type->price_minor - 1],
        ));
    }
}
