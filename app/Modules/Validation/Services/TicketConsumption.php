<?php

namespace App\Modules\Validation\Services;

use App\Modules\Tickets\Models\Ticket;
use App\Modules\Validation\Models\ValidationEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The single place a ticket becomes consumed. First scan wins, enforced twice in one transaction:
 *   1. compare-and-set: UPDATE tickets SET status='consumed' WHERE id=? AND status='issued'
 *      (exactly one concurrent caller can see 1 affected row),
 *   2. the unique index on validation_events.authoritative_ticket_id (a second authoritative row
 *      for the same ticket cannot exist, whatever the code does).
 * The loser's transaction rolls back and the caller records it as already_used.
 */
final class TicketConsumption
{
    /**
     * @param  array<string,mixed>  $attributes  validation event attributes (without result fields)
     * @return ValidationEvent|null the authoritative event, or null if another scan won the race
     */
    public function consume(Ticket $ticket, array $attributes, string $reconciliation = 'authoritative'): ?ValidationEvent
    {
        try {
            return DB::transaction(function () use ($ticket, $attributes, $reconciliation) {
                $now = now();
                $eventId = (string) Str::uuid7();

                // Compare-and-set FIRST: takes the exclusive row lock on the ticket, so a concurrent
                // scan waits here and then sees status='consumed' (0 rows) instead of deadlocking.
                $won = DB::table('tickets')
                    ->where('id', $ticket->id)
                    ->where('status', Ticket::STATUS_ISSUED)
                    ->update([
                        'status' => Ticket::STATUS_CONSUMED,
                        'consumed_at' => $now,
                        'consumed_validation_event_id' => $eventId,
                        'updated_at' => $now,
                    ]);
                if ($won !== 1) {
                    throw new LostRace;
                }

                $event = new ValidationEvent($attributes + [
                    'ticket_id' => $ticket->id,
                    'result' => ValidationEvent::RESULT_VALID,
                    'reason' => null,
                    'authoritative_ticket_id' => $ticket->id, // unique index: second authoritative row impossible
                    'reconciliation_status' => $reconciliation,
                ]);
                $event->id = $eventId;
                $event->save();

                return $event;
            }, attempts: 3);
        } catch (LostRace) {
            return null;
        } catch (UniqueConstraintViolationException $e) {
            // Another transaction already holds the authoritative row for this ticket.
            if (str_contains($e->getMessage(), 'authoritative_ticket_id')) {
                return null;
            }
            throw $e; // e.g. duplicate client_event_id: handled by the caller's idempotency path
        }
    }
}

