<?php

namespace App\Modules\Orders\Payments;

use Closure;

/**
 * Payment driver registry (OD-026). Resolves drivers by name from:
 *   1. extend('name', fn (array $config) => new MyDriver(...)), registered in code (e.g. tests); or
 *   2. config('tickabo.payments.drivers.<name>.class'), so adding a gateway is a class + a config block +
 *      PAYMENT_DRIVER, with no edits to Orders/Tickets/Validation/Inventory.
 *
 * Every resolution is checked; any mismatch throws instead of silently falling back to "simulated":
 *  - unknown name                                    -> UnknownPaymentDriver
 *  - class missing / not a PaymentDriver             -> InvalidPaymentDriver
 *  - driver->name() differs from its registered name -> InvalidPaymentDriver (Payment.provider must be exact)
 *  - supportsRefunds() without RefundsPayments       -> InvalidPaymentDriver
 *  - unknown flow()                                  -> InvalidPaymentDriver
 * active() additionally refuses a driver that cannot verify payments server-side.
 */
final class PaymentGatewayManager
{
    private const NAME = '/^[a-z][a-z0-9_-]{0,29}$/'; // fits payments.provider (varchar 30)

    /** @var array<string, Closure> */
    private array $factories = [];

    /** @var array<string, PaymentDriver> */
    private array $resolved = [];

    public function extend(string $name, Closure $factory): void
    {
        $this->assertName($name);
        $this->factories[$name] = $factory;
        $this->resolved = array_filter($this->resolved, fn ($k) => ! str_starts_with($k, $name.'#'), ARRAY_FILTER_USE_KEY);
    }

    /** Name of the driver new payments use (PAYMENT_DRIVER). */
    public function activeName(): string
    {
        return (string) config('tickabo.payments.driver');
    }

    /** The driver for NEW payments. Must be able to verify payments server-side. */
    public function active(): PaymentDriver
    {
        $driver = $this->driver($this->activeName());
        if (! $driver->supportsServerVerification()) {
            throw new InvalidPaymentDriver("Payment driver '{$driver->name()}' cannot verify payments server-side; Tickabo will not take payments through it.");
        }

        return $driver;
    }

    /** Any registered driver by name, e.g. to verify a callback or refund a payment created under an earlier driver. */
    public function driver(string $name): PaymentDriver
    {
        if (! preg_match(self::NAME, $name) || ! $this->has($name)) {
            $known = implode(', ', $this->names()) ?: 'none';
            throw new UnknownPaymentDriver("Unknown payment driver '{$name}'. Registered drivers: {$known}. Check PAYMENT_DRIVER and config/tickabo.php payments.drivers.");
        }

        $config = (array) config("tickabo.payments.drivers.{$name}", []);
        // Cached per name AND config, so a long-lived worker never keeps using a driver whose config was removed or changed.
        $key = $name.'#'.md5(serialize($config));
        if (isset($this->resolved[$key])) {
            return $this->resolved[$key];
        }
        if (isset($this->factories[$name])) {
            $driver = ($this->factories[$name])($config);
        } else {
            $class = $config['class'] ?? null;
            if (! is_string($class) || ! class_exists($class) || ! is_subclass_of($class, PaymentDriver::class)) {
                throw new InvalidPaymentDriver("payments.drivers.{$name}.class must name a class implementing ".PaymentDriver::class.'.');
            }
            $driver = $class::fromConfig($config);
        }

        if (! $driver instanceof PaymentDriver) {
            throw new InvalidPaymentDriver("Payment driver '{$name}' does not implement ".PaymentDriver::class.'.');
        }
        if ($driver->name() !== $name) {
            throw new InvalidPaymentDriver("Payment driver registered as '{$name}' reports name '{$driver->name()}'. They must match: it is stored on every payment.");
        }
        if ($driver->supportsRefunds() && ! $driver instanceof RefundsPayments) {
            throw new InvalidPaymentDriver("Payment driver '{$name}' declares refund support but does not implement ".RefundsPayments::class.'.');
        }
        if (! in_array($driver->flow(), PaymentDriver::FLOWS, true)) {
            throw new InvalidPaymentDriver("Payment driver '{$name}' has unknown flow '{$driver->flow()}'.");
        }

        return $this->resolved[$key] = $driver;
    }

    public function has(string $name): bool
    {
        return isset($this->factories[$name]) || is_array(config("tickabo.payments.drivers.{$name}"));
    }

    /** @return list<string> */
    public function names(): array
    {
        $fromConfig = array_keys(array_filter((array) config('tickabo.payments.drivers', []), 'is_array'));

        return array_values(array_unique(array_merge($fromConfig, array_keys($this->factories))));
    }

    private function assertName(string $name): void
    {
        if (! preg_match(self::NAME, $name)) {
            throw new InvalidPaymentDriver("Invalid payment driver name '{$name}' (lowercase letters, digits, - and _, max 30).");
        }
    }
}
