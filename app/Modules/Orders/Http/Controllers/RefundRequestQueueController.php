<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Services\OrganizerEventAccess;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Identity\Services\PanelNavigation;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\RefundRequest;
use App\Modules\Orders\Services\RefundService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Refund-request queue (panels audit §5 finding 2, §10 #2).
 *
 * Task 26 built the customer request form (one Pending record per order) but nobody could see or act
 * on the requests afterwards. This queue closes that gap:
 *
 *  GET  /refund-requests                                  page shell (same pattern as /organizer/history)
 *  GET  /admin/refund-requests                          Brief F point 14: the same queue inside the admin console
 *  GET  /api/admin/refund-requests                         Super Admin, or Admin with a platform-wide orders.refund grant
 *  GET  /api/organizer/refund-requests                    own events only (orders.refund scope)
 *  POST /api/admin/refund-requests/{id}/approve           executes RefundService::refund() on the order
 *  POST /api/admin/refund-requests/{id}/reject            marks the request rejected; the order is untouched
 *  POST /api/organizer/refund-requests/{id}/approve|reject  same, own events only
 *
 * Approve and reject both need the request to be Pending; a decided request answers 422. Approve on an
 * order that is no longer paid (already refunded directly, expired, …) is refused by RefundService and
 * the request stays Pending — reject it with a reason instead. The money still goes back by hand in v1
 * (RUNBOOK_REFUND.md §5); the queue only decides and records.
 */
final class RefundRequestQueueController
{
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self'; "
        ."connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function __construct(
        private readonly AccessControl $access,
        private readonly OrganizerEventAccess $events,
        private readonly RefundService $refunds,
        private readonly AuditLogger $audit,
        private readonly PanelNavigation $nav,
    ) {}

    public function page(Request $request): Response
    {
        return $this->render($request, false);
    }

    /** Brief F point 14: the same queue inside the admin console (/admin/refund-requests). */
    public function adminPage(Request $request): Response
    {
        return $this->render($request, true);
    }

    private function render(Request $request, bool $console): Response
    {
        // Phase 3.6 (OD-037): this page serves two roles, so the nav follows the signed-in user's own area:
        // admin links for a Super Admin/Admin, organizer links for an organizer, never both. Admin is checked
        // first, the same order the page script uses to pick the admin or the organizer list.
        $navArea = $this->nav->areaFor($request->user('sanctum'), [PanelNavigation::ADMIN, PanelNavigation::ORGANIZER]);

        return response()->view('refund-queue', [
            'apiBase' => rtrim(url('/api'), '/'),
            'navArea' => $navArea,
            'console' => $console,
        ])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => $navArea === null ? 'no-cache, no-store' : 'no-store, private',
            'Vary' => 'Authorization',
        ]);
    }

    // ------------------------------------------------------------------ list

    /** Admin list: Super Admin, or an Admin with a platform-wide orders.refund grant (same rule as adminRefund). */
    public function adminIndex(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $this->access->can($user, 'orders.refund', null)) {
            $this->audit->record('admin.refund_request', 'denied', $user->id, 'order', null,
                ['reason' => 'missing_permission', 'action' => 'refund-requests.list']);

            return response()->json(['message' => 'Forbidden.'], 403);
        }
        $filters = $this->filters($request);
        $query = $this->baseQuery();
        if (! empty($filters['event_id'])) {
            Event::query()->findOrFail($filters['event_id']); // unknown event => 404, like the organizer list
            $query->where('rr.event_id', $filters['event_id']);
        }
        if (! empty($filters['status'])) {
            $query->where('rr.status', $filters['status']);
        }

        return $this->pageOf($query, $filters['per_page']);
    }

    /** Organizer list: only requests for the caller's own events (orders.refund scope). */
    public function organizerIndex(Request $request): JsonResponse
    {
        $user = $request->user();
        $filters = $this->filters($request);
        $query = $this->baseQuery();
        if (! empty($filters['event_id'])) {
            // Unknown event => 404; another organizer's event => 403 + audit (same as the organizer order list).
            $event = $this->events->event($user, $filters['event_id'], 'orders.refund', 'refund-requests.list');
            $query->where('rr.event_id', $event->id);
        } else {
            $scope = $this->access->organizerScope($user, 'orders.refund');
            if ($scope === []) {
                if (! $this->access->hasRole($user, Role::ORGANIZER)) {
                    $this->audit->record('organizer.access_denied', 'denied', $user->id, 'organizer', null,
                        ['action' => 'refund-requests.list']);

                    return response()->json(['message' => 'Forbidden.'], 403);
                }

                return response()->json(['data' => [], 'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => $filters['per_page'], 'total' => 0]]);
            }
            if ($scope !== null) {
                $query->whereIn('e.organizer_id', $scope);
            }
        }
        if (! empty($filters['status'])) {
            $query->where('rr.status', $filters['status']);
        }

        return $this->pageOf($query, $filters['per_page']);
    }

    // ------------------------------------------------------------------ decide

    public function adminApprove(Request $request, string $refundRequest): JsonResponse
    {
        return $this->decide($request, $this->resolveAdmin($request->user(), $refundRequest, 'refund-requests.approve'), true);
    }

    public function adminReject(Request $request, string $refundRequest): JsonResponse
    {
        return $this->decide($request, $this->resolveAdmin($request->user(), $refundRequest, 'refund-requests.reject'), false);
    }

    public function organizerApprove(Request $request, string $refundRequest): JsonResponse
    {
        return $this->decide($request, $this->resolveOrganizer($request->user(), $refundRequest, 'refund-requests.approve'), true);
    }

    public function organizerReject(Request $request, string $refundRequest): JsonResponse
    {
        return $this->decide($request, $this->resolveOrganizer($request->user(), $refundRequest, 'refund-requests.reject'), false);
    }

    /**
     * Approve executes the refund through RefundService (same rules as a direct organizer/admin refund:
     * only a paid order, whole order, tickets revoked); reject only marks the request and leaves the
     * order paid. Both lock the request row first, so two simultaneous decisions cannot both land.
     */
    private function decide(Request $request, RefundRequest $req, bool $approve): JsonResponse
    {
        $data = $request->validate([
            'reason' => $approve ? ['nullable', 'string', 'min:3', 'max:500'] : ['required', 'string', 'min:3', 'max:500'],
        ]);
        $actor = $request->user();
        $reason = $data['reason'] ?? null;

        $orderCode = Order::query()->whereKey($req->order_id)->value('public_code');
        $out = DB::transaction(function () use ($req, $actor, $approve, $reason) {
            $locked = RefundRequest::query()->lockForUpdate()->findOrFail($req->id);
            if ($locked->status !== RefundRequest::STATUS_PENDING) {
                throw ValidationException::withMessages(['refund_request' => 'This request has already been decided.']);
            }
            if (! $approve) {
                $locked->forceFill(['status' => RefundRequest::STATUS_REJECTED])->save();

                return ['refund_mode' => null];
            }

            $order = Order::query()->findOrFail($locked->order_id);
            // The customer's own reason is the real reason for the refund; an actor-supplied reason replaces it.
            $refundReason = $reason ?? 'Customer refund request approved. Customer reason: '.$locked->reason;
            $refund = $this->refunds->refund($order, $actor, $refundReason);
            $locked->forceFill(['status' => RefundRequest::STATUS_APPROVED])->save();

            return $refund;
        }, attempts: 3);

        // Audit metadata carries no PII (no name/mobile/TrxID) — same rule as refund.requested.
        // Resource is the ORDER (not the request): ActivityQuery resolves organizer visibility from the
        // order, so the decision shows on the organizer's history page; the request id stays in metadata.
        // Literal action strings (not a ternary): ActivityHistoryTest requires every APPROVAL_ACTIONS
        // entry to appear as record('action' in app/ source.
        $meta = array_filter([
            'refund_request_id' => $req->id,
            'order_code' => $orderCode,
            'status' => $approve ? RefundRequest::STATUS_APPROVED : RefundRequest::STATUS_REJECTED,
            'reason' => $reason,
        ], fn ($v) => $v !== null);
        if ($approve) {
            $this->audit->record('refund.request.approved', 'success', $actor->id, 'order', $req->order_id,
                $meta + ['refund_mode' => $out['refund_mode']]);
        } else {
            $this->audit->record('refund.request.rejected', 'success', $actor->id, 'order', $req->order_id, $meta);
        }

        return response()->json(['data' => $this->rowFor($req->fresh())]);
    }

    // ------------------------------------------------------------------ scope

    private function resolveAdmin(User $user, string $id, string $action): RefundRequest
    {
        abort_unless(Str::isUuid($id), 404);
        $req = RefundRequest::query()->findOrFail($id);
        if (! $this->access->can($user, 'orders.refund', null)) {
            $this->audit->record('admin.refund_request', 'denied', $user->id, 'order', $req->order_id,
                ['reason' => 'missing_permission', 'action' => $action]);

            abort(403, 'Forbidden.');
        }

        return $req;
    }

    private function resolveOrganizer(User $user, string $id, string $action): RefundRequest
    {
        abort_unless(Str::isUuid($id), 404);
        $req = RefundRequest::query()->findOrFail($id);
        // Unknown event => 404; another organizer's event => 403 + audit (OrganizerEventAccess rule).
        $this->events->event($user, $req->event_id, 'orders.refund', $action);

        return $req;
    }

    // ------------------------------------------------------------------ query

    /** @return array{status?: ?string, event_id?: ?string, per_page: int} */
    private function filters(Request $request): array
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in([RefundRequest::STATUS_PENDING, RefundRequest::STATUS_APPROVED, RefundRequest::STATUS_REJECTED])],
            'event_id' => ['nullable', 'uuid'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $data['per_page'] = (int) ($data['per_page'] ?? 25);

        return $data;
    }

    private function baseQuery(): Builder
    {
        return DB::table('refund_requests as rr')
            ->join('orders as o', 'o.id', '=', 'rr.order_id')
            ->join('events as e', 'e.id', '=', 'rr.event_id')
            ->select(['rr.*', 'o.public_code as order_code', 'o.status as order_status', 'o.total_minor as order_total_minor',
                'e.public_code as event_code', 'e.title as event_title', 'e.organizer_id'])
            ->orderByDesc('rr.created_at')->orderBy('rr.id');
    }

    private function pageOf(Builder $query, int $perPage): JsonResponse
    {
        $page = $query->paginate($perPage);

        return response()->json([
            'data' => collect($page->items())->map(fn ($r) => $this->row($r))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /** @return array<string, mixed> */
    private function row(object $r): array
    {
        $iso = fn ($v) => $v ? Carbon::parse($v)->toIso8601String() : null;

        return [
            'id' => $r->id,
            'order_code' => $r->order_code,
            'order_status' => $r->order_status,
            'order_total_minor' => (int) $r->order_total_minor,
            'event' => ['id' => $r->event_id, 'code' => $r->event_code, 'title' => $r->event_title],
            'requester_name' => $r->requester_name,
            'mobile' => $r->mobile,
            'ticket_price_minor' => (int) $r->ticket_price_minor,
            'bkash_trxid' => $r->bkash_trxid,
            'reason' => $r->reason,
            'status' => $r->status,
            'requested_at' => $iso($r->created_at),
            'updated_at' => $iso($r->updated_at),
        ];
    }

    /** @return array<string, mixed> */
    private function rowFor(RefundRequest $req): array
    {
        $order = Order::query()->findOrFail($req->order_id);
        $event = Event::query()->findOrFail($req->event_id);

        return $this->row((object) array_merge($req->toArray(), [
            'order_code' => $order->public_code,
            'order_status' => $order->status,
            'order_total_minor' => $order->total_minor,
            'event_code' => $event->public_code,
            'event_title' => $event->title,
            'organizer_id' => $event->organizer_id,
        ]));
    }
}
