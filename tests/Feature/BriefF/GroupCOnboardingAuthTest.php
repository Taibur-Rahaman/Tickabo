<?php

namespace Tests\Feature\BriefF;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Mail\PasswordResetMail;
use App\Modules\Identity\Models\OrganizerApplication;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRoleAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Brief F group C — onboarding / auth (points 8, 9, 10, 11, 12, 20).
 */
class GroupCOnboardingAuthTest extends TestCase
{
    use RefreshDatabase;

    // ---------------------------------------------------------- point 10c

    public function test_super_admin_approving_their_own_application_works(): void
    {
        Storage::fake('local');
        // The owner approving their own application was refused as a self-change
        // ("You are not allowed to make this role change.") — approval is an admin review
        // decision, and the organizer role is its consequence, so it must go through.
        $superAdmin = $this->user(Role::SUPER_ADMIN);
        $app = OrganizerApplication::create([
            'user_id' => $superAdmin->id, 'document_type' => 'nid',
            'document_path' => 'organizer-applications/x/nid.pdf', 'status' => OrganizerApplication::STATUS_PENDING,
        ]);

        $res = $this->actingAs($superAdmin, 'sanctum')
            ->postJson("/api/admin/organizer-applications/{$app->id}/approve", [])
            ->assertOk()
            ->assertJsonPath('data.status', OrganizerApplication::STATUS_APPROVED);
        $organizerId = $res->json('data.organizer_id');
        $this->assertNotNull($organizerId);
        $this->assertTrue(UserRoleAssignment::query()->where('user_id', $superAdmin->id)
            ->where('scope_id', $organizerId)->whereHas('role', fn ($q) => $q->where('key', Role::ORGANIZER))->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'organizer.application.approved')->exists());
    }

    public function test_self_role_change_outside_approval_is_still_refused(): void
    {
        $superAdmin = $this->user(Role::SUPER_ADMIN);
        $organizer = $this->organizer();
        $this->actingAs($superAdmin, 'sanctum')
            ->postJson("/api/admin/users/{$superAdmin->id}/roles", ['action' => 'assign', 'role' => Role::ORGANIZER, 'organizer_id' => $organizer->id])
            ->assertForbidden()
            ->assertJsonPath('reason', 'self_change');
    }

    // ---------------------------------------------------------- points 8 + 10a

    public function test_pending_applicant_is_told_the_application_is_pending_at_organizer_login(): void
    {
        $applicant = $this->user(Role::CUSTOMER);
        OrganizerApplication::create([
            'user_id' => $applicant->id, 'document_type' => 'nid',
            'document_path' => 'organizer-applications/x/nid.pdf', 'status' => OrganizerApplication::STATUS_PENDING,
        ]);

        $this->postJson('/api/auth/login', [
            'email' => $applicant->email, 'password' => 'password', 'portal' => 'organizer',
        ])->assertForbidden()
            ->assertJsonPath('application_status', OrganizerApplication::STATUS_PENDING)
            ->assertJsonFragment(['message' => 'Your organizer application is still pending review. The Tickabo team will check your ID proof and contact you. You can see the status on the organizer application page.']);
    }

    public function test_rejected_applicant_is_told_they_may_apply_again_at_organizer_login(): void
    {
        $applicant = $this->user(Role::CUSTOMER);
        OrganizerApplication::create([
            'user_id' => $applicant->id, 'document_type' => 'nid',
            'document_path' => 'organizer-applications/x/nid.pdf', 'status' => OrganizerApplication::STATUS_REJECTED,
            'review_reason' => 'Document unreadable.',
        ]);

        $this->postJson('/api/auth/login', [
            'email' => $applicant->email, 'password' => 'password', 'portal' => 'organizer',
        ])->assertForbidden()
            ->assertJsonPath('application_status', OrganizerApplication::STATUS_REJECTED)
            // Brief H item H-I2: the rejection names the admin's reason and the re-apply path.
            ->assertJsonPath('review_reason', 'Document unreadable.')
            ->assertJsonFragment(['message' => 'Your organizer application was not approved. Reason: Document unreadable. You can apply again on the organizer application page.']);
    }

    public function test_organizer_login_without_any_application_names_the_apply_path(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $this->postJson('/api/auth/login', [
            'email' => $customer->email, 'password' => 'password', 'portal' => 'organizer',
        ])->assertForbidden()
            ->assertJsonPath('application_status', null)
            // Brief H item H-I2: no application is its own state — the apply path is named.
            ->assertJsonPath('message', 'This is not an organizer account yet. You can apply to become an organizer on the organizer application page.');
    }

    public function test_account_holding_the_organizer_role_opens_the_organizer_panel(): void
    {
        $organizer = $this->organizer();
        $user = $this->user(Role::ORGANIZER, $organizer->id);
        $login = $this->postJson('/api/auth/login', [
            'email' => $user->email, 'password' => 'password', 'portal' => 'organizer',
        ])->assertOk();
        $token = $login->json('token');
        $this->assertNotEmpty($token);
        // The panel itself opens with that token (the 19:16 live rejection is not reproduced
        // when the role is held: the gate is the role, and it works).
        $this->withToken($token)->get('/organizer')->assertOk();
        $this->withoutToken();
    }

    public function test_organizer_pages_carry_the_become_an_organizer_entry(): void
    {
        // Check-in section (point 8b): the entry lives in the organizer area's check-in section.
        $organizer = $this->organizer();
        $user = $this->user(Role::ORGANIZER, $organizer->id);
        $html = $this->panelPage('/organizer', $user)->assertOk()->getContent();
        $this->assertStringContainsString('Become an organizer', $html);
        $this->assertStringContainsString('href="/organizer-application"', $html);
        // Sign-in gate: the same entry is present (hidden) for a refused sign-in.
        $shell = $this->get('/organizer')->assertOk()->getContent();
        $this->assertStringContainsString('id="becomeOrganizer"', $shell);
        $this->assertStringContainsString('href="/organizer-application"', $shell);
    }

    // ---------------------------------------------------------- point 9

    public function test_application_page_shows_status_process_and_rules_when_signed_in(): void
    {
        $user = $this->user(Role::CUSTOMER);
        $html = $this->panelPage('/organizer-application', $user)->assertOk()->getContent();
        foreach (['Your organizer application', 'How it works', 'Basic rules for organizers',
            'Send your ID proof', 'The Tickabo team checks it by hand', 'approval is never automatic'] as $line) {
            $this->assertStringContainsString($line, $html);
        }
        // The sign-in card no longer flashes first: it starts hidden in the shell.
        $this->assertStringContainsString('<section id="view-login" hidden>', $html);
    }

    public function test_application_page_shell_hides_the_signed_in_sections_from_visitors(): void
    {
        $html = $this->get('/organizer-application')->assertOk()->getContent();
        $this->assertStringNotContainsString('How it works', $html);
        $this->assertStringNotContainsString('Basic rules for organizers', $html);
    }

    // ---------------------------------------------------------- point 10b

    public function test_organizers_page_shows_the_duplicate_email_next_step(): void
    {
        $html = $this->get('/organizers')->assertOk()->getContent();
        $this->assertStringContainsString('data-signup-existing', $html);
        $this->assertStringContainsString('View my application', $html);
        $this->assertStringContainsString('href="/organizer-application"', $html);
    }

    // ---------------------------------------------------------- point 11

    public function test_bare_reset_password_page_offers_a_new_reset_link_instead_of_a_dead_end(): void
    {
        $html = $this->get('/reset-password')->assertOk()->getContent();
        $this->assertStringContainsString('This reset link is incomplete', $html);
        $this->assertStringContainsString('id="forgotForm"', $html);
        $this->assertStringContainsString('Send a new reset link', $html);
        $this->assertStringNotContainsString('id="resetForm"', $html);
        $js = (string) file_get_contents(public_path('reset-password-assets/reset-password.js'));
        $this->assertStringContainsString('/auth/password/forgot', $js);
    }

    public function test_forgot_email_carries_the_full_reset_link_with_token_and_email(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'reset.me@example.test']);
        $this->postJson('/api/auth/password/forgot', ['email' => 'reset.me@example.test'])->assertOk();
        Mail::assertSent(PasswordResetMail::class, fn (PasswordResetMail $m) => $m->hasTo('reset.me@example.test'));
        /** @var PasswordResetMail $mail */
        $mail = Mail::sent(PasswordResetMail::class)->first();
        $this->assertStringStartsWith(rtrim((string) config('app.url'), '/').'/reset-password?', $mail->url);
        parse_str((string) parse_url($mail->url, PHP_URL_QUERY), $q);
        $this->assertSame('reset.me@example.test', $q['email']);
        $this->assertNotSame('', $q['token']);
        $this->assertStringContainsString(e($mail->url), $mail->render());
    }

    // ---------------------------------------------------------- point 12

    public function test_super_admin_can_send_a_password_reset_and_the_password_is_unchanged(): void
    {
        Mail::fake();
        $superAdmin = $this->user(Role::SUPER_ADMIN);
        $target = $this->user(Role::CUSTOMER);
        $target->forceFill(['password' => 'OldPass#12345'])->save();
        $oldHash = $target->fresh()->password;

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson("/api/admin/users/{$target->id}/password-reset", [])
            ->assertOk()
            ->assertJsonPath('message', 'A password reset email has been sent to '.$target->email.'.');

        Mail::assertSent(PasswordResetMail::class, fn (PasswordResetMail $m) => $m->hasTo($target->email));
        $this->assertSame($oldHash, $target->fresh()->password, 'the admin never sets or learns the password');
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.password_reset_sent', 'result' => 'success', 'actor_user_id' => $superAdmin->id, 'resource_id' => $target->id]);

        // The emailed link really resets the target's password.
        /** @var PasswordResetMail $mail */
        $mail = Mail::sent(PasswordResetMail::class)->first();
        parse_str((string) parse_url($mail->url, PHP_URL_QUERY), $q);
        $this->postJson('/api/auth/password/reset', ['email' => $target->email, 'token' => $q['token'], 'password' => 'Brand-New-Pass-2026'])->assertOk();
        $this->assertTrue(Hash::check('Brand-New-Pass-2026', $target->fresh()->password));
    }

    public function test_only_super_admin_may_send_a_password_reset(): void
    {
        Mail::fake();
        $admin = $this->user(Role::ADMIN, null, ['admin.users.view', 'admin.roles.manage']);
        $target = $this->user(Role::CUSTOMER);
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/users/{$target->id}/password-reset", [])
            ->assertForbidden();
        Mail::assertNothingSent();
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.password_reset_sent', 'result' => 'denied', 'actor_user_id' => $admin->id]);
    }

    public function test_admin_reset_for_a_suspended_account_is_refused_plainly(): void
    {
        Mail::fake();
        $superAdmin = $this->user(Role::SUPER_ADMIN);
        $target = $this->user(Role::CUSTOMER);
        $target->forceFill(['status' => User::STATUS_SUSPENDED])->save();
        $this->actingAs($superAdmin, 'sanctum')
            ->postJson("/api/admin/users/{$target->id}/password-reset", [])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This account is suspended, so no reset email was sent.');
        Mail::assertNothingSent();
    }

    public function test_users_list_says_whether_the_actor_may_reset_passwords(): void
    {
        $superAdmin = $this->user(Role::SUPER_ADMIN);
        $this->actingAs($superAdmin, 'sanctum')->getJson('/api/admin/users')
            ->assertOk()->assertJsonPath('actor_is_super_admin', true);
        $admin = $this->user(Role::ADMIN, null, ['admin.users.view']);
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/users')
            ->assertOk()->assertJsonPath('actor_is_super_admin', false);
    }

    // ---------------------------------------------------------- point 20

    public function test_admin_users_page_server_renders_the_first_page(): void
    {
        $superAdmin = $this->user(Role::SUPER_ADMIN);
        $customer = $this->user(Role::CUSTOMER);
        $html = $this->panelPage('/admin', $superAdmin)->assertOk()->getContent();
        $this->assertStringContainsString($customer->email, $html);
        $this->assertStringContainsString($customer->name, $html);
        $this->assertStringContainsString('data-action="change-role"', $html);
        $this->assertStringContainsString('data-action="reset-password"', $html);
        $this->assertStringContainsString('users, oldest first', $html);
        // Real rows replace the skeleton in the users table on first paint (the devices
        // table keeps its own skeleton — out of scope for this point).
        $usersBody = strstr($html, '<tbody id="usersBody">');
        $usersBody = $usersBody === false ? '' : strstr($usersBody, '</tbody>', true);
        $this->assertStringNotContainsString('skel-row', $usersBody, 'real rows replace the skeleton on first paint');
    }

    public function test_admin_users_page_shell_leaks_no_user_data_to_visitors(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $html = $this->get('/admin')->assertOk()->getContent();
        $this->assertStringNotContainsString($customer->email, $html);
        // The signed-in console (including the server-rendered users table) is empty in the shell.
        $this->assertStringNotContainsString('id="usersBody"', $html);
        $this->assertStringNotContainsString('data-action="change-role"', $html);
    }

    public function test_non_super_admin_users_page_has_no_reset_button(): void
    {
        $admin = $this->user(Role::ADMIN, null, ['admin.users.view']);
        $html = $this->panelPage('/admin', $admin)->assertOk()->getContent();
        $this->assertStringNotContainsString('data-action="reset-password"', $html);
    }
}
