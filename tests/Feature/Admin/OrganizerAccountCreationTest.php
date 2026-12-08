<?php

namespace Tests\Feature\Admin;

use App\Modules\Identity\Models\Organizer;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AccessControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Brief E follow-up item 7: an admin/super-admin opens a new organizer account from the admin panel. */
class OrganizerAccountCreationTest extends TestCase
{
    use RefreshDatabase;

    private function as(User $user): static
    {
        $this->app->forgetScopedInstances();

        return $this->actingAs($user, 'sanctum');
    }

    private function login(User $user, ?string $portal, string $password = 'password')
    {
        return $this->postJson('/api/auth/login', array_filter([
            'email' => $user->email, 'password' => $password, 'portal' => $portal,
        ]));
    }

    private function create(User $actor, array $body = [])
    {
        return $this->as($actor)->postJson('/api/admin/organizers', array_merge([
            'name' => 'New Organizer', 'email' => 'new-organizer@example.com', 'password' => 'secret-pass-1',
        ], $body));
    }

    public function test_super_admin_opens_an_organizer_account_that_signs_in_to_the_organizer_portal_only(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);

        $res = $this->create($super)->assertCreated()
            ->assertJsonPath('data.email', 'new-organizer@example.com')
            ->assertJsonPath('data.roles.0.role', 'organizer');
        $organizerId = $res->json('data.organizer_id');
        $this->assertNotEmpty($organizerId);

        $user = User::query()->where('email', 'new-organizer@example.com')->firstOrFail();
        $organizer = Organizer::query()->findOrFail($organizerId);
        $this->assertSame('New Organizer', $organizer->name);
        $this->assertSame('active', $organizer->status);
        $access = app(AccessControl::class);
        $this->assertTrue($access->hasRole($user, Role::ORGANIZER));
        $this->assertFalse($access->hasRole($user, Role::ADMIN));
        $this->assertFalse($access->isSuperAdmin($user));
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.organizer_created', 'result' => 'success', 'actor_user_id' => $super->id, 'resource_id' => $user->id]);

        // The new account signs in to the organizer portal — with the password it was created
        // with — and is refused the admin portal.
        $this->login($user, 'organizer', 'secret-pass-1')->assertOk()->assertJsonPath('portal', 'organizer')->assertJsonPath('home', '/organizer');
        $this->login($user, 'admin', 'secret-pass-1')->assertForbidden();

        // The admin who opened it did NOT become an organizer: their own organizer sign-in is refused.
        $this->login($super, 'organizer')->assertForbidden();
    }

    public function test_admin_with_a_platform_wide_roles_grant_can_create_but_an_ungranted_admin_cannot(): void
    {
        $granted = $this->user(Role::ADMIN, null, ['admin.roles.manage']);
        $this->create($granted)->assertCreated();
        // The granted admin's own account stays admin-only.
        $this->login($granted, 'organizer')->assertForbidden();

        $plain = $this->user(Role::ADMIN);
        $this->create($plain, ['email' => 'other-organizer@example.com'])->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'other-organizer@example.com']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.organizer_created', 'result' => 'denied', 'actor_user_id' => $plain->id]);
    }

    public function test_organizer_customer_and_staff_cannot_open_organizer_accounts(): void
    {
        $org = $this->organizer();
        foreach ([$this->user(Role::ORGANIZER, $org->id), $this->user(Role::CUSTOMER), $this->user(Role::STAFF)] as $i => $actor) {
            $this->create($actor, ['email' => "blocked-{$i}@example.com"])->assertForbidden();
            $this->assertDatabaseMissing('users', ['email' => "blocked-{$i}@example.com"]);
        }
    }

    public function test_duplicate_email_short_password_and_missing_fields_are_rejected(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);
        $this->create($super)->assertCreated();
        $this->create($super)->assertUnprocessable()->assertJsonValidationErrors(['email']);
        $this->create($super, ['email' => 'another@example.com', 'password' => 'short'])->assertUnprocessable()->assertJsonValidationErrors(['password']);
        $this->create($super, ['email' => 'another@example.com', 'name' => ''])->assertUnprocessable()->assertJsonValidationErrors(['name']);
        $this->assertSame(1, User::query()->where('email', 'new-organizer@example.com')->count());
        $this->assertSame(1, Organizer::query()->count(), 'a rejected create opens no organizer');
    }
}
