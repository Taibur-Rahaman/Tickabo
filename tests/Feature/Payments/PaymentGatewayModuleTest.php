<?php

namespace Tests\Feature\Payments;

use App\Modules\Identity\Models\Role;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Payments\InvalidPaymentDriver;
use App\Modules\Orders\Payments\PaymentGateway;
use App\Modules\Orders\Payments\PaymentGatewayManager;
use App\Modules\Orders\Payments\SimulatedPaymentGateway;
use App\Modules\Orders\Payments\UnknownPaymentDriver;
use App\Modules\Orders\Payments\VerifiedPaymentEvent;
use App\Modules\Orders\Services\PaymentService;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Request;
use Tests\Support\Payments\FakeGateway;
use Tests\Support\Payments\FakeRefundingGateway;
use Tests\TestCase;

/**
 * OD-026: proves the payment MODULE (registry, config, capabilities), not any real provider.
 * New gateways below are added through config only; no Orders/Tickets/Validation/Inventory code is touched.
 */
class PaymentGatewayModuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        FakeRefundingGateway::reset();
    }

    /** Exactly what an operator does: a config block + PAYMENT_DRIVER. */
    private function useDriver(string $active, array $drivers = []): void
    {
        foreach ($drivers as $name => $block) {
            config(["tickabo.payments.drivers.{$name}" => $block]);
        }
        config(['tickabo.payments.driver' => $active]);
        $this->app->forgetInstance(PaymentGatewayManager::class);
        $this->app->forgetInstance(PaymentGateway::class);
    }

    private function fakeBlock(array $extra = []): array
    {
        return array_merge(['class' => FakeGateway::class, 'secret' => bin2hex(random_bytes(32))], $extra);
    }

    private function buy(TicketType $type, int $qty = 1): array
    {
        $customer = $this->user(Role::CUSTOMER);
        $res = $this->actingAs($customer, 'sanctum')->postJson('/api/orders', ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $type->id, 'quantity' => $qty]]])->assertCreated();

        return [Order::query()->where('public_code', $res->json('data.code') ?? $res->json('data.public_code'))->firstOrFail(), $res];
    }

    private function fakeCallback(string $driver, Order $order)
    {
        $payment = Payment::query()->where('order_id', $order->id)->firstOrFail();
        [$body, $sig] = app(PaymentGatewayManager::class)->driver($driver)->signedCallback($payment->provider_payment_ref);
        $this->app['auth']->forgetGuards();

        return $this->call('POST', "/api/payments/{$driver}/callback", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_FAKE_SIGNATURE' => $sig, 'HTTP_ACCEPT' => 'application/json'], $body);
    }

    private function confirmAtProvider(Order $order, string $status = 'paid'): void
    {
        FakeGateway::$ledger[Payment::query()->where('order_id', $order->id)->value('provider_payment_ref')]['status'] = $status;
    }

    public function test_a_new_redirect_gateway_plugs_in_through_config_only_end_to_end(): void
    {
        [, , $type] = $this->publishedEvent(capacity: 10);
        $this->useDriver('fakepay', ['fakepay' => $this->fakeBlock()]);

        [$order, $res] = $this->buy($type, 2);
        $res->assertJsonPath('data.payment.provider', 'fakepay')
            ->assertJsonPath('data.payment.redirect_url', rtrim(config('app.url'), '/').'/fake-checkout/'.$res->json('data.payment.reference'));
        $this->assertSame('fakepay', Payment::query()->where('order_id', $order->id)->value('provider'));

        // Signed, but the provider has not confirmed it yet: refused. A bare callback is never trusted.
        $this->fakeCallback('fakepay', $order)->assertStatus(400);
        $this->assertSame(0, Ticket::query()->where('order_id', $order->id)->count());

        $this->confirmAtProvider($order);
        $this->fakeCallback('fakepay', $order)->assertOk()->assertJson(['outcome' => 'paid']);
        $this->fakeCallback('fakepay', $order)->assertOk()->assertJson(['outcome' => 'duplicate']);
        $this->assertSame(2, Ticket::query()->where('order_id', $order->id)->count());
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);

        // Another driver's callback URL cannot complete it (each driver verifies its own signature).
        $payment = Payment::query()->where('order_id', $order->id)->first();
        $this->postJson('/api/payments/simulated/callback', ['event_id' => 'x', 'payment_ref' => $payment->provider_payment_ref, 'status' => 'succeeded', 'amount_minor' => $payment->amount_minor, 'currency' => 'BDT', 'timestamp' => time()])->assertStatus(400);
    }

    public function test_switching_gateways_still_completes_payments_started_on_the_old_one(): void
    {
        [, , $type] = $this->publishedEvent();
        [$order] = $this->buy($type); // simulated
        $this->useDriver('fakepay', ['fakepay' => $this->fakeBlock()]);

        [$newOrder, $res] = $this->buy($type);
        $res->assertJsonPath('data.payment.provider', 'fakepay');

        // The in-flight simulated payment still completes through its own driver's callback URL.
        $payment = Payment::query()->where('order_id', $order->id)->firstOrFail();
        /** @var SimulatedPaymentGateway $sim */
        $sim = app(PaymentGatewayManager::class)->driver('simulated');
        [$payload, $sig] = $sim->buildCallback($payment->provider_payment_ref, 'succeeded', $payment->amount_minor, 'BDT');
        $this->postJson('/api/payments/simulated/callback', $payload, [SimulatedPaymentGateway::SIGNATURE_HEADER => $sig])->assertJson(['outcome' => 'paid']);
        $this->assertSame(['simulated', 'fakepay'], [$payment->provider, Payment::query()->where('order_id', $newOrder->id)->value('provider')]);
    }

    public function test_unknown_driver_fails_loudly_with_no_silent_fallback_and_writes_nothing(): void
    {
        [, , $type] = $this->publishedEvent();
        $this->useDriver('eps');

        try {
            app(PaymentGateway::class);
            $this->fail('An unknown PAYMENT_DRIVER must throw.');
        } catch (UnknownPaymentDriver $e) {
            $this->assertStringContainsString("'eps'", $e->getMessage());
            $this->assertStringContainsString('simulated', $e->getMessage()); // tells the operator what IS registered
        }

        $this->withoutExceptionHandling();
        try {
            $this->actingAs($this->user(Role::CUSTOMER), 'sanctum')->postJson('/api/orders', ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $type->id, 'quantity' => 1]]]);
            $this->fail('Order creation must not proceed with an unknown driver.');
        } catch (UnknownPaymentDriver) {
        }
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, $type->fresh()->reserved_quantity);
        $this->assertSame(0, Payment::query()->count());

        // Callbacks for an unregistered driver: 404, audited.
        $this->withExceptionHandling();
        $this->postJson('/api/payments/eps/callback', ['x' => 1])->assertNotFound();
        $this->assertDatabaseHas('audit_logs', ['action' => 'payment.callback_rejected', 'result' => 'denied']);

        // A config block without a usable class is a configuration error, not a fallback.
        $this->useDriver('eps', ['eps' => ['secret' => 'x']]);
        $this->expectException(InvalidPaymentDriver::class);
        app(PaymentGateway::class);
    }

    public function test_mis_declared_drivers_are_refused(): void
    {
        $cases = [
            'name mismatch' => ['class' => FakeGateway::class, 'name' => 'someone-else'],
            'refunds without RefundsPayments' => ['class' => FakeGateway::class, 'name' => 'fakepay', 'refunds' => true],
            'unknown flow' => ['class' => FakeGateway::class, 'name' => 'fakepay', 'flow' => 'carrier-pigeon'],
            'not a driver' => ['class' => \stdClass::class],
        ];
        foreach ($cases as $label => $block) {
            $this->useDriver('fakepay', ['fakepay' => $block + ['secret' => 's']]);
            try {
                app(PaymentGatewayManager::class)->driver('fakepay');
                $this->fail("{$label}: should have been refused");
            } catch (InvalidPaymentDriver) {
                $this->addToAssertionCount(1);
            }
        }

        // A driver that cannot confirm payments server-side is never used for new payments...
        $this->useDriver('noverify', ['noverify' => $this->fakeBlock(['name' => 'noverify', 'verifies' => false])]);
        try {
            app(PaymentGateway::class);
            $this->fail('Unverifiable driver must not become active.');
        } catch (InvalidPaymentDriver $e) {
            $this->assertStringContainsString('server-side', $e->getMessage());
        }
        // ...and PaymentService refuses events attributed to it or to an unregistered provider.
        foreach (['noverify', 'ghostpay'] as $provider) {
            $event = new VerifiedPaymentEvent($provider, 'E1', 'REF', VerifiedPaymentEvent::SUCCEEDED, 100, 'BDT');
            $this->assertSame('ignored', app(PaymentService::class)->apply($event));
        }
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'payment.callback_unverifiable')->count());
    }

    public function test_simulated_secret_falls_back_to_the_deprecated_key(): void
    {
        [, , $type] = $this->publishedEvent();
        config(['tickabo.payments.drivers.simulated.secret' => null, 'tickabo.payments.simulated.secret' => bin2hex(random_bytes(32))]);
        $this->useDriver('simulated');

        $order = $this->order($this->user(Role::CUSTOMER), $type);
        $this->payCallback($order)->assertJson(['outcome' => 'paid']);

        // Neither key set: callbacks are rejected (never accepted unsigned).
        config(['tickabo.payments.simulated.secret' => null]);
        $this->useDriver('simulated');
        $order2 = $this->order($this->user(Role::CUSTOMER), $type);
        $p = Payment::query()->where('order_id', $order2->id)->first();
        $payload = ['event_id' => 'e', 'payment_ref' => $p->provider_payment_ref, 'status' => 'succeeded', 'amount_minor' => $p->amount_minor, 'currency' => 'BDT', 'timestamp' => time()];
        $this->postJson('/api/payments/simulated/callback', $payload, [SimulatedPaymentGateway::SIGNATURE_HEADER => SimulatedPaymentGateway::signatureFor($payload, '')])->assertStatus(400);
    }

    public function test_simulated_declares_its_capabilities(): void
    {
        $sim = app(PaymentGatewayManager::class)->driver('simulated');
        $this->assertSame([false, true, 'simulated'], [$sim->supportsRefunds(), $sim->supportsServerVerification(), $sim->flow()]);
        $this->assertSame('simulated', app(PaymentGateway::class)->name());
    }

    public function test_refunds_consult_the_payments_own_driver_capability(): void
    {
        $admin = $this->user(Role::SUPER_ADMIN);
        [, , $type] = $this->publishedEvent(capacity: 20);

        // Simulated (v1): no provider refund, manual record. Same behaviour as before.
        [$t1] = $this->paidTicket($type);
        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/orders/'.Order::find($t1->order_id)->public_code.'/refund', ['reason' => 'v1 manual'])
            ->assertOk()->assertJsonPath('data.refund_mode', 'manual_record')->assertJsonPath('data.status', 'refunded');

        // A gateway that declares no refund support: the provider is never asked.
        $this->useDriver('fakepay', ['fakepay' => $this->fakeBlock()]);
        [$o2] = $this->buy($type);
        $this->confirmAtProvider($o2);
        $this->fakeCallback('fakepay', $o2)->assertJson(['outcome' => 'paid']);
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/orders/{$o2->public_code}/refund", ['reason' => 'no provider refunds'])
            ->assertOk()->assertJsonPath('data.refund_mode', 'manual_record');
        $this->assertSame([], FakeRefundingGateway::$calls);

        // A gateway that does: called once, idempotency key = payment id; a second refund is refused before any call.
        $this->useDriver('fakerefund', ['fakerefund' => $this->fakeBlock(['class' => FakeRefundingGateway::class, 'name' => 'fakerefund', 'refunds' => true])]);
        [$o3] = $this->buy($type);
        $this->confirmAtProvider($o3);
        $this->fakeCallback('fakerefund', $o3)->assertJson(['outcome' => 'paid']);
        $p3 = Payment::query()->where('order_id', $o3->id)->first();
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/orders/{$o3->public_code}/refund", ['reason' => 'provider refund'])
            ->assertOk()->assertJsonPath('data.refund_mode', 'gateway');
        $this->assertSame([['refund:'.$p3->id, $p3->amount_minor]], FakeRefundingGateway::$calls);
        $meta = json_decode(DB::table('audit_logs')->where('action', 'order.refunded')->where('resource_id', $o3->id)->value('metadata'), true);
        $this->assertSame(['gateway', 'fakerefund'], [$meta['refund_mode'], $meta['provider']]);
        $this->assertNotEmpty($meta['provider_refund_ref']);
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/orders/{$o3->public_code}/refund", ['reason' => 'again'])->assertStatus(422);
        $this->assertCount(1, FakeRefundingGateway::$calls);

        // Provider refuses: everything rolls back, order stays paid, tickets stay valid.
        FakeRefundingGateway::$fail = true;
        [$o4] = $this->buy($type);
        $this->confirmAtProvider($o4);
        $this->fakeCallback('fakerefund', $o4)->assertJson(['outcome' => 'paid']);
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/orders/{$o4->public_code}/refund", ['reason' => 'will fail'])->assertStatus(422);
        $this->assertSame(Order::STATUS_PAID, $o4->fresh()->status);
        $this->assertSame([Ticket::STATUS_ISSUED], Ticket::query()->where('order_id', $o4->id)->pluck('status')->unique()->values()->all());

        // The driver that took the money is no longer registered: refused, nothing changes.
        config(['tickabo.payments.drivers.fakerefund' => null]);
        $this->useDriver('simulated');
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/orders/{$o4->public_code}/refund", ['reason' => 'driver gone'])
            ->assertStatus(422)->assertJsonValidationErrors('order');
        $this->assertSame(Order::STATUS_PAID, $o4->fresh()->status);
    }

    public function test_every_payment_records_the_driver_that_created_it(): void
    {
        [, , $type] = $this->publishedEvent(capacity: 20);
        $this->order($this->user(Role::CUSTOMER), $type);
        $this->useDriver('fakepay', ['fakepay' => $this->fakeBlock()]);
        $this->buy($type);
        $this->buy($type);

        $this->assertSame(['fakepay' => 2, 'simulated' => 1], Payment::query()->selectRaw('provider, count(*) as n')->groupBy('provider')->orderBy('provider')->pluck('n', 'provider')->map(fn ($n) => (int) $n)->all());
        // (TestCase::tearDown also checks this after every test in the suite.)
    }
}
