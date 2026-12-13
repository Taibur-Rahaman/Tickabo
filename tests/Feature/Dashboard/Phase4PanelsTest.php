<?php

namespace Tests\Feature\Dashboard;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsTickabo;
use Tests\TestCase;

/**
 * Phase 4 wholesale panels (Brief B): the new admin console and organizer dashboard pages, the organizer sales
 * endpoint behind the overview chart, the admin Studio placement, the per-user language and the admin-URL rule.
 */
class Phase4PanelsTest extends TestCase
{
    use BuildsTickabo;
    use RefreshDatabase;

    private function js(string $file): string
    {
        return (string) file_get_contents(public_path($file));
    }

    // ------------------------------------------------------------------ admin console

    public function test_admin_console_has_the_sample_sidebar_and_honest_coming_soon_only_where_nothing_exists(): void
    {
        $html = $this->panelPage('/admin', $this->user(Role::SUPER_ADMIN))->assertOk()->getContent();
        foreach (['Dashboard', 'Analytics', 'Organizer Applications', 'All Organizers', 'Event Approvals', 'All Events', 'Orders',
            'Refund Requests', 'Payout Requests', 'Platform Fee Settings', 'Payment Gateways', 'QR Security Rules',
            'Homepage Layout &amp; Sections', 'Service Charge', 'Settings', 'Ticket Design Studio'] as $item) {
            $this->assertStringContainsString($item, $html, "sidebar item {$item}");
        }
        foreach (['kpiOrders', 'kpiRevenue', 'recentOrdersBody', 'recentScansBody', 'dashOrganizersBody', 'dashEventsBody', 'gatewaysBody',
            'ordersBody', 'eventsBody', 'organizersBody', 'studioEvent', 'platformFeePercent', 'languageForm', 'queuePayoutsLive', 'queueRefundsLive'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $html, $id);
        }
        // Coming Soon: QR Security Rules only — Analytics is real now (Brief E follow-up items 3-4).
        // Homepage Layout and Service Charge exist, so they are links.
        $this->assertSame(1, substr_count($html, '<span class="soon">Coming Soon</span>'));
        $this->assertStringContainsString('href="/admin/homepage"', $html);
        $this->assertStringContainsString('href="/admin/payment-gateways"', $html);
        // No fake notification count, no sample data, no inline style or script (CSP).
        $this->assertDoesNotMatchRegularExpression('#<script(?![^>]*\bsrc=)[^>]*>#i', $html);
        $this->assertStringNotContainsString('style="', $html);
        $this->assertStringNotContainsString('EV-VZYRWC', $html);
        $this->assertStringNotContainsString('15,000', $html);
        $js = $this->js('admin-assets/admin-dashboard.js');
        foreach (["'/admin/orders", "'/admin/events", "'/admin/organizers", "'/admin/scans", "'/admin/payout-requests'", "'/admin/refund-requests'", "'/auth/me/locale'", "'/admin/events/' + "] as $call) {
            $this->assertStringContainsString($call, $js, $call);
        }
    }

    public function test_platform_settings_return_the_platform_fee_read_only_and_it_cannot_be_written(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/platform-settings')->assertOk()
            ->assertJsonPath('data.event_opening_fee_bdt', 0) // DECISION-6 default: no amount invented
            ->assertJsonPath('data.platform_fee_editable', false);
        $this->assertEquals(10, $this->actingAs($super, 'sanctum')->getJson('/api/admin/platform-settings')->json('data.platform_fee_percent'));
        $this->actingAs($super, 'sanctum')->putJson('/api/admin/platform-settings', ['event_opening_fee_bdt' => 500, 'platform_fee_percent' => 3])->assertOk();
        $this->assertEquals(10, $this->actingAs($super, 'sanctum')->getJson('/api/admin/platform-settings')->json('data.platform_fee_percent'));
    }

    public function test_admin_studio_is_its_own_page_on_the_admin_theme_api(): void
    {
        [$event] = $this->publishedEvent();
        $this->get("/admin/events/{$event->id}/theme")->assertOk()->assertSee('<meta name="tickabo-studio-area" content="admin">', false);
        $this->get("/organizer/events/{$event->id}/theme")->assertOk()->assertSee('<meta name="tickabo-studio-area" content="organizer">', false);
        $signed = $this->panelPage("/admin/events/{$event->id}/theme", $this->user(Role::SUPER_ADMIN))->assertOk()->getContent();
        $this->assertStringContainsString('id="themeGrid"', $signed);
        $js = $this->js('organizer-assets/event-theme.js');
        $this->assertStringContainsString("meta('tickabo-studio-area') === 'admin'", $js);
        $this->assertStringContainsString('S.isAdmin = AREA === \'admin\'', $js, 'the API follows the placement, not the role');
    }

    // Brief H, H-H1: the Studio "Coming Soon" note used to claim T&C editing was "not built yet" — but the
    // admin-only T&C editor (PUT /api/admin/events/{event}/ticket-terms) has existed since Phase 6. The note
    // must list only what really is unbuilt (test PDF download, template versions), on both consoles.
    public function test_studio_coming_soon_note_no_longer_claims_terms_editing_is_unbuilt(): void
    {
        $admin = $this->panelPage('/admin', $this->user(Role::SUPER_ADMIN))->assertOk()->getContent();
        $this->assertStringNotContainsString('T&C editing are not built yet', $admin);
        $this->assertStringContainsString('Test PDF download and template versions are not built yet', $admin);

        $org = $this->organizer();
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $organizer = $this->panelPage('/organizer', $owner)->assertOk()->getContent();
        $this->assertStringNotContainsString('T&C editing are not built yet', $organizer);
        $this->assertStringContainsString('Test PDF download and template versions are not built yet', $organizer);
    }

    // ------------------------------------------------------------------ organizer dashboard

    public function test_organizer_dashboard_has_the_sample_pages_wizard_artwork_and_an_answering_inbox(): void
    {
        $org = $this->organizer();
        [$event] = $this->publishedEvent($org);
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $html = $this->panelPage('/organizer', $owner)->assertOk()->getContent();
        foreach (['My Events', 'Create Event', 'Ticket Types', 'Ticket Design Studio', 'Seating &amp; Capacity', 'Attendees', 'QR Check-in',
            'Coupons &amp; Discounts', 'Promotions', 'Revenue &amp; Payouts', 'Team Management'] as $item) {
            $this->assertStringContainsString($item, $html, $item);
        }
        $this->assertSame(3, substr_count($html, '<span class="soon">Coming Soon</span>'), 'Seating, Coupons, Promotions only');
        foreach (['kpiOrders', 'kpiSold', 'kpiRevenue', 'kpiAdmitted', 'salesBars', 'categoryList', 'dashEventList', 'recentOrdersBody',
            'recentScansBody', 'allOrdersBody', 'checkinBody', 'wizard', 'wizardSteps', 'panel-artwork', 'assignGrid', 'assignForm', 'bindingsInfo', 'languageForm'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $html, $id);
        }
        // Brief E §10: the five Create Event steps, in order.
        foreach (['1 · Basic info', '2 · Tickets', '3 · Gates', '4 · Payment', '5 · Review &amp; publish'] as $step) {
            $this->assertStringContainsString($step, $html, "wizard step {$step}");
        }
        $this->assertStringNotContainsString('style="', $html);
        $this->assertStringNotContainsString('href="/admin', $html);
        $js = $this->js('organizer-assets/dashboard.js');
        foreach (["'/organizer/sales?days=30'", "'/organizer/recent-scans?limit=", "'/artwork/' + form.dataset.slot", "'/ticket-type-gates'",
            "'/connect-requests/' + c.id + '/approve'", "'/connect-requests/' + c.id + '/decline'", "'/auth/me/locale'"] as $call) {
            $this->assertStringContainsString($call, $js, $call);
        }
        $this->get('/organizer/events/'.$event->public_code)->assertOk();
    }

    public function test_organizer_sales_are_own_events_only_daily_and_complete(): void
    {
        $a = $this->organizer('A');
        $b = $this->organizer('B');
        [, , $typeA] = $this->publishedEvent($a, 100, 250000);
        [, , $typeB] = $this->publishedEvent($b, 100, 90000);
        $this->paidTicket($typeA);
        $this->paidTicket($typeB);
        $this->order($this->user(Role::CUSTOMER), $typeA, 1); // unpaid
        $owner = $this->user(Role::ORGANIZER, $a->id);

        $d = $this->actingAs($owner, 'sanctum')->getJson('/api/organizer/sales?days=30')->assertOk()->json('data');
        $this->assertCount(30, $d['series'], 'every day of the window is present');
        $this->assertSame(250000, $d['total_minor']);
        $this->assertSame(250000, end($d['series'])['gross_minor']);
        $this->assertSame(['General'], array_column($d['categories'], 'name'));
        $this->assertSame(1, $d['categories'][0]['sold']);
        $this->actingAs($owner, 'sanctum')->getJson('/api/organizer/sales?days=0')->assertUnprocessable();
        $this->actingAs($owner, 'sanctum')->getJson('/api/organizer/orders?q='.strtolower(Order::query()->where('status', 'paid')->whereIn('event_id', Event::query()->where('organizer_id', $a->id)->select('id'))->value('public_code')))
            ->assertOk()->assertJsonPath('meta.total', 1);

        foreach ([$this->user(Role::CUSTOMER), $this->user(Role::STAFF)] as $u) {
            $this->app['auth']->forgetGuards();
            $this->actingAs($u, 'sanctum')->getJson('/api/organizer/sales')->assertForbidden();
            $this->actingAs($u, 'sanctum')->getJson('/api/organizer/recent-scans')->assertForbidden();
        }
    }

    // ------------------------------------------------------------------ language (§2 rule 11, acceptance 5)

    public function test_language_is_per_user_server_side_and_survives_reload_and_re_login(): void
    {
        $org = $this->organizer();
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $super = $this->user(Role::SUPER_ADMIN);
        $this->assertStringContainsString('My Events', $this->panelPage('/organizer', $owner)->getContent(), 'default English');

        foreach ([[$owner, '/organizer', 'আমার ইভেন্ট', 'My Events'], [$super, '/admin', 'অ্যাডমিন কনসোল', 'Admin Console']] as [$user, $url, $bn, $en]) {
            $this->actingAs($user, 'sanctum')->putJson('/api/auth/me/locale', ['locale' => 'bn'])->assertOk();
            $this->app['auth']->forgetGuards();
            // A fresh token = a fresh sign-in; the panel mount sends no cookie, so only the account can carry it.
            $html = $this->panelPage($url, $user->fresh())->assertOk()->getContent();
            $this->assertStringContainsString($bn, $html, "{$url} renders the stored Bengali");
            $this->assertStringNotContainsString('>'.$en.'<', $html, "{$url}: no English chrome left behind");
            $this->assertStringContainsString('<html lang="bn">', $html);
            $this->assertStringContainsString('<option value="bn" selected>', $html);
            $this->actingAs($user, 'sanctum')->putJson('/api/auth/me/locale', ['locale' => 'en'])->assertOk();
            $this->app['auth']->forgetGuards();
            $this->assertStringContainsString($en, $this->panelPage($url, $user->fresh())->getContent());
        }
    }

    public function test_every_panel_chrome_key_exists_in_both_languages(): void
    {
        $en = require lang_path('en/panel.php');
        $bn = require lang_path('bn/panel.php');
        $this->assertSame(array_keys($en), array_keys($bn));
        $this->assertNotContains('', array_map('trim', $bn));
    }

    // ------------------------------------------------------------------ admin URL never on the frontend (rule 6)

    public function test_no_public_page_reveals_the_admin_url(): void
    {
        $org = $this->organizer();
        [$event] = $this->publishedEvent($org);
        foreach (['/', '/events', '/events/'.$event->public_code, '/events/'.$event->public_code.'/checkout', '/organizers', '/tickets/lookup', '/refund-request', '/reset-password'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertDoesNotMatchRegularExpression('#/admin(?![a-z-])#', $html, "{$url} reveals the admin URL");
        }
    }
}
