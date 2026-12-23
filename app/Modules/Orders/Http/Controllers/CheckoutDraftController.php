<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Events\Models\Event;
use App\Modules\Orders\Services\CheckoutDraftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Brief N item 5: POST /api/checkout-drafts — the checkout page's debounced draft-lead capture.
 * Public but rate limited (throttle:checkout-drafts); writes only, returns no personal data.
 *
 * ALLOW-LIST ONLY: session token, event id, name, phone, email, category/qty, locale. Card or
 * payment fields are never read, validated or stored — payment happens on the gateway's page,
 * and anything extra in the body is dropped by validation before the service sees it.
 */
final class CheckoutDraftController
{
    public function __construct(private readonly CheckoutDraftService $drafts) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'session_token' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{16,128}$/'],
            'event_id' => ['required', 'uuid'],
            'name' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:20'],
            // Half-typed addresses are the point of a draft: no email-format rule here.
            'email' => ['nullable', 'string', 'max:255'],
            'locale' => ['nullable', 'string', 'in:en,bn'],
            'items' => ['nullable', 'array', 'max:20'],
            'items.*.ticket_type_id' => ['required', 'uuid'],
            'items.*.quantity' => ['required', 'integer', 'min:0', 'max:100'],
        ]);
        // Published events only, like the checkout page itself; anything else looks like no event.
        $event = Event::query()->where('id', $data['event_id'])
            ->where('status', Event::STATUS_PUBLISHED)->first();
        if ($event === null) {
            return response()->json(['message' => 'Event not found.'], 404);
        }
        $draft = $this->drafts->capture($data['session_token'], $event, $data);

        return response()->json(['data' => [
            'stored' => $draft !== null,
            'status' => $draft?->status,
        ]], 200, ['Cache-Control' => 'no-store, private']);
    }
}
