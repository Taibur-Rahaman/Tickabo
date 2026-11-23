<?php

namespace App\Modules\Validation\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\User;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Models\TicketCredential;
use App\Modules\Validation\Models\ValidationEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Manual "admit" override of a disputed scan (OD-018 override, PM decision 2026-11-23).
 *  - Only admit exists in v1; nothing ever un-consumes a ticket.
 *  - Only for an original result of already_used / invalid / wrong_event / ticket_not_active, and only while
 *    the ticket is still `issued` and belongs to the original event. Everything else is a 422 BEFORE any write.
 *  - Consumption goes through TicketConsumption, the same atomic path as a scan: first-scan-wins still holds,
 *    and a ticket can never be consumed twice.
 *  - A NEW validation event (result valid, mode override, override_of = original id) is created; the original
 *    is never edited. validation_events.override_of is unique, so one dispute can be overridden at most once.
 */
final class OverrideService
{
    public const OVERRIDABLE = [
        ValidationEvent::RESULT_ALREADY_USED, ValidationEvent::RESULT_INVALID,
        ValidationEvent::RESULT_WRONG_EVENT, ValidationEvent::RESULT_NOT_ACTIVE,
    ];

    public function __construct(private readonly TicketConsumption $consumption, private readonly AuditLogger $audit) {}

    public function admit(ValidationEvent $original, User $actor, string $reason): ValidationEvent
    {
        if (! in_array($original->result, self::OVERRIDABLE, true)) {
            $this->fail($original, $actor, $reason, 'result_not_overridable', 'Only already_used, invalid, wrong_event or ticket_not_active scans can be overridden.');
        }
        if (ValidationEvent::query()->where('override_of', $original->id)->exists()) {
            $this->fail($original, $actor, $reason, 'already_overridden', 'This scan has already been overridden.');
        }

        $ticket = $this->ticketFor($original);
        if (! $ticket) {
            $this->fail($original, $actor, $reason, 'no_ticket', 'The scanned code does not match any ticket.');
        }
        if ($ticket->event_id !== $original->event_id) {
            // Admitting here would consume a ticket that was bought for a different event.
            $this->fail($original, $actor, $reason, 'ticket_for_other_event', 'The ticket belongs to a different event and cannot be admitted here.');
        }
        if ($ticket->status !== Ticket::STATUS_ISSUED) {
            $this->fail($original, $actor, $reason, 'ticket_'.$ticket->status, "The ticket is {$ticket->status}; an override can only admit an unused, valid ticket.");
        }

        try {
            $event = $this->consumption->consume($ticket, [
                'client_event_id' => (string) Str::uuid7(),
                'event_id' => $original->event_id,
                'gate_id' => $original->gate_id,
                'device_id' => $original->device_id,
                'staff_user_id' => $actor->id,
                'presented_credential_hash' => $original->presented_credential_hash,
                'mode' => 'override',
                'server_received_at' => now(),
                'override_of' => $original->id,
                'evidence' => ['override_reason' => $reason],
            ], 'override');
        } catch (UniqueConstraintViolationException) {
            $event = null; // a concurrent override of the same original won
        }
        if (! $event) {
            $this->fail($original, $actor, $reason, 'lost_race', 'The ticket was consumed or overridden a moment ago.');
        }

        $this->audit->record('validation.override_admit', 'success', $actor->id, 'validation_event', $event->id, [
            'original_validation_event_id' => $original->id, 'override_validation_event_id' => $event->id,
            'ticket_code' => $ticket->public_code, 'reason' => $reason,
        ]);

        return $event;
    }

    private function ticketFor(ValidationEvent $original): ?Ticket
    {
        if ($original->ticket_id) {
            return Ticket::query()->find($original->ticket_id);
        }
        if ($original->presented_credential_hash) { // invalid / wrong_event rows store only the hash
            $credential = TicketCredential::query()->where('credential_hash', $original->presented_credential_hash)->first();

            return $credential ? Ticket::query()->find($credential->ticket_id) : null;
        }

        return null;
    }

    private function fail(ValidationEvent $original, User $actor, string $reason, string $code, string $message): never
    {
        $this->audit->record('validation.override_admit', 'failure', $actor->id, 'validation_event', $original->id, ['refused' => $code, 'reason' => $reason]);

        throw ValidationException::withMessages(['validation_event' => $message]);
    }
}
