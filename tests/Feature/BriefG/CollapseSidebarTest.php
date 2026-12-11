<?php

namespace Tests\Feature\BriefG;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Brief G item 39 (§O): a "Collapse sidebar" control (panel icon + "Collapse sidebar" label) on
 * EVERY page with a sidebar — admin console, organizer panel, customer account. One shared
 * partial (panel/sidebar-collapse) renders it in each sidebar; the toggle is /panel-assets/session.js
 * (body.sidebar-collapsed, icon-only rail, this page only — no remembered-across-pages state, by
 * design: the panel scripts must never persist anything beside the token, AC3). These are render
 * the signed-in HTML of every sidebar page, and absent from the anonymous login shell (no
 * sidebar there to collapse). The click behaviour itself is vanilla JS in session.js (delegated
 * [data-sidebar-collapse] clicks, in-memory toggle only).
 */
class CollapseSidebarTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $organizer;

    private User $customer;

    private Event $event;

    private \App\Modules\Inventory\Models\TicketType $type;

    protected function setUp(): void
    {
        parent::setUp();
        $org = $this->organizer('Dhaka Live');
        [$this->event, , $this->type] = $this->publishedEvent($org);
        $this->superAdmin = $this->user(Role::SUPER_ADMIN);
        $this->organizer = $this->user(Role::ORGANIZER, $org->id);
        $this->customer = $this->user(Role::CUSTOMER);
    }

    /**
     * Every page with a sidebar carries the control. One test looping the pages (no data
     * provider in this codebase) — the URL in each failure message names the page missing it.
     */
    public function test_every_sidebar_page_carries_the_collapse_control(): void
    {
        $pages = [
            'admin console' => ['/admin', $this->superAdmin],
            'organizer console' => ['/organizer', $this->organizer],
            'admin refund queue' => ['/admin/refund-requests', $this->superAdmin],
            'organizer refund queue (panel-nav sidebar)' => ['/refund-requests', $this->organizer],
            'admin payout requests' => ['/admin/payout-requests', $this->superAdmin],
            'admin homepage editor' => ['/admin/homepage', $this->superAdmin],
            'organizer history' => ['/organizer/history', $this->organizer],
            'admin payment gateways (panel-nav sidebar)' => ['/admin/payment-gateways', $this->superAdmin],
            'customer account (panel-nav sidebar)' => ['/account', $this->customer],
        ];

        foreach ($pages as $label => [$url, $user]) {
            $html = $this->panelPage($url, $user)->assertOk()->getContent();

            $this->assertStringContainsString('data-sidebar-collapse', $html, "no collapse control on {$label} ({$url})");
            $this->assertStringContainsString('Collapse sidebar', $html, "no collapse label on {$label} ({$url})");
            $this->assertStringContainsString('aria-expanded="true"', $html, "control on {$label} ({$url}) has no expanded state");
            // The toggle lives in session.js (loaded in the head of every panel page), not nav.js:
            // the console shells must keep not loading nav.js (GroupFShellTest).
            $this->assertStringContainsString('/panel-assets/session.js', $html, "no collapse toggle script on {$label} ({$url})");
        }
    }

    public function test_organizer_event_theme_inline_sidebars_carry_the_collapse_control(): void
    {
        $html = $this->panelPage("/organizer/events/{$this->event->id}/theme", $this->organizer)
            ->assertOk()->getContent();

        $this->assertStringContainsString('data-sidebar-collapse', $html);
        $this->assertStringContainsString('Collapse sidebar', $html);
    }

    public function test_admin_event_theme_inline_sidebar_carries_the_collapse_control(): void
    {
        $html = $this->panelPage("/admin/events/{$this->event->id}/theme", $this->superAdmin)
            ->assertOk()->getContent();

        $this->assertStringContainsString('data-sidebar-collapse', $html);
        $this->assertStringContainsString('Collapse sidebar', $html);
    }

    public function test_customer_ticket_page_carries_the_collapse_control(): void
    {
        [$ticket] = $this->paidTicket($this->type, $this->customer);
        $html = $this->panelPage("/account/tickets/{$ticket->public_code}", $this->customer)
            ->assertOk()->getContent();

        $this->assertStringContainsString('data-sidebar-collapse', $html);
        $this->assertStringContainsString('Collapse sidebar', $html);
    }

    public function test_anonymous_shell_has_no_collapse_control(): void
    {
        $html = $this->get('/admin')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-sidebar-collapse', $html, 'login shell has no sidebar to collapse');
        $this->assertStringNotContainsString('Collapse sidebar', $html);
    }
}
