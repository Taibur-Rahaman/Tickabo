<?php

namespace App\Modules\Orders\Payments\Drivers;

use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Payments\InvalidPaymentCallback;
use App\Modules\Orders\Payments\InvalidPaymentDriver;
use App\Modules\Orders\Payments\PaymentDriver;
use App\Modules\Orders\Payments\PaymentInitiation;
use App\Modules\Orders\Payments\VerifiedPaymentEvent;
use App\Modules\Orders\Services\OrderContact;
use App\Support\PublicCode;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * Task 20 (OD-033): FAKE PayStation, for demos. A copy of PayStationGateway's code path, step for step:
 * same form fields, same Transaction Status check, same failure modes. The only differences:
 *
 *  - every HTTP call goes to the in-app fake provider (FakePayStationController, /api/fake-paystation/*),
 *    a real HTTP request through Laravel's client to APP_URL's own host. fromConfig() refuses any other
 *    host, so this driver can never send anything to PayStation or anywhere else;
 *  - the merchant id and password are demo placeholders ("demo-merchant"/"demo-password");
 *  - a confirmed transaction id must start with FAKE-, so demo payments are recognisable everywhere;
 *  - it refuses to boot when APP_ENV=production unless FAKE_PAYMENTS_ENABLED=true.
 *
 * Never a go-live driver. No refund API (mirrors PayStation), so refunds stay manual records.
 */
final class FakePayStationGateway implements PaymentDriver
{
    public const NAME = 'fake';

    public const TRX_PREFIX = 'FAKE-';

    public const PROVIDER_PREFIX = '/api/fake-paystation';

    public function __construct(
        private readonly string $merchantId,
        private readonly string $password,
        private readonly string $baseUrl,
        private readonly string $callbackUrl,
        private readonly bool $customerPaysCharge = false,
        private readonly int $timeoutSeconds = 10,
        private readonly string $appOrigin = '',
    ) {}

    public static function fromConfig(array $config): static
    {
        if (app()->environment('production') && ! ($config['enabled_in_production'] ?? false)) {
            throw new InvalidPaymentDriver('The fake payment driver is disabled in production. Set FAKE_PAYMENTS_ENABLED=true only for a deliberate demo.');
        }
        foreach (['merchant_id', 'password'] as $key) {
            if (! is_string($config[$key] ?? null) || trim($config[$key]) === '') {
                throw new InvalidPaymentDriver("payments.drivers.fake.{$key} is not configured.");
            }
        }
        $origin = self::originOf((string) config('app.url'));
        if ($origin === null) {
            throw new InvalidPaymentDriver('The fake payment driver needs APP_URL (it only talks to this app).');
        }
        $base = rtrim((string) ($config['base_url'] ?: $origin.self::PROVIDER_PREFIX), '/');
        // By construction: the fake provider is THIS app. Any other host (PayStation's included) is refused.
        if (self::originOf($base) !== $origin) {
            throw new InvalidPaymentDriver('payments.drivers.fake.base_url must be on APP_URL\'s own host.');
        }
        $callback = $origin.'/api/payments/'.self::NAME.'/callback';

        return new static(
            trim($config['merchant_id']), $config['password'], $base, $callback,
            false, max(1, (int) ($config['timeout_seconds'] ?? 10)), $origin,
        );
    }

    /** scheme://host[:port] of a URL, or null. */
    public static function originOf(string $url): ?string
    {
        $p = parse_url($url);
        if (! is_array($p) || ! in_array($p['scheme'] ?? '', ['http', 'https'], true) || empty($p['host'])) {
            return null;
        }

        return strtolower($p['scheme'].'://'.$p['host']).(isset($p['port']) ? ':'.$p['port'] : '');
    }

    private function isOwnUrl(string $url): bool
    {
        return self::originOf($url) === $this->appOrigin;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function supportsRefunds(): bool
    {
        return false; // mirrors PayStation: no refund API, refunds stay manual records
    }

    public function supportsServerVerification(): bool
    {
        return true; // the fake Transaction Status API
    }

    public function flow(): string
    {
        return self::FLOW_REDIRECT;
    }

    public function initiate(Order $order): PaymentInitiation
    {
        if ($order->currency !== 'BDT') {
            throw ValidationException::withMessages(['items' => 'PayStation (demo) accepts BDT only.']);
        }
        // The docs define payment_amount as an integer (whole taka).
        if ($order->total_minor % 100 !== 0) {
            throw ValidationException::withMessages(['items' => 'This payment method needs a total in whole taka.']);
        }
        // Task 28 (OD-035): a guest order carries its own buyer contact; an account order reads the account as before.
        // OD-043: the phone is the buyer's own number in both cases; no fallback number exists any more, so an
        // order without one cannot start a payment at all (mirrors the real driver).
        $customer = OrderContact::of($order);
        if ($customer->phone === null) {
            throw ValidationException::withMessages(['buyer.phone' => 'A phone number is required to start the payment. Add one at checkout and try again.']);
        }

        try {
            $res = Http::asForm()->acceptJson()->timeout($this->timeoutSeconds)->post($this->baseUrl.'/initiate-payment', [
                'merchantId' => $this->merchantId,
                'password' => $this->password,
                'invoice_number' => $order->public_code,
                'currency' => 'BDT',
                'payment_amount' => intdiv($order->total_minor, 100),
                'pay_with_charge' => $this->customerPaysCharge ? 1 : 0,
                'reference' => $order->public_code,
                'cust_name' => mb_substr((string) $customer->name, 0, 100) ?: 'Tickabo customer',
                'cust_phone' => $customer->phone,
                'cust_email' => (string) $customer->email,
                'callback_url' => $this->callbackUrl,
            ]);
        } catch (ConnectionException) {
            throw new ServiceUnavailableHttpException(30, 'The demo payment provider is not reachable. Please try again.');
        }
        $body = $res->json();
        $url = is_array($body) ? ($body['payment_url'] ?? null) : null;
        if (! $res->successful() || ! is_array($body) || (string) ($body['status_code'] ?? '') !== '200' || ! is_string($url)
            || ! $this->isOwnUrl($url)) {
            // Provider codes only; the response never contains our credentials.
            throw new ServiceUnavailableHttpException(30, 'The demo payment provider refused to start the payment (code '.substr((string) ($body['status_code'] ?? $res->status()), 0, 10).').');
        }

        return new PaymentInitiation($order->public_code, $url);
    }

    public function verifyCallback(Request $request): VerifiedPaymentEvent
    {
        // Hints only. invoice_number locates OUR payment; nothing else from the request decides anything.
        $invoice = $request->input('invoice_number');
        if (! is_string($invoice) || ! PublicCode::isValid('OR', 10, $invoice)) {
            throw new InvalidPaymentCallback('fake-paystation: missing or malformed invoice_number');
        }
        $payment = Payment::query()->where('provider', self::NAME)->where('provider_payment_ref', $invoice)->first();
        if (! $payment) {
            throw new InvalidPaymentCallback('fake-paystation: unknown invoice_number');
        }
        $hintCurrency = $request->input('currency');
        if ($payment->currency !== 'BDT' || ($hintCurrency !== null && $hintCurrency !== 'BDT')) {
            throw new InvalidPaymentCallback('fake-paystation: currency is not BDT');
        }

        try {
            $res = Http::asForm()->acceptJson()->timeout($this->timeoutSeconds)
                ->withHeaders(['merchantId' => $this->merchantId])
                ->post($this->baseUrl.'/transaction-status', ['invoice_number' => $invoice]);
        } catch (ConnectionException) {
            throw new InvalidPaymentCallback('fake-paystation: status API unreachable');
        }
        $body = $res->json();
        $data = is_array($body) ? ($body['data'] ?? null) : null;
        if (! $res->successful() || (string) ($body['status_code'] ?? '') !== '200' || ! is_array($data)) {
            throw new InvalidPaymentCallback('fake-paystation: status API did not confirm the transaction');
        }
        if ((string) ($data['invoice_number'] ?? '') !== $invoice) {
            throw new InvalidPaymentCallback('fake-paystation: status API answered for another invoice');
        }

        $status = strtolower((string) ($data['trx_status'] ?? ''));
        if ($status === 'failed') {
            return new VerifiedPaymentEvent(self::NAME, 'failed:'.$invoice, $invoice, VerifiedPaymentEvent::FAILED, $payment->amount_minor, 'BDT');
        }
        if ($status !== 'success') {
            throw new InvalidPaymentCallback('fake-paystation: transaction is not final ('.substr($status, 0, 20).')');
        }

        $trxId = (string) ($data['trx_id'] ?? '');
        if ($trxId === '' || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $trxId)) {
            throw new InvalidPaymentCallback('fake-paystation: status API returned no transaction id');
        }
        if (! str_starts_with($trxId, self::TRX_PREFIX)) {
            // Demo data must always be recognisable: a fake payment can only ever carry a FAKE- transaction id.
            throw new InvalidPaymentCallback('fake-paystation: transaction id is not a demo id');
        }
        $hintTrx = $request->input('trx_id');
        if ($hintTrx !== null && (! is_string($hintTrx) || ! hash_equals($trxId, $hintTrx))) {
            throw new InvalidPaymentCallback('fake-paystation: callback trx_id does not match the provider');
        }
        $amount = PayStationGateway::toMinor($data['payment_amount'] ?? null); // the real driver's parser
        if ($amount === null || $amount !== $payment->amount_minor) {
            throw new InvalidPaymentCallback('fake-paystation: confirmed amount does not match the order');
        }

        return new VerifiedPaymentEvent(self::NAME, 'trx:'.$trxId, $invoice, VerifiedPaymentEvent::SUCCEEDED, $amount, 'BDT');
    }
}
