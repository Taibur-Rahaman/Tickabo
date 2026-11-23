<?php

namespace App\Modules\Orders\Payments;

use App\Modules\Orders\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Simulated provider for v1. No real money moves. It still behaves like a real gateway on the
 * security points that matter: callbacks are HMAC-SHA256 signed with a secret from .env, carry a
 * timestamp (replay window), and are verified server-side before anything is trusted.
 *
 * A "simulated provider" sends callbacks via: php artisan tickabo:simulate-payment OR-XXXXXXXXXX success
 */
final class SimulatedPaymentGateway implements PaymentDriver
{
    public const SIGNATURE_HEADER = 'X-Simulated-Signature';
    private const MAX_SKEW_SECONDS = 600;

    public function __construct(private readonly ?string $secret) {}

    /**
     * Secret: payments.drivers.simulated.secret (SIMULATED_PAYMENT_SECRET). Falls back for one release to the
     * deprecated payments.simulated.secret key, so an older config/tickabo.php or a cached config keeps working.
     */
    public static function fromConfig(array $config): static
    {
        return new static($config['secret'] ?? config('tickabo.payments.simulated.secret'));
    }

    public function name(): string
    {
        return 'simulated';
    }

    /** v1 (A7): no money moves, so there is nothing to refund at a provider. Refunds are manual records. */
    public function supportsRefunds(): bool
    {
        return false;
    }

    /** Callbacks are HMAC-authenticated with a server-held secret and amount/currency are re-checked server-side. */
    public function supportsServerVerification(): bool
    {
        return true;
    }

    public function flow(): string
    {
        return self::FLOW_SIMULATED;
    }

    public function initiate(Order $order): PaymentInitiation
    {
        // No hosted page in v1; the order is paid by a signed simulated callback.
        return new PaymentInitiation('SIM-'.Str::lower(bin2hex(random_bytes(12))));
    }

    public function verifyCallback(Request $request): VerifiedPaymentEvent
    {
        $secret = $this->requireSecret();
        $p = $request->json()->all();

        foreach (['event_id', 'payment_ref', 'status', 'amount_minor', 'currency', 'timestamp'] as $k) {
            if (! array_key_exists($k, $p)) {
                throw new InvalidPaymentCallback("Missing field {$k}.");
            }
        }
        if (! is_int($p['amount_minor']) || ! is_int($p['timestamp'])
            || ! in_array($p['status'], [VerifiedPaymentEvent::SUCCEEDED, VerifiedPaymentEvent::FAILED], true)) {
            throw new InvalidPaymentCallback('Malformed callback.');
        }
        $given = (string) $request->header(self::SIGNATURE_HEADER, '');
        if (! hash_equals(self::signatureFor($p, $secret), $given)) {
            throw new InvalidPaymentCallback('Bad signature.');
        }
        if (abs(time() - $p['timestamp']) > self::MAX_SKEW_SECONDS) {
            throw new InvalidPaymentCallback('Callback outside the allowed time window.');
        }

        return new VerifiedPaymentEvent('simulated', (string) $p['event_id'], (string) $p['payment_ref'], $p['status'], $p['amount_minor'], (string) $p['currency']);
    }

    /** Builds a signed callback body + signature, as the simulated provider would send it. */
    public function buildCallback(string $paymentRef, string $status, int $amountMinor, string $currency): array
    {
        $payload = [
            'event_id' => 'SIMEVT-'.Str::lower(bin2hex(random_bytes(8))),
            'payment_ref' => $paymentRef,
            'status' => $status,
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'timestamp' => time(),
        ];

        return [$payload, self::signatureFor($payload, $this->requireSecret())];
    }

    public static function signatureFor(array $p, string $secret): string
    {
        $canonical = implode("\n", [$p['event_id'], $p['payment_ref'], $p['status'], $p['amount_minor'], $p['currency'], $p['timestamp']]);

        return hash_hmac('sha256', $canonical, $secret);
    }

    private function requireSecret(): string
    {
        if (! is_string($this->secret) || strlen($this->secret) < 32) {
            throw new InvalidPaymentCallback('SIMULATED_PAYMENT_SECRET is not configured (min 32 chars).');
        }

        return $this->secret;
    }
}
