<?php

namespace App\Modules\Identity\Http\Controllers\Admin;

use Illuminate\Http\Response;

/**
 * Phase 3.4 — admin dashboard sample (owner: sample first, approve, then the rest).
 * Shell only: no data in the page, no session/cookie, sign-in through /api/auth/login,
 * bearer token in memory only. The three working sections (approval queues, users/roles,
 * devices) are driven by the existing admin APIs from the shipped script.
 */
final class AdminDashboardController
{
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self'; "
        ."connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function page(): Response
    {
        return response()->view('admin-dashboard', [
            'apiBase' => rtrim(url('/api'), '/'),
            'assetVersion' => self::assetVersion(),
        ])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-cache, no-store',
        ]);
    }

    /** Cache-busting stamp for admin-dashboard.css / admin-dashboard.js. */
    private static function assetVersion(): string
    {
        $mtimes = array_map(fn ($f) => is_file($p = public_path('admin-assets/'.$f)) ? filemtime($p) : 0, ['admin-dashboard.css', 'admin-dashboard.js']);

        return (string) max($mtimes);
    }
}
