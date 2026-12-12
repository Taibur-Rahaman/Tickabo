<?php

namespace App\Modules\Events\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventApprovalRequest;
use App\Modules\Events\Models\Gate;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Support\Utc;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Event edit / publish / unpublish / cancel. OD-017 (PM decision 2026-11-23):
 *  - publish needs at least one active ticket type with total_quantity > 0 and a sale window,
 *    and at least one active gate (Phase 3A BASE, 2026-12-05: without a gate no staff can be
 *    assigned and no Gate Code can be issued, so the event could never validate a ticket);
 *  - unpublish and cancel are blocked once anything is sold (and, here, while anything is reserved,
 *    so a pending payment cannot complete into a hidden or cancelled event);
 *  - cancelled is terminal: never public, never republished, never edited.
 * Each decision runs with the event row and its ticket-type rows locked (the rows a buyer's reservation
 * locks), so a sale and a status change cannot interleave; transactions retry on deadlock. All times are UTC; the event timezone is display-only (OD-023).
 */
final class EventLifecycleService
{
    public function __construct(private readonly AuditLogger $audit, private readonly EventAdminCreated $adminCreated, private readonly TicketTypeGateService $gates) {}

    /** @param  array<string,mixed>  $changes  validated subset of title, description, venue, timezone, starts_at, ends_at, validation_grace_minutes, category */
    public function update(Event $event, User $actor, array $changes): Event
    {
        // Brief H, H-F1b: trim the description; a blank description stores null, never
        // whitespace, so the public page renders no description section for it.
        if (array_key_exists('description', $changes)) {
            $changes['description'] = is_string($changes['description']) && trim($changes['description']) !== '' ? trim($changes['description']) : null;
        }

        return DB::transaction(function () use ($event, $actor, $changes) {
            [$event, $sold] = $this->lockWithSales($event);
            $this->assertNotCancelled($event);

            $dirty = array_keys(array_filter($changes, fn ($v, $k) => $this->differs($event, $k, $v), ARRAY_FILTER_USE_BOTH));
            // The validation grace (OD-032) is a gate setting, not a term of sale, so it stays editable after sales.
            // So is the discovery category (OD-046): it only decides where the event is listed.
            // So is the description (Brief H, H-F1b): display copy on the public page, not a term of sale.
            if ($sold > 0 && array_diff($dirty, ['venue', 'timezone', 'validation_grace_minutes', 'category', 'description'])) {
                // Brief H, H-F1b v2 (F1b-6): the message must list everything that stays editable —
                // the old text said only venue and timezone, but grace minutes, category and the
                // description can also change after sales.
                throw ValidationException::withMessages(['event' => 'Tickets have been sold for this event; only venue, timezone, validation grace, category and description can be changed.']);
            }

            $starts = array_key_exists('starts_at', $changes) ? Utc::parse($changes['starts_at']) : $event->starts_at;
            $ends = array_key_exists('ends_at', $changes) ? Utc::parse($changes['ends_at']) : $event->ends_at;
            if ($starts && $ends && $starts->gte($ends)) {
                throw ValidationException::withMessages(['starts_at' => 'The event must start before it ends.']);
            }
            if ($event->isPublished() && in_array('starts_at', $dirty, true) && $starts->lt(now())) {
                throw ValidationException::withMessages(['starts_at' => 'A published event cannot be moved into the past.']);
            }

            if ($dirty) {
                $fill = array_intersect_key($changes, array_flip($dirty));
                // Store UTC. Eloquent would otherwise save a "+06:00" wall-clock time as if it were UTC.
                foreach (['starts_at' => $starts, 'ends_at' => $ends] as $k => $v) {
                    if (isset($fill[$k])) {
                        $fill[$k] = $v;
                    }
                }
                $event->forceFill($fill)->save();
                $this->audit->record('event.updated', 'success', $actor->id, 'event', $event->id, ['fields' => $dirty]);
            }

            return $event->fresh();
        }, attempts: 3);
    }

    public function publish(Event $event, User $actor): Event
    {
        return DB::transaction(function () use ($event, $actor) {
            [$event] = $this->lockWithSales($event);
            if ($event->status === Event::STATUS_CANCELLED) {
                throw ValidationException::withMessages(['event' => 'A cancelled event cannot be published again.']);
            }
            if ($event->isPublished()) {
                return $event;
            }
            $sellable = TicketType::query()->where('event_id', $event->id)
                ->where('status', TicketType::STATUS_ON_SALE)
                ->where('total_quantity', '>', 0)
                ->whereNotNull('sale_starts_at')->whereNotNull('sale_ends_at')
                ->whereColumn('sale_starts_at', '<', 'sale_ends_at')
                ->exists();
            if (! $sellable) {
                throw ValidationException::withMessages(['event' => 'Publishing needs at least one active ticket type with quantity above zero and a sale window.']);
            }
            // OD-049: every sellable category needs at least one active gate before publishing.
            // Placed right after the sellable check, so the existing error keys for the
            // paid-gateway and approval failures below are unchanged.
            $missing = $this->gates->missingBindings($event);
            if ($missing !== []) {
                throw ValidationException::withMessages(['ticket_type_gates' => 'Every ticket category needs at least one gate before publishing. Assign gates to: '.implode(', ', $missing).'.']);
            }
            // Task 27 (OD-034): a paid event must offer a payment gateway (no silent fallback). Free-only events are unaffected.
            $paid = TicketType::query()->where('event_id', $event->id)->where('status', TicketType::STATUS_ON_SALE)
                ->where('price_minor', '>', 0)->exists();
            if ($paid && ! app(\App\Modules\Orders\Services\EventGatewaySelection::class)->canTakePayments($event)) {
                throw ValidationException::withMessages(['payment_gateways' => 'This event has paid tickets but no payment gateway enabled. Choose at least one before publishing.']);
            }
            // Phase 3.1 (OD-037): an organizer-created event needs an approved approval
            // request before it can publish. Placed AFTER the sellable + gateway checks so
            // the existing error keys for those failures are unchanged. Admin-created events
            // are exempt — the approver does not request approval from themselves.
            if (! $this->adminCreated->isAdminCreated($event)) {
                $approved = EventApprovalRequest::query()->where('event_id', $event->id)
                    ->where('status', EventApprovalRequest::STATUS_APPROVED)->exists();
                if (! $approved) {
                    throw ValidationException::withMessages(['event' => 'This event needs platform approval before it can be published.']);
                }
            }
            // Phase 3A BASE gates: a published event must have somewhere to scan. Without an
            // active gate no staff can be assigned and no Gate Code can be issued, so the
            // event could never validate a ticket. This stays at "at least one active gate":
            // the per-category gate assignment (which gate each ticket category may enter
            // through) is OD-049, separate work that strengthens this check — it must not
            // be built here.
            if (! Gate::query()->where('event_id', $event->id)->where('status', Gate::STATUS_ACTIVE)->exists()) {
                throw ValidationException::withMessages(['gates' => 'Publishing needs at least one active gate. Add a gate for an entrance before publishing.']);
            }
            $event->forceFill(['status' => Event::STATUS_PUBLISHED])->save();
            $this->audit->record('event.published', 'success', $actor->id, 'event', $event->id);

            return $event;
        }, attempts: 3);
    }

    public function unpublish(Event $event, User $actor): Event
    {
        return DB::transaction(function () use ($event, $actor) {
            [$event, $sold, $reserved] = $this->lockWithSales($event);
            if (! $event->isPublished()) {
                throw ValidationException::withMessages(['event' => 'Only a published event can be unpublished.']);
            }
            if ($sold > 0 || $reserved > 0) {
                throw ValidationException::withMessages(['event' => $sold > 0
                    ? 'Tickets have been sold; this event can no longer be unpublished.'
                    : 'Orders are awaiting payment; try again after they complete or expire.']);
            }
            $event->forceFill(['status' => Event::STATUS_DRAFT])->save();
            $this->audit->record('event.unpublished', 'success', $actor->id, 'event', $event->id);

            return $event;
        }, attempts: 3);
    }

    public function cancel(Event $event, User $actor, ?string $reason): Event
    {
        return DB::transaction(function () use ($event, $actor, $reason) {
            [$event, $sold, $reserved] = $this->lockWithSales($event);
            if ($event->status === Event::STATUS_CANCELLED) {
                return $event;
            }
            $paidOrders = Order::query()->where('event_id', $event->id)
                ->whereIn('status', [Order::STATUS_PAID, Order::STATUS_PAYMENT_REVIEW])->exists();
            if ($sold > 0 || $paidOrders) {
                throw ValidationException::withMessages(['event' => 'Tickets have been sold; this event cannot be cancelled here (refund policy OD-018).']);
            }
            if ($reserved > 0) {
                throw ValidationException::withMessages(['event' => 'Orders are awaiting payment; try again after they complete or expire.']);
            }
            $event->forceFill(['status' => Event::STATUS_CANCELLED])->save();
            $this->audit->record('event.cancelled', 'success', $actor->id, 'event', $event->id, ['reason' => $reason]);

            return $event;
        }, attempts: 3);
    }

    /** @return array{0: Event, 1: int, 2: int} locked event, units sold, units reserved */
    private function lockWithSales(Event $event): array
    {
        // Event row first, then its ticket types: the same order a buyer takes them in (the order insert
        // locks the event row via its foreign key before reserve() locks the ticket type). Reversing it deadlocks.
        $locked = Event::query()->lockForUpdate()->findOrFail($event->id);
        $types = TicketType::query()->where('event_id', $event->id)->orderBy('id')->lockForUpdate()->get(['id', 'sold_quantity', 'reserved_quantity']);

        return [$locked, (int) $types->sum('sold_quantity'), (int) $types->sum('reserved_quantity')];
    }

    private function assertNotCancelled(Event $event): void
    {
        if ($event->status === Event::STATUS_CANCELLED) {
            throw ValidationException::withMessages(['event' => 'A cancelled event cannot be changed.']);
        }
    }

    private function differs(Event $event, string $key, mixed $value): bool
    {
        $current = $event->{$key};
        if (in_array($key, ['starts_at', 'ends_at'], true)) {
            return $value !== null && ($current === null || ! Utc::parse($value)->equalTo($current));
        }
        if ($key === 'validation_grace_minutes') {
            return (int) $value !== (int) $current;
        }

        return $current !== $value;
    }
}
