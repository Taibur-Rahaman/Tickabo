<?php

use App\Modules\Events\Http\Controllers\OrganizerEventController;
use App\Modules\Events\Http\Controllers\PublicEventController;
use App\Modules\Identity\Http\Controllers\AccountController;
use App\Modules\Identity\Http\Controllers\Admin\DeviceAdminController;
use App\Modules\Identity\Http\Controllers\Admin\UserAdminController;
use App\Modules\Identity\Http\Controllers\AuthController;
use App\Modules\Identity\Http\Controllers\PasswordResetController;
use App\Modules\Inventory\Http\Controllers\TicketTypeController;
use App\Modules\Orders\Http\Controllers\OrderController;
use App\Modules\Orders\Http\Controllers\PaymentCallbackController;
use App\Modules\Orders\Http\Controllers\PaymentReturnController;
use App\Modules\Validation\Http\Controllers\ScannerController;
use Illuminate\Support\Facades\Route;

/*
| Deny-by-default: every route is inside the authenticated group unless it is listed in
| Tests\Feature\Security\RouteProtectionTest::PUBLIC_ROUTES. That test fails the build if a new
| route is added without authentication.
*/

// ---- Public (each has its own server-side protection) ----
Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:login')->name('auth.login');
Route::post('auth/register', [AccountController::class, 'register'])->middleware('throttle:register')->name('auth.register');
Route::post('auth/password/forgot', [PasswordResetController::class, 'forgot'])->middleware('throttle:password-forgot')->name('auth.password.forgot');
Route::post('auth/password/reset', [PasswordResetController::class, 'reset'])->middleware('throttle:password-reset')->name('auth.password.reset');
Route::get('events/{code}', [PublicEventController::class, 'show'])->middleware('throttle:60,1')->name('events.public.show');
// Server-to-server payment provider callback: HMAC signature required, rate limited.
Route::post('payments/simulated/callback', PaymentCallbackController::class)->middleware('throttle:payment-callback')->name('payments.simulated.callback');

// ---- Authenticated (Sanctum token + active account, re-checked on every request) ----
Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
    Route::post('auth/logout/all', [AuthController::class, 'logoutAll'])->name('auth.logout.all');
    Route::get('auth/me', [AccountController::class, 'me'])->name('auth.me');
    Route::post('auth/password/change', [AccountController::class, 'changePassword'])->middleware('throttle:password-change')->name('auth.password.change');

    // Admin (Super Admin, or Admin with an explicit permission grant; Organizer may register own-organizer devices only)
    Route::prefix('admin')->middleware('throttle:admin')->group(function () {
        Route::get('users', [UserAdminController::class, 'index'])->name('admin.users.index');
        Route::post('users/{user}/roles', [UserAdminController::class, 'changeRole'])->name('admin.users.roles');
        Route::get('devices', [DeviceAdminController::class, 'index'])->name('admin.devices.index');
        Route::post('devices', [DeviceAdminController::class, 'store'])->name('admin.devices.store');
        Route::post('devices/{device}/approve', [DeviceAdminController::class, 'approve'])->name('admin.devices.approve');
        Route::post('devices/{device}/revoke', [DeviceAdminController::class, 'revoke'])->name('admin.devices.revoke');
    });

    // Customer
    Route::post('orders', [OrderController::class, 'store'])->middleware('throttle:orders')->name('orders.store');
    Route::get('orders', [OrderController::class, 'index'])->name('orders.index');
    Route::get('orders/{code}', [OrderController::class, 'show'])->name('orders.show');
    // Browser return page after payment: read-only, never issues tickets.
    Route::get('payments/return/{code}', PaymentReturnController::class)->name('payments.return');

    // Organizer (scoped to own organizer)
    Route::prefix('organizer')->group(function () {
        Route::get('events', [OrganizerEventController::class, 'index'])->name('organizer.events.index');
        Route::post('events', [OrganizerEventController::class, 'store'])->name('organizer.events.store');
        Route::get('events/{event}', [OrganizerEventController::class, 'show'])->name('organizer.events.show');
        Route::post('events/{event}/ticket-types', [TicketTypeController::class, 'store'])->name('organizer.ticket-types.store');
    });

    // Scanner (staff ∩ device ∩ event ∩ gate)
    Route::prefix('scanner')->group(function () {
        Route::post('scan', [ScannerController::class, 'scan'])->middleware(['device', 'throttle:scan'])->name('scanner.scan');
        Route::get('events/{event}/scans', [ScannerController::class, 'recentScans'])->middleware(['device', 'throttle:scan'])->name('scanner.scans');
        Route::get('snapshot', [ScannerController::class, 'snapshot'])->middleware(['device', 'throttle:sync'])->name('scanner.snapshot');
        // Revoked devices may still upload so evidence is kept — it is quarantined and never consumes tickets.
        Route::post('sync', [ScannerController::class, 'sync'])->middleware(['device:allow-revoked', 'throttle:sync'])->name('scanner.sync');
    });
});
