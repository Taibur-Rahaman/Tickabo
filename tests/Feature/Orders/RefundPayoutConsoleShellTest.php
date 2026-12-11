<?php

namespace Tests\Feature\Orders;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsTickabo;
use Tests\TestCase;

/**
 * Brief G item 16 (§J): Refund Requests + Payout Requests share one shell defect — both sat
 * under the public Tickabo header with the whole Admin Console squeezed into the ~480px login
 * shell (clipped admin header, unusable tables). One fix covers both: the /admin pages render
 * the full-width admin shell with no public header, like /admin. The shared pages
 * (/refund-requests, /payout-requests) keep their old shell.
 */
class RefundPayoutConsoleShellTest extends TestCase
{
    use BuildsTickabo;
    use RefreshDatabase;

    private User $super;

    protected function setUp(): void
    {
        parent::setUp();
        $this->super = $this->user(Role::SUPER_ADMIN);
    }

    #[DataProvider('consolePages')]
    public function test_admin_console_page_renders_full_width_without_the_public_header(string $url, string $tableId, string $filterId): void
    {
        $html = $this->panelPage($url, $this->super)->assertOk()->getContent();

        // Full-width admin shell, from the first paint (server-rendered, not script-driven:
        // the live defect was exactly that the script-driven switch never took effect).
        $this->assertStringContainsString('<body class="console-on">', $html, "{$url}: the admin shell class");
        // The public header is gone from the page entirely.
        $this->assertStringNotContainsString('<header class="bar">', $html, "{$url}: no public header");
        $this->assertStringNotContainsString('Discover. Book. Experience.', $html, "{$url}: no public brand mark");
        $this->assertStringNotContainsString('id="logoutBtn"', $html, "{$url}: the header's sign-out is gone with it");
        $this->assertStringNotContainsString('id="who"', $html, "{$url}: the header's name slot is gone with it");
        // The console itself renders: sidebar + top bar + the page's own queue.
        $this->assertStringContainsString('id="topSearch"', $html, "{$url}: the console top bar");
        $this->assertStringContainsString('class="console"', $html, "{$url}: the console layout");
        $this->assertStringContainsString('id="'.$tableId.'"', $html, "{$url}: the queue table");
        $this->assertStringContainsString('id="'.$filterId.'"', $html, "{$url}: the filters");
        // And the class actually un-constrains the shell in the shipped stylesheet.
        $this->assertStringContainsString(
            '.console-on .shell-main { max-width: none;',
            (string) file_get_contents(public_path('panel-assets/console.css')),
            'console.css un-constrains the shell under console-on'
        );
    }

    public static function consolePages(): array
    {
        return [
            'refund requests' => ['/admin/refund-requests', 'queueTable', 'fStatus'],
            'payout requests' => ['/admin/payout-requests', 'payoutTable', 'fOrganizer'],
        ];
    }

    #[DataProvider('consolePages')]
    public function test_admin_console_shell_is_header_free_before_sign_in_too(string $url, string $tableId, string $_filterId): void
    {
        $html = $this->get($url)->assertOk()->getContent();
        $this->assertStringContainsString('<body class="console-on">', $html, "{$url}: the shell is full-width before sign-in");
        $this->assertStringNotContainsString('<header class="bar">', $html, "{$url}: no public header on the login shell");
        $this->assertStringContainsString('id="loginForm"', $html, "{$url}: the sign-in form is still there");
        $this->assertStringNotContainsString('id="'.$tableId.'"', $html, "{$url}: no panel markup for a visitor");
    }

    public function test_shared_pages_keep_the_public_header(): void
    {
        foreach (['/refund-requests', '/payout-requests'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('<header class="bar">', $html, "{$url}: the shared page keeps its public header");
            $this->assertStringContainsString('Discover. Book. Experience.', $html, "{$url}: the shared page keeps its brand mark");
            $this->assertStringNotContainsString('<body class="console-on">', $html, "{$url}: the shared page is not a console page");
            $this->assertStringContainsString('id="loginForm"', $html, "{$url}: the sign-in form");
        }
    }

    public function test_organizer_refund_page_keeps_its_old_shell(): void
    {
        $org = $this->organizer('Dhaka Live');
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $html = $this->panelPage('/refund-requests', $owner)->assertOk()->getContent();
        $this->assertStringContainsString('<header class="bar">', $html, 'the organizer view keeps the public header');
        $this->assertStringNotContainsString('<body class="console-on">', $html, 'the organizer view is not the admin console');
        $this->assertStringContainsString('id="queueTable"', $html, 'the organizer still sees the queue');
    }
}
