<?php

namespace App\Modules\Orders\Http\Controllers\Admin;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Identity\Services\PanelNavigation;
use App\Modules\Orders\Models\PaymentGatewaySetting;
use App\Modules\Orders\Payments\GatewaySettingRefused;
use App\Modules\Orders\Payments\GatewaySettings;
use App\Modules\Orders\Services\EventGatewaySelection;
use App\Modules\Orders\Services\GatewaySettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Task 27 (OD-034): the generic payment-gateway panel. SUPER ADMIN ONLY (Role::SUPER_ADMIN, platform scope): an
 * Admin permission grant is not enough and no new permission exists. Everyone else gets 403 and an audit row.
 *
 * Responses carry booleans about credentials (password_configured, password_source, ...), never a password, an
 * encrypted blob or a full merchant id.
 *
 *  GET  /api/admin/payment-gateways                         every known gateway (catalog + fake when registered)
 *  GET  /api/admin/payment-gateways/{gateway}               one gateway, with per-mode flags
 *  PUT  /api/admin/payment-gateways/{gateway}               save settings; passwords write-only; live guard
 *  POST /api/admin/payment-gateways/{gateway}/test-connection  sandbox-only, non-charging check
 *  POST /api/admin/payment-gateways/{gateway}/test-connection-live  live-only, non-charging check (Brief F 17b)
 *  PUT  /api/admin/events/{event}/payment-gateways          set any event's offered gateways
 *  GET  /admin/payment-gateways                             the page shell (no data, signs in via the API)
 */
final class PaymentGatewayAdminController
{
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; "
        ."connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function __construct(
        private readonly AccessControl $access,
        private readonly AuditLogger $audit,
        private readonly GatewaySettings $settings,
        private readonly GatewaySettingsService $service,
        private readonly EventGatewaySelection $selection,
        private readonly PanelNavigation $nav,
    ) {}

    public function page(Request $request): Response
    {
        // Phase 3.6 (OD-037): the shell stays public and data-free. A request that carries a signed-in
        // Super Admin's or Admin's bearer token (the page script sends one after sign-in) also gets the admin nav.
        $navArea = $this->nav->areaFor($request->user('sanctum'), [PanelNavigation::ADMIN]);

        return response()->view('admin-payment-gateways', ['apiBase' => rtrim(url('/api'), '/'), 'navArea' => $navArea])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => $navArea === null ? 'no-cache' : 'no-store, private',
            'Vary' => 'Authorization',
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'list')) {
            return $denied;
        }

        return response()->json(['data' => array_map(fn ($k) => $this->settings->describe($k), $this->known())]);
    }

    public function show(Request $request, string $gateway): JsonResponse
    {
        if ($denied = $this->deny($request, 'show')) {
            return $denied;
        }
        abort_unless(in_array($gateway, $this->known(), true), 404);

        return response()->json(['data' => $this->settings->describe($gateway, true)]);
    }

    public function update(Request $request, string $gateway): JsonResponse
    {
        if ($denied = $this->deny($request, 'update')) {
            return $denied;
        }
        abort_unless(in_array($gateway, $this->known(), true), 404);
        $data = $request->validate([
            // The mode picks the provider's fixed host from config; hosts are never accepted from the panel.
            'base_url' => ['prohibited'],
            'allowed_hosts' => ['prohibited'],
            'production_host' => ['prohibited'],
            'enabled' => ['sometimes', 'boolean'],
            'mode' => ['sometimes', 'string', Rule::in(PaymentGatewaySetting::MODES)],
            'charge_percent' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'customer_pays_charge' => ['sometimes', 'nullable', 'boolean'],
            'timeout_seconds' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:60'],
            'sandbox_merchant_id' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9._@-]+$/'],
            'live_merchant_id' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9._@-]+$/'],
            'sandbox_password' => ['sometimes', 'nullable', 'string', 'max:200'],
            'live_password' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);

        try {
            $this->service->update($gateway, $data, $request->user());
        } catch (GatewaySettingRefused $e) {
            return $this->refused($e);
        }

        return response()->json(['data' => $this->settings->describe($gateway, true)]);
    }

    public function testConnection(Request $request, string $gateway): JsonResponse
    {
        if ($denied = $this->deny($request, 'test')) {
            return $denied;
        }
        abort_unless(in_array($gateway, $this->known(), true), 404);

        try {
            $result = $this->service->testConnection($gateway, $request->user());
        } catch (GatewaySettingRefused $e) {
            return $this->refused($e);
        }
        if (! $result['passed']) {
            return response()->json(['message' => 'Connection test failed.', 'reason' => 'test_failed', 'data' => $result], 422);
        }

        return response()->json(['data' => $result + ['gateway' => $this->settings->describe($gateway)]]);
    }

    /**
     * Brief F point 17(b): the LIVE connection test. Same Super Admin gate and rate limit as the sandbox
     * test. Read-only merchant validation against the live host; it never charges anything, never checks
     * the password, and never flips the mode.
     */
    public function testLiveConnection(Request $request, string $gateway): JsonResponse
    {
        if ($denied = $this->deny($request, 'test')) {
            return $denied;
        }
        abort_unless(in_array($gateway, $this->known(), true), 404);

        try {
            $result = $this->service->testLiveConnection($gateway, $request->user());
        } catch (GatewaySettingRefused $e) {
            return $this->refused($e);
        }
        if (! $result['passed']) {
            return response()->json(['message' => 'Live connection test failed.', 'reason' => 'test_failed', 'data' => $result], 422);
        }

        return response()->json(['data' => $result + ['gateway' => $this->settings->describe($gateway)]]);
    }

    public function eventGateways(Request $request, string $event): JsonResponse
    {
        if ($denied = $this->deny($request, 'event_gateways')) {
            return $denied;
        }
        abort_unless(Str::isUuid($event), 404);
        $model = Event::query()->findOrFail($event);
        $data = EventPaymentGatewayRules::validate($request);
        $result = $this->selection->replace($model, $data['gateways'], $request->user());

        return response()->json(['data' => EventPaymentGatewayRules::present($this->selection, $model) + [
            'added' => $result['added'], 'removed' => $result['removed'],
        ]]);
    }

    /** @return list<string> */
    private function known(): array
    {
        $keys = array_keys($this->settings->catalog());
        if (is_array(config('tickabo.payments.drivers.'.GatewaySettings::FAKE))) {
            $keys[] = GatewaySettings::FAKE;
        }

        return $keys;
    }

    private function deny(Request $request, string $action): ?JsonResponse
    {
        $user = $request->user();
        if ($this->access->isSuperAdmin($user)) {
            return null;
        }
        $this->audit->record('admin.payment_gateways', 'denied', $user->id, 'payment_gateway', null, [
            'reason' => 'super_admin_required', 'action' => $action,
        ]);

        return response()->json(['message' => 'Forbidden.'], 403);
    }

    private function refused(GatewaySettingRefused $e): JsonResponse
    {
        return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason, 'errors' => [$e->field => [$e->getMessage()]]], 422);
    }
}
