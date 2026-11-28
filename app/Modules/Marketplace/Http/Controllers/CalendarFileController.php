<?php

namespace App\Modules\Marketplace\Http\Controllers;

use App\Modules\Events\Models\Event;
use App\Modules\Marketplace\Support\CalendarLinks;
use App\Support\PublicCode;
use Carbon\CarbonImmutable;
use Illuminate\Http\Response;

/**
 * Task 22: GET /events/{code}/calendar.ics — "Add to Apple Calendar" (any .ics calendar) for a PUBLISHED event
 * that has not started yet. The file carries the ticket purchase link. Same visibility rule as the public listing:
 * anything else is 404.
 */
final class CalendarFileController
{
    public function __invoke(string $code): Response
    {
        abort_unless(PublicCode::isValid('EV', 6, $code), 404);
        $event = Event::query()
            ->where('public_code', $code)
            ->where('status', Event::STATUS_PUBLISHED)
            ->where('starts_at', '>=', now())
            ->firstOrFail();

        $tz = $event->timezone ?: 'Asia/Dhaka';
        $body = CalendarLinks::ics(
            $event->public_code.'@'.(parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'tickabo'),
            $event->title,
            $event->venue,
            CarbonImmutable::instance($event->starts_at)->setTimezone($tz),
            $event->ends_at ? CarbonImmutable::instance($event->ends_at)->setTimezone($tz) : null,
            // Calendar repoint (Task 28 merged): the .ics purchase link is guest checkout, not the
            // /events/{code} page, which does not exist yet.
            url('/events/'.$event->public_code.'/checkout'),
        );

        return self::download($body, 'tickabo-'.$event->public_code.'.ics');
    }

    public static function download(string $body, string $filename): Response
    {
        return response($body, 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store',
        ]);
    }
}
