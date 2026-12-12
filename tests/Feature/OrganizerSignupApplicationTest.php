<?php

namespace Tests\Feature;

use App\Modules\Identity\Models\Organizer;
use App\Modules\Identity\Models\OrganizerApplication;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRoleAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Organizer signup (GET /organizers) must file a pending organizer application for the admin
 * queue (OD-037): the page promises admin approval, but signup only created a Customer and no
 * application ever reached /admin/organizer-applications. Approval then grants the role.
 */
class OrganizerSignupApplicationTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Dhaka-Concert-2026';

    private function roleKeys(User $user): array
    {
        return UserRoleAssignment::query()->where('user_id', $user->id)->with('role')->get()->map(fn ($a) => $a->role->key)->all();
    }

    public function test_organizer_signup_files_a_pending_application_visible_to_admin_and_approval_grants_the_role(): void
    {
        Storage::fake('local');
        $this->postJson('/api/auth/register', [
            'name' => 'Rafi Ahmed', 'email' => 'rafi.organizer@example.com', 'password' => self::PASSWORD,
            'organizer_signup' => true,
        ])->assertCreated();
        $user = User::query()->where('email', 'rafi.organizer@example.com')->firstOrFail();
        $this->assertSame([Role::CUSTOMER], $this->roleKeys($user), 'signup grants no role by itself');
        $this->assertSame(0, Organizer::query()->count(), 'signup creates no organizer');

        $app = OrganizerApplication::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame(OrganizerApplication::STATUS_PENDING, $app->status);
        $this->assertSame(OrganizerApplication::DOCUMENT_TYPE_NOT_SUBMITTED, $app->document_type);
        $this->assertNull($app->document_path);

        // The admin queue sees it pending.
        $admin = $this->user(Role::SUPER_ADMIN);
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/organizer-applications?status=pending')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $app->id)
            ->assertJsonPath('data.0.applicant.email', 'rafi.organizer@example.com');

        // H-I3 (OD-037): approval is blocked while no ID proof is attached.
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/organizer-applications/{$app->id}/approve", [])
            ->assertStatus(422)
            ->assertJsonPath('errors.organizer_application.0', 'ID proof required before approval.');
        $this->assertSame(OrganizerApplication::STATUS_PENDING, $app->fresh()->status);
        $this->assertSame(0, Organizer::query()->count());

        // The applicant attaches the proof; approval then creates the organizer and grants the role.
        $this->actingAs($user, 'sanctum')->postJson('/api/organizer-applications', [
            'document_type' => 'nid',
            'document' => UploadedFile::fake()->createWithContent('nid.pdf', "%PDF-1.4\n%fake id proof\n"),
        ])->assertOk()->assertJsonPath('data.document_type', 'nid');
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/organizer-applications/{$app->id}/approve", [])->assertOk()
            ->assertJsonPath('data.status', OrganizerApplication::STATUS_APPROVED);
        $this->assertSame(1, Organizer::query()->count());
        $this->assertContains(Role::ORGANIZER, $this->roleKeys($user));
    }

    public function test_plain_registration_files_no_application(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Plain Customer', 'email' => 'plain@example.com', 'password' => self::PASSWORD,
        ])->assertCreated();
        $this->assertSame(0, OrganizerApplication::query()->count());
    }

    public function test_role_fields_still_cannot_file_an_application_or_grant_a_role(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Eager', 'email' => 'eager2@example.com', 'password' => self::PASSWORD,
            'role' => 'organizer', 'roles' => ['organizer'], 'is_organizer' => true,
        ])->assertCreated();
        $user = User::query()->where('email', 'eager2@example.com')->firstOrFail();
        $this->assertSame([Role::CUSTOMER], $this->roleKeys($user));
        $this->assertSame(0, OrganizerApplication::query()->count());
        $this->assertSame(0, Organizer::query()->count());
    }

    public function test_applicant_can_attach_id_proof_to_a_signup_created_application(): void
    {
        Storage::fake('local');
        $this->postJson('/api/auth/register', [
            'name' => 'Rafi Ahmed', 'email' => 'rafi2@example.com', 'password' => self::PASSWORD,
            'organizer_signup' => true,
        ])->assertCreated();
        $user = User::query()->where('email', 'rafi2@example.com')->firstOrFail();

        $app = OrganizerApplication::query()->where('user_id', $user->id)->firstOrFail();
        $this->actingAs($user, 'sanctum')->postJson('/api/organizer-applications', [
            'document_type' => 'nid',
            'document' => UploadedFile::fake()->createWithContent('nid.pdf', "%PDF-1.4\n%fake id proof\n"),
        ])->assertOk()
            ->assertJsonPath('data.id', $app->id)
            ->assertJsonPath('data.status', OrganizerApplication::STATUS_PENDING)
            ->assertJsonPath('data.document_type', 'nid');
        $this->assertSame(1, OrganizerApplication::query()->count());
        $this->assertSame('nid', $app->fresh()->document_type);
        $this->assertNotNull($app->fresh()->document_path);
        Storage::disk('local')->assertExists($app->fresh()->document_path);
    }
}
