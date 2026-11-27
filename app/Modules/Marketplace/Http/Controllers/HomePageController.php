<?php

namespace App\Modules\Marketplace\Http\Controllers;

use App\Modules\Events\Services\PublicEventListing;
use App\Modules\Marketplace\Demo\DemoEvents;
use App\Modules\Marketplace\Services\HomeEventCards;
use App\Modules\Marketplace\Services\HomePage;
use App\Modules\Marketplace\Support\CalendarLinks;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Task 22, Phase A: the public marketplace home page at GET / (a sample pending owner approval, OD-033).
 *
 * Production path: the cached public listing (the same query and cache as GET /api/events), with prices and
 * availability read fresh. Demo path (?preview=demo, config tickabo.marketplace.demo_preview): built-in sample
 * events only, never mixed with real ones, every ticket labelled, not indexed.
 */
final class HomePageController
{
    /** Most events the home page lists; the API's own maximum page size. */
    private const LIMIT = 50;

    public function __invoke(Request $request): Response
    {
        $demo = $request->query('preview') === 'demo' && (bool) config('tickabo.marketplace.demo_preview', true);
        // v3: search by title or venue. Same listing query as GET /api/events (its own `q` filter), same 100-char cap.
        $q = $request->query('q');
        $q = is_string($q) ? trim(mb_substr($q, 0, 100)) : '';

        if ($demo) {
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
        } else {
            $listing = PublicEventListing::cached(['per_page' => self::LIMIT] + ($q !== '' ? ['q' => $q] : []), 1);
            $page = HomePage::build(HomeEventCards::fromListing($listing['data']), $listing['meta']['last_page'] > 1)
                + ['live_total' => (int) $listing['meta']['total']];
        }

        $response = response()->view('marketplace.home', $page + [
            'demo' => $demo,
            'q' => $q,
            'homeUrl' => $demo ? '/?preview=demo' : '/',
            'assetVersion' => self::assetVersion(),
        ]);

        if ($demo) {
            $response->header('X-Robots-Tag', 'noindex, nofollow');
        }

        return $response;
    }

    private static function assetVersion(): string
    {
        $mtimes = array_map(fn ($f) => is_file($p = public_path('marketplace-assets/'.$f)) ? filemtime($p) : 0, ['site.css', 'site.js']);

        return (string) max($mtimes);
    }
}
