<?php

namespace Tests\Feature\BriefK;

use App\Modules\Identity\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Brief K lane 4: admin panel + organizer UI/buttons.
 * Root causes pinned here: unversioned panel assets (stale session.js/CSS after a
 * deploy), an unguarded TickaboSession reference killing a whole panel script,
 * one missing element aborting every later button binding, sidebar clicks that
 * only relied on hashchange, Enter-in-a-filter-form reloading the panel, the
 * toast/banner covering buttons, wide tables clipping their action buttons,
 * and the organizers page hardcoded in Bengali with a non-grid hero.
 */
class PanelUiFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_sign_in_is_labelled_and_assets_are_versioned(): void
    {
        $html = $this->get('/admin')->assertOk()->getContent();
        $this->assertStringContainsString('<title>Tickabo · Admin</title>', $html);
        $this->assertStringContainsString('<label for="loginEmail">Admin email <input id="loginEmail"', $html);
        $this->assertStringContainsString('<label for="loginPassword">Admin password <input id="loginPassword"', $html);
        foreach (['/panel-assets/session.js?v=', '/panel-assets/console.css?v=', '/panel-assets/nav.css?v=', '/panel-assets/nav.js?v=', '/admin-assets/admin-dashboard.css?v='] as $asset) {
            $this->assertStringContainsString($asset, $html, $asset.' carries a cache-busting stamp');
        }
    }

    public function test_panels_have_a_visible_language_toggle_and_english_default(): void
    {
        $admin = $this->panelPage('/admin', $this->user(Role::SUPER_ADMIN))->assertOk()->getContent();
        $this->assertStringContainsString('data-lang-toggle', $admin);
        $this->assertStringContainsString('বাংলা', $admin, 'English is showing, so the toggle offers Bengali');

        $org = $this->organizer('Org');
        $organizer = $this->panelPage('/organizer', $this->user(Role::ORGANIZER, $org->id))->assertOk()->getContent();
        $this->assertStringContainsString('data-lang-toggle', $organizer);

        $session = file_get_contents(public_path('panel-assets/session.js'));
        $this->assertStringContainsString('[data-lang-toggle]', $session);
        $this->assertStringContainsString("/auth/me/locale", $session);
        // The notifications popover closes on outside click / Escape instead of
        // staying open over the buttons under it.
        $this->assertStringContainsString("ev.key !== 'Escape'", $session);
        $this->assertStringContainsString("closest('.bell-wrap')", $session);
    }

    public function test_panel_scripts_survive_a_missing_session_script_and_missing_elements(): void
    {
        foreach ([
            'admin-assets/admin-dashboard.js', 'organizer-assets/dashboard.js', 'admin-assets/homepage.js',
            'admin-assets/payment-gateways.js', 'payout-assets/payout-requests.js', 'refund-assets/refund-queue.js',
            'history-assets/history.js', 'approval-assets/event-approval.js',
        ] as $file) {
            $js = file_get_contents(public_path($file));
            $this->assertStringContainsString("if (typeof TickaboSession !== 'undefined') TickaboSession.onMount", $js, $file);
            $this->assertMatchesRegularExpression('/(function on\(id, evName, fn\)|const on = \(id, evName, fn\))/', $js, $file.' binds defensively');
            $this->assertStringNotContainsString("TickaboSession.start(enter", str_replace("if (typeof TickaboSession !== 'undefined') TickaboSession.start(enter", '', $js), $file.' guards start()');
        }
    }

    public function test_admin_sidebar_clicks_switch_and_refresh_pages_directly(): void
    {
        $js = file_get_contents(public_path('admin-assets/admin-dashboard.js'));
        $this->assertStringContainsString("querySelectorAll('.side-link[data-page], [data-goto]')", $js);
        $this->assertStringContainsString('showPage(page);', $js);
        // Every sidebar page re-reads its data when opened.
        foreach (["name === 'approvals') run(loadApprovals)", "name === 'activity') run(loadActivity)", "name === 'staff') { run(loadStaff); run(loadConnect); }"] as $load) {
            $this->assertStringContainsString($load, $js);
        }
    }

    public function test_organizer_filter_forms_do_not_reload_the_panel_on_enter(): void
    {
        $js = file_get_contents(public_path('organizer-assets/dashboard.js'));
        $this->assertStringContainsString("on('anFilter', 'submit'", $js);
        $this->assertStringContainsString("on('typesEventForm', 'submit'", $js);
        $this->assertStringContainsString("name === 'studio' || name === 'attendees') await loadEvents()", $js);
    }

    public function test_console_css_buttons_stay_reachable(): void
    {
        $css = file_get_contents(public_path('panel-assets/console.css'));
        $this->assertStringContainsString('.console-on .banner', $css);
        $this->assertStringContainsString('pointer-events: none', $css, 'the toast never blocks buttons under it');
        $this->assertStringContainsString('.table-card { padding: 0; overflow-x: auto; }', $css, 'wide tables scroll, not clip');
        $this->assertStringContainsString('border: 1px solid #B8C0CC', $css, 'inputs have a visible border');
        $this->assertStringContainsString('.input::placeholder', $css);
        $this->assertStringContainsString('.side-nav { display: flex; flex-wrap: nowrap; overflow-x: auto;', $css, 'mobile nav is one swipeable row');
    }

    public function test_organizers_page_is_english_with_a_wide_straight_hero(): void
    {
        $html = $this->get('/organizers')->assertOk()->getContent();
        $this->assertStringContainsString('<html lang="en">', $html);
        $this->assertStringContainsString('One ticket, one entry.', $html);
        $this->assertStringContainsString('Sign up as an organizer', $html);
        $this->assertStringContainsString('/locale/bn?next=/organizers', $html, 'Bengali stays one click away');

        $css = file_get_contents(public_path('marketplace-assets/organizers.css'));
        $this->assertStringContainsString('.ohero-inner { display: grid;', $css);
        $this->assertStringContainsString('.ohero {', $css);
        $this->assertStringContainsString('max-width: 1200px', $css);
        $this->assertStringNotContainsString('rotate(-1.5deg)', $css, 'the sample ticket is not tilted');
        $this->assertStringContainsString('scroll-margin-top: 84px', $css, 'anchored sections clear the sticky header');
    }
}
