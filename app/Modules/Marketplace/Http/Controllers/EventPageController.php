<?php

namespace App\Modules\Marketplace\Http\Controllers;

use App\Modules\Events\Models\Event;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Marketplace\Services\EventPage;
use App\Support\PublicCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * P1: the public event page at GET /events/{public_code}, the page the home card's "টিকিট কিনুন" links to.
 *
 * Server-rendered and cookie-free like the home page. It reads what the public API already exposes and nothing more:
 * the event lookup is PublicEventController::show's (PUBLISHED only; anything else is 404) and the ticket types are
 * PublicEventController::ticketTypes' (active types, cheapest first). Prices and availability are read fresh on every
 * request (OD-028: nothing cached may claim a ticket is available).
 *
 * A started event still renders, in an "ended" state with no buy button. The buy button links to the checkout page
 * (Task 28, GET /events/{public_code}/checkout); nothing about checkout is built here.
 */
final class EventPageController
{
    public function __invoke(string $publicCode): Response
    {
        abort_unless(PublicCode::isValid('EV', 6, $publicCode), 404);
        $event = Event::query()->with('organizer')->where('public_code', $publicCode)->where('status', Event::STATUS_PUBLISHED)->firstOrFail();

        $types = TicketType::query()->where('event_id', $event->id)
            ->where('status', TicketType::STATUS_ON_SALE)->orderBy('price_minor')->orderBy('id')->get();

        return response()->view('marketplace.event', EventPage::build($event, $types) + [
            // Task 25/28 layout compat: the layout reads $home (nav anchors), $homeUrl (brand link)
            // and $q (nav search) on every page; the skip target comes from the blade's skip-href section.
            'home' => '/',
            'homeUrl' => '/',
            'q' => '',
            'assetVersion' => self::assetVersion(),
        ]);
    }

    /** Cache-busting stamp for site.css / site.js, the same value the home page uses. */
    private static function assetVersion(): string
    {
        $mtimes = array_map(fn ($f) => is_file($p = public_path('marketplace-assets/'.$f)) ? filemtime($p) : 0, ['site.css', 'site.js']);

        return (string) max($mtimes);
    }
}
