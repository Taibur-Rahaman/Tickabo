<?php

namespace App\Modules\Marketplace\Http\Controllers;

use App\Modules\Events\Services\PublicEventListing;
use App\Modules\Marketplace\Services\HomeEventCards;
use App\Modules\Marketplace\Services\HomePage;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Symfony\Component\HttpFoundation\Response;

/**
 * P1: the full public event list at GET /events — text search (?q=), one date filter (?date=YYYY-MM-DD) and
 * pagination (?page=). Read-only and cookie-free, like the home page.
 *
 * Nothing is rebuilt here: which events appear, the search and the order all come from PublicEventListing (the
 * query and cache behind GET /api/events and the home page), and the cards are the home page's own
 * (HomeEventCards + HomePage), so prices and availability are read fresh exactly as they are there.
 */
final class EventListPageController
{
    public const PER_PAGE = 12;

    /** Ceiling for ?page=, so an absurd number can never overflow the query's offset. Past the end redirects anyway. */
    private const MAX_PAGE = 100000;

    /** Rows fetched per listing call while collecting one day's events; the public API's own maximum page size. */
    private const DAY_CHUNK = 50;

    public function __invoke(Request $request): Response
    {
        // Phase 4 language: the list page's prose is still hardcoded Bengali (events.blade.php).
        // It stays fully Bengali until it is translated; forcing the locale here keeps it
        // consistent instead of half-English from the locale-aware card data.
        app()->setLocale('bn');

        $q = self::searchText($request->query('q'));
        $date = self::day($request->query('date'));
        $pageInput = $request->query('page');
        $page = is_string($pageInput) && ctype_digit($pageInput) ? min(max(1, (int) $pageInput), self::MAX_PAGE) : 1;

        $search = $q === null ? [] : ['q' => $q];

        if ($date === null) {
            $listing = PublicEventListing::cached($search + ['per_page' => self::PER_PAGE], $page);
            $tickets = self::tickets($listing['data']);
            $total = (int) $listing['meta']['total'];
        } else {
            $onDay = self::ticketsOnDay($date, $search);
            $total = count($onDay);
            $tickets = array_slice($onDay, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        }

        $pager = new LengthAwarePaginator($tickets, $total, self::PER_PAGE, $page, [
            'path' => route('events.page'),
            'query' => array_filter(['q' => $q, 'date' => $date], fn ($v) => $v !== null),
        ]);

        // A page past the end (an edited link, or events that ended while browsing) goes to the last real page.
        if ($total > 0 && $page > $pager->lastPage()) {
            return redirect()->to($pager->url($pager->lastPage()));
        }

        return response()->view('marketplace.events', [
            // Task 28 layout compat: the layout's nav anchors use $home (the blade passes homeUrl itself).
            'home' => '/',
            'tickets' => $tickets,
            'total' => $total,
            'pager' => $pager,
            'q' => $q,
            'date' => $date,
            'filtered' => $q !== null || $date !== null,
            'assetVersion' => (string) (is_file($css = public_path('marketplace-assets/site.css')) ? filemtime($css) : 0),
        ]);
    }

    /**
     * Listing rows → the card data the home page's card partial renders.
     *
     * @param  list<array<string, mixed>>  $rows  the 'data' of a PublicEventListing page
     * @return list<array<string, mixed>>
     */
    private static function tickets(array $rows): array
    {
        return HomePage::build(HomeEventCards::fromListing($rows), false)['tickets'];
    }

    /**
     * Every listed event whose day is $date, soonest first.
     *
     * The day is the home calendar's own day key (the start date in the event's timezone), so both pages agree.
     * That key cannot be matched in SQL across timezones, so the listing is asked for the widest UTC window any
     * timezone's $date can fall in (UTC+14 … UTC-12) and the exact day is matched on the home page's key.
     *
     * @param  array{q?: string}  $search
     * @return list<array<string, mixed>>
     */
    private static function ticketsOnDay(string $date, array $search): array
    {
        $day = CarbonImmutable::parse($date, 'UTC');
        $filters = $search + [
            'from' => $day->subHours(14)->toIso8601ZuluString(),
            'to' => $day->addDay()->addHours(12)->toIso8601ZuluString(),
            'per_page' => self::DAY_CHUNK,
        ];

        $rows = [];
        $page = 1;
        do {
            $listing = PublicEventListing::cached($filters, $page);
            $rows = [...$rows, ...$listing['data']];
        } while ($page++ < $listing['meta']['last_page']);

        return array_values(array_filter(self::tickets($rows), fn (array $t) => $t['day_key'] === $date));
    }

    /** Search text as the public API accepts it: a plain (valid UTF-8) string, at most 100 characters. Anything else is no search. */
    private static function searchText(mixed $value): ?string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            return null;
        }
        $value = mb_substr(trim($value), 0, 100);

        return $value === '' ? null : $value;
    }

    /** A real calendar day in this century, as YYYY-MM-DD. Anything else is no date filter. */
    private static function day(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^(20\d{2})-(\d{2})-(\d{2})$/', $value, $m)) {
            return null;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : null;
    }
}
