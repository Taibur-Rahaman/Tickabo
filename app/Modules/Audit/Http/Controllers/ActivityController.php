<?php

namespace App\Modules\Audit\Http\Controllers;

use App\Modules\Audit\Services\ActivityQuery;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Services\AccessControl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Activity history (OD-027). Read-only: there is no endpoint that changes or removes audit rows.
 *
 *  GET /api/organizer/activity                  rows about the caller's own organizers' resources
 *  GET /api/organizer/events/{event}/activity   rows about one own event (404 for anyone else's)
 *  GET /api/admin/activity                      platform-wide: Super Admin or an explicit admin.activity.view grant
 */
final class ActivityController
{
    public function __construct(
        private readonly ActivityQuery $activity,
        private readonly AccessControl $access,
        private readonly AuditLogger $audit,
    ) {}

    public function organizer(Request $request): JsonResponse
    {
        $filters = $this->filters($request);
        $user = $request->user();
        $scope = $this->access->organizerScope($user, 'activity.view');

        if ($scope === []) {
            // An organizer account that currently has no organizer in scope sees an empty history.
            // Anyone else (customer, staff, admin without the grant) is refused.
            if ($this->access->hasRole($user, Role::ORGANIZER)) {
                return response()->json(['data' => [], 'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => $filters['per_page'], 'total' => 0]]);
            }

            return $this->forbidden('organizer.access_denied', $user->id, 'organizer', ['action' => 'activity.list']);
        }

        $q = $this->activity->base();
        if ($scope !== null) {
            $this->activity->ownedByOrganizers($q, $scope);
        }

        return response()->json($this->activity->paginate($this->activity->filter($q, $filters), $filters['per_page']));
    }

    public function event(Request $request, string $event): JsonResponse
    {
        $filters = $this->filters($request);
        $user = $request->user();
        $model = Str::isUuid($event) ? Event::query()->find($event) : null;
        if (! $model) {
            abort(404);
        }
        if (! $this->access->can($user, 'activity.view', $model->organizer_id)) {
            // 404, not 403: do not confirm that another organizer's event exists. Still audited.
            $this->audit->record('organizer.access_denied', 'denied', $user->id, 'event', $model->id, ['action' => 'activity.event', 'permission' => 'activity.view']);
            abort(404);
        }

        $q = $this->activity->aboutEvent($this->activity->base(), $model->id);

        return response()->json($this->activity->paginate($this->activity->filter($q, $filters), $filters['per_page']));
    }

    public function admin(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->access->can($user, 'admin.activity.view', null)) {
            return $this->forbidden('admin.activity_list', $user->id, null, ['reason' => 'missing_permission']);
        }
        $filters = $this->filters($request, admin: true);

        $q = $this->activity->base();
        if (! empty($filters['organizer_id'])) {
            $this->activity->ownedByOrganizers($q, [$filters['organizer_id']]);
        }

        return response()->json($this->activity->paginate($this->activity->filter($q, $filters), $filters['per_page'], withOrganizer: true));
    }

    private function filters(Request $request, bool $admin = false): array
    {
        $data = $request->validate([
            'action' => ['nullable', 'string', 'max:500', 'regex:/^[a-z_.]+(,[a-z_.]+){0,19}$/'],
            'approvals' => ['nullable', 'boolean'],
            'resource_type' => ['nullable', Rule::in(ActivityQuery::RESOURCE_TYPES)],
            'event_id' => ['nullable', 'uuid'],
            'actor_user_id' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'result' => ['nullable', Rule::in(ActivityQuery::RESULTS)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ] + ($admin ? ['organizer_id' => ['nullable', 'uuid']] : []));

        $data['approvals'] = $request->boolean('approvals');
        $data['per_page'] = (int) ($data['per_page'] ?? 20);

        return $data;
    }

    private function forbidden(string $auditAction, string $userId, ?string $resourceType, array $meta): JsonResponse
    {
        $this->audit->record($auditAction, 'denied', $userId, $resourceType, null, $meta);

        return response()->json(['message' => 'Forbidden.'], 403);
    }
}
