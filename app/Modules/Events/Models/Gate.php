<?php

namespace App\Modules\Events\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Gate extends Model
{
    use HasUuids;

    public const STATUS_ACTIVE = 'active';
    public const STATUS_INACTIVE = 'inactive';

    protected $attributes = ['status' => self::STATUS_ACTIVE];

    protected $fillable = ['event_id', 'name', 'status'];

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }
}
