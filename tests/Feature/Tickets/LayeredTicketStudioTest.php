<?php

namespace Tests\Feature\Tickets;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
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
            'id="customThemes"', 'id="customName"', 'max="40"', 'id="glassOpacity"', 'id="textToneSeg"', 'data-ttone="auto"',
            'data-ttone="white"', 'data-ttone="black"', 'id="fitSeg"', 'data-fit="cover"', 'data-fit="contain"',
            'id="pageSeg"', 'data-page="A4"', 'data-page="A3"', 'data-page="Legal"', 'id="infoEvent"', 'id="infoWhen"',
            'id="savedList"', 'id="copyCfgBtn"', 'Copy template configuration'] as $needle) {
            $this->assertStringContainsString($needle, $page, $needle.' is on the page');
        }
        // The demo's glass slider runs 0–40 with the demo's 10% default.
        $this->assertMatchesRegularExpression('#<input[^>]*id="glassOpacity"[^>]*min="0"[^>]*max="40"[^>]*value="10"#', $page);
        // The old Brief D panel is gone — one design only, no dead controls left behind. (The theme
        // preset grid keeps its id="themeGrid" container, restored on the layered rebuild.)
        foreach (['studio-top', 'id="displayForm"', 'id="backgroundUpload"', 'id="headerUpload"', 'Coming Soon'] as $gone) {
            $this->assertStringNotContainsString($gone, $page, $gone.' was replaced by the layered rebuild');
        }
        $js = file_get_contents(public_path('organizer-assets/event-theme.js'));
        $this->assertStringNotContainsString('localStorage', $js);
        // Demo elements with no server equivalent are not faked as working controls: no Stretch fit
        // (background_fit is cover|contain only) and no separate header-text tone (the server resolves
        // header text from the artwork automatically).
        $this->assertStringNotContainsString('data-fit="stretch"', $page.$js);
        $this->assertStringNotContainsString('data-tone="light"', $page.$js);
    }

    /** The layered ticket the server renders: background, glass, header art, server QR, partner line. */
    public function test_layered_preview_renders_the_full_width_ticket_with_server_qr_and_partner_line(): void
    {
        $html = $this->as($this->host)->get('/api/organizer/ticket-studio/sample-preview?class=VIP&theme=purple-stub&glass_opacity=10&background_preset=purple-night&header_preset=header-background-sunset')
            ->assertOk()->getContent();
        $this->assertStringContainsString('Sample Fest', $html);
        $this->assertStringContainsString('data-theme="purple-stub"', $html);
        $this->assertStringContainsString('VIP - ENTRY PASS', $html);
        // Layer 1: the full-page background, embedded — never linked.
        $this->assertStringContainsString('data:image/jpeg;base64,', $html, 'the preset background is embedded');
        // Layer 2: the glass veil at the demo's 10%.
        $this->assertStringContainsString('rgba(255,255,255,0.10)', $html, 'the glass layer');
        // Layer 3: the header artwork, embedded and fitted.
        $this->assertStringContainsString('max-height:180px;object-fit:cover', $html, 'the header artwork slot');
        // Dynamic info + server QR (an SVG from the server encoder, never a client QR library).
        $this->assertStringContainsString('<svg', $html, 'the server QR');
        $this->assertStringContainsString('Preview: this QR is not a ticket.', $html);
        $this->assertStringContainsString('Terms &amp; Conditions', $html);
        $this->assertStringContainsString('ADMIT ONE', $html, 'the stub strip');
        // Footer artwork + the Tickabo partner line.
        $this->assertStringContainsString('Ticketing Partner:', $html);
        $this->assertStringContainsString('Tickabo', $html);
        // Full-width A4 (190 mm usable, 10 mm margins) — never shrunk to fit the height.
        $this->assertStringContainsString('max-width:720px', $html, 'the ticket spans the usable width');
        $this->assertStringContainsString('margin: 0 10mm', $html, 'the 10 mm page margins');
        $this->assertStringNotContainsString('transform:scale', $html, 'no shrinking the ticket to fit');
        $this->assertStringNotContainsString('zoom:', $html, 'no zooming the ticket to fit');
    }

    /** A design saved earlier with glass above the demo's 0–40 slider keeps its value server-side. */
    public function test_a_saved_glass_value_above_the_slider_max_survives(): void
    {
        $admin = $this->user(Role::SUPER_ADMIN);
        $this->as($admin)->putJson("/api/admin/events/{$this->event->id}/ticket-theme",
            ['theme' => 'purple-stub', 'glass_opacity' => 60])->assertOk()
            ->assertJsonPath('data.display_options.glass_opacity', 60);
        $html = $this->as($this->host)->get("/api/organizer/events/{$this->event->id}/ticket-theme/preview")->getContent();
        $this->assertStringContainsString('rgba(255,255,255,0.60)', $html, 'the stored glass level still renders');
    }
}
