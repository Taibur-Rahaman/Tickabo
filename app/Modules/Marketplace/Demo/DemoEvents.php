<?php

namespace App\Modules\Marketplace\Demo;

use App\Modules\Marketplace\Services\HomeEventCards;
use Carbon\CarbonImmutable;

/**
 * Test-style sample events (no invented headliners), in the style of the repo's "Tickabo Test Concert" data for the design review (Task 22). They exist only in this file:
 * - /?preview=demo renders them straight from here (no database), every ticket labelled "Sample";
 * - MarketplaceDemoSeeder can write them into a LOCAL database to exercise the real path.
 * Nothing on the production path (/ without the preview flag) ever reads this class.
 */
final class DemoEvents
{
    public const LABEL = 'নমুনা (Sample)';

    /**
     * Dates are offsets from today in Bangladesh time, so the sample always looks current.
     * Prices are minor units (paisa). 'sold_out' and 'opens_in_days' describe the ticket type's state.
     *
     * @return list<array<string, mixed>>
     */
    public static function definitions(): array
    {
        return [
            ['title' => 'Tickabo Test Concert', 'venue' => 'Dhanmondi, Dhaka', 'in_days' => 2, 'at' => '18:30', 'hours' => 3,
                'types' => [['name' => 'General', 'price_minor' => 80000], ['name' => 'Front row', 'price_minor' => 150000]]],
            ['title' => 'Tickabo Test Concert: Late Show', 'venue' => 'Banani, Dhaka', 'in_days' => 2, 'at' => '21:00', 'hours' => 3,
                'types' => [['name' => 'Entry', 'price_minor' => 120000]]],
            ['title' => 'Tickabo টেস্ট মিটআপ', 'venue' => 'আগ্রাবাদ, চট্টগ্রাম', 'in_days' => 5, 'at' => '15:00', 'hours' => 3,
                'types' => [['name' => 'রেজিস্ট্রেশন', 'price_minor' => 0]]],
            ['title' => 'Tickabo টেস্ট কর্মশালা', 'venue' => 'মিরপুর, ঢাকা', 'in_days' => 9, 'at' => '10:00', 'hours' => 5,
                'types' => [['name' => 'অংশগ্রহণ', 'price_minor' => 50000, 'opens_in_days' => 3]]],
            ['title' => 'Tickabo Test Run 10K', 'venue' => 'Sylhet', 'in_days' => 12, 'at' => '06:30', 'hours' => 4,
                'types' => [['name' => 'Runner', 'price_minor' => 65000, 'sold_out' => true]]],
            ['title' => 'Tickabo টেস্ট স্ট্যান্ড-আপ', 'venue' => 'বেইলি রোড, ঢাকা', 'in_days' => 12, 'at' => '19:30', 'hours' => 2,
                'types' => [['name' => 'সাধারণ', 'price_minor' => 50000]]],
            ['title' => 'Tickabo টেস্ট পিঠা উৎসব', 'venue' => 'রাজশাহী', 'in_days' => 27, 'at' => '16:00', 'hours' => 6,
                'types' => [['name' => 'প্রবেশ', 'price_minor' => 10000]]],
            ['title' => 'Tickabo Test Conference', 'venue' => 'Gulshan, Dhaka', 'in_days' => 38, 'at' => '09:30', 'hours' => 8,
                'types' => [['name' => 'Pass', 'price_minor' => 250000], ['name' => 'Student', 'price_minor' => 100000]]],
        ];
    }

    public static function startsAt(array $definition, ?CarbonImmutable $now = null): CarbonImmutable
    {
        $now ??= CarbonImmutable::now('Asia/Dhaka');
        [$h, $m] = array_map('intval', explode(':', $definition['at']));

        return $now->setTimezone('Asia/Dhaka')->startOfDay()->addDays($definition['in_days'])->setTime($h, $m);
    }

    /** Ready-made home-page cards (same shape as HomeEventCards::fromListing), marked as samples. */
    public static function cards(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('Asia/Dhaka');

        return array_map(function (array $d) use ($now) {
            $types = $d['types'];
            $open = array_filter($types, fn ($t) => empty($t['sold_out']) && empty($t['opens_in_days']));
            $later = array_filter($types, fn ($t) => empty($t['sold_out']) && ! empty($t['opens_in_days']));
            $prices = fn (array $ts) => min(array_column($ts, 'price_minor'));

            [$state, $price, $opensAt] = match (true) {
                $open !== [] => [HomeEventCards::STATE_ON_SALE, $prices($open), null],
                $later !== [] => [HomeEventCards::STATE_OPENS_LATER, $prices($later),
                    $now->setTimezone('Asia/Dhaka')->startOfDay()->addDays(min(array_column($later, 'opens_in_days')))->setTime(10, 0)],
                default => [HomeEventCards::STATE_SOLD_OUT, $prices($types), null],
            };

            return [
                'code' => null,
                'url' => null,
                'title' => $d['title'],
                'venue' => $d['venue'],
                'starts' => self::startsAt($d, $now),
                'ends' => self::startsAt($d, $now)->addHours($d['hours']),
                'state' => $state,
                'opens_at' => $opensAt,
                'price_from' => $price,
                'sample' => true,
            ];
        }, self::definitions());
    }
}
