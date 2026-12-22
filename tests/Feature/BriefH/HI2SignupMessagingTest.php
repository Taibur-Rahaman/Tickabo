<?php

namespace Tests\Feature\BriefH;

use App\Modules\Identity\Models\OrganizerApplication;
use App\Modules\Identity\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Brief H item H-I2 — Signup / panel messaging.
 *
 * Root cause: the login API 403 already carried an application-aware message
 * (pending / rejected / no application), but the organizer panel gate showed generic
 * text, so the applicant could not tell their state; and a duplicate-email signup
 * answered a generic 422 with no "email taken" wording.
 */
class HI2SignupMessagingTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Dhaka-Concert-2026';

    // ---------------------------------------------------------- duplicate email

    public function test_duplicate_email_signup_names_the_registered_email(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Original', 'email' => 'nadia@example.com', 'password' => self::PASSWORD,
        ])->assertCreated();

        $this->postJson('/api/auth/register', [
            'name' => 'Impostor', 'email' => 'NADIA@example.com', 'password' => 'Another-Pass-9999',
        ])->assertStatus(422)
            ->assertJsonPath('message', 'This email is already registered — sign in or reset your password.');
    }

    public function test_duplicate_email_on_the_organizer_signup_flag_names_the_registered_email_too(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Original', 'email' => 'nadia@example.com', 'password' => self::PASSWORD,
            'organizer_signup' => true,
        ])->assertCreated();

        $this->postJson('/api/auth/register', [
            'name' => 'Impostor', 'email' => 'nadia@example.com', 'password' => 'Another-Pass-9999',
            'organizer_signup' => true,
        ])->assertStatus(422)
            ->assertJsonPath('message', 'This email is already registered — sign in or reset your password.');
        // No second application was filed for the duplicate attempt.
        $this->assertSame(1, OrganizerApplication::query()->count());
    }

    // ---------------------------------------------------------- login 403 states

    public function test_rejected_login_names_the_reason_and_the_re_apply_path(): void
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
            ->assertJsonPath('review_reason', 'Document unreadable.')
            ->assertJsonFragment(['message' => 'Your organizer application was not approved. Reason: Document unreadable. You can apply again on the organizer application page.']);
    }

    public function test_rejected_login_without_a_reason_still_names_the_re_apply_path(): void
    {
        $applicant = $this->user(Role::CUSTOMER);
        OrganizerApplication::create([
            'user_id' => $applicant->id, 'document_type' => 'nid',
            'document_path' => 'organizer-applications/x/nid.pdf', 'status' => OrganizerApplication::STATUS_REJECTED,
            'review_reason' => null,
        ]);

        $this->postJson('/api/auth/login', [
            'email' => $applicant->email, 'password' => 'password', 'portal' => 'organizer',
        ])->assertForbidden()
            ->assertJsonPath('application_status', OrganizerApplication::STATUS_REJECTED)
            ->assertJsonPath('message', 'Your organizer application was not approved. You can apply again on the organizer application page.');
    }

    public function test_pending_login_message_is_unchanged(): void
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

    public function test_customer_without_any_application_is_named_the_apply_path(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $this->postJson('/api/auth/login', [
            'email' => $customer->email, 'password' => 'password', 'portal' => 'organizer',
        ])->assertForbidden()
            ->assertJsonPath('application_status', null)
            ->assertJsonPath('message', 'This is not an organizer account yet. You can apply to become an organizer on the organizer application page.');
    }

    public function test_admin_without_any_application_keeps_the_plain_refusal(): void
    {
        $admin = $this->user(Role::SUPER_ADMIN);
        $this->postJson('/api/auth/login', [
            'email' => $admin->email, 'password' => 'password', 'portal' => 'organizer',
        ])->assertForbidden()
            ->assertJsonPath('application_status', null)
            ->assertJsonPath('message', 'This is not an organizer account. Switch to the correct tab above and sign in again.');
    }

    // ---------------------------------------------------------- panel gate lookup

    public function test_the_refused_panel_token_can_still_read_its_own_application_state(): void
    {
        // The panel gate refuses this account, but the gate-denial lookup the organizer
        // dashboard runs (GET /api/organizer-applications/mine) works with the same
        // customer token — that is what lets the panel show the application-aware message.
        $applicant = $this->user(Role::CUSTOMER);
        OrganizerApplication::create([
            'user_id' => $applicant->id, 'document_type' => 'nid',
            'document_path' => 'organizer-applications/x/nid.pdf', 'status' => OrganizerApplication::STATUS_REJECTED,
            'review_reason' => 'Document unreadable.',
        ]);

        $this->panelPage('/organizer', $applicant)->assertForbidden();

        $this->actingAs($applicant, 'sanctum')->getJson('/api/organizer-applications/mine')->assertOk()
            ->assertJsonPath('data.status', OrganizerApplication::STATUS_REJECTED)
            ->assertJsonPath('data.review_reason', 'Document unreadable.');
    }

    // ---------------------------------------------------------- shipped JS wiring

    public function test_organizer_dashboard_gate_reads_the_application_state_instead_of_generic_text(): void
    {
        $js = (string) file_get_contents(public_path('organizer-assets/dashboard.js'));
        $this->assertStringContainsString("'/organizer-applications/mine'", $js);
        $this->assertStringContainsString('applicationStatusMessage', $js);
        $this->assertStringContainsString('showGateDenial', $js);
        $this->assertStringContainsString('Your organizer application is still pending review', $js);
        $this->assertStringContainsString('Reason: ', $js);
        $this->assertStringContainsString('You can apply again on the organizer application page', $js);
        $this->assertStringNotContainsString('This account cannot use the organizer panel', $js);
    }

    public function test_signup_page_prefers_the_server_duplicate_email_message(): void
    {
        $js = (string) file_get_contents(public_path('marketplace-assets/organizers.js'));
        $this->assertStringContainsString('reply.json.message', $js);
        $html = $this->get('/organizers')->assertOk()->getContent();
        $this->assertStringContainsString('An account has already been opened with this email', $html); // Brief K: English default
        $this->assertStringContainsString('sign in or reset the password', $html);
    }
}
