<?php

namespace App\Modules\Events\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Services\AccessControl;
use App\Support\Utc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate as Authz;
use Illuminate\Validation\Rule;

final class OrganizerEventController
{
    public function __construct(private readonly AccessControl $access, private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $scope = $this->access->organizerScope($request->user(), 'events.view');
        $query = Event::query()->latest();
        if ($scope !== null) {
            $query->whereIn('organizer_id', $scope); // empty scope => empty result, never "all"
        }

        return response()->json(['data' => $query->limit(100)->get()->map(fn (Event $e) => $this->present($e))]);
    }

    public function show(Request $request, string $event): JsonResponse
    {
        abort_unless(\Illuminate\Support\Str::isUuid($event), 404);
        $model = Event::query()->findOrFail($event);
        Authz::authorize('view', $model);

        return response()->json(['data' => $this->present($model)]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'organizer_id' => ['required', 'uuid'],
            'title' => ['required', 'string', 'max:200'],
            'venue' => ['nullable', 'string', 'max:200'],
            'timezone' => ['nullable', 'timezone:all'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            // Task 16 (OD-032): minutes after ends_at that tickets still validate. Default 120.
            'validation_grace_minutes' => ['nullable', 'integer', 'min:0', 'max:'.Event::MAX_VALIDATION_GRACE_MINUTES],
            // OD-046: public discovery category (optional).
            'category' => ['nullable', 'string', Rule::in(Event::CATEGORIES)],
        ]);
        Authz::authorize('create', [Event::class, $data['organizer_id']]);

        $event = Event::create([
            'organizer_id' => $data['organizer_id'],
            'title' => $data['title'],
            'venue' => $data['venue'] ?? null,
            'timezone' => $data['timezone'] ?? 'Asia/Dhaka',
            'starts_at' => Utc::parse($data['starts_at']),
            'ends_at' => Utc::parse($data['ends_at']),
            'validation_grace_minutes' => $data['validation_grace_minutes'] ?? Event::DEFAULT_VALIDATION_GRACE_MINUTES,
            'category' => $data['category'] ?? null,
            'status' => Event::STATUS_DRAFT, // publication workflow is OD-017
            'created_by' => $request->user()->id,
        ]);
        $this->audit->record('event.created', 'success', $request->user()->id, 'event', $event->id, ['organizer_id' => $event->organizer_id]);

        return response()->json(['data' => $this->present($event)], 201);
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
            'starts_at' => $e->starts_at?->toIso8601String(),
            'ends_at' => $e->ends_at?->toIso8601String(),
            'validation_grace_minutes' => $e->validation_grace_minutes,
            'validation_cutoff_at' => $e->validationCutoff()?->toIso8601String(),
            'category' => $e->category,
            'status' => $e->status,
        ];
    }
}
