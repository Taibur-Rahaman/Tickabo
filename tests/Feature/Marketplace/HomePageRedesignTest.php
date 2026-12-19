<?php

namespace Tests\Feature\Marketplace;

use App\Modules\Events\Models\Event;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Marketplace\Artwork\ArtworkStore;
use App\Modules\Marketplace\Demo\DemoEvents;
use App\Modules\Marketplace\Services\HomepageContent;
use Database\Seeders\Support\MarketplaceFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** OD-046: the redesigned home page at GET / — real data only, every control real or absent. */
class HomePageRedesignTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // These tests describe the Bengali page (written when Bengali was the only language);
        // view it in Bengali. The English default is covered by LocaleSwitchTest.
        $this->withUnencryptedCookie('tickabo_locale', 'bn');
    }

    private function event(string $title, string $startsIn, array $attrs = [], array $types = [['name' => 'General', 'price_minor' => 50000]]): Event
    {
        $starts = now()->modify($startsIn);

        return MarketplaceFixtures::event($attrs + [
            'title' => $title,
            'venue' => 'Test Venue, Dhaka',
            'starts_at' => $starts,
            'ends_at' => $starts->copy()->addHours(3),
        ], $types);
    }

    /** The grid of event cards only (the slider and calendar also name events). */
    private function grid(TestResponse $r): string
    {
        $html = $r->getContent();
        $start = strpos($html, '<section class="block wrap" id="events"');
        $end = strpos($html, '<section class="block wrap" id="calendar"');
        $this->assertNotFalse($start, 'the page has an events section');
        $this->assertNotFalse($end);

        return substr($html, $start, $end - $start);
    }

    private function slider(TestResponse $r): string
    {
        $html = $r->getContent();
        $start = strpos($html, 'data-slider');
        if ($start === false) {
            return '';
        }

        return substr($html, $start, strpos($html, '</section>', $start) - $start);
    }

    // ---- Search and filters (server-side, over all published events) ----

    public function test_search_finds_matching_published_upcoming_events_only(): void
    {
        $this->event('Dhaka Jazz Night', '+3 days');
        $this->event('Jazz Draft', '+3 days', ['status' => Event::STATUS_DRAFT]);
        $this->event('Jazz Cancelled', '+3 days', ['status' => Event::STATUS_CANCELLED]);
        $this->event('Jazz Started', '-1 hour');
        $this->event('Rock Evening', '+4 days');
        $this->event('Venue Match', '+5 days', ['venue' => 'Jazz Club, Banani']);

        $grid = $this->grid($this->get('/?q=Jazz')->assertOk());

        $this->assertStringContainsString('Dhaka Jazz Night', $grid);
        $this->assertStringContainsString('Venue Match', $grid); // title OR venue, like the API
        foreach (['Jazz Draft', 'Jazz Cancelled', 'Jazz Started', 'Rock Evening'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $grid);
        }
        $this->assertStringContainsString('খোঁজ: “Jazz”', $grid);
    }

    public function test_search_input_is_capped_and_bad_filter_values_are_ignored_not_errors(): void
    {
        $this->event('Any Event', '+3 days');

        $this->get('/?q='.str_repeat('a', 500))->assertOk()->assertSee('maxlength="100"', false);
        $this->get('/?category=opera')->assertOk()->assertSee('Any Event');
        $this->get('/?city=Paris')->assertOk()->assertSee('Any Event');
        $this->get('/?q[]=x&category[]=concert&city[]=dhaka')->assertOk()->assertSee('Any Event');
    }

    public function test_category_filter_is_exact_and_uncategorised_events_only_appear_under_all(): void
    {
        $this->event('The Concert', '+2 days', ['category' => 'concert']);
        $this->event('The Show', '+3 days', ['category' => 'show']);
        $this->event('The Play', '+4 days', ['category' => 'theatre']);
        $this->event('No Category', '+5 days');

        $concert = $this->grid($this->get('/?category=concert')->assertOk());
        $this->assertStringContainsString('The Concert', $concert);
        foreach (['The Show', 'The Play', 'No Category'] as $other) {
            $this->assertStringNotContainsString($other, $concert);
        }
        // "শো" and "থিয়েটার" are their own categories, never folded into concerts.
        $this->assertStringContainsString('The Show', $this->grid($this->get('/?category=show')));
        $this->assertStringNotContainsString('The Concert', $this->grid($this->get('/?category=show')));
        $this->assertStringContainsString('The Play', $this->grid($this->get('/?category=theatre')));

        $all = $this->grid($this->get('/')->assertOk());
        foreach (['The Concert', 'The Show', 'The Play', 'No Category'] as $title) {
            $this->assertStringContainsString($title, $all);
        }
        // The same filter on the public API, from the same listing query.
        $this->assertSame(['The Concert'], array_column($this->getJson('/api/events?category=concert')->assertOk()->json('data'), 'title'));
        $this->getJson('/api/events?category=opera')->assertUnprocessable();
    }

    public function test_category_row_and_filter_pills_stay_in_sync(): void
    {
        $this->event('The Show', '+3 days', ['category' => 'show']);

        $response = $this->get('/?category=show')->assertOk();
        $html = $response->getContent();

        $this->assertMatchesRegularExpression('#<a class="cat active" href="/\?category=show\#events" data-category="show"\s+aria-current="true"\s*>#', $html);
        // "show" is not one of the five standard pills; it joins them while it is the active filter.
        $this->assertMatchesRegularExpression('#<a href="/\?category=show\#events" data-category="show" class="on"\s+aria-current="true"\s*>শো</a>#u', $html);
        $response->assertSee('<input type="hidden" name="category" value="show">', false);
        // The standard pills, as in the design.
        $pills = $this->get('/')->getContent();
        preg_match('#<nav class="filters".*?</nav>#s', $pills, $nav);
        $this->assertSame(['সব ইভেন্ট', 'কনসার্ট', 'মিটআপ', 'ওয়ার্কশপ', 'কনফারেন্স', 'রান'], array_map('trim', array_map('strip_tags', preg_split('#(?=<a )#', trim(preg_replace('#</?nav[^>]*>#', '', $nav[0])), -1, PREG_SPLIT_NO_EMPTY))));
    }

    public function test_city_filter_matches_the_venue_in_bangla_or_english(): void
    {
        $this->event('Dhaka English', '+2 days', ['venue' => 'ICCB, Dhaka']);
        $this->event('Dhaka Bangla', '+3 days', ['venue' => 'ধানমন্ডি, ঢাকা']);
        $this->event('In Sylhet', '+4 days', ['venue' => 'Sylhet Stadium']);

        // ?city=ঢাকা (the name) and ?city=dhaka (the key the select sends) are the same filter.
        foreach ([rawurlencode('ঢাকা'), 'dhaka', 'Dhaka'] as $value) {
            $dhaka = $this->grid($this->get('/?city='.$value)->assertOk());
            $this->assertStringContainsString('Dhaka English', $dhaka);
            $this->assertStringContainsString('Dhaka Bangla', $dhaka);
            $this->assertStringNotContainsString('In Sylhet', $dhaka);
        }

        $sylhet = $this->grid($this->get('/?city='.rawurlencode('সিলেট')));
        $this->assertStringContainsString('In Sylhet', $sylhet);
        $this->assertStringNotContainsString('Dhaka English', $sylhet);

        $html = $this->get('/?city='.rawurlencode('ঢাকা'))->getContent();
        $this->assertStringContainsString('<option value="dhaka" selected>ঢাকা</option>', $html);
        preg_match('#<select name="city".*?</select>#s', $html, $select);
        $this->assertSame(['সারা বাংলাদেশ', 'ঢাকা', 'চট্টগ্রাম', 'সিলেট', 'খুলনা', 'রাজশাহী'], array_values(array_filter(array_map('trim', explode("\n", strip_tags($select[0]))))));
        // The API takes the key.
        $this->assertSame(['In Sylhet'], array_column($this->getJson('/api/events?city=sylhet')->assertOk()->json('data'), 'title'));
    }

    public function test_quick_tags_set_the_category_filter_and_jump_to_the_events(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        foreach (['concert', 'meetup', 'workshop', 'conference', 'run'] as $cat) {
            $this->assertStringContainsString('href="/?category='.$cat.'#events"', $html);
        }
        $this->assertStringContainsString('<form class="searchbar" id="search" role="search" method="get" action="/#events">', $html);
        $this->assertStringContainsString('name="q"', $html);
        $this->assertStringContainsString('name="city"', $html);
    }

    // ---- Featured slider ----

    // Brief E follow-up item 9: with no featured event picked, the Featured section shows nothing —
    // it NEVER auto-fills with the next upcoming events, however many there are.
    public function test_slider_shows_nothing_when_the_admin_picked_no_featured_event(): void
    {
        $this->event('Fourth', '+8 days');
        $this->event('Second', '+3 days');
        $this->event('First', '+1 day');
        $this->event('Third', '+5 days');
        $this->event('Draft Soon', '+2 hours', ['status' => Event::STATUS_DRAFT]);

        $html = $this->get('/?category=run')->assertOk()->getContent(); // the slider ignores grid filters
        $this->assertStringNotContainsString('id="featured"', $html);
        $this->assertStringNotContainsString('data-slider', $html);
        // The events themselves are still listed in the grid — only the Featured section is empty.
        foreach (['First', 'Second', 'Third', 'Fourth'] as $title) {
            $this->assertStringContainsString($title, $html);
        }
        // No auto-advance: the script has no timer for the slider.
        $this->assertStringNotContainsString('setInterval', (string) file_get_contents(public_path('marketplace-assets/home.js')));
    }

    public function test_slider_shows_only_real_events_and_is_omitted_when_there_are_none(): void
    {
        $this->assertSame('', $this->slider($this->get('/')->assertOk()));
        $this->get('/')->assertDontSee('id="featured"', false);

        // One upcoming event, but the admin picked nothing: still no Featured section.
        $one = $this->event('Only One', '+2 days');
        $this->assertSame('', $this->slider($this->get('/')));
        $this->get('/')->assertDontSee('id="featured"', false);
        $this->assertStringContainsString('Only One', $this->grid($this->get('/')));

        // Pick it, and the single slide appears.
        HomepageContent::saveFeatured([$one->public_code], null);
        $slider = $this->slider($this->get('/'));
        $this->assertSame(1, substr_count($slider, 'data-slide '));
        $this->assertStringNotContainsString('data-slide-next', $slider); // nothing to step to
        $this->assertStringContainsString('<a class="btn btn-white" href="'.url('/events/'.$one->public_code).'">', $slider);
    }

    public function test_the_admins_featured_events_drive_the_slider_in_their_order(): void
    {
        $soon = $this->event('Soonest', '+1 day');
        $mid = $this->event('Middle', '+5 days');
        $late = $this->event('Latest', '+20 days');
        $draft = $this->event('Picked Draft', '+3 days', ['status' => Event::STATUS_DRAFT]);
        $past = $this->event('Picked Past', '-2 days');

        HomepageContent::saveFeatured([$late->public_code, $draft->public_code, $soon->public_code, $past->public_code], null);

        $slider = $this->slider($this->get('/')->assertOk());
        $this->assertSame(2, substr_count($slider, 'data-slide '), 'only the picks that are published and upcoming');
        $this->assertMatchesRegularExpression('/Latest.*Soonest/s', $slider);
        foreach (['Middle', 'Picked Draft', 'Picked Past'] as $absent) {
            $this->assertStringNotContainsString($absent, $slider);
        }
        // Brief E §4: the upload panel (which carried data-featured-code) is gone from the page.
        $this->get('/')->assertDontSee('data-featured-code=', false);

        // A pick that becomes showable appears without anyone touching the list.
        $draft->forceFill(['status' => Event::STATUS_PUBLISHED])->save();
        $this->assertMatchesRegularExpression('/Latest.*Picked Draft.*Soonest/s', $this->slider($this->get('/')));

        // When no pick can be shown any more, the Featured section shows nothing — never the next upcoming events.
        HomepageContent::saveFeatured([$past->public_code], null);
        $this->assertSame('', $this->slider($this->get('/')));
        $this->get('/')->assertDontSee('id="featured"', false);
        // The events are still in the grid.
        $this->assertStringContainsString($mid->public_code, $this->get('/')->getContent());
    }

    public function test_featured_and_upcoming_sections_can_be_switched_off(): void
    {
        $visible = $this->event('Visible Event', '+2 days', ['category' => 'concert']);
        // Item 9: the slider only shows an admin pick, so pick this event for the section-on checks below.
        HomepageContent::saveFeatured([$visible->public_code], null);

        HomepageContent::saveSections(['featured' => false], null);
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-slider', $html);
        $this->assertStringContainsString('<section class="block wrap" id="events"', $html);

        HomepageContent::saveSections(['featured' => true, 'upcoming' => false], null);
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('data-slider', $html);
        $this->assertStringNotContainsString('<section class="block wrap" id="events"', $html);
        // No #events on the page now, so the menu goes to the list page instead of a dead anchor.
        $this->assertStringNotContainsString('href="/#events"', $html);
        $this->assertStringContainsString('<a href="/events">ইভেন্ট</a>', $html);
        // A search or a filter still has a place to show its results.
        $filtered = $this->get('/?category=concert')->assertOk();
        $this->assertStringContainsString('Visible Event', $this->grid($filtered));

        HomepageContent::saveSections(['upcoming' => true, 'hero_art' => false], null);
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString('class="hero-photo"', $html);
        $this->assertStringContainsString('hero--plain', $html);
    }

    // ---- Event cards ----

    public function test_every_buy_button_links_to_the_real_event_page(): void
    {
        $events = [$this->event('A', '+1 day'), $this->event('B', '+2 days'), $this->event('C', '+3 days', [], [['name' => 'Free', 'price_minor' => 0]])];
        $closed = $this->event('D', '+4 days', [], [['name' => 'Gone', 'price_minor' => 100, 'sold_out' => true]]);

        $grid = $this->grid($this->get('/')->assertOk());

        foreach ($events as $e) {
            $this->assertStringContainsString('<a class="btn btn-purple btn--buy" href="'.url('/events/'.$e->public_code).'">', $grid);
        }
        // Not buyable now: still a real link to the event page, but not a buy button.
        $this->assertStringContainsString('<a class="btn btn-ghost" href="'.url('/events/'.$closed->public_code).'">বিস্তারিত দেখুন →</a>', $grid);
        $this->assertStringNotContainsString('btn--buy" href="'.url('/events/'.$closed->public_code).'"', $grid);
        $this->assertSame(4, substr_count($grid, '<article class="card'));
        $this->assertStringNotContainsString('href="#upload"', $grid);
        $this->assertStringNotContainsString('class="fav', $grid); // favourites heart removed (no favourites feature)
    }

    public function test_state_badges_and_prices_come_from_the_live_ticket_types(): void
    {
        $this->event('On Sale', '+2 days', ['category' => 'concert'], [['name' => 'A', 'price_minor' => 80000], ['name' => 'B', 'price_minor' => 50000]]);
        $this->event('Sold Out', '+3 days', [], [['name' => 'A', 'price_minor' => 30000, 'sold_out' => true]]);
        $this->event('Opens Later', '+9 days', [], [['name' => 'A', 'price_minor' => 150000, 'sale_starts_at' => now()->addDays(3)]]);
        $this->event('Free Meetup', '+4 days', ['category' => 'meetup'], [['name' => 'Entry', 'price_minor' => 0]]);
        $this->event('No Tickets', '+5 days', [], []);
        $this->event('Sale Closed', '+6 days', [], [['name' => 'A', 'price_minor' => 40000, 'sale_starts_at' => now()->subDays(5), 'sale_ends_at' => now()->subDay()]]);

        $html = $this->get('/')->assertOk()->getContent();
        $card = function (string $title) use ($html): string {
            $this->assertSame(1, preg_match('#<article class="card[^"]*"[^>]*>(?:(?!</article>).)*?'.preg_quote($title, '#').'.*?</article>#s', $html, $m), $title);

            return $m[0];
        };

        $on = $card('On Sale');
        $this->assertStringContainsString('data-state="on_sale"', $on);
        $this->assertStringContainsString('৳৫০০ <small>থেকে</small>', $on);
        $this->assertStringContainsString('<span class="avail avail--ok">টিকিট পাওয়া যাচ্ছে</span>', $on);
        $this->assertStringContainsString('টিকিট কাটুন →', $on);
        $this->assertStringContainsString('<span class="c-cat">কনসার্ট</span>', $on);
        // Date badge: Bengali day + short month.
        $starts = now()->addDays(2)->setTimezone('Asia/Dhaka');
        $short = [1 => 'জানু', 'ফেব্রু', 'মার্চ', 'এপ্রিল', 'মে', 'জুন', 'জুলাই', 'আগ', 'সেপ্টে', 'অক্টো', 'নভে', 'ডিসে'][$starts->month];
        $day = strtr((string) $starts->day, array_combine(range(0, 9), ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯']));
        $this->assertStringContainsString('<span class="date-badge"><b>'.$day.'</b><span>'.$short.'</span></span>', $on);

        $this->assertStringContainsString('<span class="avail avail--out">সোল্ড আউট</span>', $card('Sold Out'));
        $this->assertStringContainsString('<span class="avail avail--soon">শীঘ্রই আসছে</span>', $card('Opens Later'));
        $this->assertStringContainsString('বিক্রি শুরু', $card('Opens Later'));

        $free = $card('Free Meetup');
        $this->assertStringContainsString('ফ্রি <small>(রেজিস্ট্রেশন প্রয়োজন)</small>', $free);
        $this->assertStringContainsString('রেজিস্ট্রেশন করুন →', $free);

        $this->assertStringContainsString('টিকিট এখনো ছাড়া হয়নি', $card('No Tickets'));
        $this->assertStringContainsString('বিক্রি বন্ধ', $card('Sale Closed'));
    }

    public function test_prices_are_never_cached_with_the_listing(): void
    {
        $event = $this->event('Price Check', '+3 days');
        $this->get('/')->assertSee('৳৫০০');

        TicketType::query()->where('event_id', $event->id)->update(['price_minor' => 70000]);

        $this->get('/')->assertSee('৳৭০০')->assertDontSee('৳৫০০');
    }

    public function test_empty_states_are_honest(): void
    {
        $this->get('/')->assertOk()->assertSee('এখনো কোনো ইভেন্ট প্রকাশিত হয়নি।');

        $this->event('Only Concert', '+2 days', ['category' => 'concert']);
        $this->get('/?category=run')->assertOk()
            ->assertSee('এই ফিল্টারে কোনো ইভেন্ট পাওয়া যায়নি। অন্য ক্যাটাগরি বেছে দেখুন।')
            ->assertDontSee('এখনো কোনো ইভেন্ট প্রকাশিত হয়নি।');
        $this->get('/?q=nothing-like-this')->assertOk()->assertSee('এই ফিল্টারে কোনো ইভেন্ট পাওয়া যায়নি।');
    }

    public function test_promo_card_points_to_the_real_newsletter_form(): void
    {
        $this->event('Any', '+2 days');

        $response = $this->get('/')->assertOk();

        $response->assertSee('class="promo-card"', false)
            ->assertSee('<a class="btn btn-purple" href="#newsletter" data-focus-newsletter>', false)
            ->assertSee('আপডেট পেতে সাবস্ক্রাইব করুন')
            ->assertSee('<form class="news-form" method="post" action="/api/newsletter/subscribe" data-newsletter>', false)
            ->assertSee('<div id="newsletter">', false);
    }

    // ---- Calendar ----

    public function test_calendar_day_lists_that_days_real_events_with_price_booking_and_ics(): void
    {
        $a = $this->event('Calendar Day', '+3 days 12:00');
        $day = $a->starts_at->copy()->setTimezone('Asia/Dhaka')->format('Y-m-d');

        $html = $this->get('/')->assertOk()->getContent();

        $this->assertSame(1, preg_match('#<div class="cal-day" data-panel="'.$day.'".*?(?=<div class="cal-day")#s', $html, $m));
        $panel = $m[0];
        $this->assertStringContainsString('Calendar Day', $panel);
        $this->assertStringContainsString('৳৫০০ থেকে', $panel);
        $this->assertStringContainsString('<a class="btn btn-purple" href="'.url('/events/'.$a->public_code).'">বুক করুন</a>', $panel);
        $this->assertStringContainsString('href="'.url('/events/'.$a->public_code.'/calendar.ics').'" download', $panel);
        $this->assertStringContainsString('data-day="'.$day.'"', $html);
        $this->assertStringNotContainsString('href="#upload"', $panel);

        // A date without events: the honest empty text (every date is a button).
        $this->assertStringContainsString('<div class="cal-empty">এই তারিখে কোনো ইভেন্ট নেই।</div>', $html);
        $empty = now('Asia/Dhaka')->addDays(1)->format('Y-m-d') === $day ? now('Asia/Dhaka')->addDays(2) : now('Asia/Dhaka')->addDays(1);
        if ($empty->format('Y-m') === now('Asia/Dhaka')->format('Y-m') || $empty->format('Y-m') === substr($day, 0, 7)) {
            $this->assertStringContainsString('data-day="'.$empty->format('Y-m-d').'"', $html);
        }
        $this->assertStringNotContainsString('data-panel="'.$empty->format('Y-m-d').'"', $html);

        // The .ics carries the purchase link: the real guest-checkout address.
        $ics = str_replace("\r\n ", '', $this->get('/events/'.$a->public_code.'/calendar.ics')->assertOk()->getContent());
        $this->assertStringContainsString('URL:'.url('/events/'.$a->public_code.'/checkout'), $ics);
    }

    public function test_the_calendar_is_there_even_with_no_events(): void
    {
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('<section class="block wrap" id="calendar"', $html);
        $this->assertStringContainsString('data-day="'.now('Asia/Dhaka')->format('Y-m-d').'"', $html);
        $this->assertStringContainsString('এই তারিখে কোনো ইভেন্ট নেই।', $html);
        $this->assertStringNotContainsString('data-panel="', $html);
    }

    // Brief G item 29 (§N9): with every listed event in this month the calendar rendered a
    // single month, so both step buttons were disabled and no other month could be browsed.
    // It must span at least this month and the next, with the Next button enabled.
    public function test_calendar_spans_next_month_so_month_navigation_is_enabled(): void
    {
        // An event in this month (noon on the last day; later today when that is already past).
        $dhaka = now('Asia/Dhaka');
        $target = $dhaka->copy()->endOfMonth()->setTime(12, 0);
        if ($target->isPast()) {
            $target = $dhaka->copy()->addHours(2)->startOfHour();
        }
        $this->event('This Month Only', $target->copy()->setTimezone('UTC')->format('Y-m-d H:i'));

        $html = $this->get('/')->assertOk()->getContent();

        $thisMonth = $dhaka->format('Y-m');
        $nextMonth = $dhaka->copy()->addMonths(1)->format('Y-m');
        $this->assertStringContainsString('data-month="'.$thisMonth.'"', $html);
        $this->assertStringContainsString('data-month="'.$nextMonth.'"', $html);
        preg_match_all('#<button class="cal-step"[^>]*data-step="1"[^>]*>#', $html, $matches);
        $this->assertNotEmpty($matches[0]);
        $enabled = array_filter($matches[0], fn ($b) => ! str_contains($b, 'disabled'));
        $this->assertNotEmpty($enabled, 'The Next month button is disabled in every rendered month.');
    }

    // ---- Artwork on the home page ----

    // Brief E follow-up item 9: every home page image has ONE owner. The hero picture, the footer
    // strip and the subscribe box are the site's own images (an admin's upload, else the built-in
    // picture); a featured event's artwork never overrides them. The featured slide shows the picked
    // event's own banner, and each event card shows that event's own banner.
    public function test_homepage_images_belong_to_their_own_owner_and_never_cascade(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('src="'.ArtworkStore::builtInUrl('header').'" alt="" width="1400" height="560" data-art-slot="header"', false)
            ->assertSee('src="'.ArtworkStore::builtInUrl('footer').'" alt="" loading="lazy" data-art-slot="footer"', false)
            ->assertSee('src="'.ArtworkStore::builtInUrl('promo').'" alt="" loading="lazy" data-art-slot="promo"', false);

        $first = $this->event('Soonest', '+1 day');
        $second = $this->event('Later', '+4 days');
        $first->forceFill([
            'artwork_header_path' => 'event-artwork/'.$first->id.'/header/'.str_repeat('a', 32).'.jpg',
            'artwork_footer_path' => 'event-artwork/'.$first->id.'/footer/'.str_repeat('a', 32).'.jpg',
            'artwork_promo_path' => 'event-artwork/'.$first->id.'/promo/'.str_repeat('b', 32).'.png',
        ])->save();
        $second->forceFill([
            'artwork_header_path' => 'event-artwork/'.$second->id.'/header/'.str_repeat('c', 32).'.jpg',
            'artwork_footer_path' => 'event-artwork/'.$second->id.'/footer/'.str_repeat('c', 32).'.jpg',
            'artwork_promo_path' => 'event-artwork/'.$second->id.'/promo/'.str_repeat('d', 32).'.png',
        ])->save();

        // The admin picks the soonest event as featured — the only way it reaches the slider.
        HomepageContent::saveFeatured([$first->public_code], null);
        $html = $this->get('/')->assertOk()->getContent();

        // The featured slide shows the picked event's own banner (the organizer's upload).
        $slider = $this->slider($this->get('/'));
        $this->assertStringContainsString('<img src="'.url('/artwork/'.$first->public_code.'/header').'?v=', $slider);
        $this->assertStringNotContainsString(url('/artwork/'.$second->public_code.'/header'), $slider);

        // Brief E §9: the hero is the site's picture, never a published event's banner.
        $this->assertStringNotContainsString('<img class="main" src="'.url('/artwork/'.$first->public_code.'/header'), $html);
        $this->assertStringContainsString('<img class="main" src="'.ArtworkStore::builtInUrl('header').'"', $html);
        // The footer strip is the site's image, not the featured event's footer artwork…
        $this->assertStringContainsString('src="'.ArtworkStore::builtInUrl('footer').'" alt="" loading="lazy" data-art-slot="footer"', $html);
        $this->assertStringNotContainsString('src="'.url('/artwork/'.$first->public_code.'/footer'), $html);
        $this->assertStringNotContainsString('src="'.url('/artwork/'.$second->public_code.'/footer'), $html);
        // …and the subscribe box ("New events, Don't miss out!") is the site's own promo image,
        // never the featured event's banner.
        $this->assertStringContainsString('<div class="p-img"><img src="'.ArtworkStore::builtInUrl('promo').'" alt="" loading="lazy" data-art-slot="promo">', $html);
        $this->assertStringNotContainsString('<div class="p-img"><img src="'.url('/artwork/'.$first->public_code.'/promo'), $html);

        // Each event's own card uses its own promo picture — never the site's, never another event's.
        foreach ([$first, $second] as $event) {
            $this->assertSame(1, preg_match('#<article class="card[^>]*>(?:(?!</article>).)*?'.$event->title.'.*?</article>#s', $html, $card));
            $this->assertStringContainsString('<img src="'.url('/artwork/'.$event->public_code.'/promo').'?v=', $card[0]);
        }

        // With the pick cleared, the Featured section shows nothing — the events stay in the grid.
        HomepageContent::saveFeatured([], null);
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString('id="featured"', $html);
        $this->assertStringContainsString('Soonest', $html);
        $this->assertStringContainsString('Later', $html);
    }

    // ---- Header, menu, mobile ----

    public function test_header_menu_and_bottom_nav_are_real_navigation(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertSame(1, preg_match('#<nav class="main"[^>]*>(.*?)</nav>#s', $html, $main));
        preg_match_all('#<a href="([^"]+)">([^<]+)</a>#u', $main[1], $links, PREG_SET_ORDER);
        $this->assertSame([['/#events', 'ইভেন্ট'], ['/#calendar', 'ক্যালেন্ডার'], ['/organizers', 'আয়োজক হোন'], ['/#faq', 'প্রশ্ন (FAQ)']], array_map(fn ($l) => [$l[1], $l[2]], $links));

        $this->assertSame(1, preg_match('#<details class="menu" data-menu>.*?</details>#s', $html, $m), 'the hamburger opens a real menu');
        foreach (['/#events', '/#calendar', '/organizers', '/#faq', '/login'] as $href) {
            $this->assertStringContainsString('href="'.$href.'"', $m[0]);
        }
        $this->assertStringContainsString('<summary class="icon-btn hamburger"', $m[0]);
        $this->assertStringContainsString('<a class="logo" href="/"', $html);
        $this->assertStringContainsString('<a class="btn btn-ghost hide-sm" href="/login">লগইন</a>', $html); // Brief K unified login
        $this->assertStringContainsString('<a class="btn btn-purple" href="/signup">অ্যাকাউন্ট তৈরি</a>', $html);
        $this->assertStringContainsString('<button class="icon-btn" type="button" data-focus-search', $html);

        $this->assertSame(1, preg_match('#<nav class="mobile-nav".*?</nav>#s', $html, $nav));
        foreach (['<a href="/" aria-current="page">', '<a href="/events">', '<a href="/#search" class="mid" data-focus-search', '<a href="/#calendar">', '<a href="/account">'] as $needle) {
            $this->assertStringContainsString($needle, $nav[0]);
        }
        $this->assertStringContainsString('id="search"', $html);
        $this->assertStringContainsString('id="searchInput"', $html);
    }

    public function test_category_row_scrolls_with_a_visible_swipe_cue(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('<nav class="cats-row is-scrollable"', $html);
        $this->assertStringContainsString('<span class="cats-fade" aria-hidden="true"></span>', $html);
        $this->assertStringContainsString('<p class="swipe-hint" aria-hidden="true">সোয়াইপ করুন →</p>', $html);
        // Every category has its own item (8 + "all"), none remapped.
        $this->assertSame(9, substr_count($html, '<a class="cat'));
        foreach (Event::CATEGORIES as $category) {
            $this->assertStringContainsString('href="/?category='.$category.'#events" data-category="'.$category.'"', $html);
        }

        $css = (string) file_get_contents(public_path('marketplace-assets/home.css'));
        $this->assertMatchesRegularExpression('/\.cats-row\.is-scrollable\s*\{[^}]*overflow-x:\s*auto/', $css);
        $this->assertMatchesRegularExpression('/\.cat\s*\{[^}]*flex:\s*none/', $css, 'an item is never squeezed or cut');
        $this->assertMatchesRegularExpression('/@media \(max-width: 820px\)\s*\{.*\.swipe-hint\s*\{\s*display:\s*block/s', $css);
        $this->assertMatchesRegularExpression('/@media \(max-width: 820px\)\s*\{.*body\s*\{\s*padding-bottom:/s', $css);
        $this->assertMatchesRegularExpression('/@media \(max-width: 820px\)\s*\{.*\.card\s*\{\s*flex-direction:\s*row/s', $css, 'cards become rows on phones');
    }

    public function test_faq_has_the_six_answers_and_accordion_state(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        // Brief L (HP-10/HP-11): six questions in logical order — what, buy, pay,
        // where's my ticket, refund, organize — with truthful PayStation wording.
        $this->assertSame(6, substr_count($html, 'class="faq-q"'));
        $this->assertSame(6, substr_count($html, 'aria-expanded="true" aria-controls="faq-a-'));
        $questions = ['Tickabo কী?', 'কীভাবে টিকিট কিনব?', 'টিকিটের পেমেন্ট কীভাবে করা হয়?', 'আমার টিকিট কোথায় পাব?', 'রিফান্ড পাওয়া যাবে কি?', 'ইভেন্ট আয়োজন করতে কী করতে হবে?'];
        $pos = -1;
        foreach ($questions as $question) {
            $found = strpos($html, $question);
            $this->assertNotFalse($found, $question);
            $this->assertGreaterThan($pos, $found, $question.' out of order');
            $pos = $found;
        }
        $this->assertStringContainsString('পেমেন্ট হয় PayStation দিয়ে', $html);
        $this->assertStringNotContainsString('আসন ও টিকিটের সংখ্যা', $html);
        $js = (string) file_get_contents(public_path('marketplace-assets/home.js'));
        $this->assertStringContainsString("q.setAttribute('aria-expanded', open ? 'true' : 'false')", $js);
    }

    public function test_organizer_panel_links_to_the_live_signup_and_shows_no_amount(): void
    {
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<section class="block wrap" id="organizer".*?</section>#s', $html, $m));
        $this->assertStringContainsString('<a class="btn btn-purple" href="/organizers">আয়োজক হিসেবে যোগ দিন →</a>', $m[0]);
        foreach (['সহজ ইভেন্ট তৈরি ও ব্যবস্থাপনা', 'নিজস্ব টিকিট ডিজাইন ও QR চেক-ইন', 'রিয়েল-টাইম বিক্রির রিপোর্ট'] as $text) {
            $this->assertStringContainsString($text, $m[0]);
        }
        // Brief E §10: no picture-size list on the page.
        foreach (['1400 × 560 px', '1400 × 100 px', '1600 × 1000 px'] as $size) {
            $this->assertStringNotContainsString($size, $m[0]);
        }
        $this->assertDoesNotMatchRegularExpression('/[৳%]|\d+\s?(?:taka|tk|bdt)/iu', strip_tags($m[0]), 'no amount in the organizer panel');
        $this->assertStringNotContainsString('<form', $m[0], 'no sample form: the live flow is /organizers');
    }

    /** Brief E §4: the middle admin/organizer sign-in + upload block is gone; ONE combined login sits in the header. */
    public function test_the_middle_login_block_is_gone_and_the_header_has_the_unified_login(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        foreach (['id="upload"', 'data-up-signin', 'data-up-login', 'data-up-work', 'data-role="admin"', '1400 × 560 px'] as $gone) {
            $this->assertStringNotContainsString($gone, $html);
        }
        $this->assertSame(1, preg_match('#<header class="site">.*?</header>#s', $html, $header));
        $this->assertStringContainsString('href="/login"', $header[0], 'the unified Log in entry is in the header');
        $this->assertStringNotContainsString('অ্যাডমিন / অর্গানাইজার লগইন', $header[0]); // Brief K: no staff-login link on customer pages
        $this->assertStringNotContainsString('Admin / Organizer Login', $html);
        $this->assertStringNotContainsString('/admin', $html, 'no admin address anywhere on the page');
        $js = (string) file_get_contents(public_path('marketplace-assets/home.js'));
        foreach (["'/organizer/events'", "'/admin/events/'", "token_name: 'homepage-artwork'"] as $needle) {
            $this->assertStringNotContainsString($needle, $js);
        }
        $this->assertStringNotContainsString('localStorage', $js);
        $this->assertStringNotContainsString('sessionStorage', $js);
    }

    // ---- No demo, no dead links, no third parties ----

    public function test_production_path_has_no_samples_dead_links_or_third_party_requests(): void
    {
        $this->event('Real One', '+2 days', ['category' => 'concert']);

        $html = $this->get('/')->assertOk()->getContent();

        foreach (DemoEvents::definitions() as $d) {
            $this->assertStringNotContainsString($d['title'], $html);
        }
        $this->assertStringNotContainsString('Tickabo Test', $html);
        $this->assertStringNotContainsString(DemoEvents::LABEL, $html);
        $this->assertStringNotContainsString('নমুনা', $html);
        $this->assertDoesNotMatchRegularExpression('/href="#"/', $html);
        $this->assertDoesNotMatchRegularExpression('/href=""/', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString('href="#upload"', $html);
        $this->assertStringNotContainsString('mailto:', $html);
        // Every in-page anchor the page links to exists on the page.
        preg_match_all('#href="/?\#([a-z0-9-]+)"#i', $html, $anchors);
        foreach (array_unique($anchors[1]) as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $html, "#{$id} has a target");
        }
        // Fonts are self-hosted: no font CDN, and the design's Latin web font is not loaded.
        foreach (['fonts.googleapis', 'fonts.gstatic', 'rsms.me', 'cdn.'] as $cdn) {
            $this->assertStringNotContainsString($cdn, $html);
        }
        // Only same-origin assets: no src/href to another host (the Google Calendar template link is the one exception).
        preg_match_all('#(?:src|href|action)="(https?://[^"]+)"#', $html, $abs);
        foreach ($abs[1] as $u) {
            $this->assertTrue(str_starts_with($u, url('/')) || str_starts_with($u, (string) config('tickabo.marketplace.google_calendar_url')), $u);
        }
        // Nothing here until a real destination exists: policy pages, language switcher; social links until an admin sets them.
        foreach (['Facebook', 'YouTube', 'Instagram', 'LinkedIn', 'class="social"', 'গোপনীয়তা নীতি', 'শর্তাবলি', 'কুকি নীতি', 'বাংলা | English'] as $gone) {
            $this->assertStringNotContainsString($gone, $html);
        }

        $css = (string) file_get_contents(public_path('marketplace-assets/home.css'));
        $this->assertDoesNotMatchRegularExpression('/font-family:[^;}]*\bInter\b/', $css);
        $this->assertDoesNotMatchRegularExpression('#url\(\s*["\']?https?://#', $css);
        $this->assertStringNotContainsString('@import', $css);
        $js = (string) file_get_contents(public_path('marketplace-assets/home.js'));
        $this->assertStringNotContainsString('mailto:', $js);
        $this->assertDoesNotMatchRegularExpression('#https?://#', $js);
    }

    public function test_newsletter_outcome_from_a_no_javascript_post_is_shown(): void
    {
        $this->get('/?newsletter=subscribed')->assertOk()->assertSee('সাবস্ক্রাইব হয়েছে। ধন্যবাদ!');
        $this->get('/?newsletter=already')->assertOk()->assertSee('এই ইমেইল আগেই সাবস্ক্রাইব করা আছে।');
        $this->get('/?newsletter=invalid')->assertOk()->assertSee('সঠিক ইমেইল ঠিকানা লিখুন।');
        $this->get('/?newsletter=<script>')->assertOk()->assertDontSee('<script>alert', false);
    }

    public function test_redesigned_page_stays_cookie_free_and_keeps_the_design_palette(): void
    {
        $this->event('Cookie Check', '+3 days');

        $response = $this->get('/?q=Cookie&city='.rawurlencode('ঢাকা').'&category=concert');

        $response->assertOk()->assertCookieMissing(config('session.cookie'));
        $this->assertNull($response->headers->get('Set-Cookie'));

        $css = (string) file_get_contents(public_path('marketplace-assets/home.css'));
        foreach (['#101828', '#6941C6', '#53389E', '#42307D', '#F4F0FF', '#F9F5FF', '#EBE4FF'] as $colour) {
            $this->assertStringContainsString($colour, $css);
        }
        $this->assertStringContainsString('@media (prefers-color-scheme: dark)', $css);
        $this->assertStringContainsString('<html lang="bn">', $response->getContent());
    }

    // ---- The demo preview is untouched ----

    public function test_the_demo_preview_is_still_the_old_view_and_never_the_redesign(): void
    {
        $this->event('Real Event', '+2 days');

        $demo = $this->get('/?preview=demo')->assertOk();
        $demo->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertSee(DemoEvents::LABEL)->assertDontSee('Real Event');
        $this->assertStringContainsString('/marketplace-assets/site.css', $demo->getContent());
        $this->assertStringNotContainsString('/marketplace-assets/home.css', $demo->getContent());

        $real = $this->get('/')->assertOk()->assertSee('Real Event');
        $this->assertStringContainsString('/marketplace-assets/home.css', $real->getContent());
        $this->assertStringNotContainsString('/marketplace-assets/site.css', $real->getContent());
        $this->assertNull($real->headers->get('X-Robots-Tag'));
    }
}
