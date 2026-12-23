<?php

namespace Tests\Feature\BriefN;

use App\Modules\Identity\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Brief N item 1: "Too many requests. Wait a minute." on /admin/organizer-applications and
 * the Organizer dashboard during normal signed-in use.
 *
 * Root causes pinned here:
 *  - every admin API call (reads included) shared ONE 60/min bucket per user, while the
 *    dashboard alone fans out ~18 reads on load and polls 6 more every 30 s per open tab;
 *  - the organizer connect-request inbox was an inline throttle:60,1, and Laravel keys
 *    inline throttles by the user alone — one counter shared with portal switches, PDF
 *    downloads, scanner assignments and every other inline throttle.
 */
class LaneARateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_reads_do_not_trip_the_rate_limit_during_normal_panel_use(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);

        // Well past the old shared 60/min ceiling: a dashboard load + polling + opening
        // Organizer applications in the same minute must all answer.
        for ($i = 0; $i < 90; $i++) {
            $this->actingAs($super, 'sanctum')
                ->getJson('/api/admin/organizer-applications')
                ->assertOk();
        }
    }

    public function test_admin_writes_keep_their_ceiling_and_reads_stay_open_after_it(): void
    {
        config(['tickabo.rate_limits.admin_per_minute' => 2]);
        $super = $this->user(Role::SUPER_ADMIN);

        // Writes still throttle (the fake id 404s/422s past the middleware, never 429 first).
        $this->actingAs($super, 'sanctum')->postJson('/api/admin/organizer-applications/999999/approve')->assertStatus(404);
        $this->actingAs($super, 'sanctum')->postJson('/api/admin/organizer-applications/999999/approve')->assertStatus(404);
        $this->actingAs($super, 'sanctum')->postJson('/api/admin/organizer-applications/999999/approve')->assertStatus(429);

        // …but the exhausted write bucket never locks the admin out of reading the queue.
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/organizer-applications')->assertOk();
    }

    public function test_organizer_connect_inbox_survives_polling_and_other_endpoints(): void
    {
        $org = $this->organizer();
        $organizer = $this->user(Role::ORGANIZER, $org->id);

        // Portal switches used to spend the SAME inline-throttle counter as this inbox.
        for ($i = 0; $i < 35; $i++) {
            $this->actingAs($organizer, 'sanctum')->postJson('/api/auth/portal', ['portal' => 'organizer']);
        }

        // Past the old inline 60/min ceiling, on top of the portal switches above.
        for ($i = 0; $i < 80; $i++) {
            $this->actingAs($organizer, 'sanctum')
                ->getJson('/api/organizer/connect-requests')
                ->assertOk();
        }
    }

    public function test_no_api_route_uses_a_shared_inline_throttle_counter(): void
    {
        foreach (Route::getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $middleware) {
                $this->assertDoesNotMatchRegularExpression(
                    '/^throttle:\d/',
                    (string) $middleware,
                    $route->getName().' must use a named limiter with its own counter',
                );
            }
        }
    }

    public function test_auth_abuse_limits_are_unchanged(): void
    {
        // The fix widens signed-in panel reads only; credential endpoints keep their teeth.
        $this->assertSame(5, (int) config('tickabo.rate_limits.login_per_minute'));
        $this->assertSame(5, (int) config('tickabo.rate_limits.register_per_minute'));
        $this->assertSame(3, (int) config('tickabo.rate_limits.password_reset_per_minute'));
        $this->assertSame(5, (int) config('tickabo.rate_limits.password_change_per_minute'));
        $this->assertSame(6, (int) config('tickabo.rate_limits.email_verification_per_minute'));
        $this->assertSame(30, (int) config('tickabo.rate_limits.portal_switch_per_minute'));
    }
}
