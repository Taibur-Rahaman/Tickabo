<?php

namespace Tests\Feature\BriefN;

use App\Modules\Identity\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Brief N item 2: the control-panel header logo (left), clicked while logged in, goes to
 * that account's dashboard home — admin /admin, organizer /organizer, staff /scanner,
 * customer /account — never the public website homepage, from any panel page.
 * (The explicit "Home" text links still go to the website; only the logo changed.)
 */
class LaneAPanelLogoTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0: string}> */
    public static function adminPages(): array
    {
        return [
            'dashboard' => ['/admin'],
            'organizer applications' => ['/admin/organizer-applications'],
            'event approvals' => ['/admin/event-approvals'],
            'payment gateways' => ['/admin/payment-gateways'],
            'home page editor' => ['/admin/homepage'],
            'refund requests' => ['/admin/refund-requests'],
            'payout requests' => ['/admin/payout-requests'],
        ];
    }

    #[DataProvider('adminPages')]
    public function test_admin_panel_logo_goes_to_the_admin_dashboard(string $url): void
    {
        $super = $this->user(Role::SUPER_ADMIN);
        $html = $this->panelPage($url, $super)->assertOk()->getContent();

        // Header brand where the page has one; the console-only pages (refund/payout) carry
        // the sidebar logo instead. Either way the logo goes to /admin.
        $this->assertMatchesRegularExpression(
            '#<a class="(?:tk-brand brand|logo)" href="/admin"[^>]*>#',
            $html,
            "{$url}: panel logo must go to /admin",
        );
        $this->assertDoesNotMatchRegularExpression(
            '#<a class="(?:tk-brand brand|logo)" href="/"#',
            $html,
            "{$url}: no logo may go to the website homepage",
        );
    }

    /** @return array<string, array{0: string}> */
    public static function organizerPages(): array
    {
        return [
            'dashboard' => ['/organizer'],
            'history' => ['/organizer/history'],
            'ticket studio' => ['/organizer/ticket-studio'],
        ];
    }

    #[DataProvider('organizerPages')]
    public function test_organizer_panel_logo_goes_to_the_organizer_dashboard(string $url): void
    {
        $org = $this->organizer();
        $organizer = $this->user(Role::ORGANIZER, $org->id);
        $html = $this->panelPage($url, $organizer)->assertOk()->getContent();

        $this->assertMatchesRegularExpression(
            '#<a class="tk-brand brand" href="/organizer"[^>]*>#',
            $html,
            "{$url}: header logo must go to /organizer",
        );
        $this->assertDoesNotMatchRegularExpression(
            '#<a class="(?:tk-brand brand|logo)" href="/"#',
            $html,
            "{$url}: no logo may go to the website homepage",
        );
    }

    public function test_customer_panel_logo_goes_to_the_account_home(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $html = $this->panelPage('/account', $customer)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<a class="tk-brand brand" href="/account"[^>]*>#', $html);
        $this->assertDoesNotMatchRegularExpression('#<a class="(?:tk-brand brand|logo)" href="/"#', $html);
    }

    public function test_staff_scanner_logo_goes_to_the_scanner_home(): void
    {
        // Brief M2: a signed-out GET /scanner redirects to the staff login; the shell (with
        // the logo) serves to a signed-in staff member.
        $staff = $this->user(Role::STAFF);
        $html = $this->panelPage('/scanner', $staff)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<a class="tk-brand brand" href="/scanner"[^>]*>#', $html);
    }

    public function test_sidebar_logos_go_to_their_dashboard_home(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);
        $admin = $this->panelPage('/admin', $super)->assertOk()->getContent();
        $this->assertStringContainsString('<a class="logo" href="/admin"', $admin);

        $org = $this->organizer();
        $organizer = $this->user(Role::ORGANIZER, $org->id);
        $panel = $this->panelPage('/organizer', $organizer)->assertOk()->getContent();
        $this->assertStringContainsString('<a class="logo" href="/organizer"', $panel);
    }

    public function test_public_homepage_logo_still_goes_to_the_homepage(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('<a class="logo" href="/"', $html);
    }
}
