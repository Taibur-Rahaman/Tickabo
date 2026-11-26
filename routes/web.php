<?php

use App\Modules\Audit\Http\Controllers\HistoryController;
use App\Modules\Validation\Http\Controllers\ScannerPageController;
use Illuminate\Support\Facades\Route;

// Task 1 is API-only. Customer/organizer/admin UIs and the PWA scanner come in later tasks.
Route::get('/', fn () => response()->json(['app' => config('app.name'), 'api' => url('/api')]));

// Task 6: PWA gate scanner. Public shell (no secrets in it); every API call it makes is authenticated.
// No session/cookie/CSRF middleware: the scanner talks to the API with bearer + device tokens only.
Route::withoutMiddleware('web')->group(function () {
    Route::get('/scanner', [ScannerPageController::class, 'page'])->name('scanner.page');
    Route::get('/scanner/manifest.webmanifest', [ScannerPageController::class, 'manifest'])->name('scanner.manifest');
    Route::get('/scanner/sw.js', [ScannerPageController::class, 'serviceWorker'])->name('scanner.sw');
});

// Task 17: the organizer's readable history (over the OD-027 activity log). The page is a public shell with no data
// in it; it signs in through /api/auth/login and reads /api/organizer/history with the bearer token, like /scanner.
// The CSV export needs the same bearer token (auth:sanctum + active). No session/cookie/CSRF middleware.
Route::withoutMiddleware('web')->group(function () {
    Route::get('/organizer/history', [HistoryController::class, 'page'])->name('organizer.history.page');
    Route::get('/organizer/history.csv', [HistoryController::class, 'csv'])
        ->middleware(['auth:sanctum', 'active', 'throttle:30,1'])->name('organizer.history.csv');
});
