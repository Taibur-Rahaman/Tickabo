<?php

namespace App\Modules\Marketplace\Http\Controllers;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Services\PublicEventListing;
use App\Modules\Marketplace\Artwork\ArtworkStore;
use App\Modules\Marketplace\Demo\DemoEvents;
use App\Modules\Marketplace\Services\HomeEventCards;
use App\Modules\Marketplace\Services\HomepageContent;
use App\Modules\Marketplace\Services\HomePage;
use App\Modules\Marketplace\Support\CalendarLinks;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The public marketplace home page at GET / (Task 22, OD-033; redesigned in OD-046).
 *
 * Production path (view marketplace.homepage): the cached public listing (the same query and cache as
 * GET /api/events), with prices and availability read fresh. Texts, images, social links, the featured
 * events and the section switches come from HomepageContent, which an admin edits at /admin/homepage.
 *
 * Demo path (?preview=demo, config tickabo.marketplace.demo_preview): built-in sample events only, in the
 * Task 22 view (marketplace.home), never mixed with real ones, every ticket labelled, not indexed. It is
 * kept exactly as it was: the redesigned page never shows a sample event.
 */
final class HomePageController
{
    /** Most events the home page lists; the API's own maximum page size. */
    private const LIMIT = 50;

    /**
     * Phase 5 / Brief C: the redesigned page now reads the panel sign-in (session.js) to show a signed-in customer's
     * profile menu, so it gets the panels' script rule — same-origin scripts only, no inline script — which
     * docs/AUTH_RBAC.md names as the defence for the stored token. The page has no inline script, style attribute or
     * third-party request: images are same-origin (artwork under /artwork/…) plus the upload panel's local blob:
     * previews, the newsletter form posts here, and nothing frames the page. The ?preview=demo view is not covered.
     */
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data: blob:; font-src 'self'; "
        ."connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";

    public function __invoke(Request $request): Response
    {
        $demo = $request->query('preview') === 'demo' && (bool) config('tickabo.marketplace.demo_preview', true);

        if (! $demo) {
            return response()->view('marketplace.homepage', self::production($request) + [
                'assetVersion' => self::assetVersion(['home.css', 'home.js']),
            ])->header('Content-Security-Policy', self::CSP);
        }

        // Phase 4 language: the demo preview is the old Task 22 sample view (hardcoded Bengali
        // prose, sample events). It stays fully Bengali until it is translated; forcing the
        // locale here keeps it consistent instead of half-English from the locale-aware card data.
        app()->setLocale('bn');

        // v3: search by title or venue. Same listing query as GET /api/events (its own `q` filter), same 100-char cap.
        $q = $request->query('q');
        $q = is_string($q) ? trim(mb_substr($q, 0, 100)) : '';

        $cards = DemoEvents::cards();
        // "Add to Apple Calendar" for a sample: the preview serves its own .ics, so no new route touches demo data.
        $ics = $request->query('ics');
        if (is_string($ics) && ctype_digit($ics) && isset($cards[(int) $ics])) {
            $c = $cards[(int) $ics];

            return CalendarFileController::download(CalendarLinks::ics(
                'sample-'.$ics.'@tickabo-preview', 'নমুনা (Sample): '.$c['title'], $c['venue'], $c['starts'], $c['ends'], url('/?preview=demo'),
            ), 'tickabo-sample-'.$ics.'.ics');
        }
        if ($q !== '') {
            $cards = array_values(array_filter($cards, fn (array $c) => mb_stripos($c['title'].' '.$c['venue'], $q) !== false));
        }
        $page = HomePage::build($cards, false, demo: true) + ['live_total' => count(DemoEvents::definitions())];

        return response()->view('marketplace.home', $page + [
            'demo' => true,
            'q' => $q,
            'homeUrl' => '/?preview=demo',
            'assetVersion' => self::assetVersion(['site.css', 'site.js']),
        ])->header('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * OD-046 production path.
     *
     * The unfiltered list drives the calendar and, when the admin has picked no featured events, the slider.
     * The filtered list (?q=, ?city=, ?category=) drives the event grid. Both are the one PublicEventListing
     * query; prices and availability are read fresh per card (OD-028), and so is each event's artwork.
     */
    private static function production(Request $request): array
    {
        $filters = self::filters($request);
        $sections = HomepageContent::sections();

        $base = PublicEventListing::cached(['per_page' => self::LIMIT], 1);
        $page = HomePage::build(HomeEventCards::fromListing($base['data']), $base['meta']['last_page'] > 1, alwaysCalendar: true);

        $grid = $page['tickets'];
        $gridHasMore = $page['has_more'];
        if ($filters !== []) {
            $filtered = PublicEventListing::cached($filters + ['per_page' => self::LIMIT], 1);
            $grid = HomePage::cards(HomeEventCards::fromListing($filtered['data']));
            $gridHasMore = $filtered['meta']['last_page'] > 1;
        }

        $slider = self::slider($page['tickets']);
        $featured = $slider[0] ?? null;

        // Page images: the first featured event's own upload, else the site's image for that slot
        // (an admin's upload at /admin/homepage, else the built-in picture).
        $siteArtwork = [];
        $artwork = [];
        foreach (ArtworkStore::SLOTS as $slot) {
            $siteArtwork[$slot] = HomepageContent::siteArtworkUrl($slot);
            $artwork[$slot] = ($featured['artwork'][$slot] ?? null) ?: $siteArtwork[$slot];
        }

        $category = $filters['category'] ?? null;
        $filterUrl = function (?string $cat) use ($filters): string {
            $q = array_filter(['q' => $filters['q'] ?? null, 'city' => $filters['city'] ?? null, 'category' => $cat]);

            return '/'.($q === [] ? '' : '?'.http_build_query($q, '', '&', PHP_QUERY_RFC3986)).'#events';
        };

        return [
            't' => HomepageContent::texts(),
            'sections' => $sections,
            'social' => array_filter(HomepageContent::social(), fn (array $s) => $s['url'] !== ''),
            'calendar' => $page['calendar'],
            'slider' => $sections['featured'] ? $slider : [],
            'grid' => $grid,
            'grid_has_more' => $gridHasMore,
            // The grid shows when the Upcoming section is on, and always for a search or filter (results need a place).
            'show_grid' => $sections['upcoming'] || $filters !== [],
            'filters' => $filters,
            'active_category' => $category,
            'filtered' => $filters !== [],
            'any_events' => $page['tickets_total'] > 0,
            'artwork' => $artwork,
            'site_artwork' => $siteArtwork,
            'hero_background' => HomepageContent::siteArtworkUrl('hero_background'),
            'featured_event' => $featured,
            'categories' => Event::CATEGORIES,
            'quick_categories' => array_values(array_intersect((array) config('homepage.quick_categories', []), Event::CATEGORIES)),
            'cities' => array_keys((array) config('homepage.cities', [])),
            'filter_url' => $filterUrl,
            'artwork_sizes' => (array) config('homepage.artwork.slots', []),
            'newsletter' => in_array($request->query('newsletter'), ['subscribed', 'already', 'invalid'], true) ? $request->query('newsletter') : null,
        ];
    }

    /**
     * The featured slider. The admin's picks, in the admin's order, as long as each is still published and
     * upcoming (read fresh); with no usable pick, the next upcoming events, soonest first.
     *
     * @param  list<array<string, mixed>>  $upcoming  the page's presented tickets, soonest first
     * @return list<array<string, mixed>>
     */
    private static function slider(array $upcoming): array
    {
        $codes = array_slice(HomepageContent::featuredCodes(), 0, max(1, (int) config('homepage.featured.max', 8)));
        if ($codes !== []) {
            $picked = HomePage::cards(HomeEventCards::fromListing(array_map(fn (string $c) => ['public_code' => $c], $codes)));
            if ($picked !== []) {
                return $picked;
            }
        }

        return array_slice($upcoming, 0, max(0, (int) config('homepage.featured.fallback', 3)));
    }

    /**
     * Search and filters from the query string. Never an error page: a value that is not allowed is ignored,
     * q is trimmed and cut to the API's 100 characters.
     *
     * @return array{q?: string, city?: string, category?: string}
     */
    private static function filters(Request $request): array
    {
        $out = [];
        $q = $request->query('q');
        if (is_string($q) && ($q = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $q) ?? '')) !== '') {
            $out['q'] = mb_substr($q, 0, 100);
        }
        if (($city = HomepageContent::cityKey($request->query('city'))) !== null) {
            $out['city'] = $city;
        }
        $category = $request->query('category');
        if (is_string($category) && in_array($category, Event::CATEGORIES, true)) {
            $out['category'] = $category;
        }

        return $out;
    }

    /** @param  list<string>  $files */
    private static function assetVersion(array $files): string
    {
        $mtimes = array_map(fn ($f) => is_file($p = public_path('marketplace-assets/'.$f)) ? filemtime($p) : 0, $files);

        return (string) max($mtimes);
    }
}
