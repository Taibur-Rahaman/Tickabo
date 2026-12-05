<?php

namespace App\Modules\Identity\Support;

/**
 * Phase 4 language workstream: the two languages the platform offers (owner decision
 * 2026-11-30 ~14:28 — default English, Bengali switchable from settings).
 *
 * One place owns the list, the default and the preference-cookie name, so the middleware, the
 * switch route, the API endpoint and the page scripts can never disagree about what is valid.
 * Anything else normalizes to the default: an unknown value never leaks into app()->getLocale().
 */
final class UserLocale
{
    public const DEFAULT = 'en';

    /** @var list<string> */
    public const ALLOWED = ['en', 'bn'];

    /**
     * The guest preference cookie. A plain functional cookie, not a session: it carries no
     * identity, no CSRF token and no server-side row — the public pages stay session-free.
     * Not HttpOnly on purpose: the page scripts write this same cookie after sign-in, copying
     * the account's stored choice (LocaleController::update also sets it in its response).
     */
    public const COOKIE = 'tickabo_locale';

    public const COOKIE_MINUTES = 60 * 24 * 365;

    public static function normalize(mixed $value): string
    {
        return is_string($value) && in_array($value, self::ALLOWED, true) ? $value : self::DEFAULT;
    }
}
