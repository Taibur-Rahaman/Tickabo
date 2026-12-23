<?php

namespace Tests\Feature\Security;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use LogicException;
use Tests\TestCase;

class RouteProtectionTest extends TestCase
{
    use RefreshDatabase;

    /** The ONLY API routes allowed without authentication. Each has its own server-side guard. */
    private const PUBLIC_ROUTES = [
        'auth.login',                    // rate limited
        'auth.register',                 // rate limited, always creates a Customer
        'staff.register',                // Brief N item 11: rate limited, pending request only, no staff role
        'auth.password.forgot',          // rate limited, identical response for any email
        'auth.password.reset',           // rate limited, hashed single-use 60-minute token
        'events.public.show',            // published events only, read-only
        'events.public.index',           // Task 3: published upcoming events only, read-only
        'events.public.ticket-types',    // Task 3: active types of published events, available count only
        'payments.simulated.callback',   // HMAC-signed, rate limited
        'payments.callback',             // OD-026: per-driver callback; driver must verify signature + confirm server-side
        'payments.callback.redirect',    // Task 9: same controller for browser GET returns (PayStation); driver confirms server-side
        'fake-paystation.initiate',      // Task 20: in-app FAKE provider (demo); 404 unless the fake driver is registered
        'fake-paystation.status',
        'fake-paystation.checkout',
        'fake-paystation.act',
        'refund-requests.store',         // Task 26: creates a Pending refund request only; never refunds, rate limited
        'guest.orders.store',            // Task 28: guest checkout; same order rules as orders.store, limited per buyer email + IP and per IP
        'guest.orders.lookup',           // Task 28: order code + buyer email in the body, same 404 for either mismatch, limited per code + IP and per IP
        'guest.tickets.pdf',             // Task 28: guest tickets only, APP_KEY-signed expiring URL checked in the controller, rate limited
        'orders.tickets.pdf.signed',     // Portal QA #10: account order PDF, APP_KEY-signed expiring URL checked in the controller, rate limited
        'ticket-files.ticket',           // Brief J: one ticket's PDF, APP_KEY-signed expiring URL checked in the controller, rate limited
        'ticket-files.order-zip',        // Brief J: an order's ZIP of ticket PDFs, APP_KEY-signed expiring URL checked in the controller, rate limited
        'checkout.orders.tickets',       // Brief J: post-purchase page; the order's HMAC checkout token in the body, same 404 for any mismatch, rate limited
        'checkout-drafts.store',         // Brief N item 5: draft-lead capture, allow-listed fields only (never card data), rate limited per session + IP; reads are admin-only
        'newsletter.subscribe',          // OD-046: home page footer form; stores one validated email, sends nothing, rate limited per IP
    ];

    public function test_every_api_route_requires_authentication_unless_explicitly_public(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/')) {
                continue;
            }
            $mw = $route->gatherMiddleware();
            if (in_array($route->getName(), self::PUBLIC_ROUTES, true)) {
                $this->assertNotEmpty(array_filter($mw, fn ($m) => str_starts_with($m, 'throttle')), "{$route->uri()} is public and must be rate limited");
                continue;
            }
            $this->assertContains('auth:sanctum', $mw, "{$route->uri()} is missing auth:sanctum");
            $this->assertContains('active', $mw, "{$route->uri()} is missing the active-account check");
        }
    }

    public function test_scan_login_and_payment_endpoints_are_rate_limited(): void
    {
        $routes = collect(Route::getRoutes()->getRoutesByName());
        foreach (['auth.login', 'scanner.scan', 'scanner.sync', 'payments.simulated.callback', 'orders.store', 'guest.orders.store', 'guest.orders.lookup'] as $name) {
            $this->assertNotEmpty(array_filter($routes[$name]->gatherMiddleware(), fn ($m) => str_starts_with($m, 'throttle')), "{$name} is not rate limited");
        }
    }

    public function test_login_brute_force_is_throttled(): void
    {
        config(['cache.default' => 'array']);
        $user = $this->user(Role::CUSTOMER);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'wrong'])->assertUnauthorized();
        }
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertStatus(429);
        $this->assertSame(5, AuditLog::query()->where('action', 'auth.login')->where('result', 'failure')->count());
    }

    public function test_login_issues_an_expiring_token(): void
    {
        $user = $this->user(Role::CUSTOMER);
        $res = $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
        $this->assertNotNull($res->json('expires_at'));
        $this->getJson('/api/orders', ['Authorization' => 'Bearer '.$res->json('token')])->assertOk();
    }

    public function test_audit_log_is_append_only_and_redacts_secrets(): void
    {
        $log = app(AuditLogger::class)->record('test.action', 'success', null, 'x', '1', ['password' => 'p', 'credential' => 'c', 'safe' => 'ok']);
        $this->assertSame(['safe' => 'ok'], $log->fresh()->metadata);

        try {
            $log->update(['action' => 'changed']);
            $this->fail('Audit log update should be refused');
        } catch (LogicException) {
        }
        $this->expectException(LogicException::class);
        $log->delete();
    }

    public function test_no_hard_coded_domains_in_application_code(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app')));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $src = file_get_contents($file->getPathname());
            $this->assertDoesNotMatchRegularExpression('#https?://#', $src, $file->getPathname().' contains a hard-coded URL; use APP_URL / config');
            $this->assertDoesNotMatchRegularExpression('#(goldenticketbd|coffeezone|tickabo\.(com|xyz|app))#i', $src, $file->getPathname().' contains a domain');
        }
    }
}
