<?php

namespace App\Modules\Marketplace\Http\Controllers;

use App\Modules\Events\Models\Event;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Marketplace\Support\Bangla;
use App\Modules\Orders\Services\EventGatewaySelection;
use App\Support\PublicCode;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Task 28 (OD-035): the two public guest pages, in the Task 22 design system (design-system/MASTER.md).
 *
 *  GET /events/{code}/checkout  a PUBLISHED event's on-sale ticket types, a quantity picker and the buyer form
 *                               (name / phone / email). The page creates the order through POST /api/guest/orders
 *                               and follows the payment redirect. No account, no sign-in.
 *  GET /tickets/lookup          order code + email form over POST /api/guest/orders/lookup.
 *
 * Both are shells around the public API: prices, stock and totals shown here are re-read and enforced by the
 * API on submit. No session, cookie or CSRF middleware, and nothing personal is rendered server-side.
 */
final class GuestCheckoutPageController
{
    /** Only this origin's own scripts, styles, fonts and API. Neither page carries inline script or style. */
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self'; font-src 'self'; "
        ."connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function __construct(private readonly EventGatewaySelection $gateways) {}

    public function checkout(Request $request, string $code): Response
    {
        abort_unless(PublicCode::isValid('EV', 6, $code), 404);
        // Same visibility rule as GET /api/events/{code}: published events only. Anything else looks like no event.
        $event = Event::query()->where('public_code', $code)->where('status', Event::STATUS_PUBLISHED)->firstOrFail();

        $tz = $event->timezone ?: 'Asia/Dhaka';
        $starts = CarbonImmutable::instance($event->starts_at)->setTimezone($tz);
        $over = $event->isOver();
        $cap = (int) config('tickabo.orders.max_items_per_order');

        // The same rows GET /api/events/{code}/ticket-types exposes: active types, cheapest first.
        // Brief F point 23: a category that is not live stays hidden here too — only a genuinely
        // sold-out one is shown. An event that is over keeps all its rows, as on the event page.
        $types = TicketType::query()->where('event_id', $event->id)->where('status', TicketType::STATUS_ON_SALE)
            ->orderBy('price_minor')->orderBy('id')->get()
            ->map(function (TicketType $t) use ($tz, $over, $cap) {
                $available = $t->available();
                // Genuinely sold out only: no stock AND the window is open. No stock before the
                // window opens is "later", not sold out (point 23).
                $soldOut = $available <= 0 && $t->isOnSale();
                [$state, $label] = match (true) {
                    $over => ['closed', 'বিক্রি বন্ধ'],
                    $soldOut => ['sold-out', 'সব টিকিট শেষ'],
                    $t->isOnSale() => ['on-sale', 'টিকিট পাওয়া যাচ্ছে'],
                    $t->sale_starts_at !== null && $t->sale_starts_at->isFuture() => ['later', 'বিক্রি শুরু '.Bangla::dayMonth(CarbonImmutable::instance($t->sale_starts_at)->setTimezone($tz))],
                    default => ['closed', 'বিক্রি বন্ধ'],
                };

                // Brief F point 22(c): the per-category max IS the category's own max_per_order,
                // capped by what is left and by the platform per-order cap — and the page says
                // which of the three is binding, so the limits are no longer unexplained.
                $max = 0;
                $maxReason = null;
                if ($state === 'on-sale') {
                    $max = max(0, min($t->max_per_order, $available, $cap));
                    $maxReason = match (true) {
                        $available <= $t->max_per_order && $available <= $cap => 'stock',
                        $cap <= $t->max_per_order => 'order',
                        default => 'category',
                    };
                }

                return [
                    'id' => $t->id,
                    'name' => $t->name,
                    'price_minor' => (int) $t->price_minor,
                    'price_text' => $t->is_complimentary ? 'ফ্রি টিকিট' : Bangla::taka((int) $t->price_minor),
                    'state' => $state,
                    'state_label' => $label,
                    'buyable' => $state === 'on-sale',
                    'max' => $max,
                    'max_reason' => $maxReason,
                    'max_per_order' => (int) $t->max_per_order,
                    'sold' => (int) $t->sold_quantity,
                    'remaining' => $available,
                ];
            })->filter(fn (array $t) => $over || in_array($t['state'], ['on-sale', 'sold-out'], true))->values()->all();

        // Task 27 (OD-034): only the gateways this event offers; none offered and no legacy driver = no paid checkout
        // (free types can still be taken). No silent fallback to another gateway.
        $offered = $this->gateways->present($this->gateways->offered($event));
        $canPay = $this->gateways->canTakePayments($event);
        $types = array_map(fn (array $t) => $t + ['pickable' => $t['buyable'] && ($t['price_minor'] === 0 || $canPay)], $types);
        $buyable = array_values(array_filter($types, fn (array $t) => $t['buyable']));
        $pickable = array_values(array_filter($types, fn (array $t) => $t['pickable']));

        return $this->page('marketplace.checkout', [
            'title' => $event->title.': টিকিট কিনুন | Tickabo',
            'event' => [
                'code' => $event->public_code,
                'title' => $event->title,
                'venue' => (string) $event->venue,
                'datetime' => $starts->toIso8601String(),
                'date_text' => Bangla::dayMonth($starts).', '.Bangla::weekday($starts),
                'time_text' => Bangla::time($starts),
                'day' => Bangla::digits($starts->day),
                'weekday' => Bangla::weekday($starts),
                'month' => Bangla::month($starts),
                'poster' => 'p'.(abs(crc32((string) $event->title)) % 6),
            ],
            'types' => $types,
            'over' => $over,
            'can_buy' => ! $over && $pickable !== [],
            // On sale, but this event has no way to take the money: say so instead of "sold out".
            'no_payment' => ! $over && $buyable !== [] && $pickable === [],
            'gateways' => $offered,
            'can_pay' => $canPay,
            // §P: a failed payment returns the customer here; only these exact values ever show a notice.
            // H-C1: 'unverified' is a return whose payment could NOT be verified (status re-query
            // failed) — the money may still have been taken, so the message says NOT to pay again
            // before checking the ticket lookup.
            'payment' => in_array($request->query('payment'), ['failed', 'unverified'], true) ? $request->query('payment') : null,
        ]);
    }

    public function lookup(Request $request): Response
    {
        // Only a well-formed order code is echoed back (from the ticket email's link). The email is never in a URL.
        $code = strtoupper(trim((string) $request->query('code', '')));
        // §P: the post-payment redirect lands here with a notice (paid / review / unknown).
        // H-C1: 'unverified' is a return whose payment could not be verified — same rule.
        // Only these exact values ever show one; anything else is ignored.
        $payment = $request->query('payment');
        $payment = in_array($payment, ['paid', 'review', 'unknown', 'unverified'], true) ? $payment : null;

        return $this->page('marketplace.lookup', [
            'title' => 'আপনার টিকিট খুঁজুন | Tickabo',
            'code' => PublicCode::isValid('OR', 10, $code) ? $code : '',
            'payment' => $payment,
        ]);
    }

    /**
     * Brief J: GET /orders/{code}/complete, where a guest lands after the purchase (the payment return, or straight
     * from the checkout for a free order). A shell: the tickets and their PDF links come from
     * POST /api/checkout/orders/{code}/tickets with the checkout token this browser kept. Only a well-formed order
     * code is echoed back; nothing about the order is rendered server-side.
     */
    public function complete(Request $request, string $code): Response
    {
        $code = strtoupper(trim($code));
        abort_unless(PublicCode::isValid('OR', 10, $code), 404);
        $payment = $request->query('payment');

        return $this->page('marketplace.complete', [
            'title' => 'Your tickets | Tickabo',
            'code' => $code,
            'payment' => in_array($payment, ['paid', 'review'], true) ? $payment : null,
        ]);
    }

    private function page(string $view, array $data): Response
    {
        return response()->view($view, $data + [
            'demo' => false,
            'home' => '/',
            // Task 25 layout compat: the layout reads $homeUrl (brand link) and $q (nav search) on every page.
            'homeUrl' => '/',
            'q' => '',
            'skipHref' => '#main',
            'skipText' => 'মূল অংশে যান',
            'apiBase' => rtrim(url('/api'), '/'),
            'lookupUrl' => url('/tickets/lookup'),
            'assetVersion' => self::assetVersion(),
        ])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-cache, no-store',
        ]);
    }

    private static function assetVersion(): string
    {
        $mtimes = array_map(fn ($f) => is_file($p = public_path('marketplace-assets/'.$f)) ? filemtime($p) : 0, ['site.css', 'site.js', 'guest.css', 'guest.js', 'complete.js']);

        return (string) max($mtimes);
    }
}
