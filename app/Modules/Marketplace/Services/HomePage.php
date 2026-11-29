<?php

namespace App\Modules\Marketplace\Services;

use App\Modules\Marketplace\Support\Bangla;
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
    private const WEEK_HEAD = ['শনি', 'রবি', 'সোম', 'মঙ্গল', 'বুধ', 'বৃহঃ', 'শুক্র'];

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
            'hero_count' => $inTwoWeeks > 0
                ? 'সামনের ১৪ দিনে '.Bangla::count($inTwoWeeks).' ইভেন্ট'
                : ($tickets === [] ? null : 'সামনে '.Bangla::count(count($tickets)).' ইভেন্ট'),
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

        [$stateLabel, $stateClass] = match ($card['state']) {
            HomeEventCards::STATE_ON_SALE => ['টিকিট পাওয়া যাচ্ছে', 'on-sale'],
            HomeEventCards::STATE_SOLD_OUT => ['সব টিকিট শেষ', 'sold-out'],
            HomeEventCards::STATE_OPENS_LATER => ['বিক্রি শুরু '.Bangla::dayMonth($card['opens_at']), 'later'],
            HomeEventCards::STATE_CLOSED => ['বিক্রি বন্ধ', 'closed'],
            default => ['টিকিট শীঘ্রই', 'closed'],
        };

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
            'weekday' => Bangla::weekday($starts),
            'weekday_short' => Bangla::weekday($starts, true),
            'day' => Bangla::digits($starts->day),
            'month' => Bangla::month($starts),
            'date_text' => Bangla::dayMonth($starts).', '.Bangla::weekday($starts),
            'time_text' => Bangla::time($starts),
            'price_text' => match (true) {
                $price === null => null,
                $price === 0 => 'ফ্রি টিকিট',
                default => 'শুরু '.Bangla::taka($price).' থেকে',
            },
            'state' => $card['state'],
            'state_label' => $stateLabel,
            'state_class' => $stateClass,
            'buyable' => $card['state'] === HomeEventCards::STATE_ON_SALE,
            // OD-046 (redesigned home page). The keys above are unchanged for the ?preview=demo view and /events.
            // Wording (badges, buttons) is NOT decided here: the view picks its admin-editable texts by 'state'.
            'code' => $sample ? null : ($card['code'] ?? null),
            'category' => $card['category'] ?? null,
            'artwork' => ($card['artwork'] ?? []) + ['header' => null, 'footer' => null, 'promo' => null],
            'badge_day' => Bangla::digits($starts->day),
            'badge_month' => Bangla::monthShort($starts),
            'date_long' => Bangla::dayMonth($starts).' '.Bangla::digits($starts->year),
            'is_free' => $price === 0,
            'price_amount' => $price === null || $price === 0 ? null : Bangla::taka($price),
            'opens_date' => $card['state'] === HomeEventCards::STATE_OPENS_LATER && isset($card['opens_at']) ? Bangla::dayMonth($card['opens_at']) : null,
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
                    'day' => Bangla::digits($d),
                    'count' => $n,
                    'count_label' => $n > 0 ? Bangla::count($n) : '',
                    'label' => Bangla::dayMonth($day).', '.Bangla::weekday($day).($n > 0 ? ': '.Bangla::count($n).' ইভেন্ট' : ''),
                    'is_today' => $key === $today->format('Y-m-d'),
                    'is_past' => $key < $today->format('Y-m-d'),
                ];
            }
            $months[] = ['key' => $m->format('Y-m'), 'label' => Bangla::monthYear($m), 'cells' => $cells,
                'total' => array_sum(array_map(fn ($c) => $c['count'] ?? 0, array_filter($cells)))];
        }

        $panels = [];
        foreach ($dayKeys as $i => $key) {
            $day = CarbonImmutable::parse($key, self::DISPLAY_TZ);
            $panels[] = [
                'key' => $key,
                'label' => Bangla::dayMonth($day).', '.Bangla::weekday($day),
                'count_label' => Bangla::count(count($byDay[$key])).' ইভেন্ট',
                'events' => $byDay[$key],
                'next' => array_map(function ($k) use ($byDay) {
                    $d = CarbonImmutable::parse($k, self::DISPLAY_TZ);

                    return ['key' => $k, 'label' => Bangla::dayMonth($d).', '.Bangla::weekday($d, true), 'count_label' => Bangla::count(count($byDay[$k])).' ইভেন্ট'];
                }, array_slice($dayKeys, $i + 1, 4)),
            ];
        }

        $selected = $dayKeys[0] ?? $today->format('Y-m-d');

        return [
            'week_head' => self::WEEK_HEAD,
            'months' => $months,
            'panels' => $panels,
            'selected' => $selected,
            'selected_month' => substr($selected, 0, 7),
        ];
    }
}
