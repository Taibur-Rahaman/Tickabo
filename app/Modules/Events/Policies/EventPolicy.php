<?php

namespace App\Modules\Events\Policies;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AccessControl;
use Illuminate\Auth\Access\Response;

/**
 * Organizer A can never see or touch Organizer B's events. Out-of-scope events answer 404
 * (not 403) so event existence is not disclosed to other organizers.
 */
final class EventPolicy
{
    public function __construct(private readonly AccessControl $access) {}

    public function view(User $user, Event $event): Response
    {
        return $this->access->can($user, 'events.view', $event->organizer_id)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function update(User $user, Event $event): Response
    {
        return $this->access->can($user, 'events.update', $event->organizer_id)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function manageTicketTypes(User $user, Event $event): Response
    {
        return $this->access->can($user, 'ticket_types.manage', $event->organizer_id)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function create(User $user, string $organizerId): Response
    {
        return $this->access->can($user, 'events.create', $organizerId)
            ? Response::allow()
            : Response::deny('You cannot create events for this organizer.');
    }
}
