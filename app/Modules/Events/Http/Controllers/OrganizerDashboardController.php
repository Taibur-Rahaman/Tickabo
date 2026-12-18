<?php

namespace App\Modules\Events\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Identity\Services\PanelNavigation;
use App\Support\PublicCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Phase 3.3: the organizer dashboard. Two pages, one shell, no new API.
 *
 *  GET /organizer                  own events + create a draft
 *  GET /organizer/events/{code}    manage one own event (ticket types, gates, Gate Codes, staff, orders, scans, theme, gateways)
 *
 * Same pattern as /organizer/history and /account/tickets/{code}: no session, no cookie. A visitor without a
 * bearer token gets the sign-in shell, which holds no data at all. The page then signs in through
 * /api/auth/login and asks for its own URL again with the token; that request is where the panel rule lives:
 *
 *  - an account without the organizer role: 403 + an `organizer.access_denied` audit row (customers, staff and
 *    admins alike; OD-037: staff scan tickets and never enter this panel);
 *  - /organizer/events/{code}: unknown code 404; another organizer's event 403 + audit (the Task 3 rule);
 *  - the organizer's own event: the same shell, plus the event's id so the page can call the existing
 *    /api/organizer/events/{event}/... endpoints, which are keyed by id.
 *
 * Every piece of data on both pages comes from those existing endpoints, and each of them enforces the
 * own-events scope again on its own. This controller only decides who may open the panel.
 */
final class OrganizerDashboardController
{
    // 'unsafe-inline' styles and data: images are for the ticket-theme preview only: the rendered ticket is
    // self-contained HTML (inline styles, embedded images) shown in a sandboxed iframe, as on /account/tickets/{code}.
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; "
        ."connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function __construct(private readonly AccessControl $access, private readonly AuditLogger $audit, private readonly PanelNavigation $nav) {}

    public function dashboard(Request $request): Response|JsonResponse
    {
        $user = $request->user('sanctum');
        if ($user instanceof User && ($denied = $this->refuse($user, 'dashboard.view'))) {
            return $denied;
        }

        return $this->shell($user instanceof User, null, null, $this->nav->areaFor($user, [PanelNavigation::ORGANIZER]));
    }

    public function event(Request $request, string $code): Response|JsonResponse
    {
        abort_unless(PublicCode::isValid('EV', 6, $code), 404);
        $user = $request->user('sanctum');
        if (! $user instanceof User) {
            return $this->shell(false, $code, null, null); // says nothing about whether the event exists
        }
        if ($denied = $this->refuse($user, 'dashboard.event')) {
            return $denied;
        }

        $event = Event::query()->where('public_code', $code)->first();
        abort_if($event === null, 404);
        if (! $this->access->can($user, 'events.view', $event->organizer_id)) {
            $this->audit->record('organizer.access_denied', 'denied', $user->id, 'event', $event->id, [
                'action' => 'dashboard.event', 'permission' => 'events.view',
            ]);

            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return $this->shell(true, $code, $event, $this->nav->areaFor($user, [PanelNavigation::ORGANIZER]));
    }

    /** Null when the account may open the panel; otherwise the 403 (audited unless the account is simply suspended). */
    private function refuse(User $user, string $action): ?JsonResponse
    {
        if (! $user->isActive()) {
            return response()->json(['message' => 'Account is not active.'], 403);
        }
        if ($this->access->hasRole($user, Role::ORGANIZER)) {
            return null;
        }
        $this->audit->record('organizer.access_denied', 'denied', $user->id, 'organizer', null, ['action' => $action]);

        return response()->json(['message' => 'Forbidden.'], 403);
    }

    private function shell(bool $signedIn, ?string $code, ?Event $event, ?string $navArea): Response
    {
        return response()->view('organizer-dashboard', [
            'apiBase' => rtrim(url('/api'), '/'),
            'panelUrl' => url('/organizer'),
            'signedIn' => $signedIn,
            'eventCode' => $code,
            'eventId' => $event?->id,
            'assetVersion' => self::assetVersion(),
            // Phase 4 (shared nav): 'organizer' for a signed-in organizer, null for everyone else —
            // the blade renders the shared organizer nav only then, never another role's links.
            'navArea' => $navArea,
        ])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-cache, no-store',
        ]);
    }

    /** Cache-busting stamp for dashboard.css / dashboard.js. */
    private static function assetVersion(): string
    {
        $mtimes = array_map(fn ($f) => is_file($p = public_path('organizer-assets/'.$f)) ? filemtime($p) : 0, ['dashboard.css', 'dashboard.js', '../panel-assets/console.css', '../panel-assets/nav.css', '../panel-assets/nav.js', '../panel-assets/session.js']);

        return (string) max($mtimes);
    }
}
