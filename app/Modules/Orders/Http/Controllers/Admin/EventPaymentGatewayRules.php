<?php

namespace App\Modules\Orders\Http\Controllers\Admin;

use App\Modules\Events\Models\Event;
use App\Modules\Orders\Services\EventGatewaySelection;
use Illuminate\Http\Request;

/** Task 27: request rules and response shape shared by the organizer and Super Admin event-gateway endpoints. */
final class EventPaymentGatewayRules
{
    /** @return array{gateways: list<string>} */
    public static function validate(Request $request): array
    {
        $data = $request->validate([
            'gateways' => ['present', 'array', 'max:20'],
            'gateways.*' => ['string', 'distinct', 'regex:/^[a-z][a-z0-9_-]{0,29}$/'],
        ]);

        return ['gateways' => array_values($data['gateways'])];
    }

    public static function present(EventGatewaySelection $selection, Event $event): array
    {
        return [
            'event_id' => $event->id,
            'selected' => $selection->present($selection->stored($event)),   // as saved for this event
            'offered' => $selection->present($selection->offered($event)),   // what checkout shows right now
        ];
    }
}
