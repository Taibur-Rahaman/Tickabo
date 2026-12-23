<?php

namespace App\Modules\Marketplace\Http\Controllers;

use App\Modules\Events\Models\Event;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Inventory\Exceptions\InsufficientInventory;
use App\Modules\Inventory\Exceptions\SaleConditionsChanged;
use App\Modules\Marketplace\Support\Bangla;
use App\Modules\Orders\Payments\GatewaySelectionFailed;
use App\Modules\Orders\Services\ComplimentaryLimitReached;
use App\Modules\Orders\Services\IdempotencyKeyReused;
use App\Modules\Orders\Services\OrderIdempotency;
use App\Modules\Orders\Services\OrderService;
use App\Support\BdMobile;
use App\Modules\Marketplace\Artwork\ArtworkStore;
use App\Modules\Marketplace\Support\Display;
use App\Modules\Orders\Services\EventGatewaySelection;
use App\Support\PublicCode;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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
        ."connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";

    /** Brief K: fixed no-JS checkout error sentences, keyed by the code in the redirect URL. */
    private const CHECKOUT_ERRORS = [
        'quantity' => 'অন্তত একটি টিকিটের সংখ্যা লিখুন।',
        'buyer' => 'নাম, সঠিক মোবাইল নম্বর (যেমন 01712345678) আর সঠিক ইমেইল ঠিকানা লিখুন।',
        'stock' => 'এতগুলো টিকিট আর নেই, অথবা টিকিটের দাম বা নিয়ম এইমাত্র বদলেছে। সংখ্যা দেখে আবার চেষ্টা করুন।',
        'gateway' => 'এই ইভেন্টে এখন অনলাইন পেমেন্ট নেওয়া যাচ্ছে না। একটু পরে আবার চেষ্টা করুন।',
        'order' => 'অর্ডারটি নেওয়া গেল না। টিকিটের সংখ্যা আর তথ্য দেখে আবার চেষ্টা করুন।',
    ];

    public function __construct(private readonly EventGatewaySelection $gateways, private readonly OrderService $orders) {}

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
                    $over => ['closed', __('public.state_closed')],
                    $soldOut => ['sold-out', __('public.state_sold_out')],
                    $t->isOnSale() => ['on-sale', __('public.state_on_sale')],
                    $t->sale_starts_at !== null && $t->sale_starts_at->isFuture() => ['later', __('public.state_opens', ['date' => Display::dayMonth(CarbonImmutable::instance($t->sale_starts_at)->setTimezone($tz))])],
                    default => ['closed', __('public.state_closed')],
                };

                // The per-category max is the category's own max_per_order, capped by what
                // is left and by the platform per-order cap (explained once on the page).
                $max = $state === 'on-sale' ? max(0, min($t->max_per_order, $available, $cap)) : 0;

                return [
                    'id' => $t->id,
                    'name' => $t->name,
                    'price_minor' => (int) $t->price_minor,
                    'price_text' => $t->is_complimentary ? __('public.free_ticket') : Display::taka((int) $t->price_minor),
                    'state' => $state,
                    'state_label' => $label,
                    'buyable' => $state === 'on-sale',
                    'max' => $max,
                    'max_per_order' => (int) $t->max_per_order,
                    // Brief L EV-05/CO-08: exact remaining only when low; never a sold count.
                    'remaining' => $available,
                    'few_left' => $state === 'on-sale' && Display::fewLeft($available, (int) $t->total_quantity),
                ];
            })->filter(fn (array $t) => $over || in_array($t['state'], ['on-sale', 'sold-out'], true))->values()->all();

        // Task 27 (OD-034): only the gateways this event offers; none offered and no legacy driver = no paid checkout
        // (free types can still be taken). No silent fallback to another gateway.
        $offered = $this->gateways->present($this->gateways->offered($event));
        $canPay = $this->gateways->canTakePayments($event);
        $types = array_map(fn (array $t) => $t + ['pickable' => $t['buyable'] && ($t['price_minor'] === 0 || $canPay)], $types);
        $buyable = array_values(array_filter($types, fn (array $t) => $t['buyable']));
        $pickable = array_values(array_filter($types, fn (array $t) => $t['pickable']));

        // Brief L CO-04: the Payment row is always rendered before the submit button, even
        // with a single gateway (previously only a hidden input). Gateway facts are
        // truthful only: bKash/Nagad/card wording and the customer-paid gateway charge
        // are claimed only for a real PayStation offering, and a rate only when
        // config/tickabo.php carries one. The platform share is never named here.
        $paystation = null;
        foreach ($offered as $gateway) {
            if ($gateway['key'] === 'paystation') {
                $paystation = $gateway;
            }
        }
        $psConfig = config('tickabo.payments.drivers.paystation');
        $chargePercent = is_array($psConfig) && is_numeric($psConfig['charge_percent'] ?? null)
            ? (float) $psConfig['charge_percent'] : null;
        $paymentInfo = [
            'gateways' => $offered,
            'paystation' => $paystation,
            'customer_pays_charge' => $paystation !== null
                && (bool) (is_array($psConfig) ? ($psConfig['customer_pays_charge'] ?? true) : true),
            'charge_rate_text' => $paystation !== null && $chargePercent !== null && $chargePercent > 0
                ? Display::digits(rtrim(rtrim(number_format($chargePercent, 2, '.', ''), '0'), '.')) : null,
            'has_paid' => array_filter($pickable, fn (array $t) => $t['price_minor'] > 0) !== [],
            'all_free' => $pickable !== [] && array_filter($pickable, fn (array $t) => $t['price_minor'] > 0) === [],
        ];

        return $this->page('marketplace.checkout', [
            'title' => __('public.co_title', ['event' => $event->title]),
            'event' => [
                'id' => $event->id,
                'code' => $event->public_code,
                'title' => $event->title,
                'venue' => (string) $event->venue,
                'datetime' => $starts->toIso8601String(),
                'date_text' => Display::dayMonth($starts).', '.Display::weekday($starts),
                'time_text' => Display::time($starts),
                'day' => Display::digits($starts->day),
                'weekday' => Display::weekday($starts),
                'month' => Display::month($starts),
                'poster' => 'p'.(abs(crc32((string) $event->title)) % 6),
                // Brief K lane 5: the summary poster shows the event's own artwork when uploaded
                // (the date text then stays, since no datebox replaces it).
                'artwork' => ['header' => $event->artwork_header_path
                    ? ArtworkStore::url($event->public_code, 'header', $event->artwork_header_path) : null],
            ],
            'types' => $types,
            'over' => $over,
            'can_buy' => ! $over && $pickable !== [],
            // On sale, but this event has no way to take the money: say so instead of "sold out".
            'no_payment' => ! $over && $buyable !== [] && $pickable === [],
            'gateways' => $offered,
            'payment_info' => $paymentInfo,
            'order_cap' => $cap,
            'can_pay' => $canPay,
            // §P: a failed payment returns the customer here; only these exact values ever show a notice.
            // H-C1: 'unverified' is a return whose payment could NOT be verified (status re-query
            // failed) — the money may still have been taken, so the message says NOT to pay again
            // before checking the ticket lookup.
            'payment' => in_array($request->query('payment'), ['failed', 'unverified'], true) ? $request->query('payment') : null,
            // Brief K: one key per rendered form, so a no-JS double submit replays the same order.
            'idempotencyKey' => (string) Str::uuid(),
            // Brief K: the no-JS submit bounces back here with a fixed code; never free text from the URL.
            'checkout_error' => self::CHECKOUT_ERRORS[$request->query('checkout_error')] ?? null,
        ]);
    }

    /**
     * Brief K: POST /events/{code}/checkout - the no-JavaScript twin of POST /api/guest/orders.
     * Same buyer rules, same OrderService::createGuest() path, same gateway choice; only the
     * transport differs, so a dead or stale guest.js can never make tickets unbuyable. A payment
     * redirect is handed over on a plain page with a link (not a form redirect), which also keeps
     * the CSP form-action at 'self'. Errors bounce back to the form with a fixed error code.
     */
    public function submit(Request $request, string $code): RedirectResponse|Response
    {
        abort_unless(PublicCode::isValid('EV', 6, $code), 404);
        $event = Event::query()->where('public_code', $code)->where('status', Event::STATUS_PUBLISHED)->firstOrFail();
        $back = fn (string $error) => redirect('/events/'.$code.'/checkout?checkout_error='.$error, 303);

        $qty = $request->input('qty');
        $lines = [];
        if (is_array($qty)) {
            foreach ($qty as $typeId => $n) {
                if (is_string($typeId) && is_numeric($n) && (int) $n > 0) {
                    $lines[$typeId] = min((int) $n, (int) config('tickabo.orders.max_items_per_order'));
                }
            }
        }
        if ($lines === [] || count($lines) > 5) {
            return $back('quantity');
        }
        // Only this event's own ticket types may be ordered from its checkout page.
        $own = TicketType::query()->where('event_id', $event->id)->whereIn('id', array_keys($lines))->count();
        if ($own !== count($lines)) {
            return $back('quantity');
        }

        try {
            $data = $request->validate([
                'name' => ['required', 'string', 'min:2', 'max:100'],
                'email' => ['required', 'string', 'email:rfc', 'max:255'],
                'phone' => ['required', 'string', 'max:20'],
                'gateway' => ['sometimes', 'nullable', 'string', 'regex:/^[a-z][a-z0-9_-]{0,29}$/'],
            ]);
        } catch (ValidationException) {
            return $back('buyer');
        }
        $phone = BdMobile::normalize($data['phone']);
        if ($phone === null) {
            return $back('buyer');
        }

        $key = $request->input('idempotency_key');
        $key = is_string($key) && OrderIdempotency::isValidKey($key) ? $key : null;
        try {
            $order = $this->orders->createGuest(
                ['name' => $data['name'], 'email' => $data['email'], 'phone' => $phone],
                $lines,
                $key,
                $data['gateway'] ?? null,
            );
        } catch (InsufficientInventory|SaleConditionsChanged) {
            return $back('stock');
        } catch (GatewaySelectionFailed) {
            return $back('gateway');
        } catch (ComplimentaryLimitReached|IdempotencyKeyReused|ValidationException) {
            return $back('order');
        }

        if ($order->paymentRedirectUrl) {
            return $this->page('marketplace.checkout-continue', [
                'title' => 'পেমেন্টে যান | Tickabo',
                'code' => $order->public_code,
                'payUrl' => $order->paymentRedirectUrl,
                'lookupUrl' => url('/tickets/lookup'),
            ]);
        }

        // Free order (already paid) or simulated driver: the post-purchase page, as guest.js does.
        return redirect('/orders/'.$order->public_code.'/complete', 303);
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
            'title' => __('public.lk_title'),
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
            'skipText' => __('public.skip_main'),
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

    /**
     * Brief K: version by file CONTENT, not by the newest mtime. The old max(mtime) stamp did not
     * change when only guest.js changed under an already-newer site.css (and zip deploys preserve or
     * normalise mtimes), while .htaccess serves these assets immutable for a year - so a browser or
     * CDN could keep serving a stale guest.js against new checkout HTML and every stepper stayed
     * dead. A content hash changes exactly when any of these files changes.
     */
    private static function assetVersion(): string
    {
        $hash = hash_init('sha256');
        foreach (['site.css', 'site.js', 'guest.css', 'guest.js', 'complete.js'] as $f) {
            $p = public_path('marketplace-assets/'.$f);
            hash_update($hash, $f.':'.(is_file($p) ? (string) hash_file('sha256', $p) : 'missing').';');
        }

        return substr(hash_final($hash), 0, 16);
    }
}
