<?php

namespace Tests\Feature\BriefL;

use App\Modules\Marketplace\Support\Display;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Brief L Lane D: AD-02 remaining panel shells redirect signed-out visitors to the
 * unified /login?next=<path> (wrong-role denial stays), plus HP-08/10/11/12,
 * OL-05, LK-03, TE-03, OC-03, EL-02 misc fixes.
 */
class LaneDPanelShellsMiscTest extends TestCase
{
    use RefreshDatabase;

    public function test_remaining_panel_shells_redirect_signed_out_to_unified_login(): void
    {
        $js = [
            'history-assets/history.js',
            'refund-assets/refund-queue.js',
            'admin-assets/payment-gateways.js',
            'approval-assets/event-approvals.js',
            'approval-assets/event-approval.js',
            'applicant-assets/organizer-application-queue.js',
            'payout-assets/payout-requests.js',
            'admin-assets/homepage.js',
            'organizer-assets/event-theme.js',
        ];
        foreach ($js as $file) {
            $src = file_get_contents(public_path($file));
            $this->assertStringContainsString("location.replace('/login?next=' + encodeURIComponent(location.pathname))", $src, $file);
            // No-token / logout / expired (401) redirect; any other refusal message
            // (wrong role) falls through and keeps the shell.
            $this->assertStringContainsString("if (!msg || (typeof TickaboSession !== 'undefined' && msg === TickaboSession.refusal(401))) return redirectToLogin();", $src, $file);
        }
        // The unified login must accept the top-level queues as a next= target.
        $login = file_get_contents(public_path('panel-assets/unified-login.js'));
        $this->assertStringContainsString("'refund-requests', 'payout-requests'", $login);
        // Embedded forms start hidden: no flash before the redirect.
        foreach (['/organizer/history', '/refund-requests', '/admin/refund-requests', '/payout-requests',
            '/admin/payout-requests', '/admin/payment-gateways', '/admin/event-approvals',
            '/admin/organizer-applications', '/admin/homepage', '/organizer/ticket-studio'] as $path) {
            $html = $this->get($path)->assertOk()->getContent();
            $this->assertStringContainsString('<section id="view-login" hidden>', $html, $path);
        }
    }

    public function test_event_count_plural_in_both_languages(): void
    {
        app()->setLocale('en');
        $this->assertSame('0 events', Display::countEvents(0));
        $this->assertSame('1 event', Display::countEvents(1));
        $this->assertSame('3 events', Display::countEvents(3));
        app()->setLocale('bn');
        $this->assertSame('১টি ইভেন্ট', Display::countEvents(1));
        $this->assertSame('৩টি ইভেন্ট', Display::countEvents(3));
    }

    public function test_faq_and_organizer_copy_is_truthful_and_ordered(): void
    {
        $en = require lang_path('en/homepage.php');
        $this->assertStringContainsString('PayStation', $en['faq.a2']);
        $this->assertStringNotContainsString('seats', $en['faq.a3']);
        $this->assertStringNotContainsString('1400', $en['faq.a4']);
        $this->assertSame('Where is my ticket?', $en['faq.q5']);
        $this->assertStringContainsString('/tickets/lookup', $en['faq.a5']);
        $this->assertStringContainsString('/refund-request', $en['faq.a6']);
        $this->assertSame('Approved organizers can create events, sell tickets and scan at the gate.', $en['organizer.card_text']);

        $bn = config('homepage.texts');
        $this->assertStringContainsString('PayStation', $bn['faq.a2']['default']);
        $this->assertStringNotContainsString('আসন', $bn['faq.a3']['default']);
        $this->assertStringNotContainsString('1400', $bn['faq.a4']['default']);
        $this->assertStringContainsString('/tickets/lookup', $bn['faq.a5']['default']);
        $this->assertStringContainsString('/refund-request', $bn['faq.a6']['default']);
        $this->assertStringNotContainsString('সাইজ', $bn['organizer.card_text']['default']);

        // Display order: what, buy, pay, where, refund, organize.
        $blade = file_get_contents(resource_path('views/marketplace/homepage.blade.php'));
        $this->assertStringContainsString('[1, 3, 2, 5, 6, 4, 7, 8]', $blade);
        // Empty calendar day names the next event.
        $this->assertStringContainsString('data-empty-next', $blade);
    }

    public function test_misc_links_and_wording(): void
    {
        // OL-05: five presets, both languages.
        $enPublic = require lang_path('en/public.php');
        $bnPublic = require lang_path('bn/public.php');
        $this->assertStringContainsString('five ready-made ticket themes', $enPublic['org_why5_text']);
        $this->assertStringContainsString('পাঁচটা', $bnPublic['org_why5_text']);
        $enKeys = array_keys($enPublic); $bnKeys = array_keys($bnPublic);
        sort($enKeys); sort($bnKeys);
        $this->assertSame($enKeys, $bnKeys, 'public lang keys stay in parity');

        // LK-03: order-code help with a login link.
        $lookup = $this->get('/tickets/lookup')->assertOk()->getContent();
        $this->assertStringContainsString('id="lk-code-help"', $lookup);
        $this->assertStringContainsString('href="/login"', $lookup);

        // OC-03: complete page secondary links are server-rendered.
        $complete = file_get_contents(resource_path('views/marketplace/complete.blade.php'));
        $this->assertStringContainsString('href="/account#tickets"', $complete);
        $this->assertStringContainsString('href="/tickets/lookup"', $complete);

        // EL-02: clear-filters link on the filtered event list.
        $list = $this->get('/events?q=nothing-matches-this')->assertOk()->getContent();
        $this->assertStringContainsString('find-reset', $list);
        $this->assertStringContainsString($enPublic['list_all'], $list);
        $this->assertSame('Clear filters', $enPublic['list_all']);

        // TE-03: refund links + prefill.
        $account = file_get_contents(resource_path('views/account.blade.php'));
        $this->assertStringContainsString('/refund-request?order={{ $order[\'public_code\'] }}', $account);
        $ticket = file_get_contents(resource_path('views/account-ticket.blade.php'));
        $this->assertStringContainsString('/refund-request?order={{ $refundOrderCode }}', $ticket);
        $refundJs = file_get_contents(public_path('refund-assets/refund-request.js'));
        $this->assertStringContainsString('/^OR-[A-Z0-9]{10}$/', $refundJs);
    }
}
