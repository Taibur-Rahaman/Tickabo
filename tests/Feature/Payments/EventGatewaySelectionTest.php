<?php

namespace Tests\Feature\Payments;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\EventPaymentGateway;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Payments\Drivers\FakePayStationGateway;
use App\Modules\Orders\Payments\Drivers\PayStationGateway;
use App\Modules\Orders\Payments\PaymentGateway;
use App\Modules\Orders\Payments\PaymentGatewayManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\Payments\FakeGateway;
use Tests\TestCase;

/**
 * Task 27 (OD-034): per-event gateway selection. PayStation is the real driver against Http::fake(); "testpay" is a
 * configured test double (FakeGateway) added to the catalog the way a future gateway would be. No real credentials.
 */
class EventGatewaySelectionTest extends TestCase
{
    use RefreshDatabase;

    private string $testpaySecret;

    protected function setUp(): void
    {
        parent::setUp();
        FakeGateway::reset();
        $this->testpaySecret = bin2hex(random_bytes(32));
        config([
            'app.url' => 'https://tickabo.test',
            'tickabo.payments.drivers.paystation' => [
                'class' => PayStationGateway::class, 'merchant_id' => 'test-merchant', 'password' => 'test-password-not-real',
                'base_url' => 'https://sandbox.paystation.com.bd', 'timeout_seconds' => 5,
            ],
            'tickabo.payments.drivers.testpay' => ['class' => FakeGateway::class, 'secret' => $this->testpaySecret, 'name' => 'testpay', 'merchant_id' => 'test-tp', 'password' => 'test-tp-password-not-real'],
            'tickabo.payments.gateways.testpay' => [
                'display_name' => 'TestPay', 'driver' => true, 'class' => FakeGateway::class, 'credential_labels' => [],
                'credentials_per_mode' => true, 'sandbox_base_url' => 'https://sandbox.testpay.invalid', 'live_base_url' => 'https://live.testpay.invalid',
                'allowed_hosts' => ['sandbox.testpay.invalid', 'live.testpay.invalid'], 'production_host' => 'live.testpay.invalid', 'test_connection' => null,
            ],
        ]);
        $this->app->forgetInstance(PaymentGatewayManager::class);
        $this->app->forgetInstance(PaymentGateway::class);
        Http::preventStrayRequests();
        Http::fake(['sandbox.paystation.com.bd/initiate-payment' => fn (HttpRequest $r) => Http::response([
            'status_code' => '200', 'status' => 'success', 'payment_amount' => (string) $r['payment_amount'], 'invoice_number' => $r['invoice_number'],
            'payment_url' => 'https://sandbox.paystation.com.bd/checkout/'.$r['invoice_number'],
        ])]);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    private function buy(TicketType $type, ?string $gateway = null, int $qty = 1)
    {
        $body = ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $type->id, 'quantity' => $qty]]] + ($gateway ? ['gateway' => $gateway] : []);

        return $this->as($this->user(Role::CUSTOMER))->postJson('/api/orders', $body);
    }

    private function nothingWritten(TicketType $type): void
    {
        $this->assertSame(0, $type->fresh()->reserved_quantity);
        $this->assertSame(0, Order::query()->where('event_id', $type->event_id)->count());
    }

    public function test_each_event_offers_only_its_own_gateways_and_payments_record_the_choice(): void
    {
        [$a, , $typeA] = $this->publishedEvent();
        [$b, , $typeB] = $this->publishedEvent();
        $this->offerGateways($a, 'paystation', 'testpay');
        $this->offerGateways($b, 'paystation');

        $this->getJson("/api/events/{$a->public_code}")->assertOk()
            ->assertJsonPath('data.payment_gateways', [['key' => 'paystation', 'name' => 'PayStation'], ['key' => 'testpay', 'name' => 'TestPay']]);
        $this->getJson("/api/events/{$b->public_code}")->assertJsonPath('data.payment_gateways', [['key' => 'paystation', 'name' => 'PayStation']]);
        $listed = collect($this->getJson('/api/events')->assertOk()->json('data'))->keyBy('public_code');
        $this->assertSame(['paystation', 'testpay'], array_column($listed[$a->public_code]['payment_gateways'], 'key'));
        $this->assertSame(['paystation'], array_column($listed[$b->public_code]['payment_gateways'], 'key'));
        $this->assertStringNotContainsString('test-merchant', json_encode($listed));

        // A: two gateways and no choice → 422 listing both, before anything is reserved.
        $this->buy($typeA)->assertUnprocessable()->assertJsonPath('reason', 'gateway_required')
            ->assertJsonPath('offered_gateways', ['paystation', 'testpay'])->assertJsonValidationErrors('gateway');
        $this->nothingWritten($typeA);

        // A: the customer picks testpay; the payment row records it and its callback resolves by that provider.
        $res = $this->buy($typeA, 'testpay')->assertCreated();
        $payment = Payment::query()->where('order_id', Order::query()->where('public_code', $res->json('data.public_code'))->value('id'))->firstOrFail();
        $this->assertSame('testpay', $payment->provider);
        FakeGateway::$ledger[$payment->provider_payment_ref]['status'] = 'paid';
        [$body, $sig] = (new FakeGateway($this->testpaySecret, 'testpay'))->signedCallback($payment->provider_payment_ref);
        $this->call('POST', '/api/payments/testpay/callback', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_FAKE_SIGNATURE' => $sig], $body)
            ->assertOk()->assertJson(['outcome' => 'paid']);

        // B: exactly one gateway → used without a choice. A gateway B does not offer → 422, nothing reserved.
        $this->buy($typeB)->assertCreated();
        $this->assertSame('paystation', Payment::query()->whereIn('order_id', Order::query()->where('event_id', $b->id)->select('id'))->value('provider'));
        $before = $typeB->fresh()->reserved_quantity;
        $this->buy($typeB, 'testpay')->assertUnprocessable()->assertJsonPath('reason', 'gateway_not_offered')->assertJsonPath('offered_gateways', ['paystation']);
        $this->buy($typeB, 'simulated')->assertUnprocessable()->assertJsonPath('reason', 'gateway_not_offered');
        $this->buy($typeB, 'Not A Key!')->assertUnprocessable()->assertJsonValidationErrors('gateway');
        $this->assertSame($before, $typeB->fresh()->reserved_quantity);
    }

    public function test_no_gateway_means_no_paid_checkout_while_free_orders_still_work(): void
    {
        config(['tickabo.payments.driver' => 'paystation']); // even with a real PAYMENT_DRIVER: no fallback
        $this->app->forgetInstance(PaymentGatewayManager::class);
        $org = $this->organizer();
        [$event, , $paid] = $this->publishedEvent($org);
        $this->buy($paid)->assertUnprocessable()->assertJsonPath('reason', 'no_gateway_for_event')
            ->assertJsonPath('message', 'No payment gateway is enabled for this event.');
        $this->buy($paid, 'paystation')->assertUnprocessable()->assertJsonPath('reason', 'gateway_not_offered');
        $this->nothingWritten($paid);
        $this->assertCount(0, Http::recorded());

        $free = TicketType::create(['event_id' => $event->id, 'name' => 'Guest', 'price_minor' => 0, 'currency' => 'BDT',
            'total_quantity' => 5, 'max_per_order' => 2, 'status' => 'on_sale', 'is_complimentary' => true]);
        $this->buy($free)->assertCreated()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.payment', null);
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_unregistered_disabled_and_slot_gateways_are_never_offered(): void
    {
        $admin = $this->user(Role::SUPER_ADMIN);
        [$event, , $type] = $this->publishedEvent();
        $this->as($admin)->putJson("/api/admin/events/{$event->id}/payment-gateways", ['gateways' => ['paystation', 'sslcommerz']])
            ->assertUnprocessable()->assertJsonValidationErrors('gateways');
        $this->as($admin)->putJson("/api/admin/events/{$event->id}/payment-gateways", ['gateways' => ['eps']])->assertUnprocessable();

        // Even a stale row for a slot is never offered or accepted.
        $this->offerGateways($event, 'paystation', 'sslcommerz');
        $this->getJson("/api/events/{$event->public_code}")->assertJsonPath('data.payment_gateways', [['key' => 'paystation', 'name' => 'PayStation']]);
        $this->buy($type, 'sslcommerz')->assertUnprocessable()->assertJsonPath('reason', 'gateway_not_offered');
        $this->assertFalse(app(PaymentGatewayManager::class)->has('sslcommerz'));
        $this->as($admin)->getJson('/api/admin/payment-gateways')->assertJsonPath('data.1.key', 'sslcommerz')->assertJsonPath('data.1.state', 'not_configured');

        // Globally disabled: not offered any more, but an in-flight payment still completes through its own callback.
        $this->buy($type)->assertCreated();
        $this->as($admin)->putJson('/api/admin/payment-gateways/paystation', ['enabled' => false])->assertOk()->assertJsonPath('data.enabled', false);
        $this->getJson("/api/events/{$event->public_code}")->assertJsonPath('data.payment_gateways', []);
        $this->getJson('/api/events')->assertJsonPath('data.0.payment_gateways', []);
        $this->buy($type)->assertUnprocessable()->assertJsonPath('reason', 'no_gateway_for_event');
        $this->assertTrue(app(PaymentGatewayManager::class)->has('paystation'), 'callbacks still resolve');
        $this->getJson('/api/payments/paystation/callback?invoice_number=OR-AAAAAAAAAA')->assertStatus(400); // verified, not 404
    }

    public function test_organizer_sets_own_events_gateways_others_get_404_and_changes_are_audited(): void
    {
        $org = $this->organizer();
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $stranger = $this->user(Role::ORGANIZER, $this->organizer('Other')->id);
        [$event] = $this->publishedEvent($org);

        $this->as($owner)->getJson("/api/organizer/events/{$event->id}/payment-gateways")->assertOk()
            ->assertJsonPath('data.selected', [])->assertJsonPath('data.offered', [])
            ->assertJsonPath('data.available', [['key' => 'paystation', 'name' => 'PayStation'], ['key' => 'testpay', 'name' => 'TestPay']]);
        $this->as($owner)->putJson("/api/organizer/events/{$event->id}/payment-gateways", ['gateways' => ['paystation', 'testpay']])->assertOk()
            ->assertJsonPath('data.added', ['paystation', 'testpay'])->assertJsonPath('data.offered.1.key', 'testpay');
        $this->as($owner)->putJson("/api/organizer/events/{$event->id}/payment-gateways", ['gateways' => ['testpay']])->assertOk()
            ->assertJsonPath('data.removed', ['paystation'])->assertJsonPath('data.added', []);
        $this->as($owner)->putJson("/api/organizer/events/{$event->id}/payment-gateways", ['gateways' => ['bkash']])->assertUnprocessable();
        $this->as($owner)->putJson("/api/organizer/events/{$event->id}/payment-gateways", [])->assertUnprocessable()->assertJsonValidationErrors('gateways');
        $this->as($owner)->putJson("/api/organizer/events/{$event->id}/payment-gateways", ['gateways' => []])->assertOk()->assertJsonPath('data.selected', []);

        $this->as($stranger)->getJson("/api/organizer/events/{$event->id}/payment-gateways")->assertNotFound();
        $this->as($stranger)->putJson("/api/organizer/events/{$event->id}/payment-gateways", ['gateways' => ['paystation']])->assertNotFound();
        $this->as($this->user(Role::CUSTOMER))->putJson("/api/organizer/events/{$event->id}/payment-gateways", ['gateways' => ['paystation']])->assertNotFound();
        $this->as($owner)->putJson("/api/admin/events/{$event->id}/payment-gateways", ['gateways' => ['paystation']])->assertForbidden();

        $admin = $this->user(Role::SUPER_ADMIN);
        $this->as($admin)->putJson("/api/admin/events/{$event->id}/payment-gateways", ['gateways' => ['paystation']])->assertOk()
            ->assertJsonPath('data.selected', [['key' => 'paystation', 'name' => 'PayStation']]);

        $rows = DB::table('audit_logs')->where('action', 'event.payment_gateways.updated')->orderBy('id')->get();
        $this->assertSame([$owner->id, $owner->id, $owner->id, $admin->id], $rows->pluck('actor_user_id')->all());
        $this->assertSame(['event_id' => $event->id, 'added' => [], 'removed' => ['paystation']], json_decode($rows[1]->metadata, true));
        $this->assertSame(['paystation'], EventPaymentGateway::query()->where('event_id', $event->id)->pluck('gateway')->all());
        $this->assertStringNotContainsString('test-password-not-real', json_encode(DB::table('audit_logs')->get()));
    }

    public function test_a_paid_event_cannot_be_published_without_a_gateway_but_a_free_one_can(): void
    {
        config(['tickabo.payments.driver' => 'paystation']);
        $this->app->forgetInstance(PaymentGatewayManager::class);
        $org = $this->organizer();
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $draft = function (int $price) use ($org) {
            $event = Event::create(['organizer_id' => $org->id, 'title' => 'Draft', 'starts_at' => now()->addDays(5), 'ends_at' => now()->addDays(5)->addHours(3)]);
            TicketType::create(['event_id' => $event->id, 'name' => 'T', 'price_minor' => $price, 'currency' => 'BDT', 'total_quantity' => 10,
                'max_per_order' => 2, 'status' => 'on_sale', 'is_complimentary' => $price === 0,
                'sale_starts_at' => now()->subDay(), 'sale_ends_at' => now()->addDays(4)]);
            // Phase 3A BASE gates: publish needs at least one active gate.
            Gate::create(['event_id' => $event->id, 'name' => 'Gate A', 'status' => 'active']);

            return $event;
        };

        $paid = $draft(50000);
        $this->bindGates($owner, $paid, 'Gate B'); // OD-049: bound first, so the refusal below is the gateway error
        $this->as($owner)->postJson("/api/organizer/events/{$paid->id}/publish")->assertUnprocessable()->assertJsonValidationErrors('payment_gateways');
        $this->assertSame(Event::STATUS_DRAFT, $paid->fresh()->status);
        $this->as($owner)->putJson("/api/organizer/events/{$paid->id}/payment-gateways", ['gateways' => ['paystation']])->assertOk();
        $this->requestAndApprove($owner, $paid);
        $this->as($owner)->postJson("/api/organizer/events/{$paid->id}/publish")->assertOk()->assertJsonPath('data.status', 'published');

        $free = $draft(0);
        $this->requestAndApprove($owner, $free);
        $this->bindGates($owner, $free, 'Gate B'); // OD-049 (distinct name: the draft already created 'Gate A')
        $this->as($owner)->postJson("/api/organizer/events/{$free->id}/publish")->assertOk()->assertJsonPath('data.status', 'published');
    }

    public function test_the_fake_demo_gateway_is_selectable_only_while_registered(): void
    {
        $org = $this->organizer();
        $owner = $this->user(Role::ORGANIZER, $org->id);
        [$event] = $this->publishedEvent($org);
        $this->as($owner)->putJson("/api/organizer/events/{$event->id}/payment-gateways", ['gateways' => ['fake']])->assertUnprocessable();

        config(['tickabo.payments.drivers.fake' => ['class' => FakePayStationGateway::class, 'merchant_id' => 'demo-merchant', 'password' => 'demo-password',
            'enabled_in_production' => false]]);
        $this->as($owner)->putJson("/api/organizer/events/{$event->id}/payment-gateways", ['gateways' => ['paystation', 'fake']])->assertOk()
            ->assertJsonPath('data.offered', [['key' => 'paystation', 'name' => 'PayStation'], ['key' => 'fake', 'name' => 'Demo payment (fake PayStation)']]);
        $fake = collect($this->as($this->user(Role::SUPER_ADMIN))->getJson('/api/admin/payment-gateways')->json('data'))->keyBy('key')['fake'];
        $this->assertSame(['demo', false, true], [$fake['kind'], $fake['editable'], $fake['enabled']]);
        $this->as($this->user(Role::SUPER_ADMIN))->putJson('/api/admin/payment-gateways/fake', ['enabled' => false])->assertUnprocessable()->assertJsonPath('reason', 'not_editable');

        config(['tickabo.payments.drivers.fake' => null]);
        $this->getJson("/api/events/{$event->public_code}")->assertJsonPath('data.payment_gateways', [['key' => 'paystation', 'name' => 'PayStation']]);
    }

    public function test_legacy_backfill_gives_existing_events_the_current_real_gateway_only(): void
    {
        [$e1] = $this->publishedEvent();
        [$e2] = $this->publishedEvent();
        $migration = require database_path('migrations/2026_11_26_000200_create_payment_gateway_settings_tables.php');
        $backfill = (new \ReflectionMethod($migration, 'backfill'));

        foreach (['simulated', 'fake', 'eps'] as $driver) { // not real, or real but not configured
            config(['tickabo.payments.driver' => $driver]);
            $backfill->invoke($migration);
            $this->assertSame(0, EventPaymentGateway::query()->count(), $driver);
        }

        config(['tickabo.payments.driver' => 'paystation']);
        $backfill->invoke($migration);
        $this->assertSame(2, EventPaymentGateway::query()->where('gateway', 'paystation')->count());
        $this->assertEqualsCanonicalizing([$e1->id, $e2->id], EventPaymentGateway::query()->pluck('event_id')->all());
        $this->getJson("/api/events/{$e1->public_code}")->assertJsonPath('data.payment_gateways.0.key', 'paystation');
    }
}
