<?php

namespace App\Modules\Events\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventApprovalRequest;
use App\Modules\Events\Models\PlatformSetting;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Phase 3.1 (OD-037): the one place an event approval request is filed.
 *
 * Creating an event files a request automatically (OrganizerEventController::store),
 * and an organizer whose request was rejected files again by hand
 * (EventApprovalRequestController::store). Both go through here so the draft-only
 * rule, the one-open-request rule, the fee snapshot and the audit row can never drift
 * apart. Admin-created events never reach this service: the approver does not request
 * approval from themselves (see EventLifecycleService::publish).
 *
 * @return array{request: EventApprovalRequest, created: bool} `created` is false
 *         when an open request already exists for the event.
 */
final class EventApprovalFiling
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function fileFor(Event $event, User $actor): array
    {
        if ($event->status !== Event::STATUS_DRAFT) {
            throw ValidationException::withMessages(['event' => 'Only a draft event can request approval.']);
        }
        $existing = EventApprovalRequest::query()
            ->where('event_id', $event->id)
            ->where('status', EventApprovalRequest::STATUS_PENDING)
            ->first();
        if ($existing !== null) {
            return ['request' => $existing, 'created' => false];
        }

        $created = DB::transaction(function () use ($event) {
            return EventApprovalRequest::create([
                'event_id' => $event->id,
                'organizer_id' => $event->organizer_id,
                'status' => EventApprovalRequest::STATUS_PENDING,
                'fee_amount_bdt' => PlatformSetting::feeBdt(),
            ]);
        }, attempts: 3);

        // Literal action string: ActivityHistoryTest requires every APPROVAL_ACTIONS entry
        // to appear as record('action' in app/ source. Resource is the event so the decision
        // shows in the organizer history feed (approvals group).
        $this->audit->record('event.approval.requested', 'success', $actor->id, 'event', $event->id, [
            'approval_request_id' => $created->id,
            'fee_amount_bdt' => $created->fee_amount_bdt,
        ]);

        return ['request' => $created, 'created' => true];
    }
}
