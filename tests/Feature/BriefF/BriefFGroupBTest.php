<?php

namespace Tests\Feature\BriefF;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use Carbon\CarbonImmutable;
use Database\Seeders\Support\MarketplaceFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Brief F GROUP B — theme / Studio / public pages (points 2, 3, 4, 5, 22, 23).
 *
 * Point 3 is verify-only: the theme-fix's six defects are already covered by
 * ThemePageFixTest + LayeredTicketStudioTest, which this file re-runs by reference
 * (see the report); no new point-3 behaviour is built here.
 */
final class BriefFGroupBTest extends TestCase
{
    use RefreshDatabase;

    private User $host;

    private Event $event;

    private TicketType $type;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $org = $this->organizer('Wave Org');
        [$this->event, , $this->type] = $this->publishedEvent($org);
        $this->event->forceFill(['title' => 'Dhaka Winter Music Night'])->save();
        $this->host = $this->user(Role::ORGANIZER, $org->id);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    private function freezeClock(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 06:00:00', 'UTC'));
    }

    private function publicEvent(array $types, array $attrs = []): Event
    {
        $starts = now()->addDays(5);

        return MarketplaceFixtures::event($attrs + [
            'title' => 'Group B Night',
            'venue' => 'Test Venue, Dhaka',
            'starts_at' => $starts,
            'ends_at' => $starts->copy()->addHours(3),
        ], $types);
    }

    // ------------------------------------------------------------------ point 2: organizer Events cards

    public function test_organizer_event_list_carries_cover_and_ticket_summary(): void
    {
        $this->type->forceFill(['sold_quantity' => 7, 'total_quantity' => 100])->save();
        TicketType::create(['event_id' => $this->event->id, 'name' => 'VIP', 'price_minor' => 250000,
            'currency' => 'BDT', 'total_quantity' => 50, 'max_per_order' => 10, 'status' => 'on_sale']);

        $row = $this->as($this->host)->getJson('/api/organizer/events')->assertOk()
            ->json('data.0');

        // No upload yet, and the event is published: no cover URL (the public artwork URL
        // 404s for a draft, and there is nothing to show here at all).
        $this->assertNull($row['artwork_header_url']);
        $this->assertSame(['General', 'VIP'], $row['ticket_summary']['types']);
        $this->assertSame(50000, $row['ticket_summary']['price_min_minor']);
        $this->assertSame(250000, $row['ticket_summary']['price_max_minor']);
        $this->assertSame(150, $row['ticket_summary']['capacity']);
        $this->assertSame(7, $row['ticket_summary']['sold']);
    }

    public function test_organizer_event_card_thumb_is_never_the_full_title_text(): void
    {
        $js = file_get_contents(public_path('organizer-assets/dashboard.js'));
        $this->assertStringNotContainsString("el('span', { class: 'event-thumb', 'aria-hidden': 'true', text: e.title })", $js,
            'the thumb no longer repeats the event title');
        $this->assertStringContainsString('event-thumb--img', $js, 'a cover image fills the thumb when one exists');
        $this->assertStringContainsString('event-thumb--none', $js, 'a placeholder tile fills the thumb otherwise');
        $this->assertStringContainsString("text: 'Theme'", $js, 'the card offers the Studio (Theme) directly');
        $css = file_get_contents(public_path('organizer-assets/dashboard.css'));
        $this->assertStringContainsString('.event-thumb--img img', $css);
        $this->assertStringContainsString('.event-thumb--none', $css);
    }

    // ------------------------------------------------------------------ point 4: Events filters

    public function test_events_page_has_status_and_date_filters_at_the_top(): void
    {
        $blade = file_get_contents(resource_path('views/organizer-dashboard.blade.php'));
        $this->assertStringContainsString('id="eventsFilter"', $blade);
        $this->assertStringContainsString('id="eventsStatusFilter"', $blade);
        $this->assertStringContainsString('<option value="published">Published</option>', $blade);
        $this->assertStringContainsString('<option value="draft">Draft</option>', $blade);
        $this->assertStringContainsString('id="eventsDateFilter"', $blade);
        $this->assertStringContainsString('type="date"', $blade);

        $js = file_get_contents(public_path('organizer-assets/dashboard.js'));
        $this->assertStringContainsString('eventMatchesFilters', $js);
        $this->assertStringContainsString("S.eventFilter.status = $('eventsStatusFilter').value", $js);
        $this->assertStringContainsString("S.eventFilter.date = $('eventsDateFilter').value", $js);
    }

    // ------------------------------------------------------------------ point 5: Studio, real event

    public function test_all_five_ready_made_themes_preview_the_real_event_not_sample_fest(): void
    {
        foreach (['purple-stub', 'purple-full', 'maroon-gold', 'red-black', 'white-red'] as $theme) {
            $html = $this->as($this->host)
                ->get("/api/organizer/events/{$this->event->id}/ticket-theme/preview?class=General&theme={$theme}")
                ->assertOk()->getContent();
            $this->assertStringContainsString('Dhaka Winter Music Night', $html, "theme {$theme} shows the real event");
            $this->assertStringNotContainsString('Sample Fest', $html, "theme {$theme} never shows Sample Fest");
            $this->assertStringContainsString('<svg', $html, "theme {$theme} renders the server QR");
            $this->assertStringContainsString('Ticketing Partner:', $html, "theme {$theme} keeps the partner line");
            // The ADMIT ONE strip belongs to the stub header; the banner layout
            // (purple-full) has no strip by design, so it is asserted only for stub themes.
            if ((config("ticket_themes.themes.{$theme}.layout") ?? 'stub') === 'stub') {
                $this->assertStringContainsString('ADMIT ONE', $html, "theme {$theme} keeps the ADMIT ONE strip");
            }
        }
    }

    public function test_studio_left_panel_scrolls_independently_while_the_preview_stays_fixed(): void
    {
        $css = file_get_contents(public_path('organizer-assets/event-theme.css'));
        $this->assertStringContainsString('body.editing .stage-col { position: sticky; top: 16px; align-self: start; }', $css,
            'the preview column sticks in edit mode');
        $this->assertStringContainsString('body.editing .panels-col { position: sticky; top: 16px; align-self: start; max-height: calc(100vh - 32px); overflow-y: auto;', $css,
            'the left panel has its own scroll area in edit mode');
        $this->assertStringContainsString('body.editing .panels-col { position: static; max-height: none; overflow-y: visible; }', $css,
            'the stacked layout scrolls normally');
    }

    // ------------------------------------------------------------------ point 22: public event page + checkout

    public function test_event_page_hero_is_an_image_not_a_purple_block(): void
    {
        // Point 22(a): the upload option exists in BOTH places already (base OD-046):
        // organizer side, inside the event (Pictures tab, header slot); admin side, the
        // home-page editor's "One event's own images" picker. Group B's new work is the
        // hero display; this test pins the upload options so a later change cannot drop one.
        $orgBlade = file_get_contents(resource_path('views/organizer-dashboard.blade.php'));
        $this->assertStringContainsString('Header artwork', $orgBlade);
        $this->assertStringContainsString('Event page hero image', $orgBlade);
        $adminJs = file_get_contents(public_path('admin-assets/homepage.js'));
        $this->assertStringContainsString("'/admin/events/'", $adminJs);
        $this->assertStringContainsString("'/artwork/'", $adminJs);
        $this->assertStringContainsString("header: 'Header artwork'", $adminJs);

        $event = $this->publicEvent([['name' => 'General', 'price_minor' => 50000]]);
        $html = $this->get('/events/'.$event->public_code)->assertOk()->getContent();

        // No event upload: the site's header picture is the hero (never a solid colour).
        // Item 31 (§N11): the hero div now carries ev-hero--img, which reserves the box
        // at first paint — the exact class attribute is 'ev-hero ev-hero--img'.
        $this->assertStringContainsString('class="ev-hero ev-hero--img"', $html);
        $this->assertStringContainsString('marketplace-assets/artwork/default-header.svg', $html);
        $this->assertStringNotContainsString('ev-hero--none', $html);

        // With an event header upload, the hero is the event's own image.
        $event->forceFill(['artwork_header_path' => 'event-artwork/'.$event->id.'/header/'.str_repeat('a', 32).'.webp'])->save();
        $html = $this->get('/events/'.$event->public_code)->assertOk()->getContent();
        $this->assertStringContainsString('/artwork/'.$event->public_code.'/header?v=', $html);
    }

    public function test_event_and_checkout_pages_use_the_redesign_system_font_stack(): void
    {
        $css = file_get_contents(public_path('marketplace-assets/site.css'));
        $this->assertStringContainsString('.page-event, .page-checkout { --f-text: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Noto Sans", "Hind Siliguri", sans-serif;', $css,
            'the redesign file\'s only non-Hind font is the system stack; Hind stays as the Bengali fallback, no CDN');
        $this->assertStringNotContainsString('fonts.googleapis', $css);

        $checkout = $this->get('/events/'.$this->publicEvent([['name' => 'General', 'price_minor' => 50000]])->public_code.'/checkout')
            ->assertOk()->getContent();
        $this->assertStringContainsString('<body class="page-checkout">', $checkout);
    }

    public function test_event_page_and_checkout_hide_sold_counts_and_show_remaining_only_when_low(): void
    {
        // Brief L EV-05 supersedes Brief F point 22(c): no exact sold counts in public,
        // and an exact remaining count only when stock is low.
        $event = $this->publicEvent([
            ['name' => 'General', 'price_minor' => 50000, 'total' => 100],
            ['name' => 'VIP', 'price_minor' => 250000, 'total' => 50],
        ]);
        TicketType::query()->where('event_id', $event->id)->where('name', 'General')
            ->update(['sold_quantity' => 7]);
        TicketType::query()->where('event_id', $event->id)->where('name', 'VIP')
            ->update(['sold_quantity' => 42]);

        foreach (['/events/'.$event->public_code, '/events/'.$event->public_code.'/checkout'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('7 sold', $html, $url);
            $this->assertStringNotContainsString('93 left', $html, $url);
            $this->assertStringContainsString('Only 8 left', $html, $url);
        }
    }

    public function test_checkout_cap_is_explained_once_and_low_stock_shows_only_left(): void
    {
        // Brief L CO-08 supersedes the per-type cap hints: one cap line for the page,
        // and a per-type line only for low stock. The stepper max still binds.
        $byCategory = $this->publicEvent([['name' => 'General', 'price_minor' => 50000, 'max_per_order' => 4]]);
        $html = $this->get('/events/'.$byCategory->public_code.'/checkout')->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'One order can hold up to 10 tickets'));
        $this->assertStringContainsString('data-max="4"', $html);
        $byStock = $this->publicEvent([['name' => 'General', 'price_minor' => 50000, 'total' => 3, 'max_per_order' => 10]]);
        $this->get('/events/'.$byStock->public_code.'/checkout')->assertOk()
            ->assertSee('Only 3 left');
    }

    public function test_checkout_shows_a_per_line_breakdown_not_just_a_total(): void
    {
        $event = $this->publicEvent([['name' => 'General', 'price_minor' => 50000]]);
        $html = $this->get('/events/'.$event->public_code.'/checkout')->assertOk()->getContent();
        $this->assertStringContainsString('id="co-breakdown"', $html);
        $this->assertStringContainsString('id="co-lines"', $html);
        $this->assertStringContainsString('id="co-subtotal"', $html);
        $this->assertStringContainsString('No tickets picked yet', $html); // Brief L CO-09 server-rendered empty state
        $this->assertStringContainsString('id="co-total"', $html);

        $js = file_get_contents(public_path('marketplace-assets/guest.js'));
        $this->assertStringContainsString('function renderBreakdown()', $js, 'the breakdown is rendered per picked category');
        $this->assertStringContainsString("li.className = 'co-line'", $js);
    }

    public function test_ticket_type_can_be_renamed_before_any_sale_but_not_after(): void
    {
        $base = "/api/organizer/events/{$this->event->id}/ticket-types/{$this->type->id}";

        // The "Viiip" case: 0 sold, 0 reserved — the organizer fixes the name in the UI.
        $this->as($this->host)->patchJson($base, ['name' => 'VIP'])->assertOk()
            ->assertJsonPath('data.name', 'VIP');
        $this->assertSame('VIP', $this->type->fresh()->name);

        // Once tickets are sold, the name is frozen: issued tickets read it live.
        $this->type->forceFill(['sold_quantity' => 1])->save();
        $this->as($this->host)->patchJson($base, ['name' => 'VVIP'])->assertUnprocessable();
        $this->assertSame('VIP', $this->type->fresh()->name);
    }

    public function test_organizer_edit_form_offers_the_name_field(): void
    {
        $blade = file_get_contents(resource_path('views/organizer-dashboard.blade.php'));
        $this->assertStringContainsString('id="typeEditName"', $blade);
        $js = file_get_contents(public_path('organizer-assets/dashboard.js'));
        $this->assertStringContainsString("if (name !== type.name) body.name = name;", $js);
    }

    // ------------------------------------------------------------------ point 23: hide when not live

    public function test_not_live_categories_are_hidden_and_only_sold_out_is_shown(): void
    {
        $this->freezeClock();
        $event = $this->publicEvent([
            ['name' => 'Goribss', 'price_minor' => 100],
            ['name' => 'VVIP', 'price_minor' => 100, 'sale_starts_at' => now()->subDays(9), 'sale_ends_at' => now()->subDay()],   // বিক্রি বন্ধ
            ['name' => 'Super Goribs', 'price_minor' => 200, 'sale_starts_at' => CarbonImmutable::parse('2026-12-09 04:00:00', 'UTC')],   // বিক্রি শুরু ৯ ডিসেম্বর
            ['name' => 'Gone', 'price_minor' => 300, 'sold_out' => true],   // genuinely sold out
        ]);

        $page = $this->get('/events/'.$event->public_code)->assertOk();
        $page->assertSee('Goribss')->assertSee('Gone')->assertSee('Sold out')
            ->assertDontSee('VVIP')->assertDontSee('Super Goribs')
            ->assertDontSee('Sales closed')->assertDontSee('Sales open');

        $api = collect($this->getJson('/api/events/'.$event->public_code.'/ticket-types')->assertOk()->json('data'))->pluck('name')->all();
        $this->assertSame(['Goribss', 'Gone'], $api);

        $checkout = $this->get('/events/'.$event->public_code.'/checkout')->assertOk();
        $checkout->assertSee('Goribss')->assertSee('Gone')->assertDontSee('VVIP')->assertDontSee('Super Goribs');
    }

    public function test_a_category_with_no_stock_before_its_sale_starts_is_not_sold_out(): void
    {
        $this->freezeClock();
        $event = $this->publicEvent([
            ['name' => 'Later', 'price_minor' => 50000, 'total' => 10, 'sale_starts_at' => now()->addDays(2)],
        ]);
        TicketType::query()->where('event_id', $event->id)->update(['sold_quantity' => 10]);

        // No stock, but the sale never opened: hidden, and the event still says when it opens.
        $this->get('/events/'.$event->public_code)->assertOk()
            ->assertSee('data-state="opens_later"', false)
            ->assertDontSee('Later')
            ->assertDontSee('টিকিট শেষ');
    }
}
