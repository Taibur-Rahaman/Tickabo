<?php

namespace App\Providers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Policies\EventPolicy;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Payments\PaymentGateway;
use App\Modules\Orders\Payments\PaymentGatewayManager;
use App\Modules\Orders\Policies\OrderPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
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
        RateLimiter::for('admin', fn (Request $r) => Limit::perMinute($limits['admin_per_minute'])->by('admin:'.($r->user()?->id ?: $r->ip()))->response(self::throttled('admin', 'user')));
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
        RateLimiter::for('public-read', fn (Request $r) => Limit::perMinute($limits['public_read_per_minute'])->by('public:'.$r->ip())->response(self::throttled('public-read', 'ip')));
        // Task 26: public refund requests, one Pending record per order at most; per IP only.
        RateLimiter::for('refund-request', fn (Request $r) => Limit::perMinute($limits['refund_request_per_minute'])->by('refundreq:'.$r->ip())->response(self::throttled('refund-request', 'ip')));
        // OD-028 (Task 12): both limits apply; the first one exhausted answers 429.
        RateLimiter::for('orders', fn (Request $r) => [
            Limit::perMinute(config('tickabo.orders.rate_limit_per_user_per_minute'))->by('orders:'.($r->user()?->id ?: $r->ip()))->response(self::throttled('orders', 'user')),
            Limit::perMinute(config('tickabo.orders.rate_limit_per_ip_per_minute'))->by('orders-ip:'.$r->ip())->response(self::throttled('orders', 'ip')),
        ]);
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
