<?php

namespace App\Modules\Orders\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Task 18 (OD-033): storage for the Idempotency-Key of POST /api/orders. Keys are scoped per customer,
 * stored only as SHA-256 hashes and forgotten after `tickabo.orders.idempotency_key_ttl_hours`.
 * Only OrderService writes here.
 *
 * Task 28 (OD-035): the same store holds guest keys (POST /api/guest/orders), scoped per buyer email per event.
 * A scope is the column that owns the key: a customer id (string, as before) means ['user_id' => id]; a guest
 * passes ['guest_scope' => hash] (OrderBuyer::keyScope()).
 */
final class OrderIdempotency
{
    public const HEADER = 'Idempotency-Key';

    /** 1 to 255 visible ASCII characters (a UUID is the expected client choice). */
    public static function isValidKey(string $key): bool
    {
        return (bool) preg_match('/^[\x21-\x7E]{1,255}$/', $key);
    }

    public static function hashKey(string $key): string
    {
        return hash('sha256', $key);
    }

    /** Short, non-reversible label for the audit trail, so support can match a client's key to its rows. */
    public static function fingerprint(string $keyHash): string
    {
        return substr($keyHash, 0, 16);
    }

    /** @param  array<string,int>  $lines  ticket_type_id => quantity, in any order */
    public static function requestHash(array $lines): string
    {
        ksort($lines, SORT_STRING);

        return hash('sha256', json_encode(array_map('intval', $lines)));
    }

    public static function ttlHours(): int
    {
        return max(1, (int) config('tickabo.orders.idempotency_key_ttl_hours', 24));
    }

    /** @return array<string, string> */
    private static function scope(string|array $scope): array
    {
        return is_array($scope) ? $scope : ['user_id' => $scope];
    }

    /** The live row for this customer + key that already points at an order, if any. */
    public function find(string|array $scope, string $keyHash): ?object
    {
        return DB::table('order_idempotency_keys')
            ->where(self::scope($scope))->where('key_hash', $keyHash)
            ->where('expires_at', '>', now())->whereNotNull('order_id')
            ->first();
    }

    /** The row for this customer + key, live or expired. Called under the customer's order lock. */
    public function current(string|array $scope, string $keyHash): ?object
    {
        return DB::table('order_idempotency_keys')->where(self::scope($scope))->where('key_hash', $keyHash)->first();
    }

    public function delete(string $id): void
    {
        DB::table('order_idempotency_keys')->where('id', $id)->delete();
    }

    /** Claims the key inside the order transaction (rolled back with it if the order fails). */
    public function claim(string|array $scope, string $keyHash, string $requestHash): string
    {
        $id = (string) Str::uuid7();
        $now = now();
        DB::table('order_idempotency_keys')->insert(self::scope($scope) + [
            'id' => $id,
            'key_hash' => $keyHash,
            'request_hash' => $requestHash,
            'expires_at' => $now->copy()->addHours(self::ttlHours()),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $id;
    }

    public function attach(string $id, string $orderId, ?string $paymentRedirectUrl): void
    {
        DB::table('order_idempotency_keys')->where('id', $id)
            ->update(['order_id' => $orderId, 'payment_redirect_url' => $paymentRedirectUrl, 'updated_at' => now()]);
    }

    /** Deletes expired keys. Run hourly by the scheduler (tickabo:prune-idempotency-keys). */
    public function prune(int $limit = 5000): int
    {
        $ids = DB::table('order_idempotency_keys')->where('expires_at', '<=', now())->limit($limit)->pluck('id');

        return $ids->isEmpty() ? 0 : DB::table('order_idempotency_keys')->whereIn('id', $ids)->delete();
    }
}
