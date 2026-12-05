<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Support\UserLocale;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phase 4 language workstream: applies the request locale before anything renders.
 *
 * Resolution order: ?lang= on the URL wins for this request (a shared link renders in the
 * language it names), then the tickabo_locale preference cookie, then the default (English).
 * A signed-in user's stored choice reaches here through the cookie: the page scripts copy
 * users.locale into it on sign-in, so the choice survives sign-out/sign-in without a session.
 *
 * Global middleware on purpose: the public pages run withoutMiddleware('web'), so a route-group
 * middleware would never see them — and the locale has to be set before the home page renders.
 * It never touches the bearer token: the token lives in page JS memory (PATCH-13 login-shell),
 * and the server cannot read it from a plain page navigation anyway.
 */
final class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $locale = UserLocale::normalize($request->query('lang', $request->cookie(UserLocale::COOKIE)));
        app()->setLocale($locale);
        Carbon::setLocale($locale);

        return $next($request);
    }
}
