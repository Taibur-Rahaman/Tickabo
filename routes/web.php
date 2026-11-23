<?php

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
