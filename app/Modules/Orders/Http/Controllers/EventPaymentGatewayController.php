<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Events\Models\Event;
use App\Modules\Orders\Http\Controllers\Admin\EventPaymentGatewayRules;
use App\Modules\Orders\Payments\GatewaySettings;
use App\Modules\Orders\Services\EventGatewaySelection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Modules\Identity\Services\AccessControl;
use Illuminate\Support\Str;

/**
 * Task 27 (OD-034): the event's own organizer picks which globally configured + enabled gateways the event offers.
 * Another organizer's event answers 404 (EventPolicy, denyAsNotFound). API only; Task 25 builds the page.
 *
 *  GET /api/organizer/events/{event}/payment-gateways
 *  PUT /api/organizer/events/{event}/payment-gateways   {"gateways": ["paystation"]}  (empty list = no paid checkout)
 */
final class EventPaymentGatewayController
{
    public function __construct(private readonly EventGatewaySelection $selection, private readonly GatewaySettings $settings, private readonly AccessControl $access) {}

    public function show(Request $request, string $event): JsonResponse
    {
        $model = $this->event($request, $event, 'events.view');

        return response()->json(['data' => EventPaymentGatewayRules::present($this->selection, $model) + [
            'available' => $this->selection->present($this->settings->selectable()),
        ]]);
    }

    public function update(Request $request, string $event): JsonResponse
    {
        $model = $this->event($request, $event, 'events.update');
        $data = EventPaymentGatewayRules::validate($request);
        $result = $this->selection->replace($model, $data['gateways'], $request->user());

        return response()->json(['data' => EventPaymentGatewayRules::present($this->selection, $model) + [
            'available' => $this->selection->present($this->settings->selectable()),
            'added' => $result['added'], 'removed' => $result['removed'],
        ]]);
    }

    private function event(Request $request, string $id, string $permission): Event
    {
        abort_unless(Str::isUuid($id), 404);
        $model = Event::query()->findOrFail($id);
        // Brief N2 A: the event owner (organizer scope), a platform grant, or a Super
        // Admin may view; updating needs events.update in the same scope. Anyone else
        // gets a clear 403, not a silent not-found.
        $user = $request->user();
        $allowed = $this->access->can($user, $permission, $model->organizer_id)
            || ($permission === 'events.view' && $this->access->can($user, 'orders.view', $model->organizer_id));
        abort_unless($allowed, 404); // another organizer's event stays hidden

        return $model;
    }
}
