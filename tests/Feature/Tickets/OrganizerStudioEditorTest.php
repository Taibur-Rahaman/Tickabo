<?php

namespace Tests\Feature\Tickets;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Brief G item 3 (§C): the organizer Ticket Studio gets the SAME layered-editor design as the
 * demo/admin — left panel sections 01–05 + fixed right preview — with the same ticket rendering.
 *
 * DECISION-5 stays locked: theme SAVE stays admin-only. The organizer editor edits the SAMPLE
 * preview only (typing changes the sample ticket, not a real ticket and not the event); the save
 * controls stay hidden + disabled in the UI, the Studio script never calls the save API for an
 * organizer, and the server PUT stays 403 + audit. Also covered here: the Studio list at
 * /organizer#studio no longer renders an empty table while its events load.
 */
final class OrganizerStudioEditorTest extends TestCase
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

    public function test_organizer_studio_has_the_same_layered_editor_sections_as_the_admin_studio(): void
    {
        $organizer = $this->panelPage('/organizer/events/'.$this->event->id.'/theme', $this->host)->assertOk()->getContent();
        $admin = $this->panelPage('/admin/events/'.$this->event->id.'/theme', $this->admin)->assertOk()->getContent();

        foreach ([$organizer, $admin] as $html) {
            // Left panel sections, in the demo's order.
            $this->assertStringContainsString('01 — Page Background', $html);
            $this->assertStringContainsString('02 — Theme &amp; Glass Effect', $html);
            $this->assertStringContainsString('03 — Header Artwork', $html);
            $this->assertStringContainsString('04 — Page Size', $html);
            $this->assertStringContainsString('05 — Print &amp; Save', $html);
            $this->assertStringContainsString('Ticket info — type and the preview changes', $html);
            // The editor column + the fixed preview column, and the print controls.
            $this->assertStringContainsString('id="editPanel"', $html);
            $this->assertStringContainsString('class="stage-col"', $html);
            $this->assertStringContainsString('Open full-page preview', $html);
            $this->assertStringContainsString('Back to preview', $html);
            // The sample rule is stated on the page (Brief I: samples only where real data cannot exist).
            $this->assertStringContainsString('Ticket ID, order ID, name and phone are samples — they change the preview only; a real ticket takes them from the buyer and the order.', $html);
            $this->assertStringContainsString('The category, date, venue, price and gate come from the event automatically.', $html);
        }
    }

    public function test_organizer_can_open_the_editor_but_the_save_controls_stay_hidden_and_disabled(): void
    {
        $html = $this->panelPage('/organizer/events/'.$this->event->id.'/theme', $this->host)->assertOk()->getContent();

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

        $this->assertStringContainsString('nothing you change here is saved', $html);
    }

    public function test_organizer_theme_put_is_refused_with_403_and_audit_and_writes_nothing(): void
    {
        $this->as($this->host)
            ->putJson('/api/organizer/events/'.$this->event->id.'/ticket-theme', ['theme' => 'purple-stub'])
            ->assertForbidden();
        $this->assertNull($this->event->fresh()->ticket_theme, 'the refused save did not land');
        $this->assertDatabaseHas('audit_logs', ['action' => 'ticket_theme', 'result' => 'denied', 'actor_user_id' => $this->host->id]);

        // The admin side still saves the same body (the block is organizer-only, not a broken save).
        $this->as($this->admin)
            ->putJson('/api/admin/events/'.$this->event->id.'/ticket-theme', ['theme' => 'purple-stub'])
            ->assertOk();
        $this->assertSame('purple-stub', $this->event->fresh()->ticket_theme);
    }

    public function test_organizer_draft_preview_renders_preset_picks_without_storing_anything(): void
    {
        $stored = $this->event->fresh()->ticket_theme_colors;
        $html = $this->as($this->host)->get(
            "/api/organizer/events/{$this->event->id}/ticket-theme/preview?class=General&theme=maroon-gold&glass_opacity=40&background_preset=purple-night&header_preset=header-background-sunset"
        )->assertOk()->getContent();

        $this->assertStringContainsString('data-theme="maroon-gold"', $html);
        $this->assertStringContainsString('data:image/jpeg;base64,', $html, 'the tried presets are embedded in the preview');
        $fresh = $this->event->fresh();
        $this->assertSame($stored, $fresh->ticket_theme_colors, 'a preview never saves');
        $this->assertNull($fresh->ticket_theme);

        // A preset key that is not in the preset config is rejected, never read from disk.
        $this->as($this->host)->get(
            "/api/organizer/events/{$this->event->id}/ticket-theme/preview?theme=maroon-gold&background_preset=../../.env",
            ['Accept' => 'application/json']
        )->assertUnprocessable();
    }

    public function test_studio_script_opens_edit_mode_for_the_organizer_and_never_saves_from_it(): void
    {
        $js = file_get_contents(public_path('organizer-assets/event-theme.js'));
        $this->assertNotFalse($js);

        // The old lockout is gone: edit mode no longer forces itself off for organizers.
        $this->assertStringNotContainsString("if (AREA === 'organizer') on = false;", $js);
        // The Edit button is shown (not hidden) while editing state changes.
        $this->assertStringContainsString("if (eb) eb.hidden = on;", $js);
        // Draft preset picks ride the preview query for the organizer too.
        $this->assertStringContainsString("p.set('background_preset', draft.background_preset)", $js);
        $this->assertStringContainsString("p.set('header_preset', draft.header_preset)", $js);
        // Background / header preset picks stay in the draft for an organizer — no API call.
        $this->assertStringContainsString("if (isSample() || AREA === 'organizer') { S.draft.background_preset", $js);
        $this->assertStringContainsString("if (isSample() || AREA === 'organizer') { S.draft.header_preset", $js);
        // Save refuses in the script before any PUT is made (the server 403 + audit is the real gate).
        $this->assertStringContainsString('Only the Tickabo team can save a ticket design.', $js);
        // Uploads that would persist are refused in the script for an organizer.
        $this->assertStringContainsString('The full-page background is set by the Tickabo team.', $js);
        // G10 (OD-042): header uploads are allowed for an organizer — the server route exists and
        // the script no longer refuses them (only the background upload stays refused).
        $this->assertStringNotContainsString('Header images are set by the Tickabo team.', $js);
    }

    public function test_studio_list_shows_a_loading_state_instead_of_an_empty_table(): void
    {
        $html = $this->as($this->host)->get('/organizer')->assertOk()->getContent();

        $this->assertStringContainsString('id="studioBody"', $html);
        $this->assertStringContainsString('Loading events…', $html);
    }
}
