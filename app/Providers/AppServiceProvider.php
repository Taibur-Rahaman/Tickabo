<?php

namespace App\Providers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Policies\EventPolicy;
use App\Modules\Identity\Listeners\ClaimGuestOrders;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Payments\PaymentGateway;
use App\Modules\Orders\Payments\PaymentGatewayManager;
use App\Modules\Orders\Policies\OrderPolicy;
use Illuminate\Auth\Events\Verified;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event as EventFacade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Per-request instances (permission memo must never leak between requests).
        $this->app->scoped(AccessControl::class);
        $this->app->scoped(AuditLogger::class, fn ($app) => new AuditLogger($app->bound('request') ? $app['request'] : null));

        // OD-026: drivers come from a registry; the active one is chosen by PAYMENT_DRIVER. An unknown or
        // mis-declared driver throws (UnknownPaymentDriver / InvalidPaymentDriver), never a silent fallback.
        $this->app->singleton(PaymentGatewayManager::class);
        $this->app->bind(PaymentGateway::class, fn ($app) => $app->make(PaymentGatewayManager::class)->active());
    }

    public function boot(): void
    {
        // Fail loudly on lazy loading / silently discarded attributes / missing attributes outside production.
        Model::shouldBeStrict(! $this->app->isProduction());

        Gate::policy(Event::class, EventPolicy::class);
        Gate::policy(Order::class, OrderPolicy::class);

        // OD-038: verifying an email claims the buyer's guest orders into the account.
        EventFacade::listen(Verified::class, ClaimGuestOrders::class);

        $limits = config('tickabo.rate_limits');
        RateLimiter::for('login', fn (Request $r) => [
            Limit::perMinute($limits['login_per_minute'])->by('login:'.strtolower((string) $r->input('email')).'|'.$r->ip())->response(self::throttled('login', 'email_ip')),
            Limit::perMinute($limits['login_per_minute'] * 4)->by('login-ip:'.$r->ip())->response(self::throttled('login', 'ip')),
        ]);
        // Scanner limits are per device (a gate device scans 30–50+/min); fall back to IP.
        RateLimiter::for('scan', fn (Request $r) => Limit::perMinute($limits['scan_per_minute'])->by('scan:'.($r->header('X-Device-Id') ?: $r->ip()))->response(self::throttled('scan', 'device')));
        RateLimiter::for('sync', fn (Request $r) => Limit::perMinute($limits['sync_per_minute'])->by('sync:'.($r->header('X-Device-Id') ?: $r->ip()))->response(self::throttled('sync', 'device')));
        RateLimiter::for('payment-callback', fn (Request $r) => Limit::perMinute($limits['payment_callback_per_minute'])->by('paycb:'.$r->ip())->response(self::throttled('payment-callback', 'ip')));
        // Task 2: account endpoints.
        RateLimiter::for('register', fn (Request $r) => [
            Limit::perMinute($limits['register_per_minute'])->by('register:'.$r->ip())->response(self::throttled('register', 'ip')),
            Limit::perHour($limits['register_per_minute'] * 6)->by('register-hour:'.$r->ip())->response(self::throttled('register', 'ip_hour')),
        ]);
        RateLimiter::for('password-forgot', fn (Request $r) => [
            Limit::perMinute($limits['password_reset_per_minute'])->by('forgot:'.strtolower((string) $r->input('email')).'|'.$r->ip())->response(self::throttled('password-forgot', 'email_ip')),
            Limit::perMinute($limits['password_reset_per_minute'] * 4)->by('forgot-ip:'.$r->ip())->response(self::throttled('password-forgot', 'ip')),
        ]);
        RateLimiter::for('password-reset', fn (Request $r) => [
            Limit::perMinute($limits['password_reset_per_minute'])->by('reset:'.strtolower((string) $r->input('email')).'|'.$r->ip())->response(self::throttled('password-reset', 'email_ip')),
            Limit::perMinute($limits['password_reset_per_minute'] * 4)->by('reset-ip:'.$r->ip())->response(self::throttled('password-reset', 'ip')),
        ]);
        // Limits guessing the current password with a stolen token.
        RateLimiter::for('password-change', fn (Request $r) => Limit::perMinute($limits['password_change_per_minute'])->by('pwchange:'.($r->user()?->id ?: $r->ip()))->response(self::throttled('password-change', 'user')));
        RateLimiter::for('ticket-rotate', fn (Request $r) => Limit::perMinute($limits['ticket_rotate_per_minute'])->by('rotate:'.($r->user()?->id ?: $r->ip()))->response(self::throttled('ticket-rotate', 'user')));
        // Brief N item 1: reads and writes count separately. The panel's own read fan-out
        // (dashboard load + 30 s polling, per tab) must never lock a signed-in admin out of
        // /admin/organizer-applications; writes keep the tighter abuse ceiling. Read at
        // request time so a changed setting applies without a restart.
        RateLimiter::for('admin', function (Request $r) {
            $read = $r->isMethod('GET') || $r->isMethod('HEAD');
            $limit = $read
                ? (int) config('tickabo.rate_limits.admin_read_per_minute', 600)
                : (int) config('tickabo.rate_limits.admin_per_minute', 60);

            return Limit::perMinute($limit)
                ->by(($read ? 'admin-read:' : 'admin:').($r->user()?->id ?: $r->ip()))
                ->response(self::throttled('admin', $read ? 'user_read' : 'user'));
        });
        // Brief N item 1: every formerly-inline throttle:N,1 is now a named limiter with its
        // own counter. Inline throttles all share ONE counter keyed by the user (or IP), so
        // e.g. PDF downloads and portal switches silently spent the organizer connect-inbox
        // budget and the dashboard answered 429 during normal use.
        foreach ([
            'organizer-connect-read' => ['organizer_connect_read_per_minute', 300, 'orgconnect-read:'],
            'scanner-assignments' => ['scanner_assignments_per_minute', 300, 'assignments:'],
            'portal-switch' => ['portal_switch_per_minute', 30, 'portalswitch:'],
            'email-verification' => ['email_verification_per_minute', 6, 'emailverify:'],
            'ticket-pdf' => ['ticket_pdf_per_minute', 30, 'ticketpdf:'],
            'ticket-file' => ['ticket_file_per_minute', 60, 'ticketfile:'],
            'ticket-zip' => ['ticket_zip_per_minute', 20, 'ticketzip:'],
            'checkout-tickets' => ['checkout_tickets_per_minute', 60, 'checkouttickets:'],
            'verification-link' => ['verification_link_per_minute', 30, 'verifylink:'],
            'scanner-app' => ['scanner_app_per_minute', 300, 'scannerapp:'],
            'history-csv' => ['history_csv_per_minute', 30, 'historycsv:'],
        ] as $name => [$configKey, $default, $prefix]) {
            RateLimiter::for($name, fn (Request $r) => Limit::perMinute((int) config('tickabo.rate_limits.'.$configKey, $default))
                ->by($prefix.($r->user()?->id ?: $r->ip()))
                ->response(self::throttled($name, 'user')));
        }
        // Task 27: payment-gateway test-connection reaches the provider on every call.
        RateLimiter::for('gateway-test', fn (Request $r) => Limit::perMinute((int) config('tickabo.rate_limits.gateway_test_per_minute', 5))->by('gwtest:'.($r->user()?->id ?: $r->ip()))->response(self::throttled('gateway-test', 'user')));

        // Password rules for register / change / reset. The breached-password check (Have I Been Pwned,
        // k-anonymity range API) needs outbound HTTPS, so it runs in production only.
        Password::defaults(function () {
            $rule = Password::min(12)->max(128)->letters()->mixedCase()->numbers();

            return $this->app->isProduction() ? $rule->uncompromised() : $rule;
        });

        // OD-030 (Task 14): staff joining a gate with a Gate Code.
        RateLimiter::for('gate-code-join', fn (Request $r) => [
            Limit::perMinute(config('tickabo.gate_codes.join_per_user_per_minute'))->by('gatejoin:'.($r->user()?->id ?: $r->ip()))->response(self::throttled('gate-code-join', 'user')),
            Limit::perMinute(config('tickabo.gate_codes.join_per_ip_per_minute'))->by('gatejoin-ip:'.$r->ip())->response(self::throttled('gate-code-join', 'ip')),
        ]);
        // OD-047: staff connect requests from the scanner app. Read at request time, like the home page limits.
        RateLimiter::for('staff-connect', fn (Request $r) => [
            Limit::perMinute((int) config('tickabo.staff_connect.request_per_user_per_minute', 6))->by('staffconnect:'.($r->user()?->id ?: $r->ip()))->response(self::throttled('staff-connect', 'user')),
            Limit::perMinute((int) config('tickabo.staff_connect.request_per_ip_per_minute', 60))->by('staffconnect-ip:'.$r->ip())->response(self::throttled('staff-connect', 'ip')),
        ]);
        RateLimiter::for('staff-connect-poll', fn (Request $r) => Limit::perMinute((int) config('tickabo.staff_connect.poll_per_user_per_minute', 40))->by('staffconnect-poll:'.($r->user()?->id ?: $r->ip()))->response(self::throttled('staff-connect-poll', 'user')));
        RateLimiter::for('public-read', fn (Request $r) => Limit::perMinute($limits['public_read_per_minute'])->by('public:'.$r->ip())->response(self::throttled('public-read', 'ip')));
        // Task 26: public refund requests, one Pending record per order at most; per IP only.
        RateLimiter::for('refund-request', fn (Request $r) => Limit::perMinute($limits['refund_request_per_minute'])->by('refundreq:'.$r->ip())->response(self::throttled('refund-request', 'ip')));
        // OD-046: the home page newsletter form and the public home page images, per IP. The limits are read when a
        // request arrives (not once at boot), so a changed setting applies without a restart.
        RateLimiter::for('newsletter', fn (Request $r) => Limit::perMinute((int) config('tickabo.rate_limits.newsletter_per_minute', 10))->by('newsletter:'.$r->ip())->response(self::throttled('newsletter', 'ip')));
        // Brief N item 5: draft-lead capture is debounced typing, so per session token + IP, and per IP alone.
        RateLimiter::for('checkout-drafts', fn (Request $r) => [
            Limit::perMinute((int) config('tickabo.rate_limits.checkout_drafts_per_minute', 30))->by('checkout-drafts:'.hash('sha256', self::text($r->input('session_token'))).'|'.$r->ip())->response(self::throttled('checkout-drafts', 'session_ip')),
            Limit::perMinute((int) config('tickabo.rate_limits.checkout_drafts_per_minute', 30) * 3)->by('checkout-drafts-ip:'.$r->ip())->response(self::throttled('checkout-drafts', 'ip')),
        ]);
        RateLimiter::for('artwork', fn (Request $r) => Limit::perMinute((int) config('tickabo.rate_limits.artwork_per_minute', 300))->by('artwork:'.$r->ip())->response(self::throttled('artwork', 'ip')));
        // Task 13: an organizer's payout requests. Same pattern as refund-request, but the endpoint is signed-in, so per user.
        RateLimiter::for('payout-request', fn (Request $r) => Limit::perMinute((int) config('tickabo.rate_limits.payout_request_per_minute', 10))->by('payoutreq:'.($r->user()?->id ?: $r->ip()))->response(self::throttled('payout-request', 'user')));
        // OD-028 (Task 12): both limits apply; the first one exhausted answers 429.
        RateLimiter::for('orders', fn (Request $r) => [
            Limit::perMinute(config('tickabo.orders.rate_limit_per_user_per_minute'))->by('orders:'.($r->user()?->id ?: $r->ip()))->response(self::throttled('orders', 'user')),
            Limit::perMinute(config('tickabo.orders.rate_limit_per_ip_per_minute'))->by('orders-ip:'.$r->ip())->response(self::throttled('orders', 'ip')),
        ]);
        // Task 28 (OD-035): guest checkout has no account to count, so POST /api/guest/orders is limited per buyer
        // email + IP (the per-user rate) AND per IP alone (its own, lower ceiling: an order holds stock for 15 minutes
        // and a guest needs no sign-up to place one). Both must pass. The email only keys the counter; it is not logged.
        RateLimiter::for('guest-orders', fn (Request $r) => [
            Limit::perMinute(config('tickabo.orders.rate_limit_per_user_per_minute'))->by('guest-orders:'.strtolower(trim(self::text($r->input('buyer.email')))).'|'.$r->ip())->response(self::throttled('guest-orders', 'email_ip')),
            Limit::perMinute(config('tickabo.orders.guest_rate_limit_per_ip_per_minute'))->by('guest-orders-ip:'.$r->ip())->response(self::throttled('guest-orders', 'ip')),
        ]);
        // Guest ticket lookup (order code + email): per order code + IP, so one order cannot be hammered with guessed
        // addresses, and per IP, so one machine cannot walk order codes.
        RateLimiter::for('guest-lookup', fn (Request $r) => [
            Limit::perMinute($limits['guest_lookup_per_minute'])->by('guest-lookup:'.strtoupper(substr(trim(self::text($r->input('public_code'))), 0, 20)).'|'.$r->ip())->response(self::throttled('guest-lookup', 'code_ip')),
            Limit::perMinute($limits['guest_lookup_per_minute'] * 3)->by('guest-lookup-ip:'.$r->ip())->response(self::throttled('guest-lookup', 'ip')),
        ]);
    }

    /** A request value as a limiter key part: non-strings (arrays, null) count as empty, so validation answers them. */
    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * OD-028: every throttled request answers 429 with Retry-After (and the X-RateLimit-* headers Laravel adds),
     * in the same error shape as every other API error, and writes one warning line so an attack shows up in
     * the log. The line names the limiter, the key type and the route; never the IP, user, email or device.
     */
    private static function throttled(string $limiter, string $keyType): \Closure
    {
        return function (Request $request, array $headers) use ($limiter, $keyType) {
            Log::warning('rate_limited', [
                'limiter' => $limiter,
                'key_type' => $keyType,
                'route' => $request->route()?->getName() ?? 'unnamed',
                'method' => $request->method(),
            ]);

            return response()->json([
                'message' => 'Too Many Attempts.',
                'retry_after' => (int) ($headers['Retry-After'] ?? 60),
            ], 429, $headers);
        };
    }
}
