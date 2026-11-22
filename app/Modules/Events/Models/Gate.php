<?php

namespace App\Modules\Events\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Gate extends Model
{
    use HasUuids;

    protected $fillable = ['event_id', 'name', 'status'];

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
