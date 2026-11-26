<?php

namespace App\Modules\Orders\Models;

use App\Modules\Events\Models\Event;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Task 26: a customer's refund REQUEST. Status stays Pending until the organizer/admin acts on it
 * through the existing RefundService — this record never refunds anything itself.
 */
class RefundRequest extends Model
{
    use HasUuids;

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = ['order_id', 'event_id', 'requester_name', 'mobile', 'ticket_price_minor', 'bkash_trxid', 'reason', 'status'];

    protected function casts(): array
    {
        return ['ticket_price_minor' => 'integer'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }
}
