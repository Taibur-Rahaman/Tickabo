<?php

namespace Tests\Feature\Admin;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Phase 3.5 (OD-041): the one shared admin sign-in shell (GET /admin/login).
 *
 * The shell is a public page with no data in it, so the server-side checks here are about the shell (headers, no
 * session, no data, no links) and about the APIs it reads (login + me + admin endpoints). What the page does after
 * sign-in is decided by its script, so those checks run the shipped script in Node against a fake DOM
 * (tests/Support/Dashboard/run-admin-login.js), fed with this test's real API responses. Without Node those parts
 * are reported incomplete, as in TicketThemeTest; everything before them still runs.
 *
 * Deliberately NOT wired: no existing admin shell was changed to link here. /refund-requests serves organizers
 * too (they must never use the admin-only shell) and /payout-requests would loop — with an in-memory-only token
 * a link-only destination page can never be used after the redirect. The admin dashboard and approval-queue
 * pages (separate tasks) link to this shell from the start instead; that decision is recorded in OD-041.
 */
class AdminLoginTest extends TestCase
{
    use RefreshDatabase;

    /** The only API calls the page may make. */
    private const PAGE_CALLS = ['/auth/login', '/auth/logout', '/auth/me'];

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

    private function shell(string $query = ''): string
    {
        return $this->get('/admin/login'.$query)->assertOk()->getContent();
    }

    private function script(): string
    {
        return file_get_contents(public_path('admin-assets/admin-login.js'));
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();

        return new DOMXPath($dom);
    }

    /** The API answers the page would get for this account, taken from the real API. */
    private function responsesFor(User $u): array
    {
        $me = $this->as($u)->getJson('/api/auth/me');

        return [
            'POST /auth/login' => ['status' => 200, 'body' => ['token' => 'test-token-not-real']],
            'GET /auth/me' => ['status' => $me->status(), 'body' => $me->json()],
            'POST /auth/logout' => ['status' => 200, 'body' => ['message' => 'Logged out.']],
        ];
    }

    /** Runs the shipped page script through one sign-in and returns what it did. */
    private function runPage(array $responses, string $next = '/admin/payment-gateways'): array
    {
        if ((new ExecutableFinder)->find('node') === null) {
            $this->markTestIncomplete('node not installed: the page script was not run; the server-side checks above passed.');
        }
        preg_match_all('/\sid="([^"]+)"/', $this->shell(), $ids);
        $p = new Process(['node', base_path('tests/Support/Dashboard/run-admin-login.js')]);
        $p->setInput(json_encode([
            'script' => public_path('admin-assets/admin-login.js'),
            'ids' => $ids[1],
            'api' => rtrim(url('/api'), '/'),
            'next' => $next,
            'responses' => $responses,
        ]))->mustRun();

        return json_decode($p->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_shell_loads_without_auth_shows_the_sign_in_form_and_leaks_no_data(): void
    {
        $res = $this->get('/admin/login')->assertOk()->assertHeader('Content-Type', 'text/html; charset=utf-8');

        // Strict CSP like /organizer, and no session, cookie or CSRF token.
        $csp = $res->headers->get('Content-Security-Policy');
        foreach (["default-src 'self'", "script-src 'self'", "style-src 'self'", "connect-src 'self'", "form-action 'none'", "frame-ancestors 'none'", "object-src 'none'"] as $rule) {
            $this->assertStringContainsString($rule, $csp);
        }
        $this->assertStringNotContainsString('unsafe-inline', $csp);
        $this->assertStringNotContainsString('unsafe-eval', $csp);
        $res->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertEmpty($res->headers->getCookies(), 'the login shell sets no cookies');
        $route = Route::getRoutes()->getByName('admin.login.page');
        $this->assertSame('admin/login', $route->uri());
        $this->assertContains('web', $route->excludedMiddleware());
        $running = app('router')->gatherRouteMiddleware($route); // what actually runs, exclusions applied
        $this->assertSame([], array_values(array_filter($running, fn ($m) => is_string($m) && preg_match('/Session|Cookie|Csrf|RequestForgery/i', $m))));

        $html = $res->getContent();
        $this->assertStringNotContainsString('csrf', strtolower($html));
        $this->assertDoesNotMatchRegularExpression('#<script(?![^>]*\bsrc=)[^>]*>#i', $html, 'no inline scripts (CSP)');
        $this->assertDoesNotMatchRegularExpression('#<style|\sstyle=|\son[a-z]+=#i', $html, 'no inline styles or event handlers (CSP)');
        $this->assertDoesNotMatchRegularExpression('#https?://(?!127\.0\.0\.1|localhost)#', preg_replace('#content="[^"]*/api"#', '', $html), 'no external URLs');
        $this->assertStringContainsString('name="tickabo-api" content="'.url('/api').'"', $html); // from APP_URL, not hard-coded
        $this->assertStringContainsString('name="tickabo-next" content="/admin/payment-gateways"', $html); // the default destination

        // Its own inline sign-in form; the signed-in view starts hidden.
        $x = $this->xpath($html);
        $this->assertSame(1, $x->query('//form')->length);
        $form = $x->query('//form[@id="loginForm"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $form);
        $this->assertFalse($form->hasAttribute('action'));
        $this->assertSame(1, $x->query('//form[@id="loginForm"]//input[@id="loginEmail"][@type="email"]')->length);
        $this->assertSame(1, $x->query('//form[@id="loginForm"]//input[@id="loginPassword"][@type="password"]')->length);
        $this->assertFalse($x->query('//*[@id="view-login"]')->item(0)->hasAttribute('hidden'));
        foreach (['view-done', 'logoutBtn'] as $id) {
            $this->assertTrue($x->query('//*[@id="'.$id.'"]')->item(0)->hasAttribute('hidden'), $id.' starts hidden');
        }
        $this->assertSame('/admin/payment-gateways', $x->query('//*[@id="doneLink"]')->item(0)->getAttribute('href'));
        $this->assertStringContainsString('Forgot your password?', $html);

        // No data in the shell: no names, emails or tokens, signed in or not.
        $token = $this->super->createToken('admin-login')->plainTextToken;
        foreach ([$html, $this->as($this->super)->get('/admin/login')->assertOk()->getContent()] as $page) {
            foreach ([$this->super->email, $this->super->name, $this->admin->email, $token] as $needle) {
                $this->assertStringNotContainsString($needle, $page);
            }
        }

        // The token never touches Web Storage or a cookie.
        $this->assertFileExists(public_path('admin-assets/admin-login.js'));
        $this->assertDoesNotMatchRegularExpression('/localStorage|sessionStorage|document\.cookie|indexedDB/', $this->script());
    }

    public function test_next_only_allows_admin_paths(): void
    {
        $nextOf = fn (string $query) => $this->xpath($this->shell($query))
            ->query('//meta[@name="tickabo-next"]')->item(0)->getAttribute('content');

        $this->assertSame('/admin/payment-gateways', $nextOf('?next=/admin/payment-gateways'));
        $this->assertSame('/admin/payment-gateways', $nextOf('')); // no next: the default
        $this->assertSame('/admin/payment-gateways', $nextOf('?next=/payout-requests')); // not an /admin/* path
        $this->assertSame('/admin/payment-gateways', $nextOf('?next=/refund-requests'));
        $this->assertSame('/admin/payment-gateways', $nextOf('?next=https://evil.example')); // open-redirect attempt
        $this->assertSame('/admin/payment-gateways', $nextOf('?next=//evil.example')); // protocol-relative
        $this->assertSame('/admin/payment-gateways', $nextOf('?next=/admin/../secret')); // traversal
        $this->assertSame('/admin/payment-gateways', $nextOf('?next=/admin/%2e%2e/secret')); // encoded traversal
        $this->assertSame('/admin/payment-gateways', $nextOf('?next=/admin/login')); // the login page itself: no loop
        $this->assertSame('/admin/payment-gateways', $nextOf('?next=/admin/')); // bare /admin/ is not a page
        $this->assertSame('/admin/payment-gateways', $nextOf('?next=javascript:alert(1)'));
    }

    public function test_super_admin_sign_in_reaches_the_default_destination(): void
    {
        // The API the page reads, through a real sign-in with the page's own token name.
        $token = $this->postJson('/api/auth/login', ['email' => $this->super->email, 'password' => 'password', 'token_name' => 'admin-login'])->assertOk()->json('token');
        $this->app['auth']->forgetGuards();
        $me = $this->getJson('/api/auth/me', ['Authorization' => 'Bearer '.$token])->assertOk();
        $this->assertContains('super_admin', array_column($me->json('data.roles'), 'role'));

        $out = $this->runPage($this->responsesFor($this->super));
        $this->assertSame(['/admin/payment-gateways'], $out['navigated']);
        $this->assertSame([false, true], [$out['views']['view-done'], $out['views']['view-login']]);
        $this->assertSame([], $out['storage'], 'the token never touches Web Storage');
        $this->assertSame([
            ['method' => 'POST', 'path' => '/auth/login', 'bearer' => false, 'credentials' => 'omit'],
            ['method' => 'GET', 'path' => '/auth/me', 'bearer' => true, 'credentials' => 'omit'],
        ], $out['calls'], 'the page calls login, then me, and nothing else');
        $this->assertStringContainsString('Continuing to /admin/payment-gateways', $out['text']['doneText']);
    }

    public function test_admin_sign_in_reaches_a_valid_custom_destination(): void
    {
        $token = $this->postJson('/api/auth/login', ['email' => $this->admin->email, 'password' => 'password', 'token_name' => 'admin-login'])->assertOk()->json('token');
        $this->app['auth']->forgetGuards();
        $me = $this->getJson('/api/auth/me', ['Authorization' => 'Bearer '.$token])->assertOk();
        $this->assertContains('admin', array_column($me->json('data.roles'), 'role'));

        // Any /admin/* path the server validated is where the script goes; the value comes from the
        // server-rendered meta, never from the raw query string.
        $this->assertSame('/admin/example', $this->xpath($this->shell('?next=/admin/example'))
            ->query('//meta[@name="tickabo-next"]')->item(0)->getAttribute('content'));
        $out = $this->runPage($this->responsesFor($this->admin), '/admin/example');
        $this->assertSame(['/admin/example'], $out['navigated']);
        $this->assertFalse($out['views']['view-done']);
    }

    public function test_non_admin_sign_in_is_signed_back_out_and_reaches_no_destination(): void
    {
        foreach ([$this->customer, $this->user(Role::ORGANIZER, $this->organizer('Host Org')->id), $this->user(Role::STAFF)] as $u) {
            $out = $this->runPage($this->responsesFor($u));
            $this->assertSame([], $out['navigated'], 'a non-admin never leaves the login page');
            $this->assertSame([true, false], [$out['views']['view-done'], $out['views']['view-login']]);
            $this->assertStringContainsString('for admins only', $out['text']['banner']);
            $this->assertContains(
                ['method' => 'POST', 'path' => '/auth/logout', 'bearer' => true, 'credentials' => 'omit'],
                $out['calls'],
                'the token is revoked at once: a non-admin account keeps no session on this page',
            );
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

        // The shell never grants anything: the Super Admin behind the same shell gets through.
        $this->as($this->super)->getJson('/api/admin/payout-requests')->assertOk();
        $this->as($this->super)->getJson('/api/admin/payment-gateways')->assertOk();
    }

    public function test_failed_sign_in_is_audited_through_the_existing_login_endpoint(): void
    {
        $this->postJson('/api/auth/login', ['email' => $this->super->email, 'password' => 'wrong-password', 'token_name' => 'admin-login'])
            ->assertUnauthorized();

        $log = AuditLog::query()->where('action', 'auth.login')->sole();
        $this->assertSame(['failure', $this->super->id, 'user', $this->super->id], [$log->result, $log->actor_user_id, $log->resource_type, $log->resource_id]);
        $this->assertSame(['reason' => 'bad_credentials'], $log->metadata);

        $this->postJson('/api/auth/login', ['email' => $this->super->email, 'password' => 'password', 'token_name' => 'admin-login'])
            ->assertOk();
        // Follow-up item 2: a successful sign-in is routine noise, not security history — it is not recorded.
        // The one auth.login row is still the failed attempt above.
        $this->assertSame(0, AuditLog::query()->where('action', 'auth.login')->where('result', 'success')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'auth.login')->count());
    }

    public function test_sign_in_reuses_the_existing_login_limiter(): void
    {
        // No new limiter invented: the shell posts to POST /api/auth/login, which is throttle:login
        // (per email + IP). The route assertion below is the contract; hammering it to 429 is the
        // limiter's own test, not this shell's.
        $route = Route::getRoutes()->getByName('auth.login');
        $this->assertContains('throttle:login', $route->gatherMiddleware());
    }

    public function test_the_shipped_script_only_calls_the_three_allowed_endpoints(): void
    {
        $js = $this->script();
        foreach (["'/auth/login'", "'/auth/me'", "'/auth/logout'", "'admin-login'", "'super_admin'", "'admin'", 'tickabo-next', 'location.assign'] as $needle) {
            $this->assertStringContainsString($needle, $js);
        }
        $this->assertDoesNotMatchRegularExpression('#https?://#', $js, 'no hard-coded URLs in the shipped script');
        $this->assertDoesNotMatchRegularExpression('/localStorage|sessionStorage|document\.cookie|indexedDB/', $js);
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
        }
    }

    public function test_existing_admin_shells_keep_their_own_sign_in_forms(): void
    {
        // OD-041 decision, locked in: neither shell was rewired to a link. /refund-requests serves
        // organizers too, and /payout-requests would loop on an in-memory-only token.
        foreach (['refund-queue.blade.php', 'payout-requests.blade.php'] as $blade) {
            $src = file_get_contents(base_path('resources/views/'.$blade));
            $this->assertStringContainsString('id="loginForm"', $src, $blade);
            $this->assertStringNotContainsString('/admin/login', $src, $blade);
        }
    }
}
