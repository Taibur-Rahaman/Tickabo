<?php

namespace App\Modules\Inventory\Services;

use App\Modules\Events\Models\Event;
use App\Modules\Inventory\Exceptions\InsufficientInventory;
use App\Modules\Inventory\Exceptions\SaleConditionsChanged;
use App\Modules\Inventory\Models\InventoryReservation;
use App\Modules\Inventory\Models\TicketType;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The only code allowed to move reserved/sold counters. Three independent guards keep
 * reserved + sold <= total under concurrency:
 *   1. SELECT ... FOR UPDATE on the ticket_type row (serializes competing buyers),
 *   2. a conditional UPDATE that only succeeds if the invariant still holds after the change,
 *   3. the database CHECK constraint chk_ticket_types_inventory (or SQLite trigger).
 *
 * Lock order everywhere: orders -> inventory_reservations -> ticket_types (sorted by id), to avoid deadlocks.
 * Every method must run inside a caller's DB transaction.
 */
final class InventoryService
{
    /**
     * @param  array<string,int>  $lines  ticket_type_id => quantity
     */
    /**
     * @param  array<string,int>  $expectedPrices  ticket_type_id => price_minor the customer was quoted (Task 3)
     */
    public function reserve(string $orderId, array $lines, DateTimeInterface $expiresAt, array $expectedPrices = []): void
    {
        $this->assertInTransaction();
        ksort($lines, SORT_STRING);

        foreach ($lines as $ticketTypeId => $qty) {
            if (! is_int($qty) || $qty < 1) {
                throw new LogicException('Quantity must be a positive integer.');
            }
            $type = TicketType::query()->lockForUpdate()->findOrFail($ticketTypeId);

            // Task 3: ticket types can now be repriced/deactivated and events unpublished/cancelled while orders
            // are in flight. Re-check on the LOCKED rows; a locking read on the event sees its latest committed status.
            $eventStatus = Event::query()->whereKey($type->event_id)->sharedLock()->value('status');
            if ($eventStatus !== Event::STATUS_PUBLISHED || ! $type->isOnSale()
                || (isset($expectedPrices[$type->id]) && $expectedPrices[$type->id] !== $type->price_minor)) {
                throw new SaleConditionsChanged($type->id);
            }

            $affected = DB::table('ticket_types')
                ->where('id', $type->id)
                ->whereRaw('reserved_quantity + sold_quantity + ? <= total_quantity', [$qty])
                ->update([
                    'reserved_quantity' => DB::raw('reserved_quantity + '.(int) $qty),
                    'updated_at' => now(),
                ]);
            if ($affected !== 1) {
                throw new InsufficientInventory($type->id, $qty, $type->available());
            }

            InventoryReservation::create([
                'ticket_type_id' => $type->id,
                'order_id' => $orderId,
                'quantity' => $qty,
                'status' => InventoryReservation::STATUS_ACTIVE,
                'expires_at' => $expiresAt,
            ]);
        }
    }

    /**
     * Converts an order's reservations into sold inventory. Idempotent: converted rows are skipped.
     * If a reservation was already released (payment arrived after expiry) it tries to sell from
     * remaining stock; if none is left it throws and the caller flags the order for review.
     */
    public function commit(string $orderId): void
    {
        $this->assertInTransaction();
        $reservations = InventoryReservation::query()
            ->where('order_id', $orderId)
            ->orderBy('ticket_type_id')
            ->lockForUpdate()
            ->get();

        foreach ($reservations as $r) {
            if ($r->status === InventoryReservation::STATUS_CONVERTED) {
                continue;
            }
            $q = (int) $r->quantity;

            if ($r->status === InventoryReservation::STATUS_ACTIVE) {
                $affected = DB::table('ticket_types')->where('id', $r->ticket_type_id)
                    ->where('reserved_quantity', '>=', $q)
                    ->update([
                        'reserved_quantity' => DB::raw('reserved_quantity - '.$q),
                        'sold_quantity' => DB::raw('sold_quantity + '.$q),
                        'updated_at' => now(),
                    ]);
            } else { // released
                $affected = DB::table('ticket_types')->where('id', $r->ticket_type_id)
                    ->whereRaw('reserved_quantity + sold_quantity + ? <= total_quantity', [$q])
                    ->update(['sold_quantity' => DB::raw('sold_quantity + '.$q), 'updated_at' => now()]);
            }
            if ($affected !== 1) {
                $type = TicketType::query()->find($r->ticket_type_id);
                throw new InsufficientInventory($r->ticket_type_id, $q, $type?->available() ?? 0);
            }
            $r->forceFill(['status' => InventoryReservation::STATUS_CONVERTED, 'converted_at' => now()])->save();
        }
    }

    /** Releases an order's active reservations. Idempotent: already released/converted rows are untouched. */
    public function release(string $orderId): int
    {
        $this->assertInTransaction();
        $released = 0;
        $reservations = InventoryReservation::query()
            ->where('order_id', $orderId)
            ->where('status', InventoryReservation::STATUS_ACTIVE)
            ->orderBy('ticket_type_id')
            ->lockForUpdate()
            ->get();

        foreach ($reservations as $r) {
            $q = (int) $r->quantity;
            DB::table('ticket_types')->where('id', $r->ticket_type_id)
                ->where('reserved_quantity', '>=', $q)
                ->update(['reserved_quantity' => DB::raw('reserved_quantity - '.$q), 'updated_at' => now()]);
            $r->forceFill(['status' => InventoryReservation::STATUS_RELEASED, 'released_at' => now()])->save();
            $released++;
        }

        return $released;
    }

    /**
     * Task 3. Sets total_quantity. Increase: always allowed. Decrease: only down to sold + reserved, checked
     * atomically against concurrent buyers (row lock + conditional UPDATE + the DB CHECK constraint).
     *
     * @return bool false if the new total is below sold + reserved
     */
    public function setTotal(TicketType $type, int $newTotal): bool
    {
        $this->assertInTransaction();
        TicketType::query()->lockForUpdate()->findOrFail($type->id);

        return DB::table('ticket_types')->where('id', $type->id)
            ->whereRaw('reserved_quantity + sold_quantity <= ?', [$newTotal])
            ->update(['total_quantity' => $newTotal, 'updated_at' => now()]) === 1;
    }

    /** Task 3. Deactivates a ticket type only if nothing is sold or reserved, atomically. */
    public function deactivate(TicketType $type): bool
    {
        $this->assertInTransaction();
        TicketType::query()->lockForUpdate()->findOrFail($type->id);

        return DB::table('ticket_types')->where('id', $type->id)
            ->where('reserved_quantity', 0)->where('sold_quantity', 0)
            ->update(['status' => TicketType::STATUS_INACTIVE, 'updated_at' => now()]) === 1;
    }

    private function assertInTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Inventory changes must run inside a database transaction.');
        }
    }
}
