<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Inventory\Models\TicketType;
use App\Support\Utc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate as Authz;
use Illuminate\Support\Str;

final class TicketTypeController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function store(Request $request, string $event): JsonResponse
    {
        abort_unless(Str::isUuid($event), 404);
        $model = Event::query()->findOrFail($event);
        Authz::authorize('manageTicketTypes', $model);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            // Integer paisa only. 'integer' + 'decimal:0' style strictness: floats like 10.5 are rejected.
            // 0 = complimentary type (OD-019); negative prices are rejected here and impossible in the schema.
            'price_minor' => ['required', 'integer', 'min:0', 'max:100000000'],
            'total_quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'max_per_order' => ['nullable', 'integer', 'min:1', 'max:'.config('tickabo.orders.max_items_per_order')],
            'sale_starts_at' => ['nullable', 'date'],
            'sale_ends_at' => ['nullable', 'date', 'after:sale_starts_at'],
        ]);
        if (! is_int($request->input('price_minor')) || ! is_int($request->input('total_quantity'))) {
            abort(422, 'price_minor and total_quantity must be JSON integers.');
        }

        $type = TicketType::create([
            'event_id' => $model->id,
            'name' => $data['name'],
            'price_minor' => $data['price_minor'],
            'is_complimentary' => TicketType::isComplimentaryPrice($data['price_minor']),
            'currency' => config('tickabo.currency'),
            'total_quantity' => $data['total_quantity'],
            'max_per_order' => $data['max_per_order'] ?? config('tickabo.orders.max_items_per_order'),
            'sale_starts_at' => Utc::parse($data['sale_starts_at'] ?? null),
            'sale_ends_at' => Utc::parse($data['sale_ends_at'] ?? null),
            'status' => 'on_sale',
        ]);
        $this->audit->record('ticket_type.created', 'success', $request->user()->id, 'ticket_type', $type->id, [
            'event_id' => $model->id, 'price_minor' => $type->price_minor, 'is_complimentary' => $type->is_complimentary,
            'total_quantity' => $type->total_quantity,
        ]);

        return response()->json(['data' => [
            'id' => $type->id, 'name' => $type->name, 'price_minor' => $type->price_minor,
            'is_complimentary' => $type->is_complimentary, 'currency' => $type->currency, 'total_quantity' => $type->total_quantity, 'available' => $type->total_quantity,
        ]], 201);
    }
}
