<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Organizer;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Identity\Services\PanelNavigation;
use App\Modules\Orders\Models\PayoutDisbursement;
use App\Modules\Orders\Models\PayoutRequest;
use App\Modules\Orders\Services\BalanceService;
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
 * Task 13 (Phase 4, minimal): payout requests (OD-029), modelled on the refund-request queue.
 *
 *  GET  /payout-requests                              admin page shell (same pattern as /refund-requests)
 *  GET  /admin/payout-requests                        Brief F point 14: the same list inside the admin console
 *  POST /api/organizer/payout-requests                the organizer asks for an amount (permission payouts.request)
 *  GET  /api/organizer/payout-requests                the caller's own organizer(s) only, newest first
 *  GET  /api/admin/payout-requests                    Super Admin, or Admin with a platform-wide payouts.manage grant
 *  GET  /api/admin/payout-requests/{id}               the admin detail view: the only response that carries `details`
 *  POST /api/admin/payout-requests/{id}/processing    pending -> processing
 *  POST /api/admin/payout-requests/{id}/sent          processing -> sent
 *
 * Requesting is NOT paying. The money is sent by a person, outside this system; this controller only records
 * the request and its status. It computes no balance, checks no amount against sales, calls no gateway.
 * Status flow: pending -> processing -> sent. Anything else answers 422 and changes nothing; there is no
 * reject, cancel, edit or delete.
 *
 * `details` (account / wallet number) is sensitive: it is selected only by the admin detail endpoint and is
 * never written to the audit log or the application log. List queries do not select the column at all.
 */
final class PayoutRequestController
{
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self'; "
        ."connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    /** Columns every list may read. `pr.details` is deliberately absent. */
    private const LIST_COLUMNS = [
        'pr.id', 'pr.organizer_id', 'pr.event_id', 'pr.amount_minor', 'pr.currency', 'pr.method', 'pr.status',
        'pr.requested_at', 'pr.processed_at', 'pr.sent_at', 'pr.processed_by', 'pr.admin_note', 'pr.rejected_at',
        'og.name as organizer_name', 'e.public_code as event_code', 'e.title as event_title', 'pu.name as processed_by_name',
    ];

    public function __construct(
        private readonly AccessControl $access,
        private readonly AuditLogger $audit,
        private readonly PanelNavigation $nav,
        private readonly BalanceService $balance,
    ) {}

    public function page(Request $request): Response
    {
        return $this->render($request, false);
    }

    /** Brief F point 14: the same list inside the admin console (/admin/payout-requests). */
    public function adminPage(Request $request): Response
    {
        return $this->render($request, true);
    }

    private function render(Request $request, bool $console): Response
    {
        // Portal QA #14: this page had no nav at all, so the admin nav could never link here.
        // Same pattern as the refund queue: the nav follows the signed-in user's own area (admin
        // only — the page script calls the admin list), and stays hidden for everyone else.
        $navArea = $this->nav->areaFor($request->user('sanctum'), [PanelNavigation::ADMIN]);

        return response()->view('payout-requests', [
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

    // ------------------------------------------------------------------ organizer

    /**
     * The organizer asks for a payout. The organizer is never taken from the request body: it is the event's
     * organizer when event_id is given (which must be one of the caller's own), otherwise the caller's only
     * organizer. A login that belongs to several organizers must name an event, so the request cannot land
     * on the wrong one.
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $scope = $this->access->organizerScope($user, 'payouts.request');
        // null = platform-wide (Super Admin): not an organizer's own account, so no request "for themself".
        if ($scope === null || $scope === []) {
            $this->audit->record('organizer.access_denied', 'denied', $user->id, 'organizer', null,
                ['action' => 'payout-requests.store', 'permission' => 'payouts.request']);

            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1'],
            'method' => ['required', 'string', 'max:255'],
            'details' => ['nullable', 'string', 'max:500'],
            'event_id' => ['nullable', 'uuid'],
        ]);
        // Same rule as ticket-type prices: a JSON integer, not "500" and not 500.0.
        if (! is_int($request->input('amount_minor'))) {
            throw ValidationException::withMessages(['amount_minor' => 'The amount must be a whole number of minor units (JSON integer).']);
        }
        $method = trim($data['method']);
        if ($method === '') {
            throw ValidationException::withMessages(['method' => 'The method field is required.']);
        }
        $details = isset($data['details']) ? trim($data['details']) : '';

        $event = null;
        if (! empty($data['event_id'])) {
            $event = Event::query()->find($data['event_id']);
            if ($event === null) {
                throw ValidationException::withMessages(['event_id' => 'That event does not exist.']);
            }
            // Another organizer's event => 403 + audit (the OrganizerEventAccess rule).
            if (! in_array($event->organizer_id, $scope, true)) {
                $this->audit->record('organizer.access_denied', 'denied', $user->id, 'event', $event->id,
                    ['action' => 'payout-requests.store', 'permission' => 'payouts.request']);

                return response()->json(['message' => 'Forbidden.'], 403);
            }
            $organizerId = $event->organizer_id;
        } elseif (count($scope) === 1) {
            $organizerId = $scope[0];
        } else {
            throw ValidationException::withMessages(['event_id' => 'This account belongs to more than one organizer. Send the event_id the payout is for.']);
        }

        // Brief N item 10: a request may not exceed the available balance
        // (net earnings − disbursed − pending reserved, BalanceService — the
        // one shared formula). The organizer row is locked so two concurrent
        // requests cannot both spend the same available balance.
        $payout = DB::transaction(function () use ($organizerId, $event, $data, $method, $details) {
            Organizer::query()->lockForUpdate()->findOrFail($organizerId);
            $available = $this->balance->availableForOrganizer($organizerId);
            if ($data['amount_minor'] > $available) {
                throw ValidationException::withMessages(['amount_minor' => 'That is more than your available balance ('.number_format($available / 100, 2).'). Request up to the available balance.']);
            }

            return PayoutRequest::create([
                'organizer_id' => $organizerId,
                'event_id' => $event?->id,
                'amount_minor' => $data['amount_minor'],
                'currency' => config('tickabo.currency'),
                'method' => $method,
                'details' => $details !== '' ? $details : null,
                'status' => PayoutRequest::STATUS_PENDING,
                'requested_at' => now(),
            ]);
        }, attempts: 3);

        // Resource is the ORGANIZER: ActivityQuery resolves organizer visibility from it, so the row shows on
        // the organizer's history page under Money. Amount/currency/status only; never method or details.
        $this->audit->record('payout.requested', 'success', $user->id, 'organizer', $organizerId, $this->auditMeta($payout));

        return response()->json(['data' => $this->organizerRow($this->find($payout->id))], 201);
    }

    /** The caller's own organizer(s) only, newest first. Same scope rule as the organizer refund-request list. */
    public function organizerIndex(Request $request): JsonResponse
    {
        $user = $request->user();
        $paging = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $perPage = (int) ($paging['per_page'] ?? 25);

        $query = $this->baseQuery();
        $scope = $this->access->organizerScope($user, 'payouts.request');
        if ($scope === []) {
            if (! $this->access->hasRole($user, Role::ORGANIZER)) {
                $this->audit->record('organizer.access_denied', 'denied', $user->id, 'organizer', null,
                    ['action' => 'payout-requests.list']);

                return response()->json(['message' => 'Forbidden.'], 403);
            }

            return response()->json(['data' => [], 'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => $perPage, 'total' => 0]]);
        }
        if ($scope !== null) {
            $query->whereIn('pr.organizer_id', $scope);
        }

        return $this->pageOf($query, $perPage, fn (object $r) => $this->organizerRow($r));
    }

    // ------------------------------------------------------------------ admin

    /** All requests, newest first; filter by status and organizer_id. */
    public function adminIndex(Request $request): JsonResponse
    {
        if (($denied = $this->denyUnlessAdmin($request->user(), 'payout-requests.list')) !== null) {
            return $denied;
        }
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(PayoutRequest::STATUSES)],
            'organizer_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $query = $this->baseQuery();
        if (! empty($filters['organizer_id'])) {
            Organizer::query()->findOrFail($filters['organizer_id']); // unknown organizer => 404, like the refund queue's event filter
            $query->where('pr.organizer_id', $filters['organizer_id']);
        }
        if (! empty($filters['status'])) {
            $query->where('pr.status', $filters['status']);
        }
        if (! empty($filters['search'])) {
            $query->where('og.name', 'like', '%'.trim($filters['search']).'%');
        }

        return $this->pageOf($query, (int) ($filters['per_page'] ?? 25), fn (object $r) => $this->adminRow($r));
    }

    /** The admin detail view: the one place `details` is returned, so the admin knows where to send the money. */
    public function adminShow(Request $request, string $payoutRequest): JsonResponse
    {
        if (($denied = $this->denyUnlessAdmin($request->user(), 'payout-requests.show', $payoutRequest)) !== null) {
            return $denied;
        }
        abort_unless(Str::isUuid($payoutRequest), 404);
        $row = $this->baseQuery()->addSelect('pr.details')->where('pr.id', $payoutRequest)->first();
        abort_if($row === null, 404);

        $totals = $this->balance->organizerBalance($row->organizer_id, null, null)['totals'];

        return response()->json(['data' => $this->adminRow($row) + [
            'details' => $row->details,
            // Same BalanceService numbers the organizer revenue page and the
            // admin balance page show — never a second formula here.
            'balance' => [
                'gross_minor' => $totals['gross_minor'],
                'commission_minor' => $totals['commission_minor'],
                'net_minor' => $totals['net_minor'],
                'payouts_disbursed_minor' => $totals['payouts_disbursed_minor'],
                'pending_reserved_minor' => $totals['pending_reserved_minor'],
                'available_minor' => $totals['available_minor'],
            ],
        ]]);
    }

    public function adminProcessing(Request $request, string $payoutRequest): JsonResponse
    {
        return $this->move($request, $payoutRequest, PayoutRequest::STATUS_PROCESSING);
    }

    public function adminSent(Request $request, string $payoutRequest): JsonResponse
    {
        return $this->move($request, $payoutRequest, PayoutRequest::STATUS_SENT);
    }

    /**
     * Brief N item 10: record a manual partial/full disbursement. Amount must
     * be a positive JSON integer no larger than the undisbursed remainder.
     * Full remainder -> sent; otherwise partial. No gateway is called.
     */
    public function adminDisburse(Request $request, string $payoutRequest): JsonResponse
    {
        $actor = $request->user();
        if (($denied = $this->denyUnlessAdmin($actor, 'payout-requests.disburse', $payoutRequest)) !== null) {
            return $denied;
        }
        abort_unless(Str::isUuid($payoutRequest), 404);
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        if (! is_int($request->input('amount_minor'))) {
            throw ValidationException::withMessages(['amount_minor' => 'The amount must be a whole number of minor units (JSON integer).']);
        }
        $note = isset($data['note']) ? trim($data['note']) : '';

        $payout = DB::transaction(function () use ($payoutRequest, $data, $note, $actor) {
            $locked = PayoutRequest::query()->lockForUpdate()->findOrFail($payoutRequest);
            if (! in_array($locked->status, PayoutRequest::RESERVED_STATUSES, true)) {
                throw ValidationException::withMessages(['payout_request' => 'Only a pending, processing or partially disbursed request can be disbursed.']);
            }
            $disbursed = (int) $locked->disbursements()->sum('amount_minor');
            $remaining = (int) $locked->amount_minor - $disbursed;
            if ($data['amount_minor'] > $remaining) {
                throw ValidationException::withMessages(['amount_minor' => 'That is more than the remaining amount on this request.']);
            }
            PayoutDisbursement::create([
                'payout_request_id' => $locked->id,
                'amount_minor' => $data['amount_minor'],
                'note' => $note !== '' ? $note : null,
                'disbursed_at' => now(),
                'disbursed_by' => $actor->id,
            ]);
            $full = $disbursed + $data['amount_minor'] >= (int) $locked->amount_minor;
            $locked->forceFill([
                'status' => $full ? PayoutRequest::STATUS_SENT : PayoutRequest::STATUS_PARTIAL,
                'processed_at' => $locked->processed_at ?? now(),
                'processed_by' => $locked->processed_by ?? $actor->id,
                'sent_at' => $full ? now() : $locked->sent_at,
                'admin_note' => $note !== '' ? $note : $locked->admin_note,
            ])->save();

            return $locked;
        }, attempts: 3);

        $this->audit->record('payout.disbursed', 'success', $actor->id, 'organizer', $payout->organizer_id,
            $this->auditMeta($payout) + ['disbursed_minor' => $data['amount_minor']]);

        return response()->json(['data' => $this->adminRow($this->find($payout->id))]);
    }

    /** Brief N item 10: reject the undisbursed remainder with a note the organizer can see. */
    public function adminReject(Request $request, string $payoutRequest): JsonResponse
    {
        $actor = $request->user();
        if (($denied = $this->denyUnlessAdmin($actor, 'payout-requests.reject', $payoutRequest)) !== null) {
            return $denied;
        }
        abort_unless(Str::isUuid($payoutRequest), 404);
        $data = $request->validate(['note' => ['required', 'string', 'max:2000']]);
        $note = trim($data['note']);
        if ($note === '') {
            throw ValidationException::withMessages(['note' => 'A note is required when rejecting a payout request.']);
        }

        $payout = DB::transaction(function () use ($payoutRequest, $note, $actor) {
            $locked = PayoutRequest::query()->lockForUpdate()->findOrFail($payoutRequest);
            if (! in_array($locked->status, PayoutRequest::RESERVED_STATUSES, true)) {
                throw ValidationException::withMessages(['payout_request' => 'Only a pending, processing or partially disbursed request can be rejected.']);
            }
            $locked->forceFill([
                'status' => PayoutRequest::STATUS_REJECTED,
                'admin_note' => $note,
                'rejected_at' => now(),
                'processed_at' => $locked->processed_at ?? now(),
                'processed_by' => $locked->processed_by ?? $actor->id,
            ])->save();

            return $locked;
        }, attempts: 3);

        $this->audit->record('payout.rejected', 'success', $actor->id, 'organizer', $payout->organizer_id, $this->auditMeta($payout));

        return response()->json(['data' => $this->adminRow($this->find($payout->id))]);
    }

    /**
     * pending -> processing, or processing -> sent. The row is locked first, so two admins clicking at the
     * same moment cannot both move it; any other starting status answers 422 and nothing changes.
     */
    private function move(Request $request, string $id, string $to): JsonResponse
    {
        $actor = $request->user();
        if (($denied = $this->denyUnlessAdmin($actor, 'payout-requests.'.$to, $id)) !== null) {
            return $denied;
        }
        abort_unless(Str::isUuid($id), 404);

        $payout = DB::transaction(function () use ($id, $to, $actor) {
            $locked = PayoutRequest::query()->lockForUpdate()->findOrFail($id);
            if ($to === PayoutRequest::STATUS_PROCESSING) {
                if ($locked->status !== PayoutRequest::STATUS_PENDING) {
                    throw ValidationException::withMessages(['payout_request' => 'Only a pending request can be moved to processing.']);
                }
                $locked->forceFill(['status' => $to, 'processed_at' => now(), 'processed_by' => $actor->id])->save();
            } else {
                if ($locked->status !== PayoutRequest::STATUS_PROCESSING) {
                    throw ValidationException::withMessages(['payout_request' => 'Only a request in processing can be marked as sent. Move it to processing first.']);
                }
                // Record the remainder as a disbursement so history and the
                // shared balance math stay in step with the disburse path.
                $remaining = (int) $locked->amount_minor - (int) $locked->disbursements()->sum('amount_minor');
                if ($remaining > 0) {
                    PayoutDisbursement::create([
                        'payout_request_id' => $locked->id, 'amount_minor' => $remaining,
                        'note' => null, 'disbursed_at' => now(), 'disbursed_by' => $actor->id,
                    ]);
                }
                $locked->forceFill(['status' => $to, 'sent_at' => now()])->save();
            }

            return $locked;
        }, attempts: 3);

        // Literal action strings (not built from $to), so each one can be found in the source.
        if ($to === PayoutRequest::STATUS_PROCESSING) {
            $this->audit->record('payout.processing', 'success', $actor->id, 'organizer', $payout->organizer_id, $this->auditMeta($payout));
        } else {
            $this->audit->record('payout.sent', 'success', $actor->id, 'organizer', $payout->organizer_id, $this->auditMeta($payout));
        }

        return response()->json(['data' => $this->adminRow($this->find($payout->id))]);
    }

    /** Super Admin, or an Admin with a platform-wide payouts.manage grant (same grant style as the refund queue). */
    private function denyUnlessAdmin(User $user, string $action, ?string $payoutId = null): ?JsonResponse
    {
        if ($this->access->can($user, 'payouts.manage', null)) {
            return null;
        }
        $this->audit->record('admin.payout_request', 'denied', $user->id, 'organizer', null, array_filter([
            'reason' => 'missing_permission',
            'action' => $action,
            'payout_request_id' => $payoutId !== null && Str::isUuid($payoutId) ? $payoutId : null,
        ]));

        return response()->json(['message' => 'Forbidden.'], 403);
    }

    // ------------------------------------------------------------------ query

    /** Amount, currency and status only (what the history page shows). No method, no details, no names. */
    private function auditMeta(PayoutRequest $payout): array
    {
        return array_filter([
            'payout_request_id' => $payout->id,
            'amount_minor' => (int) $payout->amount_minor,
            'currency' => $payout->currency,
            'status' => $payout->status,
            'event_id' => $payout->event_id,
        ], fn ($v) => $v !== null);
    }

    private function baseQuery(): Builder
    {
        return DB::table('payout_requests as pr')
            ->join('organizers as og', 'og.id', '=', 'pr.organizer_id')
            ->leftJoin('events as e', 'e.id', '=', 'pr.event_id')
            ->leftJoin('users as pu', 'pu.id', '=', 'pr.processed_by')
            ->select(self::LIST_COLUMNS)
            ->orderByDesc('pr.requested_at')->orderByDesc('pr.id');
    }

    private function find(string $id): object
    {
        return $this->baseQuery()->where('pr.id', $id)->firstOrFail();
    }

    /** @param  callable(object): array<string, mixed>  $present */
    private function pageOf(Builder $query, int $perPage, callable $present): JsonResponse
    {
        $page = $query->paginate($perPage);

        return response()->json([
            'data' => collect($page->items())->map($present)->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /**
     * What the organizer sees: the request itself. No details, no admin identity.
     *
     * @return array<string, mixed>
     */
    private function organizerRow(object $r): array
    {
        $iso = fn ($v) => $v ? Carbon::parse($v)->toIso8601String() : null;
        $disbursements = PayoutDisbursement::query()->where('payout_request_id', $r->id)
            ->orderBy('disbursed_at')->orderBy('id')->get();
        $disbursed = (int) $disbursements->sum('amount_minor');
        // Legacy sent request with no disbursement rows: fully disbursed.
        if ($disbursed === 0 && $r->status === PayoutRequest::STATUS_SENT) {
            $disbursed = (int) $r->amount_minor;
        }

        return [
            'id' => $r->id,
            'organizer_id' => $r->organizer_id,
            'event' => $r->event_id ? ['id' => $r->event_id, 'code' => $r->event_code, 'title' => $r->event_title] : null,
            'amount_minor' => (int) $r->amount_minor,
            'disbursed_minor' => $disbursed,
            'remaining_minor' => max(0, (int) $r->amount_minor - $disbursed),
            'currency' => $r->currency,
            'method' => $r->method,
            'status' => $r->status,
            'admin_note' => $r->admin_note ?? null,
            'requested_at' => $iso($r->requested_at),
            'processed_at' => $iso($r->processed_at),
            'sent_at' => $iso($r->sent_at),
            'rejected_at' => $iso($r->rejected_at ?? null),
            'disbursements' => $disbursements->map(fn (PayoutDisbursement $d) => [
                'id' => $d->id,
                'amount_minor' => (int) $d->amount_minor,
                'note' => $d->note,
                'disbursed_at' => $iso($d->disbursed_at),
            ])->all(),
        ];
    }

    /**
     * The admin list row: the organizer row plus who the organizer is and which admin took it. Still no details.
     *
     * @return array<string, mixed>
     */
    private function adminRow(object $r): array
    {
        return $this->organizerRow($r) + [
            'organizer' => ['id' => $r->organizer_id, 'name' => $r->organizer_name],
            'processed_by' => $r->processed_by ? ['id' => $r->processed_by, 'name' => $r->processed_by_name] : null,
        ];
    }
}
