<?php

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * Phase 3.6 (OD-037): role-aware in-panel navigation.
 *
 * Links between panels exist ONLY inside a role's own area: organizer pages link to organizer pages, admin pages
 * to admin pages, and never across roles. Staff have one page, the scanner, and it has no navigation at all.
 *
 * Two questions are answered here, and nowhere else:
 *
 *  - areaFor(): which area's nav a signed-in user gets on a page. A page names the areas it belongs to
 *    (/organizer/history: organizer; /admin/payment-gateways: admin; /refund-requests: admin, then organizer).
 *    A user whose role is not one of them gets no nav on that page, so no page ever shows another role's links.
 *  - area(): the links of one area, from config('tickabo.navigation'), filtered down to pages that exist.
 *
 * The link lists live in config, not here (no URLs in application code).
 */
final class PanelNavigation
{
    public const ORGANIZER = 'organizer';

    public const ADMIN = 'admin';

    public const CUSTOMER = 'customer';

    /** The URL space each role area owns. A nav never links into another area's space. */
    private const AREA_PREFIX = [
        self::ORGANIZER => '/organizer',
        self::ADMIN => '/admin',
        self::CUSTOMER => '/account',
        'staff' => '/scanner',
    ];

    /** Pages that serve more than one role area, and the areas that may link to them. */
    private const SHARED_PAGES = [
        '/refund-requests' => [self::ADMIN, self::ORGANIZER],
        // Portal QA #14: the payout queue is an admin page (its script calls the admin list only),
        // but its path sits outside /admin, so it needs the shared-page allowance to be linkable.
        '/payout-requests' => [self::ADMIN],
    ];

    /** @var array<string, true>|null static GET page paths that are registered, memoised per request */
    private ?array $pages = null;

    public function __construct(private readonly AccessControl $access) {}

    /**
     * The area whose nav this user gets on a page that belongs to $areas (first match wins), or null for no nav.
     * Anonymous visitors, inactive accounts and roles outside $areas always get null.
     *
     * @param  list<string>  $areas
     */
    public function areaFor(?User $user, array $areas): ?string
    {
        if ($user === null || ! $user->isActive()) {
            return null;
        }
        // Brief E §5: a sign-in made for one portal gets that portal's nav only (an admin sign-in of an account that
        // is also an organizer never shows organizer links, and the other way round).
        $portal = \App\Modules\Identity\Support\Portal::of(request());
        if ($portal !== null) {
            $areas = array_values(array_filter($areas, fn (string $a) => $a === $portal));
        }
        foreach ($areas as $area) {
            $member = match ($area) {
                // The Admin role is always platform-wide (only the organizer role is organizer-scoped).
                self::ADMIN => $this->access->isSuperAdmin($user) || $this->access->hasRole($user, Role::ADMIN),
                self::ORGANIZER => $this->access->hasRole($user, Role::ORGANIZER),
                // Any active account can hold tickets, so the customer area has no role gate.
                self::CUSTOMER => true,
                default => false,
            };
            if ($member) {
                return $area;
            }
        }

        return null;
    }

    /**
     * One area's nav: its label and the links that exist in this build, with the current page marked.
     *
     * @return array{area: string, label: string, links: list<array{label: string, path: string, current: bool}>}
     */
    public function area(string $area, ?Request $request = null): array
    {
        $current = $request !== null ? '/'.trim($request->path(), '/') : null;
        $links = [];
        foreach ((array) config("tickabo.navigation.{$area}.links", []) as $link) {
            $path = is_array($link) ? (string) ($link['path'] ?? '') : '';
            $label = is_array($link) ? trim((string) ($link['label'] ?? '')) : '';
            if ($label === '' || ! $this->allowed($area, $path) || ! $this->pageExists($path)) {
                continue;
            }
            $links[] = ['label' => $label, 'path' => $path, 'current' => $path === $current];
        }

        return [
            'area' => $area,
            'label' => (string) config("tickabo.navigation.{$area}.label", ucfirst($area)),
            'links' => $links,
        ];
    }

    /** A site-relative path that stays inside this area (or is a shared page this area may use). */
    private function allowed(string $area, string $path): bool
    {
        if (! isset(self::AREA_PREFIX[$area]) || $area === 'staff') {
            return false;
        }
        // Site-relative only: one leading slash, no scheme, no host, no query, no fragment, no dot segments.
        if (preg_match('#^/(?:[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*)?$#', $path) !== 1) {
            return false;
        }
        if (isset(self::SHARED_PAGES[$path])) {
            return in_array($area, self::SHARED_PAGES[$path], true);
        }
        foreach (self::AREA_PREFIX as $other => $prefix) {
            if ($other !== $area && ($path === $prefix || str_starts_with($path, $prefix.'/'))) {
                return false;
            }
        }

        return true;
    }

    /** True when a GET page route is registered for exactly this path (nav targets are static pages). */
    private function pageExists(string $path): bool
    {
        if ($this->pages === null) {
            $this->pages = [];
            foreach (Route::getRoutes()->getRoutes() as $route) {
                if ($route->isFallback || ! in_array('GET', $route->methods(), true) || str_contains($route->uri(), '{')) {
                    continue;
                }
                $this->pages['/'.trim($route->uri(), '/')] = true;
            }
        }

        return isset($this->pages[$path]);
    }
}
