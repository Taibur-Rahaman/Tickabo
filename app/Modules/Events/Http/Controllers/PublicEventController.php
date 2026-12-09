<?php

namespace App\Modules\Events\Http\Controllers;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Services\PublicEventListing;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Services\EventGatewaySelection;
use App\Support\PublicCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Public read-only view of a PUBLISHED event. The EV code is a lookup key, not a permission. */
final class PublicEventController
{
    /**
     * Public discovery (Task 3): PUBLISHED events that have not started yet, soonest first.
     * Draft, unpublished and cancelled events never appear. from/to filter starts_at; date-only values
     * are whole UTC days (timezone semantics are OD-023, not invented here).
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
            // OD-046: the same two filters the home page offers.
            'category' => ['nullable', 'string', \Illuminate\Validation\Rule::in(Event::CATEGORIES)],
            'city' => ['nullable', 'string', \Illuminate\Validation\Rule::in(array_keys((array) config('homepage.cities')))],
        ]);
        $page = max(1, (int) $request->query('page', 1));

        // OD-028: served from a short cache (see EventListCache). Validation runs first, so bad input is never cached.
        // Task 22: the query lives in PublicEventListing so the marketplace home page reads the same cached list.
        return response()->json(PublicEventListing::cached($data, $page));
    }

    /** Public ticket types of a PUBLISHED event: active types only, available count only (no reserved/sold). */
    public function ticketTypes(string $code): JsonResponse
    {
        abort_unless(PublicCode::isValid('EV', 6, $code), 404);
        $event = Event::query()->where('public_code', $code)->where('status', Event::STATUS_PUBLISHED)->firstOrFail();

        return response()->json(['data' => TicketType::query()->where('event_id', $event->id)
            ->where('status', TicketType::STATUS_ON_SALE)->orderBy('price_minor')->orderBy('id')->get()
            // Brief F point 23: same rows as the public event page — a category that is not
            // live stays hidden; only a genuinely sold-out one is listed.
            ->filter(fn (TicketType $t) => $t->isVisibleOnPublicPage())->values()
            ->map(fn (TicketType $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'price_minor' => $t->price_minor,
                'is_complimentary' => $t->is_complimentary,
                'currency' => $t->currency,
                'available' => $t->available(),
                'max_per_order' => $t->max_per_order,
                'sale_starts_at' => $t->sale_starts_at?->toIso8601ZuluString(),
                'sale_ends_at' => $t->sale_ends_at?->toIso8601ZuluString(),
                'on_sale_now' => $t->isOnSale(),
            ])]);
    }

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
            // Task 27 (OD-034): gateways this event offers at checkout, names only (never settings or credentials).
            'payment_gateways' => app(EventGatewaySelection::class)->present(app(EventGatewaySelection::class)->offered($event)),
            // Brief F point 23: same visibility as the event page and ticket-types endpoint.
            'ticket_types' => $event->ticketTypes()->where('status', 'on_sale')->get()->filter(
                fn (TicketType $t) => $t->isVisibleOnPublicPage())->values()->map(fn (TicketType $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'price_minor' => $t->price_minor,
                'is_complimentary' => $t->is_complimentary,
                'currency' => $t->currency,
                'available' => $t->available(),
                'max_per_order' => $t->max_per_order,
            ]),
        ]]);
    }
}
