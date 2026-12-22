<?php

namespace Tests\Feature\Scanner;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 3B — staff settings redesign (owner correction 2026-11-30: the staff portal
 * settings were "হিজিবিজি"). The Setup tab's "More options" junk drawer is now a
 * grouped settings surface: device info, assigned event + gate, sign-out — nothing
 * else. Every control that already existed and was tested stays exactly where it
 * was (same ids, still under #moreBox); the redesign only adds the two read-only
 * summaries and hides the finished onboarding steps once the staff member is ready.
 *
 * OD-050 (Phase 3A staff auth): the settings surface lives in the signed-in app
 * shell (GET /scanner/app), not in the anonymous sign-in shell (GET /scanner) —
 * so these tests fetch the shell as a signed-in staff account, the same way
 * ScannerPageTest does, and assert the anonymous shell has none of it.
 */
class StaffSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Brief K lane 5: English is the public default now; this suite asserts the Bengali
        // rendering, so it browses with the বাংলা preference cookie (the switch's own state).
        $this->withUnencryptedCookie('tickabo_locale', 'bn');
    }

    /** The signed-in app shell (GET /scanner/app) for the given account. */
    private function appShell(User $u): string
    {
        return $this->actingAs($u, 'sanctum')->get('/scanner/app')->assertOk()->getContent();
    }

    public function test_settings_surface_loads_and_shows_only_staff_relevant_items(): void
    {
        $html = $this->appShell($this->user(Role::STAFF));

        // The settings surface: device info + assigned event/gate summaries, the
        // assignment picker, the ticket list, and sign-out.
        foreach (['deviceInfo', 'assignmentSummary', 'assignmentSelect', 'assignmentHint', 'snapBox', 'snapBtn', 'logoutBtn', 'joinForm', 'deviceForm'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $html, "settings has {$id}");
        }
        $this->assertStringContainsString('আপনার ডিভাইস', $html);
        $this->assertStringContainsString('আপনার দায়িত্ব', $html);
        // Grouped in that order: device first, then the assignment.
        $this->assertLessThan(strpos($html, 'id="assignmentSummary"'), strpos($html, 'id="deviceInfo"'));

        // Staff can only scan: no organizer/admin option anywhere on the page.
        // Rebase note (Phase 3A login gate): the sign-in step's password-reset link moved to the
        // login shell (GET /scanner) with the sign-in form, so the app shell links nowhere now.
        $this->assertStringNotContainsString('/admin', $html);
        $this->assertStringNotContainsString('/organizer', $html);
        $this->assertStringNotContainsString('panel-nav', $html);
        $this->assertStringNotContainsString('/panel-assets/', $html);
        $this->assertSame(1, substr_count($html, 'id="logoutBtn"'), 'sign-out only, as before');
        $this->assertSame([], $this->anchors($html));

        // The five-step onboarding guide is untouched in the served HTML; the
        // script only hides its finished steps once the staff member is ready.
        $this->assertSame(5, substr_count($html, 'data-step="'));

        // OD-050: the anonymous sign-in shell has none of the settings surface.
        $shell = $this->withUnencryptedCookie('tickabo_staff_shell', '1')->get('/scanner')->assertOk()->getContent();
        foreach (['deviceInfo', 'assignmentSummary', 'joinForm', 'assignmentSelect', 'snapBox', 'logoutBtn'] as $id) {
            $this->assertStringNotContainsString('id="'.$id.'"', $shell, "anonymous shell must not contain {$id}");
        }
    }

    public function test_every_settings_control_is_wired_and_nothing_is_dead(): void
    {
        $html = $this->appShell($this->user(Role::STAFF));
        $js = file_get_contents(public_path('scanner-assets/app.js'));

        // Every button in the Setup view has a click handler; every form in it
        // has a submit handler. A control with no handler is a dead option.
        preg_match('#<section id="view-setup".*?</section>#s', $html, $setup);
        $this->assertNotEmpty($setup, 'the Setup view exists');
        preg_match_all('#<button[^>]*id="([^"]+)"#', $setup[0], $buttons);
        $this->assertNotEmpty($buttons[1], 'the Setup view has buttons');
        foreach ($buttons[1] as $id) {
            $this->assertStringContainsString("\$('{$id}').addEventListener('click'", $js, "{$id} has a click handler");
        }
        preg_match_all('#<form[^>]*id="([^"]+)"#', $setup[0], $forms);
        foreach ($forms[1] as $id) {
            $this->assertStringContainsString("\$('{$id}').addEventListener('submit'", $js, "{$id} has a submit handler");
        }

        // The two new read-only summaries are rendered by the script, from the
        // same state the status card already uses — no new data source.
        $this->assertStringContainsString("\$('deviceInfo')", $js);
        $this->assertStringContainsString("\$('assignmentSummary')", $js);
        $this->assertStringContainsString('deviceLabel()', $js);
        $this->assertStringContainsString('scopeLine()', $js);
        // Once ready, the finished onboarding steps hide and settings are the surface.
        $this->assertStringContainsString('li.hidden = st.step === 5 && n < 5;', $js);
    }

    /** Minimal anchor helper: the scanner links nowhere except the reset page. */
    private function anchors(string $html): array
    {
        preg_match_all('#<a\b[^>]*href="([^"]+)"#i', $html, $m);
        return $m[1];
    }
}
