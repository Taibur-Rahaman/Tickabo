<?php

namespace App\Modules\Identity\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Brief L Lane A (HP-01/AC-01/OL-01): plain customer sign-up at GET /signup.
 *
 * "Create account" used to land on /organizers, whose form files a pending organizer
 * application — every customer who signed up was queued as an organizer. This page is
 * the customer twin: name, email, phone (mandatory, owner rule) and password, posted
 * to the existing POST /api/auth/register with the customer_signup flag (which makes
 * the phone required server-side and never files an organizer application). The reply
 * carries a customer-portal token; the page adopts it through session.js and lands on
 * /account (or a safe local ?next=). Organizer applications stay at /organizers.
 *
 * A public shell with no data, like /login: no session, cookie or CSRF middleware.
 * English by default, বাংলা via the /locale switch (SetLocale reads the cookie).
 */
final class CustomerSignupController
{
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self'; "
        . "connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function page(Request $request): Response
    {
        return response()->view('customer-signup', [
            'apiBase' => rtrim(url('/api'), '/'),
        ])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-cache, no-store',
        ]);
    }
}
