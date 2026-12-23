<?php

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRoleAssignment;
use Illuminate\Support\Collection;

/**
 * Deny-by-default permission resolution. A permission is granted only when an active, non-revoked
 * role assignment grants it AND (for scoped assignments) the resource's organizer matches the scope.
 * Role assignments are re-read from the database on every request, so revocation is immediate.
 */
final class AccessControl
{
    /** @var array<string, Collection> per-request memo, keyed by user id */
    private array $memo = [];

    public function isActive(User $user): bool
    {
        return $user->isActive();
    }

    public function isSuperAdmin(User $user): bool
    {
        return $user->isActive() && $this->assignments($user)->contains(
            fn ($a) => $a->role->key === Role::SUPER_ADMIN && $a->scope_type === null
        );
    }

    /**
     * @param  string|null  $organizerId  organizer that owns the resource; null for non-organizer resources
     */
    public function can(User $user, string $permission, ?string $organizerId = null): bool
    {
        if (! $user->isActive()) {
            return false;
        }
        if ($this->isSuperAdmin($user)) {
            return true;
        }

        foreach ($this->assignments($user) as $assignment) {
            if (! in_array($permission, $this->permissionsOf($assignment), true)) {
                continue;
            }
            if ($assignment->scope_type === null) {
                return true; // platform-wide grant
            }
            if ($assignment->scope_type === UserRoleAssignment::SCOPE_ORGANIZER
                && $organizerId !== null
                && hash_equals((string) $assignment->scope_id, $organizerId)) {
                return true;
            }
        }

        return false; // deny by default
    }

    /**
     * Organizer ids within which the user holds $permission. Returns null when the grant is platform-wide.
     *
     * @return list<string>|null
     */
    public function organizerScope(User $user, string $permission): ?array
    {
        if (! $user->isActive()) {
            return [];
        }
        if ($this->isSuperAdmin($user)) {
            return null;
        }
        $ids = [];
        foreach ($this->assignments($user) as $assignment) {
            if (! in_array($permission, $this->permissionsOf($assignment), true)) {
                continue;
            }
            if ($assignment->scope_type === null) {
                return null;
            }
            if ($assignment->scope_type === UserRoleAssignment::SCOPE_ORGANIZER) {
                $ids[] = (string) $assignment->scope_id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Brief N item 9: organizer ids the user is personally scoped to for $permission.
     * Unlike organizerScope() this NEVER widens to platform-wide: a Super Admin or a
     * platform-wide grant contributes nothing here, so an organizer-panel list built
     * on it can only ever return that account's own organizers' rows.
     *
     * @return list<string>
     */
    public function ownOrganizerScope(User $user, string $permission): array
    {
        if (! $user->isActive()) {
            return [];
        }
        $ids = [];
        foreach ($this->assignments($user) as $assignment) {
            if ($assignment->scope_type === UserRoleAssignment::SCOPE_ORGANIZER
                && in_array($permission, $this->permissionsOf($assignment), true)) {
                $ids[] = (string) $assignment->scope_id;
            }
        }

        return array_values(array_unique($ids));
    }

    /** True if the user holds an active assignment of this role in any scope (no permission implied). */
    public function hasRole(User $user, string $roleKey): bool
    {
        return $user->isActive() && $this->assignments($user)->contains(fn ($a) => $a->role->key === $roleKey);
    }

    public function forget(User $user): void
    {
        unset($this->memo[$user->getKey()]);
    }

    /** @return list<string> */
    private function permissionsOf(UserRoleAssignment $assignment): array
    {
        $defaults = config('tickabo.role_permissions.'.$assignment->role->key, []);
        $explicit = is_array($assignment->permissions) ? $assignment->permissions : [];

        return array_values(array_unique(array_merge($defaults, $explicit)));
    }

    private function assignments(User $user): Collection
    {
        return $this->memo[$user->getKey()] ??= UserRoleAssignment::query()
            ->active()
            ->where('user_id', $user->getKey())
            ->with('role')
            ->get();
    }
}
