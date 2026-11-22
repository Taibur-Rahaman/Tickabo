<?php

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Models\Organizer;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRoleAssignment;

/** Safe, explicit user shape. Never includes password hashes, remember tokens or API tokens. */
final class ProfilePresenter
{
    public function present(User $user): array
    {
        $assignments = UserRoleAssignment::query()->active()
            ->where('user_id', $user->id)->with('role')->orderBy('created_at')->get();

        $orgIds = $assignments->where('scope_type', UserRoleAssignment::SCOPE_ORGANIZER)->pluck('scope_id')->unique()->values();
        $orgs = Organizer::query()->whereIn('id', $orgIds)->get(['id', 'name', 'status'])->keyBy('id');

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'status' => $user->status,
            'roles' => $assignments->map(fn (UserRoleAssignment $a) => [
                'role' => $a->role->key,
                'scope_type' => $a->scope_type,
                'scope_id' => $a->scope_id,
            ])->values()->all(),
            'organizer_memberships' => $assignments
                ->filter(fn ($a) => $a->role->key === 'organizer' && $a->scope_type === UserRoleAssignment::SCOPE_ORGANIZER && isset($orgs[$a->scope_id]))
                ->map(fn ($a) => ['id' => $a->scope_id, 'name' => $orgs[$a->scope_id]->name, 'status' => $orgs[$a->scope_id]->status])
                ->unique('id')->values()->all(),
            'created_at' => $user->created_at?->toIso8601String(),
        ];
    }
}
