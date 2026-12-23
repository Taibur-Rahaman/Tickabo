<?php

namespace App\Modules\Orders\Models;

use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Brief N item 10: one manual (partial or full) disbursement record. No gateway is called. */
class PayoutDisbursement extends Model
{
    use HasUuids;

    protected $fillable = ['payout_request_id', 'amount_minor', 'note', 'disbursed_at', 'disbursed_by'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'disbursed_at' => 'datetime'];
    }

    public function payoutRequest(): BelongsTo
    {
        return $this->belongsTo(PayoutRequest::class);
    }

    public function disbursedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disbursed_by');
    }
}
