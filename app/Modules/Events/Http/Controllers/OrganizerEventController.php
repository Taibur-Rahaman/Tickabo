<?php

namespace App\Modules\Events\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventApprovalRequest;
use App\Modules\Events\Services\EventAdminCreated;
use App\Modules\Events\Services\EventApprovalFiling;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Marketplace\Artwork\ArtworkStore;
use App\Support\Utc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate as Authz;
use Illuminate\Validation\Rule;

final class OrganizerEventController
{
    public function __construct(private readonly AccessControl $access, private readonly AuditLogger $audit, private readonly EventApprovalFiling $filing, private readonly EventAdminCreated $adminCreated) {}

    public function index(Request $request): JsonResponse
    {
        $scope = $this->access->organizerScope($request->user(), 'events.view');
        $query = Event::query()->with(['approvalRequests', 'ticketTypes'])->latest();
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
            // Brief H, H-F1b: the event description the public page renders (H-F1). Optional:
            // blank (or absent) stores null, so the page renders no description section.
            'description' => ['nullable', 'string', 'max:5000'],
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

        // Phase 3.1 (OD-037): creating the event files its approval request at once, so the
        // admin queue is never empty while a draft waits. Admin-created events are exempt —
        // the approver does not request approval from themselves (same rule as publish()).
        $creator = $request->user();
        $event = DB::transaction(function () use ($data, $creator) {
            $created = Event::create([
                'organizer_id' => $data['organizer_id'],
                'title' => $data['title'],
                // Brief H, H-F1b: trim; a blank description stores null, never whitespace.
                'description' => isset($data['description']) && trim($data['description']) !== '' ? trim($data['description']) : null,
                'venue' => $data['venue'] ?? null,
                'timezone' => $data['timezone'] ?? 'Asia/Dhaka',
                'starts_at' => Utc::parse($data['starts_at']),
                'ends_at' => Utc::parse($data['ends_at']),
                'validation_grace_minutes' => $data['validation_grace_minutes'] ?? Event::DEFAULT_VALIDATION_GRACE_MINUTES,
                'category' => $data['category'] ?? null,
                'status' => Event::STATUS_DRAFT, // publication workflow is OD-017
                'created_by' => $creator->id,
            ]);
            if (! $this->access->isSuperAdmin($creator) && ! $this->access->hasRole($creator, Role::ADMIN)) {
                $this->filing->fileFor($created, $creator);
            }

            return $created;
        });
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
            // Brief H, H-F1b: the stored description (null when none), so the dashboard can
            // prefill the edit field on the event page.
            'description' => $e->description,
            'venue' => $e->venue,
            'timezone' => $e->timezone,
            'starts_at' => $e->starts_at?->toIso8601String(),
            'ends_at' => $e->ends_at?->toIso8601String(),
            'validation_grace_minutes' => $e->validation_grace_minutes,
            'validation_cutoff_at' => $e->validationCutoff()?->toIso8601String(),
            'category' => $e->category,
            'status' => $e->status,
            // Brief F point 2: the card cover — the event's own header artwork, but only once
            // the event is published: the public artwork URL 404s for drafts, so a draft
            // always gets the placeholder tile. (Organizer-uploaded, inside the event.)
            'artwork_header_url' => $e->isPublished() && $e->artwork_header_path
                ? ArtworkStore::url($e->public_code, 'header', $e->artwork_header_path)
                : null,
            // Brief F point 2: ticket info on every card — price range, ticket types,
            // capacity, tickets sold — all already in the database, no new endpoint.
            'ticket_summary' => $this->ticketSummary($e),
            // MISMATCH-047: the dashboard decides which publish control to show from this —
            // the open request when one exists, else the most recent one, else null. No new
            // endpoint: the organizer reads it from the event list they already load.
            // admin_created uses the same rule as the publish gate, so the dashboard can
            // offer Publish for admin-created drafts, which never file a request.
            'approval_request' => $this->approvalRequest($e),
            'admin_created' => $this->adminCreated->isAdminCreated($e),
        ];
    }

    /** Price range, type names, capacity and tickets sold for one event's card. */
    private function ticketSummary(Event $e): array
    {
        $types = $e->ticketTypes ?? collect();
        $prices = $types->pluck('price_minor');

        return [
            'types' => $types->pluck('name')->all(),
            'price_min_minor' => $prices->isEmpty() ? null : (int) $prices->min(),
            'price_max_minor' => $prices->isEmpty() ? null : (int) $prices->max(),
            'capacity' => (int) $types->sum('total_quantity'),
            'sold' => (int) $types->sum('sold_quantity'),
        ];
    }

    /** @return array{id: string, status: string, created_at: ?string}|null */
    private function approvalRequest(Event $e): ?array
    {
        /** @var \Illuminate\Database\Eloquent\Collection<int, EventApprovalRequest> $requests */
        $requests = $e->approvalRequests;
        $row = $requests->firstWhere('status', EventApprovalRequest::STATUS_PENDING)
            ?? $requests->sortByDesc('created_at')->first();
        if ($row === null) {
            return null;
        }

        return [
            'id' => $row->id,
            'status' => $row->status,
            'created_at' => $row->created_at?->toIso8601String(),
        ];
    }
}
