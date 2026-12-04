<?php

namespace App\Modules\Events\Services;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AccessControl;

/**
 * Phase 3.1 (OD-037): the one place the admin-created rule lives.
 *
 * An event is admin-created when the user who created it holds a Super Admin or
 * Admin assignment at check time. There is no separate admin event-create endpoint —
 * an admin creates through the same organizer endpoint, so created_by is the
 * discriminator. A missing creator is never exempt.
 *
 * Both the publish gate (EventLifecycleService::publish) and the organizer API
 * (OrganizerEventController::present) ask here, so the backend exemption and the
 * dashboard's Publish button can never drift apart.
 */
final class EventAdminCreated
{
    /** @var array<string, bool> creator id => admin-created, cached for this request. */
    private array $cache = [];

    public function __construct(private readonly AccessControl $access) {}

    public function isAdminCreated(Event $event): bool
    {
        if ($event->created_by === null) {
            return false;
        }
        if (array_key_exists($event->created_by, $this->cache)) {
            return $this->cache[$event->created_by];
        }
        $creator = User::query()->find($event->created_by);
        if ($creator === null) {
            return $this->cache[$event->created_by] = false;
        }

        return $this->cache[$event->created_by]
            = $this->access->isSuperAdmin($creator) || $this->access->hasRole($creator, Role::ADMIN);
    }
}
