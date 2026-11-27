<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

/**
 * OD-040 (SAMPLE, pending owner approval): the organizer dashboard home, GET /organizer.
 *
 * Page shell only, like /organizer/history and /scanner: no data, no secrets, no session/cookie/CSRF. The shell
 * carries its own sign-in form, signs in through POST /api/auth/login, checks the role with GET /api/auth/me
 * (organizer accounts only; anyone else gets the page's 403 view) and lists the organizer's own events from
 * GET /api/organizer/events with the bearer token. This controller adds no API endpoint and reads nothing.
 *
 * The sample is ONE page: shell + events list. Event approval + fee (OD-037) and the other dashboard areas are
 * shown as disabled "coming soon" items only; nothing here calls or changes the publish flow.
 */
final class OrganizerDashboardController
{
    private const ASSETS = ['organizer-dashboard.css', 'organizer-dashboard.js'];

    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; "
        ."connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function page(): Response
    {
        return response()->view('organizer-dashboard', [
            'apiBase' => rtrim(url('/api'), '/'),
            'version' => $this->version(),
        ])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-cache',
        ]);
    }

    /** Cache-buster for the two asset files, derived from the files themselves (as the scanner shell does). */
    private function version(): string
    {
        $hash = hash_init('sha256');
        foreach (self::ASSETS as $file) {
            $path = public_path('organizer-assets/'.$file);
            hash_update($hash, is_file($path) ? (string) filemtime($path).':'.filesize($path) : $file);
        }

        return substr(hash_final($hash), 0, 12);
    }
}
