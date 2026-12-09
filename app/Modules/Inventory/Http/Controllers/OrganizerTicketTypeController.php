<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Services\OrganizerEventAccess;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Inventory\Services\InventoryService;
use App\Support\Utc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Organizer ticket-type list/edit/deactivate and the inventory view. Never public. */
final class OrganizerTicketTypeController
{
    public function __construct(
        private readonly OrganizerEventAccess $access,
        private readonly InventoryService $inventory,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request, string $event): JsonResponse
    {
        $model = $this->access->event($request->user(), $event, 'events.view', 'ticket_type.list');

        return response()->json(['data' => $this->types($model)->map(fn (TicketType $t) => $this->present($t))]);
    }

    public function inventory(Request $request, string $event): JsonResponse
    {
        $model = $this->access->event($request->user(), $event, 'events.view', 'inventory.view');
        $rows = $this->types($model)->map(fn (TicketType $t) => $this->present($t));

        return response()->json([
            'event_id' => $model->id,
            'data' => $rows,
            'totals' => [
                'total' => $rows->sum('total_quantity'),
                'reserved' => $rows->sum('reserved_quantity'),
                'sold' => $rows->sum('sold_quantity'),
                'available' => $rows->sum('available'),
            ],
        ]);
    }

    public function update(Request $request, string $event, string $ticketType): JsonResponse
    {
        $model = $this->access->event($request->user(), $event, 'ticket_types.manage', 'ticket_type.update');
        $type = $this->type($model, $ticketType);
        $max = config('tickabo.orders.max_items_per_order');
        $data = $request->validate([
            // Brief F point 22(c): a category name CAN be corrected ("Viiip" → "VIP") — the name
            // is typed once at creation and until now could never be fixed. Renaming is refused
            // once anything is sold or held: issued tickets read the name live from this row,
            // so a rename after sales would rewrite tickets already issued.
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'price_minor' => ['sometimes', 'required', 'integer', 'min:0', 'max:100000000'], // 0 = complimentary (OD-019)
            'total_quantity' => ['sometimes', 'required', 'integer', 'min:0', 'max:1000000'],
            'max_per_order' => ['sometimes', 'required', 'integer', 'min:1', "max:{$max}"],
            'sale_starts_at' => ['sometimes', 'nullable', 'date'],
            'sale_ends_at' => ['sometimes', 'nullable', 'date'],
        ]);
        foreach (['price_minor', 'total_quantity', 'max_per_order'] as $k) {
            if (array_key_exists($k, $data) && ! is_int($request->input($k))) {
                throw ValidationException::withMessages([$k => "{$k} must be a JSON integer (paisa / units), never a decimal or string."]);
            }
        }
        if ($model->status === Event::STATUS_CANCELLED) {
            throw ValidationException::withMessages(['event' => 'A cancelled event cannot be changed.']);
        }

        $changes = DB::transaction(function () use ($type, $data) {
            $locked = TicketType::query()->lockForUpdate()->findOrFail($type->id);
            $changes = [];

            // Price and sale window: only before anything is sold or reserved.
            $terms = [];
            if (array_key_exists('price_minor', $data) && $data['price_minor'] !== $locked->price_minor) {
                $terms['price_minor'] = $data['price_minor'];
                $free = TicketType::isComplimentaryPrice($data['price_minor']);
                if ($free !== $locked->is_complimentary) {
                    // OD-019: switching between complimentary and paid is stricter than a price change. It is refused
                    // once ANY order has been placed for the type, even if every unit was later refunded or released,
                    // so one type never has both free and paid orders behind it.
                    if (DB::table('order_items')->where('ticket_type_id', $locked->id)->exists()) {
                        throw ValidationException::withMessages(['price_minor' => 'A ticket type cannot switch between complimentary (price 0) and paid once orders exist for it.']);
                    }
                    $terms['is_complimentary'] = $free;
                }
            }
            foreach (['sale_starts_at', 'sale_ends_at'] as $k) {
                if (array_key_exists($k, $data)) {
                    $new = Utc::parse($data[$k]);
                    $old = $locked->{$k};
                    if (($new === null) !== ($old === null) || ($new && ! $new->equalTo($old))) {
                        $terms[$k] = $new;
                    }
                }
            }
            if ($terms && ($locked->sold_quantity + $locked->reserved_quantity) > 0) {
                throw ValidationException::withMessages(['ticket_type' => 'Price and sale window cannot change after tickets are sold or reserved.']);
            }
            $start = array_key_exists('sale_starts_at', $terms) ? $terms['sale_starts_at'] : $locked->sale_starts_at;
            $end = array_key_exists('sale_ends_at', $terms) ? $terms['sale_ends_at'] : $locked->sale_ends_at;
            if ($start && $end && $start->gte($end)) {
                throw ValidationException::withMessages(['sale_ends_at' => 'The sale window must end after it starts.']);
            }
            if (array_key_exists('max_per_order', $data) && $data['max_per_order'] !== $locked->max_per_order) {
                $terms['max_per_order'] = $data['max_per_order'];
            }
            if (array_key_exists('name', $data) && $data['name'] !== $locked->name) {
                if (($locked->sold_quantity + $locked->reserved_quantity) > 0) {
                    throw ValidationException::withMessages(['name' => 'A ticket type cannot be renamed after tickets are sold or reserved.']);
                }
                $terms['name'] = $data['name'];
            }
            if ($terms) {
                $changes = array_map(fn ($v) => $v instanceof \DateTimeInterface ? $v->format(DATE_ATOM) : $v, $terms)
                    + ['previous_price_minor' => $locked->price_minor];
                $locked->forceFill($terms)->save();
            }

            // Quantity: increase any time; decrease only down to sold + reserved (atomic in InventoryService).
            if (array_key_exists('total_quantity', $data) && $data['total_quantity'] !== $locked->total_quantity) {
                if (! $this->inventory->setTotal($locked, $data['total_quantity'])) {
                    $locked->refresh();
                    throw ValidationException::withMessages(['total_quantity' => 'Total cannot go below sold + reserved ('.($locked->sold_quantity + $locked->reserved_quantity).').']);
                }
                $changes['total_quantity'] = $data['total_quantity'];
                $changes['previous_total_quantity'] = $locked->total_quantity;
            }

            return $changes;
        });

        if ($changes) {
            $this->audit->record('ticket_type.updated', 'success', $request->user()->id, 'ticket_type', $type->id, ['event_id' => $model->id] + $changes);
        }

        return response()->json(['data' => $this->present($type->fresh())]);
    }

    public function deactivate(Request $request, string $event, string $ticketType): JsonResponse
    {
        $model = $this->access->event($request->user(), $event, 'ticket_types.manage', 'ticket_type.deactivate');
        $type = $this->type($model, $ticketType);
        if ($type->status === TicketType::STATUS_INACTIVE) {
            return response()->json(['data' => $this->present($type)]);
        }

        $ok = DB::transaction(fn () => $this->inventory->deactivate($type));
        if (! $ok) {
            return response()->json(['message' => 'Tickets of this type are sold or reserved; it cannot be deactivated.'], 422);
        }
        $this->audit->record('ticket_type.deactivated', 'success', $request->user()->id, 'ticket_type', $type->id, ['event_id' => $model->id]);

        return response()->json(['data' => $this->present($type->fresh())]);
    }

    private function types(Event $event)
    {
        return TicketType::query()->where('event_id', $event->id)->orderBy('created_at')->orderBy('id')->get();
    }

    private function type(Event $event, string $id): TicketType
    {
        abort_unless(Str::isUuid($id), 404);

        return TicketType::query()->where('event_id', $event->id)->findOrFail($id); // type of another event => 404
    }

    private function present(TicketType $t): array
    {
        return [
            'id' => $t->id,
            'name' => $t->name,
            'status' => $t->status,
            'price_minor' => $t->price_minor,
            'is_complimentary' => $t->is_complimentary,
            'currency' => $t->currency,
            'total_quantity' => $t->total_quantity,
            'reserved_quantity' => $t->reserved_quantity,
            'sold_quantity' => $t->sold_quantity,
            'available' => $t->available(),
            'max_per_order' => $t->max_per_order,
            'sale_starts_at' => $t->sale_starts_at?->toIso8601ZuluString(),
            'sale_ends_at' => $t->sale_ends_at?->toIso8601ZuluString(),
        ];
    }
}
