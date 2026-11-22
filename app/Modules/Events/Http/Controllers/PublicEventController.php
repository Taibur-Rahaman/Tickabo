<?php

namespace App\Modules\Events\Http\Controllers;

use App\Modules\Events\Models\Event;
use App\Modules\Inventory\Models\TicketType;
use App\Support\PublicCode;
use Illuminate\Http\JsonResponse;

/** Public read-only view of a PUBLISHED event. The EV code is a lookup key, not a permission. */
final class PublicEventController
{
    public function show(string $code): JsonResponse
    {
        abort_unless(PublicCode::isValid('EV', 6, $code), 404);
        $event = Event::query()->where('public_code', $code)->where('status', Event::STATUS_PUBLISHED)->firstOrFail();

        return response()->json(['data' => [
            'public_code' => $event->public_code,
            'title' => $event->title,
            'venue' => $event->venue,
            'timezone' => $event->timezone,
            'starts_at' => $event->starts_at?->toIso8601String(),
            'ends_at' => $event->ends_at?->toIso8601String(),
            'ticket_types' => $event->ticketTypes()->where('status', 'on_sale')->get()->map(fn (TicketType $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'price_minor' => $t->price_minor,
                'currency' => $t->currency,
                'available' => $t->available(),
                'max_per_order' => $t->max_per_order,
            ]),
        ]]);
    }
}
