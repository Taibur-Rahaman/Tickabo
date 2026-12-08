<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Support\Portal;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Brief E §5: route alias `portal:admin`, `portal:organizer` (or several: `portal:admin,organizer`).
 * A request whose bearer token was issued for another portal gets 403 (and an audit row) before the controller
 * runs. Role and ownership checks stay where they were: this only adds the portal check in front of them.
 */
final class EnsurePortal
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(Request $request, Closure $next, string ...$portals): Response
    {
        if (Portal::allows($request, $portals)) {
            return $next($request);
        }

        $user = $request->user('sanctum') ?? $request->user();
        $this->audit->record('portal.denied', 'denied', $user?->id, 'user', $user?->id, [
            'portal' => Portal::of($request), 'required' => $portals, 'path' => '/'.ltrim($request->path(), '/'),
        ]);
        $message = in_array(Portal::ADMIN, $portals, true) && ! in_array(Portal::ORGANIZER, $portals, true)
            ? 'This page is for the admin portal. Sign in on the Admin side of the login page.'
            : (in_array(Portal::ORGANIZER, $portals, true) && ! in_array(Portal::ADMIN, $portals, true)
                ? 'This page is for the organizer portal. Sign in on the Organizer side of the login page.'
                : 'This sign-in cannot open this page.');

        if ($request->is('api/*') || $request->expectsJson()) {
            return response()->json(['message' => $message, 'portal_required' => $portals], 403);
        }

        return response($message, 403)->header('Content-Type', 'text/plain; charset=utf-8')
            ->header('Cache-Control', 'no-store, private')->header('Vary', 'Authorization');
    }
}
