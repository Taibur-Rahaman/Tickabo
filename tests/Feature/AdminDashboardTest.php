<?php

namespace Tests\Feature;

use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 3.4 — admin dashboard sample (GET /admin), Phase 4 slice 1 (KPI cards +
 * event-approvals queue section on the dashboard itself).
 * Shell assertions only for the page itself, as in OrganizerApplicationPagesTest: the page
 * holds no data, sets no cookies, and runs its shipped script (token in memory only, no
 * Web Storage, no external URLs). The section visibility the script enforces (Super Admin
 * sees everything; Admin only what their grants allow; everyone else nothing) is covered
 * at the API level below — the script hides a section whose list call answers 403.
 *
 * Fix 3 (OD-043): what exists stays real. Activity log + staff assignments are real sections
 * on existing APIs; each approval queue calls its real queue API and shows live counts. Both queue
 * flows are merged now (Phases 3.1 + 3.2, PRs #38 + #37) — the stale "Coming soon — Phase 3.1/3.2,
 * not merged yet" cards were removed (portal QA #5, 2026-11-29). Only the validation override has
 * no list API yet, so it has no card on this page.
 */
class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_page_renders_a_shell_with_no_data_no_cookie_and_strict_headers(): void
    {
        $res = $this->get('/admin')->assertOk()->assertHeader('Content-Type', 'text/html; charset=utf-8');
        $csp = $res->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("script-src 'self'", $csp);
        $this->assertStringContainsString("connect-src 'self'", $csp);
        $this->assertStringNotContainsString('unsafe-eval', $csp);
        $res->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertEmpty($res->headers->getCookies(), 'the page sets no cookies (bearer token only)');

        $html = $res->getContent();
        $this->assertStringContainsString('id="loginForm"', $html);
        // PATCH-13: an anonymous visitor gets the login shell only; the panel markup comes with a bearer token
        $this->assertStringContainsString('<meta name="tickabo-session" content="shell">', $html);
        $this->assertStringNotContainsString('id="section-queues"', $html, 'no panel markup in the anonymous shell');
        $html = $this->panelPage('/admin', $this->user(Role::SUPER_ADMIN))->assertOk()->getContent();
        $this->assertStringContainsString('<meta name="tickabo-session" content="signed-in">', $html);
        $this->assertStringContainsString('id="section-kpis"', $html);
        $this->assertStringContainsString('id="section-approvals"', $html);
        $this->assertStringContainsString('id="section-queues"', $html);
        $this->assertStringContainsString('id="section-users"', $html);
        $this->assertStringContainsString('id="section-devices"', $html);
        $this->assertStringContainsString('id="section-activity"', $html);
        $this->assertStringContainsString('id="section-settings"', $html);
        $this->assertStringContainsString('id="feeForm"', $html);
        $this->assertStringContainsString('Event-opening fee', $html);
        $this->assertStringContainsString('id="section-staff"', $html);
        $this->assertStringNotContainsString('id="section-still-soon"', $html);
        $this->assertStringContainsString('id="queueApprovalsLive"', $html);
        $this->assertStringContainsString('id="queueApplicantsLive"', $html);
        $this->assertStringNotContainsString('id="queueApprovalsSoon"', $html);
        $this->assertStringNotContainsString('id="queueApplicantsSoon"', $html);
        $this->assertStringNotContainsString('not merged yet', $html);
        $this->assertStringContainsString('id="kpiEvents"', $html);
        $this->assertStringContainsString('id="kpiOrganizers"', $html);
        $this->assertStringContainsString('id="kpiApprovals"', $html);
        $this->assertStringContainsString('id="kpiApplicants"', $html);
        $this->assertStringContainsString('id="approvalsBody"', $html);
        $this->assertStringContainsString('Event approvals', $html);
        $this->assertStringContainsString('Organizer applicants', $html);
        $this->assertStringContainsString('href="/admin/event-approvals"', $html);
        $this->assertStringContainsString('href="/admin/organizer-applications"', $html);
        $this->assertStringNotContainsString('Validation override', $html);
        $this->assertStringNotContainsString('Still coming', $html);
        $this->assertStringNotContainsString('Decide a validation event by hand', $html);
        $this->assertStringNotContainsString('Sample — the owner approves', $html);
        $this->assertStringContainsString('/admin-assets/admin-dashboard.js', $html);
        $this->assertStringContainsString('/admin-assets/admin-dashboard.css', $html);
        $this->assertDoesNotMatchRegularExpression('#<script(?![^>]*\bsrc=)[^>]*>#i', $html, 'no inline scripts (CSP)');
        $this->assertStringNotContainsString('href="/organizer', $html, 'no link into the organizer panel');
        $js = file_get_contents(public_path('admin-assets/admin-dashboard.js'));
        $this->assertStringNotContainsString('localStorage', $js);
        $this->assertStringNotContainsString('sessionStorage', $js);
        $this->assertStringContainsString("'/admin/stats", $js);
        $this->assertStringContainsString("'/admin/users", $js);
        $this->assertStringContainsString("'/admin/devices", $js);
        $this->assertStringContainsString("'/admin/activity", $js);
        $this->assertStringContainsString("'/admin/platform-settings", $js);
        $this->assertStringContainsString("'/admin/staff-assignments", $js);
        $this->assertStringContainsString("'/admin/event-approval-requests", $js);
        $this->assertStringContainsString("'/admin/event-approval-requests/' + req.id + '/'", $js);
        $this->assertStringContainsString("'record-payment'", $js);
        $this->assertStringContainsString("'/admin/organizer-applications", $js);
        $this->assertStringContainsString("'approve'", $js);
        $this->assertStringContainsString("'revoke'", $js);
    }

    public function test_custom_ticket_email_field_has_room_for_its_full_placeholder(): void
    {
        // Brief G item 15 (§I defect 4): the Email placeholder was clipped at the right edge by
        // the browser's autofill icon inside the field — the input defaulted to ~20 characters
        // wide, far narrower than the 50-character placeholder. The field must be wide enough
        // for the whole placeholder plus clearance for the icon.
        $html = $this->panelPage('/admin', $this->user(Role::SUPER_ADMIN))->assertOk()->getContent();
        $this->assertStringContainsString('id="ctEmail"', $html);
        $this->assertStringContainsString('Leave blank if unknown', $html);
        $this->assertStringContainsString('no ticket email is sent', $html);
        $css = file_get_contents(public_path('admin-assets/admin-dashboard.css'));
        $this->assertMatchesRegularExpression('/#customTicketForm\s+#ctEmail\s*\{[^}]*width:\s*30rem/', $css, 'email field is wide enough for the full placeholder');
        $this->assertMatchesRegularExpression('/#customTicketForm\s+#ctEmail\s*\{[^}]*padding-right:\s*36px/', $css, 'email field clears the browser autofill icon at its right edge');
    }

    public function test_dashboard_carries_the_shared_admin_nav_slot_and_wires_it_after_sign_in(): void
    {
        // Phase 4 (shared nav): the admin dashboard is on the same shared nav as every other admin page.
        // A visitor gets the sign-in shell with an empty, hidden nav slot — no admin link leaks.
        $html = $this->get('/admin')->assertOk()->getContent();
        $this->assertStringContainsString('id="panelNav"', $html);
        $this->assertStringContainsString('data-nav-source="server"', $html);
        $this->assertStringContainsString('<link rel="stylesheet" href="/panel-assets/nav.css">', $html);
        $this->assertStringContainsString('<script src="/panel-assets/nav.js" defer></script>', $html);
        $this->assertStringNotContainsString('data-panel-nav', $html, 'no nav renders for a visitor');
        $this->assertStringContainsString('Authorization', (string) $this->get('/admin')->headers->get('Vary'));

        // The script shows the nav once the sign-in survives and hides it again on sign-out.
        $js = file_get_contents(public_path('admin-assets/admin-dashboard.js'));
        $this->assertStringContainsString('window.TickaboPanelNav.show(S.token, logout)', $js);
        $this->assertStringContainsString('window.TickaboPanelNav.hide()', $js);
        // The nav carries the sign-out now; the header Home link still goes to the main website.
        $this->assertStringContainsString('href="/"', $html);
    }

    public function test_queue_apis_answer_200_now_both_flows_are_merged_so_the_dashboard_shows_live_counts(): void
    {
        // The event-approval (Phase 3.1) and organizer-applicant (Phase 3.2) flows merged
        // (PRs #38 + #37), so their queue APIs exist on this base — the dashboard shows live
        // counts for each. No Coming Soon card exists for either queue any more (portal QA #5).
        $super = $this->user(Role::SUPER_ADMIN);
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/event-approval-requests?status=pending&per_page=1')->assertOk();
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/organizer-applications?status=pending&per_page=1')->assertOk();
    }

    public function test_dashboard_approvals_section_decides_a_real_request(): void
    {
        // Phase 4 slice 1: the dashboard's Event approvals section lists the pending
        // request and decides it with the same three calls its script makes
        // (record-payment, approve, reject). Creating the draft auto-files the request.
        $org = $this->organizer();
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $eventId = $this->actingAs($owner, 'sanctum')->postJson('/api/organizer/events', [
            'organizer_id' => $org->id, 'title' => 'Dhaka Jazz Night', 'venue' => 'ICCB',
            'starts_at' => now()->addDays(30)->toIso8601String(), 'ends_at' => now()->addDays(30)->addHours(4)->toIso8601String(),
        ])->assertCreated()->json('data.id');
        $reqId = $this->actingAs($owner, 'sanctum')
            ->getJson("/api/organizer/events/{$eventId}/approval-request")->assertOk()->json('data.id');

        $super = $this->user(Role::SUPER_ADMIN);
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/event-approval-requests?status=pending&per_page=10')
            ->assertOk()->assertJsonPath('data.0.id', $reqId)->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.0.event.title', 'Dhaka Jazz Night');
        $this->actingAs($super, 'sanctum')
            ->postJson("/api/admin/event-approval-requests/{$reqId}/record-payment", ['fee_payment_note' => 'bKash TrxID 9HX1234567'])
            ->assertOk()->assertJsonPath('data.fee_payment_note', 'bKash TrxID 9HX1234567');
        $this->actingAs($super, 'sanctum')
            ->postJson("/api/admin/event-approval-requests/{$reqId}/approve", [])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/event-approval-requests?status=pending&per_page=10')
            ->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_super_admin_sees_real_activity_and_staff_sections(): void
    {
        $org = $this->organizer();
        [$event, $gate, $type] = $this->publishedEvent($org);
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device(Device::STATUS_APPROVED, $org->id);
        $id = $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$event->id}/staff", [
            'user_id' => $staff->id, 'gate_id' => $gate->id, 'device_id' => $dev['device']->id,
            'starts_at' => now()->subHour()->toIso8601String(), 'ends_at' => now()->addHours(8)->toIso8601String(),
        ])->assertCreated()->json('data.id');

        $super = $this->user(Role::SUPER_ADMIN);
        // Activity: the staff assignment above was audited, so the log is not empty.
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/activity?per_page=25')->assertOk()
            ->assertJsonPath('data.0.action', 'staff.assigned');
        // Staff: list shows the assignment, revoke works from the dashboard's endpoint.
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/staff-assignments')->assertOk()
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.status', 'active');
        $this->actingAs($super, 'sanctum')->postJson("/api/admin/staff-assignments/{$id}/revoke", ['reason' => 'Shift ended early'])
            ->assertOk()->assertJsonPath('data.status', 'revoked');
    }

    public function test_admin_without_the_grants_sees_neither_activity_nor_staff(): void
    {
        $plain = $this->user(Role::ADMIN);
        $this->actingAs($plain, 'sanctum')->getJson('/api/admin/activity')->assertForbidden();
        $this->actingAs($plain, 'sanctum')->getJson('/api/admin/staff-assignments')->assertForbidden();

        $granted = $this->user(Role::ADMIN, null, ['admin.activity.view', 'staff.manage']);
        $this->actingAs($granted, 'sanctum')->getJson('/api/admin/activity')->assertOk();
        $this->actingAs($granted, 'sanctum')->getJson('/api/admin/staff-assignments')->assertOk();
    }

    public function test_organizer_and_customer_cannot_list_users_and_customer_cannot_list_devices(): void
    {
        $org = $this->organizer();
        $organizer = $this->user(Role::ORGANIZER, $org->id);
        $customer = $this->user(Role::CUSTOMER);
        foreach ([$organizer, $customer] as $u) {
            $this->actingAs($u, 'sanctum')->getJson('/api/admin/users')->assertForbidden();
        }
        $this->actingAs($customer, 'sanctum')->getJson('/api/admin/devices')->assertForbidden();
        // An organizer CAN list devices through the API — scoped to their own organizer only.
        // The dashboard still refuses them: its sign-in gate checks /api/auth/me for an
        // admin role before it ever loads a section.
        $this->actingAs($organizer, 'sanctum')->getJson('/api/admin/devices')->assertOk()
            ->assertJsonPath('data', []);
    }

    public function test_super_admin_lists_users_and_devices_and_admin_with_grants_sees_theirs(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/users')->assertOk();
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/devices')->assertOk();

        $granted = $this->user(Role::ADMIN, null, ['admin.users.view']);
        $this->actingAs($granted, 'sanctum')->getJson('/api/admin/users')->assertOk();
        $this->actingAs($granted, 'sanctum')->getJson('/api/admin/devices')->assertForbidden();
    }

    public function test_analytics_and_events_footers_expose_no_api_endpoint_paths(): void
    {
        // Brief G item 22 (§N2): Brief F forbade exposing raw endpoint names in footers.
        // The rendered #analytics and #events footers must carry no "/api/" path, while
        // keeping the human-readable meaning (paid-orders revenue, distinct-ticket
        // check-ins, cancelled events included).
        $html = $this->panelPage('/admin', $this->user(Role::SUPER_ADMIN))->assertOk()->getContent();
        $this->assertStringNotContainsString('/api/admin/analytics', $html);
        $this->assertStringNotContainsString('/api/admin/events', $html);
        $this->assertStringNotContainsString('Source: GET', $html);
        $this->assertStringContainsString('Revenue is paid orders only; check-ins count distinct tickets with a valid scan.', $html);
        $this->assertStringContainsString('Every event, cancelled ones included.', $html);
    }

    public function test_home_goes_back_to_the_main_website_not_the_dashboard(): void
    {
        // Owner rule (2026-11-30, PATCH-14): after login, Home takes the user back to the main
        // website (ticket buying). The brand is the Home link and the header carries an explicit
        // Home link too; neither points into the panel.
        $html = $this->get('/admin')->assertOk()->getContent();
        // Brief E §2: the shared brand (logo = Home link) in the header.
        $this->assertMatchesRegularExpression('#<a class="tk-brand brand" href="/"[^>]*>#', $html);
        $this->assertStringContainsString('<a href="/">Home</a>', $html);
        $this->assertStringNotContainsString('href="/organizer', $html, 'no link into the organizer panel');
    }
}
