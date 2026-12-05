<?php

namespace App\Modules\Events\Http\Controllers\Admin;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\PlatformSetting;
use App\Modules\Identity\Services\AccessControl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 3.1 (OD-037): the event-opening fee setting. SUPER ADMIN ONLY (Role::SUPER_ADMIN,
 * platform scope): an Admin permission grant is not enough, same rule as the payment-gateway
 * panel. Everyone else gets 403 and an audit row. The fee is never shown on any public page.
 *
 *  GET /api/admin/platform-settings        the current fee (default 0)
 *  PUT /api/admin/platform-settings        set the fee (integer taka, >= 0); changes audited
 */
final class PlatformSettingAdminController
{
    public function __construct(
        private readonly AccessControl $access,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'list')) {
            return $denied;
        }

        // Phase 4 admin panel (Brief B §3A): the platform fee % rides along READ-ONLY. It is config/env
        // (PLATFORM_FEE_PERCENT), not a setting: nothing here or in update() can change it.
        return response()->json(['data' => [
            'event_opening_fee_bdt' => PlatformSetting::feeBdt(),
            'platform_fee_percent' => (float) config('tickabo.payments.platform_fee_percent', 10),
            'platform_fee_editable' => false,
        ]]);
    }

    public function update(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'update')) {
            return $denied;
        }
        $data = $request->validate([
            'event_opening_fee_bdt' => ['required', 'integer', 'min:0', 'max:100000000'],
        ]);
        $previous = PlatformSetting::feeBdt();
        PlatformSetting::query()->updateOrCreate(
            ['key' => PlatformSetting::FEE_KEY],
            ['value' => (string) $data['event_opening_fee_bdt']],
        );
        $this->audit->record('platform_setting.updated', 'success', $request->user()->id, 'platform_setting', null, [
            'key' => PlatformSetting::FEE_KEY,
            'previous_bdt' => $previous,
            'value_bdt' => $data['event_opening_fee_bdt'],
        ]);

        return response()->json(['data' => ['event_opening_fee_bdt' => PlatformSetting::feeBdt()]]);
    }

    private function deny(Request $request, string $action): ?JsonResponse
    {
        $user = $request->user();
        if ($this->access->isSuperAdmin($user)) {
            return null;
        }
        $this->audit->record('platform_setting', 'denied', $user->id, 'platform_setting', null, [
            'reason' => 'super_admin_required', 'action' => $action,
        ]);

        return response()->json(['message' => 'Forbidden.'], 403);
    }
}
