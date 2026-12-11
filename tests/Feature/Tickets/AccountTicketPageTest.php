<?php

namespace Tests\Feature\Tickets;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\RefundService;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Services\CredentialService;
use App\Support\Qr\QrEncoder;
use App\Support\Qr\QrPng;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\QrImageReader;
use Tests\TestCase;

/** Task 24: the /account/tickets/{code} page ticket emails link to. */
class AccountTicketPageTest extends TestCase
{
    use RefreshDatabase;

    private User $host;

    private Event $event;

    private Ticket $ticket;

    private User $holder;

    protected function setUp(): void
    {
        parent::setUp();
        $org = $this->organizer('Dhaka Live');
        [$this->event, $gate, $type] = $this->publishedEvent($org);
        $this->host = $this->user(Role::ORGANIZER, $org->id);
        [$this->ticket] = $this->paidTicket($type);
        $this->holder = User::findOrFail($this->ticket->holder_user_id);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    private function pageHtml(?Ticket $t = null): string
    {
        $t ??= $this->ticket;

        return $this->as(User::findOrFail($t->holder_user_id))->get("/account/tickets/{$t->public_code}")
            ->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')->getContent();
    }

    /** Rebuild the QR module matrix from the rendered SVG (quiet zone removed). Copied from TicketThemeTest. */
    private function matrixFromHtml(string $html): array
    {
        $this->assertSame(1, preg_match('/viewBox="0 0 (\d+) \1"/', $html, $vb));
        $this->assertSame(1, preg_match('/<rect width="\d+" height="\d+" fill="#ffffff"\/><path d="([^"]+)" fill="#000000"\/>/', $html, $p), 'QR is black on white');
        $n = (int) $vb[1] - 2 * QrPng::QUIET_ZONE;
        $m = array_fill(0, $n, array_fill(0, $n, false));
        preg_match_all('/M(\d+),(\d+)h1v1h-1z/', $p[1], $cells, PREG_SET_ORDER);
        foreach ($cells as [, $x, $y]) {
            $x = (int) $x - QrPng::QUIET_ZONE;
            $y = (int) $y - QrPng::QUIET_ZONE;
            $this->assertTrue($x >= 0 && $y >= 0 && $x < $n && $y < $n, 'nothing drawn in the quiet zone');
            $m[$y][$x] = true;
        }

        return $m;
    }

    public function test_signed_in_owner_sees_their_ticket_with_a_qr_that_decodes_to_the_credential(): void
    {
        $html = $this->pageHtml();
        foreach ([$this->event->title, $this->ticket->public_code, 'General', '৳500', $this->holder->name, Order::findOrFail($this->ticket->order_id)->public_code] as $detail) {
            $this->assertStringContainsString(e($detail), $html);
        }
        $raw = app(CredentialService::class)->reveal($this->ticket);
        $this->assertSame($raw, QrImageReader::decodeMatrix($this->matrixFromHtml($html)), 'rendered QR decodes to the credential');
        // Task 15 lesson: the raw credential is never in the page as text, attribute, hidden field or JSON.
        $this->assertStringNotContainsString($raw, $html);
        $this->assertStringNotContainsString('data-qr', $html);
    }

    public function test_anonymous_visitor_gets_the_sign_in_shell_and_sees_nothing_of_the_ticket(): void
    {
        $html = $this->get("/account/tickets/{$this->ticket->public_code}")->assertOk()->getContent();
        $this->assertStringContainsString('id="loginForm"', $html, 'anonymous visitor is sent to sign-in');
        $this->assertStringContainsString('/account-assets/account-ticket.js', $html);
        // The public code is in the URL already; the shell carries it once, in the meta tag the script
        // needs to fetch the ticket after sign-in. No ticket DETAILS may appear.
        $this->assertSame(1, substr_count($html, $this->ticket->public_code));
        $this->assertStringContainsString('<meta name="tickabo-code" content="'.$this->ticket->public_code.'">', $html);
        foreach ([$this->event->title, 'General', $this->holder->name] as $detail) {
            $this->assertStringNotContainsString($detail, $html);
        }
        $this->assertStringNotContainsString('<svg', $html, 'no QR for an anonymous visitor');
    }

    public function test_another_users_ticket_and_an_unknown_code_both_answer_404(): void
    {
        // Anonymous first: actingAs persists for the rest of the test, so the shell check goes first.
        $this->get('/account/tickets/TK-AAAAAAAAAA')->assertOk()->assertSee('id="loginForm"', false);
        $other = $this->user(Role::CUSTOMER);
        $this->as($other)->get("/account/tickets/{$this->ticket->public_code}")->assertNotFound();
        $this->as($this->holder)->get('/account/tickets/TK-AAAAAAAAAA')->assertNotFound();
    }

    public function test_a_consumed_ticket_shows_its_status_and_no_qr(): void
    {
        $org = $this->organizer('Dhaka Live 2');
        [$event2, $gate2, $type2] = $this->publishedEvent($org);
        [$ticket2, $raw2] = $this->paidTicket($type2);
        $staff = $this->user(Role::STAFF);
        $device = $this->device();
        $this->assign($staff, $event2, $gate2, $device['device']);
        $this->scan($staff, $device, $event2, $gate2, $raw2)->assertOk()->assertJson(['result' => 'valid', 'entry_allowed' => true]);
        $this->assertSame(Ticket::STATUS_CONSUMED, $ticket2->fresh()->status);

        $html = $this->pageHtml($ticket2);
        $this->assertStringContainsString('Used', $html);
        $this->assertStringNotContainsString('<svg', $html, 'no QR once the ticket is used');
    }

    public function test_a_refunded_ticket_shows_its_status_and_no_qr(): void
    {
        $order = Order::findOrFail($this->ticket->order_id);
        app(RefundService::class)->refund($order, $this->host, 'Event date moved; customer asked on 2026-11-26');
        $this->assertSame(Ticket::STATUS_REFUNDED, $this->ticket->fresh()->status);

        $html = $this->pageHtml();
        $this->assertStringContainsString('Refunded', $html);
        $this->assertStringNotContainsString('<svg', $html, 'no QR once the ticket is refunded');
    }

    /** P1 (panels audit finding 3): the sign-in block links to the reset page; a plain anchor, directly under the form. */
    public function test_the_sign_in_form_links_to_the_password_reset_page(): void
    {
        $html = $this->get("/account/tickets/{$this->ticket->public_code}")->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<section id="view-login">(.*?)</section>#s', $html, $signIn), 'the shell has one sign-in block');
        $this->assertMatchesRegularExpression(
            '#<form id="loginForm".*?</form>\s*<p[^>]*>\s*<a href="/reset-password">Forgot your password\?</a>\s*</p>\s*$#s',
            $signIn[1],
            'the link sits directly under the sign-in form'
        );
        $this->assertSame(1, preg_match_all('#<a\b[^>]*href="/reset-password"#', $html), 'exactly one reset link, nowhere else on the page');
    }

    public function test_ticket_shell_header_groups_the_brand_and_your_ticket_pill_at_the_left(): void
    {
        // Item 32 (§N12): same header as /account — the "Your ticket" pill must not sit at the
        // top-right corner under a floating widget. The shell shares /account-assets/account-ticket.css,
        // whose header groups the brand and the pill at the left (asserted in CustomerAccountPageTest).
        $html = $this->get("/account/tickets/{$this->ticket->public_code}")->assertOk()->getContent();
        $this->assertStringContainsString('/account-assets/account-ticket.css', $html);
        $this->assertStringContainsString('tk-brand__page', $html);
        $this->assertStringContainsString('Your ticket', $html);
        $this->assertTrue(strpos($html, 'tk-brand__page') < strpos($html, 'id="logoutBtn"'), 'pill comes before the sign-out button in the header');
    }
}
