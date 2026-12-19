<?php

namespace App\Modules\Marketplace\Services;

use App\Modules\Events\Models\Event;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Marketplace\Artwork\ArtworkStore;
use App\Modules\Marketplace\Services\HomepageContent;
use App\Modules\Marketplace\Support\Display;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * P1: shapes one published event for the public event page (GET /events/{public_code}). No queries
 * of its own: the controller eager-loads the organizer, so the organizer name below costs no extra query.
 *
 * The page shows title, date/time in the event's own timezone (OD-023: stored UTC, displayed in event tz), venue,
 * ticket types with prices, and one buy button. Brief H, H-F1: it also shows the event description (when one is
 * stored — the column did not exist before this fix, so no event could carry one) and the organizer's name
 * (the organizers table stores name + status only, so the name is the whole organizer info available).
 *
 * State rules are the home card's (HomeEventCards), not new ones: a type has stock when available() > 0 and can be
 * bought when it also isOnSale(); the event is buyable only in STATE_ON_SALE. One state is added on top, because the
 * home page never lists a started event and this page still renders it: STATE_ENDED once starts_at has passed.
 */
final class EventPage
{
    public const STATE_ENDED = 'ended';

    /** @param  Collection<int, TicketType>  $types  on_sale types of the event, cheapest first (the public API's rows) */
    public static function build(Event $event, Collection $types, ?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());
        $tz = $event->timezone ?: 'Asia/Dhaka';
        $starts = CarbonImmutable::instance($event->starts_at)->setTimezone($tz);
        $ends = $event->ends_at ? CarbonImmutable::instance($event->ends_at)->setTimezone($tz) : null;
        $ended = $starts->lt($now);

        $rows = $types->map(fn (TicketType $t) => self::type($t, $tz, $ended))->values();
        $state = $ended ? self::STATE_ENDED : self::state($rows);
        $opensAt = $state === HomeEventCards::STATE_OPENS_LATER
            ? $rows->where('state', HomeEventCards::STATE_OPENS_LATER)->min('opens_at')
            : null;

        // Brief F point 23: the event's own state still comes from every category (so the
        // page can still say when sales open), but the category rows a buyer sees are only
        // the live ones and the genuinely sold-out ones. A category whose sale has not
        // started, or has closed, stays hidden. An ended event keeps all its rows, as before.
        $visible = $ended
            ? $rows
            : $rows->filter(fn (array $r) => in_array($r['state'], [HomeEventCards::STATE_ON_SALE, HomeEventCards::STATE_SOLD_OUT], true))->values();

        // A started event with a known end still ahead is running, not over; say so instead of "ended".
        $running = $ended && $ends !== null && $ends->gt($now);

        // Brief L EV-05/HP-16: low buyable stock reads "Few left", not green availability.
        $fewLeft = $state === HomeEventCards::STATE_ON_SALE && Display::fewLeft(
            (int) $rows->where('state', HomeEventCards::STATE_ON_SALE)->sum('remaining'),
            (int) $rows->where('state', HomeEventCards::STATE_ON_SALE)->sum('total'),
        );
        [$stateLabel, $stateClass, $note] = match ($state) {
            self::STATE_ENDED => [$running ? __('public.state_started') : __('public.state_ended'), 'ended', __('public.note_ended')],
            HomeEventCards::STATE_ON_SALE => $fewLeft ? [__('public.few_left'), 'few-left', null] : [__('public.state_on_sale'), 'on-sale', null],
            HomeEventCards::STATE_SOLD_OUT => [__('public.state_sold_out'), 'sold-out', __('public.note_sold_out')],
            HomeEventCards::STATE_OPENS_LATER => [__('public.state_opens', ['date' => Display::dayMonth($opensAt)]), 'later',
                __('public.note_opens', ['date' => Display::dayMonth($opensAt), 'time' => Display::time($opensAt)])],
            HomeEventCards::STATE_CLOSED => [__('public.state_closed'), 'closed', __('public.note_closed')],
            default => [__('public.state_soon'), 'closed', __('public.note_soon')],
        };

        return [
            'code' => $event->public_code,
            'title' => $event->title,
            'venue' => $event->venue,
            // Brief H, H-F1: the stored description, or null when none is stored (blank counts as
            // none). The blade renders the section only when this is non-null — no invented copy.
            'description' => ($description = trim((string) $event->description)) !== '' ? $description : null,
            // Brief H, H-F1: the real organizer record's name. Null when the relation is missing
            // (cannot happen for a stored event: organizer_id is a required foreign key).
            'organizer_name' => $event->organizer?->name,
            // Brief F point 22(a): the hero is an IMAGE, not the purple colour — the event's
            // own header artwork when the organizer or an admin uploaded one, else the site's
            // header picture, else null (the blade renders a neutral placeholder tile).
            'hero_image' => self::heroImage($event),
            'datetime' => $starts->toIso8601String(),
            'date_text' => self::date($starts),
            'time_text' => Display::time($starts),
            'ends_text' => $ends === null || $ends->lte($starts) ? null : __('public.until', ['when' => $ends->isSameDay($starts)
                ? Display::time($ends)
                : self::date($ends).', '.Display::time($ends)]),
            'tz_label' => self::timezoneLabel($starts),
            'state' => $state,
            'state_label' => $stateLabel,
            'state_class' => $stateClass,
            'note' => $note,
            'types' => $visible->map(fn (array $r) => array_diff_key($r, ['opens_at' => null, 'total' => null]))->all(),
            'buyable' => $state === HomeEventCards::STATE_ON_SALE,
            // The checkout page is Task 28's (GET /events/{public_code}/checkout). This page only links to it.
            'checkout_url' => url('/events/'.$event->public_code.'/checkout'),
        ];
    }

    /** One ticket-type row. A badge appears only when the type cannot be bought right now; none once the event has started. */
    private static function type(TicketType $t, string $tz, bool $ended): array
    {
        $hasStock = $t->available() > 0;
        $opensAt = $t->sale_starts_at !== null && $t->sale_starts_at->isFuture()
            ? CarbonImmutable::instance($t->sale_starts_at)->setTimezone($tz)
            : null;

        $state = match (true) {
            // Genuinely sold out only: no stock AND the window is open. A category with no
            // stock whose sale has not started yet is "opens later", not sold out (point 23).
            ! $hasStock && $t->isOnSale() => HomeEventCards::STATE_SOLD_OUT,
            $t->isOnSale() => HomeEventCards::STATE_ON_SALE,
            $opensAt !== null => HomeEventCards::STATE_OPENS_LATER,
            default => HomeEventCards::STATE_CLOSED,
        };

        [$badge, $badgeClass] = match (true) {
            $ended, $state === HomeEventCards::STATE_ON_SALE => [null, null],
            $state === HomeEventCards::STATE_SOLD_OUT => [__('public.state_sold_out_short'), 'sold-out'],
            $state === HomeEventCards::STATE_OPENS_LATER => [__('public.state_opens', ['date' => Display::dayMonth($opensAt)]), 'later'],
            default => [__('public.state_closed'), 'closed'],
        };

        return [
            'name' => $t->name,
            'price_text' => $t->price_minor === 0 ? __('public.free') : Display::taka($t->price_minor),
            'state' => $state,
            'opens_at' => $state === HomeEventCards::STATE_OPENS_LATER ? $opensAt : null,
            'badge' => $badge,
            'badge_class' => $badgeClass,
            'muted' => ! $ended && $state !== HomeEventCards::STATE_ON_SALE,
            // Brief L EV-05: no exact sold count is public. Remaining is shown only when low.
            'remaining' => $t->available(),
            'total' => (int) $t->total_quantity,
            'few_left' => $state === HomeEventCards::STATE_ON_SALE && Display::fewLeft($t->available(), (int) $t->total_quantity),
        ];
    }

    /** The event's own header artwork, else the site's header picture, else null. */
    private static function heroImage(Event $event): ?string
    {
        if ($event->artwork_header_path) {
            return ArtworkStore::url($event->public_code, 'header', $event->artwork_header_path);
        }

        return HomepageContent::siteArtworkUrl('header');
    }

    /**
     * The event's state before it starts, from its type rows: the same order of precedence as HomeEventCards::card,
     * so this page and the home card can never disagree about whether an event can be bought.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     */
    private static function state(Collection $rows): string
    {
        $states = $rows->pluck('state');

        return match (true) {
            $rows->isEmpty() => HomeEventCards::STATE_NO_TICKETS,
            $states->contains(HomeEventCards::STATE_ON_SALE) => HomeEventCards::STATE_ON_SALE,
            $states->every(fn (string $s) => $s === HomeEventCards::STATE_SOLD_OUT) => HomeEventCards::STATE_SOLD_OUT,
            $states->contains(HomeEventCards::STATE_OPENS_LATER) => HomeEventCards::STATE_OPENS_LATER,
            default => HomeEventCards::STATE_CLOSED,
        };
    }

    /** "১২ ডিসেম্বর ২০২৬, শনিবার". The year is shown because this page also renders past events. */
    private static function date(CarbonInterface $date): string
    {
        return Display::dayMonth($date).' '.Display::digits($date->year).', '.Display::weekday($date);
    }

    /** Names the timezone the times are shown in: "বাংলাদেশ সময় (GMT+6)", or the zone itself, e.g. "Asia/Kolkata (GMT+5:30)". */
    private static function timezoneLabel(CarbonInterface $at): string
    {
        $zone = $at->getTimezone()->getName();
        $minutes = (int) round($at->getOffset() / 60);
        $offset = ($minutes < 0 ? '-' : '+').intdiv(abs($minutes), 60).(abs($minutes) % 60 ? ':'.str_pad((string) (abs($minutes) % 60), 2, '0', STR_PAD_LEFT) : '');

        return ($zone === 'Asia/Dhaka' ? __('public.tz_dhaka') : str_replace('_', ' ', $zone)).' (GMT'.$offset.')';
    }
}
