<?php

namespace Tests\Feature\Tickets;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Tickets\EntryPass\EntryPassBackdrop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\QrImageReader;
use Tests\Support\TicketPageReader;
use Tests\TestCase;

/**
 * Brief E follow-up items 5–6 (group B): the Ticket Studio rebuilt to the owner-approved "Layered
 * Ticket" demo, same-to-same — same panels, same order, same controls — wired to the real backend,
 * and the layered ticket the server renders (one background, glass layer, header artwork, server QR,
 * "Ticketing Partner: Tickabo", full-width A4, never shrunk). No demo data anywhere.
 */
final class LayeredTicketStudioTest extends TestCase
{
    use RefreshDatabase;

    private User $host;

    private Event $event;

    private TicketType $general;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $org = $this->organizer('Wave Org');
        [$this->event, , $this->general] = $this->publishedEvent($org);
        $this->host = $this->user(Role::ORGANIZER, $org->id);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    /** Panels follow the demo's order, with the demo's controls, in English. */
    public function test_studio_panels_follow_the_layered_demo_order(): void
    {
        $page = $this->as($this->host)->get("/organizer/events/{$this->event->id}/theme")->assertOk()->getContent();
        $headings = ['Event &amp; category', 'Page customise', '01 — Page Background', '02 — Theme &amp; Glass Effect',
            '03 — Header Artwork', '04 — Page Size', 'Ticket info', '05 — Print &amp; Save'];
        $pos = -1;
        foreach ($headings as $h) {
            $at = strpos($page, $h);
            $this->assertNotFalse($at, $h.' is on the page');
            $this->assertGreaterThan($pos, $at, $h.' comes after the previous panel');
            $pos = $at;
        }
        // The demo's controls, in the demo's places.
        foreach (['id="orgPreview"', 'id="bgPresets"', 'id="bgDropZone"', 'id="bgReset"', 'id="bgClear"', 'id="themeBtns"',
            'id="customThemes"', 'id="customName"', 'id="customBorder"', 'id="customPageBg"', 'id="customWashInk"',
            'id="customHeadBg"', 'id="customGridBg"', 'id="customCardInk"', 'id="customTermsBg"', 'id="customTermsInk"',
            'id="customPillBg"', 'max="40"', 'id="glassOpacity"', 'id="textToneSeg"', 'data-ttone="auto"',
            'data-ttone="white"', 'data-ttone="black"', 'id="headToneSeg"', 'data-htone="auto"', 'data-htone="light"',
            'data-htone="dark"', 'id="fitSeg"', 'data-fit="cover"', 'data-fit="contain"', 'data-fit="stretch"',
            'id="pageSeg"', 'data-page="A4"', 'data-page="A3"', 'data-page="Legal"', 'id="infoEventSelect"',
            'id="infoName"', 'id="infoPhone"', 'id="infoTicket"', 'id="infoOrder"', 'id="infoSeason"', 'id="infoTagline"', 'id="infoArtists"',
            'id="savedList"', 'id="copyCfgBtn"', 'Copy template configuration'] as $needle) {
            $this->assertStringContainsString($needle, $page, $needle.' is on the page');
        }
        // Brief I: the demo's "Class / pass" and "Date & venue" sample fields are gone — the preview is the
        // real ticket page, so the category and the date always show the event's own data.
        foreach (['id="infoClass"', 'id="infoDate"'] as $gone) {
            $this->assertStringNotContainsString($gone, $page, $gone.' was removed: real data only');
        }
        // The demo's glass slider runs 0–40 with the demo's 10% default.
        $this->assertMatchesRegularExpression('#<input[^>]*id="glassOpacity"[^>]*min="0"[^>]*max="40"[^>]*value="10"#', $page);
        // The old Brief D panel is gone — one design only, no dead controls left behind. (The theme
        // preset grid keeps its id="themeGrid" container, restored on the layered rebuild.)
        // The console sidebar (shared with the dashboards) still marks Seating / Coupons /
        // Promotions as Coming Soon, so the check runs on the Studio content only, sidebar stripped.
        $studio = (string) preg_replace('#<aside class="sidebar".*?</aside>#s', '', $page);
        foreach (['studio-top', 'id="displayForm"', 'id="backgroundUpload"', 'id="headerUpload"', 'Coming Soon'] as $gone) {
            $this->assertStringNotContainsString($gone, $studio, $gone.' was replaced by the layered rebuild');
        }
        $js = file_get_contents(public_path('organizer-assets/event-theme.js'));
        $this->assertStringNotContainsString('localStorage', $js);
        // No fixed-size labels anywhere in the Studio UI — the demo has none (the designer specs stay
        // in the API's asset_specs, not on the page).
        foreach (['1400×560', '1400×100', '1600×1000', '2480×3508'] as $size) {
            $this->assertStringNotContainsString($size, $page.$js, $size.' is not shown in the Studio');
        }
    }

    /** The layered ticket the server renders: background, glass, header art, server QR, partner line. */
    public function test_layered_preview_renders_the_full_width_ticket_with_server_qr_and_partner_line(): void
    {
        $html = $this->as($this->host)->get('/api/organizer/ticket-studio/sample-preview?class=VIP&theme=purple-stub&glass_opacity=10&background_preset=purple-night&header_preset=header-background-sunset')
            ->assertOk()->getContent();
        $this->assertStringContainsString('Sample Fest', $html);
        $this->assertStringContainsString('data-theme="purple-stub"', $html);
        $this->assertSame(['VIP - ENTRY PASS - 1 of 1'], TicketPageReader::lines($html, 'pill'));
        // Layer 1: the full-page background, embedded — never linked — over the whole page.
        $this->assertCount(1, TicketPageReader::images($html, 'background'), 'the preset background is embedded');
        $this->assertEqualsWithDelta([0.0, 0.0, 595.28, 841.89], TicketPageReader::box($html, 'background'), 0.01, 'the background covers the entire page');
        // The preview carries the background as an embedded image — the Studio reads it back for the
        // current-background thumbnail (a stored background has no public URL of its own). This is the
        // exact pattern event-theme.js extractBgThumb() uses.
        $this->assertMatchesRegularExpression('/<image data-part="background"[^>]*\shref="(data:image\/[a-z]+;base64,[A-Za-z0-9+\/=]+)"/', $html, 'the Studio can read the background back');
        $this->assertStringContainsString('/<image data-part="background"[^>]*\\shref="(data:image\\/[a-z]+;base64,[A-Za-z0-9+\\/=]+)"/', (string) file_get_contents(public_path('organizer-assets/event-theme.js')));
        // Layer 2: the glass veil at the demo's 10%, over the ticket area.
        $this->assertSame(['#FFFFFF', 0.1], [TicketPageReader::shape($html, 'veil')['fill'], TicketPageReader::shape($html, 'veil')['opacity']], 'the glass layer');
        // Layer 3: the header artwork, embedded, on the background — no solid panel behind it, no
        // separate title band below it: the title is a header line.
        $this->assertCount(1, TicketPageReader::images($html, 'header'), 'the header artwork');
        $this->assertSame([], TicketPageReader::shapes($html, 'header'), 'no solid header panel hides the background');
        $this->assertSame(['Sample Fest'], TicketPageReader::lines($html, 'title'), 'the overlaid header');
        // Dynamic info + server QR (the server's own QR image, never a client QR library).
        $qrs = TicketPageReader::images($html, 'qr');
        $this->assertCount(2, $qrs, 'the stub QR and the terms QR');
        $this->assertSame('TICKABO-PREVIEW-NOT-A-TICKET', QrImageReader::decode($qrs[0]), 'the preview QR is a marker, never a credential');
        $this->assertSame([\App\Modules\Tickets\Render\TicketPageComposer::PREVIEW_LABEL], TicketPageReader::lines($html, 'label'));
        $this->assertSame(['Terms & Conditions'], TicketPageReader::lines($html, 'terms.heading'));
        $this->assertSame(['ADMIT ONE'], TicketPageReader::lines($html, 'stub.admit'), 'the stub strip');
        // Footer strip + the Tickabo partner line.
        $this->assertSame(['Ticketing Partner: ', 'Tickabo'], TicketPageReader::lines($html, 'partner'));
        // Full-width A4 (190 mm usable, 10 mm margins) — never shrunk to fit the height.
        [$left, $top, $right, $bottom] = TicketPageReader::bounds($html, 'veil');
        $this->assertEqualsWithDelta([28.35, 28.35, 566.93, 813.54], [$left, $top, $right, $bottom], 0.01, 'the ticket spans the usable width, inside 10 mm margins');
        $this->assertStringNotContainsString('transform:scale', $html, 'no shrinking the ticket to fit');
        $this->assertStringNotContainsString('zoom:', $html, 'no zooming the ticket to fit');
    }

    /** Stretch fit fills the page exactly — the HTML preview and the PDF backdrop alike. */
    public function test_stretch_fit_fills_the_page_exactly(): void
    {
        $html = $this->as($this->host)->get('/api/organizer/ticket-studio/sample-preview?class=General&theme=purple-stub&background_fit=stretch&background_preset=purple-night&header_preset=header-background-sunset')
            ->assertOk()->getContent();
        $this->assertEqualsWithDelta([0.0, 0.0, 595.28, 841.89], TicketPageReader::box($html, 'background'), 0.01, 'the page background stretches to the page');
        // The header image stretches too: it is placed exactly on its slot, not cover-cropped past it.
        [$l, $t, $r, $b] = TicketPageReader::bounds($html, 'header.outline');
        $this->assertEqualsWithDelta([$l, $t, $r - $l, $b - $t], TicketPageReader::box($html, 'header'), 0.01, 'the header image stretches too');
        // The PDF backdrop stretches as well (same fit value, no crop).
        $flat = EntryPassBackdrop::flatten($this->pngBytes(400, 200, 30, 60, 120), 'stretch');
        $this->assertNotNull($flat);
        $img = imagecreatefromstring($flat);
        $this->assertSame(EntryPassBackdrop::WIDTH_PX, imagesx($img));
        $this->assertSame(EntryPassBackdrop::HEIGHT_PX, imagesy($img));
    }

    /** The header-text tone is its own control: light/dark force the header text, Auto measures the art. */
    public function test_header_text_tone_light_and_dark_change_the_header_text(): void
    {
        // Dark page + light tone = white header text.
        $html = $this->as($this->host)->get('/api/organizer/ticket-studio/sample-preview?theme=custom&primary=%237C3AED&accent=%23A855F7&page_bg=%231E0A38&header_text_tone=light')
            ->assertOk()->getContent();
        $this->assertSame('#FFFFFF', TicketPageReader::ink($html, 'title'), 'light tone on a dark page');
        // Light page + dark tone = black header text.
        $html = $this->as($this->host)->get('/api/organizer/ticket-studio/sample-preview?theme=custom&primary=%237C3AED&accent=%23A855F7&page_bg=%23FFFFFF&header_text_tone=dark')
            ->assertOk()->getContent();
        $this->assertSame('#000000', TicketPageReader::ink($html, 'title'), 'dark tone on a light page');
        // An invalid tone is rejected, never rendered.
        $this->as($this->host)->get('/api/organizer/ticket-studio/sample-preview?theme=custom&primary=%237C3AED&accent=%23A855F7&header_text_tone=bright')
            ->assertUnprocessable();
    }

    /** The custom theme's four text colours render — and a colour that fails contrast falls back. */
    public function test_custom_theme_text_colours_render_guarded(): void
    {
        $admin = $this->user(Role::SUPER_ADMIN);
        $this->as($admin)->putJson("/api/admin/events/{$this->event->id}/ticket-theme", [
            'theme' => 'custom', 'primary' => '#7C3AED', 'accent' => '#A855F7', 'accent2' => '#2563EB',
            'page_bg' => '#FFFFFF', 'wash_ink' => '#111827', 'head_bg' => '#7C3AED',
            'grid_bg' => '#FFFFFF', 'card_ink' => '#111827', 'terms_bg' => '#2E1065', 'terms_ink' => '#FFFFFF',
        ])->assertOk()
            ->assertJsonPath('data.theme.page_fg', '#111827')
            ->assertJsonPath('data.theme.card_ink', '#111827')
            ->assertJsonPath('data.theme.terms_ink', '#FFFFFF')
            ->assertJsonPath('data.theme.head_bg', '#7C3AED');
        $html = $this->as($this->host)->get("/api/organizer/events/{$this->event->id}/ticket-theme/preview")->assertOk()->getContent();
        // Main text: the hand-picked #111827 on a white page (passes 4.5:1).
        $this->assertSame('#111827', TicketPageReader::ink($html, 'notice'), 'the custom main text colour');
        $this->assertSame('#111827', TicketPageReader::ink($html, 'grid.value'), 'the custom info-box text');
        $this->assertSame('#FFFFFF', TicketPageReader::ink($html, 'terms.item'), 'the custom terms text');
        // Header box: the hand-picked background, with the header text on it.
        $this->assertSame('#7C3AED', TicketPageReader::shape($html, 'header')['fill'], 'the custom header box background');
        // A hand-picked main text that fails contrast on its box falls back to the readable colour.
        $this->as($admin)->putJson("/api/admin/events/{$this->event->id}/ticket-theme", [
            'theme' => 'custom', 'primary' => '#7C3AED', 'accent' => '#A855F7',
            'page_bg' => '#FFFFFF', 'wash_ink' => '#EEEEEE',
        ])->assertOk()->assertJsonPath('data.theme.page_fg', '#000000');
    }

    /**
     * Ticket-info fields change only the preview — never a real ticket, never the event. Brief I: a sample
     * is accepted only where real data cannot exist before a sale (name, phone, ticket ID, order ID); the
     * category and the date are the event's own and cannot be overridden.
     */
    public function test_ticket_info_fields_change_only_the_preview(): void
    {
        $before = $this->event->fresh()->getAttributes();
        $html = $this->as($this->host)->get('/api/organizer/ticket-studio/sample-preview?class=General&sample_name=Ayesha&sample_phone=01711111111&sample_ticket=TK-TEST123&sample_order=OR-TEST123&sample_date=10%20Dec%202026&sample_class=VIP')
            ->assertOk()->getContent();
        $values = TicketPageReader::lines($html, 'grid.value');
        $this->assertSame(['TK-TEST123', 'OR-TEST123', 'Ayesha · 01711111111'], [$values[0], $values[2], $values[4]], 'the holder is "Name · phone" on one line');
        $this->assertStringNotContainsString('TK-PREVIEW00', $html, 'the sample Ticket ID is replaced');
        // The old sample_date / sample_class are no longer read: the date and the category are real data.
        $this->assertStringNotContainsString('10 Dec 2026', $html, 'a made-up date never shows on the preview');
        $this->assertStringContainsString('(Asia/Dhaka)', $values[1], 'the date cell shows the event\'s own date');
        $this->assertSame(['GENERAL - ENTRY PASS - 1 of 1'], TicketPageReader::lines($html, 'pill'), 'the class pill is the category being previewed');
        $this->assertSame($before, $this->event->fresh()->getAttributes(), 'nothing was stored');
        // An over-long value is rejected, never rendered.
        $this->as($this->host)->get('/api/organizer/ticket-studio/sample-preview?sample_name='.str_repeat('x', 121))->assertUnprocessable();
    }

    /** The preview stays fixed while the long left panel scrolls (owner instruction 2026-12-09). */
    public function test_preview_stays_fixed_while_the_left_panel_scrolls(): void
    {
        $css = file_get_contents(public_path('organizer-assets/event-theme.css'));
        $this->assertStringContainsString('body.editing .stage-col { position: sticky; top: 16px; align-self: start; }', $css, 'the preview column sticks in edit mode');
        $this->assertStringContainsString('body.editing .stage-col { position: static; }', $css, 'the stacked layout scrolls normally');
    }

    /** Brief G item 2 (§B): the admin Studio is a dedicated editor layout — viewport-locked shell,
     *  left panel scrolls on its own, right preview fixed in place (its own pane scroll only). */
    public function test_admin_studio_is_a_dedicated_editor_layout(): void
    {
        $css = file_get_contents(public_path('organizer-assets/event-theme.css'));
        // Desktop only: at ≤900px the console stacks and the page scrolls normally.
        $this->assertStringContainsString('@media (min-width: 901px)', $css, 'the dedicated layout is desktop-only');
        $this->assertStringContainsString('body.editing.studio-admin .console { height: 100vh; height: 100dvh; }', $css, 'the console shell locks to the viewport in admin edit mode');
        $this->assertStringContainsString('body.editing.studio-admin .pages.studio-pages { flex: 1; min-height: 0; display: flex; flex-direction: column; }', $css, 'the Studio pages fill the shell below the topbar');
        $this->assertStringContainsString('body.editing.studio-admin .layout { flex: 1; min-height: 0; grid-template-rows: minmax(0, 1fr); align-items: stretch; }', $css, 'the grid row is pinned to the shell height so both columns stretch to it and scroll inside it (the base align-items: start + auto row would let tall columns overflow the locked shell instead)');
        $this->assertStringContainsString('body.editing.studio-admin .stage-col { position: static; max-height: none; min-height: 0; overflow-y: auto; scrollbar-gutter: stable; }', $css, 'the preview column is fixed in place with its own scroll area');
        $this->assertStringContainsString('body.editing.studio-admin .panels-col,', $css, 'the left panel shares the independent-scroll rule');
        // The shared sticky rules stay for the organizer placement until item 3 rebuilds it.
        $this->assertStringContainsString('body.editing .panels-col { position: sticky; top: 16px; align-self: start; max-height: calc(100vh - 32px); overflow-y: auto; scrollbar-gutter: stable; }', $css, 'the shared sticky rules are untouched');
    }

    private function pngBytes(int $w, int $h, int $r, int $g, int $b): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, $r, $g, $b));
        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return $bytes;
    }

    /** A design saved earlier with glass above the demo's 0–40 slider keeps its value server-side. */
    public function test_a_saved_glass_value_above_the_slider_max_survives(): void
    {
        $admin = $this->user(Role::SUPER_ADMIN);
        $this->as($admin)->putJson("/api/admin/events/{$this->event->id}/ticket-theme",
            ['theme' => 'purple-stub', 'glass_opacity' => 60])->assertOk()
            ->assertJsonPath('data.display_options.glass_opacity', 60);
        $html = $this->as($this->host)->get("/api/organizer/events/{$this->event->id}/ticket-theme/preview")->getContent();
        $this->assertSame(0.6, TicketPageReader::shape($html, 'veil')['opacity'], 'the stored glass level still renders');
    }
}
