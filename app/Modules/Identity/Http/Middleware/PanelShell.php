<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\UserLocale;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * PATCH-13 (MISMATCH-049, -041, -045): the login-shell half of the panel session.
 *
 * Every panel page is one URL with two answers:
 *
 *  - anonymous (no bearer token, or a token that is unknown, expired, revoked, or belongs to a suspended account):
 *    the login shell only. The view gets $signedIn = false and renders its panel sections EMPTY: a sign-in form,
 *    no panel markup, no data, no token. This is what a browser navigation always gets, because a navigation
 *    never carries an Authorization header (and no page sets a cookie).
 *  - a request carrying a valid bearer token for an active account: the view gets $signedIn = true and renders
 *    its panel sections. /panel-assets/session.js makes that request with the token it keeps encrypted in
 *    IndexedDB and moves the panel sections into the shell ("mount"). Role and ownership rules stay where they
 *    were: each page controller and every API endpoint still enforce them server-side.
 *
 * The token itself is never written into any page: the server only reads it from the Authorization header.
 * No session, cookie or CSRF middleware runs here (the panel routes keep withoutMiddleware('web')).
 */
final class PanelShell
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = self::user($request);
        $signedIn = $user !== null;
        View::share('signedIn', $signedIn);
        // Phase 4 language (Brief B §2 rule 11): a signed-in panel renders in the account's stored language
        // (users.locale, set from Settings via PUT /api/auth/me/locale). The panel mount request carries the bearer
        // token but no cookie, so the account — not the browser — decides; the choice survives reload, sign-out
        // and sign-in on any device. Anonymous shells keep SetLocale's cookie / ?lang= choice.
        if ($user !== null) {
            $locale = UserLocale::normalize($user->locale);
            app()->setLocale($locale);
            Carbon::setLocale($locale);
        }

        $response = $next($request);

        // One URL, two bodies: a cache must never hand the signed-in body to someone else, or the shell to
        // a signed-in request.
        $vary = array_filter(array_map('trim', explode(',', (string) $response->headers->get('Vary', ''))));
        if (! in_array('authorization', array_map('strtolower', $vary), true)) {
            $vary[] = 'Authorization';
        }
        $response->headers->set('Vary', implode(', ', $vary));
        if ($signedIn) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }

    /** The active account behind this request's bearer token, or null. */
    public static function user(Request $request): ?User
    {
        $user = $request->user('sanctum');

        return $user instanceof User && $user->isActive() ? $user : null;
    }
}
