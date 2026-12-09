<?php

namespace App\Modules\Orders\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    use HasUuids;

    public const STATUS_PENDING = 'pending';
    public const STATUS_SUCCEEDED = 'succeeded';
    public const STATUS_FAILED = 'failed';
    public const STATUS_REFUNDED = 'refunded'; // Task 4: simulated refund, no gateway call in v1

    protected $fillable = ['order_id', 'provider', 'provider_payment_ref', 'amount_minor', 'confirmed_amount_minor', 'currency', 'status'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'confirmed_amount_minor' => 'integer', 'verified_at' => 'datetime'];
    }
}
