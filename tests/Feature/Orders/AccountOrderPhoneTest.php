<?php

namespace Tests\Feature\Orders;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Payments\Drivers\FakePayStationGateway;
use App\Modules\Orders\Services\OrderContact;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * OD-043: a phone number is mandatory at ticket purchase. Guest checkout already required it;
 * this covers the account path: POST /api/orders requires buyer.phone (same BdMobile rule as
 * guest checkout), stores it per order in contact_phone, sends the buyer's own number to the
 * payment provider, and the drivers refuse an order that has none. No fallback number anywhere.
 */
class AccountOrderPhoneTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://tickabo.test';

    private Event $event;

    private TicketType $paid;

    private TicketType $free;

    protected function setUp(): void
    {
        parent::setUp();
        $org = $this->organizer();
        [$this->event, , $this->paid] = $this->publishedEvent($org, capacity: 50);
        $this->free = TicketType::create([
            'event_id' => $this->event->id, 'name' => 'Guest list', 'price_minor' => 0, 'is_complimentary' => true, 'currency' => 'BDT',
            'total_quantity' => 50, 'max_per_order' => 4, 'status' => 'on_sale',
        ]);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    private function buy(User $customer, TicketType $type, array $extra = [])
    {
        return $this->as($customer)->postJson('/api/orders',
            ['items' => [['ticket_type_id' => $type->id, 'quantity' => 1]]] + $extra);
    }

    public function test_account_order_without_a_phone_is_refused(): void
    {
        $customer = $this->user(Role::CUSTOMER);

        $this->buy($customer, $this->paid)->assertStatus(422)->assertJsonValidationErrors('buyer.phone');
        $this->assertSame(0, Order::query()->count());
    }

    public function test_account_order_with_an_invalid_phone_is_refused(): void
    {
        $customer = $this->user(Role::CUSTOMER);

        $this->buy($customer, $this->paid, ['buyer' => ['phone' => '0123']])->assertStatus(422)->assertJsonValidationErrors('buyer.phone');
        $this->buy($customer, $this->paid, ['buyer' => ['phone' => 'not a number']])->assertStatus(422)->assertJsonValidationErrors('buyer.phone');
        $this->assertSame(0, Order::query()->count());
    }

    public function test_account_order_with_a_valid_phone_stores_it_normalized(): void
    {
        $customer = $this->user(Role::CUSTOMER);

        $code = $this->buy($customer, $this->paid, ['buyer' => ['phone' => '+880 1712-345678']])
            ->assertCreated()->json('data.public_code');

        $order = Order::query()->where('public_code', $code)->firstOrFail();
        $this->assertSame($customer->id, $order->user_id);
        $this->assertSame('01712345678', $order->contact_phone);
        $this->assertNull($order->buyer_name);
        $this->assertNull($order->buyer_email);
        $this->assertNull($order->buyer_phone);
        $this->assertSame('01712345678', OrderContact::of($order)->phone);
    }

    public function test_a_free_account_order_needs_a_phone_too(): void
    {
        $customer = $this->user(Role::CUSTOMER);

        $this->buy($customer, $this->free)->assertStatus(422)->assertJsonValidationErrors('buyer.phone');
        $code = $this->buy($customer, $this->free, ['buyer' => ['phone' => '8801712345678']])
            ->assertCreated()->json('data.public_code');

        $order = Order::query()->where('public_code', $code)->firstOrFail();
        $this->assertSame(Order::STATUS_PAID, $order->status);
        $this->assertSame('01712345678', $order->contact_phone);
    }

    public function test_the_buyers_own_phone_reaches_the_payment_provider(): void
    {
        config(['app.url' => self::ORIGIN]);
        config(['tickabo.payments.drivers.fake' => [
            'class' => FakePayStationGateway::class, 'merchant_id' => 'demo-merchant', 'password' => 'demo-password',
            'base_url' => null, 'timeout_seconds' => 5, 'enabled_in_production' => false,
        ], 'tickabo.payments.driver' => 'fake']);
        $this->app->forgetInstance(\App\Modules\Orders\Payments\PaymentGatewayManager::class);
        $this->app->forgetInstance(\App\Modules\Orders\Payments\PaymentGateway::class);
        Http::fake(function (HttpRequest $r) {
            if (FakePayStationGateway::originOf($r->url()) !== self::ORIGIN) {
                throw new \RuntimeException('Outgoing request to a non-app host: '.$r->url());
            }
            $path = (string) parse_url($r->url(), PHP_URL_PATH).(($q = parse_url($r->url(), PHP_URL_QUERY)) ? '?'.$q : '');
            $server = ['HTTPS' => 'on', 'HTTP_HOST' => 'tickabo.test'];
            foreach ($r->headers() as $name => $values) {
                $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = implode(', ', $values);
            }
            $server['CONTENT_TYPE'] = $r->header('Content-Type')[0] ?? 'application/x-www-form-urlencoded';
            $res = $this->call($r->method(), $path, $r->method() === 'GET' ? [] : $r->data(), [], [], $server);

            return Http::response($res->getContent(), $res->getStatusCode(), array_map(fn ($v) => implode(', ', $v), $res->headers->all()));
        });

        $customer = $this->user(Role::CUSTOMER);
        $this->buy($customer, $this->paid, ['buyer' => ['phone' => '01712-345678']])->assertCreated();

        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/initiate-payment') && $r['cust_phone'] === '01712345678');
    }

    public function test_a_driver_refuses_an_order_with_no_phone(): void
    {
        config(['app.url' => self::ORIGIN]);
        $customer = $this->user(Role::CUSTOMER);
        // A free order never initiates at creation, so it can exist without a phone — the driver
        // still refuses it when asked to start a payment for it.
        $order = app(\App\Modules\Orders\Services\OrderService::class)->create($customer, [$this->free->id => 1]);
        $this->assertNull($order->contact_phone);

        $driver = FakePayStationGateway::fromConfig([
            'merchant_id' => 'demo-merchant', 'password' => 'demo-password', 'base_url' => null, 'timeout_seconds' => 5,
        ]);
        try {
            $driver->initiate($order);
            $this->fail('expected a buyer.phone refusal');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('buyer.phone', $e->errors());
        }
    }
}
