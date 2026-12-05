<?php

namespace Tests\Feature\Marketplace;

use App\Modules\Events\Models\Event;
use App\Modules\Marketplace\Demo\DemoEvents;
use Database\Seeders\Support\MarketplaceFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Task 22, Phase A: the public marketplace home page at GET / (OD-033). */
class HomePageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // These tests describe the Bengali page (written when Bengali was the only language);
        // view it in Bengali. The English default is covered by LocaleSwitchTest.
        $this->withUnencryptedCookie('tickabo_locale', 'bn');
    }

    /** Organizer pricing terms must never reach a public page (owner rule, 2026-11-26). */
    private const FORBIDDEN_PATTERNS = [
        '/commission/iu',
        '/\bfees?\b/iu',
        '/কমিশন/u',
        '/(?<![\x{0980}-\x{09FF}])ফি(?![\x{0980}-\x{09FF}])/u',   // the word ফি, not syllables inside other words
        '/সার্ভিস চার্জ|প্ল্যাটফর্ম চার্জ/u',
    ];

    /**
     * A "10%" anywhere in rendered page text or script is a pricing leak. Not applied to stylesheets, where
     * percentages are layout coordinates (e.g. a gradient at "85% 10%"); CSS is still checked for the words above.
     */
    private const FORBIDDEN_PERCENT = '/(?:10|১০)\s?%/u';

    private function makePublishedEvent(string $title, string $startsIn, array $types = [['name' => 'General', 'price_minor' => 50000]], array $attrs = []): Event
    {
        $starts = now()->modify($startsIn);

        return MarketplaceFixtures::event($attrs + [
            'title' => $title,
            'venue' => 'Test Venue, Dhaka',
            'starts_at' => $starts,
            'ends_at' => $starts->copy()->addHours(3),
        ], $types);
    }

    private function assertNoMarketplacePricingTerms(string $text, string $where, bool $isStylesheet = false): void
    {
        $patterns = $isStylesheet ? self::FORBIDDEN_PATTERNS : [...self::FORBIDDEN_PATTERNS, self::FORBIDDEN_PERCENT];
        foreach ($patterns as $pattern) {
            $this->assertDoesNotMatchRegularExpression($pattern, $text, "Pricing term {$pattern} found in {$where}");
        }
    }

    private function assertNoMarketplaceSamples(TestResponse $response): void
    {
        $response->assertDontSee(DemoEvents::LABEL);
        $response->assertDontSee('নমুনা প্রিভিউ');
        foreach (DemoEvents::definitions() as $d) {
            $response->assertDontSee($d['title']);
        }
    }

    public function test_home_page_lists_published_upcoming_events_soonest_first(): void
    {
        $later = $this->makePublishedEvent('Event Later', '+9 days');
        $soonest = $this->makePublishedEvent('Event Soonest', '+2 days');
        $middle = $this->makePublishedEvent('Event Middle', '+5 days');

        $response = $this->get('/');

        $response->assertOk();
        $this->assertStringStartsWith('text/html', (string) $response->headers->get('Content-Type'));
        $response->assertSeeInOrder(['Event Soonest', 'Event Middle', 'Event Later']);
        foreach ([$soonest, $middle, $later] as $event) {
            // P1: the buy action opens the event page for the event (it exists now); the page's own buy button opens guest checkout.
            $response->assertSee('href="'.url('/events/'.$event->public_code).'"', false);
        }
        // OD-046 (redesign): one card per event in the grid; the old lead-card layout is gone.
        $this->assertSame(3, substr_count($response->getContent(), '<article class="card"'));
        $this->assertNoMarketplaceSamples($response);
    }

    public function test_draft_unpublished_cancelled_and_past_events_never_appear(): void
    {
        $this->makePublishedEvent('Visible Event', '+3 days');
        $this->makePublishedEvent('Draft Event', '+3 days', attrs: ['status' => Event::STATUS_DRAFT]);
        $this->makePublishedEvent('Cancelled Event', '+3 days', attrs: ['status' => Event::STATUS_CANCELLED]);
        $this->makePublishedEvent('Past Event', '-1 day');
        $unpublished = $this->makePublishedEvent('Unpublished Event', '+4 days');

        $this->get('/')->assertOk()->assertSee('Unpublished Event'); // warm the shared list cache
        $unpublished->forceFill(['status' => Event::STATUS_DRAFT])->save();

        $response = $this->get('/');

        $response->assertOk()->assertSee('Visible Event');
        foreach (['Draft Event', 'Cancelled Event', 'Past Event', 'Unpublished Event'] as $hidden) {
            $response->assertDontSee($hidden);
        }
    }

    public function test_home_page_uses_the_same_listing_as_the_public_api(): void
    {
        $this->makePublishedEvent('Shared Listing Event', '+6 days');
        $this->makePublishedEvent('Hidden Draft', '+6 days', attrs: ['status' => Event::STATUS_DRAFT]);

        $apiTitles = collect($this->getJson('/api/events')->assertOk()->json('data'))->pluck('title')->all();

        $this->assertSame(['Shared Listing Event'], $apiTitles);
        $this->get('/')->assertSee('Shared Listing Event')->assertDontSee('Hidden Draft');
    }

    public function test_cards_show_lowest_on_sale_price_free_tickets_and_availability(): void
    {
        $this->makePublishedEvent('Priced Event', '+3 days', [
            ['name' => 'VIP', 'price_minor' => 250000],
            ['name' => 'General', 'price_minor' => 120000],
        ]);
        $this->makePublishedEvent('Free Event', '+4 days', [['name' => 'Entry', 'price_minor' => 0]]);

        $response = $this->get('/');

        $response->assertOk()
            // OD-046 (redesign): the design's price wording, "৳ … থেকে" and "ফ্রি (রেজিস্ট্রেশন প্রয়োজন)".
            ->assertSee('৳১,২০০ <small>থেকে</small>', false)
            ->assertDontSee('৳২,৫০০')
            ->assertSee('ফ্রি <small>(রেজিস্ট্রেশন প্রয়োজন)</small>', false)
            ->assertSee('টিকিট পাওয়া যাচ্ছে');
    }

    public function test_empty_state_when_there_are_no_upcoming_events(): void
    {
        $this->makePublishedEvent('Old Event', '-2 days');

        $response = $this->get('/');

        $response->assertOk()
            ->assertSee('এখনো কোনো ইভেন্ট প্রকাশিত হয়নি')
            ->assertDontSee('<article class="card', false)
            // OD-046 (redesign): the calendar stays on the page and says the date has no events.
            ->assertSee('id="calendar"', false)
            ->assertSee('এই তারিখে কোনো ইভেন্ট নেই।')
            ->assertDontSee('data-panel="', false)
            ->assertDontSee('data-slider', false)
            ->assertSee('id="organizer"', false)
            ->assertDontSee('Old Event');
        $this->assertNoMarketplaceSamples($response);
    }

    public function test_no_pricing_terms_on_any_public_page_or_public_asset(): void
    {
        $this->makePublishedEvent('Any Event', '+3 days', [['name' => 'General', 'price_minor' => 50000]]);

        $this->assertNoMarketplacePricingTerms($this->get('/')->assertOk()->getContent(), 'GET /');
        $this->assertNoMarketplacePricingTerms($this->get('/?preview=demo')->assertOk()->getContent(), 'GET /?preview=demo');

        // OD-046: the redesigned page's own stylesheet, script and built-in pictures are public assets too.
        foreach (['site.css', 'site.js', 'icon.svg', 'home.css', 'home.js', 'artwork/default-header.svg', 'artwork/default-footer.svg', 'artwork/default-promo.svg'] as $asset) {
            $this->assertNoMarketplacePricingTerms((string) file_get_contents(public_path('marketplace-assets/'.$asset)), $asset, str_ends_with($asset, '.css'));
        }
        $this->assertNoMarketplacePricingTerms((string) file_get_contents(base_path('design-system/MASTER.md')), 'design-system/MASTER.md');
    }

    public function test_demo_preview_labels_every_ticket_as_sample_and_is_not_indexed(): void
    {
        $response = $this->get('/?preview=demo');

        $response->assertOk()
            ->assertSee('নমুনা প্রিভিউ')
            ->assertSee('<meta name="robots" content="noindex, nofollow">', false)
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $html = $response->getContent();
        $cards = substr_count($html, '<article class="card');
        $this->assertSame(count(DemoEvents::definitions()), $cards);
        $this->assertSame(0, substr_count($html, 'btn--buy" href='), 'sample cards have no purchase link');
        $this->assertSame(0, substr_count($html, '/events/EV-'), 'samples never point at real event pages');
        // Every card, and every featured gallery item, carries the label.
        $featured = min(count(DemoEvents::definitions()), \App\Modules\Marketplace\Services\HomePage::FEATURED);
        $this->assertSame($cards + $featured, substr_count($html, DemoEvents::LABEL), 'every sample carries the Sample label');
        foreach (DemoEvents::definitions() as $d) {
            $response->assertSee($d['title']);
        }
    }

    public function test_demo_preview_never_mixes_with_or_leaks_into_the_production_path(): void
    {
        $this->makePublishedEvent('Real Event', '+3 days');

        // Production path: real data only.
        $production = $this->get('/');
        $production->assertOk()->assertSee('Real Event')->assertDontSee('noindex', false);
        $this->assertNoMarketplaceSamples($production);

        // The preview shows samples only, never the real events beside them.
        $this->get('/?preview=demo')->assertOk()->assertSee(DemoEvents::LABEL)->assertDontSee('Real Event');

        // Any other preview value is the production path.
        foreach (['/?preview=1', '/?preview=Demo', '/?preview[]=demo'] as $uri) {
            $other = $this->get($uri)->assertOk()->assertSee('Real Event');
            $this->assertNoMarketplaceSamples($other);
        }

        // Switched off in config: the flag is ignored.
        config(['tickabo.marketplace.demo_preview' => false]);
        $off = $this->get('/?preview=demo')->assertOk()->assertSee('Real Event');
        $this->assertNoMarketplaceSamples($off);

        // The preview wrote nothing.
        $this->assertSame(1, Event::query()->count());
    }

    public function test_home_page_sets_no_session_cookie(): void
    {
        $this->makePublishedEvent('Cookie Check', '+3 days');

        $this->get('/')->assertOk()->assertCookieMissing(config('session.cookie'));
    }

    public function test_calendar_shows_event_days_with_counts_and_next_dates(): void
    {
        $a = $this->makePublishedEvent('Day One A', '+3 days 12:00');
        $this->makePublishedEvent('Day One B', '+3 days 15:00');
        $this->makePublishedEvent('Day Two', '+6 days 12:00');

        $response = $this->get('/');
        $dayOne = $a->starts_at->copy()->setTimezone('Asia/Dhaka')->format('Y-m-d');

        $response->assertOk()
            ->assertSee('id="calendar"', false)
            ->assertSee('data-panel="'.$dayOne.'"', false)
            ->assertSee('২টি ইভেন্ট');
        // OD-046 (redesign): one calendar, a day panel per date that has events, and every date a button.
        $html = $response->getContent();
        $this->assertSame(1, substr_count($html, 'class="cal-panel"'));
        $this->assertSame(2, substr_count($html, '<div class="cal-day" data-panel="'));
        $this->assertMatchesRegularExpression('#<button type="button" data-day="'.$dayOne.'"[^>]*class="day has[^"]*"#', $html);
    }

    public function test_cards_offer_google_and_apple_calendar_with_the_purchase_link(): void
    {
        $event = $this->makePublishedEvent('Calendar Event', '+4 days');
        $purchase = url('/events/'.$event->public_code.'/checkout'); // calendar repoint: guest checkout, not the bare event page

        $response = $this->get('/');

        $response->assertOk()
            ->assertSee(config('tickabo.marketplace.google_calendar_url').'?action=TEMPLATE', false)
            ->assertSee(rawurlencode($purchase), false)
            ->assertSee('href="'.url('/events/'.$event->public_code.'/calendar.ics').'"', false);
    }

    public function test_ics_file_carries_the_purchase_link_for_published_upcoming_events_only(): void
    {
        $event = $this->makePublishedEvent('ICS Event', '+4 days');
        $draft = $this->makePublishedEvent('ICS Draft', '+4 days', attrs: ['status' => Event::STATUS_DRAFT]);
        $past = $this->makePublishedEvent('ICS Past', '-1 day');

        $response = $this->get('/events/'.$event->public_code.'/calendar.ics');

        $response->assertOk();
        $this->assertStringStartsWith('text/calendar', (string) $response->headers->get('Content-Type'));
        $body = str_replace("\r\n ", '', $response->getContent()); // unfold RFC 5545 lines
        $this->assertStringContainsString('BEGIN:VEVENT', $body);
        $this->assertStringContainsString('SUMMARY:ICS Event', $body);
        $this->assertStringContainsString('URL:'.url('/events/'.$event->public_code.'/checkout'), $body);
        $this->assertStringContainsString('DTSTART:'.$event->starts_at->copy()->utc()->format('Ymd\THis\Z'), $body);

        $this->get('/events/'.$draft->public_code.'/calendar.ics')->assertNotFound();
        $this->get('/events/'.$past->public_code.'/calendar.ics')->assertNotFound();
        $this->get('/events/not-a-code/calendar.ics')->assertNotFound();
    }

    public function test_demo_preview_serves_sample_calendar_files_only_when_enabled(): void
    {
        $response = $this->get('/?preview=demo&ics=0');
        $response->assertOk();
        $this->assertStringStartsWith('text/calendar', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('Sample', $response->getContent());

        $this->get('/?preview=demo&ics=999')->assertOk()->assertSee('নমুনা প্রিভিউ');
        config(['tickabo.marketplace.demo_preview' => false]);
        $off = $this->get('/?preview=demo&ics=0');
        $this->assertStringStartsWith('text/html', (string) $off->headers->get('Content-Type'));
    }

    public function test_organizer_section_explains_facilities_and_has_signup_without_pricing_terms(): void
    {
        $response = $this->get('/');

        $response->assertOk()
            ->assertSee('id="organizer"', false)
            // OD-046 (redesign): the design's organizer panel. Signing up happens on /organizers (the live
            // flow, Task 25); the home page has no sample sign-up form any more.
            ->assertSee('আপনি কি ইভেন্ট আয়োজন করেন?')
            ->assertSee('নিজস্ব টিকিট ডিজাইন ও QR চেক-ইন')
            ->assertSee('<a class="btn btn-purple" href="/organizers">আয়োজক হিসেবে যোগ দিন →</a>', false);
        $this->assertSame(1, preg_match('#<section class="block wrap" id="organizer".*?</section>#s', $response->getContent(), $panel));
        $this->assertStringNotContainsString('<form', $panel[0]);
        $this->assertNoMarketplacePricingTerms($response->getContent(), 'organizer section');
    }
}
