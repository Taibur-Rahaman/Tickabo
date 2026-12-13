<?php

namespace Tests\Feature\Auth;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRoleAssignment;
use App\Modules\Identity\Services\AccessControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Dhaka-Concert-2026';

    public function test_registration_always_creates_a_customer_even_if_the_body_asks_for_a_role(): void
    {
        $org = $this->organizer();

        $res = $this->postJson('/api/auth/register', [
            'name' => 'Rafi Ahmed',
            'email' => 'Rafi@Example.COM',
            'password' => self::PASSWORD,
            // Every way a client might try to pick its own role or scope:
            'role' => 'super_admin',
            'roles' => ['admin', 'organizer', 'staff'],
            'role_id' => Role::idFor(Role::ADMIN),
            'organizer_id' => $org->id,
            'scope_type' => 'organizer',
            'permissions' => ['admin.roles.manage', 'devices.manage'],
            'status' => 'active',
            'is_admin' => true,
        ])->assertCreated();

        $user = User::query()->where('email', 'rafi@example.com')->firstOrFail(); // stored lowercase
        $roles = UserRoleAssignment::query()->where('user_id', $user->id)->with('role')->get();
        $this->assertCount(1, $roles);
        $this->assertSame(Role::CUSTOMER, $roles->first()->role->key);
        $this->assertNull($roles->first()->scope_id);
        $this->assertNull($roles->first()->permissions);
        $res->assertJsonPath('data.roles', [['role' => 'customer', 'scope_type' => null, 'scope_id' => null]])
            ->assertJsonPath('data.organizer_memberships', []);

        $access = app(AccessControl::class);
        foreach (['events.view', 'admin.roles.manage', 'devices.manage', 'tickets.validate'] as $perm) {
            $this->assertFalse($access->can($user, $perm, $org->id), "registered user must not have {$perm}");
        }
        $this->assertNotNull($res->json('token'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.register', 'result' => 'success', 'actor_user_id' => $user->id]);
    }

    public function test_duplicate_email_names_the_registered_email_and_the_original_account_still_works(): void
    {
        $this->postJson('/api/auth/register', ['name' => 'Original', 'email' => 'nadia@example.com', 'password' => self::PASSWORD])->assertCreated();

        // Brief H item H-I2: a duplicate email is named plainly — sign in or reset the password —
        // instead of a generic refusal.
        $dup = $this->postJson('/api/auth/register', ['name' => 'Impostor', 'email' => 'NADIA@example.com', 'password' => 'Another-Pass-9999'])
            ->assertStatus(422);
        $this->assertSame('This email is already registered — sign in or reset your password.', $dup->json('message'));
        $this->assertSame(1, User::query()->where('email', 'nadia@example.com')->count());
        $this->assertSame('Original', User::query()->where('email', 'nadia@example.com')->value('name'));

        $this->postJson('/api/auth/login', ['email' => 'nadia@example.com', 'password' => self::PASSWORD])->assertOk();
        $this->postJson('/api/auth/login', ['email' => 'nadia@example.com', 'password' => 'Another-Pass-9999'])->assertUnauthorized();
    }

    public function test_weak_passwords_are_rejected(): void
    {
        foreach (['short1A', 'alllowercase12345', 'ALLUPPERCASE12345', 'NoNumbersAtAllHere'] as $weak) {
            $this->postJson('/api/auth/register', ['name' => 'Test', 'email' => uniqid().'@example.com', 'password' => $weak])
                ->assertStatus(422)->assertJsonValidationErrors('password');
        }
        $this->assertSame(0, User::query()->count());
    }

    public function test_registration_is_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/register', ['name' => 'Bot', 'email' => "bot{$i}@example.com", 'password' => self::PASSWORD])->assertCreated();
        }
        $this->postJson('/api/auth/register', ['name' => 'Bot', 'email' => 'bot99@example.com', 'password' => self::PASSWORD])->assertStatus(429);
    }
}
