<?php

namespace Database\Seeders\Support;

use App\Modules\Events\Models\Event;
use App\Modules\Inventory\Models\TicketType;
use Carbon\CarbonInterface;

/**
 * Events + ticket types for the marketplace demo seeder and the home-page tests (Task 22).
 * Rows go through the Eloquent models, so public codes, derived flags and list-cache invalidation all run as usual.
 * Organizer/user rows behind an event come from RequiredRow unless organizer_id / created_by are passed.
 */
final class MarketplaceFixtures
{
    /**
     * @param  array<string, mixed>  $attributes  event columns; status defaults to published, timezone to Asia/Dhaka
     * @param  list<array<string, mixed>>  $types  name, price_minor, and optionally total, status, sold_out,
     *                                              sale_starts_at, sale_ends_at
     */
    public static function event(array $attributes, array $types = [['name' => 'General', 'price_minor' => 50000]]): Event
    {
        $event = new Event;
        $event->forceFill(RequiredRow::values('events', $attributes + [
            'status' => Event::STATUS_PUBLISHED,
            'timezone' => 'Asia/Dhaka',
        ]));
        $event->save();

        foreach ($types as $type) {
            self::ticketType($event, $type);
        }

        return $event->refresh();
    }

    public static function ticketType(Event $event, array $t): TicketType
    {
        /** @var CarbonInterface $starts */
        $starts = $event->starts_at;
        $price = (int) $t['price_minor'];
        $total = (int) ($t['total'] ?? 100);
        $saleStarts = $t['sale_starts_at'] ?? min(now()->subDay(), $starts->copy()->subDays(2));

        $values = [
            'event_id' => $event->id,
            'name' => $t['name'],
            'price_minor' => $price,
            'is_complimentary' => $price === 0,
            'currency' => 'BDT',
            'total_quantity' => $total,
            'max_per_order' => $t['max_per_order'] ?? 10,
            'status' => $t['status'] ?? TicketType::STATUS_ON_SALE,
            'sale_starts_at' => $saleStarts,
            'sale_ends_at' => $t['sale_ends_at'] ?? $starts,
            'created_by' => $event->created_by,
        ];
        if (! empty($t['sold_out'])) {
            $soldColumn = RequiredRow::firstExistingColumn('ticket_types', ['sold_quantity', 'quantity_sold', 'sold_count', 'sold']);
            if ($soldColumn !== null) {
                $values[$soldColumn] = $total;
            }
        }

        $type = new TicketType;
        $type->forceFill(RequiredRow::values('ticket_types', $values));
        $type->save();

        return $type;
    }
}
