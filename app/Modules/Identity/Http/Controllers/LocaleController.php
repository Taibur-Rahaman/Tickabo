<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Services\ProfilePresenter;
use App\Modules\Identity\Support\UserLocale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Validation\Rule;

/**
 * Phase 4 language workstream: the language switch.
 *
 * Two ends, one stored value. Guests switch with GET /locale/{locale}: it sets the
 * tickabo_locale preference cookie and sends the browser back — no account, no session.
 * Signed-in users switch with PUT /api/auth/me/locale: the choice is stored on the user record
 * (users.locale), so it persists across sign-in; the response also sets the cookie so the next
 * server-rendered page already renders in the new language. The page scripts do the same copy
 * after sign-in (home.js, account.js), which is what makes a stored Bengali choice survive a
 * fresh sign-in on a page the server renders without knowing who the user is.
 *
 * Session interplay (PATCH-13, separate lane — flagged, not rebuilt here): the panels are JS
 * shells whose bearer token lives in page memory only, so a server-rendered page cannot know a
 * signed-in user's stored locale until a script copies it into the cookie. The cookie is the
 * transport; users.locale is the source of truth. If PATCH-13 ever moves the token into a
 * readable server-side store, SetLocale can read users.locale directly and the cookie copy
 * becomes redundant — until then, do not remove the script sync.
 */
final class LocaleController
{
    public function __construct(private readonly ProfilePresenter $profiles) {}

    /** Guest switch: set the preference cookie, go back. Only a local path is ever followed. */
    public function show(Request $request, string $locale): RedirectResponse
    {
        $locale = UserLocale::normalize($locale);
        $next = $request->query('next');
        $to = is_string($next) && str_starts_with($next, '/') && ! str_starts_with($next, '//') ? $next : '/';

        return redirect()->to($to)->withCookie($this->cookie($locale));
    }

    /** The caller's own stored language. Takes no user id: there is nothing to tamper with. */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'locale' => ['required', 'string', Rule::in(UserLocale::ALLOWED)],
        ]);

        /** @var \App\Modules\Identity\Models\User $user */
        $user = $request->user();
        $user->forceFill(['locale' => $data['locale']])->save();

        return response()->json(['data' => $this->profiles->present($user)])
            ->withCookie($this->cookie($data['locale']));
    }

    private function cookie(string $locale): \Symfony\Component\HttpFoundation\Cookie
    {
        return Cookie::make(UserLocale::COOKIE, $locale, UserLocale::COOKIE_MINUTES, '/', null, false, false, false, 'Lax');
    }
}
