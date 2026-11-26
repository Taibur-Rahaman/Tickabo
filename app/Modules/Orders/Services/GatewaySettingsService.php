<?php

namespace App\Modules\Orders\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Services\EventListCache;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\PaymentGatewaySetting;
use App\Modules\Orders\Payments\GatewaySettingRefused;
use App\Modules\Orders\Payments\GatewaySettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Task 27 (OD-034): writes for the Super Admin payment-gateway panel, and the sandbox connection test.
 *
 * Passwords are write-only: omitted = keep the stored one; sent = replaced in full (Crypt::encryptString). They are
 * never returned, logged or put in audit metadata; audit rows carry field NAMES only.
 *
 * Live guard (enforced here AND on every driver resolution, see GatewaySettings::assertBootable):
 *  - switching mode to live, or enabling a gateway that is in live mode, needs the live password re-entered in the
 *    same request (a stolen session alone cannot take a gateway live);
 *  - a live + enabled gateway needs live credentials AND a recorded passing sandbox test.
 */
final class GatewaySettingsService
{
    public function __construct(private readonly GatewaySettings $settings, private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data  validated input
     */
    public function update(string $name, array $data, User $actor): PaymentGatewaySetting
    {
        $this->assertEditable($name);
        $env = $this->settings->envBlock($name);

        return DB::transaction(function () use ($name, $data, $actor, $env) {
            $row = PaymentGatewaySetting::query()->where('gateway', $name)->lockForUpdate()->first()
                ?? new PaymentGatewaySetting([
                    'gateway' => $name,
                    // A first save keeps today's behaviour: an .env-registered gateway stays enabled in its .env mode.
                    'enabled' => $this->settings->isEnabled($name),
                    'mode' => $this->settings->mode($name, null, $env),
                ]);
            $wasEnabled = (bool) $row->enabled;
            $wasMode = (string) $row->mode;
            $changed = [];

            foreach (PaymentGatewaySetting::MODES as $mode) {
                $idKey = $mode.'_merchant_id';
                $pwKey = $mode.'_password';
                if (array_key_exists($idKey, $data)) {
                    $new = is_string($data[$idKey]) && trim($data[$idKey]) !== '' ? trim($data[$idKey]) : null;
                    if ($new !== $row->getAttribute($idKey)) {
                        if ($new !== null && ! $this->filled($data, $pwKey)) {
                            throw new GatewaySettingRefused(GatewaySettingRefused::REENTRY_REQUIRED, $pwKey,
                                "Re-enter the {$mode} password when changing the {$mode} merchant id.");
                        }
                        $row->setAttribute($idKey, $new);
                        $changed[] = $idKey;
                    }
                }
                if ($this->filled($data, $pwKey)) {
                    $row->setAttribute($pwKey.'_encrypted', Crypt::encryptString((string) $data[$pwKey]));
                    $changed[] = $pwKey;
                }
            }
            foreach (GatewaySettings::FALLBACK_FIELDS as $field) {
                if (array_key_exists($field, $data)) {
                    $value = $data[$field] === '' ? null : $data[$field];
                    if ((string) $value !== (string) $row->getAttribute($field)) {
                        $changed[] = $field;
                    }
                    $row->setAttribute($field, $value);
                }
            }
            if (array_key_exists('mode', $data) && $data['mode'] !== $wasMode) {
                if ($data['mode'] === PaymentGatewaySetting::MODE_LIVE && ! $this->filled($data, 'live_password')) {
                    throw new GatewaySettingRefused(GatewaySettingRefused::REENTRY_REQUIRED, 'live_password',
                        'Re-enter the live password to switch this gateway to live mode.');
                }
                $row->mode = $data['mode'];
                $changed[] = 'mode';
            }
            if (array_key_exists('enabled', $data) && (bool) $data['enabled'] !== $wasEnabled) {
                $row->enabled = (bool) $data['enabled'];
                $changed[] = 'enabled';
            }

            if ($row->mode === PaymentGatewaySetting::MODE_LIVE && $row->enabled) {
                $this->assertLiveAllowed($name, $row, $data, $env, $wasMode !== $row->mode || ! $wasEnabled);
            }

            $row->save();
            $changed = array_values(array_unique($changed));
            // Field NAMES only, never values (AuditLogger redacts credential-looking keys as a second line of defence).
            $this->audit->record('payment_gateway.updated', 'success', $actor->id, 'payment_gateway', $name, [
                'gateway' => $name, 'fields' => $changed, 'mode' => $row->mode, 'enabled' => (bool) $row->enabled,
            ]);
            DB::afterCommit(fn () => EventListCache::invalidate()); // offered gateways in the public listing may change

            return $row;
        }, attempts: 3);
    }

    /**
     * Sandbox-only, non-charging connection test. Never calls a payment-start endpoint and never uses the live host.
     *
     * @return array{passed: bool, provider_code: string, provider_message: string, checked: string, password_checked: bool}
     */
    public function testConnection(string $name, User $actor): array
    {
        $entry = $this->settings->catalog()[$name] ?? null;
        if ($name === GatewaySettings::FAKE || ! $entry || ! $this->settings->hasDriver($name) || ($entry['test_connection'] ?? null) === null) {
            $this->audit->record('payment_gateway.tested', 'failure', $actor->id, 'payment_gateway', $name, [
                'gateway' => $name, 'mode' => 'sandbox', 'result' => 'not_available',
            ]);
            throw new GatewaySettingRefused(GatewaySettingRefused::TEST_NOT_AVAILABLE, 'gateway',
                'This gateway has no verified non-charging sandbox call, so it cannot be tested (and cannot go live).');
        }
        $creds = $this->settings->sandboxCredentials($name);
        if ($creds['decrypt_failed']) {
            throw new GatewaySettingRefused(GatewaySettingRefused::NEEDS_REENTRY, 'sandbox_password', 'The stored sandbox password must be re-entered.');
        }
        if ($creds['merchant_id'] === null || $creds['password'] === null) {
            throw new GatewaySettingRefused(GatewaySettingRefused::SANDBOX_CREDENTIALS_MISSING, 'sandbox_merchant_id',
                'Enter the sandbox merchant id and password first.');
        }

        $result = match ($entry['test_connection']) {
            'paystation_transaction_status' => $this->testPayStation($name, $entry, $creds['merchant_id']),
        };

        if ($result['passed']) {
            DB::transaction(function () use ($name, $creds) {
                $row = PaymentGatewaySetting::query()->where('gateway', $name)->lockForUpdate()->first()
                    ?? new PaymentGatewaySetting(['gateway' => $name, 'enabled' => $this->settings->isEnabled($name),
                        'mode' => $this->settings->mode($name, null, $this->settings->envBlock($name))]);
                $row->forceFill(['sandbox_test_passed_at' => now(), 'sandbox_tested_merchant_id' => $creds['merchant_id']])->save();
            });
        }
        $this->audit->record('payment_gateway.tested', $result['passed'] ? 'success' : 'failure', $actor->id, 'payment_gateway', $name, [
            'gateway' => $name, 'mode' => 'sandbox', 'result' => $result['passed'] ? 'passed' : 'failed', 'provider_code' => $result['provider_code'],
        ]);

        return $result;
    }

    /**
     * PayStation: POST {sandbox}/transaction-status, header merchantId, a synthetic invoice that can never exist
     * (real invoices are OR-XXXXXXXXXX order codes). Read-only: it asks about a transaction, it cannot start one.
     * It sends no password, so it proves reachability + merchant id acceptance ONLY (owner decision, option a).
     *
     * Pass: status_code 200, or 2001 whose message says "not found" without any auth/merchant/token wording.
     * Anything else fails: PayStation documents 2001 for both "invalid token" and "not found", so an answer that does
     * not clearly say "not found" is never counted as a pass.
     */
    private function testPayStation(string $name, array $entry, string $merchantId): array
    {
        $base = rtrim((string) $entry['sandbox_base_url'], '/');
        $host = parse_url($base, PHP_URL_HOST);
        if (parse_url($base, PHP_URL_SCHEME) !== 'https' || ! in_array($host, $entry['allowed_hosts'] ?? [], true) || $host === ($entry['production_host'] ?? null)) {
            throw new \LogicException("payments.gateways.{$name}.sandbox_base_url must be an https sandbox host.");
        }
        $invoice = 'TKBTEST-'.strtoupper(bin2hex(random_bytes(6)));
        $timeout = max(1, min(60, (int) ($this->settings->row($name)?->timeout_seconds ?? ($this->settings->envBlock($name)['timeout_seconds'] ?? 15))));

        try {
            $res = Http::asForm()->acceptJson()->timeout($timeout)
                ->withHeaders(['merchantId' => $merchantId])
                ->post($base.'/transaction-status', ['invoice_number' => $invoice]);
        } catch (ConnectionException) {
            return $this->result(false, 'unreachable', 'The PayStation sandbox could not be reached.');
        }
        $body = $res->json();
        if (! $res->successful() || ! is_array($body) || ! array_key_exists('status_code', $body)) {
            return $this->result(false, 'http_'.$res->status(), 'Unexpected answer from the PayStation sandbox.');
        }
        $code = substr(preg_replace('/[^A-Za-z0-9_-]/', '', (string) $body['status_code']), 0, 10);
        $message = mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags((string) ($body['message'] ?? '')))), 0, 120);
        $authWords = '/(token|merchant|auth|credential|password|invalid|denied|forbidden|unauthori[sz]ed)/i';
        $passed = $code === '200' || ($code === '2001' && preg_match('/not\s*found/i', $message) && ! preg_match($authWords, $message));

        return $this->result((bool) $passed, $code, $message);
    }

    private function result(bool $passed, string $code, string $message): array
    {
        return ['passed' => $passed, 'provider_code' => $code, 'provider_message' => $message,
            'checked' => 'reachability_and_merchant_id', 'password_checked' => false];
    }

    private function assertEditable(string $name): void
    {
        if ($name === GatewaySettings::FAKE) {
            throw new GatewaySettingRefused(GatewaySettingRefused::NOT_EDITABLE, 'gateway', 'The demo gateway is configured in .env only (Task 20).');
        }
        if (! $this->settings->hasDriver($name)) {
            throw new GatewaySettingRefused(GatewaySettingRefused::SLOT_NOT_AVAILABLE, 'gateway',
                'This gateway is a slot only (not_configured): it has no driver yet, so its settings cannot be saved.');
        }
    }

    private function assertLiveAllowed(string $name, PaymentGatewaySetting $row, array $data, ?array $env, bool $goingLive): void
    {
        if ($goingLive && ! $this->filled($data, 'live_password')) {
            throw new GatewaySettingRefused(GatewaySettingRefused::REENTRY_REQUIRED, 'live_password',
                'Re-enter the live password to enable this gateway in live mode.');
        }
        if (! $row->sandbox_test_passed_at) {
            throw new GatewaySettingRefused(GatewaySettingRefused::LIVE_NEEDS_SANDBOX_TEST, 'mode',
                'Live mode needs a passing sandbox Test connection first.');
        }
        $envLive = $env !== null && $this->settings->envMode($name, $env) === PaymentGatewaySetting::MODE_LIVE;
        $merchant = trim((string) $row->live_merchant_id) !== '' || ($envLive && trim((string) ($env['merchant_id'] ?? '')) !== '');
        $password = (string) $row->live_password_encrypted !== '' || ($envLive && (string) ($env['password'] ?? '') !== '');
        if (! $merchant || ! $password) {
            throw new GatewaySettingRefused(GatewaySettingRefused::LIVE_CREDENTIALS_MISSING, 'live_merchant_id',
                'Enter the live merchant id and live password before enabling live mode.');
        }
    }

    private function filled(array $data, string $key): bool
    {
        return isset($data[$key]) && is_string($data[$key]) && $data[$key] !== '';
    }
}
