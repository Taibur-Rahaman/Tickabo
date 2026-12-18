<?php

namespace Tests\Feature\BriefG;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Brief G item 7 (§G): page-edge spacing. The shell must keep consistent side padding so no
 * card/heading/banner sits flush to the viewport edge — including the collapsed-sidebar state
 * (owner's screenshot: ~35px gaps) and the organizer sign-in gate red banner (~21px gaps).
 * Sidebar-open desktop padding is measured correct at 1920px (208–340px gaps) and must not change.
 *
 * ASSUMPTION (owner's yes/no still unanswered, asked 2026-12-10 ~08:24 +06): the screenshot was
 * taken with the sidebar collapsed. If the owner later says it was not, re-measure in that exact
 * state before changing this. The collapse CONTROL is item 39's work; this item only ensures the
 * padding the collapsed state keeps.
 */
class BriefGShellPaddingTest extends TestCase
{
    use RefreshDatabase;
    private function consoleCss(): string
    {
        return (string) file_get_contents(public_path('panel-assets/console.css'));
    }

    public function test_collapsed_sidebar_state_keeps_the_shell_side_padding(): void
    {
        $css = $this->consoleCss();

        // The collapsed-state hook item 39's control toggles on .console, narrowing the sidebar
        // column to the 72px icon rail (the 288px open width is untouched).
        $this->assertStringContainsString('--side: 288px', $css, 'sidebar-open width unchanged');
        $this->assertStringContainsString('--side-collapsed: 72px', $css, 'collapsed rail width defined');
        $this->assertStringContainsString('.console.sidebar-collapsed { --side: var(--side-collapsed); }', $css);

        // The content column keeps its centred max-width in every sidebar state, so collapsing
        // the sidebar cannot stretch cards edge-to-edge (~35px gaps in the owner's screenshot).
        $this->assertStringContainsString('.pages { padding: 24px 28px 48px; max-width: 1180px; width: 100%; margin: 0 auto; }', $css);
        $this->assertStringContainsString('.topbar { position: sticky; top: 0; z-index: 20; display: flex; align-items: center; gap: 16px; padding: 12px 28px;', $css);
    }

    public function test_page_banner_sits_in_the_content_column_not_edge_to_edge(): void
    {
        $css = $this->consoleCss();

        // The gate banner no longer spans the viewport with ~20px margins: it shares the shell's
        // 1180px centred content column with at least the 28px side padding.
        $this->assertStringContainsString('.banner { padding: 10px 14px; border: 1px solid var(--line); border-radius: var(--radius-sm); background: var(--surface); margin: 10px auto; max-width: 1180px; width: calc(100% - 56px); }', $css);
        $this->assertStringNotContainsString('margin: 10px 20px', $css, 'no edge-to-edge banner margin left in the shell stylesheet');

        // The in-console toast keeps its old geometry (fixed bottom-right, max 480px): the width
        // from the page-level banner rule must not stretch it across the viewport.
        $this->assertStringContainsString('.console-on .banner { position: fixed; right: 20px; bottom: 20px; z-index: 30; max-width: min(480px, calc(100vw - 32px)); margin: 0; width: auto;', $css);
    }

    public function test_admin_and_organizer_shells_still_load_the_console_stylesheet(): void
    {
        foreach (['resources/views/admin-dashboard.blade.php', 'resources/views/organizer-dashboard.blade.php'] as $blade) {
            $this->assertStringContainsString('href="/panel-assets/console.css?v=', (string) file_get_contents(base_path($blade)), $blade);
        }

        $this->get('/admin')->assertOk()->assertSee('/panel-assets/console.css', false);
        $this->get('/organizer')->assertOk()->assertSee('/panel-assets/console.css', false);
    }
}
