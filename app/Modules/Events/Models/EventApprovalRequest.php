<?php

namespace App\Modules\Events\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Phase 3.1 (OD-037): an organizer's request to open one event. Status pending until the
 * admin approves or rejects it. fee_amount_bdt is snapshotted from the platform setting at
 * request time; fee_paid_at is set by the admin when the manual fee payment is recorded.
 * Publishing an organizer-created event requires an approved request (see
 * EventLifecycleService::publish); admin-created events are exempt.
 */
class EventApprovalRequest extends Model
{
    use HasUuids;

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'event_id', 'organizer_id', 'status', 'fee_amount_bdt',
        'fee_paid_at', 'fee_payment_note', 'reviewed_by', 'review_reason',
    ];

    protected $casts = [
        'fee_amount_bdt' => 'integer',
        'fee_paid_at' => 'datetime',
    ];

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function event(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function organizer(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Modules\Identity\Models\Organizer::class, 'organizer_id');
    }
}
