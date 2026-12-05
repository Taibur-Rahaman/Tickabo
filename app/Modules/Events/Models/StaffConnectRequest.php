<?php

namespace App\Modules\Events\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * OD-047: one "connect me as staff" request from the scanner app.
 *
 *   pending   -> approved (an organizer or admin picked the event + gate)  -> connected (the phone set itself up)
 *   pending   -> declined | cancelled (by the person) | expired (nobody answered in time)
 *   approved  -> declined (the approver took it back) | cancelled | expired (the event ended or closed first)
 *   connected -> revoked (the assignment it produced was revoked; the person must ask again)
 *
 * A person has at most one open (pending or approved) request. Everything is written by StaffConnectService.
 */
class StaffConnectRequest extends Model
{
    use HasUuids;

    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_CONNECTED = 'connected';
    public const STATUS_DECLINED = 'declined';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_REVOKED = 'revoked';

    public const OPEN = [self::STATUS_PENDING, self::STATUS_APPROVED];

    protected $attributes = ['status' => self::STATUS_PENDING];

    protected $fillable = [];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime', 'connected_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** What people are shown: an open request whose time ran out reads as expired even before its row is closed. */
    public function state(): string
    {
        return $this->isOpen() && ! $this->expires_at->isFuture() ? self::STATUS_EXPIRED : $this->status;
    }
}
