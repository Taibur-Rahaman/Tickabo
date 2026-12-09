<?php

namespace App\Modules\Marketplace\Http\Controllers;

use Symfony\Component\HttpFoundation\Response;

/**
 * Task 25 (OD-039): the public organizer landing page at GET /organizers, with sign-up on the same page.
 *
 * The page is a static shell: no query, no session, no cookie. Its form sends name, email and password to the
 * existing POST /api/auth/register from the browser, which always creates a Customer and files a pending
 * organizer application for the new account, so the admin queue sees the request. Nothing here can create or
 * grant the organizer role: that stays an admin action (POST /api/admin/users/{user}/roles or
 * `tickabo:make-organizer`). The page lists what an organizer gets in words only; it links to no working page.
 *
 * Organizer pricing terms never appear on this page or in its assets (owner rule, test-enforced).
 */
final class OrganizerLandingController
{
    /** The page's own files, next to the marketplace's. */
    private const ASSETS = ['site.css', 'site.js', 'organizers.css', 'organizers.js'];

    /** Same policy as /scanner and /organizer/history: own origin only, no inline script or style, no framing. */
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; "
        ."connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function __invoke(): Response
    {
        return response()->view('marketplace.organizers', [
            'assetVersion' => self::assetVersion(),
            // The 22v3 layout needs these (brand link + nav search); the organizers page is never a demo preview.
            'homeUrl' => '/',
            'q' => '',
            // A path, not an absolute URL: the form must post to the origin the visitor is on.
            'registerPath' => route('auth.register', [], false),
        ])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    private static function assetVersion(): string
    {
        $mtimes = array_map(fn ($f) => is_file($p = public_path('marketplace-assets/'.$f)) ? filemtime($p) : 0, self::ASSETS);

        return (string) max($mtimes);
    }
}
