<?php

namespace App\Modules\Marketplace\Services;

use App\Modules\Events\Models\Event;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Marketplace\Artwork\ArtworkStore;
use App\Modules\Marketplace\Support\Display;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Turns the public listing (PublicEventListing, cached) into home-page tickets.
 *
 * The cached list decides WHICH events appear and in WHAT order. Prices and availability are never cached
 * (OD-028: the cached list must never be able to claim a ticket is available), so they are read fresh here,
 * from the same rows GET /api/events/{code}/ticket-types exposes: active (on_sale) ticket types only.
 * Membership is re-checked against the database too, so an event unpublished or started within the cache TTL
 * drops out at once.
 */
final class HomeEventCards
{
    public const STATE_ON_SALE = 'on_sale';
    public const STATE_SOLD_OUT = 'sold_out';
    public const STATE_OPENS_LATER = 'opens_later';
    public const STATE_CLOSED = 'closed';
    public const STATE_NO_TICKETS = 'no_tickets';

    /**
     * @param  list<array{public_code: string}>  $rows  the 'data' of a PublicEventListing page
     * @return list<array<string, mixed>>
     */
    public static function fromListing(array $rows): array
    {
        $codes = array_values(array_filter(array_column($rows, 'public_code')));
        if ($codes === []) {
            return [];
        }

        $events = Event::query()
            ->whereIn('public_code', $codes)
            ->where('status', Event::STATUS_PUBLISHED)
            ->where('starts_at', '>=', now())
            ->get(['id', 'public_code', 'title', 'venue', 'timezone', 'starts_at', 'ends_at', 'category',
                'artwork_header_path', 'artwork_footer_path', 'artwork_promo_path'])
            ->keyBy('public_code');

        $types = TicketType::query()
            ->whereIn('event_id', $events->pluck('id')->all())
            ->where('status', TicketType::STATUS_ON_SALE)
            ->orderBy('price_minor')->orderBy('id')
            ->get()
            ->groupBy('event_id');

        $cards = [];
        foreach ($codes as $code) {
            $event = $events->get($code);
            if ($event === null) {
                continue;
            }
            $cards[] = self::card($event, $types->get($event->id, collect()));
        }

        return $cards;
    }

    /** @param  Collection<int, TicketType>  $types  on_sale types of the event, cheapest first */
    private static function card(Event $event, Collection $types): array
    {
        $tz = $event->timezone ?: 'Asia/Dhaka';
        $starts = CarbonImmutable::instance($event->starts_at)->setTimezone($tz);

        $withStock = $types->filter(fn (TicketType $t) => $t->available() > 0);
        $buyableNow = $withStock->filter(fn (TicketType $t) => $t->isOnSale());
        $opensLater = $withStock->filter(fn (TicketType $t) => $t->sale_starts_at !== null && $t->sale_starts_at->isFuture());

        [$state, $priceFrom] = match (true) {
            $types->isEmpty() => [self::STATE_NO_TICKETS, null],
            $buyableNow->isNotEmpty() => [self::STATE_ON_SALE, $buyableNow->min('price_minor')],
            $withStock->isEmpty() => [self::STATE_SOLD_OUT, $types->min('price_minor')],
            $opensLater->isNotEmpty() => [self::STATE_OPENS_LATER, $opensLater->min('price_minor')],
            default => [self::STATE_CLOSED, $withStock->min('price_minor')],
        };

        $opensAt = $state === self::STATE_OPENS_LATER
            ? CarbonImmutable::instance($opensLater->min('sale_starts_at'))->setTimezone($tz)
            : null;

        return [
            'code' => $event->public_code,
            'url' => url('/events/'.$event->public_code),
            // Task 28 (OD-035): 'checkout_url' is the guest-checkout address (calendar return links).
            // 'url' is the event's own page — the home card's buy action opens it (P1).
            'checkout_url' => url('/events/'.$event->public_code.'/checkout'),
            'title' => $event->title,
            'venue' => $event->venue,
            'starts' => $starts,
            'ends' => $event->ends_at ? CarbonImmutable::instance($event->ends_at)->setTimezone($tz) : null,
            'state' => $state,
            // Brief L HP-16: amber "Few left" instead of green "Tickets available" when the
            // buyable stock is low. Only the flag leaves here, never an exact public count.
            'few_left' => $state === self::STATE_ON_SALE && Display::fewLeft(
                (int) $buyableNow->sum(fn (TicketType $t) => $t->available()),
                (int) $buyableNow->sum('total_quantity'),
            ),
            'opens_at' => $opensAt,
            'price_from' => $priceFrom === null ? null : (int) $priceFrom,
            'sample' => false,
            // OD-046: discovery category and the event's own homepage artwork (public URLs; null = no upload).
            'category' => $event->category,
            'artwork' => array_combine(ArtworkStore::SLOTS, array_map(
                fn (string $slot) => ArtworkStore::url($event->public_code, $slot, $event->{ArtworkStore::column($slot)}),
                ArtworkStore::SLOTS,
            )),
        ];
    }
}
