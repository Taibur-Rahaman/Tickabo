<?php

namespace Tests\Feature\Admin;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AccessControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoleManagementTest extends TestCase
{
    use RefreshDatabase;

    private function change(User $actor, User $target, array $body)
    {
        $this->app->forgetScopedInstances();

        return $this->actingAs($actor, 'sanctum')->postJson("/api/admin/users/{$target->id}/roles", $body);
    }

    private function roleKeys(User $user): array
    {
        $this->app->forgetScopedInstances();

        return collect($this->actingAs($user, 'sanctum')->getJson('/api/auth/me')->json('data.roles'))->pluck('role')->sort()->values()->all();
    }

    public function test_admin_without_explicit_grant_cannot_assign_roles_and_is_audited(): void
    {
        $admin = $this->user(Role::ADMIN); // role name only, no permissions
        $target = $this->user(Role::CUSTOMER);

        $this->change($admin, $target, ['action' => 'assign', 'role' => 'staff'])->assertForbidden()->assertJson(['reason' => 'missing_permission']);
        $this->assertSame(['customer'], $this->roleKeys($target));
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.role_change', 'result' => 'denied', 'actor_user_id' => $admin->id, 'resource_id' => $target->id]);
    }

    public function test_customer_organizer_and_staff_cannot_use_role_management(): void
    {
        $org = $this->organizer();
        $target = $this->user(Role::CUSTOMER);
        foreach ([$this->user(Role::CUSTOMER), $this->user(Role::ORGANIZER, $org->id), $this->user(Role::STAFF)] as $actor) {
            $this->change($actor, $target, ['action' => 'assign', 'role' => 'organizer', 'organizer_id' => $org->id])->assertForbidden();
            $this->actingAs($actor, 'sanctum')->getJson('/api/admin/users')->assertForbidden();
        }
    }

    public function test_super_admin_can_assign_and_revoke_roles_with_audit(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);
        $org = $this->organizer();
        $target = $this->user(Role::CUSTOMER);

        $this->change($super, $target, ['action' => 'assign', 'role' => 'organizer', 'organizer_id' => $org->id])
            ->assertOk()->assertJson(['outcome' => 'assigned'])->assertJsonPath('data.organizer_memberships.0.id', $org->id);
        $this->change($super, $target, ['action' => 'assign', 'role' => 'organizer', 'organizer_id' => $org->id])->assertJson(['outcome' => 'already_assigned']);
        $this->assertTrue(app(AccessControl::class)->can($target, 'events.view', $org->id));

        $this->change($super, $target, ['action' => 'revoke', 'role' => 'organizer', 'organizer_id' => $org->id])->assertOk()->assertJson(['outcome' => 'revoked']);
        $this->app->forgetScopedInstances();
        $this->assertFalse(app(AccessControl::class)->can($target, 'events.view', $org->id), 'revocation is immediate');

        // Re-assigning a previously revoked scoped role works.
        $this->change($super, $target, ['action' => 'assign', 'role' => 'organizer', 'organizer_id' => $org->id])->assertJson(['outcome' => 'assigned']);

        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.role_assigned', 'actor_user_id' => $super->id, 'resource_id' => $target->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.role_revoked', 'actor_user_id' => $super->id, 'resource_id' => $target->id]);
    }

    public function test_only_a_super_admin_can_assign_super_admin_or_admin(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);
        $granted = $this->user(Role::ADMIN, null, ['admin.roles.manage']);
        $target = $this->user(Role::CUSTOMER);

        $this->change($granted, $target, ['action' => 'assign', 'role' => 'super_admin'])->assertForbidden()->assertJson(['reason' => 'super_admin_required']);
        $this->change($granted, $target, ['action' => 'assign', 'role' => 'admin', 'permissions' => ['devices.manage']])->assertForbidden();
        $this->assertSame(['customer'], $this->roleKeys($target));

        // A granted admin can still do what the grant covers.
        $this->change($granted, $target, ['action' => 'assign', 'role' => 'staff'])->assertOk();

        $this->change($super, $target, ['action' => 'assign', 'role' => 'super_admin'])->assertOk();
        $this->assertSame(['customer', 'staff', 'super_admin'], $this->roleKeys($target));
    }

    public function test_nobody_can_remove_their_own_super_admin_role(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);

        $this->change($super, $super, ['action' => 'revoke', 'role' => 'super_admin'])->assertForbidden()->assertJson(['reason' => 'self_change']);
        $this->app->forgetScopedInstances();
        $this->assertTrue(app(AccessControl::class)->isSuperAdmin($super->fresh()));
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.role_change', 'result' => 'denied', 'actor_user_id' => $super->id, 'resource_id' => $super->id]);
    }

    public function test_granted_admin_cannot_change_a_super_admin_or_escalate_themselves(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);
        $granted = $this->user(Role::ADMIN, null, ['admin.roles.manage']);

        $this->change($granted, $super, ['action' => 'revoke', 'role' => 'super_admin'])->assertForbidden();
        $this->change($granted, $super, ['action' => 'assign', 'role' => 'staff'])->assertForbidden()->assertJson(['reason' => 'target_is_super_admin']);
        $this->change($granted, $granted, ['action' => 'assign', 'role' => 'staff'])->assertForbidden()->assertJson(['reason' => 'self_change']);
    }

    public function test_bad_role_shapes_are_rejected(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);
        $target = $this->user(Role::CUSTOMER);
        $org = $this->organizer();

        $this->change($super, $target, ['action' => 'assign', 'role' => 'organizer'])->assertStatus(422);                                   // no organizer
        $this->change($super, $target, ['action' => 'assign', 'role' => 'staff', 'organizer_id' => $org->id])->assertStatus(422);        // staff isn't org-scoped here
        $this->change($super, $target, ['action' => 'assign', 'role' => 'admin', 'permissions' => ['everything']])->assertStatus(422);  // unknown permission
        $this->change($super, $target, ['action' => 'assign', 'role' => 'god'])->assertStatus(422);
        $this->change($super, $target, ['action' => 'revoke', 'role' => 'staff'])->assertStatus(422);                                  // not held
        $this->actingAs($super, 'sanctum')->postJson('/api/admin/users/not-a-uuid/roles', ['action' => 'assign', 'role' => 'staff'])->assertNotFound();
    }

    public function test_user_list_is_paginated_and_never_contains_password_hashes(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);
        foreach (range(1, 4) as $i) {
            $this->user(Role::CUSTOMER);
        }
        $granted = $this->user(Role::ADMIN, null, ['admin.users.view']);

        $res = $this->actingAs($granted, 'sanctum')->getJson('/api/admin/users?per_page=3')->assertOk()
            ->assertJsonPath('meta.total', 6)->assertJsonPath('meta.per_page', 3)->assertJsonCount(3, 'data');
        $this->assertStringNotContainsString('$2y$', $res->getContent());
        $this->assertStringNotContainsString('password', $res->getContent());
        $this->assertStringNotContainsString('remember_token', $res->getContent());
        $this->actingAs($super, 'sanctum')->getJson('/api/admin/users?q='.urlencode($granted->email))->assertJsonPath('meta.total', 1);

        // Granted to view users is not granted to change roles.
        $this->change($granted, $super, ['action' => 'assign', 'role' => 'staff'])->assertForbidden();
    }
}
