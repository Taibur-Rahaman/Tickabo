<?php

namespace Tests\Feature\Orders;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Task 18 (OD-033): a customer holds at most `max_per_order` tickets of one complimentary type, across orders. */
class ComplimentaryCapTest extends TestCase
{
    use RefreshDatabase;

    private User $host;

    private Event $event;

    private TicketType $paid;

    private TicketType $free;

    protected function setUp(): void
    {
        parent::setUp();
        $org = $this->organizer();
        [$this->event, , $this->paid] = $this->publishedEvent($org, capacity: 100);
        $this->host = $this->user(Role::ORGANIZER, $org->id);
        $id = $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/ticket-types", [
            'name' => 'Guest list', 'price_minor' => 0, 'total_quantity' => 100, 'max_per_order' => 3,
        ])->assertCreated()->json('data.id');
        $this->free = TicketType::findOrFail($id);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    /** @param  array<int, array{0: TicketType, 1: int}>  $lines */
    private function buy(User $customer, array $lines): TestResponse
    {
        return $this->as($customer)->postJson('/api/orders', ['buyer' => ['phone' => '01712345678'], 'items' => array_map(
            fn ($l) => ['ticket_type_id' => $l[0]->id, 'quantity' => $l[1]], $lines)]);
    }

    public function test_a_customer_at_the_cap_gets_422_on_the_next_free_order_for_that_type(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $this->buy($customer, [[$this->free, 2]])->assertCreated();
        $this->buy($customer, [[$this->free, 1]])->assertCreated(); // 3 = the cap, still allowed

        $this->buy($customer, [[$this->free, 1]])->assertStatus(422)
            ->assertJsonValidationErrors('items')
            ->assertJsonPath('ticket_type_id', $this->free->id)
            ->assertJsonPath('limit', 3)->assertJsonPath('held', 3);

        $this->assertSame(2, Order::query()->count());
        $this->assertSame(3, Ticket::query()->where('holder_user_id', $customer->id)->count());
        $this->assertSame(3, $this->free->fresh()->sold_quantity);
    }

    public function test_an_order_that_would_cross_the_cap_is_refused_whole(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $this->buy($customer, [[$this->free, 2]])->assertCreated();
        $this->buy($customer, [[$this->free, 2]])->assertStatus(422)->assertJsonPath('held', 2);
        $this->assertSame(2, $this->free->fresh()->sold_quantity);
        $this->assertSame(0, $this->free->fresh()->reserved_quantity);
    }

    public function test_paid_types_are_not_capped_and_other_customers_are_unaffected(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $this->buy($customer, [[$this->free, 3]])->assertCreated();
        $this->buy($customer, [[$this->free, 1]])->assertStatus(422);

        // Paid orders for this customer still go through, again and again, beyond max_per_order in total.
        foreach (range(1, 3) as $_) {
            $this->buy($customer, [[$this->paid, 10]])->assertCreated()->assertJsonPath('data.status', Order::STATUS_PENDING_PAYMENT);
        }
        $this->assertSame(30, $this->paid->fresh()->reserved_quantity);

        // Another customer has their own allowance.
        $this->buy($this->user(Role::CUSTOMER), [[$this->free, 3]])->assertCreated();
    }

    public function test_a_free_line_in_a_pending_mixed_order_counts_and_a_cancelled_one_does_not(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $mixed = $this->buy($customer, [[$this->free, 2], [$this->paid, 1]])->assertCreated()
            ->assertJsonPath('data.status', Order::STATUS_PENDING_PAYMENT)->json('data.public_code');

        $this->buy($customer, [[$this->free, 2]])->assertStatus(422)->assertJsonPath('held', 2);

        $this->as($customer)->postJson("/api/orders/{$mixed}/cancel")->assertOk();
        $this->buy($customer, [[$this->free, 3]])->assertCreated();
    }

    public function test_a_refunded_free_order_no_longer_counts(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $code = $this->buy($customer, [[$this->free, 3]])->assertCreated()->json('data.public_code');
        $this->buy($customer, [[$this->free, 1]])->assertStatus(422);

        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/orders/{$code}/refund", ['reason' => 'Guest cannot attend'])->assertOk();
        $this->buy($customer, [[$this->free, 1]])->assertCreated();
    }

    public function test_cap_rejections_are_in_the_organizers_activity_history(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $this->buy($customer, [[$this->free, 3]])->assertCreated();
        $this->buy($customer, [[$this->free, 1]])->assertStatus(422);

        $rows = $this->as($this->host)->getJson("/api/organizer/events/{$this->event->id}/activity?action=order.complimentary_limit_reached")
            ->assertOk()->assertJsonCount(1, 'data')->json('data');
        $this->assertSame('denied', $rows[0]['result']);
        $this->assertSame('ticket_type', $rows[0]['resource_type']);
        $this->assertSame($this->free->id, $rows[0]['resource_id']);
        $this->assertSame($customer->id, $rows[0]['actor']['id']);
        $this->assertSame(['event_id' => $this->event->id, 'limit' => 3, 'held' => 3, 'requested' => 1], $rows[0]['metadata']);

        // Another organizer sees none of it.
        $other = $this->user(Role::ORGANIZER, $this->organizer('Other')->id);
        $this->as($other)->getJson('/api/organizer/activity?action=order.complimentary_limit_reached')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_replayed_key_at_the_cap_returns_the_original_order_instead_of_422(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $payload = ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $this->free->id, 'quantity' => 3]]];
        $code = $this->as($customer)->postJson('/api/orders', $payload, ['Idempotency-Key' => 'k'])->assertCreated()->json('data.public_code');
        $this->as($customer)->postJson('/api/orders', $payload, ['Idempotency-Key' => 'k'])->assertCreated()->assertJsonPath('data.public_code', $code);
        $this->as($customer)->postJson('/api/orders', $payload, ['Idempotency-Key' => 'k2'])->assertStatus(422);
        $this->assertSame(1, Order::query()->count());
    }
}
