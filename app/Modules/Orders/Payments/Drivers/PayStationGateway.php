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
 * Task 9: PayStation Hosted Checkout (PayStation's public documentation page, checked 2026-11-25).
 *
 * initiate():      POST {base}/initiate-payment (form fields; merchantId + password in the body) with
 *                  invoice_number = the order's public code (unique per order; PayStation refuses reuse, 1008).
 *                  The customer is redirected to the returned payment_url.
 * verifyCallback(): PayStation signs NOTHING (neither the browser redirect nor the Merchant IPN). Every callback
 *                  field is an untrusted hint: only invoice_number is used, to find OUR payment row. The
 *                  authoritative answer is POST {base}/transaction-status (header merchantId), from which status,
 *                  amount and trx_id are taken and checked against the stored payment. Amount: with
 *                  pay_with_charge the customer pays the order total PLUS PayStation's charge (live 2026-12-09:
 *                  a ৳1 order was confirmed as ৳1.11), so the confirmed amount is checked against the order
 *                  total plus that charge (bounded), not for exact equality — see amountMatches().
 * Refunds:         PayStation documents no refund API, so supportsRefunds() is false. Refunds stay manual
 *                  records (refund_mode: manual_record); finance refunds in the PayStation dashboard.
 *
 * Secrets (merchant id, password) come only from config/.env and are never logged or put in audit metadata.
 */
final class PayStationGateway implements PaymentDriver
{
    public const NAME = 'paystation';

    /**
     * Sanity ceiling on the gateway charge a customer can bear, as a fraction of the order total.
     * PayStation's charge is method-dependent and set by PayStation (documented customer-bears rates
     * top out at 3.21% Amex; the live sandbox observation on 2026-12-09 was 11% on a ৳1 order), so
     * Tickabo cannot compute the exact charged total — it can only bound it. 25% is deliberately far
     * above any real fee while still refusing absurd amounts (wrong invoice / garbage answer). It is
     * a guard, not a fee schedule: the 11% itself should be confirmed with PayStation support.
     */
    private const MAX_CUSTOMER_CHARGE_RATE = 0.25;

    /**
     * Does the amount PayStation confirmed cover this order? The Payment row stores the bare order
     * total (OrderService creates it from the order total), while /transaction-status returns the
     * total the customer actually paid — order + gateway charge when pay_with_charge is on (OD-045),
     * exactly the order total when the merchant bears the charge. Exact equality is therefore only
     * correct when the merchant bears the charge; with customer-pays, the confirmed amount must be
     * at least the order total (no underpayment, no free tickets) and at most the order total plus
     * the sanity ceiling above.
     */
    private function amountMatches(int $confirmedMinor, int $orderMinor): bool
    {
        if (! $this->customerPaysCharge) {
            return $confirmedMinor === $orderMinor;
        }

        return $confirmedMinor >= $orderMinor
            && $confirmedMinor <= $orderMinor + (int) ceil($orderMinor * self::MAX_CUSTOMER_CHARGE_RATE);
    }

    public function __construct(
        private readonly string $merchantId,
        private readonly string $password,
        private readonly string $baseUrl,
        private readonly string $callbackUrl,
        private readonly bool $customerPaysCharge = false,
        private readonly int $timeoutSeconds = 15,
        /** Only PayStation's own hosts (config, not .env) may receive our credentials or send customers to checkout. */
        private readonly array $hosts = [],
    ) {}

    public static function fromConfig(array $config): static
    {
        foreach (['merchant_id', 'password', 'base_url'] as $key) {
            if (! is_string($config[$key] ?? null) || trim($config[$key]) === '') {
                throw new InvalidPaymentDriver("payments.drivers.paystation.{$key} is not configured.");
            }
        }
        $hosts = array_values(array_filter((array) ($config['allowed_hosts'] ?? []), 'is_string'));
        $base = rtrim($config['base_url'], '/');
        if (! in_array(parse_url($base, PHP_URL_HOST), $hosts, true) || parse_url($base, PHP_URL_SCHEME) !== 'https') {
            throw new InvalidPaymentDriver('payments.drivers.paystation.base_url must be https on one of: '.implode(', ', $hosts).'.');
        }
        // Built from APP_URL only, never from request input.
        $callback = rtrim((string) config('app.url'), '/').'/api/payments/'.self::NAME.'/callback';
        if (parse_url($base, PHP_URL_HOST) === ($config['production_host'] ?? null) && parse_url($callback, PHP_URL_SCHEME) !== 'https') {
            throw new InvalidPaymentDriver('PayStation production needs APP_URL on https.');
        }

        // OD-045: a config block without the key defaults to customer-pays, like the env default.
        return new static(
            trim($config['merchant_id']), $config['password'], $base, $callback,
            (bool) ($config['customer_pays_charge'] ?? true), max(1, (int) ($config['timeout_seconds'] ?? 15)), $hosts,
        );
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function supportsRefunds(): bool
    {
        return false; // no refund API in PayStation's public docs
    }

    public function supportsServerVerification(): bool
    {
        return true; // Transaction Status API
    }

    public function flow(): string
    {
        return self::FLOW_REDIRECT;
    }

    public function initiate(Order $order): PaymentInitiation
    {
        if ($order->currency !== 'BDT') {
            throw ValidationException::withMessages(['items' => 'PayStation accepts BDT only.']);
        }
        // The docs define payment_amount as an integer (whole taka).
        if ($order->total_minor % 100 !== 0) {
            throw ValidationException::withMessages(['items' => 'This payment method needs a total in whole taka.']);
        }
        // Task 28 (OD-035): a guest order carries its own buyer contact; an account order reads the account as before.
        // OD-043: the phone is the buyer's own number in both cases (guest buyer_phone, account contact_phone).
        // No fallback number exists any more: an order without one cannot start a payment at all.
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
            throw new ServiceUnavailableHttpException(30, 'The payment provider is not reachable. Please try again.');
        }
        $body = $res->json();
        $url = is_array($body) ? ($body['payment_url'] ?? null) : null;
        if (! $res->successful() || ! is_array($body) || (string) ($body['status_code'] ?? '') !== '200' || ! is_string($url)
            || parse_url($url, PHP_URL_SCHEME) !== 'https' || ! in_array(parse_url($url, PHP_URL_HOST), $this->hosts, true)) {
            // Provider codes only; the response never contains our credentials.
            throw new ServiceUnavailableHttpException(30, 'The payment provider refused to start the payment (code '.substr((string) ($body['status_code'] ?? $res->status()), 0, 10).').');
        }

        return new PaymentInitiation($order->public_code, $url);
    }

    public function verifyCallback(Request $request): VerifiedPaymentEvent
    {
        // Hints only. invoice_number locates OUR payment; nothing else from the request decides anything.
        $invoice = $request->input('invoice_number');
        if (! is_string($invoice) || ! PublicCode::isValid('OR', 10, $invoice)) {
            throw new InvalidPaymentCallback('paystation: missing or malformed invoice_number');
        }
        $payment = Payment::query()->where('provider', self::NAME)->where('provider_payment_ref', $invoice)->first();
        if (! $payment) {
            throw new InvalidPaymentCallback('paystation: unknown invoice_number');
        }
        $hintCurrency = $request->input('currency');
        if ($payment->currency !== 'BDT' || ($hintCurrency !== null && $hintCurrency !== 'BDT')) {
            throw new InvalidPaymentCallback('paystation: currency is not BDT');
        }

        try {
            $res = Http::asForm()->acceptJson()->timeout($this->timeoutSeconds)
                ->withHeaders(['merchantId' => $this->merchantId])
                ->post($this->baseUrl.'/transaction-status', ['invoice_number' => $invoice]);
        } catch (ConnectionException) {
            throw new InvalidPaymentCallback('paystation: status API unreachable');
        }
        $body = $res->json();
        $data = is_array($body) ? ($body['data'] ?? null) : null;
        if (! $res->successful() || (string) ($body['status_code'] ?? '') !== '200' || ! is_array($data)) {
            throw new InvalidPaymentCallback('paystation: status API did not confirm the transaction');
        }
        if ((string) ($data['invoice_number'] ?? '') !== $invoice) {
            throw new InvalidPaymentCallback('paystation: status API answered for another invoice');
        }

        $status = strtolower(trim((string) ($data['trx_status'] ?? '')));
        if ($status === 'failed' || $status === 'cancelled' || $status === 'canceled') {
            // A cancelled payment is final, like a failed one: fail the order and release the stock
            // instead of leaving it pending until expiry. Live PayStation reports "cancelled";
            // the demo driver reports "canceled" — accept both spellings.
            return new VerifiedPaymentEvent(self::NAME, $status.':'.$invoice, $invoice, VerifiedPaymentEvent::FAILED, $payment->amount_minor, 'BDT');
        }
        if ($status !== 'success' && $status !== 'successful') {
            // Live PayStation reports a paid transaction as "successful" (order OR-X8BT5UDZMD,
            // 2026-12-09); the old check accepted only "success", so every real successful
            // payment was rejected and the order stayed pending.
            throw new InvalidPaymentCallback('paystation: transaction is not final ('.substr($status, 0, 20).')');
        }

        $trxId = (string) ($data['trx_id'] ?? '');
        if ($trxId === '' || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $trxId)) {
            throw new InvalidPaymentCallback('paystation: status API returned no transaction id');
        }
        $hintTrx = $request->input('trx_id');
        if ($hintTrx !== null && (! is_string($hintTrx) || ! hash_equals($trxId, $hintTrx))) {
            throw new InvalidPaymentCallback('paystation: callback trx_id does not match the provider');
        }
        $amount = self::toMinor($data['payment_amount'] ?? null);
        if ($amount === null || ! $this->amountMatches($amount, $payment->amount_minor)) {
            throw new InvalidPaymentCallback('paystation: confirmed amount does not match the order');
        }

        // The event carries the ORDER amount (what the payment row and settlement expect); the
        // charge is PayStation's, not the order's. The confirmed total rides along for the audit
        // trail (PaymentService records it on payment.succeeded).
        return new VerifiedPaymentEvent(self::NAME, 'trx:'.$trxId, $invoice, VerifiedPaymentEvent::SUCCEEDED, $payment->amount_minor, 'BDT', $amount);
    }

    /** "120", "120.5", "120.50", 120 or 120.5 (taka) => paisa. Anything else => null. */
    public static function toMinor(mixed $taka): ?int
    {
        if (is_int($taka)) {
            return $taka >= 0 ? $taka * 100 : null;
        }
        if (is_float($taka)) {
            // PayStation's docs show amounts as JSON numbers as well as strings; a float is the
            // same taka value. Round to the nearest paisa (1.11 * 100 is 110.999... in binary).
            return is_finite($taka) && $taka >= 0 ? (int) round($taka * 100) : null;
        }
        if (! is_string($taka) || ! preg_match('/^(\d{1,9})(?:\.(\d{1,2}))?$/', $taka, $m)) {
            return null;
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
    }
}
