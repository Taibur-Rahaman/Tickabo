<?php

namespace App\Modules\Marketplace\Services;

use App\Modules\Marketplace\Support\Display;
use App\Modules\Marketplace\Support\CalendarLinks;
use Carbon\CarbonImmutable;

/** Shapes home-page cards for the view: featured row, event grid, calendar, display strings. No queries. */
final class HomePage
{
    /** "Today", the hero count and the calendar follow Bangladesh time, the default event timezone (OD-023 open). */
    public const DISPLAY_TZ = 'Asia/Dhaka';

    /**
     * v3 (21st.dev look): no separate featured row any more (the Lightswind 3D gallery is left out), so no event is
     * shown, or labelled "Sample", twice. Kept as a constant because tests compute expected labels from it.
     */
    public const FEATURED = 0;

    public const CALENDAR_MAX_MONTHS = 6;

    /** Bangladesh week starts on Saturday. Carbon dayOfWeek: 0 = Sunday … 6 = Saturday. */
    private const WEEK_HEAD_BN = ['শনি', 'রবি', 'সোম', 'মঙ্গল', 'বুধ', 'বৃহঃ', 'শুক্র'];

    private const WEEK_HEAD_EN = ['Sat', 'Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri'];

    /**
     * @param  list<array<string, mixed>>  $cards  from HomeEventCards::fromListing or DemoEvents::cards, soonest first
     * @param  bool  $demo  sample cards: no purchase links; calendar files come from the demo preview itself
     * @param  bool  $alwaysCalendar  OD-046 home page: render this month's calendar even when there are no events
     */
    public static function build(array $cards, bool $hasMore, bool $demo = false, ?CarbonImmutable $now = null, bool $alwaysCalendar = false): array
    {
        $now ??= CarbonImmutable::now(self::DISPLAY_TZ);
        $today = $now->setTimezone(self::DISPLAY_TZ)->startOfDay();

        $tickets = [];
        foreach (array_values($cards) as $i => $card) {
            $tickets[] = self::present($card, $i, $demo);
        }

        $inTwoWeeks = count(array_filter($tickets, fn ($t) => $t['day_key'] < $today->addDays(14)->format('Y-m-d')));

        return [
            'tickets' => $tickets,
            'tickets_total' => count($tickets),
            'featured' => array_slice($tickets, 0, self::FEATURED),
            // Phase 4 language: the hero count is prose, so it follows the locale like the rest.
            'hero_count' => $inTwoWeeks > 0
                ? (app()->getLocale() === 'bn'
                    ? 'সামনের ১৪ দিনে '.Display::count($inTwoWeeks).' ইভেন্ট'
                    : Display::count($inTwoWeeks).' events in the next 14 days')
                : ($tickets === [] ? null : (app()->getLocale() === 'bn'
                    ? 'সামনে '.Display::count(count($tickets)).' ইভেন্ট'
                    : Display::count(count($tickets)).' events coming up')),
            'calendar' => self::calendar($tickets, $today, $alwaysCalendar),
            // Hero pill: true only when at least one listed event can be bought right now.
            'on_sale_now' => in_array(HomeEventCards::STATE_ON_SALE, array_column($tickets, 'state'), true),
            'has_more' => $hasMore,
        ];
    }

    /**
     * OD-046: display rows for cards that are not the page's main list (the featured slider, a filtered grid),
     * without building a calendar for them.
     *
     * @param  list<array<string, mixed>>  $cards
     * @return list<array<string, mixed>>
     */
    public static function cards(array $cards): array
    {
        $out = [];
        foreach (array_values($cards) as $i => $card) {
            $out[] = self::present($card, $i, false);
        }

        return $out;
    }

    private static function present(array $card, int $index, bool $demo): array
    {
        /** @var CarbonImmutable $starts */
        $starts = $card['starts'];
        $ends = $card['ends'] ?? null;
        $price = $card['price_from'];
        $sample = (bool) $card['sample'];

        // Phase 4 language: the state labels are prose, so they follow the locale. The production
        // home page picks its badges from the admin-editable texts instead; these labels serve the
        // demo view and /events, which both force the Bengali locale until they are translated.
        $fewLeft = $card['state'] === HomeEventCards::STATE_ON_SALE && ! empty($card['few_left']);
        [$stateLabel, $stateClass] = $fewLeft
            ? [__('public.few_left'), 'few-left']
            : (app()->getLocale() === 'bn' ? match ($card['state']) {
            HomeEventCards::STATE_ON_SALE => ['টিকিট পাওয়া যাচ্ছে', 'on-sale'],
            HomeEventCards::STATE_SOLD_OUT => ['সব টিকিট শেষ', 'sold-out'],
            HomeEventCards::STATE_OPENS_LATER => ['বিক্রি শুরু '.Display::dayMonth($card['opens_at']), 'later'],
            HomeEventCards::STATE_CLOSED => ['বিক্রি বন্ধ', 'closed'],
            default => ['টিকিট শীঘ্রই', 'closed'],
        } : match ($card['state']) {
            HomeEventCards::STATE_ON_SALE => ['Tickets available', 'on-sale'],
            HomeEventCards::STATE_SOLD_OUT => ['Sold out', 'sold-out'],
            HomeEventCards::STATE_OPENS_LATER => ['Sale starts '.Display::dayMonth($card['opens_at']), 'later'],
            HomeEventCards::STATE_CLOSED => ['Sale closed', 'closed'],
            default => ['Tickets coming soon', 'closed'],
        });

        // The link a buyer comes back to from their calendar. Samples point back at the preview itself.
        // Real events point at guest checkout (Task 28 route): a calendar return goes straight to purchase.
        $purchaseUrl = $sample ? url('/?preview=demo') : ($card['checkout_url'] ?? $card['url']);
        $calendarTitle = ($sample ? 'নমুনা (Sample): ' : '').$card['title'];

        return [
            'index' => $index,
            'id' => 'ev-'.($card['code'] ?? 'sample-'.$index),
            'sample' => $sample,
            'url' => $sample ? null : $card['url'],
            'buy_url' => $sample ? null : $card['url'], // P1: "টিকিট কিনুন" opens the event page; the page's own buy button opens guest checkout
            'title' => $card['title'],
            'venue' => $card['venue'],
            'poster' => 'p'.(abs(crc32((string) $card['title'])) % 6),
            'day_key' => $starts->format('Y-m-d'),
            'datetime' => $starts->toIso8601String(),
            'weekday' => Display::weekday($starts),
            'weekday_short' => Display::weekday($starts, true),
            'day' => Display::digits($starts->day),
            'month' => Display::month($starts),
            'date_text' => Display::dayMonth($starts).', '.Display::weekday($starts),
            'time_text' => Display::time($starts),
            'price_text' => match (true) {
                $price === null => null,
                $price === 0 => app()->getLocale() === 'bn' ? 'ফ্রি টিকিট' : 'Free ticket',
                default => app()->getLocale() === 'bn' ? 'শুরু '.Display::taka($price).' থেকে' : 'From '.Display::taka($price),
            },
            'state' => $card['state'],
            'few_left' => $fewLeft,
            'state_label' => $stateLabel,
            'state_class' => $stateClass,
            'buyable' => $card['state'] === HomeEventCards::STATE_ON_SALE,
            // OD-046 (redesigned home page). The keys above are unchanged for the ?preview=demo view and /events.
            // Wording (badges, buttons) is NOT decided here: the view picks its admin-editable texts by 'state'.
            'code' => $sample ? null : ($card['code'] ?? null),
            'category' => $card['category'] ?? null,
            'artwork' => ($card['artwork'] ?? []) + ['header' => null, 'footer' => null, 'promo' => null],
            'badge_day' => Display::digits($starts->day),
            'badge_month' => Display::monthShort($starts),
            'date_long' => Display::dayMonth($starts).' '.Display::digits($starts->year),
            'is_free' => $price === 0,
            'price_amount' => $price === null || $price === 0 ? null : Display::taka($price),
            'opens_date' => $card['state'] === HomeEventCards::STATE_OPENS_LATER && isset($card['opens_at']) ? Display::dayMonth($card['opens_at']) : null,
            'gcal_url' => CalendarLinks::google($calendarTitle, $card['venue'], $starts, $ends, $purchaseUrl),
            'ics_url' => $demo ? '/?preview=demo&ics='.$index : ($sample ? null : url('/events/'.$card['code'].'/calendar.ics')),
        ];
    }

    /**
     * Month grids from this month to the last listed event's month (at most CALENDAR_MAX_MONTHS), plus day panels.
     * With no events: null, unless $always (OD-046 home page), which then gets this month with no day panels.
     */
    private static function calendar(array $tickets, CarbonImmutable $today, bool $always = false): ?array
    {
        if ($tickets === [] && ! $always) {
            return null;
        }

        $byDay = [];
        foreach ($tickets as $t) {
            $byDay[$t['day_key']][] = $t;
        }
        ksort($byDay);
        $dayKeys = array_keys($byDay);

        $first = $today->setDate($today->year, $today->month, 1);
        $last = $dayKeys === [] ? $today : CarbonImmutable::parse(end($dayKeys), self::DISPLAY_TZ);
        // Brief G item 29 (§N9): with every listed event in this month the calendar rendered a
        // single month, so both step buttons were disabled and no other month could be browsed.
        // Always span at least this month and the next, so Next is usable; the six-month cap
        // still applies.
        $nextMonthEnd = $today->addMonths(1)->endOfMonth();
        if ($last->lessThan($nextMonthEnd)) {
            $last = $nextMonthEnd;
        }
        $months = [];
        for ($m = $first; count($months) < self::CALENDAR_MAX_MONTHS && $m->format('Y-m') <= $last->format('Y-m'); $m = $m->addMonths(1)) {
            $lead = ($m->dayOfWeek + 1) % 7; // Saturday-first grid
            $cells = array_fill(0, $lead, null);
            $daysInMonth = (int) $m->format('t');
            for ($d = 1; $d <= $daysInMonth; $d++) {
                $day = $m->setDate($m->year, $m->month, $d);
                $key = $day->format('Y-m-d');
                $n = isset($byDay[$key]) ? count($byDay[$key]) : 0;
                $cells[] = [
                    'key' => $key,
                    'day' => Display::digits($d),
                    'count' => $n,
                    'count_label' => $n > 0 ? Display::count($n) : '',
                    'label' => Display::dayMonth($day).', '.Display::weekday($day).($n > 0 ? ': '.Display::countEvents($n) : ''),
                    'is_today' => $key === $today->format('Y-m-d'),
                    'is_past' => $key < $today->format('Y-m-d'),
                ];
            }
            $months[] = ['key' => $m->format('Y-m'), 'label' => Display::monthYear($m), 'cells' => $cells,
                'total' => array_sum(array_map(fn ($c) => $c['count'] ?? 0, array_filter($cells)))];
        }

        $panels = [];
        foreach ($dayKeys as $i => $key) {
            $day = CarbonImmutable::parse($key, self::DISPLAY_TZ);
            $panels[] = [
                'key' => $key,
                'label' => Display::dayMonth($day).', '.Display::weekday($day),
                'count_label' => Display::countEvents(count($byDay[$key])),
                'events' => $byDay[$key],
                'next' => array_map(function ($k) use ($byDay) {
                    $d = CarbonImmutable::parse($k, self::DISPLAY_TZ);

                    return ['key' => $k, 'label' => Display::dayMonth($d).', '.Display::weekday($d, true), 'count_label' => Display::countEvents(count($byDay[$k]))];
                }, array_slice($dayKeys, $i + 1, 4)),
            ];
        }

        $selected = $dayKeys[0] ?? $today->format('Y-m-d');

        return [
            'week_head' => app()->getLocale() === 'bn' ? self::WEEK_HEAD_BN : self::WEEK_HEAD_EN,
            'months' => $months,
            'panels' => $panels,
            'selected' => $selected,
            'selected_month' => substr($selected, 0, 7),
        ];
    }
}
