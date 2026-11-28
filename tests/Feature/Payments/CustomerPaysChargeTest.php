<?php

namespace Tests\Feature\Payments;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Organizer;
use App\Modules\Identity\Models\Role;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Payments\Drivers\PayStationGateway;
use App\Modules\Orders\Payments\GatewaySettings;
use App\Modules\Orders\Payments\PaymentGateway;
use App\Modules\Orders\Payments\PaymentGatewayManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * OD-045: the PayStation gateway charge is paid by the CUSTOMER (pay_with_charge = 1),
 * not the platform. The driver default and the env default are both true now; a Super Admin
 * can still switch it off per gateway from the admin panel (explicit false still sends 0).
 * The provider is Http::fake() only (stray requests are refused); every credential here is
 * an obviously fake placeholder, never a published sandbox value.
 */
class CustomerPaysChargeTest extends TestCase
{
    use RefreshDatabase;

    private const MERCHANT = 'test-merchant-0001';

    private const PASSWORD = 'test-password-not-real';

    private const SANDBOX = 'https://sandbox.paystation.com.bd';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://tickabo.test']);
        $this->fakeProvider();
    }

    /** @return array{0: Event, 1: mixed, 2: TicketType, 3: mixed} */
    protected function publishedEvent(?Organizer $org = null, int $capacity = 100, int $priceMinor = 50000): array
    {
        $built = parent::publishedEvent($org, $capacity, $priceMinor);
        $this->offerGateways($built[0], 'paystation');

        return $built;
    }

    private function block(array $over = []): array
    {
        return array_merge([
            'class' => PayStationGateway::class,
            'merchant_id' => self::MERCHANT, 'password' => self::PASSWORD, 'base_url' => self::SANDBOX,
            'allowed_hosts' => ['sandbox.paystation.com.bd', 'api.paystation.com.bd'], 'production_host' => 'api.paystation.com.bd',
            'customer_phone_fallback' => '01000000000', 'timeout_seconds' => 5,
        ], $over);
    }

    private function register(array $over = []): void
    {
        config(['tickabo.payments.drivers.paystation' => $this->block($over), 'tickabo.payments.driver' => 'paystation']);
        $this->app->forgetInstance(PaymentGatewayManager::class);
        $this->app->forgetInstance(PaymentGateway::class);
    }

    private function fakeProvider(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'sandbox.paystation.com.bd/initiate-payment' => fn (HttpRequest $r) => Http::response([
                'status_code' => '200', 'status' => 'success', 'message' => 'Payment Link Created Successfully.',
                'payment_amount' => (string) $r['payment_amount'], 'invoice_number' => $r['invoice_number'],
                'payment_url' => self::SANDBOX.'/checkout/'.$r['invoice_number'],
            ]),
        ]);
    }

    private function buy(TicketType $type, int $qty = 1): array
    {
        // buyer.phone is required on the OD-043 tree and ignored on the pre-OD-043 base,
        // so this buy works on both sides of that merge.
        $res = $this->actingAs($this->user(Role::CUSTOMER), 'sanctum')
            ->postJson('/api/orders', ['items' => [['ticket_type_id' => $type->id, 'quantity' => $qty]],
                'buyer' => ['phone' => '01712345678']]);
        $this->app['auth']->forgetGuards();

        return [$res->json('data.public_code') ? Order::query()->where('public_code', $res->json('data.public_code'))->first() : null, $res];
    }

    public function test_charge_defaults_to_customer_pays(): void
    {
        // No customer_pays_charge key anywhere: the driver default (OD-045) is customer-pays.
        $this->register();
        [, , $type] = $this->publishedEvent(capacity: 10); // 500 taka
        [$order, $res] = $this->buy($type, 2);
        $res->assertCreated();

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::SANDBOX.'/initiate-payment'
            && $r['invoice_number'] === $order->public_code && (int) $r['pay_with_charge'] === 1);
    }

    public function test_explicit_false_still_sends_zero(): void
    {
        // A Super Admin can still switch it off per gateway; the driver obeys the explicit value.
        $this->register(['customer_pays_charge' => false]);
        [, , $type] = $this->publishedEvent(capacity: 10); // 500 taka
        [$order, $res] = $this->buy($type, 2);
        $res->assertCreated();

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::SANDBOX.'/initiate-payment'
            && $r['invoice_number'] === $order->public_code && (int) $r['pay_with_charge'] === 0);
    }

    public function test_config_file_defaults_customer_pays_charge_to_true(): void
    {
        // The shipped config default (env var unset) is true, and .env.example ships the same
        // value plus the verified display/reference charge percent (OD-045). The config file is
        // read as text on purpose: env() is backed by the immutable Dotenv repository built at
        // boot, so no test can re-evaluate the env() default at runtime.
        $config = file_get_contents(config_path('tickabo.php'));
        $this->assertStringContainsString("'customer_pays_charge' => (bool) env('PAYSTATION_CUSTOMER_PAYS_CHARGE', true)", $config);

        $example = file_get_contents(base_path('.env.example'));
        $this->assertStringContainsString('PAYSTATION_CUSTOMER_PAYS_CHARGE=true', $example);
        $this->assertStringContainsString('PAYSTATION_CHARGE_PERCENT=1.84', $example);
    }

    public function test_admin_panel_effective_config_defaults_to_customer_pays(): void
    {
        // No DB row: the panel's effective config follows the shipped env default (true),
        // and the detail response shows it.
        $this->register(['customer_pays_charge' => true]);
        $settings = app(GatewaySettings::class);

        $this->assertTrue($settings->effectiveConfig('paystation')['customer_pays_charge']);
        $this->assertTrue($settings->describe('paystation', true)['customer_pays_charge']);
    }
}
