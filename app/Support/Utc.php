<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * All timestamps are stored in UTC. Clients may send any ISO-8601 offset ("2027-01-10T19:00:00+06:00");
 * it is converted here, because Eloquent would otherwise store the wall-clock part as if it were UTC.
 * The event's timezone column is display-only (OD-023).
 */
final class Utc
{
    public static function parse(?string $value): ?Carbon
    {
        return $value === null || $value === '' ? null : Carbon::parse($value)->utc();
    }
}
