<?php

namespace App\Modules\Events\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AccessControl;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Str;

/**
 * Task 3 organizer endpoints: load the event first, then resolve scope from its organizer_id.
 * Unknown event => 404. Event of another organizer => 403 and an audit row (PM rule for Task 3).
 */
final class OrganizerEventAccess
{
    public function __construct(private readonly AccessControl $access, private readonly AuditLogger $audit) {}

    public function event(User $user, string $eventId, string $permission, string $action): Event
    {
        abort_unless(Str::isUuid($eventId), 404);
        $event = Event::query()->findOrFail($eventId);

        if (! $this->access->can($user, $permission, $event->organizer_id)) {
            $this->audit->record('organizer.access_denied', 'denied', $user->id, 'event', $event->id, [
                'action' => $action, 'permission' => $permission,
            ]);
            throw new HttpResponseException(response()->json(['message' => 'Forbidden.'], 403));
        }

        return $event;
    }
}
