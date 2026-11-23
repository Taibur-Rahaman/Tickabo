<?php

namespace Tests\Feature\Orders;

use App\Modules\Identity\Models\Role;
use App\Modules\Orders\Models\Order;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerCancelTest extends TestCase
{
    use RefreshDatabase;

    public function test_cancel_of_pending_order_releases_the_reservation(): void
    {
        [$event, , $type] = $this->publishedEvent(capacity: 5);
        $customer = $this->user(Role::CUSTOMER);
        $order = $this->order($customer, $type, 3);
        $this->getJson("/api/events/{$event->public_code}/ticket-types")->assertJsonPath('data.0.available', 2);

        $this->actingAs($customer, 'sanctum')->postJson("/api/orders/{$order->public_code}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->assertSame(Order::STATUS_CANCELLED, $order->fresh()->status);
        $this->assertSame(0, $type->fresh()->reserved_quantity);
        $this->getJson("/api/events/{$event->public_code}/ticket-types")->assertJsonPath('data.0.available', 5);
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.cancelled', 'resource_id' => $order->id, 'actor_user_id' => $customer->id]);

        // A payment callback arriving after the cancel issues nothing (goes to review, Task 1 behaviour).
        $this->payCallback($order)->assertJson(['outcome' => 'review']);
        $this->assertSame(0, Ticket::query()->where('order_id', $order->id)->count());
        $this->assertSame(0, $type->fresh()->sold_quantity);
    }

    public function test_paid_order_cannot_be_cancelled_by_the_customer(): void
    {
        [, , $type] = $this->publishedEvent(capacity: 5);
        $customer = $this->user(Role::CUSTOMER);
        [$ticket] = $this->paidTicket($type, $customer);
        $order = Order::findOrFail($ticket->order_id);

        $this->actingAs($customer, 'sanctum')->postJson("/api/orders/{$order->public_code}/cancel")->assertStatus(422);
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        $this->assertSame(Ticket::STATUS_ISSUED, $ticket->fresh()->status);
        $this->assertSame(1, $type->fresh()->sold_quantity);
    }

    public function test_customer_cannot_cancel_someone_elses_order(): void
    {
        [, , $type] = $this->publishedEvent(capacity: 5);
        $order = $this->order($this->user(Role::CUSTOMER), $type, 1);

        $this->actingAs($this->user(Role::CUSTOMER), 'sanctum')->postJson("/api/orders/{$order->public_code}/cancel")->assertNotFound();
        $this->assertSame(Order::STATUS_PENDING_PAYMENT, $order->fresh()->status);
        $this->assertSame(1, $type->fresh()->reserved_quantity);
    }
}
