<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Services\OrganizerEventAccess;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\RefundService;
use App\Support\PublicCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Organizer view of orders and sold tickets for their own events, and organizer refunds (A7).
 * Never returns QR credentials or hashes.
 */
final class OrganizerOrderController
{
    public function __construct(
        private readonly AccessControl $access,
        private readonly OrganizerEventAccess $events,
        private readonly RefundService $refunds,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'event' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in([Order::STATUS_PENDING_PAYMENT, Order::STATUS_PAID, Order::STATUS_PAYMENT_FAILED, Order::STATUS_EXPIRED, Order::STATUS_PAYMENT_REVIEW, Order::STATUS_CANCELLED, Order::STATUS_REFUNDED])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $user = $request->user();

        $query = DB::table('orders as o')
            ->join('events as e', 'e.id', '=', 'o.event_id')
            // Task 28 (OD-035): a guest order has no users row. LEFT JOIN so it still lists, with the buyer's name and
            // email in the same two fields an account order shows (the phone is not exposed here).
            ->leftJoin('users as u', 'u.id', '=', 'o.user_id')
            ->select(['o.public_code', 'o.status', 'o.total_minor', 'o.currency', 'o.created_at', 'o.paid_at',
                'e.id as event_id', 'e.public_code as event_code', 'e.title as event_title',
                DB::raw('COALESCE(u.name, o.buyer_name) as customer_name'), DB::raw('COALESCE(u.email, o.buyer_email) as customer_email')])
            ->orderByDesc('o.created_at')->orderBy('o.id');

        if (! empty($data['event'])) {
            // A specific event: resolve it, then check scope (403 + audit for another organizer's event).
            $event = $this->events->event($user, $data['event'], 'orders.view', 'orders.list');
            $query->where('o.event_id', $event->id);
        } else {
            $scope = $this->access->organizerScope($user, 'orders.view');
            if ($scope === []) {
                $this->audit->record('organizer.access_denied', 'denied', $user->id, 'order', null, ['action' => 'orders.list']);

                return response()->json(['message' => 'Forbidden.'], 403);
            }
            if ($scope !== null) {
                $query->whereIn('e.organizer_id', $scope);
            }
        }
        if (! empty($data['status'])) {
            $query->where('o.status', $data['status']);
        }
        $page = $query->paginate($data['per_page'] ?? 25);
        $iso = fn ($v) => $v ? Carbon::parse($v)->toIso8601ZuluString() : null;

        return response()->json([
            'data' => collect($page->items())->map(fn ($r) => [
                'code' => $r->public_code, 'status' => $r->status, 'total_minor' => (int) $r->total_minor, 'currency' => $r->currency,
                'event' => ['id' => $r->event_id, 'code' => $r->event_code, 'title' => $r->event_title],
                'customer' => ['name' => $r->customer_name, 'email' => $r->customer_email],
                'created_at' => $iso($r->created_at), 'paid_at' => $iso($r->paid_at),
            ])->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /** Sold tickets of one own event: code, type, holder, status, consumed_at. Never the QR credential. */
    public function eventTickets(Request $request, string $event): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'orders.view', 'tickets.list');
        $data = $request->validate(['per_page' => ['nullable', 'integer', 'min:1', 'max:200']]);

        $page = DB::table('tickets as t')
            ->join('ticket_types as tt', 'tt.id', '=', 't.ticket_type_id')
            ->leftJoin('users as u', 'u.id', '=', 't.holder_user_id') // Task 28: a guest ticket has no holder account
            ->join('orders as o', 'o.id', '=', 't.order_id')
            ->where('t.event_id', $model->id)
            ->select(['t.public_code', 't.status', 't.issued_at', 't.consumed_at', 'tt.name as ticket_type',
                DB::raw('COALESCE(u.name, o.buyer_name) as holder_name'), DB::raw('COALESCE(u.email, o.buyer_email) as holder_email'), 'o.public_code as order_code'])
            ->orderBy('t.issued_at')->orderBy('t.id')
            ->paginate($data['per_page'] ?? 50);
        $iso = fn ($v) => $v ? Carbon::parse($v)->toIso8601ZuluString() : null;

        return response()->json([
            'data' => collect($page->items())->map(fn ($r) => [
                'code' => $r->public_code, 'ticket_type' => $r->ticket_type, 'status' => $r->status, 'order_code' => $r->order_code,
                'holder' => ['name' => $r->holder_name, 'email' => $r->holder_email],
                'issued_at' => $iso($r->issued_at), 'consumed_at' => $iso($r->consumed_at),
            ])->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function refund(Request $request, string $event, string $order): JsonResponse
    {
        $model = $this->events->event($request->user(), $event, 'orders.refund', 'order.refund');
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        abort_unless(PublicCode::isValid('OR', 10, $order), 404);
        $target = Order::query()->where('public_code', $order)->where('event_id', $model->id)->firstOrFail(); // order of another event => 404

        return response()->json(['data' => ['code' => $target->public_code, 'status' => Order::STATUS_REFUNDED]
            + $this->refunds->refund($target, $request->user(), $data['reason'])]);
    }

    /** Admin refund: Super Admin, or Admin with a PLATFORM-WIDE orders.refund grant. Organizer grants don't count here. */
    public function adminRefund(Request $request, string $order): JsonResponse
    {
        $user = $request->user();
        abort_unless(PublicCode::isValid('OR', 10, $order) || Str::isUuid($order), 404);
        $target = Order::query()->where(Str::isUuid($order) ? 'id' : 'public_code', $order)->firstOrFail();
        if (! $this->access->can($user, 'orders.refund', null)) {
            $this->audit->record('admin.order_refund', 'denied', $user->id, 'order', $target->id, ['reason' => 'missing_permission']);

            return response()->json(['message' => 'Forbidden.'], 403);
        }
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);

        return response()->json(['data' => ['code' => $target->public_code, 'status' => Order::STATUS_REFUNDED]
            + $this->refunds->refund($target, $user, $data['reason'])]);
    }
}
