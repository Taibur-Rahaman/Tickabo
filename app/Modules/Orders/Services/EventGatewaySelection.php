<?php

namespace App\Modules\Orders\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Services\EventListCache;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\EventPaymentGateway;
use App\Modules\Orders\Payments\GatewaySelectionFailed;
use App\Modules\Orders\Payments\GatewaySettings;
use App\Modules\Orders\Payments\PaymentDriver;
use App\Modules\Orders\Payments\PaymentGatewayManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Task 27 (OD-034): which gateways an event offers, and which driver a checkout uses.
 *
 *  stored(event)   the event's own list (event_payment_gateways), as the organizer saved it.
 *  offered(event)  stored ∩ globally configured + enabled + registered: what checkout shows and accepts.
 *
 * No silent fallback: an event with no offered gateway has no paid checkout. The single exception is the pre-Task-27
 * legacy path: when the event's stored list is EMPTY and PAYMENT_DRIVER is not a catalog (real-money) gateway, i.e.
 * the v1 `simulated` driver, the Task 20 `fake` demo or a code-registered test driver, checkout keeps using
 * PAYMENT_DRIVER exactly as before. A real gateway (PayStation, ...) is never used unless the event selected it.
 */
final class EventGatewaySelection
{
    public function __construct(
        private readonly GatewaySettings $settings,
        private readonly PaymentGatewayManager $gateways,
        private readonly AuditLogger $audit,
    ) {}

    /** @return list<string> */
    public function stored(Event $event): array
    {
        return EventPaymentGateway::query()->where('event_id', $event->id)->orderBy('gateway')->pluck('gateway')->all();
    }

    /** @return list<string> catalog order, then fake */
    public function offered(Event $event): array
    {
        $stored = $this->stored($event);
        if ($stored === []) {
            return [];
        }

        return array_values(array_filter($this->settings->selectable(), fn ($k) => in_array($k, $stored, true)));
    }

    /**
     * Offered gateways for many events at once (public listing), names only.
     *
     * @param  list<string>  $eventIds
     * @return array<string, list<array{key: string, name: string}>>
     */
    public function offeredFor(array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }
        $rows = EventPaymentGateway::query()->whereIn('event_id', $eventIds)->get(['event_id', 'gateway'])->groupBy('event_id');
        $selectable = $rows->isEmpty() ? [] : $this->settings->selectable();
        $out = [];
        foreach ($eventIds as $id) {
            $stored = ($rows[$id] ?? collect())->pluck('gateway')->all();
            $out[$id] = array_values(array_map(fn ($k) => ['key' => $k, 'name' => $this->settings->displayName($k)],
                array_filter($selectable, fn ($k) => in_array($k, $stored, true))));
        }

        return $out;
    }

    /** @return list<array{key: string, name: string}> */
    public function present(array $keys): array
    {
        return array_values(array_map(fn ($k) => ['key' => $k, 'name' => $this->settings->displayName($k)], $keys));
    }

    /** The legacy path above applies to this event. */
    public function legacyApplies(Event $event): bool
    {
        return ! $this->settings->isCatalog($this->gateways->activeName()) && $this->stored($event) === [];
    }

    /** True when a paid order on this event can reach a gateway (publishing guard). */
    public function canTakePayments(Event $event): bool
    {
        return $this->offered($event) !== [] || $this->legacyApplies($event);
    }

    /**
     * The driver for a new paid order on $event. Throws GatewaySelectionFailed before anything is written.
     */
    public function driverForCheckout(Event $event, ?string $requested): PaymentDriver
    {
        // A misconfigured PAYMENT_DRIVER (unknown / unregistered) keeps failing every paid checkout loudly, exactly as
        // before (UnknownPaymentDriver), even for events with their own gateways: a broken .env is never ignored.
        if (! $this->gateways->has($this->gateways->activeName())) {
            $this->gateways->active();
        }
        $offered = $this->offered($event);
        if ($requested !== null) {
            if (! in_array($requested, $offered, true)) {
                throw new GatewaySelectionFailed(GatewaySelectionFailed::NOT_OFFERED, $offered,
                    $offered === [] ? 'No payment gateway is enabled for this event.' : 'This payment method is not offered for this event.');
            }

            return $this->gateways->forNewPayment($requested);
        }
        if (count($offered) === 1) {
            return $this->gateways->forNewPayment($offered[0]);
        }
        if (count($offered) > 1) {
            throw new GatewaySelectionFailed(GatewaySelectionFailed::CHOICE_REQUIRED, $offered,
                'Choose a payment method: '.implode(', ', $offered).'.');
        }
        if ($this->legacyApplies($event)) {
            return $this->gateways->active();
        }

        throw new GatewaySelectionFailed(GatewaySelectionFailed::NONE_OFFERED, [], 'No payment gateway is enabled for this event.');
    }

    /**
     * Replaces the event's list. Every key must be selectable now (globally configured + enabled + registered).
     * An empty list is allowed: the event then offers no paid checkout.
     *
     * @param  list<string>  $keys
     * @return array{added: list<string>, removed: list<string>, gateways: list<string>}
     */
    public function replace(Event $event, array $keys, User $actor): array
    {
        $keys = array_values(array_unique($keys));
        $selectable = $this->settings->selectable();
        $bad = array_values(array_diff($keys, $selectable));
        if ($bad !== []) {
            throw ValidationException::withMessages(['gateways' => 'Not configured and enabled: '.implode(', ', array_map(fn ($k) => substr((string) $k, 0, 30), $bad)).'.']);
        }

        $result = DB::transaction(function () use ($event, $keys) {
            $current = EventPaymentGateway::query()->where('event_id', $event->id)->lockForUpdate()->pluck('gateway')->all();
            $added = array_values(array_diff($keys, $current));
            $removed = array_values(array_diff($current, $keys));
            if ($removed !== []) {
                EventPaymentGateway::query()->where('event_id', $event->id)->whereIn('gateway', $removed)->delete();
            }
            foreach ($added as $key) {
                EventPaymentGateway::create(['event_id' => $event->id, 'gateway' => $key]);
            }

            return ['added' => $added, 'removed' => $removed];
        }, attempts: 3);

        // Gateway keys only, never any setting or credential.
        $this->audit->record('event.payment_gateways.updated', 'success', $actor->id, 'event', $event->id, [
            'event_id' => $event->id, 'added' => $result['added'], 'removed' => $result['removed'],
        ]);
        DB::afterCommit(fn () => EventListCache::invalidate());

        return $result + ['gateways' => $this->stored($event)];
    }
}
