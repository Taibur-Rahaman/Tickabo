<?php

namespace App\Modules\Identity\Http\Controllers;

use Illuminate\Http\Response;

/**
 * Task 23: the page Task 21's reset email links to (GET /reset-password?token=…&email=…).
 * Public shell, same pattern as ScannerPageController: the form posts to the existing
 * POST /api/auth/password/reset endpoint; no reset logic lives here, and the token scheme,
 * expiry, throttling and broker are untouched.
 *
 * The token is read from the query string by the page's JS at submit time only. It is never
 * rendered into the HTML, never logged, never stored, and never placed in any other URL.
 */
final class ResetPasswordPageController
{
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self'; "
        ."connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function page(): Response
    {
        $email = (string) request()->query('email', '');

        return response()->view('reset-password', [
            'apiBase' => rtrim(url('/api'), '/'),
            'email' => $email,
            // The token is deliberately NOT passed to the view: the script reads it from the query
            // string when the form is submitted, so it never appears in the rendered page.
            'hasLink' => request()->query('token') !== null && request()->query('token') !== '' && $email !== '',
        ])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-cache, no-store',
        ]);
    }
}
