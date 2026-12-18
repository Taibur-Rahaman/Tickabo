<?php

namespace Tests\Feature\Marketplace;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Payments\Drivers\PayStationGateway;
use App\Modules\Orders\Payments\PaymentGateway;
use App\Modules\Orders\Payments\PaymentGatewayManager;
use Database\Seeders\Support\MarketplaceFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Payments\FakeGateway;
use Tests\TestCase;

/** Task 28 (OD-035): the public guest checkout page and the guest ticket lookup page (Task 22 design system). */
class GuestCheckoutPageTest extends TestCase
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

    /** A "10%" in page text or script is a pricing leak. Not applied to stylesheets (layout percentages). */
    private const FORBIDDEN_PERCENT = '/(?:10|১০)\s?%/u';

    private function event(array $types = [['name' => 'General', 'price_minor' => 50000]], string $startsIn = '+3 days', array $attrs = []): Event
    {
        $starts = now()->modify($startsIn);

        return MarketplaceFixtures::event($attrs + [
            'title' => 'Checkout Night', 'venue' => 'Test Venue, Dhaka', 'starts_at' => $starts, 'ends_at' => $starts->copy()->addHours(3),
        ], $types);
    }

    private function assertNoPricingTerms(string $text, string $where, bool $isStylesheet = false): void
    {
        foreach ($isStylesheet ? self::FORBIDDEN_PATTERNS : [...self::FORBIDDEN_PATTERNS, self::FORBIDDEN_PERCENT] as $pattern) {
            $this->assertDoesNotMatchRegularExpression($pattern, $text, "Pricing term {$pattern} found in {$where}");
        }
    }

    public function test_checkout_page_shows_the_event_its_on_sale_types_prices_and_the_buyer_form(): void
    {
        $event = $this->event([
            ['name' => 'General', 'price_minor' => 50000, 'max_per_order' => 4],
            ['name' => 'VIP', 'price_minor' => 12500000],
            ['name' => 'Guest list', 'price_minor' => 0],
            ['name' => 'Hidden tier', 'price_minor' => 70000, 'status' => TicketType::STATUS_INACTIVE],
        ]);
        $general = TicketType::query()->where('event_id', $event->id)->where('name', 'General')->sole();

        $res = $this->get('/events/'.$event->public_code.'/checkout')->assertOk();
        $this->assertStringStartsWith('text/html', (string) $res->headers->get('Content-Type'));
        $res->assertSee('Checkout Night')->assertSee('Test Venue, Dhaka')
            ->assertSeeInOrder(['Guest list', 'General', 'VIP'])   // cheapest first, like the public API
            ->assertSee('৳৫০০')->assertSee('৳১,২৫,০০০')->assertSee('ফ্রি টিকিট')
            ->assertDontSee('Hidden tier')
            ->assertSee('data-type="'.$general->id.'"', false)->assertSee('data-price="50000"', false)->assertSee('data-max="4"', false)
            ->assertSee('id="co-form"', false)
            ->assertSee('name="name"', false)->assertSee('name="phone"', false)->assertSee('name="email"', false)
            ->assertSee('data-api="'.url('/api').'"', false)
            ->assertSee('href="'.url('/tickets/lookup').'"', false)
            ->assertSee('/marketplace-assets/site.css', false)->assertSee('/marketplace-assets/guest.css', false)->assertSee('/marketplace-assets/guest.js', false);
        // Nothing asks for, or mentions, an account or a password.
        $res->assertDontSee('type="password"', false)->assertDontSee('পাসওয়ার্ড');
        // The bar's anchors lead back to the home page from here.
        $res->assertSee('href="/#events"', false)->assertSee('href="#main"', false);
    }

    public function test_pages_are_public_cookie_free_and_locked_down(): void
    {
        $event = $this->event();
        foreach (['/events/'.$event->public_code.'/checkout', '/tickets/lookup'] as $url) {
            $res = $this->get($url)->assertOk();
            $this->assertSame([], $res->headers->getCookies(), "{$url} sets no cookie");
            $csp = (string) $res->headers->get('Content-Security-Policy');
            $this->assertStringContainsString("script-src 'self'", $csp);
            $this->assertStringContainsString("style-src 'self'", $csp);
            $this->assertStringContainsString("frame-ancestors 'none'", $csp);
            $res->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Referrer-Policy', 'no-referrer');
            // That policy only works because neither page carries inline script or style.
            $html = $res->getContent();
            $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)[^>]*>/i', $html, "{$url} has an inline script");
            $this->assertDoesNotMatchRegularExpression('/<style\b|\sstyle\s*=|\son[a-z]+\s*=/i', $html, "{$url} has inline style or handlers");
            // No third-party requests.
            preg_match_all('/(?:src|href)\s*=\s*"(https?:)?\/\/([^"\/]+)/i', $html, $m);
            foreach ($m[2] as $host) {
                $this->assertSame(parse_url(url('/'), PHP_URL_HOST), preg_replace('/:\d+$/', '', $host), "{$url} references another host");
            }
        }
        $this->assertSame(0, User::query()->count());
        $this->assertSame(0, Order::query()->count(), 'opening the pages creates nothing');
    }

    public function test_no_pricing_terms_on_the_guest_pages_or_their_assets(): void
    {
        $event = $this->event([['name' => 'General', 'price_minor' => 50000], ['name' => 'Guest list', 'price_minor' => 0]]);
        $closed = $this->event([['name' => 'General', 'price_minor' => 50000, 'sold_out' => true]]);

        $this->assertNoPricingTerms($this->get('/events/'.$event->public_code.'/checkout')->assertOk()->getContent(), 'guest checkout page');
        $this->assertNoPricingTerms($this->get('/events/'.$closed->public_code.'/checkout')->assertOk()->getContent(), 'guest checkout page (sold out)');
        $this->assertNoPricingTerms($this->get('/tickets/lookup')->assertOk()->getContent(), 'guest lookup page');
        $this->assertNoPricingTerms($this->get('/tickets/lookup?code=OR-ABCDEFGHJK')->assertOk()->getContent(), 'guest lookup page (prefilled)');
        foreach (['guest.css', 'guest.js'] as $asset) {
            $this->assertNoPricingTerms((string) file_get_contents(public_path('marketplace-assets/'.$asset)), $asset, str_ends_with($asset, '.css'));
        }
        foreach (['marketplace/checkout.blade.php', 'marketplace/lookup.blade.php'] as $view) {
            $this->assertNoPricingTerms((string) file_get_contents(resource_path('views/'.$view)), $view);
        }
    }

    public function test_only_published_events_have_a_checkout_page(): void
    {
        $draft = $this->event(attrs: ['status' => Event::STATUS_DRAFT]);
        $cancelled = $this->event(attrs: ['status' => Event::STATUS_CANCELLED]);
        $this->get('/events/'.$draft->public_code.'/checkout')->assertNotFound();
        $this->get('/events/'.$cancelled->public_code.'/checkout')->assertNotFound();
        $this->get('/events/EV-ZZZZZZ/checkout')->assertNotFound();
        $this->get('/events/not-a-code/checkout')->assertNotFound();
    }

    public function test_an_event_that_is_over_or_has_nothing_to_buy_shows_no_form(): void
    {
        $over = $this->event(startsIn: '-2 days');
        $this->get('/events/'.$over->public_code.'/checkout')->assertOk()
            ->assertSee('data-co-closed', false)->assertSee('এই ইভেন্ট শেষ হয়ে গেছে')->assertDontSee('id="co-form"', false)->assertDontSee('data-type=', false);

        $soldOut = $this->event([['name' => 'General', 'price_minor' => 50000, 'sold_out' => true]]);
        $this->get('/events/'.$soldOut->public_code.'/checkout')->assertOk()
            ->assertSee('data-co-closed', false)->assertSee('সব টিকিট শেষ')->assertDontSee('id="co-form"', false);

        $later = $this->event([['name' => 'General', 'price_minor' => 50000, 'sale_starts_at' => now()->addDay()]]);
        $this->get('/events/'.$later->public_code.'/checkout')->assertOk()
            ->assertSee('এখন কেনার মতো টিকিট নেই')->assertDontSee('General')->assertDontSee('id="co-form"', false);

        // One type sold out, one on sale: the form is there and only the on-sale type can be picked.
        $mixed = $this->event([['name' => 'Early bird', 'price_minor' => 30000, 'sold_out' => true], ['name' => 'General', 'price_minor' => 50000]]);
        $html = $this->get('/events/'.$mixed->public_code.'/checkout')->assertOk()->assertSee('id="co-form"', false)->assertSee('সব টিকিট শেষ')->getContent();
        $this->assertSame(1, substr_count($html, 'data-type="'));
        $this->assertSame(1, substr_count($html, 'class="co-count"'));
    }

    public function test_checkout_page_offers_only_the_events_activated_gateways(): void
    {
        // Task 27 (OD-034): a real gateway is configured platform-wide, so an event must activate one to sell paid tickets.
        config([
            'tickabo.payments.driver' => 'paystation',
            'tickabo.payments.drivers.paystation' => [
                'class' => PayStationGateway::class, 'merchant_id' => 'test-merchant', 'password' => 'test-password-not-real',
                'base_url' => 'https://sandbox.paystation.com.bd', 'timeout_seconds' => 5,
            ],
            'tickabo.payments.drivers.testpay' => ['class' => FakeGateway::class, 'secret' => bin2hex(random_bytes(32)), 'name' => 'testpay', 'merchant_id' => 'test-tp', 'password' => 'test-tp-password-not-real'],
            'tickabo.payments.gateways.testpay' => [
                'display_name' => 'TestPay', 'driver' => true, 'class' => FakeGateway::class, 'credential_labels' => [],
                'credentials_per_mode' => true, 'sandbox_base_url' => 'https://sandbox.testpay.invalid', 'live_base_url' => 'https://live.testpay.invalid',
                'allowed_hosts' => ['sandbox.testpay.invalid', 'live.testpay.invalid'], 'production_host' => 'live.testpay.invalid', 'test_connection' => null,
            ],
        ]);
        $this->app->forgetInstance(PaymentGatewayManager::class);
        $this->app->forgetInstance(PaymentGateway::class);
        $types = [['name' => 'General', 'price_minor' => 50000], ['name' => 'Guest list', 'price_minor' => 0]];

        // None activated: the paid type cannot be picked (no silent fallback); the free one still can.
        $none = $this->event($types);
        $html = $this->get('/events/'.$none->public_code.'/checkout')->assertOk()->assertSee('data-can-pay="0"', false)
            ->assertSee('অনলাইন পেমেন্ট এখন চালু নেই')->assertDontSee('name="gateway"', false)->getContent();
        $this->assertSame(1, substr_count($html, 'class="co-count"'));
        // Only paid types and no gateway: no form at all, and the page says why (it is not "sold out").
        $paidOnly = $this->event();
        $this->get('/events/'.$paidOnly->public_code.'/checkout')->assertOk()
            ->assertSee('data-co-closed', false)->assertSee('এখন অনলাইনে কেনা যাচ্ছে না')->assertDontSee('id="co-form"', false);

        // One activated: used without asking.
        $one = $this->event($types);
        $this->offerGateways($one, 'paystation');
        $html = $this->get('/events/'.$one->public_code.'/checkout')->assertOk()->assertSee('data-can-pay="1"', false)
            ->assertSee('<input type="hidden" name="gateway" value="paystation">', false)->getContent();
        $this->assertSame(2, substr_count($html, 'class="co-count"'));

        // Two activated: the buyer chooses, by name. Nothing about the gateways beyond their names.
        $two = $this->event($types);
        $this->offerGateways($two, 'paystation', 'testpay');
        $this->get('/events/'.$two->public_code.'/checkout')->assertOk()
            ->assertSee('PayStation')->assertSee('TestPay')
            ->assertSee('type="radio" name="gateway" value="paystation"', false)->assertSee('type="radio" name="gateway" value="testpay"', false)
            ->assertDontSee('test-merchant')->assertDontSee('sandbox.paystation.com.bd');
    }

    public function test_lookup_page_has_the_code_and_email_form_and_only_prefills_a_well_formed_code(): void
    {
        $this->get('/tickets/lookup')->assertOk()
            ->assertSee('id="lk-form"', false)->assertSee('name="public_code"', false)->assertSee('name="email"', false)
            ->assertSee('data-api="'.url('/api').'"', false)->assertSee('name="robots" content="noindex"', false)
            ->assertSee('value=""', false);
        $this->get('/tickets/lookup?code=or-abcdefghjk')->assertOk()->assertSee('value="OR-ABCDEFGHJK"', false);
        // Anything else in the query string is ignored, never echoed.
        $this->get('/tickets/lookup?code='.urlencode('"><script>alert(1)</script>').'&email=someone@example.test')->assertOk()
            ->assertSee('value=""', false)->assertDontSee('alert(1)', false)->assertDontSee('someone@example.test');
    }

    public function test_home_page_buy_button_opens_the_event_page(): void
    {
        $event = $this->event();
        $this->withUnencryptedCookie('tickabo_locale', 'bn')->get('/')->assertOk()
            // P1: the home card's buy action opens the event page (it exists now); the page's own
            // buy button opens guest checkout (asserted in EventPageTest).
            // OD-046 (redesign): the design's button wording, "টিকিট কাটুন →"; same destination.
            ->assertSee('<a class="btn btn-purple btn--buy" href="'.url('/events/'.$event->public_code).'">টিকিট কাটুন →</a>', false);
        // The home page keeps its sections under the same ids, so /#events and /#organizer from other pages still land.
        $this->get('/')->assertSee('id="events"', false)->assertSee('id="organizer"', false)->assertSee('href="#events"', false);
    }
}
