<?php

namespace Tests\Feature;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 3.1 (OD-037): event-approval pages — the admin queue (GET /admin/event-approvals)
 * and the organizer request/status page (GET /organizer/events/{event}/approval).
 * Shell assertions only, as in OrganizerApplicationPagesTest: the pages hold no data, set
 * no cookies, and run their shipped scripts (token in memory only, no Web Storage, no
 * external URLs). The fee is shown ONLY on these signed-in pages — never on a public page.
 */
class EventApprovalPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_queue_page_renders_a_shell_with_no_data_no_cookie_and_strict_headers(): void
    {
        $res = $this->get('/admin/event-approvals')->assertOk()->assertHeader('Content-Type', 'text/html; charset=utf-8');
        $csp = $res->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("script-src 'self'", $csp);
        $this->assertStringContainsString("connect-src 'self'", $csp);
        $this->assertStringNotContainsString('unsafe-eval', $csp);
        $res->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertEmpty($res->headers->getCookies(), 'the page sets no cookies (bearer token only)');

        $html = $res->getContent();
        $this->assertStringContainsString('id="loginForm"', $html);
        // PATCH-13: an anonymous visitor gets the login shell only; the panel markup comes with a bearer token.
        $this->assertStringContainsString('<meta name="tickabo-session" content="shell">', $html);
        $this->assertStringNotContainsString('id="queueBody"', $html, 'no panel markup in the anonymous shell');
        $html = $this->panelPage('/admin/event-approvals', $this->user(Role::SUPER_ADMIN))->assertOk()->getContent();
        $this->assertStringContainsString('<meta name="tickabo-session" content="signed-in">', $html);
        $this->assertStringContainsString('id="queueBody"', $html);
        // Brief H item H-G: the queue header carries a UID column; the rows themselves are
        // rendered by the script from the API, so the shell holds the header only, no UUIDs.
        $this->assertStringContainsString('<th>UID</th>', $html);
        $this->assertStringContainsString('/approval-assets/event-approvals.js', $html);
        $this->assertStringContainsString('/approval-assets/event-approvals.css', $html);
        $this->assertStringContainsString('Forgot your password?', $html);
        $this->assertDoesNotMatchRegularExpression('#<script(?![^>]*\bsrc=)[^>]*>#i', $html, 'no inline scripts (CSP)');
        $this->assertStringNotContainsString('href="/organizer', $html, 'no link into the organizer panel');
        $js = file_get_contents(public_path('approval-assets/event-approvals.js'));
        $this->assertStringNotContainsString('localStorage', $js);
        $this->assertStringNotContainsString('sessionStorage', $js);
        $this->assertStringContainsString("'/admin/event-approval-requests", $js);
        $this->assertStringContainsString("'record-payment'", $js);
        // Brief H item H-G: every row renders the event's UID (its public code) in the UID
        // column, and a Details button beside Approve/Reject opens the event's details inline.
        $this->assertStringContainsString('req.event.public_code', $js);
        $this->assertStringContainsString("'uid'", $js);
        $this->assertStringContainsString("'Details'", $js);
        $this->assertStringContainsString('toggleDetails', $js);
        $this->assertStringContainsString('detailsRow', $js);
        $this->assertStringContainsString('td.colSpan = 10;', $js);
        // Brief G item 33 (§N13): the page must survive the shared session script not loading —
        // no bare TickaboSession reference may run at top level (a ReferenceError there kills the
        // whole script before the sign-in form is wired or the stored admin sign-in mounts, so the
        // page stays on its sign-in card despite a valid admin session elsewhere).
        $this->assertStringContainsString('mountFallback', $js);
        $this->assertStringContainsString("if (typeof TickaboSession !== 'undefined') TickaboSession.start(enter, signedOut);", $js);
        $this->assertStringContainsString('if (window.TickaboSession) {', $js);
        $this->assertStringNotContainsString("\n    TickaboSession.onMount(", $js);
        $this->assertStringNotContainsString("portal: (window.TickaboSession && TickaboSession.portal ? TickaboSession.portal() : 'customer')", $js);
    }

    /**
     * Brief G item 33 (§N13): a signed-in admin GETs the approvals queue on the standalone route
     * (the exact browser flow — real login for the admin portal, then the mount request with that
     * token), while a signed-out visitor still gets the sign-in gate, not the queue.
     */
    public function test_signed_in_admin_mounts_the_standalone_queue_and_signed_out_visitor_gets_the_gate(): void
    {
        $admin = $this->user(Role::SUPER_ADMIN);
        $admin->password = bcrypt('secret123');
        $admin->save();

        // Signed-out visitor: the gate, no queue markup.
        $anon = $this->get('/admin/event-approvals')->assertOk()->getContent();
        $this->assertStringContainsString('<meta name="tickabo-session" content="shell">', $anon);
        $this->assertStringContainsString('<section id="view-login" hidden>', $anon);
        $this->assertStringNotContainsString('id="queueBody"', $anon);

        // Signed-in admin, exactly as the browser does it: login for the admin portal, then mount.
        $login = $this->postJson('/api/auth/login', [
            'email' => $admin->email, 'password' => 'secret123',
            'portal' => 'admin', 'token_name' => 'admin-dashboard',
        ])->assertOk();
        $this->assertSame('admin', $login->json('portal'));
        $token = $login->json('token');
        $this->assertNotEmpty($token);

        $html = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'text/html',
            'X-Tickabo-Panel' => 'mount',
        ])->get('/admin/event-approvals')->assertOk()->getContent();
        $this->assertStringContainsString('<meta name="tickabo-session" content="signed-in">', $html);
        $this->assertStringContainsString('id="queueBody"', $html);
        $this->assertStringContainsString('id="filters"', $html);
    }

    public function test_organizer_approval_page_renders_a_shell_carrying_only_its_event_id(): void
    {
        $org = $this->organizer();
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $event = Event::create([
            'organizer_id' => $org->id, 'title' => 'Draft Gig',
            'starts_at' => now()->addDays(5), 'ends_at' => now()->addDays(5)->addHours(3),
        ]);

        $res = $this->get("/organizer/events/{$event->id}/approval")->assertOk();
        $csp = $res->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("script-src 'self'", $csp);
        $this->assertEmpty($res->headers->getCookies(), 'the page sets no cookies (bearer token only)');

        $html = $res->getContent();
        $this->assertStringContainsString('id="loginForm"', $html);
        // PATCH-13: an anonymous visitor gets the login shell only; the panel markup comes with a bearer token.
        $this->assertStringContainsString('<meta name="tickabo-session" content="shell">', $html);
        $this->assertStringNotContainsString('id="requestForm"', $html, 'no panel markup in the anonymous shell');
        $html = $this->panelPage("/organizer/events/{$event->id}/approval", $owner)->assertOk()->getContent();
        $this->assertStringContainsString('<meta name="tickabo-session" content="signed-in">', $html);
        $this->assertStringContainsString('id="requestForm"', $html);
        $this->assertStringContainsString('id="statusCard"', $html);
        $this->assertStringContainsString('name="tickabo-event" content="'.$event->id.'"', $html);
        $this->assertStringContainsString('/approval-assets/event-approval.js', $html);
        $this->assertStringContainsString('/approval-assets/event-approvals.css', $html);
        $this->assertDoesNotMatchRegularExpression('#<script(?![^>]*\bsrc=)[^>]*>#i', $html, 'no inline scripts (CSP)');
        $this->assertStringNotContainsString('href="/admin', $html, 'no link into the admin panel');
        $js = file_get_contents(public_path('approval-assets/event-approval.js'));
        $this->assertStringNotContainsString('localStorage', $js);
        $this->assertStringNotContainsString('sessionStorage', $js);
        $this->assertStringContainsString("'/approval-request'", $js);
        $this->assertStringContainsString("'tickabo-event'", $js);
    }

    public function test_no_fee_text_anywhere_on_any_public_page(): void
    {
        [$event] = $this->publishedEvent();

        $home = $this->get('/')->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/approval-request|event-approval|opening fee/i', $home);
        $page = $this->get("/events/{$event->public_code}")->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/approval-request|event-approval|opening fee/i', $page);
    }
}
