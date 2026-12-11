<?php

namespace App\Modules\Events\Http\Controllers\Admin;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Orders\Services\PlatformFeeResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Brief F point 16: the per-event platform-fee discount. SUPER ADMIN ONLY (Role::SUPER_ADMIN, platform
 * scope): the same rule as the platform-settings and payment-gateway panels. Everyone else gets 403 and an
 * audit row. The discount is admin-panel only — it never appears in any public response (public and
 * organizer event presenters carry no fee fields).
 *
 *  GET /api/admin/events/{event}/platform-fee   the event's discount + effective fee
 *  PUT /api/admin/events/{event}/platform-fee   set a discounted percent OR a fixed amount off (not both);
 *                                                both empty clears the discount back to the default 10%
 *  GET /api/admin/events/platform-fee-discounts  Brief G item 17 (§K1): every event currently on
 *                                                discount (event + discounted fee % or fixed amount off),
 *                                                with a total count — the fee page's "Discounted events" list.
 */
final class EventPlatformFeeAdminController
{
    public function __construct(
        private readonly AccessControl $access,
        private readonly AuditLogger $audit,
        private readonly PlatformFeeResolver $fees,
    ) {}

    /**
     * Brief G item 17 (§K1): the discounted-events list for the bottom of the fee page. Computed from
     * stored data only — never hardcoded. Same Super Admin gate as show/update; the list never appears
     * on any public page (it is an admin API, and the fee page renders it only for Super Admins).
     */
    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'index')) {
            return $denied;
        }
        // The same "has a discount" rule as PlatformFeeResolver::hasDiscount: a stored percent override
        // (even 0%, which makes the event fee-free) or a fixed amount off greater than zero.
        $events = Event::query()
            ->whereNotNull('platform_fee_percent_override')
            ->orWhere('platform_fee_discount_amount_minor', '>', 0)
            ->orderBy('title')
            ->get();

        return response()->json([
            'data' => $events->map(fn (Event $event) => $this->present($event))->values()->all(),
            'total' => $events->count(),
        ]);
    }

    public function show(Request $request, string $event): JsonResponse
    {
        if ($denied = $this->deny($request, 'show')) {
            return $denied;
        }
        $model = $this->find($event);

        return response()->json(['data' => $this->present($model)]);
    }

    public function update(Request $request, string $event): JsonResponse
    {
        if ($denied = $this->deny($request, 'update')) {
            return $denied;
        }
        $model = $this->find($event);
        $default = $this->fees->defaultFeePercent();
        $data = $request->validate([
            // A discounted percent only: never above the default (a discount never raises the fee).
            'platform_fee_percent_override' => ['nullable', 'numeric', 'min:0', 'max:'.$default],
            // A fixed amount off the fee, in minor units (৳ × 100). The fee itself floors at zero.
            'platform_fee_discount_amount_minor' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
        ]);
        $override = $data['platform_fee_percent_override'] ?? null;
        $discount = $data['platform_fee_discount_amount_minor'] ?? null;
        if ($override !== null && $discount !== null) {
            throw ValidationException::withMessages([
                'platform_fee_discount_amount_minor' => 'Set either a discounted percent or a fixed amount off — not both.',
            ]);
        }

        $previous = $this->present($model);
        $model->forceFill([
            'platform_fee_percent_override' => $override !== null ? (float) $override : null,
            'platform_fee_discount_amount_minor' => $discount,
        ])->save();
        $this->audit->record('event.platform_fee_discount', 'success', $request->user()->id, 'event', $model->id, [
            'event_code' => $model->public_code,
            'previous_percent_override' => $previous['platform_fee_percent_override'],
            'previous_discount_amount_minor' => $previous['platform_fee_discount_amount_minor'],
            'platform_fee_percent_override' => $override !== null ? (float) $override : null,
            'platform_fee_discount_amount_minor' => $discount,
            'effective_fee_percent' => $this->fees->effectiveFeePercent($model->fresh()),
        ]);

        return response()->json(['data' => $this->present($model->fresh())]);
    }

    /** @return array<string, mixed> */
    private function present(Event $event): array
    {
        return [
            'event_id' => $event->id,
            'event_code' => $event->public_code,
            'event_title' => $event->title,
            'organizer_id' => $event->organizer_id,
            'default_fee_percent' => $this->fees->defaultFeePercent(),
            'platform_fee_percent_override' => $event->platform_fee_percent_override !== null
                ? (float) $event->platform_fee_percent_override : null,
            'platform_fee_discount_amount_minor' => $event->platform_fee_discount_amount_minor !== null
                ? (int) $event->platform_fee_discount_amount_minor : null,
            'effective_fee_percent' => $this->fees->effectiveFeePercent($event),
            'has_discount' => $this->fees->hasDiscount($event),
        ];
    }

    private function find(string $event): Event
    {
        abort_unless(Str::isUuid($event), 404);

        return Event::query()->findOrFail($event);
    }

    private function deny(Request $request, string $action): ?JsonResponse
    {
        $user = $request->user();
        if ($this->access->isSuperAdmin($user)) {
            return null;
        }
        $this->audit->record('event.platform_fee_discount', 'denied', $user->id, 'event', null, [
            'reason' => 'super_admin_required', 'action' => $action,
        ]);

        return response()->json(['message' => 'Forbidden.'], 403);
    }
}
