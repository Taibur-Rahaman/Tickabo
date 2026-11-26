<?php

namespace Database\Seeders;

use App\Modules\Events\Models\Event;
use App\Modules\Marketplace\Demo\DemoEvents;
use Database\Seeders\Support\MarketplaceFixtures;
use Illuminate\Database\Seeder;

/**
 * Task 22: writes the marketplace sample events into a LOCAL or staging database, so the real home-page path
 * (/ without ?preview=demo) can be tried with data. Every title starts with "[Sample]".
 *
 *   php artisan db:seed --class=MarketplaceDemoSeeder
 *
 * Refuses to run when APP_ENV=production. It is not called from DatabaseSeeder, so it never runs by accident.
 * The owner's design review does not need it: /?preview=demo shows the same samples without touching the database.
 */
class MarketplaceDemoSeeder extends Seeder
{
    public const TITLE_PREFIX = '[Sample] ';

    public function run(): void
    {
        if (app()->environment('production')) {
            $this->command?->error('MarketplaceDemoSeeder never runs in production. Nothing was written.');

            return;
        }
        if (Event::query()->where('title', 'like', '[Sample]%')->exists()) {
            $this->command?->warn('Sample events already exist. Nothing was written.');

            return;
        }

        $owner = [];
        foreach (DemoEvents::definitions() as $d) {
            $starts = DemoEvents::startsAt($d)->utc();
            $types = array_map(fn (array $t) => $t + (empty($t['opens_in_days']) ? [] : [
                'sale_starts_at' => now()->startOfDay()->addDays($t['opens_in_days'])->addHours(4),
            ]), $d['types']);

            $event = MarketplaceFixtures::event([
                'title' => self::TITLE_PREFIX.$d['title'],
                'venue' => $d['venue'],
                'starts_at' => $starts,
                'ends_at' => $starts->addHours($d['hours']),
            ] + $owner, $types);

            // All samples belong to the first sample's organizer.
            $owner = ['organizer_id' => $event->organizer_id, 'created_by' => $event->created_by];
        }

        $this->command?->info(count(DemoEvents::definitions()).' sample events published (titles start with "[Sample]").');
    }
}
