<?php

namespace App\Modules\Events\Http\Controllers;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Services\EventListCache;
use App\Modules\Inventory\Models\TicketType;
use App\Support\PublicCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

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
        ]);
        $page = max(1, (int) $request->query('page', 1));

        // OD-028: served from a short cache (see EventListCache). Validation runs first, so bad input is never cached.
        return response()->json(EventListCache::remember($data + ['page' => $page], fn () => $this->listEvents($data, $page)));
    }

    private function listEvents(array $data, int $pageNumber): array
    {
        $query = Event::query()
            ->where('status', Event::STATUS_PUBLISHED)
            ->where('starts_at', '>=', now())
            ->orderBy('starts_at')->orderBy('id');

        if (! empty($data['q'])) {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $data['q']).'%';
            $query->where(fn ($q) => $q->where('title', 'like', $like)->orWhere('venue', 'like', $like));
        }
        if (! empty($data['from'])) {
            $query->where('starts_at', '>=', Carbon::parse($data['from'])->utc());
        }
        if (! empty($data['to'])) {
            $to = Carbon::parse($data['to'])->utc();
            $query->where('starts_at', '<=', preg_match('/^\d{4}-\d{2}-\d{2}$/', $data['to']) ? $to->endOfDay() : $to);
        }
        $page = $query->paginate($data['per_page'] ?? 20, ['id', 'public_code', 'title', 'venue', 'timezone', 'starts_at', 'ends_at'], 'page', $pageNumber);

        return [
            'data' => collect($page->items())->map(fn (Event $e) => [
                'public_code' => $e->public_code,
                'title' => $e->title,
                'venue' => $e->venue,
                'timezone' => $e->timezone,
                'starts_at' => $e->starts_at?->toIso8601ZuluString(),
                'ends_at' => $e->ends_at?->toIso8601ZuluString(),
            ])->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ];
    }

    /** Public ticket types of a PUBLISHED event: active types only, available count only (no reserved/sold). */
    public function ticketTypes(string $code): JsonResponse
    {
        abort_unless(PublicCode::isValid('EV', 6, $code), 404);
        $event = Event::query()->where('public_code', $code)->where('status', Event::STATUS_PUBLISHED)->firstOrFail();

        return response()->json(['data' => TicketType::query()->where('event_id', $event->id)
            ->where('status', TicketType::STATUS_ON_SALE)->orderBy('price_minor')->orderBy('id')->get()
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
            'ticket_types' => $event->ticketTypes()->where('status', 'on_sale')->get()->map(fn (TicketType $t) => [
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
