<?php

namespace Tests\Feature\Payments;

use App\Modules\Identity\Models\Role;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Payments\SimulatedPaymentGateway;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Models\TicketCredential;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SimulatedPaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_browser_redirect_never_issues_tickets(): void
    {
        [, , $type] = $this->publishedEvent();
        $customer = $this->user(Role::CUSTOMER);
        $order = $this->order($customer, $type, 2);

        // A browser landing on the return page with "success" in the URL proves nothing.
        $this->actingAs($customer, 'sanctum')
            ->getJson("/api/payments/return/{$order->public_code}?status=success&paid=1&amount_minor=100000")
            ->assertOk()->assertJsonPath('data.status', 'pending_payment');

        $this->assertSame(0, Ticket::query()->where('order_id', $order->id)->count());
        $this->assertSame(Order::STATUS_PENDING_PAYMENT, $order->fresh()->status);
    }

    public function test_forged_or_unsigned_callbacks_are_rejected(): void
    {
        [, , $type] = $this->publishedEvent();
        $order = $this->order($this->user(Role::CUSTOMER), $type);
        $payment = Payment::query()->where('order_id', $order->id)->first();
        $payload = ['event_id' => 'x', 'payment_ref' => $payment->provider_payment_ref, 'status' => 'succeeded', 'amount_minor' => $payment->amount_minor, 'currency' => 'BDT', 'timestamp' => time()];

        $this->postJson('/api/payments/simulated/callback', $payload)->assertStatus(400);
        $this->postJson('/api/payments/simulated/callback', $payload, [SimulatedPaymentGateway::SIGNATURE_HEADER => SimulatedPaymentGateway::signatureFor($payload, str_repeat('w', 64))])->assertStatus(400);

        $this->assertSame(0, Ticket::query()->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'payment.callback_rejected']);
    }

    public function test_verified_success_issues_one_distinct_ticket_per_unit_exactly_once(): void
    {
        [, , $type] = $this->publishedEvent(capacity: 10);
        $order = $this->order($this->user(Role::CUSTOMER), $type, 3);

        $this->payCallback($order)->assertOk()->assertJson(['outcome' => 'paid']);
        $this->payCallback($order)->assertOk()->assertJson(['outcome' => 'duplicate']); // provider retries
        $this->payCallback($order)->assertOk()->assertJson(['outcome' => 'duplicate']);

        $tickets = Ticket::query()->where('order_id', $order->id)->get();
        $this->assertCount(3, $tickets);
        $this->assertCount(3, $tickets->pluck('public_code')->unique());
        $this->assertNotContains($order->public_code, $tickets->pluck('public_code'));
        $this->assertSame(3, TicketCredential::query()->whereIn('ticket_id', $tickets->pluck('id'))->distinct('credential_hash')->count('credential_hash'));
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);

        $type->refresh();
        $this->assertSame(0, $type->reserved_quantity);
        $this->assertSame(3, $type->sold_quantity);
    }

    public function test_amount_mismatch_is_not_trusted(): void
    {
        [, , $type] = $this->publishedEvent();
        $order = $this->order($this->user(Role::CUSTOMER), $type);

        $this->payCallback($order, 'succeeded', amount: 1)->assertOk()->assertJson(['outcome' => 'review']);
        $this->assertSame(0, Ticket::query()->count());
        $this->assertSame(Order::STATUS_PAYMENT_REVIEW, $order->fresh()->status);
    }

    public function test_failed_payment_releases_inventory_and_issues_nothing(): void
    {
        [, , $type] = $this->publishedEvent(capacity: 2);
        $order = $this->order($this->user(Role::CUSTOMER), $type, 2);

        $this->payCallback($order, 'failed')->assertOk()->assertJson(['outcome' => 'failed']);
        $this->assertSame(0, $type->fresh()->reserved_quantity);
        $this->assertSame(0, Ticket::query()->count());
        // A late "success" after a terminal failure is ignored, not applied.
        $this->payCallback($order, 'succeeded')->assertOk()->assertJson(['outcome' => 'ignored']);
        $this->assertSame(0, Ticket::query()->count());
    }

    public function test_payment_after_reservation_expiry_with_stock_left_still_issues(): void
    {
        [, , $type] = $this->publishedEvent(capacity: 5);
        $order = $this->order($this->user(Role::CUSTOMER), $type, 2);
        $this->travel(20)->minutes();
        $this->artisan('tickabo:expire-reservations');

        $this->payCallback($order)->assertJson(['outcome' => 'paid']);
        $this->assertSame(2, $type->fresh()->sold_quantity);
    }

    public function test_payment_after_expiry_when_sold_out_goes_to_review_not_oversell(): void
    {
        [, , $type] = $this->publishedEvent(capacity: 2);
        $late = $this->order($this->user(Role::CUSTOMER), $type, 2);
        $this->travel(20)->minutes();
        $this->artisan('tickabo:expire-reservations');
        $other = $this->order($this->user(Role::CUSTOMER), $type, 2);
        $this->payCallback($other)->assertJson(['outcome' => 'paid']);

        $this->payCallback($late)->assertJson(['outcome' => 'review']);
        $this->assertSame(2, $type->fresh()->sold_quantity);
        $this->assertSame(0, Ticket::query()->where('order_id', $late->id)->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.paid_but_sold_out', 'resource_id' => $late->id]);
    }

    public function test_simulate_payment_command_uses_the_same_verified_path(): void
    {
        [, , $type] = $this->publishedEvent();
        $order = $this->order($this->user(Role::CUSTOMER), $type);

        $this->artisan('tickabo:simulate-payment', ['order' => $order->public_code, 'outcome' => 'success'])->expectsOutput('Outcome: paid')->assertSuccessful();
        $this->assertSame(1, Ticket::query()->where('order_id', $order->id)->count());
    }
}
