<?php

namespace App\Modules\Identity\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Phase 3.5 (OD-041): the one shared admin sign-in shell (GET /admin/login).
 *
 * The shell is a public page with no data in it, like /organizer/history: it signs in through
 * POST /api/auth/login (throttle:login, failed sign-ins audited there as auth.login), checks the
 * role with GET /api/auth/me, and goes to the ?next= destination — allow-listed to /admin/*
 * paths only, default config('tickabo.admin.login_default_destination'). The shell itself
 * grants nothing: the admin APIs enforce Super Admin / Admin-with-grant on every call, so a
 * customer signing in here still gets 403 from them. PATCH-13: an admin's token joins the shared panel session
 * (/panel-assets/session.js, encrypted in IndexedDB, never Web Storage, never a URL), so the ?next= page opens
 * already signed in.
 *
 * No existing admin shell was rewired to it: /refund-requests serves organizers too (they must
 * never use the admin-only shell) and /payout-requests would loop — with an in-memory-only
 * token a link-only destination page can never be used after the redirect. The admin dashboard
 * and approval-queue pages (separate tasks) link to this shell from the start instead. If the
 * owner ever wants the token to survive the redirect, that is a sessionStorage handoff decision,
 * not taken here: page scripts in this codebase never touch Web Storage.
 */
final class AdminLoginController
{
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self'; "
        . "connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function page(Request $request): Response
    {
        return response()->view('admin-login', [
            'apiBase' => rtrim(url('/api'), '/'),
            'next' => self::safeNext($request->query('next')),
        ])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-cache, no-store',
        ]);
    }

    /**
     * Brief E §4: GET /login — the "Admin / Organizer Login" page linked from the site header. One page, two sides
     * ("Are you Admin or Organizer?"). Each side signs in through POST /api/auth/login with its portal; the server
     * refuses an account without that role (§5) and, on success, names the portal's start page in the answer. The
     * page itself holds no data and names no panel address.
     */
    public function portal(Request $request): Response
    {
        $side = $request->query('side');

        return response()->view('portal-login', [
            'apiBase' => rtrim(url('/api'), '/'),
            'side' => in_array($side, ['admin', 'organizer'], true) ? $side : null,
        ])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-cache, no-store',
        ]);
    }

    /**
     * ?next= must name an /admin/* path on this site. Anything else — an absolute URL, a
     * protocol-relative URL, a traversal, the login page itself — falls back to the default.
     * The check runs on the decoded value Laravel hands us, so %2F / %2e tricks land here too.
     */
    public static function safeNext(mixed $next): string
    {
        $default = (string) config('tickabo.admin.login_default_destination', '/admin/payment-gateways');

        if (! is_string($next) || $next === '') {
            return $default;
        }

        if (! str_starts_with($next, '/admin/') || $next === '/admin/' || $next === '/admin/login') {
            return $default;
        }

        if (str_contains($next, '..') || str_contains($next, '\\') || str_contains($next, '://')) {
            return $default;
        }

        if (! preg_match('#^/admin/[A-Za-z0-9/_\-.]+$#', $next)) {
            return $default;
        }

        return $next;
    }
}
