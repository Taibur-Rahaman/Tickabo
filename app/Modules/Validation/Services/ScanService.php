<?php

namespace App\Modules\Validation\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Events\Services\TicketTypeGateService;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\User;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Models\TicketCredential;
use App\Modules\Tickets\Services\CredentialService;
use App\Modules\Validation\Models\ValidationEvent;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Online validation. The scanner sends only the opaque credential from the QR; the server decides.
 * The public ticket code is never accepted as proof.
 */
final class ScanService
{
    public function __construct(
        private readonly ScanScope $scope,
        private readonly TicketConsumption $consumption,
        private readonly ScanPresenter $presenter,
        private readonly AuditLogger $audit,
        private readonly TicketTypeGateService $gates,
    ) {}

    /** @throws ScopeDenied */
    public function scan(User $staff, Device $device, string $eventId, string $gateId, string $rawCredential, string $clientEventId): array
    {
        // Idempotent retry: same client_event_id from the same device returns the original outcome.
        if ($existing = ValidationEvent::query()->where('client_event_id', $clientEventId)->first()) {
            return $this->replay($existing, $device, $staff);
        }

        try {
            [$event, $gate] = $this->scope->authorize($staff, $device, $eventId, $gateId);
        } catch (ScopeDenied $e) {
            $this->audit->record('validation.scope_denied', 'denied', $staff->id, 'event', $eventId,
                ['gate_id' => $gateId, 'reason' => $e->reason], $device->id);
            throw $e;
        }

        $base = [
            'client_event_id' => $clientEventId,
            'event_id' => $event->id,
            'gate_id' => $gate->id,
            'device_id' => $device->id,
            'staff_user_id' => $staff->id,
            'mode' => 'online',
            'server_received_at' => now(),
        ];

        if (! CredentialService::isWellFormed($rawCredential)) {
            return $this->reject($base, null, null, ValidationEvent::RESULT_INVALID, 'malformed_credential');
        }
        $hash = CredentialService::hash($rawCredential);
        $credential = TicketCredential::query()->where('credential_hash', $hash)->first();

        // Unknown and revoked credentials get the same answer so the endpoint is not an oracle.
        if (! $credential || $credential->status !== 'active') {
            return $this->reject($base, null, $hash, ValidationEvent::RESULT_INVALID, 'unknown_credential');
        }
        $ticket = Ticket::query()->find($credential->ticket_id);

        if ($ticket->event_id !== $event->id) {
            return $this->reject($base, null, $hash, ValidationEvent::RESULT_WRONG_EVENT, 'ticket_for_other_event');
        }
        // OD-032: after ends_at + grace (server clock) the ticket can no longer validate. Checked before the
        // status checks so the answer is event_ended, never already_used/invalid. Nothing about the ticket changes.
        if ($event->validationHasEnded()) {
            return $this->reject($base, $ticket, $hash, ValidationEvent::RESULT_EVENT_ENDED, 'event_ended');
        }
        if (in_array($ticket->status, [Ticket::STATUS_REFUNDED, Ticket::STATUS_CANCELLED, Ticket::STATUS_REVOKED], true)) {
            return $this->reject($base, $ticket, $hash, ValidationEvent::RESULT_NOT_ACTIVE, 'ticket_'.$ticket->status);
        }
        if ($ticket->status === Ticket::STATUS_CONSUMED) {
            return $this->reject($base, $ticket, $hash, ValidationEvent::RESULT_ALREADY_USED, 'already_consumed');
        }
        // OD-049: the ticket's category must be bound to this gate. Checked after the status checks
        // (a consumed/refunded ticket reports its own status, never wrong_gate) and before consume,
        // so a wrong-gate scan never consumes the ticket. Legacy events with no bindings admit all.
        if (! $this->gates->allowsGate($ticket, $gate->id)) {
            return $this->reject($base, $ticket, $hash, ValidationEvent::RESULT_INVALID, 'wrong_gate');
        }

        try {
            $won = $this->consumption->consume($ticket, $base + ['presented_credential_hash' => $hash]);
        } catch (UniqueConstraintViolationException) {
            // Same client_event_id raced in from a retried request: return the stored outcome.
            return $this->replay(ValidationEvent::query()->where('client_event_id', $clientEventId)->firstOrFail(), $device, $staff);
        }

        if (! $won) {
            // A concurrent scan at another gate/device consumed it a moment earlier: first scan wins.
            return $this->reject($base, $ticket, $hash, ValidationEvent::RESULT_ALREADY_USED, 'already_consumed');
        }

        return $this->response($won, $ticket);
    }

    private function reject(array $base, ?Ticket $ticket, ?string $hash, string $result, string $reason): array
    {
        try {
            $event = ValidationEvent::create($base + [
                'ticket_id' => $ticket?->id,
                'presented_credential_hash' => $hash,
                'result' => $result,
                'reason' => $reason,
                'reconciliation_status' => 'none',
            ]);
        } catch (UniqueConstraintViolationException) {
            $event = ValidationEvent::query()->where('client_event_id', $base['client_event_id'])->firstOrFail();
        }

        return $this->response($event, $ticket);
    }

    private function replay(ValidationEvent $existing, Device $device, User $staff): array
    {
        if ($existing->device_id !== $device->id) {
            throw new ScopeDenied('client_event_id_belongs_to_other_device');
        }
        if ($existing->staff_user_id !== $staff->id) {
            throw new ScopeDenied('client_event_id_belongs_to_other_staff');
        }
        $ticket = $existing->ticket_id ? Ticket::query()->find($existing->ticket_id) : null;

        return $this->response($existing, $ticket) + ['replayed' => true];
    }

    private function response(ValidationEvent $event, ?Ticket $ticket): array
    {
        $first = null;
        if ($ticket && $event->result === ValidationEvent::RESULT_ALREADY_USED && $ticket->consumed_validation_event_id) {
            $first = $this->presenter->find($ticket->fresh()->consumed_validation_event_id);
        }

        return [
            'result' => $event->result,
            'entry_allowed' => $event->result === ValidationEvent::RESULT_VALID,
            'scan' => $this->presenter->find($event->id),
            'ticket' => $ticket ? [
                'code' => $ticket->public_code,
                'ticket_type' => $ticket->ticketType?->name,
                'status' => $ticket->fresh()->status,
            ] : null,
            // For already-used tickets: when/where/who/which device let it in.
            'first_valid_scan' => $first,
            // Every scan of this ticket, each with its own time — no time-window cutoff.
            'ticket_scan_history' => $ticket ? $this->presenter->ticketHistory($ticket->id) : [],
        ];
    }
}
