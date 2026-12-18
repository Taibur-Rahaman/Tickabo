<?php

namespace Tests\Feature\Admin;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Brief K unified login (2026-12-19) supersedes the Phase 3.5 admin-only sign-in shell:
 * GET /admin/login now redirects to the one unified login (GET /login), carrying a validated
 * ?next= along. The route name admin.login.page is kept. Role checks stay server-side:
 * a customer sign-in still gets 403 on every admin API.
 */
class AdminLoginTest extends TestCase
{
    use RefreshDatabase;

    private User $super;

    private User $admin;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->super = $this->user(Role::SUPER_ADMIN);
        $this->admin = $this->user(Role::ADMIN, null, ['payouts.manage']);
        $this->customer = $this->user(Role::CUSTOMER);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    public function test_admin_login_redirects_to_the_unified_login(): void
    {
        $this->get('/admin/login')->assertRedirect('/login');
        $route = Route::getRoutes()->getByName('admin.login.page');
        $this->assertSame('admin/login', $route->uri(), 'route name kept for existing references');
    }

    public function test_next_only_allows_admin_paths_and_rides_the_redirect(): void
    {
        $this->get('/admin/login?next=/admin/payment-gateways')
            ->assertRedirect('/login?next='.urlencode('/admin/payment-gateways'));
        $this->get('/admin/login?next=/admin/example')
            ->assertRedirect('/login?next='.urlencode('/admin/example'));
        foreach (['/payout-requests', '/refund-requests', 'https://evil.example', '//evil.example',
            '/admin/../secret', '/admin/%2e%2e/secret', '/admin/login', '/admin/', 'javascript:alert(1)'] as $bad) {
            $this->get('/admin/login?next='.urlencode($bad))->assertRedirect('/login');
        }
    }

    public function test_admin_and_super_admin_sign_in_via_unified_and_land_on_admin(): void
    {
        foreach ([$this->super, $this->admin] as $u) {
            $this->app['auth']->forgetGuards();
            $this->postJson('/api/auth/login', [
                'email' => $u->email, 'password' => 'password', 'portal' => 'unified', 'token_name' => 'unified-login',
            ])->assertOk()->assertJsonPath('portal', 'admin')->assertJsonPath('home', '/admin');
        }
    }

    public function test_a_customer_signing_in_still_gets_403_on_every_admin_api(): void
    {
        foreach ([$this->customer, $this->user(Role::ORGANIZER, $this->organizer('Host Org')->id), $this->user(Role::STAFF)] as $u) {
            $this->as($u)->getJson('/api/admin/payout-requests')->assertForbidden();
            $this->as($u)->getJson('/api/admin/refund-requests')->assertForbidden();
            $this->as($u)->getJson('/api/admin/payment-gateways')->assertForbidden();
            $this->as($u)->getJson('/api/admin/activity')->assertForbidden();
        }

        $this->as($this->super)->getJson('/api/admin/payout-requests')->assertOk();
        $this->as($this->super)->getJson('/api/admin/payment-gateways')->assertOk();
    }

    public function test_failed_sign_in_is_audited_through_the_existing_login_endpoint(): void
    {
        $this->postJson('/api/auth/login', ['email' => $this->super->email, 'password' => 'wrong-password', 'portal' => 'unified'])
            ->assertUnauthorized();

        $log = AuditLog::query()->where('action', 'auth.login')->sole();
        $this->assertSame(['failure', $this->super->id, 'user', $this->super->id], [$log->result, $log->actor_user_id, $log->resource_type, $log->resource_id]);
        $this->assertSame(['reason' => 'bad_credentials'], $log->metadata);

        $this->postJson('/api/auth/login', ['email' => $this->super->email, 'password' => 'password', 'portal' => 'unified'])
            ->assertOk();
        $this->assertSame(0, AuditLog::query()->where('action', 'auth.login')->where('result', 'success')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'auth.login')->count());
    }

    public function test_sign_in_reuses_the_existing_login_limiter(): void
    {
        $route = Route::getRoutes()->getByName('auth.login');
        $this->assertContains('throttle:login', $route->gatherMiddleware());
    }

    public function test_no_link_to_admin_login_on_any_public_page(): void
    {
        $files = array_merge(
            glob(base_path('resources/views/marketplace/*.blade.php')),
            glob(base_path('public/marketplace-assets/*.js')),
            [
                base_path('resources/views/reset-password.blade.php'),
                base_path('resources/views/refund-request.blade.php'),
                base_path('resources/views/scanner.blade.php'),
                base_path('resources/views/scanner-app.blade.php'),
                base_path('public/scanner-assets/app.js'),
                base_path('public/reset-password-assets/reset-password.js'),
                base_path('public/refund-assets/refund-request.js'),
            ],
        );
        $this->assertNotEmpty($files, 'the public surface to scan exists');
        foreach ($files as $file) {
            $this->assertStringNotContainsString('/admin/login', file_get_contents($file), basename($file).' must never link to the admin sign-in page (OD-037)');
            $this->assertStringNotContainsString('Admin / Organizer Login', file_get_contents($file), basename($file).' carries no staff-login link (Brief K)');
        }
    }

    public function test_existing_admin_shells_keep_their_own_sign_in_forms(): void
    {
        foreach (['refund-queue.blade.php', 'payout-requests.blade.php'] as $blade) {
            $src = file_get_contents(base_path('resources/views/'.$blade));
            $this->assertStringContainsString('id="loginForm"', $src, $blade);
            $this->assertStringNotContainsString('/admin/login', $src, $blade);
        }
    }
}
