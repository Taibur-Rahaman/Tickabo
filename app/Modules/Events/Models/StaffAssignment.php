<?php

namespace App\Modules\Events\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One row = one staff user allowed to scan at one gate of one event on one device. */
class StaffAssignment extends Model
{
    use HasUuids;

    public const STATUS_ACTIVE = 'active';
    public const STATUS_REVOKED = 'revoked';

    protected $attributes = ['status' => self::STATUS_ACTIVE];

    protected $fillable = ['user_id', 'event_id', 'gate_id', 'device_id', 'gate_code_id', 'status', 'starts_at', 'ends_at', 'assigned_by', 'auto_freeze_days'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'revoked_at' => 'datetime'];
    }
}
