<?php

namespace Tests\Feature\Payments;

use App\Modules\Identity\Models\Role;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Payments\Drivers\PayStationGateway;
use App\Modules\Orders\Payments\InvalidPaymentDriver;
use App\Modules\Orders\Payments\PaymentGateway;
use App\Modules\Orders\Payments\PaymentGatewayManager;
use App\Modules\Orders\Payments\UnknownPaymentDriver;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Task 9: PayStation driver. The provider is replaced by Http::fake() with an in-memory ledger; stray requests
 * are refused, so no test can reach the network. Credentials here are dummies, never PayStation's published
 * sandbox values or real merchant values.
 */
class PayStationGatewayTest extends TestCase
{
    use RefreshDatabase;

    private const MERCHANT = 'test-merchant-0001';

    private const PASSWORD = 'test-password-not-real';

    private const SANDBOX = 'https://sandbox.paystation.com.bd';

    private const ORIGIN = 'https://tickabo.test';

    /** invoice => provider-side truth (what the Transaction Status API answers) */
    private array $ledger = [];

    private bool $statusDown = false;

    private ?string $statusOtherInvoice = null;

    private array $initiateOverride = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://tickabo.test']);
        $this->register();
        $this->fakeProvider();
    }

    /**
     * Task 27 (OD-034): no silent fallback. A real gateway is used only when the EVENT offers it, so every event in
     * this suite selects PayStation, as an organizer would. PAYMENT_DRIVER alone no longer routes paid checkout.
     */
    protected function publishedEvent(?\App\Modules\Identity\Models\Organizer $org = null, int $capacity = 100, int $priceMinor = 50000): array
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
            'customer_pays_charge' => false, 'timeout_seconds' => 5,
        ], $over);
    }

    private function register(array $over = [], string $active = 'paystation'): void
    {
        config(['tickabo.payments.drivers.paystation' => $this->block($over), 'tickabo.payments.driver' => $active]);
        $this->app->forgetInstance(PaymentGatewayManager::class);
        $this->app->forgetInstance(PaymentGateway::class);
    }

    private function fakeProvider(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'sandbox.paystation.com.bd/initiate-payment' => function (HttpRequest $r) {
                if ($this->initiateOverride) {
                    return Http::response($this->initiateOverride);
                }
                $inv = $r['invoice_number'];
                if (isset($this->ledger[$inv])) {
                    return Http::response(['status_code' => '1008', 'status' => 'failed', 'message' => 'Duplicate invoice number.']);
                }
                $this->ledger[$inv] = ['trx_status' => 'processing', 'payment_amount' => (string) $r['payment_amount'], 'trx_id' => null];

                return Http::response(['status_code' => '200', 'status' => 'success', 'message' => 'Payment Link Created Successfully.',
                    'payment_amount' => (string) $r['payment_amount'], 'invoice_number' => $inv,
                    'payment_url' => self::SANDBOX.'/checkout/'.$inv]);
            },
            'sandbox.paystation.com.bd/transaction-status' => function (HttpRequest $r) {
                if ($this->statusDown) {
                    throw new \Illuminate\Http\Client\ConnectionException('timed out');
                }
                $inv = $r['invoice_number'];
                if (! isset($this->ledger[$inv]) || $r->header('merchantId') !== [self::MERCHANT]) {
                    return Http::response(['status_code' => '2001', 'status' => 'failed', 'message' => 'Invalid Token.']);
                }
                $l = $this->ledger[$inv];

                return Http::response(['status_code' => '200', 'status' => 'success', 'message' => 'Transaction found.', 'data' => [
                    'invoice_number' => $this->statusOtherInvoice ?? $inv, 'trx_status' => $l['trx_status'], 'trx_id' => $l['trx_id'],
                    'payment_amount' => $l['payment_amount'], 'order_date_time' => '2026-11-25 10:00:00', 'payment_method' => 'bkash',
                ]]);
            },
        ]);
    }

    private function settle(Order $order, string $status = 'Success', ?string $amount = null): string
    {
        $trx = 'TRX'.strtoupper(substr(md5($order->public_code), 0, 9));
        $this->ledger[$order->public_code]['trx_status'] = $status;
        $this->ledger[$order->public_code]['trx_id'] = $trx;
        if ($amount !== null) {
            $this->ledger[$order->public_code]['payment_amount'] = $amount;
        }

        return $trx;
    }

    private function buy(TicketType $type, int $qty = 1): array
    {
        $res = $this->actingAs($this->user(Role::CUSTOMER), 'sanctum')
            ->postJson('/api/orders', ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $type->id, 'quantity' => $qty]]]);
        $this->app['auth']->forgetGuards();

        return [$res->json('data.public_code') ? Order::query()->where('public_code', $res->json('data.public_code'))->first() : null, $res];
    }

    /** The customer's browser coming back from PayStation (GET, unsigned hints only) — a plain GET, never getJson: §P redirects the browser, it does not answer JSON. */
    private function browserReturn(array $params)
    {
        return $this->get('/api/payments/paystation/callback?'.http_build_query($params));
    }

    /** §P: a browser return redirects; assert the Location header, never raw JSON. */
    private function assertBrowserRedirect(TestResponse $res, string $location): void
    {
        $res->assertRedirect();
        $this->assertSame($location, (string) $res->headers->get('Location'));
    }

    private function accountTicketUrl(Order $order): string
    {
        return self::ORIGIN.'/account#tickets/'.$order->public_code;
    }

    private function checkoutUrl(Order $order): string
    {
        return self::ORIGIN.'/events/'.\App\Modules\Events\Models\Event::query()->findOrFail($order->event_id)->public_code.'/checkout?payment=failed';
    }

    /** H-C1: a browser return the server cannot verify goes back to the checkout with an "unverified" notice — never raw JSON 400. */
    private function unverifiedCheckoutUrl(Order $order): string
    {
        return self::ORIGIN.'/events/'.\App\Modules\Events\Models\Event::query()->findOrFail($order->event_id)->public_code.'/checkout?payment=unverified';
    }

    /** H-C1: a browser return with no recognisable order goes to the lookup page, never raw JSON. */
    private function unverifiedLookupUrl(): string
    {
        return self::ORIGIN.'/tickets/lookup?payment=unverified';
    }

    public function test_order_to_checkout_to_confirmed_payment_to_tickets(): void
    {
        [, , $type] = $this->publishedEvent(capacity: 10); // 500 taka
        [$order, $res] = $this->buy($type, 2);
        $res->assertCreated()
            ->assertJsonPath('data.payment.provider', 'paystation')
            ->assertJsonPath('data.payment.redirect_url', self::SANDBOX.'/checkout/'.$order->public_code);
        $this->assertSame([PayStationGateway::NAME, $order->public_code], [Payment::query()->value('provider'), Payment::query()->value('provider_payment_ref')]);

        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::SANDBOX.'/initiate-payment'
            && $r['merchantId'] === self::MERCHANT && $r['password'] === self::PASSWORD
            && $r['invoice_number'] === $order->public_code && (int) $r['payment_amount'] === 1000 && $r['currency'] === 'BDT'
            && (int) $r['pay_with_charge'] === 0 && $r['callback_url'] === 'https://tickabo.test/api/payments/paystation/callback'
            && $r['cust_phone'] === '01712345678' && $r['cust_email'] !== '');

        // The customer says "Successful" but PayStation still says processing: nothing happens.
        // H-C1: the browser is sent back to checkout with an "unverified" notice, not raw JSON 400.
        $this->assertBrowserRedirect(
            $this->browserReturn(['status' => 'Successful', 'invoice_number' => $order->public_code, 'trx_id' => 'FAKE']),
            $this->unverifiedCheckoutUrl($order),
        );
        $this->assertSame(0, Ticket::query()->count());

        $trx = $this->settle($order);
        $this->assertBrowserRedirect(
            $this->browserReturn(['status' => 'Successful', 'invoice_number' => $order->public_code, 'trx_id' => $trx]),
            $this->accountTicketUrl($order),
        );
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        $this->assertSame(2, Ticket::query()->where('order_id', $order->id)->count());
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::SANDBOX.'/transaction-status' && $r->header('merchantId') === [self::MERCHANT]);

        // Repeats (another browser hit, then the Merchant IPN, POST JSON) are duplicates: no second set of tickets.
        // §P: the repeated browser hit redirects to the ticket page, it does not show raw {"outcome":"duplicate"} JSON.
        $this->assertBrowserRedirect(
            $this->browserReturn(['status' => 'Successful', 'invoice_number' => $order->public_code, 'trx_id' => $trx]),
            $this->accountTicketUrl($order),
        );
        $this->postJson('/api/payments/paystation/callback', ['invoice_number' => $order->public_code, 'trx_status' => 'Success', 'trx_id' => $trx, 'trx_amount' => 1000])
            ->assertOk()->assertJson(['outcome' => 'duplicate']);
        $this->assertSame(2, Ticket::query()->where('order_id', $order->id)->count());
        $this->assertSame('trx:'.$trx, Payment::query()->value('last_provider_event_id'));
    }

    /** Task 27 (OD-034): the same end-to-end flow with NO .env block, configured only through the Super Admin panel. */
    public function test_the_same_flow_works_when_configured_only_through_the_admin_panel(): void
    {
        config(['tickabo.payments.drivers.paystation' => null, 'tickabo.payments.driver' => 'simulated']);
        $this->app->forgetInstance(PaymentGatewayManager::class);
        $this->assertFalse(app(PaymentGatewayManager::class)->has('paystation'));
        $this->actingAs($this->user(Role::SUPER_ADMIN), 'sanctum')->putJson('/api/admin/payment-gateways/paystation', [
            'sandbox_merchant_id' => self::MERCHANT, 'sandbox_password' => self::PASSWORD, 'enabled' => true,
        ])->assertOk()->assertJsonPath('data.state', 'configured')->assertJsonPath('data.password_source', 'db');
        $this->app['auth']->forgetGuards();

        [, , $type] = $this->publishedEvent(capacity: 10);
        [$order, $res] = $this->buy($type, 1);
        $res->assertCreated()->assertJsonPath('data.payment.provider', 'paystation');
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::SANDBOX.'/initiate-payment' && $r['merchantId'] === self::MERCHANT && $r['password'] === self::PASSWORD);
        $trx = $this->settle($order);
        $this->assertBrowserRedirect(
            $this->browserReturn(['invoice_number' => $order->public_code, 'trx_id' => $trx]),
            $this->accountTicketUrl($order),
        );
        $this->assertSame(1, Ticket::query()->where('order_id', $order->id)->count());
        $this->assertStringNotContainsString(self::PASSWORD, json_encode(DB::table('audit_logs')->get()).json_encode(DB::table('payments')->get()));
    }

    public function test_callback_parameters_alone_never_issue_tickets(): void
    {
        [, , $type] = $this->publishedEvent();
        [$order] = $this->buy($type);
        $hint = ['status' => 'Successful', 'invoice_number' => $order->public_code, 'trx_id' => 'X1'];

        $this->statusDown = true; // status API unreachable
        // H-C1: a browser return the server cannot verify redirects to checkout — never raw JSON 400.
        // The machine callback (postJson below) still answers JSON 400.
        $this->assertBrowserRedirect($this->browserReturn($hint), $this->unverifiedCheckoutUrl($order));
        $this->statusDown = false;

        unset($this->ledger[$order->public_code]); // PayStation has never heard of it
        $this->assertBrowserRedirect($this->browserReturn($hint), $this->unverifiedCheckoutUrl($order));
        $this->postJson('/api/payments/paystation/callback', ['invoice_number' => $order->public_code, 'trx_status' => 'Success', 'trx_amount' => 500])->assertStatus(400);

        $this->ledger[$order->public_code] = ['trx_status' => 'refund', 'payment_amount' => '500', 'trx_id' => 'X1'];
        $this->assertBrowserRedirect($this->browserReturn($hint), $this->unverifiedCheckoutUrl($order));

        $this->assertSame(0, Ticket::query()->count());
        $this->assertSame(Order::STATUS_PENDING_PAYMENT, $order->fresh()->status);
        $this->assertSame(4, DB::table('audit_logs')->where('action', 'payment.callback_rejected')->count());
    }

    public function test_a_confirmed_failure_fails_the_order_and_releases_stock(): void
    {
        [, , $type] = $this->publishedEvent(capacity: 5);
        [$order] = $this->buy($type, 2);
        $this->ledger[$order->public_code]['trx_status'] = 'Failed';

        // Even if the browser claims success, the provider's answer wins: the order fails and the
        // browser goes back to the checkout page it bought from (§P), with a failure message.
        $this->assertBrowserRedirect(
            $this->browserReturn(['status' => 'Successful', 'invoice_number' => $order->public_code]),
            $this->checkoutUrl($order),
        );
        $this->assertSame(Order::STATUS_PAYMENT_FAILED, $order->fresh()->status);
        $this->assertSame(0, $type->fresh()->reserved_quantity);
        $this->assertSame(0, Ticket::query()->count());
    }

    /**
     * Live PayStation status values (2026-12-09, order OR-X8BT5UDZMD): /transaction-status
     * reports a paid transaction as "successful" and a cancelled one as "cancelled". The
     * driver used to accept only "success", so every real successful payment was rejected
     * with "transaction is not final (successful)" and the order stayed pending; a
     * cancelled payment stayed pending until expiry instead of failing the order.
     */
    public function test_live_trx_status_values_are_mapped_correctly(): void
    {
        [, , $type] = $this->publishedEvent(capacity: 10);

        // "successful" completes the order and issues the ticket.
        [$paid] = $this->buy($type);
        $trx = $this->settle($paid, 'successful');
        $this->assertBrowserRedirect(
            $this->browserReturn(['status' => 'Successful', 'invoice_number' => $paid->public_code, 'trx_id' => $trx]),
            $this->accountTicketUrl($paid),
        );
        $this->assertSame(Order::STATUS_PAID, $paid->fresh()->status);
        $this->assertSame(1, Ticket::query()->where('order_id', $paid->id)->count());

        // "success" still works.
        [$alsoPaid] = $this->buy($type);
        $trx2 = $this->settle($alsoPaid, 'success');
        $this->assertBrowserRedirect(
            $this->browserReturn(['invoice_number' => $alsoPaid->public_code, 'trx_id' => $trx2]),
            $this->accountTicketUrl($alsoPaid),
        );

        // Whitespace and case do not matter (" Successful " is the same success).
        [$trimmed] = $this->buy($type);
        $trx3 = $this->settle($trimmed, ' Successful ');
        $this->assertBrowserRedirect(
            $this->browserReturn(['invoice_number' => $trimmed->public_code, 'trx_id' => $trx3]),
            $this->accountTicketUrl($trimmed),
        );

        // "failed" fails the order and releases the stock.
        [$failed] = $this->buy($type, 2);
        $this->ledger[$failed->public_code]['trx_status'] = 'failed';
        $this->assertBrowserRedirect(
            $this->browserReturn(['invoice_number' => $failed->public_code]),
            $this->checkoutUrl($failed),
        );
        $this->assertSame(Order::STATUS_PAYMENT_FAILED, $failed->fresh()->status);
        $this->assertSame(0, Ticket::query()->where('order_id', $failed->id)->count());

        // "cancelled" (live spelling) is final too: the order fails instead of staying pending.
        [$cancelled] = $this->buy($type);
        $this->ledger[$cancelled->public_code]['trx_status'] = 'cancelled';
        $this->assertBrowserRedirect(
            $this->browserReturn(['invoice_number' => $cancelled->public_code]),
            $this->checkoutUrl($cancelled),
        );
        $this->assertSame(Order::STATUS_PAYMENT_FAILED, $cancelled->fresh()->status);

        // "canceled" (demo-driver spelling) behaves the same.
        [$canceled] = $this->buy($type);
        $this->ledger[$canceled->public_code]['trx_status'] = 'canceled';
        $this->assertBrowserRedirect(
            $this->browserReturn(['invoice_number' => $canceled->public_code]),
            $this->checkoutUrl($canceled),
        );
        $this->assertSame(Order::STATUS_PAYMENT_FAILED, $canceled->fresh()->status);

        // "processing" is not final: refused, the order stays pending, no tickets.
        // H-C1: refused for the browser means a redirect to checkout, not raw JSON 400.
        [$pending] = $this->buy($type);
        $this->ledger[$pending->public_code]['trx_status'] = 'processing';
        $this->assertBrowserRedirect(
            $this->browserReturn(['invoice_number' => $pending->public_code]),
            $this->unverifiedCheckoutUrl($pending),
        );
        $this->assertSame(Order::STATUS_PENDING_PAYMENT, $pending->fresh()->status);
        $this->assertSame(0, Ticket::query()->where('order_id', $pending->id)->count());
    }

    public function test_tampered_or_mismatched_callbacks_are_refused(): void
    {
        [, , $type] = $this->publishedEvent();
        [$order] = $this->buy($type);
        $trx = $this->settle($order);
        $ok = ['status' => 'Successful', 'invoice_number' => $order->public_code, 'trx_id' => $trx];

        // H-C1: every tampered browser return is refused — and refused for a browser means a
        // redirect (checkout when the order is recognisable, lookup when it is not), never raw JSON 400.
        // No tickets are issued in any of these cases; the order stays pending.
        $this->assertBrowserRedirect($this->browserReturn(['invoice_number' => 'OR-AAAAAAAAAA'] + $ok), $this->unverifiedLookupUrl()); // not our invoice
        $this->assertBrowserRedirect($this->browserReturn(['invoice_number' => "' OR 1=1 --"] + $ok), $this->unverifiedLookupUrl());      // malformed
        $this->assertBrowserRedirect($this->browserReturn(['trx_id' => 'SOMEONEELSE1'] + $ok), $this->unverifiedCheckoutUrl($order));      // trx_id differs from PayStation's
        $this->assertBrowserRedirect($this->browserReturn($ok + ['currency' => 'USD']), $this->unverifiedCheckoutUrl($order));              // wrong currency
        $this->statusOtherInvoice = 'OR-BBBBBBBBBB';
        $this->assertBrowserRedirect($this->browserReturn($ok), $this->unverifiedCheckoutUrl($order));                                      // provider answered for another invoice
        $this->statusOtherInvoice = null;
        $this->settle($order, 'Success', '499');
        $this->assertBrowserRedirect($this->browserReturn($ok), $this->unverifiedCheckoutUrl($order));                                      // paid less than the order
        $this->settle($order, 'Success', '500.01');
        $this->assertBrowserRedirect($this->browserReturn($ok), $this->unverifiedCheckoutUrl($order));

        $this->assertSame(0, Ticket::query()->count());
        $this->assertSame(Order::STATUS_PENDING_PAYMENT, $order->fresh()->status);

        // The real answer still completes it afterwards.
        $this->settle($order, 'success', '500.00');
        $this->assertBrowserRedirect($this->browserReturn($ok), $this->accountTicketUrl($order));
    }

    /**
     * Live 2026-12-09 (order OR-SZXC7XR4X9): a fresh ৳1 guest order on EV-YPZFPN, customer-pays-charge
     * on, was confirmed by PayStation as ৳1.11 — the order total PLUS PayStation's gateway charge.
     * The old exact-equality check refused it ("confirmed amount does not match the order") even
     * though the customer had paid in full, so no real charge-bearing payment could ever complete.
     * v1 /transaction-status returns only that charged total (no separate base/charge field), so the
     * check is now a bound: at least the order total, at most the order total + 25% sanity ceiling.
     */
    public function test_customer_pays_charge_accepts_the_charged_total(): void
    {
        $this->register(['customer_pays_charge' => true]);

        // The exact live shape: ৳1 order, PayStation confirms ৳1.11.
        [, , $one] = $this->publishedEvent(priceMinor: 100);
        [$order] = $this->buy($one);
        $trx = $this->settle($order, 'success', '1.11');
        $this->assertBrowserRedirect(
            $this->browserReturn(['invoice_number' => $order->public_code, 'trx_id' => $trx]),
            $this->accountTicketUrl($order),
        );
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        $this->assertSame(1, Ticket::query()->where('order_id', $order->id)->count());

        // A larger order at the same 11% charge.
        [, , $fiveHundred] = $this->publishedEvent(priceMinor: 50000);
        [$big] = $this->buy($fiveHundred);
        $trx2 = $this->settle($big, 'success', '555.00');
        $this->assertBrowserRedirect(
            $this->browserReturn(['invoice_number' => $big->public_code, 'trx_id' => $trx2]),
            $this->accountTicketUrl($big),
        );
        $this->assertSame(Order::STATUS_PAID, $big->fresh()->status);

        // The confirmed (charged) totals are on the payment rows; the orders settle for their own totals.
        // Combine note: PR #68 first read them from payment.succeeded audit rows, but Brief F point 21
        // removed payment rows from the Activity log, so the confirmed total now lives on payments
        // (confirmed_amount_minor) instead. The orders themselves are unchanged by the charge.
        $this->assertSame(100, $order->fresh()->total_minor);
        $this->assertSame(50000, $big->fresh()->total_minor);
        $confirmed = Payment::query()->whereIn('order_id', [$order->id, $big->id])
            ->pluck('confirmed_amount_minor', 'order_id')->all();
        $this->assertSame(111, $confirmed[$order->id]);
        $this->assertSame(55500, $confirmed[$big->id]);

        // The same charged total arriving as a JSON number (float), not a string, also completes.
        [, , $floatType] = $this->publishedEvent(priceMinor: 100);
        [$floatOrder] = $this->buy($floatType);
        $trx3 = $this->settle($floatOrder, 'success');
        $this->ledger[$floatOrder->public_code]['payment_amount'] = 1.11;
        $this->assertBrowserRedirect(
            $this->browserReturn(['invoice_number' => $floatOrder->public_code, 'trx_id' => $trx3]),
            $this->accountTicketUrl($floatOrder),
        );
        $this->assertSame(Order::STATUS_PAID, $floatOrder->fresh()->status);
    }

    public function test_customer_pays_charge_still_rejects_underpayment_and_absurd_amounts(): void
    {
        $this->register(['customer_pays_charge' => true]);
        [, , $type] = $this->publishedEvent(priceMinor: 100); // ৳1 order
        [$order] = $this->buy($type);
        $trx = $this->settle($order, 'success');
        $ok = ['invoice_number' => $order->public_code, 'trx_id' => $trx];

        $this->settle($order, 'success', '0.99');
        // H-C1: refused for the browser means a redirect to checkout, not raw JSON 400.
        $this->assertBrowserRedirect($this->browserReturn($ok), $this->unverifiedCheckoutUrl($order)); // paid less than the order: no tickets
        $this->settle($order, 'success', '1.26');
        $this->assertBrowserRedirect($this->browserReturn($ok), $this->unverifiedCheckoutUrl($order)); // above the order + 25% ceiling
        $this->settle($order, 'success', 'abc');
        $this->assertBrowserRedirect($this->browserReturn($ok), $this->unverifiedCheckoutUrl($order)); // unparseable amount
        $this->assertSame(0, Ticket::query()->count());
        $this->assertSame(Order::STATUS_PENDING_PAYMENT, $order->fresh()->status);

        // Exactly at the ceiling (৳1 + 25%) still completes.
        $this->settle($order, 'success', '1.25');
        $this->assertBrowserRedirect($this->browserReturn($ok), $this->accountTicketUrl($order));
        $this->assertSame(1, Ticket::query()->where('order_id', $order->id)->count());
    }

    public function test_to_minor_parses_taka_values(): void
    {
        $this->assertSame(12000, PayStationGateway::toMinor(120));
        $this->assertSame(12050, PayStationGateway::toMinor('120.50'));
        $this->assertSame(12050, PayStationGateway::toMinor('120.5'));
        $this->assertSame(100, PayStationGateway::toMinor('1.00'));
        $this->assertSame(111, PayStationGateway::toMinor(1.11)); // JSON number, not a string
        $this->assertSame(55500, PayStationGateway::toMinor(555.0));
        $this->assertNull(PayStationGateway::toMinor('abc'));
        $this->assertNull(PayStationGateway::toMinor('1.115')); // more than 2 decimals
        $this->assertNull(PayStationGateway::toMinor(-5));
        $this->assertNull(PayStationGateway::toMinor(null));
    }

    public function test_refunds_are_manual_records_because_paystation_has_no_refund_api(): void
    {
        $sim = app(PaymentGatewayManager::class)->driver('paystation');
        $this->assertSame([false, true, 'redirect', 'paystation'], [$sim->supportsRefunds(), $sim->supportsServerVerification(), $sim->flow(), $sim->name()]);

        [, , $type] = $this->publishedEvent();
        [$order] = $this->buy($type);
        $this->assertBrowserRedirect(
            $this->browserReturn(['invoice_number' => $order->public_code, 'trx_id' => $this->settle($order)]),
            $this->accountTicketUrl($order),
        );
        $sent = count(Http::recorded());

        $this->actingAs($this->user(Role::SUPER_ADMIN), 'sanctum')->postJson("/api/admin/orders/{$order->public_code}/refund", ['reason' => 'Event moved'])
            ->assertOk()->assertJsonPath('data.refund_mode', 'manual_record')->assertJsonPath('data.status', 'refunded');
        $this->assertCount($sent, Http::recorded(), 'no provider call on refund');
    }

    public function test_registry_and_configuration_failures_are_loud(): void
    {
        // Not configured at all (the committed default without PAYSTATION_MERCHANT_ID): not a driver, 404 on its callback.
        config(['tickabo.payments.drivers.paystation' => null, 'tickabo.payments.driver' => 'simulated']);
        $this->app->forgetInstance(PaymentGatewayManager::class);
        $this->getJson('/api/payments/paystation/callback?invoice_number=OR-AAAAAAAAAA')->assertNotFound();
        config(['tickabo.payments.driver' => 'paystation']);
        $this->app->forgetInstance(PaymentGatewayManager::class);
        $this->app->forgetInstance(PaymentGateway::class);
        try {
            app(PaymentGateway::class);
            $this->fail('expected UnknownPaymentDriver');
        } catch (UnknownPaymentDriver) {
            $this->addToAssertionCount(1);
        }

        foreach ([['password' => ''], ['base_url' => 'https://evil.example'], ['base_url' => 'http://sandbox.paystation.com.bd'], ['password' => '   ']] as $bad) {
            $this->register($bad);
            try {
                app(PaymentGatewayManager::class)->driver('paystation');
                $this->fail('expected InvalidPaymentDriver for '.json_encode($bad));
            } catch (InvalidPaymentDriver $e) {
                $this->assertStringNotContainsString(self::PASSWORD, $e->getMessage());
            }
        }
        // Production host needs APP_URL on https.
        config(['app.url' => 'http://tickabo.test']);
        $this->register(['base_url' => 'https://api.paystation.com.bd']);
        $this->expectException(InvalidPaymentDriver::class);
        app(PaymentGatewayManager::class)->driver('paystation');
    }

    public function test_a_refused_or_odd_initiation_writes_nothing(): void
    {
        [, , $type] = $this->publishedEvent(capacity: 5);
        $this->initiateOverride = ['status_code' => '1008', 'status' => 'failed', 'message' => 'Duplicate invoice number.'];
        $this->buy($type)[1]->assertStatus(503);
        $this->initiateOverride = ['status_code' => '200', 'payment_url' => 'https://phish.example/checkout/x'];
        $this->buy($type)[1]->assertStatus(503);
        $this->assertSame([0, 0, 0], [Order::query()->count(), Payment::query()->count(), $type->fresh()->reserved_quantity]);

        // PayStation takes whole taka only.
        $this->initiateOverride = [];
        [, , $odd] = $this->publishedEvent(priceMinor: 50050);
        $this->buy($odd)[1]->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->assertSame(0, Order::query()->count());
    }

    public function test_simulated_still_works_and_secrets_never_reach_logs_or_audit(): void
    {
        $logged = [];
        Events::listen(MessageLogged::class, function (MessageLogged $m) use (&$logged) {
            $logged[] = $m->message.json_encode($m->context);
        });
        [, , $type] = $this->publishedEvent(capacity: 10);
        [$order] = $this->buy($type);
        // H-C1: a browser return with no verifiable payment redirects to checkout, not raw JSON 400.
        $this->assertBrowserRedirect(
            $this->browserReturn(['invoice_number' => $order->public_code]),
            $this->unverifiedCheckoutUrl($order),
        );
        $this->assertBrowserRedirect(
            $this->browserReturn(['invoice_number' => $order->public_code, 'trx_id' => $this->settle($order)]),
            $this->accountTicketUrl($order),
        );

        // Switch back to simulated (rollback): new orders on an event WITHOUT a gateway list are simulated (the legacy
        // path), nothing else changes. Task 27: an event that selected PayStation keeps PayStation until the organizer
        // or the Super Admin removes it; that is the per-event rollback (docs/PAYMENT_GATEWAYS.md).
        $this->register([], 'simulated');
        [$legacyEvent, , $legacyType] = parent::publishedEvent(capacity: 10);
        $simOrder = $this->order($this->user(Role::CUSTOMER), $legacyType);
        $this->payCallback($simOrder)->assertJson(['outcome' => 'paid']);
        $this->assertSame(['paystation', 'simulated'], Payment::query()->orderBy('created_at')->orderBy('id')->pluck('provider')->sort()->values()->all());

        $dump = json_encode(DB::table('audit_logs')->get()).json_encode(DB::table('payments')->get()).implode("\n", $logged);
        $this->assertStringNotContainsString(self::PASSWORD, $dump);
        $this->assertStringNotContainsString(self::MERCHANT, $dump);
    }
}
