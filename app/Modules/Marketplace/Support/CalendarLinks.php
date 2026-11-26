<?php

namespace App\Modules\Marketplace\Support;

use Carbon\CarbonInterface;
use DateTimeZone;

/**
 * "Add to calendar" for buyers (owner spec, 2026-11-26): the event goes into the buyer's own Google or Apple
 * calendar WITH the ticket purchase link, so they can come back and buy.
 *  - Google: a TEMPLATE link on config('tickabo.marketplace.google_calendar_url') (opens Google Calendar pre-filled).
 *  - Apple (and Outlook, any calendar app): an RFC 5545 .ics file; the purchase link goes in URL and DESCRIPTION.
 */
final class CalendarLinks
{
    /** Events without an end time are entered as two hours long. */
    public const DEFAULT_HOURS = 2;

    public static function google(string $title, ?string $venue, CarbonInterface $starts, ?CarbonInterface $ends, string $purchaseUrl): string
    {
        $ends ??= $starts->copy()->addHours(self::DEFAULT_HOURS);

        return rtrim((string) config('tickabo.marketplace.google_calendar_url'), '?').'?'.http_build_query([
            'action' => 'TEMPLATE',
            'text' => $title,
            'dates' => self::utc($starts).'/'.self::utc($ends),
            'details' => self::details($purchaseUrl),
            'location' => (string) $venue,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public static function ics(string $uid, string $title, ?string $venue, CarbonInterface $starts, ?CarbonInterface $ends, string $purchaseUrl): string
    {
        $ends ??= $starts->copy()->addHours(self::DEFAULT_HOURS);
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Tickabo//Marketplace//BN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'BEGIN:VEVENT',
            'UID:'.self::escape($uid),
            'DTSTAMP:'.self::utc(now()),
            'DTSTART:'.self::utc($starts),
            'DTEND:'.self::utc($ends),
            'SUMMARY:'.self::escape($title),
            'LOCATION:'.self::escape((string) $venue),
            'DESCRIPTION:'.self::escape(self::details($purchaseUrl)),
            'URL:'.$purchaseUrl,
            'END:VEVENT',
            'END:VCALENDAR',
        ];

        return implode("\r\n", array_map(self::fold(...), $lines))."\r\n";
    }

    private static function details(string $purchaseUrl): string
    {
        return "টিকিট কিনতে: {$purchaseUrl}\nTickabo";
    }

    private static function utc(CarbonInterface $t): string
    {
        return $t->copy()->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
    }

    private static function escape(string $text): string
    {
        return str_replace(['\\', ';', ',', "\r\n", "\n"], ['\\\\', '\\;', '\\,', '\\n', '\\n'], $text);
    }

    /** RFC 5545 §3.1: lines longer than 75 octets are folded, never inside a UTF-8 character. */
    private static function fold(string $line): string
    {
        $out = '';
        $chunk = '';
        $limit = 75;
        foreach (mb_str_split($line) as $char) {
            if (strlen($chunk) + strlen($char) > $limit) {
                $out .= $chunk."\r\n ";
                $chunk = '';
                $limit = 74; // continuation lines start with one space
            }
            $chunk .= $char;
        }

        return $out.$chunk;
    }
}
