<?php

namespace Tests\Feature\Tickets;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Tickets\Themes\TicketThemes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\TicketPageReader;
use Tests\TestCase;

/**
 * J1 (portal QA round 2, live journey 2026-11-30): per-category ticket themes did NOT save
 * separately on the organizer dashboard. The organizer saved "Maroon & Gold", then saved
 * "Red & Black" — after reload only "Red & Black" persisted, the second design had
 * overwritten the first, and the preview always showed "GENERAL - ENTRY PASS".
 *
 * Root cause: the dashboard theme tab (organizer-dashboard.blade.php + dashboard.js) had a
 * single event-wide theme selector and its save sent no `class` — so every save hit the
 * event-wide theme (ThemeSave::apply without `class` overwrites `events.ticket_theme`).
 * The per-category API itself was fine (ThemeSave::apply + mergeClassDesign, covered by
 * TicketThemePickerTest::test_design_saves_per_ticket_category_and_renders_per_class);
 * the dashboard tab simply never used it. The fix wires the tab to it: a per-category
 * selector, `class` on every save, and a preview that follows the picked category.
 *
 * This test replays the journey exactly (VIP ৳5,000 x10, General ৳1,000 x50; Maroon & Gold
 * then Red & Black) through the same per-category saves the fixed tab now sends, and asserts
 * both designs persist side by side, the event theme is untouched, and each category renders
 * its own design — plus that the dashboard tab itself now carries the picker and sends `class`.
 */
class PerCategoryThemeSaveTest extends TestCase
{
    use RefreshDatabase;

    private User $host;

    private User $admin;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        $org = $this->organizer('QA Live');
        [$this->event] = $this->publishedEvent($org);
        // The journey's ticket types: VIP ৳5,000 x10 alongside the published General ৳1,000 x50.
        $this->event->ticketTypes()->first()->update(['price_minor' => 100000, 'total_quantity' => 50]);
        TicketType::create([
            'event_id' => $this->event->id, 'name' => 'VIP', 'price_minor' => 500000, 'currency' => 'BDT',
            'total_quantity' => 10, 'max_per_order' => 10, 'status' => 'on_sale',
        ]);
        $this->host = $this->user(Role::ORGANIZER, $org->id);
        $this->admin = $this->user(Role::SUPER_ADMIN);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    public function test_two_categories_keep_their_own_designs_after_reload_and_render_them(): void
    {
        $base = "/api/organizer/events/{$this->event->id}/ticket-theme";
        // DECISION-5 (Brief E fix): theme saves go through the admin endpoint — the organizer
        // PUT refuses everyone without the `events.theme` grant. Same ThemeSave path, same body.
        $adminBase = "/api/admin/events/{$this->event->id}/ticket-theme";

        // The picker offers both of the event's own categories.
        $this->as($this->host)->getJson($base)->assertOk()
            ->assertJsonPath('data.classes', ['General', 'VIP']); // Brief E §8: this event's own categories only

        // Journey order: Maroon & Gold first, then Red & Black — for DIFFERENT categories.
        // (Before the fix the tab sent neither save with a class, so the second overwrote the first.)
        $this->as($this->admin)->putJson($adminBase, ['theme' => 'maroon-gold', 'class' => 'VIP'])->assertOk()
            ->assertJsonPath('data.class_designs.VIP.theme', 'maroon-gold');
        $this->as($this->admin)->putJson($adminBase, ['theme' => 'red-black', 'class' => 'General'])->assertOk()
            ->assertJsonPath('data.class_designs.VIP.theme', 'maroon-gold')
            ->assertJsonPath('data.class_designs.General.theme', 'red-black');

        // Reload (a fresh GET, as the dashboard does after save): both designs persist.
        $shown = $this->as($this->host)->getJson($base)->assertOk()->json('data');
        $this->assertSame('maroon-gold', $shown['class_designs']['VIP']['theme']);
        $this->assertSame('red-black', $shown['class_designs']['General']['theme']);
        $this->assertNull($this->event->fresh()->ticket_theme, 'a per-category save does not touch the event theme');

        // Rendering: each category resolves to its own design, not the event default.
        $fresh = $this->event->fresh();
        $this->assertSame('maroon-gold', TicketThemes::forEvent($fresh, 'VIP')['key']);
        $this->assertSame('red-black', TicketThemes::forEvent($fresh, 'General')['key']);

        // Preview per category: the pill names the category and the theme is its own.
        $vip = $this->as($this->host)->get("{$base}/preview?class=VIP")->assertOk()->getContent();
        $this->assertStringContainsString('VIP - ENTRY PASS', $vip);
        $this->assertStringContainsString('data-theme="maroon-gold"', $vip);
        $this->assertSame(TicketPageReader::bandOf(TicketThemes::gradientForClass('VIP', TicketThemes::resolve('maroon-gold', null))), TicketPageReader::band($vip, 'header'));
        $general = $this->as($this->host)->get("{$base}/preview?class=General")->assertOk()->getContent();
        $this->assertStringContainsString('GENERAL - ENTRY PASS', $general);
        $this->assertStringContainsString('data-theme="red-black"', $general);
        $this->assertSame(TicketPageReader::bandOf(TicketThemes::gradientForClass('General', TicketThemes::resolve('red-black', null))), TicketPageReader::band($general, 'header'));
        // No class in the preview URL still means General — and it is the saved General design.
        $default = $this->as($this->host)->get("{$base}/preview")->assertOk()->getContent();
        $this->assertStringContainsString('GENERAL - ENTRY PASS', $default);
        $this->assertStringContainsString('data-theme="red-black"', $default);
    }

    public function test_dashboard_theme_tab_carries_a_per_category_picker_and_sends_the_class(): void
    {
        $html = $this->as($this->host)->get('/organizer/events/'.$this->event->public_code)->assertOk()->getContent();
        $this->assertStringContainsString('id="themeClass"', $html, 'the theme tab has a per-category selector');
        $this->assertStringContainsString('id="themeClassCustom"', $html, 'a new category name can be typed');
        $this->assertStringContainsString('id="themeClassSaved"', $html, 'the tab says which design the picked category has');

        $js = file_get_contents(public_path('organizer-assets/dashboard.js'));
        // The save body carries the picked category (this is the line the bug was missing).
        $this->assertStringContainsString('class: cls', $js);
        $this->assertStringContainsString("body = { theme: picked.value, class: cls }", $js);
        // The preview follows the picked category instead of always showing General.
        $this->assertStringContainsString("'/ticket-theme/preview'", $js);
        $this->assertStringContainsString("'?class=' + encodeURIComponent", $js);
        $this->assertStringContainsString('themeClass', $js);
    }
}
