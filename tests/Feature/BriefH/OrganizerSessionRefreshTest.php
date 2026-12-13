<?php

namespace Tests\Feature\BriefH;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\Organizer;
use App\Modules\Identity\Models\OrganizerApplication;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRoleAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsTickabo;
use Tests\TestCase;

/**
 * Brief H H-F2: after admin approval, the newly approved organizer must NOT need a fresh
 * Organizer-side sign-in. The applicant's pre-approval token is a customer-portal token and
 * the organizer panel takes an organizer-portal token only (Brief E §5), so the role granted
 * by approval never reached the old session. The fix is a token swap — POST /api/auth/portal —
 * authenticated by the existing token, with the role re-resolved fresh from the database, so
 * the approval takes effect without a password re-entry. Each token still carries exactly one
 * portal ability, and the panel gate still refuses a token of the wrong portal.
 */
class OrganizerSessionRefreshTest extends TestCase
{
    use BuildsTickabo;
    use RefreshDatabase;

    private function login(User $user, string $portal): string
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/auth/login', [
            'email' => $user->email, 'password' => 'password', 'portal' => $portal,
        ])->assertOk()->json('token');
    }

    /** What session.js sends to mount a page: the same URL, the token in the Authorization header. */
    private function mount(string $url, ?string $token): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $res = $this->withHeaders(array_filter(['Authorization' => $token ? 'Bearer '.$token : null, 'X-Tickabo-Panel' => 'mount']))->get($url);
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $res;
    }

    private function pendingApplication(User $applicant): OrganizerApplication
    {
        return OrganizerApplication::create([
            'user_id' => $applicant->id, 'document_type' => 'nid',
            'document_path' => 'organizer-applications/x/nid.pdf', 'status' => OrganizerApplication::STATUS_PENDING,
        ]);
    }

    private function approve(OrganizerApplication $app, User $admin): TestResponse
    {
        return $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/organizer-applications/{$app->id}/approve", []);
    }

    private function tokenAbilities(string $plainToken): ?array
    {
        $id = explode('|', $plainToken)[0];
        $abilities = DB::table('personal_access_tokens')->where('id', $id)->value('abilities');

        return $abilities === null ? null : json_decode($abilities, true);
    }

    public function test_approved_applicant_opens_the_organizer_panel_with_the_pre_approval_session(): void
    {
        $applicant = $this->user(Role::CUSTOMER);
        $superAdmin = $this->user(Role::SUPER_ADMIN);
        $app = $this->pendingApplication($applicant);

        // The applicant's sign-in from BEFORE the approval: a customer-portal token.
        $customerToken = $this->login($applicant, 'customer');
        $this->assertSame(['portal:customer'], $this->tokenAbilities($customerToken));

        // While the application is pending, the swap is refused — and says so.
        $this->withToken($customerToken)->postJson('/api/auth/portal', ['portal' => 'organizer'])
            ->assertForbidden()
            ->assertJsonPath('application_status', OrganizerApplication::STATUS_PENDING);
        $this->withoutToken();

        // Super Admin approves: one transaction, Organizer + organizer role, audited.
        $this->approve($app, $superAdmin)->assertOk()
            ->assertJsonPath('data.status', OrganizerApplication::STATUS_APPROVED);
        $this->app['auth']->forgetGuards(); // actingAs above must not leak into the token calls below
        $organizerId = Organizer::query()->where('name', $applicant->name)->value('id');
        $this->assertNotNull($organizerId);
        $this->assertTrue(UserRoleAssignment::query()->where('user_id', $applicant->id)
            ->whereHas('role', fn ($q) => $q->where('key', Role::ORGANIZER))->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'organizer.application.approved')->exists());

        // The SAME pre-approval session now swaps to an organizer token — no fresh sign-in,
        // no password re-entry. The new token carries exactly the organizer portal ability.
        $swap = $this->withToken($customerToken)->postJson('/api/auth/portal', ['portal' => 'organizer'])
            ->assertOk()
            ->assertJsonPath('portal', 'organizer')
            ->assertJsonPath('home', '/organizer');
        $organizerToken = $swap->json('token');
        $this->assertNotEmpty($organizerToken);
        $this->assertNotSame($customerToken, $organizerToken);
        $this->assertSame(['portal:organizer'], $this->tokenAbilities($organizerToken));
        // The old token is untouched: still a customer token, still valid as one.
        $this->assertSame(['portal:customer'], $this->tokenAbilities($customerToken));
        $this->withoutToken();

        // The organizer panel opens with the swapped token: page mount + organizer API.
        $this->mount('/organizer', $organizerToken)->assertOk();
        $this->withToken($organizerToken)->getJson('/api/organizer/events')->assertOk();
        $this->withoutToken();

        // The old customer token still cannot open the organizer side (separation kept),
        // but still works as the customer session it is.
        $this->mount('/organizer', $customerToken)->assertForbidden();
        $this->withToken($customerToken)->getJson('/api/organizer/events')->assertForbidden();
        $this->withToken($customerToken)->getJson('/api/auth/me')->assertOk()
            ->assertJsonPath('data.portal', 'customer');
        $this->withoutToken();
    }

    public function test_non_approved_user_is_still_gated_from_the_organizer_panel(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $token = $this->login($customer, 'customer');

        // No application at all: refusal names the apply path (H-I2), no application status.
        $this->withToken($token)->postJson('/api/auth/portal', ['portal' => 'organizer'])
            ->assertForbidden()
            ->assertJsonPath('application_status', null)
            ->assertJsonPath('message', 'This is not an organizer account yet. You can apply to become an organizer on the organizer application page.');
        $this->assertTrue(AuditLog::query()->where('action', 'auth.portal.switch')->where('result', 'failure')->exists());

        // And the gate itself still refuses the customer token on the organizer side.
        $this->mount('/organizer', $token)->assertForbidden();
        $this->withToken($token)->getJson('/api/organizer/events')->assertForbidden();
        $this->withoutToken();
    }

    public function test_rejected_applicant_cannot_swap_to_the_organizer_portal(): void
    {
        $applicant = $this->user(Role::CUSTOMER);
        $superAdmin = $this->user(Role::SUPER_ADMIN);
        $app = $this->pendingApplication($applicant);
        $this->actingAs($superAdmin, 'sanctum')
            ->postJson("/api/admin/organizer-applications/{$app->id}/reject", ['reason' => 'Document unreadable.'])
            ->assertOk();

        $token = $this->login($applicant, 'customer');
        $this->withToken($token)->postJson('/api/auth/portal', ['portal' => 'organizer'])
            ->assertForbidden()
            ->assertJsonPath('application_status', OrganizerApplication::STATUS_REJECTED);
        $this->withoutToken();
    }

    public function test_swap_cannot_reach_a_portal_the_account_may_not_enter(): void
    {
        // An organizer (no admin role) cannot swap to the admin portal.
        $organizer = $this->organizer();
        $orgUser = $this->user(Role::ORGANIZER, $organizer->id);
        $orgToken = $this->login($orgUser, 'organizer');
        $this->withToken($orgToken)->postJson('/api/auth/portal', ['portal' => 'admin'])->assertForbidden();
        $this->withoutToken();

        // An admin (no organizer role) cannot swap to the organizer portal.
        $admin = $this->user(Role::ADMIN);
        $adminToken = $this->login($admin, 'admin');
        $this->withToken($adminToken)->postJson('/api/auth/portal', ['portal' => 'organizer'])->assertForbidden();
        $this->withoutToken();

        // A multi-role account CAN swap between the portals it holds — the gate is the role.
        $owner = $this->user(Role::SUPER_ADMIN);
        UserRoleAssignment::create(['user_id' => $owner->id, 'role_id' => Role::idFor(Role::ORGANIZER), 'scope_type' => null, 'scope_id' => null]);
        $ownerToken = $this->login($owner, 'admin');
        $this->withToken($ownerToken)->postJson('/api/auth/portal', ['portal' => 'organizer'])
            ->assertOk()->assertJsonPath('portal', 'organizer');
        $this->withoutToken();
    }

    public function test_swap_needs_a_sign_in_and_a_valid_portal(): void
    {
        $this->postJson('/api/auth/portal', ['portal' => 'organizer'])->assertUnauthorized();

        $customer = $this->user(Role::CUSTOMER);
        $token = $this->login($customer, 'customer');
        $this->withToken($token)->postJson('/api/auth/portal', ['portal' => 'nope'])->assertStatus(422);
        $this->withToken($token)->postJson('/api/auth/portal', [])->assertStatus(422);
        $this->withoutToken();
    }

    public function test_review_only_admin_still_gets_403_on_approve(): void
    {
        $applicant = $this->user(Role::CUSTOMER);
        $app = $this->pendingApplication($applicant);
        // May review the queue, but has no admin.roles.manage grant for the new organizer.
        $reviewer = $this->user(Role::ADMIN, null, ['organizer.applications.review']);

        $this->actingAs($reviewer, 'sanctum')
            ->postJson("/api/admin/organizer-applications/{$app->id}/approve", [])
            ->assertForbidden();

        // Nothing changed: still pending, no Organizer, no role granted.
        $this->assertSame(OrganizerApplication::STATUS_PENDING, $app->fresh()->status);
        $this->assertFalse(Organizer::query()->where('name', $applicant->name)->exists());
        $this->assertFalse(UserRoleAssignment::query()->where('user_id', $applicant->id)
            ->whereHas('role', fn ($q) => $q->where('key', Role::ORGANIZER))->exists());
        $this->assertFalse(AuditLog::query()->where('action', 'organizer.application.approved')->exists());
    }

    public function test_applicant_page_offers_the_open_dashboard_button_and_calls_the_swap(): void
    {
        $applicant = $this->user(Role::CUSTOMER);
        $html = $this->panelPage('/organizer-application', $applicant)->assertOk()->getContent();
        $this->assertStringContainsString('id="openOrganizerBtn"', $html);
        $this->assertStringContainsString('Open organizer dashboard', $html);

        $js = (string) file_get_contents(public_path('applicant-assets/organizer-application.js'));
        $this->assertStringContainsString("'/auth/portal'", $js);
        $this->assertStringContainsString("portal: 'organizer'", $js);
        $this->assertStringContainsString('TickaboSession.adopt', $js);
    }
}
