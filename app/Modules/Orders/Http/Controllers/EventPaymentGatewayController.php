<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Events\Models\Event;
use App\Modules\Orders\Http\Controllers\Admin\EventPaymentGatewayRules;
use App\Modules\Orders\Payments\GatewaySettings;
use App\Modules\Orders\Services\EventGatewaySelection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate as Authz;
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
    public function __construct(private readonly EventGatewaySelection $selection, private readonly GatewaySettings $settings) {}

    public function show(Request $request, string $event): JsonResponse
    {
        $model = $this->event($event, 'view');

        return response()->json(['data' => EventPaymentGatewayRules::present($this->selection, $model) + [
            'available' => $this->selection->present($this->settings->selectable()),
        ]]);
    }

    public function update(Request $request, string $event): JsonResponse
    {
        $model = $this->event($event, 'update');
        $data = EventPaymentGatewayRules::validate($request);
        $result = $this->selection->replace($model, $data['gateways'], $request->user());

        return response()->json(['data' => EventPaymentGatewayRules::present($this->selection, $model) + [
            'available' => $this->selection->present($this->settings->selectable()),
            'added' => $result['added'], 'removed' => $result['removed'],
        ]]);
    }

    private function event(string $id, string $ability): Event
    {
        abort_unless(Str::isUuid($id), 404);
        $model = Event::query()->findOrFail($id);
        Authz::authorize($ability, $model);

        return $model;
    }
}
