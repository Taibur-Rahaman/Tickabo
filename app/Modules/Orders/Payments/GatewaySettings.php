<?php

namespace App\Modules\Orders\Payments;

use App\Modules\Orders\Models\PaymentGatewaySetting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * Task 27 (OD-034): effective settings for each catalog gateway, resolved at REQUEST time (never baked into config at
 * boot or into config:cache), so a Super Admin change applies to the next order with no deploy.
 *
 * Per field: the DB row (admin panel) wins when it holds a non-empty value; otherwise the .env value from
 * config('tickabo.payments.drivers.<key>') is the fallback; otherwise the field is unset. Credentials are per mode:
 * the row has a sandbox and a live merchant id/password. The .env pair belongs to the mode its base URL points at, so
 * a sandbox .env password is never sent to the live host (and vice versa). Hosts are never taken from the row or the
 * panel: the mode picks the catalog's fixed sandbox or live URL.
 *
 * A gateway is REGISTERED when it has a driver class and an effective merchant id. A stored password that cannot be
 * decrypted (APP_KEY rotated, ciphertext damaged) makes the gateway UNREGISTERED: no plaintext or .env fallback, a
 * warning without values is logged, and the panel shows "needs re-entry".
 *
 * Only `fake` (Task 20 demo) sits outside the catalog and is still selectable for events; it keeps its own .env block.
 */
final class GatewaySettings
{
    public const FAKE = 'fake';

    /** Fields the panel may set that fall back to .env when NULL in the row. */
    public const FALLBACK_FIELDS = ['charge_percent', 'customer_pays_charge', 'timeout_seconds'];

    /** @return array<string, array<string, mixed>> */
    public function catalog(): array
    {
        return array_filter((array) config('tickabo.payments.gateways', []), 'is_array');
    }

    /** True for a catalog gateway (real money). simulated, fake and code-registered test drivers are not catalog gateways. */
    public function isCatalog(string $name): bool
    {
        return isset($this->catalog()[$name]);
    }

    public function hasDriver(string $name): bool
    {
        return ($this->catalog()[$name]['driver'] ?? false) === true && is_string($this->catalog()[$name]['class'] ?? null);
    }

    public function displayName(string $name): string
    {
        if ($name === self::FAKE) {
            return 'Demo payment (fake PayStation)';
        }

        return (string) ($this->catalog()[$name]['display_name'] ?? $name);
    }

    public function row(string $name): ?PaymentGatewaySetting
    {
        try {
            return PaymentGatewaySetting::query()->where('gateway', $name)->first();
        } catch (QueryException) {
            return null; // table not migrated yet: behave exactly like .env only
        }
    }

    /**
     * The config block the driver's fromConfig() receives, or null when the gateway is not registered.
     *
     * @return array<string, mixed>|null
     */
    public function effectiveConfig(string $name): ?array
    {
        if (! $this->hasDriver($name)) {
            return null;
        }
        $entry = $this->catalog()[$name];
        $env = $this->envBlock($name);
        $row = $this->row($name);
        $mode = $this->mode($name, $row, $env);
        $creds = $this->credentials($name, $mode, $row, $env);
        if ($creds['decrypt_failed'] || $creds['merchant_id'] === null) {
            return null;
        }

        $config = $env ?? [];
        $config['class'] = $entry['class'];
        $config['allowed_hosts'] = $entry['allowed_hosts'] ?? [];
        $config['production_host'] = $entry['production_host'] ?? null;
        $config['merchant_id'] = $creds['merchant_id'];
        $config['password'] = $creds['password'];
        $config['base_url'] = $row
            ? ($entry[$mode.'_base_url'] ?? null)
            : ($env['base_url'] ?? ($entry['sandbox_base_url'] ?? null));
        foreach (self::FALLBACK_FIELDS as $field) {
            $value = $row?->getAttribute($field);
            if ($value !== null && $value !== '') {
                $config[$field] = $field === 'charge_percent' ? (string) $value : $value;
            }
        }

        return $config;
    }

    /**
     * OD-034 live guard, applied on every driver resolution (not only in the panel): a catalog driver never boots
     * against its production host unless the DB records a passed sandbox test for it. Flipping PAYMENT_DRIVER or
     * PAYSTATION_BASE_URL in .env alone can therefore never take an untested gateway live.
     *
     * @param  array<string, mixed>  $config
     */
    public function assertBootable(string $name, array $config): void
    {
        $production = $this->catalog()[$name]['production_host'] ?? null;
        if ($production === null || parse_url((string) ($config['base_url'] ?? ''), PHP_URL_HOST) !== $production) {
            return;
        }
        if (! $this->row($name)?->sandbox_test_passed_at) {
            throw new InvalidPaymentDriver("Payment driver '{$name}' points at its production host but has never passed a sandbox test. "
                .'Run Test connection in the admin panel (/admin/payment-gateways) first.');
        }
    }

    /** Global master switch. No row: an .env-registered gateway is enabled, exactly as before Task 27. */
    public function isEnabled(string $name): bool
    {
        if ($name === self::FAKE) {
            return $this->fakeRegistered();
        }
        $row = $this->row($name);

        return $row ? (bool) $row->enabled : $this->effectiveConfig($name) !== null;
    }

    /** Credentials (merchant id AND password) present for the current mode, and decryptable. */
    public function isConfigured(string $name): bool
    {
        if ($name === self::FAKE) {
            return $this->fakeRegistered();
        }
        $config = $this->effectiveConfig($name);

        return $config !== null && is_string($config['password'] ?? null) && $config['password'] !== '';
    }

    /**
     * Gateways an organizer may offer for an event right now: globally configured + enabled + registered.
     *
     * @return list<string>
     */
    public function selectable(): array
    {
        $keys = [];
        foreach (array_keys($this->catalog()) as $key) {
            if ($this->hasDriver($key) && $this->isConfigured($key) && $this->isEnabled($key)) {
                $keys[] = $key;
            }
        }
        if ($this->fakeRegistered()) {
            $keys[] = self::FAKE;
        }

        return $keys;
    }

    /** Sandbox credentials for the connection test (never the live pair). */
    public function sandboxCredentials(string $name): array
    {
        $env = $this->envBlock($name);

        return $this->credentials($name, PaymentGatewaySetting::MODE_SANDBOX, $this->row($name), $env);
    }

    /** Live credentials for the live connection test (never the sandbox pair). */
    public function liveCredentials(string $name): array
    {
        $env = $this->envBlock($name);

        return $this->credentials($name, PaymentGatewaySetting::MODE_LIVE, $this->row($name), $env);
    }

    /**
     * Booleans only, for the admin API. Never a password, an encrypted blob or a full credential value.
     *
     * @return array<string, mixed>
     */
    public function describe(string $name, bool $detail = false): array
    {
        if ($name === self::FAKE) {
            $on = $this->fakeRegistered();

            return ['key' => self::FAKE, 'display_name' => $this->displayName(self::FAKE), 'kind' => 'demo', 'driver_available' => true,
                'editable' => false, 'state' => $on ? 'configured' : 'not_configured', 'configured' => $on, 'enabled' => $on,
                'mode' => null, 'charge_percent' => null, 'sandbox_test_passed_at' => null, 'password_configured' => false,
                'password_source' => 'none', 'password_needs_reentry' => false, 'test_available' => false,
                'merchant_id_hint' => null,
                'note' => 'Task 20 demo driver (FAKE_PAYMENTS_ENABLED / PAYMENT_DRIVER=fake). Demo data only, never real money.'];
        }
        $entry = $this->catalog()[$name] ?? [];
        $driver = $this->hasDriver($name);
        $env = $this->envBlock($name);
        $row = $this->row($name);
        $mode = $driver ? $this->mode($name, $row, $env) : null;
        $current = $driver ? $this->credentials($name, $mode, $row, $env) : null;
        $configured = $driver && $current && ! $current['decrypt_failed'] && $current['merchant_id'] !== null && $current['password'] !== null;
        $state = ! $driver ? 'not_configured' : (($current['decrypt_failed'] ?? false) ? 'needs_reentry' : ($configured ? 'configured' : 'not_configured'));
        $effective = $driver ? $this->effectiveConfig($name) : null;

        $out = [
            'key' => $name,
            'display_name' => $this->displayName($name),
            'kind' => 'gateway',
            'driver_available' => $driver,
            'editable' => $driver,
            'state' => $state,
            'configured' => $configured,
            'enabled' => $driver && $this->isEnabled($name),
            'mode' => $mode,
            'charge_percent' => $driver ? $this->fallback('charge_percent', $row, $env) : null,
            'sandbox_test_passed_at' => $row?->sandbox_test_passed_at?->toIso8601ZuluString(),
            'password_configured' => (bool) ($current && $current['password'] !== null),
            'password_source' => $current['password_source'] ?? 'none',
            'password_needs_reentry' => (bool) ($current['decrypt_failed'] ?? false),
            // Brief G item 20(c): last four characters of the current mode's stored merchant id only —
            // enough to recognise which account the masked password belongs to, never a credential.
            'merchant_id_hint' => ($current['merchant_id'] ?? null) !== null ? '…'.substr((string) $current['merchant_id'], -4) : null,
            'test_available' => $driver && ($entry['test_connection'] ?? null) !== null,
        ];
        if (! $driver) {
            $out['note'] = (string) ($entry['missing'] ?? 'Not configured.');
        }
        if (! $detail) {
            return $out;
        }

        $modes = [];
        if ($driver) {
            foreach (PaymentGatewaySetting::MODES as $m) {
                $c = $this->credentials($name, $m, $row, $env);
                $modes[$m] = [
                    'merchant_id_configured' => $c['merchant_id'] !== null,
                    'merchant_id_source' => $c['merchant_id_source'],
                    'password_configured' => $c['password'] !== null,
                    'password_source' => $c['password_source'],
                    'password_needs_reentry' => $c['decrypt_failed'],
                ];
            }
        }

        return $out + [
            'credential_labels' => $entry['credential_labels'] ?? [],
            'credentials_per_mode' => $entry['credentials_per_mode'] ?? null,
            'sandbox_host' => isset($entry['sandbox_base_url']) ? parse_url($entry['sandbox_base_url'], PHP_URL_HOST) : null,
            'live_host' => isset($entry['live_base_url']) ? parse_url($entry['live_base_url'], PHP_URL_HOST) : null,
            'currencies' => $entry['currencies'] ?? [],
            'customer_pays_charge' => $driver ? (bool) $this->fallback('customer_pays_charge', $row, $env) : null,
            'timeout_seconds' => $driver ? (int) ($this->fallback('timeout_seconds', $row, $env) ?? 15) : null,
            'modes' => $modes,
            // Last four characters only: enough to recognise which account passed, not a credential.
            'sandbox_tested_merchant_id_hint' => $row?->sandbox_tested_merchant_id ? '…'.substr($row->sandbox_tested_merchant_id, -4) : null,
            'registered' => $effective !== null,
            // Brief F point 17(a): why a save that typed live credentials did NOT flip the mode to live.
            // null = ready to go live (live credentials present + a passing sandbox test); otherwise the
            // reason the flip is blocked, so the panel can say so instead of silently staying sandbox.
            'live_ready' => $driver && $this->liveReady($name, $row, $env),
            'live_blocked_reason' => $driver ? $this->liveBlockedReason($name, $row, $env) : GatewaySettingRefused::SLOT_NOT_AVAILABLE,
            // Brief F point 17(b): the last passing live test (read-only merchant validation, never a charge).
            'live_test_passed_at' => $row?->live_test_passed_at?->toIso8601ZuluString(),
            'live_tested_merchant_id_hint' => $row?->live_tested_merchant_id ? '…'.substr($row->live_tested_merchant_id, -4) : null,
        ];
    }

    /** Live mode is reachable: live merchant id + live password (decryptable) + a passing sandbox test. */
    private function liveReady(string $name, ?PaymentGatewaySetting $row, ?array $env): bool
    {
        return $this->liveBlockedReason($name, $row, $env) === null;
    }

    /** @return string|null null when live is ready, else the machine-readable reason it is blocked. */
    private function liveBlockedReason(string $name, ?PaymentGatewaySetting $row, ?array $env): ?string
    {
        $live = $this->credentials($name, PaymentGatewaySetting::MODE_LIVE, $row, $env);
        if ($live['decrypt_failed'] || $live['merchant_id'] === null || $live['password'] === null) {
            return GatewaySettingRefused::LIVE_CREDENTIALS_MISSING;
        }
        if (! $row?->sandbox_test_passed_at) {
            return GatewaySettingRefused::LIVE_NEEDS_SANDBOX_TEST;
        }

        return null;
    }

    /** sandbox | live for the given row/env pair. */
    public function mode(string $name, ?PaymentGatewaySetting $row, ?array $env): string
    {
        if ($row && in_array($row->mode, PaymentGatewaySetting::MODES, true)) {
            return $row->mode;
        }

        return $this->envMode($name, $env) ?? PaymentGatewaySetting::MODE_SANDBOX;
    }

    /** The mode the .env pair belongs to (by its base URL host), or null when .env configures nothing. */
    public function envMode(string $name, ?array $env): ?string
    {
        if (! $env) {
            return null;
        }
        $entry = $this->catalog()[$name] ?? [];
        $base = (string) ($env['base_url'] ?? ($entry['sandbox_base_url'] ?? ''));

        return parse_url($base, PHP_URL_HOST) === ($entry['production_host'] ?? false)
            ? PaymentGatewaySetting::MODE_LIVE : PaymentGatewaySetting::MODE_SANDBOX;
    }

    /** @return array<string, mixed>|null */
    public function envBlock(string $name): ?array
    {
        $block = config("tickabo.payments.drivers.{$name}");

        return is_array($block) ? $block : null;
    }

    /**
     * @return array{merchant_id: ?string, merchant_id_source: string, password: ?string, password_source: string, decrypt_failed: bool}
     */
    private function credentials(string $name, string $mode, ?PaymentGatewaySetting $row, ?array $env): array
    {
        $envApplies = $env !== null && $this->envMode($name, $env) === $mode;
        $merchant = null;
        $merchantSource = 'none';
        $dbMerchant = $row ? trim((string) $row->getAttribute($mode.'_merchant_id')) : '';
        if ($dbMerchant !== '') {
            [$merchant, $merchantSource] = [$dbMerchant, 'db'];
        } elseif ($envApplies && is_string($env['merchant_id'] ?? null) && trim($env['merchant_id']) !== '') {
            [$merchant, $merchantSource] = [trim($env['merchant_id']), 'env'];
        }

        $password = null;
        $passwordSource = 'none';
        $failed = false;
        $blob = $row ? (string) $row->getAttribute($mode.'_password_encrypted') : '';
        if ($blob !== '') {
            try {
                $password = Crypt::decryptString($blob);
                $passwordSource = 'db';
            } catch (DecryptException) {
                $failed = true; // never fall back to .env or to the stored text
                Log::warning('Payment gateway password cannot be decrypted; it must be re-entered in the admin panel.', ['gateway' => $name, 'mode' => $mode]);
            }
        } elseif ($envApplies && is_string($env['password'] ?? null) && $env['password'] !== '') {
            [$password, $passwordSource] = [$env['password'], 'env'];
        }

        return ['merchant_id' => $merchant, 'merchant_id_source' => $merchantSource, 'password' => $password,
            'password_source' => $passwordSource, 'decrypt_failed' => $failed];
    }

    private function fallback(string $field, ?PaymentGatewaySetting $row, ?array $env): mixed
    {
        $value = $row?->getAttribute($field);
        if ($value !== null && $value !== '') {
            return $field === 'charge_percent' ? (float) $value : $value;
        }
        $value = $env[$field] ?? null;
        if ($field === 'charge_percent') {
            return is_numeric($value) ? (float) $value : null;
        }

        return $value === '' ? null : $value;
    }

    private function fakeRegistered(): bool
    {
        return is_array(config('tickabo.payments.drivers.'.self::FAKE));
    }
}
