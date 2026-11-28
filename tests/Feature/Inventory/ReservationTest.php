<?php

namespace Tests\Feature\Inventory;

use App\Modules\Identity\Models\Role;
use App\Modules\Inventory\Models\TicketType;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReservationTest extends TestCase
{
    use RefreshDatabase;

    public function test_last_tickets_cannot_be_oversold(): void
    {
        [, , $type] = $this->publishedEvent(capacity: 3);
        $alice = $this->user(Role::CUSTOMER);
        $bob = $this->user(Role::CUSTOMER);

        $this->actingAs($alice, 'sanctum')->postJson('/api/orders', ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $type->id, 'quantity' => 2]]])->assertCreated();
        $this->actingAs($bob, 'sanctum')->postJson('/api/orders', ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $type->id, 'quantity' => 2]]])
            ->assertStatus(409)->assertJson(['available' => 1]);

        $type->refresh();
        $this->assertSame(2, $type->reserved_quantity);
        $this->assertSame(0, $type->sold_quantity);
    }

    public function test_database_rejects_any_write_that_breaks_reserved_plus_sold_le_total(): void
    {
        [, , $type] = $this->publishedEvent(capacity: 5);

        $this->expectException(QueryException::class);
        // Bypasses all application code on purpose: the database itself must refuse.
        DB::table('ticket_types')->where('id', $type->id)->update(['reserved_quantity' => 3, 'sold_quantity' => 3]);
    }

    public function test_totals_come_from_the_database_in_integer_paisa(): void
    {
        [, , $type] = $this->publishedEvent(priceMinor: 123456);
        $customer = $this->user(Role::CUSTOMER);

        $this->actingAs($customer, 'sanctum')->postJson('/api/orders', [
            'buyer' => ['phone' => '01712345678'],
            'items' => [['ticket_type_id' => $type->id, 'quantity' => 3]],
            'total_minor' => 1, // ignored: client-supplied totals are never read
        ])->assertCreated()->assertJsonPath('data.total_minor', 370368)->assertJsonPath('data.currency', 'BDT');
    }

    /** Task 11 (OD-019) changed this test: price 0 used to be rejected and now creates a complimentary type. */
    public function test_fractional_and_negative_prices_are_rejected_and_zero_is_complimentary(): void
    {
        $org = $this->organizer();
        [$event] = $this->publishedEvent($org);
        $organizer = $this->user(Role::ORGANIZER, $org->id);

        $this->actingAs($organizer, 'sanctum')->postJson("/api/organizer/events/{$event->id}/ticket-types", [
            'name' => 'VIP', 'price_minor' => 1500.5, 'total_quantity' => 10,
        ])->assertStatus(422);
        $this->actingAs($organizer, 'sanctum')->postJson("/api/organizer/events/{$event->id}/ticket-types", [
            'name' => 'Minus', 'price_minor' => -1, 'total_quantity' => 10,
        ])->assertStatus(422);
        $this->actingAs($organizer, 'sanctum')->postJson("/api/organizer/events/{$event->id}/ticket-types", [
            'name' => 'Free', 'price_minor' => 0, 'total_quantity' => 10,
        ])->assertCreated()->assertJsonPath('data.is_complimentary', true);
        $this->actingAs($organizer, 'sanctum')->postJson("/api/organizer/events/{$event->id}/ticket-types", [
            'name' => 'VIP', 'price_minor' => 150000, 'total_quantity' => 10,
        ])->assertCreated();

        $this->assertSame(1, TicketType::query()->where('name', 'VIP')->count());
    }

    public function test_expired_reservations_release_inventory_exactly_once(): void
    {
        [, , $type] = $this->publishedEvent(capacity: 2);
        $order = $this->order($this->user(Role::CUSTOMER), $type, 2);

        $this->travel(16)->minutes();
        $this->artisan('tickabo:expire-reservations')->assertSuccessful();
        $this->artisan('tickabo:expire-reservations')->assertSuccessful();

        $this->assertSame(0, $type->fresh()->reserved_quantity);
        $this->assertSame('expired', $order->fresh()->status);
    }
}
