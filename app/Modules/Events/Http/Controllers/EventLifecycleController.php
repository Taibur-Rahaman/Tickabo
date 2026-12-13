<?php

namespace App\Modules\Events\Http\Controllers;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Services\EventLifecycleService;
use App\Modules\Events\Services\OrganizerEventAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** PATCH / publish / unpublish / cancel for an organizer's own event. */
final class EventLifecycleController
{
    public function __construct(private readonly OrganizerEventAccess $access, private readonly EventLifecycleService $lifecycle) {}

    public function update(Request $request, string $event): JsonResponse
    {
        $model = $this->access->event($request->user(), $event, 'events.update', 'event.update');
        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:200'],
            // Brief H, H-F1b: the event description; null clears it. Optional — an event never
            // fails validation for lacking a description.
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'venue' => ['sometimes', 'nullable', 'string', 'max:200'],
            'timezone' => ['sometimes', 'required', 'timezone:all'],
            'starts_at' => ['sometimes', 'required', 'date'],
            'ends_at' => ['sometimes', 'required', 'date'],
            // Task 16 (OD-032): validation grace after ends_at, in minutes.
            'validation_grace_minutes' => ['sometimes', 'required', 'integer', 'min:0', 'max:'.Event::MAX_VALIDATION_GRACE_MINUTES],
            // OD-046: public discovery category; null clears it.
            'category' => ['sometimes', 'nullable', 'string', Rule::in(Event::CATEGORIES)],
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
            // Brief H, H-F1b: the stored description (null when none).
            'description' => $e->description,
            'venue' => $e->venue,
            'timezone' => $e->timezone,
            'starts_at' => $e->starts_at?->toIso8601ZuluString(),
            'ends_at' => $e->ends_at?->toIso8601ZuluString(),
            'validation_grace_minutes' => $e->validation_grace_minutes,
            'validation_cutoff_at' => $e->validationCutoff()?->toIso8601ZuluString(),
            'category' => $e->category,
            'status' => $e->status,
        ];
    }
}
