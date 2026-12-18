<?php

namespace Tests\Feature\Tickets;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Services\EntryPassBuilder;
use App\Modules\Tickets\Themes\TicketThemes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\TicketPageReader;
use Tests\TestCase;

/**
 * Phase 6 (Brief D): the Ticket Studio's server side — the event dropdown rules, the live draft preview,
 * Sample Fest, background presets, the admin-only Terms & Conditions, the custom theme builder colours,
 * and a per-category save that really applies to the tickets bought in that category. Every right is
 * checked server-side; no existing authorization is widened or narrowed.
 */
final class TicketStudioTest extends TestCase
{
    use RefreshDatabase;

    private User $host;

    private User $admin;

    private Event $event;

    private TicketType $general;

    private TicketType $vip;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $org = $this->organizer('Wave Org');
        [$this->event, , $this->general] = $this->publishedEvent($org);
        $this->vip = TicketType::create(['event_id' => $this->event->id, 'name' => 'VIP', 'price_minor' => 250000, 'currency' => 'BDT',
            'total_quantity' => 10, 'max_per_order' => 10, 'status' => 'on_sale']);
        $this->host = $this->user(Role::ORGANIZER, $org->id);
        $this->admin = $this->user(Role::SUPER_ADMIN);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    // DECISION-5 (Brief E fix): theme saves go through the admin endpoint — the organizer
    // PUT refuses everyone without the `events.theme` grant. Same ThemeSave path, same body.
    private function saveTheme(array $body)
    {
        return $this->as($this->admin)->putJson("/api/admin/events/{$this->event->id}/ticket-theme", $body);
    }

    public function test_event_dropdown_lists_only_the_organizers_own_active_and_upcoming_events(): void
    {
        $own = $this->event->organizer_id;
        $past = Event::create(['organizer_id' => $own, 'title' => 'Old Gig', 'venue' => 'X', 'timezone' => 'Asia/Dhaka',
            'starts_at' => now()->subDays(20), 'ends_at' => now()->subDays(20)->addHours(4), 'status' => Event::STATUS_PUBLISHED]);
        $cancelled = Event::create(['organizer_id' => $own, 'title' => 'Cancelled', 'venue' => 'X', 'timezone' => 'Asia/Dhaka',
            'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHours(4), 'status' => Event::STATUS_CANCELLED]);
        $draft = Event::create(['organizer_id' => $own, 'title' => 'Next Draft', 'venue' => 'X', 'timezone' => 'Asia/Dhaka',
            'starts_at' => now()->addDays(40), 'ends_at' => now()->addDays(40)->addHours(4), 'status' => Event::STATUS_DRAFT]);
        [$foreign] = $this->publishedEvent($this->organizer('Someone Else'));

        $ids = array_column($this->as($this->host)->getJson('/api/organizer/ticket-studio/events')->assertOk()->json('data'), 'id');
        $this->assertContains($this->event->id, $ids);
        $this->assertContains($draft->id, $ids, 'an upcoming draft is being prepared: it is listed');
        $this->assertNotContains($past->id, $ids, 'finished events are not listed');
        $this->assertNotContains($cancelled->id, $ids, 'cancelled events are not listed');
        $this->assertNotContains($foreign->id, $ids, 'never another organizer\'s events');

        // A brand-new organizer with no events gets an empty list (the page then shows Sample Fest only).
        $fresh = $this->user(Role::ORGANIZER, $this->organizer('Empty')->id);
        $this->as($fresh)->getJson('/api/organizer/ticket-studio/events')->assertOk()->assertExactJson(['data' => []]);
        // A customer has no organizer scope: empty list, and no Sample Fest preview.
        $customer = $this->user(Role::CUSTOMER);
        $this->as($customer)->getJson('/api/organizer/ticket-studio/events')->assertOk()->assertExactJson(['data' => []]);
        $this->as($customer)->get('/api/organizer/ticket-studio/sample-preview', ['Accept' => 'application/json'])->assertForbidden();

        // Admin side: every active/upcoming event, behind the events.theme grant.
        $admin = $this->user(Role::SUPER_ADMIN);
        $adminIds = array_column($this->as($admin)->getJson('/api/admin/ticket-studio/events')->assertOk()->json('data'), 'id');
        $this->assertContains($foreign->id, $adminIds);
        $this->assertNotContains($cancelled->id, $adminIds);
        $this->as($this->user(Role::ADMIN))->getJson('/api/admin/ticket-studio/events')->assertForbidden();
        $this->as($this->host)->getJson('/api/admin/ticket-studio/events')->assertForbidden();
    }

    public function test_sample_fest_previews_any_draft_with_presets_and_stores_nothing(): void
    {
        $before = DB::table('events')->count();
        $html = $this->as($this->host)->get('/api/organizer/ticket-studio/sample-preview?class=VIP&theme=red-black&glass_opacity=30&background_preset=purple-night&header_preset=header-background-sunset')
            ->assertOk()->getContent();
        $this->assertStringContainsString('Sample Fest', $html);
        $this->assertStringContainsString('data-theme="red-black"', $html);
        $this->assertSame(['VIP - ENTRY PASS - 1 of 1'], TicketPageReader::lines($html, 'pill'));
        $this->assertSame(0.3, TicketPageReader::shape($html, 'veil')['opacity'], 'the draft glass level');
        $this->assertCount(1, TicketPageReader::images($html, 'background'), 'the preset background is embedded');
        $this->assertCount(1, TicketPageReader::images($html, 'header'), 'and so is the preset header artwork');
        $this->assertStringContainsString('6:00 PM (Asia/Dhaka)', $html, 'the sample starts at 6 PM Dhaka time');
        // Brief I: the page says it is a preview, and which of its values are samples.
        $this->assertSame([\App\Modules\Tickets\Render\TicketPageComposer::PREVIEW_LABEL], TicketPageReader::lines($html, 'label'));
        // Sample Fest is no event: it has no category, so there is no price and no gate to show — never a made-up one.
        $this->assertSame(['TK-PREVIEW00', array_values(array_filter(TicketPageReader::lines($html, 'grid.value'), fn ($v) => str_contains($v, 'Asia/Dhaka')))[0], 'OR-PREVIEW00', '—', 'Sample Holder · 01XXXXXXXXX', '—'],
            TicketPageReader::lines($html, 'grid.value'));
        $this->assertSame($before, DB::table('events')->count(), 'Sample Fest is never stored');
        $this->as($this->host)->get('/api/organizer/ticket-studio/sample-preview?background_preset=../../.env', ['Accept' => 'application/json'])->assertUnprocessable();
        $this->as($this->host)->get('/api/organizer/ticket-studio/sample-preview?theme=custom&primary=red&accent=%23000000', ['Accept' => 'application/json'])->assertUnprocessable();
    }

    /** Brief G item 4 (§D): the Sample Fest preview overlays the demo's header lines on the artwork. */
    public function test_sample_preview_overlays_demo_header_lines_with_numbering(): void
    {
        $html = $this->as($this->host)->get('/api/organizer/ticket-studio/sample-preview?class=General&theme=purple-stub')
            ->assertOk()->getContent();
        $this->assertSame(['Sample Fest'], TicketPageReader::lines($html, 'title'), 'the title is a header line, on the artwork');
        $this->assertSame(['SEASON 01'], TicketPageReader::lines($html, 'season'));
        $this->assertSame(['A night under the lights'], TicketPageReader::lines($html, 'tagline'));
        $this->assertSame(['Artist One • Artist Two'], TicketPageReader::lines($html, 'artists'));
        $this->assertSame(['GENERAL - ENTRY PASS - 1 of 1'], TicketPageReader::lines($html, 'pill'), 'one sample ticket: 1 of 1');
        $this->assertSame(['TICKET NO.', 'TK-PREVIEW00'], TicketPageReader::lines($html, 'stub.ticket-no'));
        $this->assertCount(1, TicketPageReader::lines($html, 'date-pill'));
        // The sample starts 30 days out at 6 PM Dhaka time: short date only, no time or timezone.
        $short = mb_strtoupper(now('Asia/Dhaka')->addDays(30)->format('M j').' • '.now('Asia/Dhaka')->addDays(30)->format('Y'));
        $this->assertStringContainsString($short, $html);

        // The Ticket-info fields replace the sample lines, preview-only, nothing stored.
        $over = $this->as($this->host)->get('/api/organizer/ticket-studio/sample-preview?class=General&sample_season=WINTER+02&sample_tagline=Test+night&sample_artists=Solo+Act')
            ->assertOk()->getContent();
        $this->assertStringContainsString('WINTER 02', $over);
        $this->assertStringContainsString('Test night', $over);
        $this->assertStringContainsString('Solo Act', $over);
        $this->assertStringNotContainsString('SEASON 01', $over);
        $this->assertStringNotContainsString('A night under the lights', $over);
        $this->assertStringNotContainsString('Artist One', $over);
        // Over-long values are rejected, not silently cut.
        $this->as($this->host)->get('/api/organizer/ticket-studio/sample-preview?sample_tagline='.str_repeat('x', 121), ['Accept' => 'application/json'])->assertUnprocessable();
    }

    public function test_live_draft_preview_shows_unsaved_edits_and_writes_nothing(): void
    {
        $stored = $this->event->fresh()->ticket_theme_colors;
        $html = $this->as($this->host)->get("/api/organizer/events/{$this->event->id}/ticket-theme/preview?class=VIP&theme=maroon-gold&glass_opacity=40")
            ->assertOk()->getContent();
        $this->assertStringContainsString('data-theme="maroon-gold"', $html);
        $this->assertStringContainsString('VIP - ENTRY PASS', $html);
        $fresh = $this->event->fresh();
        $this->assertSame($stored, $fresh->ticket_theme_colors, 'a preview never saves');
        $this->assertNull($fresh->ticket_theme);
        // Without a theme in the query it is the saved design, as before.
        $this->assertStringContainsString('data-theme="purple-full"', $this->as($this->host)->get("/api/organizer/events/{$this->event->id}/ticket-theme/preview?class=VIP")->getContent());
        // The draft preview has the same rights as the saved one: another organizer gets 403.
        $other = $this->user(Role::ORGANIZER, $this->organizer('Other')->id);
        $this->as($other)->get("/api/organizer/events/{$this->event->id}/ticket-theme/preview?theme=red-black", ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_a_per_category_save_really_applies_to_tickets_bought_in_that_category(): void
    {
        $this->saveTheme(['theme' => 'red-black', 'class' => 'VIP'])->assertOk();
        $this->saveTheme(['theme' => 'white-red', 'class' => 'Premium'])->assertOk();
        $this->saveTheme(['theme' => 'maroon-gold', 'class' => 'General'])->assertOk()
            ->assertJsonPath('data.class_designs.VIP.theme', 'red-black')
            ->assertJsonPath('data.class_designs.Premium.theme', 'white-red')
            ->assertJsonPath('data.class_designs.General.theme', 'maroon-gold');

        $buyer = $this->user(Role::CUSTOMER);
        $order = app(OrderService::class)->create($buyer, [$this->general->id => 1, $this->vip->id => 2]);
        $this->payCallback($order)->assertOk();
        $tickets = Ticket::query()->where('order_id', $order->id)->get();
        foreach ($tickets as $t) {
            $expected = $t->ticket_type_id === $this->vip->id ? 'red-black' : 'maroon-gold';
            $this->assertSame($expected, $t->theme_snapshot['theme']['key'], 'the category\'s saved design is frozen on its ticket');
        }
        // And the PDF draws each page in its own category's design; "N of M" counts the whole order.
        $pass = app(EntryPassBuilder::class)->forOrder($order->fresh());
        $this->assertSame('maroon-gold', $pass->theme['key']);
        $looks = array_map(fn ($t) => $t->look['theme']['key'] ?? $pass->theme['key'], $pass->tickets);
        $this->assertSame(['maroon-gold', 'red-black', 'red-black'], $looks);
        $pdf = $this->as($buyer)->get('/api/orders/'.$order->public_code.'/tickets.pdf')->assertOk()->getContent();
        $pages = (new \Tests\Support\PdfReader($pdf))->pages();
        $this->assertCount(3, $pages);
        foreach (['GENERAL - ENTRY PASS - 1 of 3', 'VIP - ENTRY PASS - 2 of 3', 'VIP - ENTRY PASS - 3 of 3'] as $i => $line) {
            $this->assertStringContainsString($line, $pages[$i]['text']);
        }
        $this->assertStringContainsString(\Tests\Support\PdfReader::fill('#6B0F1A'), $pages[0]['content'], 'General page: Maroon & Gold primary');
        $this->assertStringContainsString(\Tests\Support\PdfReader::fill('#B91C1C'), $pages[1]['content'], 'VIP page: Red & Black primary');
        $single = app(OrderService::class)->create($this->user(Role::CUSTOMER), [$this->general->id => 1]);
        $this->payCallback($single)->assertOk();
        $this->assertStringContainsString('GENERAL - ENTRY PASS - 1 of 1',
            (new \Tests\Support\PdfReader((string) $this->as(User::find($single->user_id))->get('/api/orders/'.$single->public_code.'/tickets.pdf')->getContent()))->pages()[0]['text']);
    }

    public function test_custom_theme_builder_colours_are_validated_saved_and_rendered_with_readable_text(): void
    {
        $body = ['theme' => 'custom', 'primary' => '#123456', 'accent' => '#ffaa00', 'layout' => 'stub', 'border' => '#00ff00',
            'page_bg' => '#101010', 'grid_bg' => '#fafafa', 'terms_bg' => '#202060', 'pill_bg' => '#ee1111', 'accent2' => '#0000aa', 'class' => 'VIP'];
        $this->saveTheme($body)->assertOk()
            ->assertJsonPath('data.class_designs.VIP.grid_bg', '#FAFAFA')
            ->assertJsonPath('data.class_designs.VIP.border', '#00FF00');
        $vip = TicketThemes::forEvent($this->event->fresh(), 'VIP');
        $this->assertSame(['#00FF00', '#101010', '#FAFAFA', '#202060', '#EE1111', '#0000AA'],
            [$vip['border'], $vip['page_bg'], $vip['grid_bg'], $vip['terms_bg'], $vip['pill_bg'], $vip['strip_to']]);
        $this->assertSame('dark', $vip['page'], 'a dark custom page');
        $this->assertSame('light', $vip['grid'], 'a light info box gets dark text');
        $this->assertSame('dark', $vip['terms'], 'a dark terms box gets light text');
        $html = $this->as($this->host)->get("/api/organizer/events/{$this->event->id}/ticket-theme/preview?class=VIP")->getContent();
        $this->assertSame(['#FAFAFA', '#000000'], [TicketPageReader::shape($html, 'grid')['fill'], TicketPageReader::ink($html, 'grid.value')], 'info box: readable text, never white on white');
        $this->assertSame(['#202060', '#FFFFFF'], [TicketPageReader::shape($html, 'terms')['fill'], TicketPageReader::ink($html, 'terms.item')], 'terms box: readable text');
        $this->assertSame('#00FF00', TicketPageReader::shape($html, 'grid.outline')['stroke']);
        $this->assertSame('#EE1111', TicketPageReader::shape($html, 'pill')['fill'], 'the custom pill colour');
        // Built-in themes carry none of the custom keys (they render exactly as before).
        $this->assertArrayNotHasKey('grid_bg', TicketThemes::resolve('purple-stub', null));
        $this->saveTheme(['theme' => 'custom', 'primary' => '#123456', 'accent' => '#ffaa00', 'grid_bg' => 'white'])
            ->assertUnprocessable();
    }

    public function test_terms_are_edited_by_an_admin_only_and_printed_on_the_ticket(): void
    {
        // The organizer has no terms route at all and is told it cannot edit them.
        $this->as($this->host)->putJson("/api/organizer/events/{$this->event->id}/ticket-terms", ['terms' => 'x'])->assertNotFound();
        $this->as($this->host)->putJson("/api/admin/events/{$this->event->id}/ticket-terms", ['terms' => 'x'])->assertForbidden();
        $this->as($this->host)->getJson("/api/organizer/events/{$this->event->id}/ticket-theme")->assertOk()->assertJsonPath('data.can_edit_terms', false);
        $this->as($this->user(Role::ADMIN))->putJson("/api/admin/events/{$this->event->id}/ticket-terms", ['terms' => 'x'])->assertForbidden();

        $admin = $this->user(Role::SUPER_ADMIN);
        $this->as($admin)->putJson("/api/admin/events/{$this->event->id}/ticket-terms", ['terms' => "No re-entry.\n\n  Bring your ID.  \n"])->assertOk()
            ->assertJsonPath('data.can_edit_terms', true)
            ->assertJsonPath('data.terms', "No re-entry.\nBring your ID.");
        $html = $this->as($this->host)->get("/api/organizer/events/{$this->event->id}/ticket-theme/preview")->getContent();
        $this->assertSame(['No re-entry.', 'Bring your ID.'], TicketPageReader::lines($html, 'terms.item'));
        $this->assertStringNotContainsString('Age limit: 16+', $html, 'the event terms replace the standard ones');

        $buyer = $this->user(Role::CUSTOMER);
        $order = app(OrderService::class)->create($buyer, [$this->general->id => 1]);
        $this->payCallback($order)->assertOk();
        $text = (new \Tests\Support\PdfReader($this->as($buyer)->get('/api/orders/'.$order->public_code.'/tickets.pdf')->getContent()))->pages()[0]['text'];
        $this->assertStringContainsString('No re-entry.', $text);
        $this->assertStringContainsString('Bring your ID.', $text);

        $this->as($admin)->putJson("/api/admin/events/{$this->event->id}/ticket-terms", ['terms' => ''])->assertOk()->assertJsonPath('data.terms', null);
        $this->as($admin)->putJson("/api/admin/events/{$this->event->id}/ticket-terms", ['terms' => str_repeat("t\n", 31)])->assertUnprocessable();
    }

    public function test_background_presets_are_admin_only_and_go_through_the_upload_pipeline(): void
    {
        $this->as($this->host)->postJson("/api/organizer/events/{$this->event->id}/ticket-theme/background/preset", ['preset' => 'sunset'])->assertNotFound();
        $this->as($this->host)->postJson("/api/admin/events/{$this->event->id}/ticket-theme/background/preset", ['preset' => 'sunset'])->assertForbidden();
        $admin = $this->user(Role::SUPER_ADMIN);
        $this->as($admin)->postJson("/api/admin/events/{$this->event->id}/ticket-theme/background/preset", ['preset' => 'nope'])->assertUnprocessable();
        $this->as($admin)->postJson("/api/admin/events/{$this->event->id}/ticket-theme/background/preset", ['preset' => 'sunset', 'class' => 'VIP'])
            ->assertCreated()->assertJsonPath('data.class_backgrounds', ['VIP']);
        $path = TicketThemes::classBackgroundPath($this->event->fresh()->ticket_theme_colors, 'VIP');
        $this->assertNotNull($path);
        $this->assertMatchesRegularExpression('#^ticket-backgrounds/'.$this->event->id.'/[A-Za-z0-9]{32}\.png$#', $path, 're-encoded under a random name');
        $this->assertTrue(Storage::disk('local')->exists($path));
        $this->assertNull(TicketThemes::backgroundPath($this->event->fresh()->ticket_theme_colors), 'General has none');
    }

    public function test_the_studio_page_is_preview_first_and_ships_no_dead_controls(): void
    {
        // PATCH-13: the panel shell renders its sections empty for anonymous visitors, so the
        // Studio markup is only served to a signed-in request — fetch as the organizer host.
        $html = $this->as($this->host)->get('/organizer/ticket-studio')->assertOk()->getContent();
        $this->assertStringContainsString('name="tickabo-event" content=""', $html);
        $page = $this->as($this->host)->get("/organizer/events/{$this->event->id}/theme")->assertOk()->getContent();
        // Brief E follow-up item 5 (layered rebuild): the edit panels are a div.panels-col, closed on entry.
        $this->assertMatchesRegularExpression('#<div class="panels-col" id="editPanel"[^>]*\bhidden\b#', $page, 'the edit panels are closed on entry');
        $this->assertMatchesRegularExpression('#<section id="termsBox"[^>]*\bhidden\b#', $page, 'the terms editor starts hidden (admin only)');
        foreach (['eventSelect', 'eventSelectEdit', 'topClass', 'editBtn', 'exitEditBtn', 'fullPreviewBtn', 'printBtn', 'saveDesignBtn', 'copyCfgBtn', 'addClassBtn', 'saveClassCustom', 'classList', 'termsSaveBtn', 'termsStandardBtn', 'printNowBtn', 'printCloseBtn', 'customForm', 'themeBtns', 'customThemes', 'bgPresets', 'bgDropZone', 'bgFile', 'bgReset', 'bgClear', 'orgPreview', 'headFile', 'headReset', 'glassOpacity', 'textToneSeg', 'headToneSeg', 'fitSeg', 'pageSeg', 'savedList', 'infoEventSelect', 'infoName', 'infoPhone', 'infoTicket', 'infoOrder', 'infoSeason', 'infoTagline', 'infoArtists'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $page);
        }
        // Brief I: no sample field for what the event itself decides — the category and the date always
        // show the real data, so those two inputs are gone.
        foreach (['infoClass', 'infoDate'] as $id) {
            $this->assertStringNotContainsString('id="'.$id.'"', $page);
        }
        $js = file_get_contents(public_path('organizer-assets/event-theme.js'));
        // Every button on the page is wired to a handler — directly, or through the null-safe on()
        // helper (one missing element must not drop the rest of the wiring).
        foreach (['editBtn', 'exitEditBtn', 'fullPreviewBtn', 'printBtn', 'saveDesignBtn', 'copyCfgBtn', 'addClassBtn', 'termsSaveBtn', 'termsStandardBtn', 'printNowBtn', 'printCloseBtn'] as $id) {
            $this->assertTrue(
                str_contains($js, "\$('{$id}').addEventListener") || str_contains($js, "on('{$id}',")
                || str_contains($js, "{$id}.dataset.wired"), // Brief K: print modal wired once
                $id.' is wired'
            );
        }
        foreach (["'/ticket-studio/events'", "'/ticket-studio/sample-preview?class='", "'/background/preset'", "'/ticket-terms'", 'Sample Fest'] as $needle) {
            $this->assertStringContainsString($needle, $js);
        }
        // The console sidebar (shared with the dashboards) marks Seating / Coupons / Promotions as
        // Coming Soon; the Studio itself ships no Coming Soon placeholder.
        $studio = (string) preg_replace('#<aside class="sidebar".*?</aside>#s', '', $page);
        $this->assertStringNotContainsString('Coming Soon', $studio);
        $this->assertStringNotContainsString('Coming Soon', $js);
        $this->assertStringNotContainsString('localStorage', $js);
        // The five theme thumbnails exist and map 1:1 to the five themes.
        foreach (array_keys(TicketThemes::builtIn()) as $key) {
            $this->assertFileExists(public_path(ltrim((string) TicketThemes::previewUrl($key), '/')), $key);
        }
    }
}
