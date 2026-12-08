<?php

namespace App\Modules\Identity\Http\Controllers\Admin;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\Organizer;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRoleAssignment;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Identity\Services\RoleAssignmentService;
use App\Modules\Identity\Services\RoleChangeDenied;
use App\Modules\Identity\Services\ProfilePresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Super Admin, or Admin with an explicit grant. A role name alone is never enough. */
final class UserAdminController
{
    public function __construct(
        private readonly AccessControl $access,
        private readonly RoleAssignmentService $roles,
        private readonly ProfilePresenter $profiles,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $actor = $request->user();
        $scope = $this->access->organizerScope($actor, 'admin.users.view');
        if ($scope === []) {
            $this->audit->record('admin.users_list', 'denied', $actor->id, 'user', null, ['reason' => 'missing_permission']);

            return response()->json(['message' => 'Forbidden.'], 403);
        }

        // Explicit column list: password hashes and remember tokens are never selected.
        $query = User::query()->select(['id', 'name', 'email', 'status', 'created_at'])->orderBy('created_at')->orderBy('id');
        if ($scope !== null) { // organizer-scoped grant: only members of those organizers
            $query->whereIn('id', UserRoleAssignment::query()->active()
                ->where('scope_type', UserRoleAssignment::SCOPE_ORGANIZER)->whereIn('scope_id', $scope)->select('user_id'));
        }
        if (! empty($data['q'])) {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], strtolower($data['q'])).'%';
            $query->where(fn ($q) => $q->where('email', 'like', $like)->orWhere('name', 'like', $like));
        }
        $page = $query->paginate($data['per_page'] ?? 25);

        $assignments = UserRoleAssignment::query()->active()->with('role')
            ->whereIn('user_id', collect($page->items())->pluck('id'))->get()->groupBy('user_id');

        return response()->json([
            'data' => collect($page->items())->map(fn (User $u) => [
                'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'status' => $u->status,
                'created_at' => $u->created_at?->toIso8601String(),
                'roles' => ($assignments[$u->id] ?? collect())->map(fn ($a) => [
                    'role' => $a->role->key, 'scope_type' => $a->scope_type, 'scope_id' => $a->scope_id,
                ])->values()->all(),
            ])->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /**
     * Brief E follow-up item 7: open a NEW organizer account (name, email, password) from the admin panel.
     * This creates a separate account and a separate Organizer row, then grants the organizer role through
     * RoleAssignmentService — the same path the application-approval flow uses. The admin's own account is
     * untouched: it does NOT gain the organizer role, so it still cannot sign in to the organizer portal.
     * The new account holds the organizer role only, so the portal-tied sign-in (Brief E §5) lets it into
     * the organizer portal and refuses the admin portal.
     *
     * Super Admin, or an Admin with a platform-wide `admin.roles.manage` grant. An organizer-scoped grant
     * cannot open an account: the organizer does not exist yet, so there is nothing to scope it to.
     */
    public function createOrganizer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'max:255'],
        ]);
        $actor = $request->user();
        $email = strtolower($data['email']);

        if (! $this->access->can($actor, 'admin.roles.manage', null)) {
            $this->audit->record('admin.organizer_created', 'denied', $actor->id, 'user', null, ['reason' => 'missing_permission', 'email' => $email]);

            return response()->json(['message' => 'Forbidden.'], 403);
        }
        // Sign-in looks the address up lower-cased, so the uniqueness check must be too.
        if (User::query()->where('email', $email)->exists()) {
            throw ValidationException::withMessages(['email' => 'An account with this email already exists.']);
        }

        try {
            [$user, $organizer] = DB::transaction(function () use ($actor, $data, $email) {
                $user = User::create([
                    'name' => $data['name'],
                    'email' => $email,
                    'password' => $data['password'], // hashed by the User model's 'hashed' cast
                ]);
                $organizer = Organizer::create(['name' => $data['name'], 'status' => 'active']);
                $this->roles->change($actor, $user, 'assign', Role::ORGANIZER, $organizer->id, []);

                return [$user, $organizer];
            });
        } catch (RoleChangeDenied $e) {
            $this->audit->record('admin.organizer_created', 'denied', $actor->id, 'user', null, [
                'reason' => $e->reason, 'email' => $email,
            ]);

            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 403);
        }

        $this->audit->record('admin.organizer_created', 'success', $actor->id, 'user', $user->id, ['organizer_id' => $organizer->id]);

        return response()->json([
            'data' => array_merge($this->profiles->present($user->fresh()), ['organizer_id' => $organizer->id]),
        ], 201);
    }

    public function changeRole(Request $request, string $user): JsonResponse
    {
        abort_unless(Str::isUuid($user), 404);
        $target = User::query()->findOrFail($user);
        $data = $request->validate([
            'action' => ['required', Rule::in(['assign', 'revoke'])],
            'role' => ['required', Rule::in([Role::SUPER_ADMIN, Role::ADMIN, Role::ORGANIZER, Role::STAFF, Role::CUSTOMER])],
            'organizer_id' => ['nullable', 'uuid'],
            'permissions' => ['nullable', 'array', 'max:20'],
            'permissions.*' => ['string', 'distinct', Rule::in(RoleAssignmentService::ADMIN_GRANTABLE)],
        ]);
        $actor = $request->user();

        try {
            $outcome = $this->roles->change($actor, $target, $data['action'], $data['role'], $data['organizer_id'] ?? null, array_values($data['permissions'] ?? []));
        } catch (RoleChangeDenied $e) {
            $this->audit->record('admin.role_change', 'denied', $actor->id, 'user', $target->id, [
                'reason' => $e->reason, 'action' => $data['action'], 'role' => $data['role'], 'organizer_id' => $data['organizer_id'] ?? null,
            ]);

            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 403);
        }

        return response()->json(['outcome' => $outcome, 'data' => $this->profiles->present($target->fresh())]);
    }
}
