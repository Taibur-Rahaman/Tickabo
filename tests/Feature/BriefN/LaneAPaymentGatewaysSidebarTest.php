<?php

namespace Tests\Feature\BriefN;

use App\Modules\Identity\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Brief N item 7: /admin/payment-gateways showed a different sidebar. It was the one admin
 * page never migrated to the console: old history.css shell + role-nav strip, no
 * panel.admin-sidebar / panel.admin-topbar. It now renders the same console as /admin.
 */
class LaneAPaymentGatewaysSidebarTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<string> the sidebar link targets, in order */
    private function sidebarLinks(string $html): array
    {
        preg_match_all('#<a class="side-link" href="([^"]+)"#', $html, $m);

        return $m[1];
    }

    public function test_payment_gateways_uses_the_same_admin_sidebar_as_the_dashboard(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);

        $dashboard = $this->panelPage('/admin', $super)->assertOk()->getContent();
        $gateways = $this->panelPage('/admin/payment-gateways', $super)->assertOk()->getContent();

        $this->assertNotEmpty($this->sidebarLinks($dashboard));
        $this->assertSame(
            $this->sidebarLinks($dashboard),
            $this->sidebarLinks($gateways),
            'payment gateways sidebar must be the admin panel sidebar, item for item',
        );

        // The console shell, not the old history shell.
        $this->assertStringContainsString('class="console"', $gateways);
        $this->assertStringContainsString('id="topSearch"', $gateways, 'the console top bar');
        $this->assertStringContainsString('/panel-assets/console.css', $gateways);
        $this->assertStringNotContainsString('/history-assets/history.css', $gateways);

        // Its own sidebar item is the current page, and the gateway list/edit still render.
        $this->assertMatchesRegularExpression(
            '#<a class="side-link" href="/admin/payment-gateways" aria-current="page">#',
            $gateways,
        );
        $this->assertStringContainsString('id="view-list"', $gateways);
        $this->assertStringContainsString('id="view-edit"', $gateways);
        $this->assertStringContainsString('<table class="table gw-table">', $gateways);
    }

    public function test_anonymous_shell_has_no_sidebar_and_no_gateway_markup(): void
    {
        $html = $this->get('/admin/payment-gateways')->assertOk()->getContent();

        $this->assertStringNotContainsString('side-link', $html);
        $this->assertStringNotContainsString('gw-table', $html);
        $this->assertStringNotContainsString('PayStation', $html);
    }

    public function test_a_non_admin_sign_in_never_gets_the_admin_sidebar(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $html = $this->panelPage('/admin/payment-gateways', $customer)->getContent();

        $this->assertStringNotContainsString('side-link', $html);
    }
}
