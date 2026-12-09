<?php

namespace App\Modules\Orders\Services;

use App\Modules\Events\Models\Event;

/**
 * Brief F point 16 — THE single place any platform-fee math lives (OD-029: 10% of gross, deducted first).
 * Every order total, billing and payout computation that needs the fee goes through here; nothing else in
 * the codebase computes the 10% (verified by grep when this was built: the percent existed only as config
 * and as a read-only admin display, with no computation site to re-route).
 *
 * Per-event discount (admin only, never public): an event may carry EITHER a discounted percent
 * (platform_fee_percent_override) OR a fixed amount off the fee (platform_fee_discount_amount_minor) —
 * never both (the admin API enforces that). Null on both = the default 10%.
 *
 * Integration contract (Group E's balance dashboard calls this when present):
 *   App\Modules\Orders\Services\PlatformFeeResolver
 *   ->effectiveFeePercent($event): float
 *   ->feeFor($event, $grossMinor): int
 */
final class PlatformFeeResolver
{
    /** The default platform fee percent (config PLATFORM_FEE_PERCENT, 10). */
    public function defaultFeePercent(): float
    {
        return (float) config('tickabo.payments.platform_fee_percent', 10);
    }

    /**
     * The fee percent that applies to this event: its discounted percent when one is set, else the default.
     * A stored override above the default is clamped (a discount never raises the fee).
     *
     * @param  Event|array|object  $event  an Event model, or an array/object carrying the two discount columns
     */
    public function effectiveFeePercent(mixed $event): float
    {
        $override = $this->field($event, 'platform_fee_percent_override');
        if ($override === null || $override === '') {
            return $this->defaultFeePercent();
        }

        return max(0.0, min((float) $override, $this->defaultFeePercent()));
    }

    /**
     * The platform fee for a gross order value, in minor units (integer arithmetic; half-up rounding).
     * Percent override: gross × override%. Fixed-amount discount: gross × default% minus the fixed amount.
     * The fee never goes below zero.
     *
     * @param  Event|array|object  $event
     */
    public function feeFor(mixed $event, int $grossMinor): int
    {
        if ($grossMinor <= 0) {
            return 0;
        }
        $discount = $this->field($event, 'platform_fee_discount_amount_minor');
        if ($discount !== null && $discount !== '') {
            return max(0, (int) round($grossMinor * $this->defaultFeePercent() / 100) - (int) $discount);
        }

        return max(0, (int) round($grossMinor * $this->effectiveFeePercent($event) / 100));
    }

    /** The organizer's remainder after the platform fee: gross minus fee (OD-029, PayStation: OD-045). */
    public function netFor(mixed $event, int $grossMinor): int
    {
        return max(0, $grossMinor - $this->feeFor($event, $grossMinor));
    }

    /** True when this event carries any discount (percent override or fixed amount). Admin eyes only. */
    public function hasDiscount(mixed $event): bool
    {
        $override = $this->field($event, 'platform_fee_percent_override');
        $discount = $this->field($event, 'platform_fee_discount_amount_minor');

        return ($override !== null && $override !== '') || ($discount !== null && $discount !== '' && (int) $discount > 0);
    }

    private function field(mixed $event, string $name): mixed
    {
        if ($event instanceof Event) {
            return $event->getAttribute($name);
        }
        if (is_array($event)) {
            return $event[$name] ?? null;
        }
        if (is_object($event)) {
            return $event->{$name} ?? null;
        }

        return null;
    }
}
