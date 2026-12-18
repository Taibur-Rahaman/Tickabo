<?php

namespace Tests\Feature\Marketplace;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Organizer;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Marketplace\Artwork\ArtworkStore;
use Carbon\CarbonImmutable;
use Database\Seeders\Support\MarketplaceFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** P1: the public event page at GET /events/{public_code}, the page the home card's buy button links to. */
class EventPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Brief K lane 5: English is the public default now; this suite asserts the Bengali
        // rendering, so it browses with the বাংলা preference cookie (the switch's own state).
        $this->withUnencryptedCookie('tickabo_locale', 'bn');
    }

    /** Organizer pricing terms must never reach a public page (owner rule, 2026-11-26). Same list as HomePageTest. */
    private const FORBIDDEN_PATTERNS = [
        '/commission/iu',
        '/\bfees?\b/iu',
        '/কমিশন/u',
        '/(?<![\x{0980}-\x{09FF}])ফি(?![\x{0980}-\x{09FF}])/u',   // the word ফি, not syllables inside other words
        '/সার্ভিস চার্জ|প্ল্যাটফর্ম চার্জ/u',
    ];

    /** A "10%" in page text is a pricing leak. Not applied to stylesheets, where percentages are layout values. */
    private const FORBIDDEN_PERCENT = '/(?:10|১০)\s?%/u';

    private const BUY_LABEL = 'টিকিট কিনুন';

    /** A fixed clock: Tuesday 1 December 2026, 12:00 in Dhaka. */
    private function freezeClock(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 06:00:00', 'UTC'));
    }

    private function makeEvent(string $title, string $startsIn, array $types = [['name' => 'General', 'price_minor' => 50000]], array $attrs = []): Event
    {
        $starts = now()->modify($startsIn);

        return MarketplaceFixtures::event($attrs + [
            'title' => $title,
            'venue' => 'Test Venue, Dhaka',
            'starts_at' => $starts,
            'ends_at' => $starts->copy()->addHours(3),
        ], $types);
    }

    private function checkoutHref(Event $event): string
    {
        return 'href="'.url('/events/'.$event->public_code.'/checkout').'"';
    }

    private function assertNoPricingTerms(string $text, string $where, bool $isStylesheet = false): void
    {
        $patterns = $isStylesheet ? self::FORBIDDEN_PATTERNS : [...self::FORBIDDEN_PATTERNS, self::FORBIDDEN_PERCENT];
        foreach ($patterns as $pattern) {
            $this->assertDoesNotMatchRegularExpression($pattern, $text, "Pricing term {$pattern} found in {$where}");
        }
    }

    public function test_published_event_shows_title_date_time_venue_ticket_types_prices_and_one_buy_button(): void
    {
        $this->freezeClock();
        $event = MarketplaceFixtures::event([
            'title' => 'Dhaka Winter Fest',
            'venue' => 'ICCB Hall 4, Dhaka',
            'starts_at' => CarbonImmutable::parse('2026-12-12 13:30:00', 'UTC'),   // 19:30 in Dhaka
            'ends_at' => CarbonImmutable::parse('2026-12-12 16:30:00', 'UTC'),     // 22:30 in Dhaka
        ], [
            ['name' => 'VIP', 'price_minor' => 250000],
            ['name' => 'General', 'price_minor' => 120000],
            ['name' => 'Entry', 'price_minor' => 0],
        ]);

        $response = $this->get('/events/'.$event->public_code);

        $response->assertOk();
        $this->assertStringStartsWith('text/html', (string) $response->headers->get('Content-Type'));
        $response->assertSee('<h1 class="ev-title">Dhaka Winter Fest</h1>', false)
            ->assertSee('১২ ডিসেম্বর ২০২৬, শনিবার, সন্ধ্যা ৭:৩০')
            ->assertSee('রাত ১০:৩০ পর্যন্ত')
            ->assertSee('বাংলাদেশ সময় (GMT+6)')
            ->assertSee('datetime="2026-12-12T19:30:00+06:00"', false)
            ->assertSee('ICCB Hall 4, Dhaka')
            ->assertSee('data-state="on_sale"', false)
            ->assertSee('টিকিট পাওয়া যাচ্ছে')
            // Ticket types cheapest first, each with its price.
            ->assertSeeInOrder(['Entry', 'ফ্রি', 'General', '৳১,২০০', 'VIP', '৳২,৫০০'])
            ->assertSee($this->checkoutHref($event), false)
            ->assertSee(self::BUY_LABEL);

        $html = $response->getContent();
        $this->assertSame(1, substr_count($html, self::BUY_LABEL), 'exactly one buy button');
        $this->assertSame(1, substr_count($html, '/checkout'), 'exactly one link to the checkout page');
        $this->assertSame(3, substr_count($html, '<li class="ev-type'), 'one row per ticket type');
        $this->assertSame(0, substr_count($html, 'badge--sold-out'));
    }

    public function test_times_are_shown_in_the_events_own_timezone(): void
    {
        $this->freezeClock();
        // Stored in UTC (OD-023). 19:00 UTC on the 12th is 00:30 on the 13th in Kolkata and 01:00 on the 13th in Dhaka.
        $kolkata = MarketplaceFixtures::event([
            'title' => 'Kolkata Night', 'venue' => 'Kolkata', 'timezone' => 'Asia/Kolkata',
            'starts_at' => CarbonImmutable::parse('2026-12-12 19:00:00', 'UTC'), 'ends_at' => CarbonImmutable::parse('2026-12-12 21:00:00', 'UTC'),
        ]);
        $dhaka = MarketplaceFixtures::event([
            'title' => 'Dhaka Night', 'venue' => 'Dhaka',
            'starts_at' => CarbonImmutable::parse('2026-12-12 19:00:00', 'UTC'), 'ends_at' => null,
        ]);

        $this->get('/events/'.$kolkata->public_code)->assertOk()
            ->assertSee('১৩ ডিসেম্বর ২০২৬, রবিবার, রাত ১২:৩০')
            ->assertSee('রাত ২:৩০ পর্যন্ত')
            ->assertSee('Asia/Kolkata (GMT+5:30)')
            ->assertSee('datetime="2026-12-13T00:30:00+05:30"', false)
            ->assertDontSee('বাংলাদেশ সময়');

        $this->get('/events/'.$dhaka->public_code)->assertOk()
            ->assertSee('১৩ ডিসেম্বর ২০২৬, রবিবার, রাত ১:০০')
            ->assertSee('বাংলাদেশ সময় (GMT+6)')
            ->assertDontSee('পর্যন্ত');   // no end time stored, none shown
    }

    public function test_unknown_code_is_404(): void
    {
        $this->makeEvent('Real Event', '+3 days');

        $this->get('/events/EV-ZZZZZZ')->assertNotFound();
        $this->get('/events/not-a-code')->assertNotFound();
        $this->get('/events/ev-zzzzzz')->assertNotFound();
    }

    public function test_unpublished_events_are_404(): void
    {
        $draft = $this->makeEvent('Draft Event', '+3 days', attrs: ['status' => Event::STATUS_DRAFT]);
        $cancelled = $this->makeEvent('Cancelled Event', '+3 days', attrs: ['status' => Event::STATUS_CANCELLED]);
        $unpublished = $this->makeEvent('Unpublished Event', '+3 days');

        $this->get('/events/'.$unpublished->public_code)->assertOk()->assertSee('Unpublished Event');
        $unpublished->forceFill(['status' => Event::STATUS_DRAFT])->save();

        foreach ([$draft, $cancelled, $unpublished] as $event) {
            $this->get('/events/'.$event->public_code)->assertNotFound()->assertDontSee($event->title);
        }
    }

    public function test_past_event_renders_as_ended_with_no_buy_button(): void
    {
        $past = $this->makeEvent('Past Event', '-2 days', [
            ['name' => 'General', 'price_minor' => 90000],
            ['name' => 'Gone', 'price_minor' => 150000, 'sold_out' => true],
        ]);

        $response = $this->get('/events/'.$past->public_code);

        $response->assertOk()
            ->assertSee('Past Event')
            ->assertSee('Test Venue, Dhaka')
            ->assertSee('data-state="ended"', false)
            ->assertSee('ইভেন্ট শেষ হয়েছে')
            ->assertSeeInOrder(['General', '৳৯০০', 'Gone', '৳১,৫০০'])
            ->assertDontSee(self::BUY_LABEL)
            ->assertDontSee('/checkout', false)
            ->assertDontSee('btn--buy', false)
            // The event is over: availability badges would be noise.
            ->assertDontSee('badge--sold-out', false)
            ->assertDontSee('টিকিট পাওয়া যাচ্ছে');
    }

    public function test_an_event_that_has_started_but_not_finished_is_not_buyable_and_is_not_called_ended(): void
    {
        $running = $this->makeEvent('Running Event', '-1 hour');   // ends two hours from now

        $this->get('/events/'.$running->public_code)->assertOk()
            ->assertSee('data-state="ended"', false)
            ->assertSee('ইভেন্ট শুরু হয়ে গেছে')
            ->assertDontSee('ইভেন্ট শেষ হয়েছে')
            ->assertDontSee(self::BUY_LABEL)
            ->assertDontSee('/checkout', false);
    }

    public function test_sold_out_type_shows_a_sold_out_badge_and_the_event_stays_buyable(): void
    {
        $event = $this->makeEvent('Mixed Event', '+5 days', [
            ['name' => 'General', 'price_minor' => 70000],
            ['name' => 'Front Row', 'price_minor' => 200000, 'sold_out' => true],
        ]);

        $response = $this->get('/events/'.$event->public_code);

        $response->assertOk()
            ->assertSeeInOrder(['General', '৳৭০০', 'Front Row', 'badge--sold-out', 'টিকিট শেষ', '৳২,০০০'], false)
            ->assertSee($this->checkoutHref($event), false)
            ->assertSee(self::BUY_LABEL);
        $this->assertSame(1, substr_count($response->getContent(), 'badge--sold-out'), 'only the sold-out type carries the badge');
    }

    public function test_when_every_type_is_sold_out_there_is_no_buy_button(): void
    {
        $event = $this->makeEvent('Sold Out Event', '+5 days', [
            ['name' => 'General', 'price_minor' => 70000, 'sold_out' => true],
            ['name' => 'Couple', 'price_minor' => 120000, 'sold_out' => true],
        ]);

        $response = $this->get('/events/'.$event->public_code);

        $response->assertOk()
            ->assertSee('data-state="sold_out"', false)
            ->assertSee('সব টিকিট শেষ')
            ->assertSee('General')->assertSee('৳৭০০')->assertSee('Couple')->assertSee('৳১,২০০')
            ->assertDontSee(self::BUY_LABEL)
            ->assertDontSee('/checkout', false)
            ->assertDontSee('btn--buy', false);
        // The event badge plus one per type.
        $this->assertSame(3, substr_count($response->getContent(), 'badge--sold-out'));
    }

    public function test_reserved_tickets_count_against_availability_like_the_public_api(): void
    {
        $event = $this->makeEvent('Held Event', '+5 days', [['name' => 'General', 'price_minor' => 70000, 'total' => 5]]);
        $type = TicketType::query()->where('event_id', $event->id)->firstOrFail();
        $type->forceFill(['reserved_quantity' => 3, 'sold_quantity' => 2])->save();

        $this->assertSame(0, $this->getJson('/api/events/'.$event->public_code.'/ticket-types')->assertOk()->json('data.0.available'));
        $this->get('/events/'.$event->public_code)->assertOk()
            ->assertSee('badge--sold-out', false)
            ->assertDontSee('/checkout', false);
    }

    public function test_buy_button_follows_the_home_cards_state_rules(): void
    {
        $cases = [
            'on sale' => [[['name' => 'General', 'price_minor' => 50000]], true, 'on_sale'],
            'sold out' => [[['name' => 'General', 'price_minor' => 50000, 'sold_out' => true]], false, 'sold_out'],
            'opens later' => [[['name' => 'General', 'price_minor' => 50000, 'sale_starts_at' => now()->addDays(2)]], false, 'opens_later'],
            'sale closed' => [[['name' => 'General', 'price_minor' => 50000, 'sale_starts_at' => now()->subDays(5), 'sale_ends_at' => now()->subDay()]], false, 'closed'],
            'no ticket types' => [[], false, 'no_tickets'],
            'only an inactive type' => [[['name' => 'Hidden', 'price_minor' => 50000, 'status' => TicketType::STATUS_INACTIVE]], false, 'no_tickets'],
            'one buyable among others' => [[
                ['name' => 'Gone', 'price_minor' => 50000, 'sold_out' => true],
                ['name' => 'Later', 'price_minor' => 60000, 'sale_starts_at' => now()->addDays(2)],
                ['name' => 'Now', 'price_minor' => 70000],
            ], true, 'on_sale'],
        ];

        $events = [];
        foreach ($cases as $name => [$types]) {
            $events[$name] = $this->makeEvent('Case '.$name, '+7 days', $types);
        }
        $home = $this->get('/')->assertOk()->getContent();

        foreach ($cases as $name => [, $buyable, $state]) {
            $event = $events[$name];
            $page = $this->get('/events/'.$event->public_code)->assertOk();
            $page->assertSee('data-state="'.$state.'"', false);

            $pageHasBuy = str_contains($page->getContent(), $this->checkoutHref($event));
            $homeHasBuy = str_contains($home, 'btn--buy" href="'.url('/events/'.$event->public_code).'"');

            $this->assertSame($buyable, $pageHasBuy, "event page buy button: {$name}");
            $this->assertSame($homeHasBuy, $pageHasBuy, "event page and home card disagree: {$name}");
            $this->assertSame($buyable ? 1 : 0, substr_count($page->getContent(), self::BUY_LABEL), "buy label: {$name}");
        }
    }

    public function test_opens_later_and_closed_types_are_hidden_and_only_live_or_sold_out_types_are_listed(): void
    {
        $this->freezeClock();
        $event = MarketplaceFixtures::event([
            'title' => 'Staged Sale', 'venue' => 'Dhaka',
            'starts_at' => CarbonImmutable::parse('2026-12-20 12:00:00', 'UTC'), 'ends_at' => null,
        ], [
            ['name' => 'Phase Two', 'price_minor' => 80000, 'sale_starts_at' => CarbonImmutable::parse('2026-12-05 04:00:00', 'UTC')],   // 10:00 in Dhaka
            ['name' => 'Early Bird', 'price_minor' => 60000, 'sale_starts_at' => now()->subDays(9), 'sale_ends_at' => now()->subDay()],
            ['name' => 'Withdrawn', 'price_minor' => 10000, 'status' => TicketType::STATUS_INACTIVE],
        ]);

        $response = $this->get('/events/'.$event->public_code);

        // Brief F point 23: "বিক্রি শুরু ৯ ডিসেম্বর" and "বিক্রি বন্ধ" categories stay HIDDEN —
        // only a sold-out category is shown. The event itself still says when sales open.
        $response->assertOk()
            ->assertSee('data-state="opens_later"', false)
            ->assertSee('টিকিট বিক্রি শুরু হবে ৫ ডিসেম্বর, সকাল ১০:০০।')
            ->assertDontSee('Phase Two')
            ->assertDontSee('Early Bird')
            ->assertDontSee('Withdrawn')
            ->assertDontSee('/checkout', false);

        // The same (empty) rows as the public API.
        $apiNames = collect($this->getJson('/api/events/'.$event->public_code.'/ticket-types')->assertOk()->json('data'))->pluck('name')->all();
        $this->assertSame([], $apiNames);
    }

    public function test_home_card_buy_link_lands_on_the_event_page(): void
    {
        $event = $this->makeEvent('Linked Event', '+4 days', [['name' => 'General', 'price_minor' => 120000]]);

        $home = $this->withUnencryptedCookie('tickabo_locale', 'bn')->get('/')->assertOk();
        $home->assertSee('Linked Event');
        // OD-046 (redesign): the design's button, "টিকিট কাটুন →". It still opens the event page.
        $this->assertSame(1, preg_match('/<a class="btn btn-purple btn--buy" href="([^"]+)">টিকিট কাটুন →<\/a>/u', $home->getContent(), $m), 'the home card has a buy link');
        $this->assertSame(url('/events/'.$event->public_code), $m[1]);

        $this->get($m[1])->assertOk()
            ->assertSee('<h1 class="ev-title">Linked Event</h1>', false)
            ->assertSee('৳১,২০০')
            ->assertSee($this->checkoutHref($event), false);
    }

    public function test_no_pricing_terms_anywhere_on_the_event_page(): void
    {
        $onSale = $this->makeEvent('On Sale Event', '+3 days', [['name' => 'General', 'price_minor' => 50000], ['name' => 'Entry', 'price_minor' => 0]]);
        $soldOut = $this->makeEvent('Sold Out Event', '+3 days', [['name' => 'General', 'price_minor' => 50000, 'sold_out' => true]]);
        $later = $this->makeEvent('Later Event', '+9 days', [['name' => 'General', 'price_minor' => 50000, 'sale_starts_at' => now()->addDays(2)]]);
        $closed = $this->makeEvent('Closed Event', '+9 days', [['name' => 'General', 'price_minor' => 50000, 'sale_starts_at' => now()->subDays(5), 'sale_ends_at' => now()->subDay()]]);
        $empty = $this->makeEvent('Empty Event', '+3 days', []);
        $past = $this->makeEvent('Past Event', '-3 days');
        $running = $this->makeEvent('Running Event', '-1 hour');

        foreach ([$onSale, $soldOut, $later, $closed, $empty, $past, $running] as $event) {
            $html = $this->get('/events/'.$event->public_code)->assertOk()->getContent();
            $this->assertNoPricingTerms($html, 'GET /events/{code} ('.$event->title.')');
        }

        $this->assertNoPricingTerms((string) file_get_contents(public_path('marketplace-assets/site.css')), 'site.css', true);
        $this->assertNoPricingTerms((string) file_get_contents(base_path('design-system/pages/event.md')), 'design-system/pages/event.md');
        $this->assertNoPricingTerms((string) file_get_contents(resource_path('views/marketplace/event.blade.php')), 'event.blade.php');
    }

    public function test_event_page_is_cookie_free_and_shows_nothing_beyond_the_brief(): void
    {
        $event = $this->makeEvent('Plain Event', '+3 days');

        $response = $this->get('/events/'.$event->public_code);

        $response->assertOk()->assertCookieMissing(config('session.cookie'));
        $this->assertFalse($response->headers->has('Set-Cookie'), 'the page sets no cookie at all');
        // No checkout, sign-in, calendar, sample or canvas pieces on this page.
        // (The shared layout's nav search form — Task 25 — renders on every marketplace page,
        // so <form>/<input> are not asserted absent here.)
        foreach (['<canvas', 'calendar.ics', 'addcal', 'নমুনা', 'noindex', 'class="card', 'poster'] as $absent) {
            $response->assertDontSee($absent, false);
        }
    }

    public function test_event_page_escapes_event_and_ticket_type_text(): void
    {
        $event = MarketplaceFixtures::event([
            'title' => '<script>alert("t")</script> & Friends',
            'venue' => '<img src=x onerror=alert(1)>',
            'starts_at' => now()->addDays(3), 'ends_at' => null,
        ], [['name' => '<b>Bold</b>', 'price_minor' => 50000]]);

        $response = $this->get('/events/'.$event->public_code);

        $response->assertOk()
            ->assertDontSee('<script>alert', false)
            ->assertDontSee('<img src=x', false)
            ->assertDontSee('<b>Bold</b>', false)
            ->assertSee('&lt;script&gt;alert(&quot;t&quot;)&lt;/script&gt; &amp; Friends', false)
            ->assertSee('&lt;b&gt;Bold&lt;/b&gt;', false);
    }

    public function test_event_without_a_venue_renders_without_the_venue_row(): void
    {
        $event = MarketplaceFixtures::event(['title' => 'No Venue Yet', 'venue' => null, 'starts_at' => now()->addDays(3), 'ends_at' => null]);

        $this->get('/events/'.$event->public_code)->assertOk()->assertSee('No Venue Yet')->assertDontSee('স্থান');
    }

    // ---------------------------------------------------------------- Brief H, H-F1: description + organizer info

    public function test_description_renders_below_the_venue_block_when_stored(): void
    {
        $event = $this->makeEvent('Described Event', '+3 days', attrs: [
            'description' => "Three days of winter music.\nGates open at 5pm.",
        ]);

        $this->get('/events/'.$event->public_code)->assertOk()
            // Below the venue block: venue, then the description section, then the ticket panel.
            ->assertSeeInOrder(['Test Venue, Dhaka', 'ইভেন্ট সম্পর্কে', 'Three days of winter music.', 'টিকিটের ধরন ও দাম'], false)
            ->assertSee('<section class="ev-about" aria-labelledby="ev-about-title">', false)
            ->assertSee('<br />', false);   // the stored line break is kept, as a break not a run-on line
    }

    public function test_description_is_escaped_not_rendered_as_html(): void
    {
        $event = $this->makeEvent('Escaped Event', '+3 days', attrs: [
            'description' => '<script>alert("d")</script> & friends',
        ]);

        $this->get('/events/'.$event->public_code)->assertOk()
            ->assertDontSee('<script>alert', false)
            ->assertSee('&lt;script&gt;alert(&quot;d&quot;)&lt;/script&gt; &amp; friends', false);
    }

    public function test_no_description_shows_an_honest_empty_state_when_nothing_is_stored(): void
    {
        $plain = $this->makeEvent('Plain Description Event', '+3 days');
        $blank = $this->makeEvent('Blank Description Event', '+3 days', attrs: ['description' => "  \n  "]);

        foreach ([$plain, $blank] as $event) {
            $this->get('/events/'.$event->public_code)->assertOk()
                // Brief K UI: an explicit empty state instead of a silently missing section;
                // it claims nothing about the event beyond the missing description.
                ->assertSee('ইভেন্ট সম্পর্কে', false)
                ->assertSee('আয়োজক এই ইভেন্টের কোনো বিবরণ দেননি।', false)
                ->assertDontSee('evAboutText', false);
        }
    }

    public function test_organizer_info_renders_from_the_real_organizer_record(): void
    {
        $organizer = Organizer::create(['name' => 'Dhaka Winter Collective', 'status' => 'active']);
        $event = $this->makeEvent('Organized Event', '+3 days', attrs: ['organizer_id' => $organizer->id]);

        $this->get('/events/'.$event->public_code)->assertOk()
            ->assertSeeInOrder(['Test Venue, Dhaka', 'আয়োজক', 'Dhaka Winter Collective', 'টিকিটের ধরন ও দাম'], false)
            ->assertSee('<section class="ev-organizer" aria-labelledby="ev-organizer-title">', false);
    }

    public function test_organizer_info_renders_even_when_the_event_has_no_description(): void
    {
        $organizer = Organizer::create(['name' => 'No Description Org', 'status' => 'active']);
        $event = $this->makeEvent('No Description Event', '+3 days', attrs: ['organizer_id' => $organizer->id]);

        $this->get('/events/'.$event->public_code)->assertOk()
            ->assertSee('আয়োজক এই ইভেন্টের কোনো বিবরণ দেননি।', false)
            ->assertSee('আয়োজক')
            ->assertSee('No Description Org');
    }

    public function test_a_long_description_is_clamped_with_a_read_more_toggle(): void
    {
        // Brief H, H-F1b v2 (F1b-2): a description near the 5000-character limit must not push the
        // ticket panel off screen on phones — it is clamped to about 6 lines with an "আরও পড়ুন" toggle.
        $long = implode("\n", array_map(fn ($i) => "Line {$i} of the winter music description.", range(1, 20)));
        $event = $this->makeEvent('Long Description Event', '+3 days', attrs: ['description' => $long]);

        $this->get('/events/'.$event->public_code)->assertOk()
            ->assertSee('<p class="ev-about-text" id="evAboutText">', false)
            ->assertSee('id="evAboutMore" hidden aria-expanded="false" data-read-more="আরও পড়ুন" data-read-less="কম দেখুন">আরও পড়ুন</button>', false)
            ->assertSee('Line 1 of the winter music description.');

        $css = (string) file_get_contents(public_path('marketplace-assets/site.css'));
        $this->assertStringContainsString('-webkit-line-clamp: 6', $css);
        $this->assertStringContainsString('.ev-about-text.is-expanded', $css);
        $js = (string) file_get_contents(public_path('marketplace-assets/site.js'));
        $this->assertStringContainsString("document.getElementById('evAboutText')", $js);
        $this->assertStringContainsString("document.getElementById('evAboutMore')", $js);
    }

    public function test_shared_bar_links_reach_the_home_sections_from_the_event_page_and_stay_in_page_on_home(): void
    {
        $event = $this->makeEvent('Nav Event', '+3 days');

        $this->get('/events/'.$event->public_code)->assertOk()
            ->assertSee('<body class="page-event">', false)
            ->assertSee('href="/#events"', false)
            ->assertSee('href="/#calendar"', false)
            ->assertSee('href="/organizers"', false)
            ->assertSee('<a class="skip" href="#event">', false)
            ->assertSee('<main id="event"', false);

        // OD-046 (redesign): the home page has its own header now. Its menu uses the same addresses as every
        // other page (/#events, /#calendar, /#faq), and "আয়োজক হোন" goes to the live sign-up page.
        $this->get('/')->assertOk()
            ->assertSee('<body class="page-home"', false)
            ->assertSee('<a href="/#events">', false)
            ->assertSee('<a href="/#calendar">', false)
            ->assertSee('<a href="/organizers">', false)
            ->assertSee('<a href="/#faq">', false)
            ->assertSee('<a class="skip" href="#events">', false)
            ->assertSee('id="events"', false)
            ->assertSee('id="calendar"', false)
            ->assertSee('id="organizer"', false)
            ->assertSee('id="faq"', false);
    }

    public function test_calendar_file_route_still_resolves_beside_the_event_page(): void
    {
        $event = $this->makeEvent('Two Routes', '+3 days');

        $ics = $this->get('/events/'.$event->public_code.'/calendar.ics')->assertOk();
        $this->assertStringStartsWith('text/calendar', (string) $ics->headers->get('Content-Type'));
        $this->get('/events/'.$event->public_code)->assertOk()->assertSee('Two Routes');
        $this->getJson('/api/events/'.$event->public_code)->assertOk()->assertJsonPath('data.title', 'Two Routes');
    }

    // ---------------------------------------------------------------- item 31 (§N11): banner loading

    /** A real 1400×560 PNG (the header slot's recommended size), as the organizer upload would store it. */
    private function storeHeaderArtwork(Event $event): string
    {
        Storage::fake(ArtworkStore::disk());
        $img = imagecreatetruecolor(1400, 560);
        imagefill($img, 0, 0, imagecolorallocate($img, 105, 65, 198));
        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        $path = tempnam(sys_get_temp_dir(), 'art');
        file_put_contents($path, $bytes);
        (new ArtworkStore)->store($event, 'header', new UploadedFile($path, 'banner.png', 'image/png', null, true));

        return (string) ArtworkStore::url($event->public_code, 'header', $event->fresh()->artwork_header_path);
    }

    public function test_event_page_preloads_the_hero_banner_and_marks_it_high_priority(): void
    {
        $event = $this->makeEvent('Preload Hero', '+3 days');
        $heroUrl = $this->storeHeaderArtwork($event);

        $response = $this->get('/events/'.$event->public_code)->assertOk();

        // The preload link is in <head> and uses the exact URL of the <img>, so the browser
        // fetches the banner before first paint instead of discovering it after the stylesheet.
        $response->assertSee('<link rel="preload" as="image" href="'.e($heroUrl).'" fetchpriority="high">', false)
            // The same artwork, not a different image — the <img> src is the preloaded URL.
            ->assertSee('<div class="ev-hero ev-hero--img"><img src="'.e($heroUrl).'" alt="" fetchpriority="high" decoding="async"></div>', false);

        // The hero box is reserved at first paint (5:2, the 1400×560 header ratio, capped at the
        // 420px the image already used) with a neutral tone instead of blank white.
        $css = (string) file_get_contents(public_path('marketplace-assets/site.css'));
        $this->assertStringContainsString('.ev-hero--img { aspect-ratio: 5 / 2; max-height: 420px;', $css);
        $this->assertStringContainsString('background: linear-gradient(135deg, #e8e6f0, #cfcbd9);', $css);
    }

    public function test_event_page_without_a_hero_image_preloads_no_image(): void
    {
        config(['homepage.artwork.defaults.header' => null]);
        $event = $this->makeEvent('No Hero', '+3 days');

        $this->get('/events/'.$event->public_code)->assertOk()
            ->assertSee('<div class="ev-hero ev-hero--none"', false)
            ->assertDontSee('rel="preload" as="image"', false);
    }

    public function test_event_artwork_is_cached_long_because_its_url_is_fingerprinted(): void
    {
        $event = $this->makeEvent('Cached Hero', '+3 days');
        $this->storeHeaderArtwork($event);

        // A re-upload is a new random filename, hence a new ?v= URL — so a long immutable
        // cache is safe, and repeat visits do not re-download the banner.
        $cache = (string) $this->get('/artwork/'.$event->public_code.'/header')->assertOk()->headers->get('Cache-Control');
        $this->assertStringContainsString('max-age=31536000', $cache);
        $this->assertStringContainsString('immutable', $cache);
        $this->assertStringContainsString('public', $cache);
    }
}
