<?php

namespace Tests\Feature\Tickets;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Organizer event theme page (Ticket Studio) defects, live-observed 2026-12-09 and fixed 2026-12-09:
 *
 *  1. OLD THEME — the page was a bare history.css page with no sidebar. It now renders the Brief E
 *     console shell (sidebar + top bar) like the other panel pages.
 *  2. ORGANIZER SAVE OFFERED (DECISION-5) — a stale cached Studio script showed the full editor with
 *     both save controls. The blade now renders them hidden + disabled for organizers (the blade is
 *     served fresh, so this holds even while a browser still runs a cached script), and the server
 *     still refuses an organizer theme PUT with 403 + audit. Brief G item 3 opened the EDITOR to
 *     organizers (Edit design button visible + enabled, same panels + fixed preview as the admin
 *     side) while keeping save admin-only — see OrganizerStudioEditorTest.
 *  3. BROKEN TICKET PREVIEW — the preview box was an empty dark bar: the stale script threw on
 *     element ids the blade no longer has, the boot died and loadPreview() never ran. The Studio
 *     CSS/JS now carry a cache-busting stamp, and the script no longer throws on a missing element.
 *  4. "No connection." banner — the same boot death. Network failures now return status 0 and the
 *     boot retries once; the boot's independent calls run in parallel.
 *  5. EMPTY DROPDOWNS — the selects had no options until the boot chain finished. Their first
 *     options are now server-rendered with the page.
 *  6. "Back to preview" dead — the stale script never wired #exitEditBtn. The current script wires
 *     it, and the wiring is null-safe so one missing element cannot drop the rest.
 */
final class ThemePageFixTest extends TestCase
{
    use RefreshDatabase;

    private User $host;

    private User $admin;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $org = $this->organizer('Wave Org');
        [$this->event] = $this->publishedEvent($org);
        $this->host = $this->user(Role::ORGANIZER, $org->id);
        $this->admin = $this->user(Role::SUPER_ADMIN);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    // ------------------------------------------------------------------ defect 1: console shell

    public function test_organizer_page_renders_the_console_shell(): void
    {
        $html = $this->panelPage('/organizer/events/'.$this->event->id.'/theme', $this->host)->assertOk()->getContent();

        $this->assertStringContainsString('class="sidebar"', $html);
        $this->assertStringContainsString('class="topbar"', $html);
        $this->assertStringContainsString('id="consoleSignOut"', $html);
        $this->assertStringContainsString('id="topName"', $html);
        $this->assertStringContainsString('id="sideName"', $html);
        $this->assertStringContainsString('Ticket Studio', $html);
        // The Studio link is the current page in the organizer nav.
        $this->assertStringContainsString('href="/organizer#studio" data-page="studio" aria-current="page"', $html);
    }

    public function test_admin_page_renders_the_admin_console_shell(): void
    {
        $html = $this->panelPage('/admin/events/'.$this->event->id.'/theme', $this->admin)->assertOk()->getContent();

        $this->assertStringContainsString('class="sidebar"', $html);
        $this->assertStringContainsString('href="/admin#studio" data-page="studio" aria-current="page"', $html);
        $this->assertStringContainsString('Admin Ticket Design Studio. Sign in with a Super Admin account', $html);
    }

    public function test_anonymous_page_is_the_login_shell_only(): void
    {
        $html = $this->get('/organizer/events/'.$this->event->id.'/theme')->assertOk()->getContent();

        $this->assertStringContainsString('Sign-in', $html);
        $this->assertStringNotContainsString('id="eventSelect"', $html);
        $this->assertStringNotContainsString('class="sidebar"', $html);
    }

    // ------------------------------------------------------- defects 2 + 3 + 6: versioned assets

    public function test_studio_assets_carry_a_cache_busting_stamp(): void
    {
        $html = $this->panelPage('/organizer/events/'.$this->event->id.'/theme', $this->host)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/event-theme\.js\?v=[0-9a-f]{16}/', $html);
        $this->assertMatchesRegularExpression('/event-theme\.css\?v=[0-9a-f]{16}/', $html);
        $this->assertStringNotContainsString('/organizer-assets/event-theme.js" defer', $html);
        $this->assertStringNotContainsString('/organizer-assets/event-theme.css"', $html);
    }

    // ------------------------------------------------------------------ defect 2: DECISION-5 gating

    public function test_organizer_page_hides_and_disables_the_save_controls(): void
    {
        $html = $this->panelPage('/organizer/events/'.$this->event->id.'/theme', $this->host)->assertOk()->getContent();

        // Brief G item 3: the organizer EDITOR is open — Edit design is visible and enabled, the
        // same panels + fixed preview as the admin side. Only the SAVE controls stay blocked.
        preg_match('/<button[^>]*id="editBtn"[^>]*>/', $html, $edit);
        $this->assertNotEmpty($edit, 'Edit design button missing');
        $this->assertStringNotContainsString('hidden', $edit[0]);
        $this->assertStringNotContainsString('disabled', $edit[0]);

        preg_match('/<button[^>]*id="saveDesignBtn"[^>]*>/', $html, $save);
        $this->assertNotEmpty($save, 'Save template button missing');
        $this->assertStringContainsString('hidden', $save[0]);
        $this->assertStringContainsString('disabled', $save[0]);

        preg_match('/<button[^>]*type="submit"[^>]*>Apply custom theme<\/button>/', $html, $apply);
        $this->assertNotEmpty($apply, 'Apply custom theme button missing');
        $this->assertStringContainsString('disabled', $apply[0]);

        $this->assertStringContainsString('The Tickabo team sets the ticket designs', $html);
        $this->assertStringContainsString('nothing you change here is saved', $html);
    }

    public function test_admin_page_keeps_the_save_controls_enabled(): void
    {
        $html = $this->panelPage('/admin/events/'.$this->event->id.'/theme', $this->admin)->assertOk()->getContent();

        preg_match('/<button[^>]*id="editBtn"[^>]*>/', $html, $edit);
        $this->assertNotEmpty($edit, 'Edit design button missing');
        $this->assertStringNotContainsString('disabled', $edit[0]);

        preg_match('/<button[^>]*id="saveDesignBtn"[^>]*>/', $html, $save);
        $this->assertNotEmpty($save, 'Save template button missing');
        $this->assertStringNotContainsString('disabled', $save[0]);
        $this->assertStringContainsString('Preview mode — only the ticket is shown.', $html);
    }

    /** Brief G item 4 (§D): the Ticket-info panel offers season / tagline / artists as preview-only fields. */
    public function test_ticket_info_panel_offers_season_tagline_and_artists_fields(): void
    {
        $html = $this->panelPage('/organizer/events/'.$this->event->id.'/theme', $this->host)->assertOk()->getContent();
        foreach (['infoSeason', 'infoTagline', 'infoArtists'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $html, $id.' field missing from the Ticket-info panel');
        }
        $js = file_get_contents(public_path('organizer-assets/event-theme.js'));
        foreach (['sample_season', 'sample_tagline', 'sample_artists'] as $param) {
            $this->assertStringContainsString($param, $js, $param.' is never sent to the preview');
        }
    }

    // ------------------------------------------- Brief G item 2 (§B): dedicated admin editor layout

    public function test_admin_page_carries_the_dedicated_editor_marker_and_keeps_every_section(): void
    {
        $html = $this->panelPage('/admin/events/'.$this->event->id.'/theme', $this->admin)->assertOk()->getContent();

        $this->assertStringContainsString('<body class="studio-admin">', $html, 'admin placement is marked for the dedicated editor layout');
        // Every section and control stays: the layout change moves nothing out of the Studio.
        foreach (['01 — Page Background', '02 — Theme &amp; Glass Effect', '03 — Header Artwork', '04 — Page Size',
            'Ticket info', '05 — Print &amp; Save', 'id="editPanel"', 'id="previewBox"', 'id="saveDesignBtn"',
            'id="fullPreviewBtn"', 'id="printBtn"', 'id="copyCfgBtn"'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle.' is still on the admin Studio page');
        }
    }

    public function test_organizer_page_does_not_carry_the_admin_editor_marker(): void
    {
        $html = $this->panelPage('/organizer/events/'.$this->event->id.'/theme', $this->host)->assertOk()->getContent();

        $this->assertStringNotContainsString('studio-admin', $html, 'the dedicated admin layout stays admin-only (item 3 rebuilds the organizer Studio)');
    }

    public function test_organizer_theme_put_is_still_refused_server_side(): void
    {
        $this->as($this->host)
            ->putJson('/api/organizer/events/'.$this->event->id.'/ticket-theme', ['theme' => 'purple-stub'])
            ->assertForbidden();
    }

    // ------------------------------------------------------------- defects 3 + 4: preview + boot

    public function test_preview_renders_the_full_ticket_for_a_real_event(): void
    {
        $html = $this->as($this->host)
            ->get('/api/organizer/events/'.$this->event->id.'/ticket-theme/preview?class=General')
            ->assertOk()->getContent();

        $this->assertStringContainsString($this->event->title, $html);
        $this->assertStringContainsString('<svg data-ticket-page', $html, 'the preview is the ticket page itself');
        $this->assertStringContainsString('ENTRY PASS', $html);
        $this->assertStringContainsString('Terms', $html);
        $this->assertStringContainsString('Ticketing Partner:', $html);
        $this->assertCount(1, \Tests\Support\TicketPageReader::images($html, 'qr'), 'with its QR');
        // The one canonical field set, in reading order.
        $this->assertSame(\App\Modules\Tickets\Render\TicketPageComposer::FIELDS, \Tests\Support\TicketPageReader::lines($html, 'grid.label'));
    }

    public function test_boot_endpoints_return_what_the_studio_needs(): void
    {
        $events = $this->as($this->host)->get('/api/organizer/ticket-studio/events')->assertOk()->json();
        $this->assertContains($this->event->id, array_column($events['data'], 'id'));

        $cat = $this->as($this->host)->get('/api/organizer/ticket-themes')->assertOk()->json();
        $this->assertCount(5, $cat['data']['themes']);

        $show = $this->as($this->host)->get('/api/organizer/events/'.$this->event->id.'/ticket-theme')->assertOk()->json();
        $this->assertSame(['General'], $show['data']['classes']);
    }

    public function test_studio_script_is_null_safe_and_wires_back_to_preview(): void
    {
        $js = file_get_contents(public_path('organizer-assets/event-theme.js'));
        $this->assertNotFalse($js);

        // A fetch rejection returns status 0 instead of throwing, so the boot can retry.
        $this->assertStringContainsString('return { status: 0, ok: false', $js);
        // The boot retries once on a network failure and loads its independent calls together.
        $this->assertStringContainsString('Promise.all([api(side()', $js);
        $this->assertStringContainsString('setTimeout(res, 1500)', $js);
        // Back to preview is wired (the stale script never wired it).
        $this->assertStringContainsString("on('exitEditBtn', 'click'", $js);
        // No direct unguarded listener wiring remains: every listener goes through on().
        $this->assertDoesNotMatchRegularExpression("/\\\$\\('[A-Za-z0-9_]+'\\)\\.addEventListener/", $js);
    }

    public function test_studio_script_ids_all_exist_in_the_blade(): void
    {
        // The 2026-12-09 boot death was a script/blade id mismatch: the script referenced ids the
        // blade no longer had. Every id the script touches must exist in the blade — except ids the
        // script itself creates at runtime.
        $blade = file_get_contents(resource_path('views/organizer-event-theme.blade.php'));
        $js = file_get_contents(public_path('organizer-assets/event-theme.js'));
        $this->assertNotFalse($blade);
        $this->assertNotFalse($js);

        preg_match_all('/id="([^"]+)"/', $blade, $bladeIds);
        $bladeIds = array_unique($bladeIds[1]);

        preg_match_all("/(?:\\\$|on|setText|setVal|setHidden|segWire|syncSeg)\\('(\\w+)'/", $js, $jsIds);
        $jsIds = array_unique($jsIds[1]);

        // Ids the script creates itself at runtime (never in the blade).
        $dynamic = ['backgroundScope'];

        $missing = array_values(array_diff($jsIds, $bladeIds, $dynamic));
        $this->assertSame([], $missing, 'Studio script references ids missing from the blade: '.implode(', ', $missing));
    }

    // ------------------------------------------------------------------ defect 5: dropdowns

    public function test_dropdowns_carry_their_first_options_with_the_page(): void
    {
        $html = $this->panelPage('/organizer/events/'.$this->event->id.'/theme', $this->host)->assertOk()->getContent();

        $this->assertStringContainsString('value="'.$this->event->id.'" selected', $html);
        $this->assertStringContainsString('>'.$this->event->title.'</option>', $html);
        $this->assertStringContainsString('<option selected>General</option>', $html);
        $this->assertStringContainsString('Loading preview', $html);
    }

    public function test_no_event_studio_lists_the_organizer_events_with_the_page(): void
    {
        $html = $this->panelPage('/organizer/ticket-studio', $this->host)->assertOk()->getContent();

        $this->assertStringContainsString('value="'.$this->event->id.'"', $html);
        $this->assertStringContainsString('>'.$this->event->title.'</option>', $html);
    }

    public function test_organizer_cannot_see_another_organizer_event_in_the_dropdowns(): void
    {
        $other = $this->organizer('Other Org');
        [$otherEvent] = $this->publishedEvent($other);

        $html = $this->panelPage('/organizer/events/'.$this->event->id.'/theme', $this->host)->assertOk()->getContent();

        $this->assertStringNotContainsString('value="'.$otherEvent->id.'"', $html);
    }
}
