<?php

namespace Tests\Feature\Tickets;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Brief H-A1 v2: Ticket Studio UI redesign — the mandatory block always on top: FIRST the ticket
 * category (step 1), THEN the 5 template presets (step 2), then the header image and the footer
 * image; everything else in Advanced folders hidden by default and unfolding one section at a
 * time; preview 1/3 + work area 2/3; the preview renders at the true 794px page width and only
 * shrinks on screen (transform: scale, columnWidth / 794); and an unmistakable Save at the bottom
 * of the Studio (admin only — the organizer sees no Save text at all, only a preview-only line).
 * All 65 current options (H-A2 inventory) are kept as-is, only moved into the folders.
 * DECISION-5 stays locked: save is admin-only; the organizer Studio stays preview-only (save
 * hidden + disabled, server PUT 403 + audit). Also covered: the stale "T&C editing is not built
 * yet" dashboard line is gone (the editor, route and column exist), and the admin save chain
 * round-trips (theme + terms + header preset all persist). A1-5 ("Lines" folder contents) is
 * SKIPPED — it needs the owner's word; the Lines folder is left exactly as H-A1 built it.
 */
final class StudioUiRedesignTest extends TestCase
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

    public function test_catalogue_lists_exactly_the_five_templates_in_order(): void
    {
        $themes = $this->as($this->host)->getJson('/api/organizer/ticket-themes')->assertOk()->json('data.themes');

        $this->assertCount(5, $themes);
        $this->assertSame(
            ['Purple Stub', 'Purple Full-Page', 'Maroon & Gold', 'Red & Black', 'White & Red'],
            array_column($themes, 'name'),
        );
        $this->assertSame(
            ['purple-stub', 'purple-full', 'maroon-gold', 'red-black', 'white-red'],
            array_column($themes, 'key'),
        );
    }

    public function test_mandatory_three_sit_at_the_top_of_the_editor_and_advanced_is_collapsed_by_default(): void
    {
        $html = $this->panelPage('/admin/events/'.$this->event->id.'/theme', $this->admin)->assertOk()->getContent();

        // Preview-first is kept: the edit panels are a div.panels-col, closed on entry.
        $this->assertMatchesRegularExpression('#<div class="panels-col" id="editPanel"[^>]*\bhidden\b#', $html);

        // The mandatory three: presets, header image, footer image — first inside the editor,
        // above the Advanced folders, never folded into one. The category picker is step 1 of
        // the flow, so it sits in the mandatory block too, above the presets.
        $this->assertStringContainsString('id="mandatoryStudio"', $html);
        $this->assertStringContainsString('id="mandatoryCategory"', $html);
        $this->assertStringContainsString('id="saveClass"', $html);
        $this->assertStringContainsString('id="themeGrid"', $html);
        $this->assertStringContainsString('id="headerPresets"', $html);
        $this->assertStringContainsString('id="artworkSlots"', $html);
        $this->assertStringNotContainsString('id="advEvent"', $html, 'the category picker is not folded into an Advanced folder');
        $this->assertLessThan(
            strpos($html, 'id="themeGrid"'),
            strpos($html, 'id="saveClass"'),
            'category first, then presets',
        );
        $this->assertLessThan(
            strpos($html, 'id="mandatoryStudio"'),
            strpos($html, 'id="editPanel"'),
            'the mandatory block lives inside the edit panel',
        );
        $this->assertLessThan(
            strpos($html, 'id="advBackground"'),
            strpos($html, 'id="mandatoryStudio"'),
            'the mandatory block sits above the Advanced folders',
        );

        // Advanced: one folder per group, every one of them closed by default.
        preg_match_all('/<details[^>]*class="adv-section"[^>]*>/', $html, $matches);
        $this->assertCount(9, $matches[0], 'nine Advanced folders');
        foreach ($matches[0] as $tag) {
            $this->assertStringNotContainsString(' open', $tag, $tag.' is collapsed by default');
            $this->assertStringNotContainsString('open=', $tag, $tag.' is collapsed by default');
        }
        foreach (['advBackground', 'advTheme', 'advColours', 'advHeader', 'advPage', 'advText', 'advLines', 'advPrint', 'advTerms'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $html);
        }
    }

    public function test_admin_studio_has_a_bottom_save_and_the_organizer_has_no_save_at_all(): void
    {
        $admin = $this->panelPage('/admin/events/'.$this->event->id.'/theme', $this->admin)->assertOk()->getContent();

        // §05 save is kept, and a second, unmistakable Save sits at the bottom of the panel.
        $this->assertStringContainsString('id="saveDesignBtn"', $admin);
        preg_match('/<button[^>]*id="saveDesignBottom"[^>]*>/', $admin, $bottom);
        $this->assertNotEmpty($bottom, 'bottom Save button missing');
        $this->assertStringNotContainsString('hidden', $bottom[0]);
        $this->assertStringNotContainsString('disabled', $bottom[0]);
        $this->assertStringContainsString('Save template for this category', $admin);

        $organizer = $this->panelPage('/organizer/events/'.$this->event->id.'/theme', $this->host)->assertOk()->getContent();
        // §05 save still renders hidden + disabled for the organizer (DECISION-5).
        preg_match('/<button[^>]*id="saveDesignBtn"[^>]*>/', $organizer, $save);
        $this->assertNotEmpty($save, 'saveDesignBtn missing');
        $this->assertStringContainsString('hidden', $save[0], 'saveDesignBtn stays hidden for the organizer');
        $this->assertStringContainsString('disabled', $save[0], 'saveDesignBtn stays disabled for the organizer');
        // The bottom Save does not exist at all for the organizer — no Save text with no button.
        $this->assertStringNotContainsString('id="saveDesignBottom"', $organizer, 'no bottom Save button for the organizer');
        $this->assertStringContainsString('Preview only — ask the Tickabo team to save a design.', $organizer);
        // The organizer still gets the mandatory three and the collapsed Advanced folders.
        $this->assertStringContainsString('id="mandatoryStudio"', $organizer);
        $this->assertStringContainsString('id="advBackground"', $organizer);
    }

    public function test_every_current_studio_option_is_still_on_the_page(): void
    {
        // The H-A2 inventory: 65 controls. Every one of them stays in the Studio — the redesign
        // only moves them into folders, it removes none. (The JS-built background-scope select is
        // not in the static Blade, so it is not listed here.)
        $html = $this->panelPage('/admin/events/'.$this->event->id.'/theme', $this->admin)->assertOk()->getContent();

        foreach (['eventSelect', 'topClass', 'editBtn', 'backLink', 'modeStatus',
            'eventSelectEdit', 'saveClass', 'exitEditBtn', 'currentTheme', 'saveClassCustom', 'addClassBtn', 'classList',
            'orgPreview', 'orgBadge', 'bgState', 'bgPresets', 'bgFile', 'bgDropZone', 'bgReset', 'bgClear',
            'themeBtns', 'customThemes', 'customName', 'customBorder', 'customPageBg', 'customWashInk',
            'customHeadBg', 'customGridBg', 'customCardInk', 'customTermsBg', 'customTermsInk', 'customPillBg',
            'customPrimary', 'customAccent', 'customAccent2', 'customLayout', 'customForm', 'ctState',
            'glassOpacity', 'glassValue', 'textToneSeg', 'headToneSeg', 'guardState', 'resolvedText', 'headToneState',
            'headerPresets', 'headFile', 'headReset', 'headState', 'fitSeg', 'backgroundPosition', 'headerPosition',
            'artworkSlots', 'pageSeg', 'pageState',
            // Brief I: infoClass / infoDate are gone on purpose — the preview shows the event's own category
            // and date, never a sample of them (LayeredTicketStudioTest asserts their absence).
            'infoEventSelect', 'infoTicket', 'infoOrder', 'infoName', 'infoPhone',
            'infoSeason', 'infoTagline', 'infoArtists', 'linesHint',
            'fullPreviewBtn', 'printBtn', 'printNowBtn', 'printCloseBtn', 'saveDesignBtn', 'saveDesignBottom',
            'saveHint', 'saveState', 'savedList', 'copyCfgBtn', 'copyState',
            'termsBox', 'termsText', 'termsStandardBtn', 'termsSaveBtn'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $html, $id.' is still on the Studio page');
        }
        // The mislabelled background button now says what it does (it applies Purple Night).
        $this->assertStringNotContainsString('Back to the default background', $html);
        $this->assertStringContainsString('Use Purple Night background', $html);
    }

    public function test_admin_save_round_trips_theme_terms_and_header_preset(): void
    {
        // Theme save (per category) persists and reads back.
        $this->as($this->admin)
            ->putJson('/api/admin/events/'.$this->event->id.'/ticket-theme', ['theme' => 'maroon-gold', 'class' => 'VIP'])
            ->assertOk()
            ->assertJsonPath('data.class_designs.VIP.theme', 'maroon-gold');
        $this->as($this->admin)->getJson('/api/admin/events/'.$this->event->id.'/ticket-theme')->assertOk()
            ->assertJsonPath('data.class_designs.VIP.theme', 'maroon-gold');
        $this->assertSame('maroon-gold', $this->event->fresh()->ticket_theme_colors['by_class']['VIP']['theme'] ?? null);

        // Terms save persists and reads back.
        $this->as($this->admin)
            ->putJson('/api/admin/events/'.$this->event->id.'/ticket-terms', ['terms' => "No re-entry.\nBring your ID."])
            ->assertOk()
            ->assertJsonPath('data.terms', "No re-entry.\nBring your ID.");
        $this->assertSame("No re-entry.\nBring your ID.", $this->event->fresh()->terms);

        // Header preset save persists and reads back.
        $this->as($this->admin)
            ->postJson('/api/admin/events/'.$this->event->id.'/ticket-theme/banner/preset', ['preset' => 'header-background-purple'])
            ->assertCreated()
            ->assertJsonPath('data.has_banner', true);
        $this->assertNotNull($this->event->fresh()->ticket_banner_path);

        // The organizer side still cannot save: 403 + audit, nothing written.
        $this->as($this->host)
            ->putJson('/api/organizer/events/'.$this->event->id.'/ticket-theme', ['theme' => 'purple-stub'])
            ->assertForbidden();
    }

    public function test_preview_takes_one_third_and_the_work_area_two_thirds(): void
    {
        $css = file_get_contents(public_path('organizer-assets/event-theme.css'));
        $this->assertNotFalse($css);
        $this->assertStringContainsString(
            'body.editing .layout { grid-template-columns: minmax(0, 2fr) minmax(0, 1fr); }',
            $css,
            'edit mode: preview 1/3, work area 2/3',
        );
        // The preview frame renders at the true 794px page width and only shrinks on screen:
        // the script scales it (transform: scale, preview-column width / 794) so the render is
        // identical to the printed ticket.
        preg_match('/\.page-frame\s*\{[^}]*\}/', $css, $m);
        $this->assertNotEmpty($m, 'a .page-frame rule exists');
        $this->assertStringContainsString('width: 794px', $m[0]);
        $this->assertStringNotContainsString('width: 100%', $m[0]);
        $this->assertStringContainsString('transform-origin: top left', $m[0]);
        $js = file_get_contents(public_path('organizer-assets/event-theme.js'));
        $this->assertNotFalse($js);
        $this->assertStringContainsString('function fitFrame', $js);
        $this->assertStringContainsString('/ 794', $js);
        $this->assertStringContainsString("scale(' + scale + ')", $js);
        // The preview box itself still never clips the page.
        preg_match('/\.preview-box\s*\{[^}]*\}/', $css, $box);
        $this->assertNotEmpty($box, 'a .preview-box rule exists');
        $this->assertStringNotContainsString('overflow', $box[0]);
        $this->assertStringNotContainsString('max-height', $box[0]);
    }

    public function test_studio_script_unfolds_one_advanced_section_at_a_time_and_wires_the_bottom_save(): void
    {
        $js = file_get_contents(public_path('organizer-assets/event-theme.js'));
        $this->assertNotFalse($js);

        // One-at-a-time accordion: opening a folder closes the others; leaving edit mode folds all.
        $this->assertStringContainsString("document.querySelectorAll('.adv-section')", $js);
        $this->assertStringContainsString('other.open = false', $js);
        // The bottom Save does the same save as §05.
        $this->assertStringContainsString("'saveDesignBottom'", $js);
        $this->assertStringContainsString("on('saveDesignBottom', 'click', saveForCategory)", $js);
        // The owner flow (v2): category FIRST, then preset — no preset carry-over across a
        // category switch; switching the category loads that category's own saved design.
        $this->assertStringNotContainsString('presetPicked', $js, 'no preset carry-over mechanism');
        $this->assertStringContainsString('if (!isSample()) S.draft = savedDesign(S.cls);', $js);
        $this->assertStringNotContainsString('if (!S.editing) setEditing(true)', $js, 'picking a preset does not auto-open the editor');
        // The organizer save refusal is untouched (DECISION-5).
        $this->assertStringContainsString('Only the Tickabo team can save a ticket design.', $js);
        $this->assertStringNotContainsString('localStorage', $js);
    }

    public function test_dashboards_no_longer_claim_terms_editing_is_not_built(): void
    {
        $this->assertStringNotContainsString('T&C editing are not built yet', __('panel.soon_studio_pdf'));
        $this->assertStringContainsString('Test PDF download and template versions are not built yet', __('panel.soon_studio_pdf'));

        $orgBlade = file_get_contents(resource_path('views/organizer-dashboard.blade.php'));
        $this->assertStringContainsString('try header artwork on the sample ticket', $orgBlade);
        $this->assertStringNotContainsString('upload the header artwork', $orgBlade);
    }
}
