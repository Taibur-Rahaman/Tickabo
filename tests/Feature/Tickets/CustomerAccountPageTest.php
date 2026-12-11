<?php

namespace Tests\Feature\Tickets;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Order;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** P1 (minimal): the /account page — the customer's own orders + tickets list. */
class CustomerAccountPageTest extends TestCase
{
    use RefreshDatabase;

    private User $holder;

    private User $other;

    private Order $orderOld;

    private Order $orderNew;

    private Ticket $ticketOld;

    private Ticket $ticketNew;

    private Ticket $ticketOther;

    private string $rawCredential;

    protected function setUp(): void
    {
        parent::setUp();
        $org = $this->organizer('Dhaka Live');
        [$event1, $gate, $type1] = $this->publishedEvent($org);
        [$event2, $gate2, $type2] = $this->publishedEvent($org);
        $event2->update(['title' => 'Chittagong Night']);

        $this->holder = $this->user(Role::CUSTOMER);
        $this->other = $this->user(Role::CUSTOMER);
        [$this->ticketOld, $this->rawCredential] = $this->paidTicket($type1, $this->holder);
        [$this->ticketNew] = $this->paidTicket($type2, $this->holder);
        [$this->ticketOther] = $this->paidTicket($type1, $this->other);
        $this->orderOld = Order::findOrFail($this->ticketOld->order_id);
        $this->orderNew = Order::findOrFail($this->ticketNew->order_id);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    private function pageHtml(?User $u = null): string
    {
        $req = $u === null ? $this->get('/account') : $this->as($u)->get('/account');

        return $req->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')->getContent();
    }

    public function test_anonymous_visitor_gets_the_sign_in_shell_and_sees_no_order_or_ticket_data(): void
    {
        $html = $this->pageHtml();

        $this->assertStringContainsString('Sign in to see your orders', $html);
        // Portal QA #14: the shell links out to password reset and to account creation.
        $this->assertStringContainsString('href="/reset-password"', $html);
        $this->assertStringContainsString('href="/organizers"', $html);
        $this->assertStringNotContainsString($this->orderOld->public_code, $html);
        $this->assertStringNotContainsString($this->orderNew->public_code, $html);
        $this->assertStringNotContainsString($this->ticketOld->public_code, $html);
        $this->assertStringNotContainsString($this->ticketNew->public_code, $html);
    }

    public function test_account_page_carries_the_customer_nav_with_home_to_the_main_website(): void
    {
        // Owner rule (2026-11-30, PATCH-14): Home inside a dashboard takes the user back to the
        // main website. /account had no nav at all (MISMATCH-032); it now carries the customer
        // nav, hidden until sign-in like the account-ticket page, and the script reveals it.
        $html = $this->pageHtml($this->holder);
        $this->assertStringContainsString('id="panelNav"', $html);
        $this->assertStringContainsString('data-nav-source="page"', $html);
        $this->assertStringContainsString('href="/account"', $html, 'My account link');
        $this->assertStringContainsString('href="/"', $html, 'Home link back to the main website');
        $this->assertStringContainsString('/panel-assets/nav.js', $html);
        $this->assertStringContainsString('/panel-assets/nav.css', $html);
        $js = file_get_contents(public_path('account-assets/account.js'));
        $this->assertStringContainsString('TickaboPanelNav.show', $js);
        $this->assertStringContainsString('TickaboPanelNav.hide', $js);
        $this->assertStringNotContainsString('href="/admin', $html, 'no link into the admin panel');
        $this->assertStringNotContainsString('href="/organizer"', $html, 'no link into the organizer panel');
        $this->assertStringNotContainsString('href="/organizer/', $html, 'no link into the organizer panel');
        // Note: href="/organizers" (public sign-up page, QA #14) is allowed — it is not the panel.
    }

    public function test_signed_in_customer_sees_their_own_orders_newest_first_with_event_ticket_count_total_and_status(): void
    {
        $html = $this->pageHtml($this->holder);

        // Newest first: the second order's code comes before the first order's code.
        $this->assertTrue(strpos($html, $this->orderNew->public_code) < strpos($html, $this->orderOld->public_code));
        $this->assertStringContainsString('Chittagong Night', $html);
        $this->assertStringContainsString('Dhaka Live', $html);
        $this->assertStringContainsString('1 ticket(s)', $html);
        $this->assertStringContainsString(number_format($this->orderNew->total_minor / 100, 2).' '.$this->orderNew->currency, $html);
        $this->assertStringContainsString($this->orderNew->status, $html);
        $this->assertStringContainsString($this->orderOld->status, $html);
        $this->assertStringContainsString('General', $html);
        $this->assertStringContainsString($this->ticketNew->status, $html);
    }

    public function test_another_customers_orders_and_tickets_never_appear(): void
    {
        $html = $this->pageHtml($this->holder);

        $otherOrder = Order::findOrFail($this->ticketOther->order_id);
        $this->assertStringNotContainsString($otherOrder->public_code, $html);
        $this->assertStringNotContainsString($this->ticketOther->public_code, $html);
    }

    public function test_every_ticket_links_to_its_page_and_every_order_carries_a_pdf_link(): void
    {
        $html = $this->pageHtml($this->holder);

        $this->assertStringContainsString('href="/account/tickets/'.$this->ticketOld->public_code.'"', $html);
        $this->assertStringContainsString('href="/account/tickets/'.$this->ticketNew->public_code.'"', $html);
        $this->assertStringContainsString('/api/orders/'.$this->orderOld->public_code.'/tickets.pdf', $html);
        $this->assertStringContainsString('/api/orders/'.$this->orderNew->public_code.'/tickets.pdf', $html);
        // Portal QA #10: the link is the short-lived signed download, not the bearer-token
        // endpoint — a plain anchor carries no Authorization header, so the old link 401d.
        $this->assertStringContainsString('/api/orders/'.$this->orderOld->public_code.'/tickets.pdf/signed?expires=', $html);
        $this->assertStringContainsString('signature=', $html);
    }

    public function test_no_qr_credential_and_no_commission_or_fee_text_anywhere_on_the_page(): void
    {
        $html = $this->pageHtml($this->holder);

        $this->assertStringNotContainsString($this->rawCredential, $html);
        $this->assertStringNotContainsString('commission', $html);
        // P3B-2 fix: 'fee' as a bare substring also matches the hex HMAC in the signed
        // PDF URLs (e.g. signature=...89fee5... — ~1.4% of signatures contain 'fee'),
        // a time-dependent flake, not fee copy. Match the word itself, like
        // EventListPageTest's FORBIDDEN_PATTERNS (/\bfees?\b/iu): real copy such as
        // "platform fee" / "service fee" still fails, hex inside a signature does not.
        $this->assertDoesNotMatchRegularExpression('/\bfees?\b/i', $html);
    }

    public function test_sign_out_revokes_the_server_token(): void
    {
        // Portal QA #14: the account script revokes the token on sign-out (best effort), like the
        // other panel shells — it used to just forget the in-memory token, leaving it usable.
        // PATCH-13: the revoke is the shared session's signOut() (POST /auth/logout in session.js).
        $js = file_get_contents(public_path('account-assets/account.js'));
        $this->assertStringContainsString('TickaboSession.signOut()', $js);
        $this->assertStringContainsString('showLogin', $js);

        $token = $this->holder->createToken('account-test')->plainTextToken;
        $this->withToken($token)->postJson('/api/auth/logout')->assertOk();
        $this->assertSame(0, $this->holder->tokens()->count(), 'the token is gone');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_customer_header_groups_the_brand_and_page_pill_at_the_left(): void
    {
        // Item 32 (§N12): the "My account" pill was the last visible flex item, so the header's
        // space-between parked it flush at the top-right corner, where a floating widget overlaps
        // it. The shared customer stylesheet now groups the brand and the pill at the left; only
        // Sign out sits at the right. /account/menu redirects to /account, so this covers it too.
        $html = $this->pageHtml();
        $this->assertStringContainsString('/account-assets/account-ticket.css', $html);
        $this->assertStringContainsString('tk-brand__page', $html);
        $this->assertStringContainsString('My account', $html);
        $this->assertTrue(strpos($html, 'tk-brand__page') < strpos($html, 'id="logoutBtn"'), 'pill comes before the sign-out button in the header');

        $css = file_get_contents(public_path('account-assets/account-ticket.css'));
        $this->assertSame(1, preg_match('/\.bar \{[^}]*justify-content: flex-start;[^}]*\}/', $css), 'header groups its content at the left');
        $this->assertStringContainsString('.bar #logoutBtn { margin-left: auto; }', $css, 'only Sign out sits at the right');
    }
}
