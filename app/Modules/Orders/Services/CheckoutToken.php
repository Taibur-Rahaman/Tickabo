<?php

namespace App\Modules\Orders\Services;

use App\Modules\Orders\Models\Order;

/**
 * Brief J: the buyer browser's proof that it placed this order, so the post-purchase page can hand it the
 * ticket PDFs straight away: no code entry, no email check.
 *
 * The token is an HMAC (APP_KEY) over the order's id and public code. It is returned exactly once per create
 * call, in the body of POST /api/guest/orders (an idempotent replay returns the same token, since it is
 * derived, not stored), kept by the page in sessionStorage for that tab only, and sent back in a request
 * BODY, never a URL. Without APP_KEY it cannot be made for any order, and the token of one order says
 * nothing about another. It is accepted only for checkout_token_ttl_hours after the order was created;
 * after that the buyer still has the PDFs attached to the ticket email.
 */
final class CheckoutToken
{
    public static function for(Order $order): string
    {
        $mac = hash_hmac('sha256', 'tickabo-checkout|'.$order->id.'|'.$order->public_code, self::key(), true);

        return rtrim(strtr(base64_encode($mac), '+/', '-_'), '=');
    }

    public static function matches(Order $order, string $token): bool
    {
        if (! hash_equals(self::for($order), $token)) {
            return false;
        }
        $created = $order->created_at;
        $ttl = max(1, (int) config('tickabo.tickets.checkout_token_ttl_hours', 72));

        return $created !== null && $created->copy()->addHours($ttl)->isFuture();
    }

    private static function key(): string
    {
        $key = (string) config('app.key');
        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);
            $key = $decoded === false ? $key : $decoded;
        }
        if ($key === '') {
            throw new \RuntimeException('APP_KEY is not set; checkout tokens cannot be made.');
        }

        return $key;
    }
}
