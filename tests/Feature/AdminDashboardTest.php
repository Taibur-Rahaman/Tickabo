<?php

namespace Tests\Feature;

use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 3.4 — admin dashboard sample (GET /admin).
 * Shell assertions only for the page itself, as in OrganizerApplicationPagesTest: the page
 * holds no data, sets no cookies, and runs its shipped script (token in memory only, no
 * Web Storage, no external URLs). The section visibility the script enforces (Super Admin
 * sees everything; Admin only what their grants allow; everyone else nothing) is covered
 * at the API level below — the script hides a section whose list call answers 403.
 *
 * Fix 3 (OD-043): what exists stays real. Activity log + staff assignments are real sections
 * on existing APIs; each approval queue calls its real queue API and shows Coming Soon ONLY
 * when the API answers 404 (that flow is not merged yet). Both queue flows are merged now
 * (Phases 3.1 + 3.2, PRs #38 + #37), so both queue APIs answer 200 and the dashboard shows
 * live counts. Only the validation override has no list API yet, so only it stays Coming Soon.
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
        $this->assertStringContainsString('id="section-queues"', $html);
        $this->assertStringContainsString('id="section-users"', $html);
        $this->assertStringContainsString('id="section-devices"', $html);
        $this->assertStringContainsString('id="section-activity"', $html);
        $this->assertStringContainsString('id="section-staff"', $html);
        $this->assertStringContainsString('id="section-still-soon"', $html);
        $this->assertStringContainsString('id="queueApprovalsLive"', $html);
        $this->assertStringContainsString('id="queueApprovalsSoon"', $html);
        $this->assertStringContainsString('id="queueApplicantsLive"', $html);
        $this->assertStringContainsString('id="queueApplicantsSoon"', $html);
        $this->assertStringContainsString('Event approvals', $html);
        $this->assertStringContainsString('Organizer applicants', $html);
        $this->assertStringContainsString('href="/admin/event-approvals"', $html);
        $this->assertStringContainsString('href="/admin/organizer-applications"', $html);
        $this->assertStringContainsString('Validation override', $html);
        $this->assertStringContainsString('Coming soon', $html);
        $this->assertStringContainsString('/admin-assets/admin-dashboard.js', $html);
        $this->assertStringContainsString('/admin-assets/admin-dashboard.css', $html);
        $this->assertDoesNotMatchRegularExpression('#<script(?![^>]*\bsrc=)[^>]*>#i', $html, 'no inline scripts (CSP)');
        $this->assertStringNotContainsString('href="/organizer', $html, 'no link into the organizer panel');
        $js = file_get_contents(public_path('admin-assets/admin-dashboard.js'));
        $this->assertStringNotContainsString('localStorage', $js);
        $this->assertStringNotContainsString('sessionStorage', $js);
        $this->assertStringContainsString("'/admin/users", $js);
        $this->assertStringContainsString("'/admin/devices", $js);
        $this->assertStringContainsString("'/admin/activity", $js);
        $this->assertStringContainsString("'/admin/staff-assignments", $js);
        $this->assertStringContainsString("'/admin/event-approval-requests", $js);
        $this->assertStringContainsString("'/admin/organizer-applications", $js);
        $this->assertStringContainsString("'approve'", $js);
        $this->assertStringContainsString("'revoke'", $js);
    }

    public function test_queue_apis_answer_200_now_both_flows_are_merged_so_the_dashboard_shows_live_counts(): void
    {
        // The event-approval (Phase 3.1) and organizer-applicant (Phase 3.2) flows merged
        // (PRs #38 + #37), so their queue APIs exist on this base — the dashboard shows live
        // counts for each, not the Coming Soon fallback. The fallback still triggers only
        // when an API answers 404.
        $super = $this->user(Role::SUPER_ADMIN);
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/event-approval-requests?status=pending&per_page=1')->assertOk();
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/organizer-applications?status=pending&per_page=1')->assertOk();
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

    public function test_home_goes_back_to_the_main_website_not_the_dashboard(): void
    {
        // Owner rule (2026-11-30, PATCH-14): after login, Home takes the user back to the main
        // website (ticket buying). The brand is the Home link and the header carries an explicit
        // Home link too; neither points into the panel.
        $html = $this->get('/admin')->assertOk()->getContent();
        $this->assertStringContainsString('<a class="brand" href="/">Tickabo · Admin dashboard</a>', $html);
        $this->assertStringContainsString('<a href="/">Home</a>', $html);
        $this->assertStringNotContainsString('href="/organizer', $html, 'no link into the organizer panel');
    }
}
