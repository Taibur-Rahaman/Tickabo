<?php

namespace App\Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** OD-049: one row binds a ticket type (category) to a gate it may enter through. */
class TicketTypeGate extends Model
{
    use HasUuids;

    protected $fillable = ['event_id', 'ticket_type_id', 'gate_id'];
}
