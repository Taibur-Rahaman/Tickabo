<?php

namespace App\Modules\Orders\Http\Controllers\Admin;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Organizer;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Inventory\Exceptions\InsufficientInventory;
use App\Modules\Inventory\Exceptions\SaleConditionsChanged;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\AdminComplimentaryTicketService;
use App\Modules\Tickets\Services\TicketFileLinks;
use App\Support\PublicCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Brief F point 24 (Group E): admin-only exceptional (complimentary) tickets.
 *
 *  POST /api/admin/complimentary-tickets
 *      Admin (Super Admin, or Admin with an orders.view grant) generates
 *      zero-price, fully valid tickets for any organizer / event / category.
 *      Name / phone / email are ALL optional. Quantity 1..100 per call.
 *      No payment row, no gateway call. Organizers get 403 — there is no
 *      organizer route for this, by design (OD-019's organizer flow is
 *      untouched and separate).
 *  GET /api/admin/complimentary-tickets/options
 *      The form's cascading lists: organizers, then that organizer's events,
 *      then that event's categories (with price + availability, so the admin
 *      sees what they are generating).
 *  GET /api/admin/orders/{code}/tickets
 *      Brief J: any order's tickets with signed links to each ticket's own PDF
 *      (download, and view in the browser) and one ZIP of them all. The
 *      Custom Ticket results and the Orders page use it, so every generated
 *      ticket can be viewed and downloaded from the admin console at once.
 *      store() returns the same block as `files`, so the batch's PDFs are on
 *      the page the moment it is generated.
 */
final class AdminComplimentaryTicketController
{
    public function __construct(
        private readonly AccessControl $access,
        private readonly AuditLogger $audit,
        private readonly AdminComplimentaryTicketService $service,
        private readonly TicketFileLinks $links,
    ) {}

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'admin.complimentary_tickets.generate')) {
            return $denied;
        }
        $data = $request->validate([
            'organizer_id' => ['required', 'uuid', Rule::exists('organizers', 'id')],
            'event_id' => ['required', 'uuid', Rule::exists('events', 'id')],
            'ticket_type_id' => ['required', 'uuid', Rule::exists('ticket_types', 'id')],
            'quantity' => ['required', 'integer', 'min:1', 'max:'.AdminComplimentaryTicketService::MAX_QUANTITY],
            'name' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:255'],
        ]);

        $event = Event::query()->findOrFail($data['event_id']);
        if ($event->organizer_id !== $data['organizer_id']) {
            return response()->json(['message' => 'Event does not belong to this organizer.'], 422);
        }
        $type = TicketType::query()->findOrFail($data['ticket_type_id']);

        try {
            $result = $this->service->generate(
                $request->user(), $event, $type, (int) $data['quantity'],
                $data['name'] ?? null, $data['phone'] ?? null, $data['email'] ?? null,
            );
        } catch (InsufficientInventory $e) {
            return response()->json(['message' => 'Not enough tickets available.', 'ticket_type_id' => $e->ticketTypeId, 'available' => $e->available], 409);
        } catch (SaleConditionsChanged $e) {
            return response()->json(['message' => $e->getMessage(), 'ticket_type_id' => $e->ticketTypeId], 409);
        }
        $order = $result['order'];

        return response()->json([
            'data' => [
                'order_code' => $order->public_code,
                'status' => $order->status,
                'total_minor' => 0,
                'currency' => $order->currency,
                'admin_complimentary' => true,
                'event' => ['id' => $event->id, 'code' => $event->public_code, 'title' => $event->title],
                'ticket_type' => ['id' => $type->id, 'name' => $type->name],
                'quantity' => count($result['tickets']),
                'tickets' => array_map(fn ($t) => ['code' => $t->public_code, 'status' => $t->status], $result['tickets']),
                'issued_for' => ['name' => $order->issued_for_name, 'phone' => $order->issued_for_phone, 'email' => $order->issued_for_email],
                // Brief J: the full ticket PDFs, one per ticket (download + view), and one ZIP for the batch.
                'files' => $this->links->present($order->fresh()),
            ],
        ], 201);
    }

    /** Brief J: GET /api/admin/orders/{code}/tickets. */
    public function orderTickets(Request $request, string $code): JsonResponse
    {
        if ($denied = $this->deny($request, 'admin.orders.tickets')) {
            return $denied;
        }
        $code = strtoupper(trim($code));
        abort_unless(PublicCode::isValid('OR', 10, $code), 404);
        $order = Order::query()->where('public_code', $code)->firstOrFail();
        // Handing out ticket files (they carry the QR) is recorded; ticket codes only, never a credential.
        $this->audit->record('admin.order_tickets.viewed', 'success', $request->user()->id, 'order', $order->id, [
            'order_code' => $order->public_code,
        ]);

        return response()->json(['data' => $this->links->present($order)], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function options(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request, 'admin.complimentary_tickets.options')) {
            return $denied;
        }
        $data = $request->validate([
            'organizer_id' => ['nullable', 'uuid', Rule::exists('organizers', 'id')],
            'event_id' => ['nullable', 'uuid', Rule::exists('events', 'id')],
        ]);

        $out = [
            'organizers' => Organizer::query()->orderBy('name')->get(['id', 'name'])
                ->map(fn ($o) => ['id' => $o->id, 'name' => $o->name])->all(),
        ];
        if (! empty($data['organizer_id'])) {
            $out['events'] = Event::query()->where('organizer_id', $data['organizer_id'])
                ->orderBy('starts_at')->orderBy('title')->get(['id', 'public_code', 'title', 'status'])
                ->map(fn ($e) => ['id' => $e->id, 'code' => $e->public_code, 'title' => $e->title, 'status' => $e->status])->all();
        }
        if (! empty($data['event_id'])) {
            // Brief G item 14 (§I3): only offer categories that can actually be generated —
            // on sale (sale window open) AND with stock left. available() alone counts stock
            // and ignores the window, so an off-sale category used to show "1 left" and
            // generation then refused it with 409 (InventoryService::reserve).
            $out['ticket_types'] = TicketType::query()->where('event_id', $data['event_id'])
                ->orderBy('name')->get()
                ->filter(fn (TicketType $t) => $t->isOnSale() && $t->available() > 0)
                ->values()
                ->map(fn (TicketType $t) => [
                    'id' => $t->id, 'name' => $t->name, 'price_minor' => $t->price_minor,
                    'is_complimentary' => $t->is_complimentary, 'status' => $t->status,
                    'available' => $t->available(),
                ])->all();
        }

        return response()->json(['data' => $out]);
    }

    private function deny(Request $request, string $action): ?JsonResponse
    {
        $user = $request->user();
        // Same admin gate as AdminSalesController: Super Admin, or an Admin
        // holding the named grant at platform scope. Organizers never pass —
        // orders.view is an organizer default, but the Admin role is also
        // required, and the portal:admin middleware already refused them.
        $admin = $this->access->isSuperAdmin($user) || $this->access->hasRole($user, Role::ADMIN);
        if ($admin && $this->access->can($user, 'orders.view', null)) {
            return null;
        }
        $this->audit->record('admin.access_denied', 'denied', $user->id, 'admin', null, [
            'reason' => 'admin_grant_required', 'action' => $action, 'grant' => 'orders.view',
        ]);

        return response()->json(['message' => 'Forbidden.'], 403);
    }
}
