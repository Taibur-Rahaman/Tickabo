<?php

namespace Tests\Support\Payments;

use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Payments\InvalidPaymentCallback;
use App\Modules\Orders\Payments\PaymentDriver;
use App\Modules\Orders\Payments\PaymentInitiation;
use App\Modules\Orders\Payments\VerifiedPaymentEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * In-memory test gateway that behaves the way docs/PAYMENT_GATEWAYS.md requires of a real one:
 *  - redirect flow (hosted checkout URL built from APP_URL),
 *  - callbacks are HMAC-signed AND the status is then confirmed against the "provider" (static $ledger),
 *    so a correctly signed callback for an unpaid payment is still refused.
 * Registered purely through config: payments.drivers.<name> = ['class' => FakeGateway::class, ...].
 */
class FakeGateway implements PaymentDriver
{
    public const SIGNATURE_HEADER = 'X-Fake-Signature';

    /** Provider-side truth: ref => ['status' => pending|paid|failed, 'amount' => int, 'currency' => string]. */
    public static array $ledger = [];

    public function __construct(
        protected string $secret,
        protected string $driverName = 'fakepay',
        protected bool $refunds = false,
        protected bool $verifies = true,
        protected string $driverFlow = self::FLOW_REDIRECT,
    ) {}

    public static function fromConfig(array $config): static
    {
        return new static(
            (string) ($config['secret'] ?? ''),
            (string) ($config['name'] ?? 'fakepay'),
            (bool) ($config['refunds'] ?? false),
            (bool) ($config['verifies'] ?? true),
            (string) ($config['flow'] ?? self::FLOW_REDIRECT),
        );
    }

    public static function reset(): void
    {
        static::$ledger = [];
    }

    public function name(): string
    {
        return $this->driverName;
    }

    public function supportsRefunds(): bool
    {
        return $this->refunds;
    }

    public function supportsServerVerification(): bool
    {
        return $this->verifies;
    }

    public function flow(): string
    {
        return $this->driverFlow;
    }

    public function initiate(Order $order): PaymentInitiation
    {
        $ref = 'FP-'.Str::upper(Str::random(16));
        static::$ledger[$ref] = ['status' => 'pending', 'amount' => $order->total_minor, 'currency' => $order->currency];

        return new PaymentInitiation($ref, rtrim((string) config('app.url'), '/').'/fake-checkout/'.$ref);
    }

    public function verifyCallback(Request $request): VerifiedPaymentEvent
    {
        // 1. Authenticate the callback.
        $body = $request->getContent();
        if (! hash_equals(hash_hmac('sha256', $body, $this->secret), (string) $request->header(self::SIGNATURE_HEADER))) {
            throw new InvalidPaymentCallback('Bad signature.');
        }
        $p = json_decode($body, true) ?: [];
        // 2. Confirm with the provider, server to server. The callback's own claims are never trusted.
        $truth = static::$ledger[$p['ref'] ?? ''] ?? null;
        if (! $truth || $truth['status'] === 'pending') {
            throw new InvalidPaymentCallback('Provider has not confirmed this payment.');
        }

        return new VerifiedPaymentEvent(
            $this->driverName, (string) ($p['event_id'] ?? ''), (string) $p['ref'],
            $truth['status'] === 'paid' ? VerifiedPaymentEvent::SUCCEEDED : VerifiedPaymentEvent::FAILED,
            (int) $truth['amount'], (string) $truth['currency'],
        );
    }

    /** What the provider would POST to /api/payments/<name>/callback. */
    public function signedCallback(string $ref): array
    {
        $body = json_encode(['ref' => $ref, 'event_id' => 'EVT-'.Str::random(10)]);

        return [$body, hash_hmac('sha256', $body, $this->secret)];
    }
}
