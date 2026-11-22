<?php

namespace App\Modules\Events\Http\Controllers;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Services\EventLifecycleService;
use App\Modules\Events\Services\OrganizerEventAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** PATCH / publish / unpublish / cancel for an organizer's own event. */
final class EventLifecycleController
{
    public function __construct(private readonly OrganizerEventAccess $access, private readonly EventLifecycleService $lifecycle) {}

    public function update(Request $request, string $event): JsonResponse
    {
        $model = $this->access->event($request->user(), $event, 'events.update', 'event.update');
        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:200'],
            'venue' => ['sometimes', 'nullable', 'string', 'max:200'],
            'timezone' => ['sometimes', 'required', 'timezone:all'],
            'starts_at' => ['sometimes', 'required', 'date'],
            'ends_at' => ['sometimes', 'required', 'date'],
        ]);

        return response()->json(['data' => $this->present($this->lifecycle->update($model, $request->user(), $data))]);
    }

    public function publish(Request $request, string $event): JsonResponse
    {
        $model = $this->access->event($request->user(), $event, 'events.update', 'event.publish');

        return response()->json(['data' => $this->present($this->lifecycle->publish($model, $request->user()))]);
    }

    public function unpublish(Request $request, string $event): JsonResponse
    {
        $model = $this->access->event($request->user(), $event, 'events.update', 'event.unpublish');

        return response()->json(['data' => $this->present($this->lifecycle->unpublish($model, $request->user()))]);
    }

    public function cancel(Request $request, string $event): JsonResponse
    {
        $model = $this->access->event($request->user(), $event, 'events.update', 'event.cancel');
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        return response()->json(['data' => $this->present($this->lifecycle->cancel($model, $request->user(), $data['reason'] ?? null))]);
    }

    private function present(Event $e): array
    {
        return [
            'id' => $e->id,
            'public_code' => $e->public_code,
            'organizer_id' => $e->organizer_id,
            'title' => $e->title,
            'venue' => $e->venue,
            'timezone' => $e->timezone,
            'starts_at' => $e->starts_at?->toIso8601ZuluString(),
            'ends_at' => $e->ends_at?->toIso8601ZuluString(),
            'status' => $e->status,
        ];
    }
}
