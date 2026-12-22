<?php

namespace Tests\Feature\Marketplace;

use Carbon\CarbonImmutable;
use Database\Seeders\Support\MarketplaceFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Lang;
use Tests\TestCase;

/**
 * Brief K lane 5: homepage/card/language/misc dead buttons + UI-analysis items.
 * English is the default everywhere public, বাংলা is one visible switch away and persists
 * via the tickabo_locale cookie; cards are clickable as a whole; no dead footer links.
 */
class BriefKLane5Test extends TestCase
{
    use RefreshDatabase;

    private function event(string $title = 'Dhaka Winter Fest')
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 06:00:00', 'UTC'));

        return MarketplaceFixtures::event([
            'title' => $title,
            'venue' => 'ICCB Hall 4, Dhaka',
            'starts_at' => CarbonImmutable::parse('2026-12-12 13:30:00', 'UTC'),
            'ends_at' => CarbonImmutable::parse('2026-12-12 16:30:00', 'UTC'),
        ], [['name' => 'General', 'price_minor' => 50000]]);
    }

    public function test_homepage_card_title_links_to_event_and_footer_has_no_dead_contact_support(): void
    {
        $event = $this->event();
        $html = $this->get('/')->assertOk()->getContent();

        // Whole-card click: the title link stretches over the card (home.css .card-link::after).
        $this->assertStringContainsString(
            '<a class="card-link" href="'.url('/events/'.$event->public_code).'">Dhaka Winter Fest</a>',
            $html
        );
        $css = file_get_contents(public_path('marketplace-assets/home.css'));
        $this->assertStringContainsString('.card .card-link::after', $css);
        // No duplicated title on the blank gradient poster (card + calendar links only).
        $this->assertMatchesRegularExpression('/class="poster poster--p\d" aria-hidden="true"><\/span>/', $html);
        $this->assertSame(2, substr_count($html, '>Dhaka Winter Fest</a>'));
        // Footer Contact/Support only scrolled to FAQ: removed, FAQ stays.
        $this->assertStringNotContainsString('>Contact</a>', $html);
        $this->assertStringNotContainsString('>Support</a>', $html);
        // Subscribe button has visible text, not icon-only.
        $this->assertStringContainsString('<span>Subscribe</span>', $html);
        // Calendar grammar: never "1 events".
        $this->assertStringNotContainsString('1 events', $html);
        // FAQ logical order: buy before pay.
        $this->assertLessThan(strpos($html, 'How do I pay for a ticket?'), strpos($html, 'How do I buy a ticket?'));
    }

    public function test_event_checkout_events_lookup_scanner_default_english_with_visible_switch(): void
    {
        $event = $this->event();
        // Brief M2: signed-out /scanner redirects; with staff flag the shell is EN default.
        $this->get('/scanner')->assertRedirect('/login?tab=staff&next=/scanner');
        $scannerHtml = $this->withUnencryptedCookie('tickabo_staff_shell', '1')->get('/scanner')->assertOk()->getContent();
        $this->assertStringContainsString('<html lang="en">', $scannerHtml);
        $this->assertStringContainsString('Sign in', $scannerHtml);
        foreach ([
            '/events/'.$event->public_code => 'Book tickets',
            '/events/'.$event->public_code.'/checkout' => 'Choose tickets',
            '/events' => 'All events',
            '/tickets/lookup' => 'Find your tickets',
            '/organizers' => 'Why Tickabo',
        ] as $url => $english) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('<html lang="en">', $html, $url);
            $this->assertStringContainsString($english, $html, $url);
            $this->assertStringContainsString('data-locale-switch="bn"', $html, $url.' switch');
            $this->assertStringContainsString('lang="bn">বাংলা</a>', $html, $url.' switch label');
        }
    }

    public function test_lang_query_and_cookie_render_bengali_and_switch_back(): void
    {
        $event = $this->event();
        $html = $this->get('/events/'.$event->public_code.'?lang=bn')->assertOk()->getContent();
        $this->assertStringContainsString('<html lang="bn">', $html);
        $this->assertStringContainsString('টিকিট কিনুন', $html);
        $this->assertStringContainsString('data-locale-switch="en"', $html);

        // The switch persists: cookie carries বাংলা to the next page.
        $html = $this->withUnencryptedCookie('tickabo_locale', 'bn')
            ->get('/events/'.$event->public_code.'/checkout')->assertOk()->getContent();
        $this->assertStringContainsString('টিকিট বেছে নিন', $html);

        // ?lang=en wins over a Bengali cookie for that request.
        $html = $this->withUnencryptedCookie('tickabo_locale', 'bn')
            ->get('/events/'.$event->public_code.'?lang=en')->assertOk()->getContent();
        $this->assertStringContainsString('<html lang="en">', $html);
        $this->assertStringContainsString('Book tickets', $html);
    }

    public function test_header_view_tickets_and_footer_links_have_real_destinations(): void
    {
        $event = $this->event();
        foreach (['/events/'.$event->public_code, '/events/'.$event->public_code.'/checkout'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('href="/#events">View tickets</a>', $html, $url);
            $this->assertStringNotContainsString('href="#events"', $html, $url);
            $this->assertStringNotContainsString('href="#calendar"', $html, $url);
            $this->assertStringNotContainsString('href="#faq"', $html, $url);
            $this->assertStringContainsString('href="/tickets/lookup"', $html, $url);
        }
    }

    public function test_event_page_no_description_state_and_checkout_date_shown_once(): void
    {
        $event = $this->event();
        $html = $this->get('/events/'.$event->public_code)->assertOk()->getContent();
        $this->assertStringContainsString('The organizer has not added a description', $html);

        $html = $this->get('/events/'.$event->public_code.'/checkout')->assertOk()->getContent();
        // Datebox poster shows the date; the repeated text line is gone without artwork.
        $this->assertStringNotContainsString('class="card-when"', $html);
        $this->assertStringContainsString('placeholder="e.g. 01712345678"', $html);
        // Signed-in prefill wiring is present; guest flow unchanged.
        $this->assertStringContainsString('/panel-assets/session.js?v=', $html);
        $guest = file_get_contents(public_path('marketplace-assets/guest.js'));
        $this->assertStringContainsString('function prefill(form)', $guest);
    }

    public function test_account_collapse_toggle_registered_early_and_scripts_cache_busted(): void
    {
        $js = file_get_contents(public_path('panel-assets/session.js'));
        // The delegated collapse handler is registered before the session logic, so a later
        // failure cannot leave the button dead.
        $this->assertLessThan(strpos($js, 'const DB_NAME'), strpos($js, 'data-sidebar-collapse'));
        $html = $this->get('/account')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#/panel-assets/session\.js\?v=[0-9a-f]{16}#', $html);
        $this->assertMatchesRegularExpression('#/panel-assets/nav\.js\?v=[0-9a-f]{16}#', $html);
    }

    public function test_public_lang_files_have_identical_keys(): void
    {
        $en = Lang::get('public', [], 'en');
        $bn = Lang::get('public', [], 'bn');
        $enKeys = array_keys($en); $bnKeys = array_keys($bn); sort($enKeys); sort($bnKeys);
        $this->assertSame($enKeys, $bnKeys);
        foreach ($en as $key => $value) {
            $this->assertNotSame('', trim((string) $value), "en public.{$key}");
            $this->assertNotSame('', trim((string) $bn[$key]), "bn public.{$key}");
        }
    }

    public function test_demo_home_has_no_dead_disabled_signup_form(): void
    {
        $html = $this->get('/?preview=demo')->assertOk()->getContent();
        $this->assertStringContainsString('<html lang="en">', $html);
        $this->assertStringNotContainsString('disabled aria-describedby="signup-note"', $html);
        $this->assertStringContainsString('href="/organizers#signup"', $html);
    }
}
