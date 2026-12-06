<?php

namespace App\Modules\Tickets\Http\Controllers;

use App\Modules\Identity\Http\Middleware\PanelShell;
use App\Modules\Identity\Support\UserLocale;
use App\Modules\Marketplace\Services\HomepageContent;
use App\Modules\Tickets\Services\CustomerAccount;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The customer's own account (GET /account) — Phase 5 / Brief C: the account as an e-commerce profile.
 *
 * Same shell pattern as Task 24 (GET /account/tickets/{code}): no session/cookie/CSRF, the bearer token lives in the
 * shared panel session (PATCH-13: /panel-assets/session.js), and the sign-in form is inline. A visitor without a
 * bearer token gets the sign-in shell and sees no profile, order or ticket data at all. A signed-in customer gets
 * three read-only views rendered server-side: Profile (the GET /api/auth/me fields, verification state included),
 * My Tickets (upcoming / past) and Order History (newest first, with the signed PDF link). Ownership is absolute:
 * every query is scoped to the signed-in customer (App\Modules\Tickets\Services\CustomerAccount).
 *
 * DECISION-9 is not decided by the owner. This build follows the recorded defaults under the blanket "all" approval
 * of 2026-12-06, correctable later: (b) no profile editing in v1 — no edit form, the password-change API is not
 * surfaced; (c) no "claim my guest orders" entry point or hint in the profile. Claiming itself is unchanged (OD-038,
 * GuestOrderClaim on email verification), and a guest order stays invisible here until it is claimed.
 *
 * The raw QR credential is never in this page (the themed ticket with its QR lives behind /account/tickets/{code}).
 * No "commission"/"fee" text appears anywhere on the page.
 */
final class CustomerAccountPageController
{
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; "
        ."connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function __construct(private readonly CustomerAccount $account) {}

    public function page(Request $request): Response
    {
        $user = PanelShell::user($request);
        $data = null;
        if ($user !== null) {
            $tickets = $this->account->tickets($user);
            $data = [
                'profile' => $this->account->profile($user),
                'orders' => $this->account->orders($user),
                'tickets' => $tickets,
                'upcoming' => count(array_filter($tickets['upcoming'], fn (array $t) => $t['usable'])),
            ];
        }

        return response()->view('account', [
            'apiBase' => rtrim(url('/api'), '/'),
            'account' => $data,
        ])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-cache, no-store',
        ]);
    }

    /**
     * GET /account/menu — the home page header's profile menu (Profile / My Tickets / Order History / Sign out).
     *
     * The home page is one public, cookie-free page for everyone. /panel-assets/session.js on that page reads the
     * browser's own stored sign-in and asks this URL for the menu (<meta name="tickabo-mount">) with the bearer token
     * and X-Tickabo-Panel: mount; PanelShell decides as on every panel page: the menu for a valid token of an active
     * account, an empty shell for anything else (session.js then drops the stored token). A plain navigation here is
     * never a mount, so it goes to the account page instead of a bare fragment.
     *
     * The menu is part of the home page, so it is written in the home page's language (?lang=, which the page puts in
     * its mount URL) rather than the account's stored one: one page, one language (Phase 4 owner rule). Its words are
     * the home page's own admin-editable texts (config/homepage.php, group "account").
     */
    public function menu(Request $request): Response|RedirectResponse
    {
        if ($request->header('X-Tickabo-Panel') !== 'mount') {
            return redirect()->route('account.index');
        }
        $locale = UserLocale::normalize($request->query('lang'));
        app()->setLocale($locale);
        Carbon::setLocale($locale);
        $user = PanelShell::user($request);

        return response()->view('marketplace.account-menu', [
            't' => HomepageContent::texts(),
            'menu' => $user !== null ? $this->account->menu($user) : null,
        ])->withHeaders([
            'Content-Security-Policy' => "default-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-cache, no-store',
        ]);
    }
}
