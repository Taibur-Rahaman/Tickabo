<?php

namespace App\Modules\Identity\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\Organizer;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRoleAssignment;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Assigns or revokes ONE role on ONE user. Rules (all server-side, deny by default):
 *  - Nobody changes their own roles (so nobody can remove their own Super Admin role or escalate themselves).
 *  - Only a Super Admin can assign/revoke Super Admin or Admin, or change anything on a Super Admin account.
 *  - Organizer role is scoped to one organizer; it needs admin.roles.manage granted for THAT organizer (or platform-wide).
 *  - Staff and Customer roles are platform-wide; they need a platform-wide admin.roles.manage grant.
 *  - Admin permission grants must come from ADMIN_GRANTABLE; nothing else can be granted.
 */
final class RoleAssignmentService
{
    public const ADMIN_GRANTABLE = [
        'admin.users.view', 'admin.roles.manage',
        'devices.view', 'devices.register', 'devices.manage',
        'events.view', 'events.create', 'events.update', 'ticket_types.manage', 'tickets.validate',
        'events.theme', // OD-042 (Fix 2): admin override of an event's ticket theme
        'orders.view', 'orders.refund', 'staff.manage', 'validation.override',
        'admin.activity.view',
        'payouts.manage', // Task 13: payout-request list + status moves
        'events.approval', // Phase 3.1 (OD-037): event-approval queue (list + record-payment + approve + reject)
        'organizer.applications.review', // Phase 3.2 (OD-037): organizer-application review queue
        'homepage.manage', // OD-046: the home page editor (texts, images, social links, featured events)
    ];

    public function __construct(private readonly AccessControl $access, private readonly AuditLogger $audit) {}

    /**
     * @param  list<string>  $permissions  only for role=admin
     * @param  bool  $allowSelf  only for the organizer-application approval path: approving an application
     *                           grants the organizer role as the decision's consequence, even when the
     *                           approving admin IS the applicant (Brief F point 10c — a Super Admin approving
     *                           their own application was refused as a self-change). Every other caller keeps
     *                           the no-self-change rule.
     * @return string assigned | already_assigned | revoked
     *
     * @throws RoleChangeDenied|ValidationException
     */
    public function change(User $actor, User $target, string $action, string $roleKey, ?string $organizerId, array $permissions = [], bool $allowSelf = false): string
    {
        $scopeType = $roleKey === Role::ORGANIZER ? UserRoleAssignment::SCOPE_ORGANIZER : null;
        $this->validateShape($roleKey, $organizerId, $permissions);
        $this->authorize($actor, $target, $roleKey, $organizerId, $allowSelf);

        $roleId = Role::idFor($roleKey);
        $outcome = DB::transaction(function () use ($actor, $target, $action, $roleId, $scopeType, $organizerId, $permissions) {
            $existing = UserRoleAssignment::query()
                ->where('user_id', $target->id)->where('role_id', $roleId)
                ->where('scope_type', $scopeType)->where('scope_id', $organizerId)
                ->lockForUpdate()->orderByDesc('created_at')->first();

            if ($action === 'revoke') {
                if (! $existing || $existing->revoked_at !== null) {
                    throw ValidationException::withMessages(['role' => 'The user does not have this role.']);
                }
                $existing->forceFill(['revoked_at' => now()])->save();

                return 'revoked';
            }

            if ($existing && $existing->revoked_at === null) {
                if ($permissions && $existing->permissions !== $permissions) {
                    $existing->forceFill(['permissions' => $permissions, 'granted_by' => $actor->id])->save();

                    return 'assigned';
                }

                return 'already_assigned';
            }
            if ($existing) { // previously revoked: reactivate (history is in the audit log)
                $existing->forceFill(['revoked_at' => null, 'granted_by' => $actor->id, 'permissions' => $permissions ?: null])->save();

                return 'assigned';
            }
            UserRoleAssignment::create([
                'user_id' => $target->id, 'role_id' => $roleId, 'scope_type' => $scopeType, 'scope_id' => $organizerId,
                'permissions' => $permissions ?: null, 'granted_by' => $actor->id,
            ]);

            return 'assigned';
        });

        $this->access->forget($target);
        if ($outcome !== 'already_assigned') {
            $this->audit->record($outcome === 'revoked' ? 'admin.role_revoked' : 'admin.role_assigned', 'success', $actor->id, 'user', $target->id, [
                'role' => $roleKey, 'organizer_id' => $organizerId, 'permissions' => $permissions ?: null,
            ]);
        }

        return $outcome;
    }

    private function validateShape(string $roleKey, ?string $organizerId, array $permissions): void
    {
        if ($roleKey === Role::ORGANIZER) {
            if (! $organizerId || ! Organizer::query()->whereKey($organizerId)->where('status', 'active')->exists()) {
                throw ValidationException::withMessages(['organizer_id' => 'An active organizer is required for the organizer role.']);
            }
        } elseif ($organizerId !== null) {
            throw ValidationException::withMessages(['organizer_id' => 'Only the organizer role is organizer-scoped.']);
        }
        if ($permissions && $roleKey !== Role::ADMIN) {
            throw ValidationException::withMessages(['permissions' => 'Permissions can only be granted with the admin role.']);
        }
        if (array_diff($permissions, self::ADMIN_GRANTABLE)) {
            throw ValidationException::withMessages(['permissions' => 'Unknown permission.']);
        }
    }

    private function authorize(User $actor, User $target, string $roleKey, ?string $organizerId, bool $allowSelf = false): void
    {
        if (! $allowSelf && hash_equals($actor->id, $target->id)) {
            throw new RoleChangeDenied('self_change');
        }
        $actorIsSuper = $this->access->isSuperAdmin($actor);

        if (in_array($roleKey, [Role::SUPER_ADMIN, Role::ADMIN], true) && ! $actorIsSuper) {
            throw new RoleChangeDenied('super_admin_required');
        }
        if (! $actorIsSuper && $this->access->isSuperAdmin($target)) {
            throw new RoleChangeDenied('target_is_super_admin');
        }
        if ($actorIsSuper) {
            return;
        }
        // Organizer role: grant must cover that organizer. Other roles: grant must be platform-wide (null scope).
        if (! $this->access->can($actor, 'admin.roles.manage', $roleKey === Role::ORGANIZER ? $organizerId : null)) {
            throw new RoleChangeDenied('missing_permission');
        }
    }
}
