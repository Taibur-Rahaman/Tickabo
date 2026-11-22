<?php

use App\Modules\Events\Http\Controllers\OrganizerEventController;
use App\Modules\Events\Http\Controllers\PublicEventController;
use App\Modules\Identity\Http\Controllers\AuthController;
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
Route::get('events/{code}', [PublicEventController::class, 'show'])->middleware('throttle:60,1')->name('events.public.show');
// Server-to-server payment provider callback: HMAC signature required, rate limited.
Route::post('payments/simulated/callback', PaymentCallbackController::class)->middleware('throttle:payment-callback')->name('payments.simulated.callback');

// ---- Authenticated (Sanctum token + active account, re-checked on every request) ----
Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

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
