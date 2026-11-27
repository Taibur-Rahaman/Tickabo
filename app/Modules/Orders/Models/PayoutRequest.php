<?php

namespace App\Modules\Orders\Models;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Organizer;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Task 13 (Phase 4, minimal): an organizer's payout REQUEST (OD-029). A record with a status, nothing more:
 * the platform admin sends the money by hand, outside this system, then moves the status. This model never
 * computes a balance and never moves money.
 */
class PayoutRequest extends Model
{
    use HasUuids;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_SENT = 'sent';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_PROCESSING, self::STATUS_SENT];

    protected $fillable = [
        'organizer_id', 'event_id', 'amount_minor', 'currency', 'method', 'details',
        'status', 'requested_at', 'processed_at', 'sent_at', 'processed_by',
    ];

    /** `details` holds an account / wallet number: never part of a serialized model. */
    protected $hidden = ['details'];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'requested_at' => 'datetime',
            'processed_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    public function organizer(): BelongsTo
    {
        return $this->belongsTo(Organizer::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }
}
