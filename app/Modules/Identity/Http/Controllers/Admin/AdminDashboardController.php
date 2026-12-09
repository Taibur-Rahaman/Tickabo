<?php

namespace App\Modules\Identity\Http\Controllers\Admin;

use App\Modules\Audit\Services\ActivityQuery;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRoleAssignment;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Identity\Services\PanelNavigation;
use App\Modules\Orders\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Phase 4 wholesale admin panel (Brief B §3A): the new admin console replaces the Phase 3.4 shell.
 * (History: Phase 3.4 — admin dashboard sample, owner: sample first, approve, then the rest.)
 * Shell only: no data in the page, no session/cookie, sign-in through /api/auth/login,
 * bearer token in the shared panel session (PATCH-13: the panel markup comes only with a valid token). The three working sections (approval queues, users/roles,
 * devices) are driven by the existing admin APIs from the shipped script.
 *
 * Phase 4 (shared nav): the dashboard renders the shared admin nav (nav.admin) from the
 * same PanelNavigation every other admin page uses — admin links only, Home back to the
 * main website — once a signed-in admin's bearer token reaches this page.
 */
final class AdminDashboardController
{
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self'; "
        ."connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function __construct(
        private readonly PanelNavigation $nav,
        private readonly ActivityQuery $activity,
        private readonly AccessControl $access,
    ) {}

    public function page(Request $request): Response
    {
        // The shell is public and data-free. A request that carries a signed-in admin's bearer token (the page
        // script sends one after sign-in) also gets the admin nav; nobody else gets any link.
        $navArea = $this->nav->areaFor($request->user('sanctum'), [PanelNavigation::ADMIN]);

        // Brief F point 19: the Activity log's first page is server-rendered into the shell, so the log is
        // never a blank table while the first fetch is still in flight (or when it fails once). Only for a
        // signed-in admin who may view it; everyone else keeps the skeleton rows the script replaces.
        $activityRows = [];
        $activityMeta = null;
        $user = $request->user('sanctum');
        if ($user && $this->access->can($user, 'admin.activity.view', null)) {
            $page = $this->activity->paginate($this->activity->base(), 25);
            $activityRows = $page['data'];
            $activityMeta = $page['meta'];
        }

        return response()->view('admin-dashboard', [
            'apiBase' => rtrim(url('/api'), '/'),
            'assetVersion' => self::assetVersion(),
            'navArea' => $navArea,
            'activityRows' => $activityRows,
            'activityMeta' => $activityMeta,
            // Brief F point 20: the Users page went blank on first paint — the heading rendered, then the
            // rows only arrived after the panel script fetched /api/admin/users. The first page is
            // server-rendered into the mounted HTML (same query as UserAdminController::index, page 1,
            // oldest first), so the rows are visible the moment the panel mounts; the script still
            // re-reads them live afterwards. Anonymous shells get none of this (null below).
            ...$this->usersFirstPage($request->user('sanctum')),
        ])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-cache, no-store',
            'Vary' => 'Authorization',
        ]);
    }

    /**
     * First page of users for the server-rendered Users table, or nulls for anyone who may not see it.
     *
     * @return array{usersFirstPage: list<array{id: string, name: string, email: string, status: string, created_at: string|null, roles: list<string>}>|null, usersTotal: int, actorIsSuperAdmin: bool}
     */
    private function usersFirstPage(?User $user): array
    {
        $empty = ['usersFirstPage' => null, 'usersTotal' => 0, 'actorIsSuperAdmin' => false];
        if (! $user instanceof User) {
            return $empty;
        }
        $scope = $this->access->organizerScope($user, 'admin.users.view');
        if ($scope === []) {
            return $empty;
        }
        $query = User::query()->select(['id', 'name', 'email', 'status', 'created_at'])->orderBy('created_at')->orderBy('id');
        if ($scope !== null) { // organizer-scoped grant: only members of those organizers
            $query->whereIn('id', UserRoleAssignment::query()->active()
                ->where('scope_type', UserRoleAssignment::SCOPE_ORGANIZER)->whereIn('scope_id', $scope)->select('user_id'));
        }
        $total = (clone $query)->count();
        $page = $query->limit(25)->get();
        $assignments = UserRoleAssignment::query()->active()->with('role')
            ->whereIn('user_id', $page->pluck('id'))->get()->groupBy('user_id');

        // Brief F point 21 (combine): the server-rendered first page must carry the same
        // per-user failed/succeeded payment counts as UserAdminController::index, or its
        // rows would show blanks under the Payments columns the API rows fill.
        $paymentCounts = DB::table('payments as p')
            ->join('orders as o', 'o.id', '=', 'p.order_id')
            ->whereIn('o.user_id', $page->pluck('id'))
            ->whereIn('p.status', [Payment::STATUS_SUCCEEDED, Payment::STATUS_FAILED])
            ->selectRaw('o.user_id, p.status, COUNT(*) as n')
            ->groupBy('o.user_id', 'p.status')->get()
            ->groupBy('user_id');

        return [
            'usersFirstPage' => $page->map(fn (User $u) => [
                'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'status' => $u->status,
                'created_at' => $u->created_at?->format('n/j/Y, g:i:s A'),
                'payments_failed' => (int) (($paymentCounts[$u->id] ?? collect())->firstWhere('status', Payment::STATUS_FAILED)->n ?? 0),
                'payments_succeeded' => (int) (($paymentCounts[$u->id] ?? collect())->firstWhere('status', Payment::STATUS_SUCCEEDED)->n ?? 0),
                'roles' => ($assignments[$u->id] ?? collect())->map(fn ($a) => $a->role->key
                    .($a->scope_type ? ' ('.$a->scope_type.')' : ''))->values()->all(),
            ])->all(),
            'usersTotal' => $total,
            'actorIsSuperAdmin' => $this->access->isSuperAdmin($user),
        ];
    }

    /** Cache-busting stamp for admin-dashboard.css / admin-dashboard.js. */
    private static function assetVersion(): string
    {
        $mtimes = array_map(fn ($f) => is_file($p = public_path('admin-assets/'.$f)) ? filemtime($p) : 0, ['admin-dashboard.css', 'admin-dashboard.js', '../panel-assets/console.css']);

        return (string) max($mtimes);
    }
}
