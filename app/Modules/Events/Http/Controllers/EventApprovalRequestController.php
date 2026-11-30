<?php

namespace App\Modules\Events\Http\Controllers;

use App\Modules\Events\Models\EventApprovalRequest;
use App\Modules\Events\Services\EventApprovalFiling;
use App\Modules\Events\Services\OrganizerEventAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Phase 3.1 (OD-037): the organizer's side of the event-approval flow. The organizer
 * requests approval for one of their own draft events; the fee is snapshotted from the
 * platform setting at request time (default 0 — the amount is TBD by the admin). One open
 * request per event; a second open request is 409. Published events cannot be requested.
 * The fee is shown ONLY here (own requests) and to admins — never on any public page.
 *
 *  POST /api/organizer/events/{event}/approval-request   request approval (own draft only)
 *  GET  /api/organizer/events/{event}/approval-request   own latest request + status
 */
final class EventApprovalRequestController
{
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self'; "
        ."connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function __construct(
        private readonly OrganizerEventAccess $access,
        private readonly EventApprovalFiling $filing,
    ) {}

    /** One small shell: request-approval form + the current request status. No data in the page. */
    public function page(string $event): Response
    {
        return response()->view('event-approval', [
            'apiBase' => rtrim(url('/api'), '/'),
            'eventId' => $event,
        ])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-cache, no-store',
        ]);
    }

    public function store(Request $request, string $event): JsonResponse
    {
        $model = $this->access->event($request->user(), $event, 'events.update', 'event.approval.request');
        // MISMATCH-047: creating the event already files a request, so this endpoint is now
        // the re-request path (after a rejection). The filing itself lives in the shared
        // EventApprovalFiling service; a still-open request answers 409 here, as before.
        ['request' => $created, 'created' => $wasCreated] = $this->filing->fileFor($model, $request->user());
        if (! $wasCreated) {
            return response()->json(['message' => 'This event already has an open approval request.'], 409);
        }

        return response()->json(['data' => $this->row($created)], 201);
    }

    public function show(Request $request, string $event): JsonResponse
    {
        $model = $this->access->event($request->user(), $event, 'events.update', 'event.approval.show');
        $latest = EventApprovalRequest::query()->where('event_id', $model->id)
            ->latest()->first();

        return response()->json(['data' => $latest !== null ? $this->row($latest) : null]);
    }

    /** @return array<string, mixed> */
    private function row(EventApprovalRequest $r): array
    {
        return [
            'id' => $r->id,
            'event_id' => $r->event_id,
            'organizer_id' => $r->organizer_id,
            'status' => $r->status,
            'fee_amount_bdt' => $r->fee_amount_bdt,
            'fee_paid_at' => $r->fee_paid_at?->toIso8601String(),
            'fee_payment_note' => $r->fee_payment_note,
            'review_reason' => $r->review_reason,
            'reviewed_by' => $r->reviewed_by,
            'created_at' => $r->created_at?->toIso8601String(),
            'updated_at' => $r->updated_at?->toIso8601String(),
        ];
    }
}
