<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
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
 * Phase 3.2 (OD-037): organizer applicant flow. A signed-in user submits ID proof; an admin
 * reviews it through the queue. Approval creates the Organizer and grants the organizer role
 * through RoleAssignmentService — registration itself still creates CUSTOMER only.
 */
class OrganizerApplicationTest extends TestCase
{
    use RefreshDatabase;

    private User $applicant;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->applicant = $this->user(Role::CUSTOMER);
        $this->superAdmin = $this->user(Role::SUPER_ADMIN);
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('nid.pdf', "%PDF-1.4\n%fake id proof\n");
    }

    private function submit(User $user, ?UploadedFile $file = null, string $type = 'nid')
    {
        return $this->actingAs($user, 'sanctum')->postJson('/api/organizer-applications', [
            'document_type' => $type,
            'document' => $file ?? $this->pdf(),
        ]);
    }

    private function application(): OrganizerApplication
    {
        $this->submit($this->applicant)->assertCreated();

        return OrganizerApplication::query()->firstOrFail();
    }

    public function test_applicant_submits_id_proof_and_sees_it_as_pending(): void
    {
        $res = $this->submit($this->applicant)->assertCreated()
            ->assertJsonPath('data.status', OrganizerApplication::STATUS_PENDING)
            ->assertJsonPath('data.document_type', 'nid');
        $app = OrganizerApplication::query()->firstOrFail();
        $this->assertSame($res->json('data.id'), $app->id);
        $this->assertSame($this->applicant->id, $app->user_id);
        Storage::disk('local')->assertExists($app->document_path);
        $this->assertTrue(AuditLog::query()->where('action', 'organizer.application.submitted')->exists());

        $this->actingAs($this->applicant, 'sanctum')->getJson('/api/organizer-applications/mine')->assertOk()
            ->assertJsonPath('data.id', $app->id)
            ->assertJsonPath('data.status', OrganizerApplication::STATUS_PENDING);
    }

    public function test_second_pending_application_is_409(): void
    {
        $this->submit($this->applicant)->assertCreated();
        $this->submit($this->applicant)->assertConflict();
        $this->assertSame(1, OrganizerApplication::query()->count());
    }

    public function test_invalid_file_type_is_rejected(): void
    {
        $this->submit($this->applicant, UploadedFile::fake()->createWithContent('notes.txt', 'hello'))
            ->assertStatus(422);
        $this->submit($this->applicant, null, 'passport')->assertStatus(422);
        $this->assertSame(0, OrganizerApplication::query()->count());
    }

    public function test_mine_shows_only_the_own_application(): void
    {
        $other = $this->user(Role::CUSTOMER);
        $this->actingAs($other, 'sanctum')->getJson('/api/organizer-applications/mine')->assertOk()
            ->assertJsonPath('data', null);
        $app = $this->application();
        $this->actingAs($other, 'sanctum')->getJson('/api/organizer-applications/mine')->assertOk()
            ->assertJsonPath('data', null);
        $this->actingAs($this->applicant, 'sanctum')->getJson('/api/organizer-applications/mine')->assertOk()
            ->assertJsonPath('data.id', $app->id);
    }

    public function test_admin_lists_pending_first_and_others_get_403(): void
    {
        $first = $this->application();
        $secondUser = $this->user(Role::CUSTOMER);
        $this->submit($secondUser)->assertCreated();
        $second = OrganizerApplication::query()->where('user_id', $secondUser->id)->firstOrFail();
        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/admin/organizer-applications/{$second->id}/reject", ['reason' => 'Document unreadable.'])
            ->assertOk();
        $this->actingAs($this->superAdmin, 'sanctum')->getJson('/api/admin/organizer-applications')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('data.0.status', OrganizerApplication::STATUS_PENDING)
            ->assertJsonPath('data.1.status', OrganizerApplication::STATUS_REJECTED)
            ->assertJsonPath('data.0.applicant.email', $this->applicant->email)
            // Brief H item H-G: the list row carries the applicant's account UID the queue displays.
            ->assertJsonPath('data.0.applicant.id', $this->applicant->id);

        foreach ([$this->applicant, $this->user(Role::ORGANIZER, $this->organizer()->id)] as $u) {
            $this->actingAs($u, 'sanctum')->getJson('/api/admin/organizer-applications')->assertForbidden();
        }
    }

    public function test_super_admin_approves_and_the_organizer_role_is_granted(): void
    {
        $app = $this->application();
        $res = $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/admin/organizer-applications/{$app->id}/approve", [])
            ->assertOk()
            ->assertJsonPath('data.status', OrganizerApplication::STATUS_APPROVED);
        $organizerId = $res->json('data.organizer_id');
        $this->assertNotNull($organizerId);
        $organizer = Organizer::query()->findOrFail($organizerId);
        $this->assertSame($this->applicant->name, $organizer->name);
        $this->assertSame('active', $organizer->status);
        $roles = UserRoleAssignment::query()->where('user_id', $this->applicant->id)->with('role')->get();
        $this->assertTrue($roles->contains(fn ($a) => $a->role->key === Role::ORGANIZER && $a->scope_id === $organizerId));
        $this->assertSame(OrganizerApplication::STATUS_APPROVED, $app->fresh()->status);
        $this->assertSame($this->superAdmin->id, $app->fresh()->reviewed_by);
        $this->assertTrue(AuditLog::query()->where('action', 'organizer.application.approved')->exists());
    }

    // ---------------------------------------------------------- H-I3 (OD-037)

    private function applicationWithoutProof(): OrganizerApplication
    {
        return OrganizerApplication::create([
            'user_id' => $this->applicant->id,
            'document_type' => OrganizerApplication::DOCUMENT_TYPE_NOT_SUBMITTED,
            'document_path' => null,
            'status' => OrganizerApplication::STATUS_PENDING,
        ]);
    }

    public function test_approve_without_id_proof_is_blocked_with_a_clear_error(): void
    {
        $app = $this->applicationWithoutProof();
        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/admin/organizer-applications/{$app->id}/approve", [])
            ->assertStatus(422)
            ->assertJsonPath('errors.organizer_application.0', 'ID proof required before approval.');
        // Nothing was created and the application is still pending for the proof to arrive.
        $this->assertSame(OrganizerApplication::STATUS_PENDING, $app->fresh()->status);
        $this->assertNull($app->fresh()->reviewed_by);
        $this->assertSame(0, Organizer::query()->count());
        $this->assertFalse(UserRoleAssignment::query()->where('user_id', $this->applicant->id)
            ->whereHas('role', fn ($q) => $q->where('key', Role::ORGANIZER))->exists());
        $this->assertFalse(AuditLog::query()->where('action', 'organizer.application.approved')->exists());
    }

    public function test_approve_with_a_document_type_but_no_file_is_blocked(): void
    {
        $app = OrganizerApplication::create([
            'user_id' => $this->applicant->id,
            'document_type' => 'nid',
            'document_path' => null,
            'status' => OrganizerApplication::STATUS_PENDING,
        ]);
        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/admin/organizer-applications/{$app->id}/approve", [])
            ->assertStatus(422)
            ->assertJsonPath('errors.organizer_application.0', 'ID proof required before approval.');
        $this->assertSame(OrganizerApplication::STATUS_PENDING, $app->fresh()->status);
        $this->assertSame(0, Organizer::query()->count());
    }

    public function test_approve_after_the_applicant_attaches_id_proof_works(): void
    {
        $app = $this->applicationWithoutProof();
        $this->actingAs($this->applicant, 'sanctum')->postJson('/api/organizer-applications', [
            'document_type' => 'nid',
            'document' => $this->pdf(),
        ])->assertOk()->assertJsonPath('data.document_type', 'nid');
        $this->assertTrue($app->fresh()->hasIdProof());

        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/admin/organizer-applications/{$app->id}/approve", [])
            ->assertOk()
            ->assertJsonPath('data.status', OrganizerApplication::STATUS_APPROVED);
        $this->assertSame(1, Organizer::query()->count());
        $this->assertTrue(UserRoleAssignment::query()->where('user_id', $this->applicant->id)
            ->whereHas('role', fn ($q) => $q->where('key', Role::ORGANIZER))->exists());
    }

    public function test_reject_without_id_proof_is_still_allowed(): void
    {
        $app = $this->applicationWithoutProof();
        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/admin/organizer-applications/{$app->id}/reject", ['reason' => 'No ID proof attached.'])
            ->assertOk()
            ->assertJsonPath('data.status', OrganizerApplication::STATUS_REJECTED);
        $this->assertSame(0, Organizer::query()->count());
    }

    public function test_reject_requires_a_reason_and_grants_no_role(): void
    {
        $app = $this->application();
        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/admin/organizer-applications/{$app->id}/reject", [])->assertStatus(422);
        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/admin/organizer-applications/{$app->id}/reject", ['reason' => 'Document unreadable.'])
            ->assertOk()
            ->assertJsonPath('data.status', OrganizerApplication::STATUS_REJECTED)
            ->assertJsonPath('data.review_reason', 'Document unreadable.');
        $this->assertFalse(Organizer::query()->where('name', $this->applicant->name)->exists());
        $this->assertFalse(UserRoleAssignment::query()->where('user_id', $this->applicant->id)
            ->whereHas('role', fn ($q) => $q->where('key', Role::ORGANIZER))->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'organizer.application.rejected')->exists());
    }

    public function test_approve_on_a_decided_application_is_422(): void
    {
        $app = $this->application();
        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/admin/organizer-applications/{$app->id}/reject", ['reason' => 'Not convincing.'])
            ->assertOk();
        $this->actingAs($this->superAdmin, 'sanctum')
            ->postJson("/api/admin/organizer-applications/{$app->id}/approve", [])->assertStatus(422);
    }

    public function test_admin_can_download_the_document_and_it_is_not_publicly_reachable(): void
    {
        $app = $this->application();
        $res = $this->actingAs($this->superAdmin, 'sanctum')
            ->get("/api/admin/organizer-applications/{$app->id}/document")->assertOk();
        $this->assertStringContainsString('id-proof.pdf', $res->headers->get('Content-Disposition'));

        foreach ([$this->applicant, $this->user(Role::ORGANIZER, $this->organizer()->id)] as $u) {
            $this->actingAs($u, 'sanctum')
                ->get("/api/admin/organizer-applications/{$app->id}/document")->assertForbidden();
        }
        // No public URL reaches the file: it lives on the private local disk, and Laravel's
        // storage serve route (ServeFile) refuses unsigned requests — 403 here, 404 in production.
        $this->assertContains($this->get('/storage/'.ltrim($app->document_path, '/'))->status(), [403, 404]);
    }

    public function test_registration_still_creates_customer_only(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'New Person', 'email' => 'newperson@example.test', 'password' => 'Password123456',
        ])->assertCreated();
        $user = User::query()->where('email', 'newperson@example.test')->firstOrFail();
        $roles = UserRoleAssignment::query()->where('user_id', $user->id)->with('role')->get();
        $this->assertSame([Role::CUSTOMER], $roles->map(fn ($a) => $a->role->key)->all());
    }
}
