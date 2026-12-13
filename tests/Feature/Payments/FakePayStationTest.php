<?php

namespace Tests\Feature\Payments;

use App\Modules\Identity\Models\Role;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Payments\Drivers\FakePayStationGateway;
use App\Modules\Orders\Payments\InvalidPaymentDriver;
use App\Modules\Orders\Payments\PaymentGateway;
use App\Modules\Orders\Payments\PaymentGatewayManager;
use App\Modules\Orders\Payments\UnknownPaymentDriver;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Task 20 (OD-033): the fake PayStation driver against the in-app fake provider. Outgoing HTTP from the driver
 * (and from the demo command) is handed to THIS app's kernel, exactly the routes a real server would hit;
 * every request's host is recorded, and anything not addressed to APP_URL's origin fails the test.
 */
class FakePayStationTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://tickabo.test';

    /** @var list<string> every URL the app tried to reach */
    private array $outgoing = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => self::ORIGIN]);
        $this->useFake();
        $this->routeOutgoingHttpIntoThisApp();
    }

    private function block(array $over = []): array
    {
        return array_merge([
            'class' => FakePayStationGateway::class, 'merchant_id' => 'demo-merchant', 'password' => 'demo-password',
            'base_url' => null, 'timeout_seconds' => 5, 'enabled_in_production' => false,
        ], $over);
    }

    private function useFake(array $over = [], string $active = 'fake'): void
    {
        config(['tickabo.payments.drivers.fake' => $this->block($over), 'tickabo.payments.driver' => $active]);
        $this->app->forgetInstance(PaymentGatewayManager::class);
        $this->app->forgetInstance(PaymentGateway::class);
    }

    private function routeOutgoingHttpIntoThisApp(): void
    {
        Http::fake(function (HttpRequest $r) {
            $this->outgoing[] = $r->url();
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
    }

    private function buy(TicketType $type, int $qty = 1): array
    {
        $res = $this->actingAs($this->user(Role::CUSTOMER), 'sanctum')->postJson('/api/orders', ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $type->id, 'quantity' => $qty]]]);
        $this->app['auth']->forgetGuards();

        return [Order::query()->where('public_code', $res->json('data.public_code'))->first(), $res];
    }

    /** The demo checkout page, as the customer's browser. */
    private function openCheckout(string $url)
    {
        return $this->get(substr($url, strlen(self::ORIGIN)));
    }

    /** Click Pay/Fail/Cancel; returns the URL the browser is sent back to. */
    private function choose(string $checkoutUrl, string $outcome, string $method = 'bkash'): string
    {
        parse_str((string) parse_url($checkoutUrl, PHP_URL_QUERY), $q);
        $res = $this->post((string) parse_url($checkoutUrl, PHP_URL_PATH), ['t' => $q['t'], 'outcome' => $outcome, 'method' => $method]);
        $res->assertRedirect();

        return (string) $res->headers->get('Location');
    }

    private function browserReturn(string $location)
    {
        $this->assertStringStartsWith(self::ORIGIN.'/api/payments/fake/callback?', $location);

        // §P: a plain browser GET, never getJson — the callback redirects, it does not answer JSON.
        return $this->get(substr($location, strlen(self::ORIGIN)));
    }

    /** §P: a browser return redirects; assert the Location header, never raw JSON. */
    private function assertBrowserRedirect(TestResponse $res, string $location): void
    {
        $res->assertRedirect();
        $this->assertSame($location, (string) $res->headers->get('Location'));
    }

    private function assertOnlyAppHostWasCalled(): void
    {
        $this->assertNotEmpty($this->outgoing);
        foreach ($this->outgoing as $url) {
            $this->assertSame(self::ORIGIN, FakePayStationGateway::originOf($url), $url);
            $this->assertStringNotContainsString('paystation.com.bd', $url);
        }
    }

    public function test_full_demo_flow_pay_then_tickets_with_only_in_app_calls(): void
    {
        [, , $type] = $this->publishedEvent(capacity: 10); // ৳500
        [$order, $res] = $this->buy($type, 2);
        $checkout = $res->assertCreated()->assertJsonPath('data.payment.provider', 'fake')->json('data.payment.redirect_url');
        $this->assertStringStartsWith(self::ORIGIN.'/api/fake-paystation/checkout/'.$order->public_code.'?t=', $checkout);
        $this->assertSame(['fake', $order->public_code], [Payment::query()->value('provider'), Payment::query()->value('provider_payment_ref')]);

        // The same form fields as the real call, to the fake provider.
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::ORIGIN.'/api/fake-paystation/initiate-payment'
            && $r['merchantId'] === 'demo-merchant' && $r['invoice_number'] === $order->public_code && (int) $r['payment_amount'] === 1000
            && $r['currency'] === 'BDT' && $r['callback_url'] === self::ORIGIN.'/api/payments/fake/callback' && $r['cust_phone'] === '01712345678');

        $page = $this->openCheckout($checkout)->assertOk()->assertHeader('Content-Security-Policy')->getContent();
        $this->assertStringContainsString('DEMO CHECKOUT', $page);
        $this->assertStringContainsString('No real money moves', $page);
        $this->assertStringContainsString($order->public_code, $page);
        $this->assertStringContainsString('৳1,000', $page);
        $this->assertStringNotContainsString('card number', strtolower($page));

        // Before acting, the status API says processing: a browser claiming success gets nothing.
        $this->getJson('/api/payments/fake/callback?status=Successful&invoice_number='.$order->public_code.'&trx_id=FAKE-HANDMADE01')->assertStatus(400);
        $this->assertSame(0, Ticket::query()->count());

        $back = $this->choose($checkout, 'pay');
        parse_str((string) parse_url($back, PHP_URL_QUERY), $hints);
        $this->assertSame(['Successful', $order->public_code], [$hints['status'], $hints['invoice_number']]);
        $this->assertMatchesRegularExpression('/^FAKE-[A-Z0-9]{12}$/', $hints['trx_id']);

        $this->assertBrowserRedirect($this->browserReturn($back), self::ORIGIN.'/account#tickets/'.$order->public_code);
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        $this->assertSame(2, Ticket::query()->where('order_id', $order->id)->count());
        $this->assertSame('trx:'.$hints['trx_id'], Payment::query()->value('last_provider_event_id'));
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::ORIGIN.'/api/fake-paystation/transaction-status'
            && $r->header('merchantId') === ['demo-merchant'] && $r['invoice_number'] === $order->public_code);

        // Repeats (browser again, then an IPN-style POST) are duplicates; the page stays decided.
        // §P: the repeated browser hit redirects to the ticket page, it does not show raw JSON.
        $this->assertBrowserRedirect($this->browserReturn($back), self::ORIGIN.'/account#tickets/'.$order->public_code);
        $this->postJson('/api/payments/fake/callback', ['invoice_number' => $order->public_code, 'trx_status' => 'Success'])->assertJson(['outcome' => 'duplicate']);
        $this->assertSame(2, Ticket::query()->where('order_id', $order->id)->count());
        $this->assertSame($back, $this->choose($checkout, 'fail'), 'a decided demo payment cannot be changed');
        $this->assertStringContainsString('already <strong>success</strong>', $this->openCheckout($checkout)->getContent());

        $this->assertOnlyAppHostWasCalled();
    }

    public function test_fail_releases_stock_and_cancel_leaves_the_order_pending_until_expiry(): void
    {
        [$event, , $type] = $this->publishedEvent(capacity: 5);
        [$failed, $r1] = $this->buy($type, 2);
        // §P: the failed browser return goes back to the checkout page it bought from.
        $this->assertBrowserRedirect(
            $this->browserReturn($this->choose($r1->json('data.payment.redirect_url'), 'fail', 'nagad')),
            self::ORIGIN.'/events/'.$event->public_code.'/checkout?payment=failed',
        );
        $this->assertSame(Order::STATUS_PAYMENT_FAILED, $failed->fresh()->status);
        $this->assertSame(0, $type->fresh()->reserved_quantity);

        [$canceled, $r2] = $this->buy($type, 2);
        $back = $this->choose($r2->json('data.payment.redirect_url'), 'cancel');
        parse_str((string) parse_url($back, PHP_URL_QUERY), $hints);
        $this->assertSame('Canceled', $hints['status']);
        $this->assertArrayNotHasKey('trx_id', $hints);
        // H-C1: "canceled" is not final, so nothing changes — but the browser is sent back to
        // checkout with an "unverified" notice, not left on raw JSON 400.
        $this->assertBrowserRedirect(
            $this->browserReturn($back),
            self::ORIGIN.'/events/'.$event->public_code.'/checkout?payment=unverified',
        );
        $this->assertSame([Order::STATUS_PENDING_PAYMENT, 2], [$canceled->fresh()->status, $type->fresh()->reserved_quantity]);

        $this->travel((int) config('tickabo.orders.reservation_ttl_minutes', 15) + 1)->minutes();
        $this->artisan('tickabo:expire-reservations')->assertSuccessful();
        $this->assertSame(0, $type->fresh()->reserved_quantity);
        $this->assertNotSame(Order::STATUS_PENDING_PAYMENT, $canceled->fresh()->status);
        $this->assertSame(0, Ticket::query()->count());
        $this->assertOnlyAppHostWasCalled();
    }

    public function test_tampered_or_mismatched_callbacks_are_refused(): void
    {
        [, , $type] = $this->publishedEvent();
        [$order, $res] = $this->buy($type);
        $back = $this->choose($res->json('data.payment.redirect_url'), 'pay');
        parse_str((string) parse_url($back, PHP_URL_QUERY), $ok);
        $cb = fn (array $p) => $this->getJson('/api/payments/fake/callback?'.http_build_query($p));

        $cb(['invoice_number' => 'OR-AAAAAAAAAA'] + $ok)->assertStatus(400);             // not our invoice
        $cb(['invoice_number' => "' OR 1=1"] + $ok)->assertStatus(400);                  // malformed
        $cb(['trx_id' => 'FAKE-SOMEONEELSE'] + $ok)->assertStatus(400);                  // trx_id differs from the provider's
        $cb($ok + ['currency' => 'USD'])->assertStatus(400);                             // wrong currency
        DB::table('fake_payment_transactions')->update(['payment_amount' => 499]);
        $cb($ok)->assertStatus(400);                                                     // provider confirms a different amount
        DB::table('fake_payment_transactions')->update(['payment_amount' => 500, 'trx_id' => 'REALLOOKING123']);
        $cb(['trx_id' => 'REALLOOKING123'] + $ok)->assertStatus(400);                    // a non-demo transaction id is never accepted
        $this->assertSame(0, Ticket::query()->count());
        $this->assertSame(Order::STATUS_PENDING_PAYMENT, $order->fresh()->status);

        DB::table('fake_payment_transactions')->update(['trx_id' => $ok['trx_id']]);
        // The real answer still completes it afterwards — and the browser is redirected to the ticket page (§P).
        $this->assertBrowserRedirect($this->browserReturn($back), self::ORIGIN.'/account#tickets/'.$order->public_code);
    }

    public function test_the_fake_provider_api_mirrors_paystation_responses(): void
    {
        $form = fn (array $over = []) => array_merge([
            'merchantId' => 'demo-merchant', 'password' => 'demo-password', 'invoice_number' => 'OR-ZZZZZZZZZZ', 'currency' => 'BDT',
            'payment_amount' => '500', 'pay_with_charge' => 0, 'reference' => 'OR-ZZZZZZZZZZ', 'cust_name' => 'Demo', 'cust_phone' => '01000000000',
            'cust_email' => 'demo@tickabo.test', 'callback_url' => self::ORIGIN.'/api/payments/fake/callback',
        ], $over);
        $init = fn (array $over = []) => $this->post('/api/fake-paystation/initiate-payment', $form($over), ['Accept' => 'application/json']);

        $init()->assertOk()->assertJsonPath('status_code', '200')->assertJsonPath('invoice_number', 'OR-ZZZZZZZZZZ')->assertJsonPath('payment_amount', '500');
        $init()->assertOk()->assertExactJson(['status_code' => '1008', 'status' => 'failed', 'message' => 'Duplicate invoice number.']);
        $init(['invoice_number' => 'OR-YYYYYYYYYY', 'password' => 'wrong'])->assertJsonPath('status_code', '2001');
        $init(['invoice_number' => 'OR-YYYYYYYYYY', 'payment_amount' => '500.50'])->assertJsonPath('status_code', '1001');
        $init(['invoice_number' => 'OR-YYYYYYYYYY', 'currency' => 'USD'])->assertJsonPath('status_code', '1001');
        $init(['invoice_number' => 'OR-YYYYYYYYYY', 'callback_url' => 'https://evil.example/cb'])->assertJsonPath('status_code', '1001');
        $init(['invoice_number' => 'OR-YYYYYYYYYY', 'cust_email' => ''])->assertJsonPath('status_code', '1001');
        $this->assertSame(1, DB::table('fake_payment_transactions')->count());

        $this->post('/api/fake-paystation/transaction-status', ['invoice_number' => 'OR-ZZZZZZZZZZ'], ['merchantId' => 'demo-merchant'])
            ->assertOk()->assertJsonPath('status_code', '200')->assertJsonPath('data.invoice_number', 'OR-ZZZZZZZZZZ')
            ->assertJsonPath('data.trx_status', 'processing')->assertJsonPath('data.trx_id', null)->assertJsonPath('data.payment_amount', '500');
        $this->post('/api/fake-paystation/transaction-status', ['invoice_number' => 'OR-ZZZZZZZZZZ'], ['merchantId' => 'someone'])->assertJsonPath('status_code', '2001');
        $this->post('/api/fake-paystation/transaction-status', ['invoice_number' => 'OR-NOPENOPENO'], ['merchantId' => 'demo-merchant'])->assertJsonPath('status_code', '2001');
    }

    public function test_the_checkout_page_only_serves_fake_payments_and_needs_its_link(): void
    {
        [, , $type] = $this->publishedEvent();
        [$order, $res] = $this->buy($type);
        $checkout = $res->json('data.payment.redirect_url');
        $this->get('/api/fake-paystation/checkout/'.$order->public_code.'?t=wrong')->assertNotFound();
        $this->get('/api/fake-paystation/checkout/'.$order->public_code)->assertNotFound();

        // A payment from another driver can never be "paid" here, even with a matching demo ledger row.
        $this->useFake([], 'simulated');
        $simOrder = $this->order($this->user(Role::CUSTOMER), $type);
        $simRef = Payment::query()->where('order_id', $simOrder->id)->value('provider_payment_ref');
        DB::table('fake_payment_transactions')->insert(['invoice_number' => $simRef, 'payment_amount' => 500, 'currency' => 'BDT', 'status' => 'processing',
            'callback_url' => self::ORIGIN.'/x', 'checkout_token_hash' => hash('sha256', 'tok'), 'created_at' => now(), 'updated_at' => now()]);
        $this->get('/api/fake-paystation/checkout/'.$simRef.'?t=tok')->assertNotFound();
        $this->post('/api/fake-paystation/checkout/'.$simRef, ['t' => 'tok', 'outcome' => 'pay', 'method' => 'card'])->assertNotFound();

        $this->openCheckout($checkout)->assertOk(); // the fake order still works after the switch
        $this->post((string) parse_url($checkout, PHP_URL_PATH), ['t' => explode('t=', $checkout)[1], 'outcome' => 'pay'])->assertStatus(422); // no method chosen
    }

    public function test_safe_by_default_registration_and_production_guard(): void
    {
        $sim = app(PaymentGatewayManager::class)->driver('fake');
        $this->assertSame(['fake', false, true, 'redirect'], [$sim->name(), $sim->supportsRefunds(), $sim->supportsServerVerification(), $sim->flow()]);

        // Production without the explicit flag: the driver refuses to boot and the provider is gone.
        $this->app['env'] = 'production';
        $this->useFake();
        try {
            app(PaymentGateway::class);
            $this->fail('fake must not boot in production without FAKE_PAYMENTS_ENABLED');
        } catch (InvalidPaymentDriver $e) {
            $this->assertStringContainsString('FAKE_PAYMENTS_ENABLED', $e->getMessage());
        }
        $this->post('/api/fake-paystation/initiate-payment', [])->assertNotFound();
        // Registered but not allowed to boot: the Task 8 callback controller refuses loudly (no fallback, nothing applied).
        $this->assertGreaterThanOrEqual(400, $this->getJson('/api/payments/fake/callback?invoice_number=OR-AAAAAAAAAA')->getStatusCode());
        $this->useFake(['enabled_in_production' => true]);
        $this->assertSame('fake', app(PaymentGateway::class)->name());
        $this->app['env'] = 'testing';

        // Not registered (the committed default): provider 404s, callback 404s, selecting it fails loudly.
        config(['tickabo.payments.drivers.fake' => null, 'tickabo.payments.driver' => 'simulated']);
        $this->app->forgetInstance(PaymentGatewayManager::class);
        $this->post('/api/fake-paystation/transaction-status', [])->assertNotFound();
        $this->get('/api/fake-paystation/checkout/OR-AAAAAAAAAA?t=x')->assertNotFound();
        $this->getJson('/api/payments/fake/callback?invoice_number=OR-AAAAAAAAAA')->assertNotFound();
        config(['tickabo.payments.driver' => 'fake']);
        $this->app->forgetInstance(PaymentGatewayManager::class);
        $this->app->forgetInstance(PaymentGateway::class);
        $this->expectException(UnknownPaymentDriver::class);
        app(PaymentGateway::class);
    }

    public function test_the_fake_can_never_point_at_paystation_or_any_other_host(): void
    {
        foreach (['https://sandbox.paystation.com.bd', 'https://api.paystation.com.bd', 'https://evil.example/api/fake-paystation', 'http://tickabo.test/api/fake-paystation'] as $base) {
            $this->useFake(['base_url' => $base]);
            try {
                app(PaymentGatewayManager::class)->driver('fake');
                $this->fail("base_url {$base} should be refused");
            } catch (InvalidPaymentDriver) {
                $this->addToAssertionCount(1);
            }
        }
        $this->useFake(['base_url' => self::ORIGIN.'/api/fake-paystation']);
        $this->assertSame('fake', app(PaymentGatewayManager::class)->driver('fake')->name());
    }

    public function test_refunds_stay_manual_and_other_drivers_are_untouched(): void
    {
        [, , $type] = $this->publishedEvent(capacity: 10);
        [$order, $res] = $this->buy($type);
        $this->assertBrowserRedirect(
            $this->browserReturn($this->choose($res->json('data.payment.redirect_url'), 'pay', 'card')),
            self::ORIGIN.'/account#tickets/'.$order->public_code,
        );
        $calls = count($this->outgoing);
        $this->actingAs($this->user(Role::SUPER_ADMIN), 'sanctum')->postJson("/api/admin/orders/{$order->public_code}/refund", ['reason' => 'Demo refund'])
            ->assertOk()->assertJsonPath('data.refund_mode', 'manual_record');
        $this->assertCount($calls, $this->outgoing, 'no provider call on refund');

        // Simulated still works exactly as before, side by side.
        $this->useFake([], 'simulated');
        $simOrder = $this->order($this->user(Role::CUSTOMER), $type);
        $this->payCallback($simOrder)->assertJson(['outcome' => 'paid']);
        $this->assertSame(['fake', 'simulated'], Payment::query()->pluck('provider')->sort()->values()->all());
    }

    public function test_demo_walkthrough_command_pays_and_fails(): void
    {
        $this->artisan('tickabo:demo-payment', ['outcome' => 'pay', '--quantity' => 2])
            ->expectsOutputToContain('[DEMO] Created event')
            ->expectsOutputToContain('is now paid; tickets issued: 2')
            ->assertSuccessful();
        $this->artisan('tickabo:demo-payment', ['outcome' => 'fail'])->expectsOutputToContain('is now payment_failed; tickets issued: 0')->assertSuccessful();
        $this->artisan('tickabo:demo-payment', ['outcome' => 'cancel'])->expectsOutputToContain('is now pending_payment; tickets issued: 0')->assertSuccessful();
        $this->assertSame(1, DB::table('events')->where('title', '[DEMO] Fake payment walkthrough')->count());
        $this->assertSame(1, DB::table('fake_payment_transactions')->where('trx_id', 'like', 'FAKE-%')->count());
        $this->assertOnlyAppHostWasCalled();

        $this->useFake([], 'simulated');
        $this->artisan('tickabo:demo-payment')->expectsOutputToContain('Set PAYMENT_DRIVER=fake first')->assertFailed();
    }
}
