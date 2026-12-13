<?php

namespace Tests\Feature\Payments;

use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Payments\Drivers\FakePayStationGateway;
use App\Modules\Orders\Payments\Drivers\PayStationGateway;
use App\Modules\Orders\Payments\GatewaySelectionFailed;
use App\Modules\Orders\Payments\PaymentGateway;
use App\Modules\Orders\Payments\PaymentGatewayManager;
use App\Modules\Tickets\Mail\TicketsIssuedMail;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Task 28 (OD-035): guest checkout through the redirect drivers. The fake PayStation driver runs against the
 * in-app fake provider exactly as in FakePayStationTest (outgoing HTTP is handed to this app's kernel and any
 * other host fails the test), so a guest's Pay / Fail / Cancel is the same flow a signed-in buyer gets.
 */
class GuestFakePayStationTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://tickabo.test';
    private const BUYER = ['name' => 'Karim Hossain', 'phone' => '01812-345678', 'email' => 'Karim@Example.test'];
    private const EMAIL = 'karim@example.test';
    private const PHONE = '01812345678';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => self::ORIGIN,
            'tickabo.payments.driver' => 'fake',
            'tickabo.payments.drivers.fake' => [
                'class' => FakePayStationGateway::class, 'merchant_id' => 'demo-merchant', 'password' => 'demo-password',
                'base_url' => null, 'timeout_seconds' => 5, 'enabled_in_production' => false,
            ],
        ]);
        $this->app->forgetInstance(PaymentGatewayManager::class);
        $this->app->forgetInstance(PaymentGateway::class);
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
    }

    private function buy(TicketType $type, int $qty = 1, array $extra = []): TestResponse
    {
        return $this->postJson('/api/guest/orders', ['items' => [['ticket_type_id' => $type->id, 'quantity' => $qty]], 'buyer' => self::BUYER] + $extra);
    }

    private function orderOf(TestResponse $res): Order
    {
        return Order::query()->where('public_code', $res->json('data.public_code'))->firstOrFail();
    }

    /** Click Pay / Fail / Cancel on the demo page; returns the URL the browser is sent back to. */
    private function choose(string $checkoutUrl, string $outcome, string $method = 'bkash'): string
    {
        parse_str((string) parse_url($checkoutUrl, PHP_URL_QUERY), $q);
        $res = $this->post((string) parse_url($checkoutUrl, PHP_URL_PATH), ['t' => $q['t'], 'outcome' => $outcome, 'method' => $method]);
        $res->assertRedirect();

        return (string) $res->headers->get('Location');
    }

    private function browserReturn(string $location): TestResponse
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

    private function lookup(Order $order): TestResponse
    {
        return $this->postJson('/api/guest/orders/lookup', ['public_code' => $order->public_code, 'email' => self::EMAIL]);
    }

    public function test_guest_happy_path_demo_page_pay_callback_status_check_tickets_email_lookup(): void
    {
        Mail::fake();
        [, , $type] = $this->publishedEvent(capacity: 10); // ৳500
        $res = $this->buy($type, 2)->assertCreated()->assertJsonPath('data.payment.provider', 'fake');
        $order = $this->orderOf($res);
        $checkout = $res->json('data.payment.redirect_url');
        $this->assertStringStartsWith(self::ORIGIN.'/api/fake-paystation/checkout/'.$order->public_code.'?t=', $checkout);

        // The provider is told who is paying from the order's buyer columns: there is no user record to read.
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::ORIGIN.'/api/fake-paystation/initiate-payment'
            && $r['invoice_number'] === $order->public_code && (int) $r['payment_amount'] === 1000
            && $r['cust_name'] === 'Karim Hossain' && $r['cust_phone'] === self::PHONE && $r['cust_email'] === self::EMAIL);

        // The demo checkout page: DEMO banner and the guest's order summary, as for a signed-in buyer.
        $page = $this->get(substr($checkout, strlen(self::ORIGIN)))->assertOk()->assertHeader('Content-Security-Policy')->getContent();
        $this->assertStringContainsString('DEMO CHECKOUT', $page);
        $this->assertStringContainsString('data-demo-banner', $page);
        $this->assertStringContainsString($order->public_code, $page);
        $this->assertStringContainsString('2 × General', $page);
        $this->assertStringContainsString('৳1,000', $page);
        $this->assertStringNotContainsStringIgnoringCase('karim', $page, 'the demo page does not print the buyer');

        // A browser that merely claims success gets nothing: the server-side status check decides.
        $this->getJson('/api/payments/fake/callback?status=Successful&invoice_number='.$order->public_code.'&trx_id=FAKE-HANDMADE01')->assertStatus(400);
        $this->assertSame(0, Ticket::query()->count());
        Mail::assertNothingSent();

        $back = $this->choose($checkout, 'pay');
        // §P: the browser is redirected to the ticket page, never left on raw {"outcome":"paid"} JSON.
        $this->assertBrowserRedirect($this->browserReturn($back), self::ORIGIN.'/tickets/lookup?code='.$order->public_code.'&payment=paid');
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::ORIGIN.'/api/fake-paystation/transaction-status' && $r['invoice_number'] === $order->public_code);

        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        $tickets = Ticket::query()->where('order_id', $order->id)->get();
        $this->assertCount(2, $tickets);
        $this->assertSame([0, 2], [$type->fresh()->reserved_quantity, $type->fresh()->sold_quantity]);

        Mail::assertSentCount(1);
        Mail::assertSent(TicketsIssuedMail::class, fn (TicketsIssuedMail $m) => $m->hasTo(self::EMAIL) && count($m->to) === 1
            && $m->ticketCodes() === $tickets->sortBy('sequence')->pluck('public_code')->values()->all() && $m->hasEntryPassPdf());

        // A repeated return is a duplicate: no second issuance, no second email — and the browser
        // is redirected to the ticket page again, not shown raw {"outcome":"duplicate"} JSON (§P).
        $this->assertBrowserRedirect($this->browserReturn($back), self::ORIGIN.'/tickets/lookup?code='.$order->public_code.'&payment=paid');
        $this->assertSame(2, Ticket::query()->count());
        Mail::assertSentCount(1);

        $found = $this->lookup($order)->assertOk()->assertJsonPath('data.status', Order::STATUS_PAID)->assertJsonCount(2, 'data.tickets');
        $pdf = $found->json('data.tickets.0.pdf_url');
        $this->get(parse_url($pdf, PHP_URL_PATH).'?'.parse_url($pdf, PHP_URL_QUERY))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->assertSame(0, User::query()->count(), 'order + payment + email + lookup created no account');
    }

    public function test_guest_fail_releases_stock_without_tickets_or_email_and_cancel_stays_pending_until_expiry(): void
    {
        Mail::fake();
        [$event, , $type] = $this->publishedEvent(capacity: 5);

        $failed = $this->orderOf($r1 = $this->buy($type, 2)->assertCreated());
        // §P: the failed browser return goes back to the checkout page it bought from.
        $this->assertBrowserRedirect(
            $this->browserReturn($this->choose($r1->json('data.payment.redirect_url'), 'fail', 'nagad')),
            self::ORIGIN.'/events/'.$event->public_code.'/checkout?payment=failed',
        );
        $this->assertSame(Order::STATUS_PAYMENT_FAILED, $failed->fresh()->status);
        $this->assertSame(Payment::STATUS_FAILED, Payment::query()->where('order_id', $failed->id)->value('status'));
        $this->assertSame([0, 0], [$type->fresh()->reserved_quantity, $type->fresh()->sold_quantity]);
        $this->lookup($failed)->assertOk()->assertJsonPath('data.status', Order::STATUS_PAYMENT_FAILED)->assertJsonPath('data.tickets', []);

        $canceled = $this->orderOf($r2 = $this->buy($type, 2)->assertCreated());
        $back = $this->choose($r2->json('data.payment.redirect_url'), 'cancel');
        // H-C1: "canceled" is not final, so nothing changes — but the browser is sent back to
        // checkout with an "unverified" notice, not left on raw JSON 400.
        $this->assertBrowserRedirect(
            $this->browserReturn($back),
            self::ORIGIN.'/events/'.$event->public_code.'/checkout?payment=unverified',
        );
        $this->assertSame([Order::STATUS_PENDING_PAYMENT, 2], [$canceled->fresh()->status, $type->fresh()->reserved_quantity]);

        // The same 15-minute hold as any order, released by the same scheduled command.
        $this->travel((int) config('tickabo.orders.reservation_ttl_minutes', 15) + 1)->minutes();
        $this->artisan('tickabo:expire-reservations')->assertSuccessful();
        $this->assertSame(Order::STATUS_EXPIRED, $canceled->fresh()->status);
        $this->assertSame(0, $type->fresh()->reserved_quantity);

        $this->assertSame(0, Ticket::query()->count());
        Mail::assertNothingSent();
        $this->assertSame(0, User::query()->count());
    }

    public function test_an_account_order_sends_the_account_and_its_own_phone_to_the_provider(): void
    {
        [, , $type] = $this->publishedEvent();
        $customer = $this->user(\App\Modules\Identity\Models\Role::CUSTOMER);
        $this->actingAs($customer, 'sanctum')->postJson('/api/orders', ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $type->id, 'quantity' => 1]]])->assertCreated();
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/initiate-payment')
            && $r['cust_name'] === $customer->name && $r['cust_email'] === $customer->email && $r['cust_phone'] === '01712345678');
    }

    public function test_guest_checkout_offers_only_the_gateways_the_event_activated(): void
    {
        // Task 27 (OD-034): PayStation is configured platform-wide, so there is no legacy fallback any more.
        config([
            'tickabo.payments.driver' => 'paystation',
            'tickabo.payments.drivers.paystation' => [
                'class' => PayStationGateway::class, 'merchant_id' => 'test-merchant', 'password' => 'test-password-not-real',
                'base_url' => 'https://sandbox.paystation.com.bd', 'timeout_seconds' => 5,
            ],
        ]);
        $this->app->forgetInstance(PaymentGatewayManager::class);
        $this->app->forgetInstance(PaymentGateway::class);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake(['sandbox.paystation.com.bd/initiate-payment' => fn (HttpRequest $r) => Http::response([
            'status_code' => '200', 'status' => 'success', 'payment_amount' => (string) $r['payment_amount'], 'invoice_number' => $r['invoice_number'],
            'payment_url' => 'https://sandbox.paystation.com.bd/checkout/'.$r['invoice_number'],
        ])]);

        // No gateway activated for the event: no paid guest checkout, and no silent fallback. Free tickets still work.
        [$bare, , $bareType] = $this->publishedEvent();
        $this->buy($bareType)->assertStatus(422)->assertJsonPath('reason', GatewaySelectionFailed::NONE_OFFERED)->assertJsonPath('offered_gateways', []);
        $this->assertSame([0, 0], [Order::query()->count(), $bareType->fresh()->reserved_quantity]);
        $free = TicketType::create(['event_id' => $bare->id, 'name' => 'Guest list', 'price_minor' => 0, 'is_complimentary' => true, 'total_quantity' => 5]);
        Mail::fake();
        $this->buy($free)->assertCreated()->assertJsonPath('data.payment', null);

        // An event that activated PayStation: the guest pays there, with their own name, phone and email.
        [$event, , $type] = $this->publishedEvent();
        $this->offerGateways($event, 'paystation');
        $this->buy($type, 1, ['gateway' => 'fake'])->assertStatus(422)->assertJsonPath('reason', GatewaySelectionFailed::NOT_OFFERED)->assertJsonPath('offered_gateways', ['paystation']);
        $res = $this->buy($type)->assertCreated()->assertJsonPath('data.payment.provider', 'paystation');
        $this->assertStringStartsWith('https://sandbox.paystation.com.bd/checkout/', $res->json('data.payment.redirect_url'));
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://sandbox.paystation.com.bd/initiate-payment'
            && $r['cust_name'] === 'Karim Hossain' && $r['cust_phone'] === self::PHONE && $r['cust_email'] === self::EMAIL);
        $this->assertSame(0, User::query()->count());
    }
}
