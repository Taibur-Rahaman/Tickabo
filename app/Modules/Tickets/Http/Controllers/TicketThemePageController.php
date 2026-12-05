<?php

namespace App\Modules\Tickets\Http\Controllers;

use App\Modules\Identity\Services\PanelNavigation;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * OD-042 (Fix 2): the theme-select picker page. One theme per event — the organizer picks it here,
 * an admin can change it from the same page (the JS picks the organizer or the admin API after the
 * /api/auth/me role check). Public shell with no data in it, like /organizer/events/{event}/approval:
 * it signs in through /api/auth/login and reads the ticket-theme API with the bearer token, which
 * lives in the shared panel session (PATCH-13). No session/cookie/CSRF middleware. The theme never appears on any public page.
 *
 * Phase 4 (Brief B §3A, OD-037 role separation): the Ticket Design Studio has two placements that render the SAME
 * Studio component — GET /organizer/events/{event}/theme (organizer theme API, own events) and GET
 * /admin/events/{event}/theme (admin theme API, Super Admin / Admin with the events.theme grant, including the
 * admin-only full-page background). The area meta tells the script which API to use; neither page reuses the other.
 * DECISION-5 (organizer theme-role conflict) stays open: no new role rule is made here.
 */
final class TicketThemePageController
{
    // style-src 'unsafe-inline': the live preview is the server-rendered themed ticket (inline styles,
    // same HTML the holder sees), injected into a div — no scripts in it, and the page itself has none.
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; "
        ."connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    /** One small shell: sign-in, theme cards + per-class gradients, custom colours, live preview, save. */
    /** The no-event Studio entry (Phase 6, Brief D): event picker, "Sample Fest" practice ticket. */
    public function studio(Request $request): Response
    {
        return $this->render($request, '', PanelNavigation::ORGANIZER);
    }

    public function page(Request $request, string $event): Response
    {
        return $this->render($request, $event, PanelNavigation::ORGANIZER);
    }

    /** The admin placement: same Studio, admin theme API, admin nav. */
    public function adminPage(Request $request, string $event): Response
    {
        return $this->render($request, $event, PanelNavigation::ADMIN);
    }

    private function render(Request $request, string $event, string $area): Response
    {
        return response()->view('organizer-event-theme', [
            'apiBase' => rtrim(url('/api'), '/'),
            'eventId' => $event,
            'studioArea' => $area,
        ])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-cache, no-store',
            'Vary' => 'Authorization',
        ]);
    }
}
