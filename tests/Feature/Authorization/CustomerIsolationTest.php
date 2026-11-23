<?php

namespace Tests\Feature\Authorization;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_a_cannot_read_customer_b_order(): void
    {
        [, , $type] = $this->publishedEvent();
        $a = $this->user(Role::CUSTOMER);
        $b = $this->user(Role::CUSTOMER);
        $orderB = $this->order($b, $type);

        $this->actingAs($b, 'sanctum')->getJson("/api/orders/{$orderB->public_code}")->assertOk();
        $this->actingAs($a, 'sanctum')->getJson("/api/orders/{$orderB->public_code}")->assertNotFound();
        $this->actingAs($a, 'sanctum')->getJson("/api/payments/return/{$orderB->public_code}")->assertNotFound();
        $this->assertSame([], $this->actingAs($a, 'sanctum')->getJson('/api/orders')->json('data'));
    }

    public function test_order_response_never_contains_ticket_credentials(): void
    {
        [, , $type] = $this->publishedEvent();
        $customer = $this->user(Role::CUSTOMER);
        [$ticket, $cred] = $this->paidTicket($type, $customer);

        $res = $this->actingAs($customer, 'sanctum')->getJson('/api/orders/'.\App\Modules\Orders\Models\Order::find($ticket->order_id)->public_code)->assertOk();
        $this->assertStringNotContainsString($cred, $res->getContent());
        $this->assertStringNotContainsString(hash('sha256', $cred), $res->getContent());
        $res->assertJsonPath('data.tickets.0.public_code', $ticket->public_code);
    }

    public function test_suspended_account_is_blocked_on_the_very_next_request(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $this->actingAs($customer, 'sanctum')->getJson('/api/orders')->assertOk();

        User::query()->whereKey($customer->id)->update(['status' => User::STATUS_SUSPENDED]);
        $this->actingAs($customer->fresh(), 'sanctum')->getJson('/api/orders')->assertForbidden();
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->getJson('/api/orders')->assertUnauthorized();
        $this->postJson('/api/scanner/scan', [])->assertUnauthorized();
        $this->getJson('/api/organizer/events')->assertUnauthorized();
    }
}
