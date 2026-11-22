<?php

use Illuminate\Support\Facades\Route;

// Task 1 is API-only. Customer/organizer/admin UIs and the PWA scanner come in later tasks.
Route::get('/', fn () => response()->json(['app' => config('app.name'), 'api' => url('/api')]));
