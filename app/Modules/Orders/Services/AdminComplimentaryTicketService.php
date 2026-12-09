<?php

namespace App\Modules\Orders\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Inventory\Services\InventoryService;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Tickets\Services\TicketEmailDelivery;
use App\Modules\Tickets\Services\TicketIssuer;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Brief F point 24 (Group E): admin-only exceptional (complimentary) tickets.
 *
 * An admin generates fully valid tickets for ANY organizer, ANY category of
 * ANY event — including paid categories — at price ZERO, with NO payment:
 * no gateway is resolved or called and no Payment row is written. Everything
 * else runs exactly like the main ticket-issue flow: the same
 * InventoryService::reserve + commit and TicketIssuer path a verified
 * payment uses (OD-019 zero-total flow), the same ticket design (the theme
 * snapshot is frozen per ticket at issue time), and the same scanner rules
 * at the gate — OD-049 gate-category binding still applies, a ticket admits
 * once, no double entry.
 *
 * This is ADDITIONAL to the organizer complimentary flow (OD-019): the
 * organizer flow is left exactly as-is. Only an admin may call this — the
 * controller enforces it; organizers get 403 and never see the option.
 *
 * Differences from a normal order, all deliberate:
 *  - the order is owned by the generating admin (chk_orders_buyer forbids a
 *    guest order with blank buyer columns, and name / phone / email are ALL
 *    optional here), with the guest's details in issued_for_* when given;
 *  - the per-order quantity cap (max_per_order) and the per-buyer
 *    complimentary cap do NOT apply: an exceptional generation is the
 *    admin's explicit decision. Inventory availability DOES apply — a
 *    sold-out category cannot be over-generated;
 *  - the event must be published and the category on sale, as in the main
 *    flow (InventoryService::reserve re-checks both on the locked rows);
 *  - when an email is supplied, the tickets are emailed to it after commit.
 */
final class AdminComplimentaryTicketService
{
    /** Most tickets in one generation. The admin can generate again for more. */
    public const MAX_QUANTITY = 100;

    public function __construct(
        private readonly InventoryService $inventory,
        private readonly TicketIssuer $issuer,
        private readonly AuditLogger $audit,
        private readonly ?TicketEmailDelivery $delivery = null,
    ) {}

    /**
     * @return array{order: Order, tickets: list<\App\Modules\Tickets\Models\Ticket>}
     *
     * @throws ValidationException when the category does not belong to the event,
     *                             the event is not published, or the quantity is out of range.
     */
    public function generate(User $admin, Event $event, TicketType $type, int $quantity, ?string $name, ?string $phone, ?string $email): array
    {
        if ($type->event_id !== $event->id) {
            throw ValidationException::withMessages(['ticket_type_id' => 'Ticket category does not belong to this event.']);
        }
        if (! $event->isPublished()) {
            throw ValidationException::withMessages(['event_id' => 'Event is not published.']);
        }
        if ($quantity < 1 || $quantity > self::MAX_QUANTITY) {
            throw ValidationException::withMessages(['quantity' => 'Quantity must be between 1 and '.self::MAX_QUANTITY.'.']);
        }

        $name = $name !== null && trim($name) !== '' ? trim($name) : null;
        $phone = $phone !== null && trim($phone) !== '' ? trim($phone) : null;
        $email = $email !== null && trim($email) !== '' ? mb_strtolower(trim($email)) : null;

        $order = DB::transaction(function () use ($admin, $event, $type, $quantity, $name, $phone, $email) {
            $order = Order::create([
                'user_id' => $admin->id,
                'event_id' => $event->id,
                'status' => Order::STATUS_PENDING_PAYMENT,
                'currency' => config('tickabo.currency'),
                'total_minor' => 0,
                'admin_complimentary' => true,
                'issued_for_name' => $name,
                'issued_for_phone' => $phone,
                'issued_for_email' => $email,
            ]);
            // Same reservation path as a paid order: locked rows, published +
            // on-sale re-checked, availability enforced. The expected price is
            // the category's real price — only the ORDER is zero, the stock
            // movement is the normal one.
            $this->inventory->reserve($order->id, [$type->id => $quantity], now()->addMinutes(config('tickabo.orders.reservation_ttl_minutes')), [$type->id => $type->price_minor]);
            OrderItem::create([
                'order_id' => $order->id,
                'ticket_type_id' => $type->id,
                'quantity' => $quantity,
                'unit_price_minor' => 0,
                'line_total_minor' => 0,
            ]);
            $this->inventory->commit($order->id);
            $issued = $this->issuer->issueForOrder($order);
            $order->forceFill(['status' => Order::STATUS_PAID, 'paid_at' => now()])->save();

            return [$order, $issued];
        }, attempts: 3);

        [$order, $issued] = $order;
        $tickets = array_map(fn ($i) => $i['ticket'], $issued);

        $this->audit->record('admin.complimentary_tickets.generated', 'success', $admin->id, 'order', $order->id, [
            'organizer_id' => $event->organizer_id,
            'event_id' => $event->id,
            'ticket_type_id' => $type->id,
            'quantity' => $quantity,
            'ticket_codes' => array_map(fn ($t) => $t->public_code, $tickets),
            'has_name' => $name !== null,
            'has_phone' => $phone !== null,
            'has_email' => $email !== null,
        ]);

        if ($email !== null) {
            // Emailed after commit; delivery never throws (TicketEmailDelivery
            // catches and records failures on the tickets themselves).
            ($this->delivery ?? app(TicketEmailDelivery::class))->afterIssuance($order->id);
        }

        return ['order' => $order, 'tickets' => $tickets];
    }
}
