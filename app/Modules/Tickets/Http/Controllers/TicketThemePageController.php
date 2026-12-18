<?php

namespace App\Modules\Tickets\Http\Controllers;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Services\OrganizerEventAccess;
use App\Modules\Identity\Http\Middleware\PanelShell;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Identity\Services\PanelNavigation;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Tickets\Themes\ThemeSave;
use App\Modules\Tickets\Themes\TicketStudio;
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
 *
 * Theme-page fix (2026-12-09): the picker shell also carries (a) a cache-busting stamp for the Studio's
 * own CSS/JS, so a deploy can never leave a browser running a stale Studio script against a newer blade
 * (the 2026-12-09 live check ran a cached 917e88a7 script against the 88168b84 blade: the script threw on
 * element ids the blade no longer has, the boot died with "No connection." and the preview never loaded),
 * and (b) the dropdowns' first options server-rendered from the same scoping the Studio API uses, so the
 * Event / Ticket category selects are filled with the page instead of arriving after the boot chain.
 */
final class TicketThemePageController
{
    // style-src 'unsafe-inline': the live preview is the server-rendered themed ticket (inline styles,
    // same HTML the holder sees), injected into a div — no scripts in it, and the page itself has none.
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; "
        ."connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function __construct(
        private readonly AccessControl $access,
        private readonly OrganizerEventAccess $events,
    ) {}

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
        [$initialEvents, $initialClasses] = $this->initialOptions($request, $event, $area);

        return response()->view('organizer-event-theme', [
            'apiBase' => rtrim(url('/api'), '/'),
            'eventId' => $event,
            'studioArea' => $area,
            'assetVersion' => self::assetVersion(),
            'initialEvents' => $initialEvents,
            'initialClasses' => $initialClasses,
        ])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-cache, no-store',
            'Vary' => 'Authorization',
        ]);
    }

    /** Cache-busting stamp for event-theme.css / event-theme.js (mirrors OrganizerDashboardController). */
    private static function assetVersion(): string
    {
        $mtimes = array_map(fn ($f) => is_file($p = public_path('organizer-assets/'.$f)) ? filemtime($p) : 0,
            ['event-theme.css', 'event-theme.js', '../panel-assets/console.css', '../panel-assets/nav.css', '../panel-assets/nav.js', '../panel-assets/session.js', '../history-assets/history.css']);

        return (string) max($mtimes);
    }

    /**
     * The dropdowns' first options, rendered with the page: the signed-in mount request already knows
     * the account (PanelShell), so the selects are filled before the JS boot runs. The JS rebuilds them
     * from the API when it answers, so these are a first paint only — never a substitute for the API.
     * Anonymous shells get none (the picker is not rendered for them at all). Any failure here leaves
     * empty lists; the page still renders and the JS fills the selects as before.
     */
    private function initialOptions(Request $request, string $event, string $area): array
    {
        $user = PanelShell::user($request);
        if ($user === null) {
            return [[], []];
        }

        try {
            if ($area === PanelNavigation::ADMIN) {
                // Admin placement: only the event in the URL, and only for an admin holding the
                // events.theme grant — the full list still comes from the admin API after sign-in.
                if (! $this->access->can($user, 'events.theme', null)) {
                    return [[], []];
                }
                $model = $event !== '' ? Event::query()->find($event) : null;
                if ($model === null) {
                    return [[], []];
                }

                return [
                    [['id' => $model->id, 'title' => $model->title, 'status' => $model->status]],
                    TicketType::query()->where('event_id', $model->id)->orderBy('name')->pluck('name')->all(),
                ];
            }

            // Organizer placement: the caller's own events, exactly as the Studio API lists them.
            $events = TicketStudio::events($this->access->organizerScope($user, 'events.view'));
            $classes = [];
            if ($event !== '') {
                $model = $this->events->event($user, $event, 'events.view', 'ticket_theme.view');
                $classes = ThemeSave::present($model, admin: false)['classes'] ?? [];
            }

            return [$events, $classes];
        } catch (\Throwable) {
            return [[], []];
        }
    }
}
