<?php

namespace App\Modules\Orders\Http\Controllers\Admin;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Orders\Models\CheckoutDraft;
use App\Modules\Orders\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Brief N item 5: Admin #orders Incomplete/Drafts view + lead export. Admin-only (Super Admin,
 * or Admin with the platform-wide orders.view grant — same gate as GET /api/admin/orders;
 * everyone else 403 + audit). Drafts carry full phone/email, so nothing here is public.
 *
 *  GET   /api/admin/checkout-drafts              draft list (incomplete + converted), filters below
 *  GET   /api/admin/checkout-drafts/export.csv   unified lead list for SMS follow-up:
 *        complete = paid orders, incomplete = unconverted drafts (a converted draft is
 *        represented by its paid order, never duplicated). Filters: completeness
 *        complete|incomplete|both, purchased_before yes|no|any (an earlier paid order for the
 *        same phone/email/account), organizer_id and/or organizer_q (search), event_id,
 *        from/to dates, archived any|yes|no.
 *  PATCH /api/admin/checkout-drafts/{draft}/archive   archive/unarchive. There is NO delete:
 *        drafts are archived, never deleted (the model refuses delete() too).
 */
final class AdminCheckoutDraftController
{
    public function __construct(
        private readonly AccessControl $access,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'admin.checkout_drafts.list')) {
            return $denied;
        }
        $data = $this->filters($request, draftList: true);
        $query = DB::table('checkout_drafts as d')
            ->join('events as e', 'e.id', '=', 'd.event_id')
            ->join('organizers as org', 'org.id', '=', 'd.organizer_id')
            ->leftJoin('orders as o', 'o.id', '=', 'd.order_id')
            ->select([
                'd.id', 'd.name', 'd.phone', 'd.email', 'd.items', 'd.quantity', 'd.locale',
                'd.status', 'd.archived', 'd.converted_at', 'd.created_at', 'd.updated_at',
                'e.id as event_id', 'e.title as event_title', 'e.public_code as event_code',
                'org.id as organizer_id', 'org.name as organizer_name', 'o.public_code as order_code',
            ])
            ->selectRaw(self::purchasedBeforeSql('d', 'd.order_id').' as purchased_before', [Order::STATUS_PAID]);
        $this->applyDraftFilters($query, $data);
        if (($data['purchased_before'] ?? 'any') !== 'any') {
            $query->having('purchased_before', $data['purchased_before'] === 'yes' ? 1 : 0);
        }
        if (! empty($data['q'])) {
            $like = '%'.$data['q'].'%';
            $query->where(fn ($w) => $w->where('d.name', 'like', $like)
                ->orWhere('d.phone', 'like', $like)->orWhere('d.email', 'like', $like));
        }
        $page = $query->orderByDesc('d.updated_at')->paginate($data['per_page'] ?? 25);

        return response()->json([
            'data' => collect($page->items())->map(fn ($r) => [
                'id' => $r->id,
                'name' => $r->name,
                'phone' => $r->phone,
                'email' => $r->email,
                'event' => ['id' => $r->event_id, 'code' => $r->event_code, 'title' => $r->event_title],
                'organizer' => ['id' => $r->organizer_id, 'name' => $r->organizer_name],
                'category' => self::categoryText(json_decode($r->items ?? '[]', true) ?: []),
                'quantity' => (int) $r->quantity,
                'locale' => $r->locale,
                'status' => $r->status,
                'converted' => $r->status === CheckoutDraft::STATUS_CONVERTED,
                'order_code' => $r->order_code,
                'purchased_before' => (bool) $r->purchased_before,
                'archived' => (bool) $r->archived,
                'created_at' => self::iso($r->created_at),
                'updated_at' => self::iso($r->updated_at),
            ])->all(),
            // Dropdown sources: organizers/events that actually have drafts (search narrows organizers).
            'organizers' => $this->organizerOptions($data['organizer_q'] ?? null),
            'events' => DB::table('checkout_drafts as d')->join('events as e', 'e.id', '=', 'd.event_id')
                ->distinct()->orderBy('e.title')
                ->get(['e.id', 'e.title', 'e.public_code as code'])
                ->map(fn ($e) => ['id' => $e->id, 'title' => $e->title, 'code' => $e->code])->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total()],
        ], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function export(Request $request): StreamedResponse|JsonResponse
    {
        if ($denied = $this->deny($request, 'admin.checkout_drafts.export')) {
            return $denied;
        }
        $data = $this->filters($request, draftList: false);
        $rows = [];
        if ($data['completeness'] !== 'complete') {
            $rows = array_merge($rows, $this->draftExportRows($data));
        }
        if ($data['completeness'] !== 'incomplete' && ($data['archived'] ?? 'any') !== 'yes') {
            $rows = array_merge($rows, $this->orderExportRows($data));
        }
        if (($data['purchased_before'] ?? 'any') !== 'any') {
            $want = $data['purchased_before'] === 'yes';
            $rows = array_values(array_filter($rows, fn ($r) => $r['purchased_before'] === $want));
        }
        usort($rows, fn ($a, $b) => strcmp($b['created_at'], $a['created_at']));
        $this->audit->record('admin.checkout_drafts.export', 'success', $request->user()->id, 'checkout_draft', null, [
            'rows' => count($rows), 'completeness' => $data['completeness'],
            'purchased_before' => $data['purchased_before'] ?? 'any',
        ]);

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so spreadsheet apps read Bangla names correctly
            fputcsv($out, ['phone', 'name', 'email', 'event', 'event_code', 'organizer', 'status',
                'purchased_before', 'category', 'quantity', 'locale', 'archived', 'order_code',
                'created_at', 'updated_at']);
            foreach ($rows as $r) {
                fputcsv($out, array_map(self::csvCell(...), [
                    $r['phone'], $r['name'], $r['email'], $r['event'], $r['event_code'], $r['organizer'],
                    $r['status'], $r['purchased_before'] ? 'yes' : 'no', $r['category'], $r['quantity'],
                    $r['locale'], $r['archived'] ? 'yes' : 'no', $r['order_code'],
                    $r['created_at'], $r['updated_at'],
                ]));
            }
            fclose($out);
        }, 'checkout-leads-'.now()->format('Ymd-His').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function archive(Request $request, CheckoutDraft $draft): JsonResponse
    {
        if ($denied = $this->deny($request, 'admin.checkout_drafts.archive')) {
            return $denied;
        }
        $data = $request->validate(['archived' => ['sometimes', 'boolean']]);
        $archived = $data['archived'] ?? true;
        $draft->forceFill(['archived' => $archived, 'archived_at' => $archived ? now() : null])->save();
        $this->audit->record('admin.checkout_drafts.archive', 'success', $request->user()->id,
            'checkout_draft', $draft->id, ['archived' => $archived]);

        return response()->json(['data' => ['id' => $draft->id, 'archived' => $archived]]);
    }

    // ------------------------------------------------------------------ export row sources

    /** @return list<array<string, mixed>> unconverted drafts as incomplete leads */
    private function draftExportRows(array $data): array
    {
        $query = DB::table('checkout_drafts as d')
            ->join('events as e', 'e.id', '=', 'd.event_id')
            ->join('organizers as org', 'org.id', '=', 'd.organizer_id')
            ->leftJoin('orders as o', 'o.id', '=', 'd.order_id')
            ->where('d.status', CheckoutDraft::STATUS_INCOMPLETE)
            ->select(['d.name', 'd.phone', 'd.email', 'd.items', 'd.quantity', 'd.locale', 'd.archived',
                'd.created_at', 'd.updated_at', 'e.title as event_title', 'e.public_code as event_code',
                'org.name as organizer_name', 'o.public_code as order_code'])
            ->selectRaw(self::purchasedBeforeSql('d', 'd.order_id').' as purchased_before', [Order::STATUS_PAID]);
        $this->applyDraftFilters($query, $data, export: true);

        return $query->get()->map(fn ($r) => [
            'phone' => $r->phone ?? '', 'name' => $r->name ?? '', 'email' => $r->email ?? '',
            'event' => $r->event_title, 'event_code' => $r->event_code, 'organizer' => $r->organizer_name,
            'status' => 'incomplete', 'purchased_before' => (bool) $r->purchased_before,
            'category' => self::categoryText(json_decode($r->items ?? '[]', true) ?: []),
            'quantity' => (int) $r->quantity, 'locale' => $r->locale ?? '',
            'archived' => (bool) $r->archived, 'order_code' => $r->order_code ?? '',
            'created_at' => (string) $r->created_at, 'updated_at' => (string) $r->updated_at,
        ])->all();
    }

    /** @return list<array<string, mixed>> paid orders as complete leads */
    private function orderExportRows(array $data): array
    {
        $phone = "COALESCE(o.buyer_phone, o.contact_phone, o.issued_for_phone, u.phone)";
        $email = "COALESCE(o.buyer_email, o.issued_for_email, u.email)";
        $query = DB::table('orders as o')
            ->join('events as e', 'e.id', '=', 'o.event_id')
            ->join('organizers as org', 'org.id', '=', 'e.organizer_id')
            ->leftJoin('users as u', 'u.id', '=', 'o.user_id')
            ->where('o.status', Order::STATUS_PAID)
            ->select(['o.public_code as order_code', 'o.created_at', 'o.updated_at',
                'e.title as event_title', 'e.public_code as event_code', 'org.name as organizer_name'])
            ->selectRaw("COALESCE(o.buyer_name, o.issued_for_name, u.name) as name")
            ->selectRaw("$phone as phone")
            ->selectRaw("$email as email")
            ->selectRaw("(SELECT COALESCE(SUM(oi.quantity), 0) FROM order_items oi WHERE oi.order_id = o.id) as quantity")
            ->selectRaw("(SELECT group_concat(tt.name) FROM order_items oi JOIN ticket_types tt ON tt.id = oi.ticket_type_id WHERE oi.order_id = o.id) as category")
            ->selectRaw(self::purchasedBeforeSql('o', 'o.id', $phone, $email, 'o.user_id').' as purchased_before', [Order::STATUS_PAID]);
        if (! empty($data['organizer_id'])) {
            $query->where('e.organizer_id', $data['organizer_id']);
        }
        if (! empty($data['organizer_q'])) {
            $query->where('org.name', 'like', '%'.$data['organizer_q'].'%');
        }
        if (! empty($data['event_id'])) {
            $query->where('o.event_id', $data['event_id']);
        }
        if (! empty($data['from'])) {
            $query->where('o.created_at', '>=', self::dateBound($data['from'], false));
        }
        if (! empty($data['to'])) {
            $query->where('o.created_at', '<=', self::dateBound($data['to'], true));
        }

        return $query->get()->map(fn ($r) => [
            'phone' => $r->phone ?? '', 'name' => $r->name ?? '', 'email' => $r->email ?? '',
            'event' => $r->event_title, 'event_code' => $r->event_code, 'organizer' => $r->organizer_name,
            'status' => 'complete', 'purchased_before' => (bool) $r->purchased_before,
            'category' => $r->category ?? '', 'quantity' => (int) $r->quantity, 'locale' => '',
            'archived' => false, 'order_code' => $r->order_code,
            'created_at' => (string) $r->created_at, 'updated_at' => (string) $r->updated_at,
        ])->all();
    }

    /**
     * EXISTS an earlier paid order by the same person (phone, email, or account). $alias is the
     * row's table alias (d for drafts, o for orders); phone/email expressions default to its
     * columns. One binding: the paid status.
     */
    private static function purchasedBeforeSql(string $alias, string $ownOrderId, ?string $phone = null, ?string $email = null, ?string $userId = null): string
    {
        $phone ??= "$alias.phone";
        $email ??= "$alias.email";
        $userMatch = $userId !== null ? " OR ($userId IS NOT NULL AND o2.user_id = $userId)" : '';

        return "(EXISTS (SELECT 1 FROM orders o2 LEFT JOIN users u2 ON u2.id = o2.user_id
            WHERE o2.status = ? AND o2.created_at < $alias.created_at
            AND ($ownOrderId IS NULL OR o2.id <> $ownOrderId)
            AND (
                ($phone IS NOT NULL AND $phone <> '' AND (o2.buyer_phone = $phone OR o2.contact_phone = $phone OR o2.issued_for_phone = $phone OR u2.phone = $phone))
                OR ($email IS NOT NULL AND $email <> '' AND (LOWER(o2.buyer_email) = LOWER($email) OR LOWER(o2.issued_for_email) = LOWER($email) OR LOWER(u2.email) = LOWER($email)))
                $userMatch
            )))";
    }

    // ------------------------------------------------------------------ shared filter plumbing

    private function filters(Request $request, bool $draftList): array
    {
        $data = $request->validate([
            'completeness' => ['nullable', Rule::in(['complete', 'incomplete', 'both'])],
            'status' => ['nullable', Rule::in(['incomplete', 'converted', 'all'])],
            'purchased_before' => ['nullable', Rule::in(['yes', 'no', 'any'])],
            'archived' => ['nullable', Rule::in(['yes', 'no', 'any'])],
            'organizer_id' => ['nullable', 'uuid', Rule::exists('organizers', 'id')],
            'organizer_q' => ['nullable', 'string', 'max:100'],
            'event_id' => ['nullable', 'uuid', Rule::exists('events', 'id')],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $data['completeness'] = $data['completeness'] ?? 'both';
        $data['purchased_before'] = $data['purchased_before'] ?? 'any';
        $data['archived'] = $data['archived'] ?? 'any';
        if ($draftList) {
            $data['status'] = $data['status'] ?? 'all';
        }

        return $data;
    }

    private function applyDraftFilters($query, array $data, bool $export = false): void
    {
        if (! $export && ($data['status'] ?? 'all') !== 'all') {
            $query->where('d.status', $data['status']);
        }
        if (($data['archived'] ?? 'any') !== 'any') {
            $query->where('d.archived', $data['archived'] === 'yes');
        }
        if (! empty($data['organizer_id'])) {
            $query->where('d.organizer_id', $data['organizer_id']);
        }
        if (! empty($data['organizer_q'])) {
            $query->where('org.name', 'like', '%'.$data['organizer_q'].'%');
        }
        if (! empty($data['event_id'])) {
            $query->where('d.event_id', $data['event_id']);
        }
        if (! empty($data['from'])) {
            $query->where('d.created_at', '>=', self::dateBound($data['from'], false));
        }
        if (! empty($data['to'])) {
            $query->where('d.created_at', '<=', self::dateBound($data['to'], true));
        }
    }

    private function organizerOptions(?string $search): array
    {
        $query = DB::table('checkout_drafts as d')->join('organizers as org', 'org.id', '=', 'd.organizer_id')
            ->distinct()->orderBy('org.name');
        if ($search !== null && trim($search) !== '') {
            $query->where('org.name', 'like', '%'.trim($search).'%');
        }

        return $query->get(['org.id', 'org.name'])
            ->map(fn ($o) => ['id' => $o->id, 'name' => $o->name])->all();
    }

    private function deny(Request $request, string $action): ?JsonResponse
    {
        $user = $request->user();
        $admin = $this->access->isSuperAdmin($user) || $this->access->hasRole($user, Role::ADMIN);
        if ($admin && $this->access->can($user, 'orders.view', null)) {
            return null;
        }
        $this->audit->record('admin.access_denied', 'denied', $user->id, 'admin', null, [
            'reason' => 'admin_grant_required', 'action' => $action, 'grant' => 'orders.view',
        ]);

        return response()->json(['message' => 'Forbidden.'], 403);
    }

    /** @param list<array{name?: string, quantity?: int}> $items */
    private static function categoryText(array $items): string
    {
        return collect($items)
            ->map(fn ($i) => trim(($i['name'] ?? '').' x'.(int) ($i['quantity'] ?? 0)))
            ->filter(fn ($s) => $s !== 'x0')->implode(', ');
    }

    /** Spreadsheet formula-injection guard: a leading = + - @ (or tab/CR) is quoted, value kept whole. */
    private static function csvCell(mixed $value): string
    {
        $cell = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $cell) ? "'".$cell : $cell;
    }

    private static function iso(?string $value): ?string
    {
        return $value === null ? null : Carbon::parse($value, 'UTC')->toIso8601String();
    }

    private static function dateBound(string $value, bool $end): string
    {
        $dateOnly = (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $value);
        $at = $dateOnly ? Carbon::parse($value, 'UTC') : \App\Support\Utc::parse($value);
        if ($dateOnly) {
            $at = $end ? $at->endOfDay() : $at->startOfDay();
        }

        return $at->format('Y-m-d H:i:s');
    }
}
