<?php

namespace App\Modules\Events\Services;

use App\Modules\Events\Models\Event;
use Illuminate\Support\Carbon;

/**
 * The one public discovery query (Task 3), shared by GET /api/events and the marketplace home page (Task 22).
 * PUBLISHED events that have not started yet, soonest first. Draft, unpublished and cancelled events never appear.
 * from/to filter starts_at; date-only values are whole UTC days (timezone semantics are OD-023, not invented here).
 *
 * Moved here unchanged from PublicEventController::listEvents so there is a single listing path.
 */
final class PublicEventListing
{
    /**
     * Cached page (OD-028, EventListCache). Callers validate $filters first, so bad input is never cached.
     *
     * @param  array{q?: string, from?: string, to?: string, per_page?: int, category?: string, city?: string}  $filters
     */
    public static function cached(array $filters, int $page): array
    {
        return EventListCache::remember($filters + ['page' => $page], fn () => self::build($filters, $page));
    }

    public static function build(array $data, int $pageNumber): array
    {
        $query = Event::query()
            ->where('status', Event::STATUS_PUBLISHED)
            ->where('starts_at', '>=', now())
            ->orderBy('starts_at')->orderBy('id');

        if (! empty($data['q'])) {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $data['q']).'%';
            $query->where(fn ($q) => $q->where('title', 'like', $like)->orWhere('venue', 'like', $like));
        }
        // OD-046: category is exact; an uncategorised event (NULL) only ever appears unfiltered.
        if (! empty($data['category'])) {
            $query->where('category', $data['category']);
        }
        // OD-046: city = the venue contains one of the city's spellings (config homepage.cities).
        if (! empty($data['city'])) {
            $names = (array) (config('homepage.cities')[$data['city']] ?? []);
            $query->where(function ($q) use ($names) {
                foreach ($names as $name) {
                    $q->orWhere('venue', 'like', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], (string) $name).'%');
                }
                if ($names === []) {
                    $q->whereRaw('1 = 0'); // an unknown city matches nothing; it never widens the list
                }
            });
        }
        if (! empty($data['from'])) {
            $query->where('starts_at', '>=', Carbon::parse($data['from'])->utc());
        }
        if (! empty($data['to'])) {
            $to = Carbon::parse($data['to'])->utc();
            $query->where('starts_at', '<=', preg_match('/^\d{4}-\d{2}-\d{2}$/', $data['to']) ? $to->endOfDay() : $to);
        }
        $page = $query->paginate($data['per_page'] ?? 20, ['id', 'public_code', 'title', 'venue', 'timezone', 'starts_at', 'ends_at'], 'page', $pageNumber);

        // Task 27 (OD-034): offered gateways per event, names only, one query for the page.
        $gateways = app(\App\Modules\Orders\Services\EventGatewaySelection::class)->offeredFor(collect($page->items())->pluck('id')->all());

        return [
            'data' => collect($page->items())->map(fn (Event $e) => [
                'public_code' => $e->public_code,
                'title' => $e->title,
                'venue' => $e->venue,
                'timezone' => $e->timezone,
                'starts_at' => $e->starts_at?->toIso8601ZuluString(),
                'ends_at' => $e->ends_at?->toIso8601ZuluString(),
                'payment_gateways' => $gateways[$e->id] ?? [],
            ])->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ];
    }
}
