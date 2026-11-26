<?php

namespace App\Modules\Validation\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Every scan attempt (online or offline, accepted or rejected) is one row and is never deleted.
 * Exactly one row per ticket may carry authoritative_ticket_id (unique index) = the entry that counted.
 */
class ValidationEvent extends Model
{
    use HasUuids;

    public const RESULT_VALID = 'valid';
    public const RESULT_ALREADY_USED = 'already_used';
    public const RESULT_INVALID = 'invalid';
    public const RESULT_WRONG_EVENT = 'wrong_event';
    public const RESULT_NOT_ACTIVE = 'ticket_not_active';
    public const RESULT_REVIEW = 'review_required';
    // Task 16 (OD-032): scanned after the event's ends_at + validation grace. The ticket is left untouched.
    public const RESULT_EVENT_ENDED = 'event_ended';

    protected $guarded = ['id'];

    protected $attributes = ['needs_review' => false, 'reconciliation_status' => 'none'];

    protected function casts(): array
    {
        return [
            'needs_review' => 'boolean',
            'signature_verified' => 'boolean',
            'device_sequence' => 'integer',
            'device_occurred_at' => 'datetime',
            'server_received_at' => 'datetime',
            'evidence' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Validation events are never deleted.'));
    }
}
