<?php

namespace App\Modules\Events\Services;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * OD-028 (Task 12): short-lived cache for the public event list (GET /api/events).
 *
 * The list shows only published, upcoming events: no prices, no availability. So a stale entry can at worst
 * list an event that changed within the TTL; it can never say a ticket is available. Ordering never reads
 * this cache: OrderService locks and re-reads the ticket_type rows itself.
 *
 * Invalidation: every page/filter combination is stored under the current "generation". Any event write
 * (create, update, publish, unpublish, cancel, delete) starts a new generation after its transaction commits,
 * so the next read rebuilds. Old generations simply expire. Works with any cache store (database by default).
 */
final class EventListCache
{
    private const GENERATION_KEY = 'tickabo:events:list:generation';

    public static function ttl(): int
    {
        return max(0, (int) config('tickabo.events.list_cache_ttl_seconds', 60));
    }

    /** @param  Closure(): array  $build */
    public static function remember(array $params, Closure $build): array
    {
        $ttl = self::ttl();
        if ($ttl === 0) {
            return $build();
        }
        ksort($params);
        $key = 'tickabo:events:list:'.self::generation().':'.hash('sha256', json_encode($params));

        return Cache::remember($key, $ttl, $build);
    }

    public static function invalidate(): void
    {
        Cache::forever(self::GENERATION_KEY, Str::random(16));
    }

    private static function generation(): string
    {
        return Cache::rememberForever(self::GENERATION_KEY, fn () => Str::random(16));
    }
}
