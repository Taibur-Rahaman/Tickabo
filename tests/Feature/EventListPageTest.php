<?php

namespace Tests\Feature;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Services\PublicEventListing;
use App\Modules\Marketplace\Http\Controllers\EventListPageController;
use App\Modules\Marketplace\Services\HomeEventCards;
use App\Modules\Marketplace\Services\HomePage;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Seeders\Support\MarketplaceFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** P1: the full public event list at GET /events — text search, one date filter, pagination. */
class EventListPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Brief K lane 5: English is the public default now; this suite asserts the Bengali
        // rendering, so it browses with the বাংলা preference cookie (the switch's own state).
        $this->withUnencryptedCookie('tickabo_locale', 'bn');
    }

    private const NOT_FOUND = 'কোনো ইভেন্ট পাওয়া যায়নি।';

    private const NO_EVENTS = 'এখনো কোনো ইভেন্ট নেই।';

    /** Organizer pricing terms must never reach a public page (owner rule, 2026-11-26). Same list as HomePageTest. */
    private const FORBIDDEN_PATTERNS = [
        '/commission/iu',
        '/\bfees?\b/iu',
        '/কমিশন/u',
        '/(?<![\x{0980}-\x{09FF}])ফি(?![\x{0980}-\x{09FF}])/u',   // the word ফি, not syllables inside other words
        '/সার্ভিস চার্জ|প্ল্যাটফর্ম চার্জ/u',
        '/(?:10|১০)\s?%/u',
    ];

    /** Organizer and creator of the first event made in a test, reused so later events need no new rows. */
    private array $owner = [];

    /** Not named publishedEvent: that would collide with TestCase::publishedEvent (BuildsTickabo). */
    private function listEvent(string $title, CarbonInterface|string $starts, array $attrs = []): Event
    {
        $starts = is_string($starts) ? now()->modify($starts) : $starts;

        $event = MarketplaceFixtures::event($attrs + $this->owner + [
            'title' => $title,
            'venue' => 'Test Venue, Dhaka',
            'starts_at' => $starts->copy()->utc(),
            'ends_at' => $starts->copy()->utc()->addHours(3),
        ]);
        $this->owner = ['organizer_id' => $event->organizer_id, 'created_by' => $event->created_by];

        return $event;
    }

    /** A whole day in Bangladesh time, a few days ahead, so the test never depends on the hour it runs at. */
    private function dhakaDay(int $daysAhead): CarbonImmutable
    {
        return CarbonImmutable::now('Asia/Dhaka')->addDays($daysAhead)->startOfDay();
    }

    private function cardCount(TestResponse $response): int
    {
        return substr_count($response->getContent(), '<article class="card');
    }

    /** The query string of the pager's prev/next link, decoded. */
    private function pagerQuery(TestResponse $response, string $rel): array
    {
        $this->assertSame(1, preg_match('/<a href="([^"]+)" rel="'.$rel.'">/', $response->getContent(), $m), "no rel={$rel} link in the pager");
        $url = html_entity_decode($m[1]);
        $this->assertSame(route('events.page'), strtok($url, '?'));
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }

    public function test_page_returns_200_and_lists_events_soonest_first_on_the_home_page_card(): void
    {
        $later = $this->listEvent('Event Later', '+9 days');
        $soonest = $this->listEvent('Event Soonest', '+2 days');
        $middle = $this->listEvent('Event Middle', '+5 days');

        $response = $this->get('/events');

        $response->assertOk();
        $this->assertStringStartsWith('text/html', (string) $response->headers->get('Content-Type'));
        $response->assertSeeInOrder(['Event Soonest', 'Event Middle', 'Event Later'])
            ->assertSee('name="q"', false)
            ->assertSee('name="date"', false)
            ->assertSee('৩টি ইভেন্ট')
            ->assertDontSee(self::NOT_FOUND)
            ->assertDontSee(self::NO_EVENTS);
        $this->assertSame(3, $this->cardCount($response));

        // Same card, same buy link and same calendar links as the home page shows today.
        foreach ([$soonest, $middle, $later] as $event) {
            $response->assertSee('<a class="btn btn--buy" href="'.url('/events/'.$event->public_code).'">টিকিট কিনুন</a>', false)
                ->assertSee('href="'.url('/events/'.$event->public_code.'/calendar.ics').'"', false);
        }
        $response->assertSee('শুরু ৳৫০০ থেকে')->assertSee('টিকিট পাওয়া যাচ্ছে');

        // Cookie-free public page with nothing to script; no pager while everything fits on one page.
        $response->assertCookieMissing(config('session.cookie'))
            ->assertDontSee('<script', false)
            ->assertDontSee('class="pager"', false);
    }

    public function test_only_published_upcoming_events_are_listed(): void
    {
        $this->listEvent('Visible Event', '+3 days');
        $this->listEvent('Draft Event', '+3 days', ['status' => Event::STATUS_DRAFT]);
        $this->listEvent('Cancelled Event', '+3 days', ['status' => Event::STATUS_CANCELLED]);
        $this->listEvent('Past Event', '-1 day');

        $response = $this->get('/events');

        $response->assertOk()->assertSee('Visible Event');
        foreach (['Draft Event', 'Cancelled Event', 'Past Event'] as $hidden) {
            $response->assertDontSee($hidden);
        }
        $this->assertSame(1, $this->cardCount($response));

        // A search or a date cannot surface them either.
        $this->get('/events?q=Event')->assertOk()->assertSee('Visible Event')->assertDontSee('Draft Event')->assertDontSee('Past Event');
        $yesterday = now()->subDay()->setTimezone('Asia/Dhaka')->format('Y-m-d');
        $this->get('/events?date='.$yesterday)->assertOk()->assertDontSee('Past Event')->assertSee(self::NOT_FOUND);
    }

    public function test_text_search_narrows_the_results(): void
    {
        $this->listEvent('Jazz Night', '+3 days', ['venue' => 'Blue Hall, Dhaka']);
        $this->listEvent('Rock Evening', '+4 days', ['venue' => 'Jazz Club, Sylhet']);
        $this->listEvent('Poetry Morning', '+5 days', ['venue' => 'Town Hall, Khulna']);
        $this->listEvent('100% Unplugged', '+6 days', ['venue' => 'Open Stage, Dhaka']);

        // Title match, and venue too (the listing query already searches both).
        $jazz = $this->get('/events?q=Jazz');
        $jazz->assertOk()->assertSee('Jazz Night')->assertSee('Rock Evening')->assertDontSee('Poetry Morning')->assertDontSee('Unplugged');
        $this->assertSame(2, $this->cardCount($jazz));
        $jazz->assertSee('name="q" value="Jazz"', false)->assertSee('২টি ইভেন্ট');

        $poetry = $this->get('/events?q=Poetry');
        $poetry->assertOk()->assertSee('Poetry Morning')->assertDontSee('Jazz Night');
        $this->assertSame(1, $this->cardCount($poetry));

        // The text is matched literally: "%" is not a wildcard that lists everything. (MariaDB/MySQL find the one
        // title with a "%" in it; SQLite's LIKE has no default escape character, so there it finds none.)
        $percent = $this->get('/events?q='.urlencode('%'));
        $percent->assertOk()->assertDontSee('Jazz Night')->assertDontSee('Poetry Morning');
        $this->assertLessThanOrEqual(1, $this->cardCount($percent));

        // No match: one plain line, no cards.
        $none = $this->get('/events?q=Nothing+Like+This');
        $none->assertOk()->assertSee(self::NOT_FOUND)->assertDontSee(self::NO_EVENTS);
        $this->assertSame(0, $this->cardCount($none));

        // The search text is shown back escaped.
        $this->get('/events?q='.urlencode('"><b>x'))->assertOk()->assertDontSee('"><b>x', false)->assertSee(self::NOT_FOUND);
    }

    public function test_date_filter_shows_that_day_only_with_the_home_calendars_day_matching(): void
    {
        $day = $this->dhakaDay(5);
        $this->listEvent('Day Before', $day->subDay()->setTime(12, 0));
        $this->listEvent('Early Hours', $day->setTime(1, 0));          // still the previous day in UTC
        $this->listEvent('Evening Show', $day->setTime(20, 0));
        $this->listEvent('After Midnight', $day->addDay()->setTime(0, 30)); // the same UTC day as Evening Show
        // An event in another timezone belongs to its own local day, as on the home calendar.
        $this->listEvent('Abroad Night', CarbonImmutable::parse($day->format('Y-m-d').' 22:00', 'America/New_York'), ['timezone' => 'America/New_York']);

        $response = $this->get('/events?date='.$day->format('Y-m-d'));

        $response->assertOk()
            ->assertSeeInOrder(['Early Hours', 'Evening Show', 'Abroad Night'])
            ->assertDontSee('Day Before')
            ->assertDontSee('After Midnight')
            ->assertSee('name="date" value="'.$day->format('Y-m-d').'"', false)
            ->assertSee('৩টি ইভেন্ট');
        $this->assertSame(3, $this->cardCount($response));

        // Exactly the events the home page's calendar files under that day.
        $home = HomePage::build(HomeEventCards::fromListing(PublicEventListing::build([], 1)['data']), false);
        $panel = collect($home['calendar']['panels'])->firstWhere('key', $day->format('Y-m-d'));
        $this->assertSame(['Early Hours', 'Evening Show', 'Abroad Night'], array_column($panel['events'], 'title'));

        // Date and text together.
        $both = $this->get('/events?date='.$day->format('Y-m-d').'&q=Show');
        $both->assertOk()->assertSee('Evening Show')->assertDontSee('Early Hours');
        $this->assertSame(1, $this->cardCount($both));

        // The next day, and a day with nothing on.
        $next = $this->get('/events?date='.$day->addDay()->format('Y-m-d'));
        $next->assertOk()->assertSee('After Midnight')->assertDontSee('Evening Show');
        $this->assertSame(1, $this->cardCount($next));

        $empty = $this->get('/events?date='.$day->addDays(20)->format('Y-m-d'));
        $empty->assertOk()->assertSee(self::NOT_FOUND);
        $this->assertSame(0, $this->cardCount($empty));
    }

    public function test_pagination_splits_results_and_keeps_q_and_date_in_the_page_links(): void
    {
        $this->assertSame(12, EventListPageController::PER_PAGE);

        $day = $this->dhakaDay(6);
        $date = $day->format('Y-m-d');
        for ($i = 1; $i <= 14; $i++) {
            $this->listEvent(sprintf('Fest %02d', $i), $day->setTime(10, 0)->addMinutes($i));
        }
        $this->listEvent('Quiet Talk', $day->setTime(18, 0));
        $this->listEvent('Fest Elsewhen', $day->addDays(2)->setTime(18, 0));

        // No filter: 16 events, 12 + 4.
        $all = $this->get('/events');
        $this->assertSame(12, $this->cardCount($all));
        $all->assertSee('১৬টি ইভেন্ট')->assertSee('পাতা ১ / ২')->assertDontSee('rel="prev"', false);
        $this->assertSame(['page' => '2'], $this->pagerQuery($all, 'next'));
        $allTwo = $this->get('/events?page=2');
        $this->assertSame(4, $this->cardCount($allTwo));
        $allTwo->assertSee('Fest Elsewhen')->assertDontSee('rel="next"', false);
        $this->assertSame(['page' => '1'], $this->pagerQuery($allTwo, 'prev'));

        // Text + date: 14 matches, 12 + 2, and both filters ride along in the page links.
        $one = $this->get('/events?q=Fest&date='.$date);
        $one->assertOk()->assertSee('১৪টি ইভেন্ট')->assertSee('পাতা ১ / ২');
        $this->assertSame(12, $this->cardCount($one));
        $one->assertSeeInOrder(['Fest 01', 'Fest 12'])->assertDontSee('Fest 13')->assertDontSee('Quiet Talk')->assertDontSee('Fest Elsewhen');
        $this->assertSame(['q' => 'Fest', 'date' => $date, 'page' => '2'], $this->pagerQuery($one, 'next'));

        $two = $this->get('/events?q=Fest&date='.$date.'&page=2');
        $two->assertOk()->assertSeeInOrder(['Fest 13', 'Fest 14'])->assertDontSee('Fest 12')->assertDontSee('rel="next"', false);
        $this->assertSame(2, $this->cardCount($two));
        $this->assertSame(['q' => 'Fest', 'date' => $date, 'page' => '1'], $this->pagerQuery($two, 'prev'));

        // Text only and date only keep just their own parameter.
        $textOnly = $this->get('/events?q=Fest');
        $this->assertSame(12, $this->cardCount($textOnly));
        $this->assertSame(['q' => 'Fest', 'page' => '2'], $this->pagerQuery($textOnly, 'next'));
        $dateOnly = $this->get('/events?date='.$date);
        $this->assertSame(12, $this->cardCount($dateOnly));
        $dateOnly->assertSee('১৫টি ইভেন্ট');
        $this->assertSame(['date' => $date, 'page' => '2'], $this->pagerQuery($dateOnly, 'next'));

        // A page past the end goes to the last real page, filters kept.
        $this->get('/events?q=Fest&date='.$date.'&page=9')->assertRedirect(route('events.page', ['q' => 'Fest', 'date' => $date, 'page' => 2]));
        $this->get('/events?page=99999999999999999999')->assertRedirect(route('events.page', ['page' => 2]));
    }

    public function test_empty_list_and_unusable_input_still_render_the_page(): void
    {
        // No events at all: one plain line, no cards, no pager.
        $empty = $this->get('/events');
        $empty->assertOk()->assertSee(self::NO_EVENTS)->assertDontSee(self::NOT_FOUND)->assertDontSee('class="pager"', false);
        $this->assertSame(0, $this->cardCount($empty));
        $this->get('/events?page=5')->assertOk()->assertSee(self::NO_EVENTS);

        $this->listEvent('Only Event', '+3 days');

        // Unusable q / date / page values are ignored, never an error page.
        foreach (['/events?date=not-a-date', '/events?date=2026-02-31', '/events?date[]=2026-12-01', '/events?q[]=x', '/events?page=abc', '/events?page=-2', '/events?q=%FF%FE', '/events?q=+++'] as $uri) {
            $response = $this->get($uri);
            $response->assertOk()->assertSee('Only Event');
            $this->assertSame(1, $this->cardCount($response), $uri);
        }
    }

    public function test_no_commission_or_fee_text_on_the_page(): void
    {
        for ($i = 1; $i <= 13; $i++) {
            $this->listEvent(sprintf('Any Event %02d', $i), '+'.($i + 2).' days');
        }

        foreach (['/events', '/events?page=2', '/events?q=Any', '/events?q=nothing-matches', '/events?date='.$this->dhakaDay(40)->format('Y-m-d')] as $uri) {
            $html = $this->get($uri)->assertOk()->getContent();
            foreach (self::FORBIDDEN_PATTERNS as $pattern) {
                $this->assertDoesNotMatchRegularExpression($pattern, $html, "Pricing term {$pattern} found in GET {$uri}");
            }
        }
    }

    public function test_home_page_note_links_to_the_full_list(): void
    {
        // The home page lists at most 50 events; past that it shows the note, now a link to the full list.
        for ($i = 1; $i <= 51; $i++) {
            $this->listEvent(sprintf('Crowd %02d', $i), '+'.($i + 1).' days');
        }

        $home = $this->withUnencryptedCookie('tickabo_locale', 'bn')->get('/');
        $home->assertOk()
            ->assertSee('<a href="'.route('events.page').'">পুরো তালিকা দেখুন</a>', false)
            ->assertDontSee('আসছে শীঘ্রই')
            ->assertDontSee('Crowd 51');

        // …and the event the home page had no room for is on the list page.
        $this->get('/events?page=5')->assertOk()->assertSee('Crowd 51');
        $this->assertSame('/events', parse_url(route('events.page'), PHP_URL_PATH));
    }

    /** Item 30 (§N10): a card renders the event's own header artwork when one was uploaded, and keeps the plain date block when there is none. */
    public function test_card_renders_the_events_header_artwork_when_uploaded(): void
    {
        $withArt = $this->listEvent('Event With Artwork', '+3 days');
        $withArt->forceFill(['artwork_header_path' => 'event-artwork/'.$withArt->id.'/header/'.str_repeat('a', 32).'.jpg'])->save();
        $plain = $this->listEvent('Event Without Artwork', '+4 days');

        $response = $this->get('/events')->assertOk();
        $html = $response->getContent();

        $this->assertSame(2, $this->cardCount($response));
        $this->assertStringContainsString('<div class="card-poster">', $html);
        $this->assertStringContainsString('/artwork/'.$withArt->public_code.'/header?v=', $html);
        $this->assertStringNotContainsString('/artwork/'.$plain->public_code.'/header', $html);
        // Only the artwork-less card keeps the date block; the date itself still shows in both card bodies.
        $this->assertSame(1, substr_count($html, '<div class="datebox'), 'only the event without artwork keeps the date block');
    }
}
