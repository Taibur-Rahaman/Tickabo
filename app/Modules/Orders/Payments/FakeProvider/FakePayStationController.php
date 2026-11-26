<?php

namespace App\Modules\Orders\Payments\FakeProvider;

use App\Modules\Events\Models\Event;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Payments\Drivers\FakePayStationGateway;
use App\Modules\Orders\Payments\InvalidPaymentDriver;
use App\Modules\Orders\Payments\PaymentGatewayManager;
use App\Modules\Orders\Payments\UnknownPaymentDriver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Task 20 (OD-033): a FAKE PayStation provider living inside this app, for demos. It answers the same
 * requests with the same response shapes as PayStation (initiate-payment, transaction-status, hosted
 * checkout, browser redirect back to callback_url). Demo data only: its ledger is fake_payment_transactions,
 * transaction ids start with FAKE-, and no money or real payment data is ever involved.
 *
 * Every route 404s unless the `fake` driver is registered and allowed to boot (never in production
 * without FAKE_PAYMENTS_ENABLED=true). Response codes: 200 success, 1008 duplicate invoice and
 * 2001 "Invalid Token." are PayStation's own; 1001 for a missing/invalid field is this fake's choice
 * (PayStation's docs do not publish one).
 */
final class FakePayStationController
{
    public const STATUSES = ['processing', 'success', 'failed', 'canceled'];

    private const OUTCOMES = ['pay' => 'success', 'fail' => 'failed', 'cancel' => 'canceled'];

    private const METHODS = ['bkash' => 'bKash', 'nagad' => 'Nagad', 'card' => 'Card'];

    public function __construct(private readonly PaymentGatewayManager $gateways) {}

    /** POST /api/fake-paystation/initiate-payment (form fields, as PayStation). */
    public function initiate(Request $request): JsonResponse
    {
        $cfg = $this->enabled();
        if (! hash_equals((string) $cfg['merchant_id'], (string) $request->input('merchantId'))
            || ! hash_equals((string) $cfg['password'], (string) $request->input('password'))) {
            return $this->fail('2001', 'Invalid Token.');
        }
        foreach (['invoice_number', 'payment_amount', 'cust_name', 'cust_phone', 'cust_email', 'callback_url'] as $field) {
            if (! is_string($request->input($field)) && ! is_int($request->input($field)) || trim((string) $request->input($field)) === '') {
                return $this->fail('1001', "Missing required field: {$field}.");
            }
        }
        $invoice = (string) $request->input('invoice_number');
        $amount = (string) $request->input('payment_amount');
        $currency = (string) ($request->input('currency') ?? 'BDT');
        $callback = (string) $request->input('callback_url');
        if (! preg_match('/^[A-Za-z0-9-]{3,32}$/', $invoice)) {
            return $this->fail('1001', 'Invalid invoice_number.');
        }
        if ($currency !== 'BDT') {
            return $this->fail('1001', 'Only BDT is supported.');
        }
        if (! preg_match('/^[1-9]\d{0,8}$/', $amount)) {
            return $this->fail('1001', 'payment_amount must be a whole taka amount.');
        }
        // The demo checkout only ever sends a browser back to this app (no open redirect).
        if (FakePayStationGateway::originOf($callback) !== FakePayStationGateway::originOf((string) config('app.url'))) {
            return $this->fail('1001', 'callback_url must be on this application.');
        }

        $token = Str::random(40);
        $inserted = DB::table('fake_payment_transactions')->insertOrIgnore([
            'invoice_number' => $invoice, 'payment_amount' => (int) $amount, 'currency' => 'BDT', 'status' => 'processing',
            'callback_url' => $callback, 'cust_name' => mb_substr((string) $request->input('cust_name'), 0, 100),
            'checkout_token_hash' => hash('sha256', $token), 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($inserted === 0) {
            return $this->fail('1008', 'Duplicate invoice number.');
        }
        Log::info('fake_paystation.initiated', ['invoice_number' => $invoice, 'demo' => true]);

        return response()->json([
            'status_code' => '200', 'status' => 'success', 'message' => 'Payment Link Created Successfully.',
            'payment_amount' => $amount, 'invoice_number' => $invoice,
            'payment_url' => FakePayStationGateway::originOf((string) config('app.url')).FakePayStationGateway::PROVIDER_PREFIX.'/checkout/'.$invoice.'?t='.$token,
        ]);
    }

    /** POST /api/fake-paystation/transaction-status (header merchantId, field invoice_number, as PayStation v1). */
    public function status(Request $request): JsonResponse
    {
        $cfg = $this->enabled();
        if (! hash_equals((string) $cfg['merchant_id'], (string) $request->header('merchantId'))) {
            return $this->fail('2001', 'Invalid Token.');
        }
        $row = DB::table('fake_payment_transactions')->where('invoice_number', (string) $request->input('invoice_number'))->first();
        if (! $row) {
            return $this->fail('2001', 'Invalid Token.');
        }

        return response()->json(['status_code' => '200', 'status' => 'success', 'message' => 'Transaction found.', 'data' => [
            'invoice_number' => $row->invoice_number,
            'trx_status' => $row->status,
            'trx_id' => $row->trx_id,
            'payment_amount' => (string) $row->payment_amount,
            'order_date_time' => (string) $row->created_at,
            'payer_mobile_no' => null, // never collected, not even fake
            'payment_method' => $row->payment_method,
            'reference' => $row->invoice_number,
        ]]);
    }

    /** GET /api/fake-paystation/checkout/{invoice}?t=… : the demo hosted checkout. */
    public function checkout(Request $request, string $invoice): Response
    {
        $this->enabled();
        [$row, $payment] = $this->locate($invoice, (string) $request->query('t'));
        $order = Order::query()->findOrFail($payment->order_id);
        $event = Event::query()->find($order->event_id);
        $items = DB::table('order_items as oi')->join('ticket_types as tt', 'tt.id', '=', 'oi.ticket_type_id')
            ->where('oi.order_id', $order->id)->get(['tt.name', 'oi.quantity', 'oi.unit_price_minor']);

        return $this->html(view('payments.fake-checkout', [
            'row' => $row, 'order' => $order, 'event' => $event, 'items' => $items, 'token' => (string) $request->query('t'),
            'methods' => self::METHODS, 'action' => FakePayStationGateway::PROVIDER_PREFIX.'/checkout/'.$row->invoice_number,
        ])->render());
    }

    /** POST /api/fake-paystation/checkout/{invoice}: the customer's choice; ledger first, then the browser goes back. */
    public function act(Request $request, string $invoice): RedirectResponse
    {
        $this->enabled();
        [$row] = $this->locate($invoice, (string) $request->input('t'));
        $outcome = self::OUTCOMES[(string) $request->input('outcome')] ?? null;
        $method = array_key_exists((string) $request->input('method'), self::METHODS) ? (string) $request->input('method') : null;
        abort_if($outcome === null || ($outcome !== 'canceled' && $method === null), 422, 'Choose a demo payment method and an outcome.');

        $row = DB::transaction(function () use ($row, $outcome, $method) {
            $locked = DB::table('fake_payment_transactions')->where('id', $row->id)->lockForUpdate()->first();
            if ($locked->status === 'processing') { // once decided, a demo payment stays decided (like a real one)
                DB::table('fake_payment_transactions')->where('id', $row->id)->update([
                    'status' => $outcome, 'payment_method' => $outcome === 'canceled' ? null : $method,
                    'trx_id' => $outcome === 'success' ? FakePayStationGateway::TRX_PREFIX.strtoupper(Str::random(12)) : null,
                    'acted_at' => now(), 'updated_at' => now(),
                ]);
            }

            return DB::table('fake_payment_transactions')->where('id', $row->id)->first();
        });
        Log::info('fake_paystation.checkout', ['invoice_number' => $row->invoice_number, 'outcome' => $row->status, 'trx_id' => $row->trx_id, 'demo' => true]);

        // As PayStation: GET back to callback_url with unsigned hints; the app confirms via transaction-status.
        $hints = ['status' => ['success' => 'Successful', 'failed' => 'Failed', 'canceled' => 'Canceled'][$row->status] ?? 'Processing', 'invoice_number' => $row->invoice_number]
            + ($row->trx_id ? ['trx_id' => $row->trx_id] : []);

        return redirect()->away($row->callback_url.(str_contains($row->callback_url, '?') ? '&' : '?').http_build_query($hints));
    }

    /** @return array{0: object, 1: Payment} */
    private function locate(string $invoice, string $token): array
    {
        $row = DB::table('fake_payment_transactions')->where('invoice_number', $invoice)->first();
        abort_unless($row && $token !== '' && hash_equals($row->checkout_token_hash, hash('sha256', $token)), 404);
        // Only payments created by the fake driver can be "paid" here.
        $payment = Payment::query()->where('provider', FakePayStationGateway::NAME)->where('provider_payment_ref', $invoice)->first();
        abort_unless($payment, 404);

        return [$row, $payment];
    }

    /** The fake provider exists only while the fake driver is registered and allowed to boot. */
    private function enabled(): array
    {
        try {
            $this->gateways->driver(FakePayStationGateway::NAME);
        } catch (UnknownPaymentDriver|InvalidPaymentDriver) {
            abort(404);
        }

        return (array) config('tickabo.payments.drivers.'.FakePayStationGateway::NAME);
    }

    private function fail(string $code, string $message): JsonResponse
    {
        return response()->json(['status_code' => $code, 'status' => 'failed', 'message' => $message]);
    }

    private function html(string $html): Response
    {
        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
