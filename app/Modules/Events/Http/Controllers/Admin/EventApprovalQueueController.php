<?php

namespace App\Modules\Events\Http\Controllers\Admin;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventApprovalRequest;
use App\Modules\Identity\Models\Organizer;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Identity\Services\PanelNavigation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Phase 3.1 (OD-037): admin queue for event-approval requests. Super Admin, or an Admin
 * with an `events.approval` grant. The fee is paid manually (sorted by talking); the admin
 * records the payment here (bKash TrxID or "cash/manual"), then approves. Approval requires
 * the fee to be recorded when the fee is > 0; a 0-fee request may be approved directly.
 * Only then can the organizer publish the event. All four decisions are audited with
 * literal action strings and appear in the organizer history feed (approvals group).
 *
 *  GET  /api/admin/event-approval-requests                          pending first
 *  POST /api/admin/event-approval-requests/{id}/record-payment     sets fee_paid_at + note, stays pending
 *  POST /api/admin/event-approval-requests/{id}/approve            fee > 0 requires fee_paid_at
 *  POST /api/admin/event-approval-requests/{id}/reject             requires a reason
 */
final class EventApprovalQueueController
{
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self'; "
        ."connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function __construct(
        private readonly AccessControl $access,
        private readonly AuditLogger $audit,
        private readonly PanelNavigation $nav,
    ) {}

    /** Admin queue shell: list requests with record-payment / approve / reject. No data in the page. */
    public function page(Request $request): Response
    {
        // Brief N2 E: same admin console as payment-gateways/dashboard — sidebar +
        // topbar render only for a signed-in admin ($navArea), never for anyone else.
        $navArea = $this->nav->areaFor($request->user('sanctum'), [PanelNavigation::ADMIN]);

        return response()->view('event-approvals', [
            'apiBase' => rtrim(url('/api'), '/'), 'navArea' => $navArea,
        ])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-cache, no-store',
        ]);
    }

    // ------------------------------------------------------------------ list

    /** Admin list: Super Admin, or an Admin with an events.approval grant. Pending first. */
    public function adminIndex(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->access->can($user, 'events.approval', null)) {
            $this->audit->record('admin.event_approval_request', 'denied', $user->id, 'event_approval_request', null,
                ['reason' => 'missing_permission', 'action' => 'event-approval-requests.list']);

            return response()->json(['message' => 'Forbidden.'], 403);
        }
        $data = $request->validate([
            'status' => ['nullable', Rule::in([EventApprovalRequest::STATUS_PENDING, EventApprovalRequest::STATUS_APPROVED, EventApprovalRequest::STATUS_REJECTED])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $query = EventApprovalRequest::query()->with('event:id,organizer_id,title,public_code')
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc('created_at')->orderBy('id');
        if (! empty($data['status'])) {
            $query->where('status', $data['status']);
        }
        $page = $query->paginate((int) ($data['per_page'] ?? 25));

        return response()->json([
            'data' => collect($page->items())->map(fn (EventApprovalRequest $r) => $this->row($r))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    // ------------------------------------------------------------------ decide

    /** Record the manual fee payment. The request stays pending until approve. */
    public function recordPayment(Request $request, string $id): JsonResponse
    {
        $req = $this->resolveAdmin($request->user(), $id, 'event-approval-requests.record-payment');
        $data = $request->validate(['fee_payment_note' => ['required', 'string', 'min:3', 'max:500']]);
        $actor = $request->user();
        $decided = DB::transaction(function () use ($req, $actor, $data) {
            $locked = EventApprovalRequest::query()->lockForUpdate()->findOrFail($req->id);
            if ($locked->status !== EventApprovalRequest::STATUS_PENDING) {
                throw ValidationException::withMessages(['event_approval_request' => 'This request has already been decided.']);
            }
            $locked->forceFill([
                'fee_paid_at' => now(),
                'fee_payment_note' => $data['fee_payment_note'],
            ])->save();

            return $locked;
        }, attempts: 3);

        $this->audit->record('event.approval.fee_paid', 'success', $actor->id, 'event', $decided->event_id, [
            'approval_request_id' => $decided->id,
            'fee_amount_bdt' => $decided->fee_amount_bdt,
            'fee_payment_note' => $decided->fee_payment_note,
        ]);

        return response()->json(['data' => $this->row($decided)]);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $req = $this->resolveAdmin($request->user(), $id, 'event-approval-requests.approve');
        $data = $request->validate(['reason' => ['nullable', 'string', 'min:3', 'max:500']]);
        $actor = $request->user();
        $decided = DB::transaction(function () use ($req, $actor, $data) {
            $locked = EventApprovalRequest::query()->lockForUpdate()->findOrFail($req->id);
            if ($locked->status !== EventApprovalRequest::STATUS_PENDING) {
                throw ValidationException::withMessages(['event_approval_request' => 'This request has already been decided.']);
            }
            if ($locked->fee_amount_bdt > 0 && $locked->fee_paid_at === null) {
                throw ValidationException::withMessages(['event_approval_request' => 'The event fee must be recorded as paid before approval.']);
            }
            $locked->forceFill([
                'status' => EventApprovalRequest::STATUS_APPROVED,
                'reviewed_by' => $actor->id,
                'review_reason' => $data['reason'] ?? null,
            ])->save();

            return $locked;
        }, attempts: 3);

        $this->audit->record('event.approval.approved', 'success', $actor->id, 'event', $decided->event_id, [
            'approval_request_id' => $decided->id,
            'fee_amount_bdt' => $decided->fee_amount_bdt,
            'reason' => $data['reason'] ?? null,
        ]);

        return response()->json(['data' => $this->row($decided)]);
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        $req = $this->resolveAdmin($request->user(), $id, 'event-approval-requests.reject');
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $actor = $request->user();
        $decided = DB::transaction(function () use ($req, $actor, $data) {
            $locked = EventApprovalRequest::query()->lockForUpdate()->findOrFail($req->id);
            if ($locked->status !== EventApprovalRequest::STATUS_PENDING) {
                throw ValidationException::withMessages(['event_approval_request' => 'This request has already been decided.']);
            }
            $locked->forceFill([
                'status' => EventApprovalRequest::STATUS_REJECTED,
                'reviewed_by' => $actor->id,
                'review_reason' => $data['reason'],
            ])->save();

            return $locked;
        }, attempts: 3);

        $this->audit->record('event.approval.rejected', 'success', $actor->id, 'event', $decided->event_id, [
            'approval_request_id' => $decided->id,
            'fee_amount_bdt' => $decided->fee_amount_bdt,
            'reason' => $data['reason'],
        ]);

        return response()->json(['data' => $this->row($decided)]);
    }

    // ------------------------------------------------------------------ scope

    private function resolveAdmin(User $user, string $id, string $action): EventApprovalRequest
    {
        abort_unless(Str::isUuid($id), 404);
        $req = EventApprovalRequest::query()->findOrFail($id);
        if (! $this->access->can($user, 'events.approval', null)) {
            $this->audit->record('admin.event_approval_request', 'denied', $user->id, 'event_approval_request', $req->id,
                ['reason' => 'missing_permission', 'action' => $action]);

            abort(403, 'Forbidden.');
        }

        return $req;
    }

    /** @return array<string, mixed> */
    private function row(EventApprovalRequest $r): array
    {
        $event = $r->relationLoaded('event') ? $r->event : Event::query()->find($r->event_id, ['id', 'organizer_id', 'title', 'public_code']);
        $organizer = Organizer::query()->find($r->organizer_id, ['id', 'name']);

        return [
            'id' => $r->id,
            'event' => $event ? ['id' => $event->id, 'title' => $event->title, 'public_code' => $event->public_code] : null,
            'organizer' => $organizer ? ['id' => $organizer->id, 'name' => $organizer->name] : null,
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
