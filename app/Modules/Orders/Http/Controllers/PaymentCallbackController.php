<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Payments\InvalidPaymentCallback;
use App\Modules\Orders\Payments\PaymentGatewayManager;
use App\Modules\Orders\Payments\VerifiedPaymentEvent;
use App\Modules\Orders\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Payment provider callback. Public route, but nothing happens without server-side verification.
 *
 * POST /api/payments/{driver}/callback is the provider's server-to-server callback: machine-to-machine,
 * so it answers JSON, as before.
 *
 * GET /api/payments/{driver}/callback is the customer's browser coming back from the provider
 * (Task 9; §P, owner rule 2026-12-10): the browser is REDIRECTED, never left on raw callback JSON.
 * The redirect happens only after the existing verification (the driver re-queries the provider and
 * PaymentService applies the verified event) — the redirect itself issues nothing.
 */
final class PaymentCallbackController
{
    public function __construct(
        private readonly PaymentGatewayManager $gateways,
        private readonly PaymentService $payments,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * POST /api/payments/{driver}/callback (OD-026) and the original /api/payments/simulated/callback.
     * Any REGISTERED driver may receive callbacks, so payments started before a gateway switch still complete.
     */
    public function __invoke(Request $request, ?string $driver = null): JsonResponse|RedirectResponse
    {
        $name = $driver ?? (string) $request->route('driver', 'simulated');
        if (! $this->gateways->has($name)) {
            $this->audit->record('payment.callback_rejected', 'denied', null, 'payment', null, ['reason' => 'unknown_driver', 'driver' => substr($name, 0, 30)]);

            return response()->json(['message' => 'Not found.'], 404);
        }

        try {
            $event = $this->gateways->driver($name)->verifyCallback($request);
            if ($event->provider !== $name) {
                throw new InvalidPaymentCallback("Driver '{$name}' produced an event for provider '{$event->provider}'.");
            }
        } catch (InvalidPaymentCallback $e) {
            $this->audit->record('payment.callback_rejected', 'denied', null, 'payment', null, ['reason' => $e->getMessage(), 'driver' => $name]);

            return response()->json(['message' => 'Callback rejected.'], 400);
        }

        $outcome = $this->payments->apply($event);

        // The provider's server callback: JSON, as before.
        if ($request->isMethod('post')) {
            return response()->json(['outcome' => $outcome]);
        }

        // The customer's browser: redirect to a real page for the outcome, never raw JSON (§P).
        return $this->redirectForBrowser($name, $event, $outcome);
    }

    /**
     * Where the browser goes for each verified outcome. The ticket page is the guest lookup
     * (code pre-filled; the email is never in a URL) for a guest order, and the account's
     * order-tickets view for a signed-in customer's order. A failed payment goes back to the
     * event checkout it was bought from, with a failure message.
     *
     * All targets are built from APP_URL, never from the request (like the callback URL the
     * gateways hand to the provider): a Host header must not be able to steer the customer.
     */
    private function redirectForBrowser(string $driver, VerifiedPaymentEvent $event, string $outcome): RedirectResponse
    {
        $order = $this->orderForEvent($driver, $event);

        if ($order === null) {
            // No payment row for this callback: nothing identifies the order, so the lookup page
            // is where the customer can find it with their own code + email.
            return redirect()->to($this->appUrl('/tickets/lookup?payment=unknown'));
        }

        if (in_array($outcome, ['paid', 'duplicate'], true)) {
            return redirect()->to($this->ticketUrl($order, 'paid'));
        }

        if ($outcome === 'failed') {
            return redirect()->to($this->checkoutUrl($order));
        }

        if ($outcome === 'review') {
            return redirect()->to($this->ticketUrl($order, 'review'));
        }

        // 'ignored': a payment already terminal-failed reads as a failure; anything else goes to
        // the ticket page, where the order's own status is shown.
        if ($order->status === Order::STATUS_PAYMENT_FAILED) {
            return redirect()->to($this->checkoutUrl($order));
        }

        return redirect()->to($this->ticketUrl($order));
    }

    private function orderForEvent(string $driver, VerifiedPaymentEvent $event): ?Order
    {
        $payment = Payment::query()->where('provider', $driver)
            ->where('provider_payment_ref', $event->providerPaymentRef)->first();
        if ($payment === null) {
            return null;
        }

        return Order::query()->find($payment->order_id);
    }

    private function ticketUrl(Order $order, ?string $notice = null): string
    {
        if ($order->user_id !== null) {
            // The account page shows one order's tickets from #tickets/OR-… (after sign-in, if needed).
            return $this->appUrl('/account').'#tickets/'.$order->public_code;
        }

        $url = $this->appUrl('/tickets/lookup?code='.$order->public_code);

        return $notice !== null ? $url.'&payment='.$notice : $url;
    }

    private function checkoutUrl(Order $order): string
    {
        $event = Event::query()->find($order->event_id);
        if ($event === null) {
            return $this->appUrl('/tickets/lookup?code='.$order->public_code);
        }

        return $this->appUrl('/events/'.$event->public_code.'/checkout?payment=failed');
    }

    private function appUrl(string $path): string
    {
        return rtrim((string) config('app.url'), '/').$path;
    }
}
