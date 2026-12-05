<?php

namespace Tests\Feature\Security;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

/** OD-028 (Task 12): order-create rate limits and the public event-list cache. */
class HighTrafficReadinessTest extends TestCase
{
    use RefreshDatabase;

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    private function orderBody(TicketType $type): array
    {
        return ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $type->id, 'quantity' => 1]]];
    }

    private function listCodes(string $qs = ''): array
    {
        return collect($this->getJson('/api/events'.$qs)->assertOk()->json('data'))->pluck('public_code')->all();
    }

    // ---- Rate limiting ----

    public function test_a_users_order_burst_past_the_limit_gets_429_with_retry_after_and_is_logged(): void
    {
        config(['tickabo.orders.rate_limit_per_user_per_minute' => 3, 'tickabo.orders.rate_limit_per_ip_per_minute' => 100]);
        [, , $type] = $this->publishedEvent();
        $buyer = $this->user(Role::CUSTOMER);
        Log::spy();

        for ($i = 0; $i < 3; $i++) {
            $this->as($buyer)->postJson('/api/orders', $this->orderBody($type))->assertCreated(); // under the limit: untouched
        }
        $res = $this->as($buyer)->postJson('/api/orders', $this->orderBody($type))->assertStatus(429);
        $this->assertGreaterThan(0, (int) $res->headers->get('Retry-After'));
        $this->assertLessThanOrEqual(60, (int) $res->headers->get('Retry-After'));
        $res->assertJsonPath('message', 'Too Many Attempts.')->assertJsonPath('retry_after', (int) $res->headers->get('Retry-After'));
        $this->assertSame(3, Order::query()->count(), 'the throttled request created nothing');
        $this->assertSame(3, $type->fresh()->reserved_quantity);

        Log::shouldHaveReceived('warning')->withArgs(function ($msg, $ctx) use ($buyer) {
            $line = json_encode($ctx);

            return $msg === 'rate_limited'
                && $ctx === ['limiter' => 'orders', 'key_type' => 'user', 'route' => 'orders.store', 'method' => 'POST']
                && ! str_contains($line, $buyer->id) && ! str_contains($line, $buyer->email) && ! str_contains($line, '127.0.0.1');
        })->once();

        // Another buyer is not affected by the first buyer's limit.
        $this->as($this->user(Role::CUSTOMER))->postJson('/api/orders', $this->orderBody($type))->assertCreated();

        // The window passes and the buyer can order again.
        $this->travel(61)->seconds();
        $this->as($buyer)->postJson('/api/orders', $this->orderBody($type))->assertCreated();
    }

    public function test_many_accounts_from_one_ip_hit_the_per_ip_limit(): void
    {
        config(['tickabo.orders.rate_limit_per_user_per_minute' => 10, 'tickabo.orders.rate_limit_per_ip_per_minute' => 4]);
        [, , $type] = $this->publishedEvent();
        Log::spy();

        for ($i = 0; $i < 4; $i++) {
            $this->as($this->user(Role::CUSTOMER))->postJson('/api/orders', $this->orderBody($type))->assertCreated();
        }
        $this->as($this->user(Role::CUSTOMER))->postJson('/api/orders', $this->orderBody($type))->assertStatus(429)->assertHeader('Retry-After');
        Log::shouldHaveReceived('warning')->withArgs(fn ($msg, $ctx) => $msg === 'rate_limited' && $ctx['limiter'] === 'orders' && $ctx['key_type'] === 'ip')->once();

        // A different IP is unaffected.
        $this->as($this->user(Role::CUSTOMER))->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->postJson('/api/orders', $this->orderBody($type))->assertCreated();
    }

    public function test_limits_come_from_config_with_the_documented_defaults(): void
    {
        $this->assertSame(10, config('tickabo.orders.rate_limit_per_user_per_minute'));
        $this->assertSame(60, config('tickabo.orders.rate_limit_per_ip_per_minute'));
        $this->assertSame(60, config('tickabo.events.list_cache_ttl_seconds'));
        $this->assertSame(60, config('tickabo.rate_limits.public_read_per_minute'));
    }

    public function test_other_named_limiters_are_logged_too_and_keep_their_429(): void
    {
        Log::spy();
        $user = $this->user(Role::CUSTOMER);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'wrong-password']);
        }
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'wrong-password'])->assertStatus(429)->assertHeader('Retry-After');
        Log::shouldHaveReceived('warning')->withArgs(fn ($msg, $ctx) => $msg === 'rate_limited' && $ctx['limiter'] === 'login' && $ctx['route'] === 'auth.login'
            && ! str_contains(json_encode($ctx), $user->email))->once();
    }

    // ---- Event-list cache ----

    public function test_the_list_is_served_from_cache_until_the_ttl_passes(): void
    {
        [$event] = $this->publishedEvent();
        $this->assertSame([$event->public_code], $this->listCodes());

        // A row written behind the application's back (no model events): the cached list does not see it...
        $sneaky = (string) Str::uuid();
        DB::table('events')->insert([
            'id' => $sneaky, 'public_code' => 'EV-ZZZZZZ', 'organizer_id' => $event->organizer_id, 'title' => 'Raw', 'venue' => 'X',
            'timezone' => 'Asia/Dhaka', 'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHour(),
            'status' => Event::STATUS_PUBLISHED, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $queries = 0;
        DB::listen(function ($q) use (&$queries) {
            if (str_contains($q->sql, 'from "events"') || str_contains($q->sql, 'from `events`')) {
                $queries++;
            }
        });
        $this->assertSame([$event->public_code], $this->listCodes());
        $this->assertSame(0, $queries, 'a repeat read must not query the events table');

        // ...and the TTL bounds how long it stays hidden.
        $this->travel(61)->seconds();
        $this->assertSame(['EV-ZZZZZZ', $event->public_code], $this->listCodes());

        // Different filters/pages are cached separately and never mixed up.
        $this->assertSame([$event->public_code], $this->listCodes('?q=Dhaka'));
        $this->assertSame(['EV-ZZZZZZ'], $this->listCodes('?per_page=1'));
        $this->assertSame([$event->public_code], $this->listCodes('?per_page=1&page=2'));
    }

    public function test_publish_update_unpublish_and_cancel_refresh_the_list_at_once(): void
    {
        $org = $this->organizer();
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $id = $this->as($owner)->postJson('/api/organizer/events', [
            'organizer_id' => $org->id, 'title' => 'Eid Mela', 'venue' => 'Bashundhara',
            'starts_at' => now()->addDays(20)->toIso8601String(), 'ends_at' => now()->addDays(20)->addHours(4)->toIso8601String(),
        ])->assertCreated()->json('data.id');
        $this->as($owner)->postJson("/api/organizer/events/{$id}/ticket-types", [
            'name' => 'General', 'price_minor' => 50000, 'total_quantity' => 10,
            'sale_starts_at' => now()->subDay()->toIso8601String(), 'sale_ends_at' => now()->addDays(19)->toIso8601String(),
        ])->assertCreated();
        $this->assertSame([], $this->listCodes()); // draft: cached as empty

        $this->requestAndApprove($owner, Event::findOrFail($id));
        $this->bindGates($owner, Event::findOrFail($id)); // OD-049
        $code = $this->as($owner)->postJson("/api/organizer/events/{$id}/publish")->assertOk()->json('data.public_code');
        $this->assertSame([$code], $this->listCodes());

        $this->as($owner)->patchJson("/api/organizer/events/{$id}", ['title' => 'Eid Mela 2027'])->assertOk();
        $this->assertSame('Eid Mela 2027', $this->getJson('/api/events')->json('data.0.title'));

        $this->as($owner)->postJson("/api/organizer/events/{$id}/unpublish")->assertOk();
        $this->assertSame([], $this->listCodes());

        $this->as($owner)->postJson("/api/organizer/events/{$id}/publish")->assertOk();
        $this->assertSame([$code], $this->listCodes());

        $this->as($owner)->postJson("/api/organizer/events/{$id}/cancel", ['reason' => 'Venue flooded'])->assertOk();
        $this->assertSame([], $this->listCodes());
    }

    public function test_a_stale_cached_list_can_never_cause_an_oversell(): void
    {
        [$event, , $type] = $this->publishedEvent(capacity: 2);
        $this->assertSame([$event->public_code], $this->listCodes()); // cached while 2 are available

        $this->as($this->user(Role::CUSTOMER))->postJson('/api/orders', ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $type->id, 'quantity' => 2]]])->assertCreated();
        $this->assertSame([$event->public_code], $this->listCodes()); // still listed (stale is allowed)...

        // ...but the order path reads the locked row: sold out is sold out, exactly as before.
        $this->as($this->user(Role::CUSTOMER))->postJson('/api/orders', $this->orderBody($type))
            ->assertStatus(409)->assertJsonPath('ticket_type_id', $type->id)->assertJsonPath('available', 0);
        $this->assertSame([2, 0], [$type->fresh()->reserved_quantity, $type->fresh()->sold_quantity]);

        // The list itself carries no availability or price, so it cannot advertise a ticket that is gone.
        // Task 27 (OD-034): it also lists the event's offered gateways, names only (no availability or price either).
        $row = $this->getJson('/api/events')->json('data.0');
        $this->assertSame(['public_code', 'title', 'venue', 'timezone', 'starts_at', 'ends_at', 'payment_gateways'], array_keys($row));
    }

    public function test_cache_can_be_switched_off_and_bad_input_is_never_cached(): void
    {
        config(['tickabo.events.list_cache_ttl_seconds' => 0]);
        [$event] = $this->publishedEvent();
        $this->listCodes();
        DB::table('events')->where('id', $event->id)->update(['title' => 'Changed directly']);
        $this->assertSame('Changed directly', $this->getJson('/api/events')->json('data.0.title'));

        $this->getJson('/api/events?per_page=500')->assertUnprocessable();
    }
}
