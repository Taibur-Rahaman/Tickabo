<?php

namespace App\Modules\Identity\Http\Controllers\Admin;

use App\Modules\Identity\Services\PanelNavigation;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Phase 4 wholesale admin panel (Brief B §3A): the new admin console replaces the Phase 3.4 shell.
 * (History: Phase 3.4 — admin dashboard sample, owner: sample first, approve, then the rest.)
 * Shell only: no data in the page, no session/cookie, sign-in through /api/auth/login,
 * bearer token in the shared panel session (PATCH-13: the panel markup comes only with a valid token). The three working sections (approval queues, users/roles,
 * devices) are driven by the existing admin APIs from the shipped script.
 *
 * Phase 4 (shared nav): the dashboard renders the shared admin nav (nav.admin) from the
 * same PanelNavigation every other admin page uses — admin links only, Home back to the
 * main website — once a signed-in admin's bearer token reaches this page.
 */
final class AdminDashboardController
{
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self'; "
        ."connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function __construct(private readonly PanelNavigation $nav) {}

    public function page(Request $request): Response
    {
        // The shell is public and data-free. A request that carries a signed-in admin's bearer token (the page
        // script sends one after sign-in) also gets the admin nav; nobody else gets any link.
        $navArea = $this->nav->areaFor($request->user('sanctum'), [PanelNavigation::ADMIN]);

        return response()->view('admin-dashboard', [
            'apiBase' => rtrim(url('/api'), '/'),
            'assetVersion' => self::assetVersion(),
            'navArea' => $navArea,
        ])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-cache, no-store',
            'Vary' => 'Authorization',
        ]);
    }

    /** Cache-busting stamp for admin-dashboard.css / admin-dashboard.js. */
    private static function assetVersion(): string
    {
        $mtimes = array_map(fn ($f) => is_file($p = public_path('admin-assets/'.$f)) ? filemtime($p) : 0, ['admin-dashboard.css', 'admin-dashboard.js', '../panel-assets/console.css']);

        return (string) max($mtimes);
    }
}
