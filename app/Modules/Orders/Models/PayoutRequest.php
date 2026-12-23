<?php

namespace App\Modules\Orders\Models;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Organizer;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_SENT = 'sent';

    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_PROCESSING, self::STATUS_PARTIAL, self::STATUS_SENT, self::STATUS_REJECTED];

    /** Statuses whose undisbursed remainder still reserves balance. */
    public const RESERVED_STATUSES = [self::STATUS_PENDING, self::STATUS_PROCESSING, self::STATUS_PARTIAL];

    protected $fillable = [
        'organizer_id', 'event_id', 'amount_minor', 'currency', 'method', 'details',
        'status', 'requested_at', 'processed_at', 'sent_at', 'processed_by', 'admin_note', 'rejected_at',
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
            'rejected_at' => 'datetime',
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

    public function disbursements(): HasMany
    {
        return $this->hasMany(PayoutDisbursement::class)->orderBy('disbursed_at')->orderBy('id');
    }
}
