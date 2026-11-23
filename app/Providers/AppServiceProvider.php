<?php

namespace App\Providers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Policies\EventPolicy;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Payments\PaymentGateway;
use App\Modules\Orders\Payments\SimulatedPaymentGateway;
use App\Modules\Orders\Policies\OrderPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Per-request instances (permission memo must never leak between requests).
        $this->app->scoped(AccessControl::class);
        $this->app->scoped(AuditLogger::class, fn ($app) => new AuditLogger($app->bound('request') ? $app['request'] : null));

        $this->app->singleton(PaymentGateway::class, function () {
            return match (config('tickabo.payments.driver')) {
                'simulated' => new SimulatedPaymentGateway(config('tickabo.payments.simulated.secret')),
                default => throw new InvalidArgumentException('Unsupported PAYMENT_DRIVER. v1 supports only "simulated".'),
            };
        });
    }

    public function boot(): void
    {
        // Fail loudly on lazy loading / silently discarded attributes / missing attributes outside production.
        Model::shouldBeStrict(! $this->app->isProduction());

        Gate::policy(Event::class, EventPolicy::class);
        Gate::policy(Order::class, OrderPolicy::class);

        $limits = config('tickabo.rate_limits');
        RateLimiter::for('login', fn (Request $r) => [
            Limit::perMinute($limits['login_per_minute'])->by('login:'.strtolower((string) $r->input('email')).'|'.$r->ip()),
            Limit::perMinute($limits['login_per_minute'] * 4)->by('login-ip:'.$r->ip()),
        ]);
        // Scanner limits are per device (a gate device scans 30–50+/min); fall back to IP.
        RateLimiter::for('scan', fn (Request $r) => Limit::perMinute($limits['scan_per_minute'])->by('scan:'.($r->header('X-Device-Id') ?: $r->ip())));
        RateLimiter::for('sync', fn (Request $r) => Limit::perMinute($limits['sync_per_minute'])->by('sync:'.($r->header('X-Device-Id') ?: $r->ip())));
        RateLimiter::for('payment-callback', fn (Request $r) => Limit::perMinute($limits['payment_callback_per_minute'])->by('paycb:'.$r->ip()));
        // Task 2: account endpoints.
        RateLimiter::for('register', fn (Request $r) => [
            Limit::perMinute($limits['register_per_minute'])->by('register:'.$r->ip()),
            Limit::perHour($limits['register_per_minute'] * 6)->by('register-hour:'.$r->ip()),
        ]);
        RateLimiter::for('password-forgot', fn (Request $r) => [
            Limit::perMinute($limits['password_reset_per_minute'])->by('forgot:'.strtolower((string) $r->input('email')).'|'.$r->ip()),
            Limit::perMinute($limits['password_reset_per_minute'] * 4)->by('forgot-ip:'.$r->ip()),
        ]);
        RateLimiter::for('password-reset', fn (Request $r) => [
            Limit::perMinute($limits['password_reset_per_minute'])->by('reset:'.strtolower((string) $r->input('email')).'|'.$r->ip()),
            Limit::perMinute($limits['password_reset_per_minute'] * 4)->by('reset-ip:'.$r->ip()),
        ]);
        // Limits guessing the current password with a stolen token.
        RateLimiter::for('password-change', fn (Request $r) => Limit::perMinute($limits['password_change_per_minute'])->by('pwchange:'.($r->user()?->id ?: $r->ip())));
        RateLimiter::for('ticket-rotate', fn (Request $r) => Limit::perMinute($limits['ticket_rotate_per_minute'])->by('rotate:'.($r->user()?->id ?: $r->ip())));
        RateLimiter::for('admin', fn (Request $r) => Limit::perMinute($limits['admin_per_minute'])->by('admin:'.($r->user()?->id ?: $r->ip())));

        // Password rules for register / change / reset. The breached-password check (Have I Been Pwned,
        // k-anonymity range API) needs outbound HTTPS, so it runs in production only.
        Password::defaults(function () {
            $rule = Password::min(12)->max(128)->letters()->mixedCase()->numbers();

            return $this->app->isProduction() ? $rule->uncompromised() : $rule;
        });

        RateLimiter::for('orders', fn (Request $r) => Limit::perMinute($limits['orders_per_minute'])->by('orders:'.($r->user()?->id ?: $r->ip())));
    }
}
