<?php

namespace Tests\Feature\Payments;

use App\Modules\Identity\Models\Role;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Payments\Drivers\FakePayStationGateway;
use App\Modules\Orders\Payments\PaymentGateway;
use App\Modules\Orders\Payments\PaymentGatewayManager;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * §P (owner rule 2026-12-10): after payment the customer's BROWSER is redirected, never left on
 * raw callback JSON. Success (or a re-visit of a paid callback) goes to the ticket page; a failed
 * or cancelled payment goes back to the checkout page it was bought from, with a clear failure
 * message. The POST server callback still answers JSON (covered by the driver tests).
 *
 * The fake PayStation driver runs against the in-app fake provider exactly as in
 * FakePayStationTest / GuestFakePayStationTest, so Pay / Fail on the demo checkout is the same
 * flow a signed-in buyer or a guest gets from the real driver.
 */
class PostPaymentRedirectTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://tickabo.test';
    private const BUYER = ['name' => 'Karim Hossain', 'phone' => '01812-345678', 'email' => 'Karim@Example.test'];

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

    private function buyGuest(TicketType $type, int $qty = 1): array
    {
        $res = $this->postJson('/api/guest/orders', ['items' => [['ticket_type_id' => $type->id, 'quantity' => $qty]], 'buyer' => self::BUYER]);
        $res->assertCreated();

        return [Order::query()->where('public_code', $res->json('data.public_code'))->firstOrFail(), $res];
    }

    private function buyAccount(TicketType $type, int $qty = 1): array
    {
        $res = $this->actingAs($this->user(Role::CUSTOMER), 'sanctum')
            ->postJson('/api/orders', ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $type->id, 'quantity' => $qty]]]);
        $this->app['auth']->forgetGuards();
        $res->assertCreated();

        return [Order::query()->where('public_code', $res->json('data.public_code'))->firstOrFail(), $res];
    }

    /** Click Pay / Fail / Cancel on the demo page; returns the URL the browser is sent back to. */
    private function choose(string $checkoutUrl, string $outcome, string $method = 'bkash'): string
    {
        parse_str((string) parse_url($checkoutUrl, PHP_URL_QUERY), $q);
        $res = $this->post((string) parse_url($checkoutUrl, PHP_URL_PATH), ['t' => $q['t'], 'outcome' => $outcome, 'method' => $method]);
        $res->assertRedirect();

        return (string) $res->headers->get('Location');
    }

    /** The customer's browser coming back from the provider: a plain GET, no Accept: application/json. */
    private function browserReturn(string $location): TestResponse
    {
        $this->assertStringStartsWith(self::ORIGIN.'/api/payments/fake/callback?', $location);

        return $this->get(substr($location, strlen(self::ORIGIN)));
    }

    private function assertRedirectTo(TestResponse $res, string $location): void
    {
        $res->assertRedirect();
        $this->assertSame($location, (string) $res->headers->get('Location'));
    }

    public function test_guest_success_callback_redirects_to_the_ticket_lookup_page(): void
    {
        [, , $type] = $this->publishedEvent(capacity: 10); // ৳500
        [$order, $res] = $this->buyGuest($type, 2);
        $back = $this->choose($res->json('data.payment.redirect_url'), 'pay');

        $this->assertRedirectTo(
            $this->browserReturn($back),
            self::ORIGIN.'/tickets/lookup?code='.$order->public_code.'&payment=paid',
        );
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        $this->assertSame(2, Ticket::query()->where('order_id', $order->id)->count());

        // The landing page is the ticket page itself: the code is pre-filled and the payment is confirmed.
        $this->get('/tickets/lookup?code='.$order->public_code.'&payment=paid')->assertOk()
            ->assertSee('পেমেন্ট সম্পন্ন হয়েছে')
            ->assertSee('value="'.$order->public_code.'"', false);
    }

    public function test_account_success_callback_redirects_to_the_accounts_order_tickets_view(): void
    {
        [, , $type] = $this->publishedEvent(capacity: 10);
        [$order, $res] = $this->buyAccount($type, 1);
        $back = $this->choose($res->json('data.payment.redirect_url'), 'pay');

        $this->assertRedirectTo(
            $this->browserReturn($back),
            self::ORIGIN.'/account#tickets/'.$order->public_code,
        );
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        $this->assertSame(1, Ticket::query()->where('order_id', $order->id)->count());
    }

    public function test_repeated_success_callback_still_redirects_to_the_ticket_page(): void
    {
        [, , $type] = $this->publishedEvent(capacity: 10);
        [$order, $res] = $this->buyGuest($type, 2);
        $back = $this->choose($res->json('data.payment.redirect_url'), 'pay');

        $target = self::ORIGIN.'/tickets/lookup?code='.$order->public_code.'&payment=paid';
        $this->assertRedirectTo($this->browserReturn($back), $target);
        // Re-visiting the same callback URL (the OR-P4PC5XKUPK case: {"outcome":"duplicate"} on raw JSON)
        // redirects to the same ticket page instead of showing raw JSON — and issues nothing twice.
        $this->assertRedirectTo($this->browserReturn($back), $target);
        $this->assertSame(2, Ticket::query()->where('order_id', $order->id)->count());
    }

    public function test_guest_failed_callback_redirects_to_checkout_with_a_failure_message(): void
    {
        [$event, , $type] = $this->publishedEvent(capacity: 5);
        [$order, $res] = $this->buyGuest($type, 2);
        $back = $this->choose($res->json('data.payment.redirect_url'), 'fail', 'nagad');

        $this->assertRedirectTo(
            $this->browserReturn($back),
            self::ORIGIN.'/events/'.$event->public_code.'/checkout?payment=failed',
        );
        $this->assertSame(Order::STATUS_PAYMENT_FAILED, $order->fresh()->status);
        $this->assertSame(0, Ticket::query()->count());

        // The checkout page itself carries the failure message — the customer is told to try again.
        $this->get('/events/'.$event->public_code.'/checkout?payment=failed')->assertOk()
            ->assertSee('পেমেন্ট সম্পন্ন হয়নি');
    }

    public function test_repeated_failed_callback_still_redirects_to_checkout(): void
    {
        [$event, , $type] = $this->publishedEvent(capacity: 5);
        [$order, $res] = $this->buyGuest($type, 2);
        $back = $this->choose($res->json('data.payment.redirect_url'), 'fail', 'nagad');

        $target = self::ORIGIN.'/events/'.$event->public_code.'/checkout?payment=failed';
        $this->assertRedirectTo($this->browserReturn($back), $target);
        // The payment is already terminal-failed, so the second callback is 'ignored' — the browser
        // still goes back to checkout with the failure message, never to raw JSON.
        $this->assertRedirectTo($this->browserReturn($back), $target);
        $this->assertSame(Order::STATUS_PAYMENT_FAILED, $order->fresh()->status);
    }

    public function test_review_outcome_redirects_to_the_ticket_page(): void
    {
        [, , $type] = $this->publishedEvent(capacity: 10);
        [$order, $res] = $this->buyGuest($type, 1);
        $back = $this->choose($res->json('data.payment.redirect_url'), 'pay');
        // The order is no longer payable when the verified payment arrives (cancelled while the
        // customer was on the provider's page): the payment goes to review, not to tickets.
        $order->forceFill(['status' => Order::STATUS_CANCELLED])->save();

        $this->assertRedirectTo(
            $this->browserReturn($back),
            self::ORIGIN.'/tickets/lookup?code='.$order->public_code.'&payment=review',
        );
        // The payment is not applied to the cancelled order: no tickets, and the order itself is
        // left as it was — 'review' only records that staff need to look at it.
        $this->assertSame(Order::STATUS_CANCELLED, $order->fresh()->status);
        $this->assertSame(0, Ticket::query()->count());

        $this->get('/tickets/lookup?code='.$order->public_code.'&payment=review')->assertOk()
            ->assertSee('পেমেন্ট যাচাই করা হচ্ছে');
    }

    public function test_checkout_and_lookup_ignore_an_unknown_payment_notice(): void
    {
        [$event, , $type] = $this->publishedEvent(capacity: 5);
        // A made-up ?payment= value is never echoed back as a message.
        $this->get('/events/'.$event->public_code.'/checkout?payment=<script>alert(1)</script>')->assertOk()
            ->assertDontSee('পেমেন্ট সম্পন্ন হয়নি')
            ->assertDontSee('<script>alert(1)</script>', false);
        $this->get('/tickets/lookup?payment=paid')->assertOk()->assertSee('পেমেন্ট সম্পন্ন হয়েছে');
        $this->get('/tickets/lookup?payment=bogus')->assertOk()->assertDontSee('পেমেন্ট সম্পন্ন হয়েছে');
    }
}
