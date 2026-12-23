<?php

namespace App\Modules\Orders\Models;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Organizer;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Brief N item 5: one incomplete/half-filled checkout lead (see the migration). Archived,
 * never deleted — delete() is refused outright so no code path (or future pruning job) can
 * quietly drop a lead; follow-up state is the `archived` flag only.
 */
class CheckoutDraft extends Model
{
    use HasUuids;

    public const STATUS_INCOMPLETE = 'incomplete';
    public const STATUS_CONVERTED = 'converted';

    protected $fillable = ['session_token_hash', 'event_id', 'organizer_id', 'name', 'phone', 'email',
        'items', 'quantity', 'locale', 'status', 'order_id', 'converted_at', 'archived', 'archived_at', 'last_seen_at'];

    protected function casts(): array
    {
        return ['items' => 'array', 'quantity' => 'integer', 'archived' => 'boolean',
            'converted_at' => 'datetime', 'archived_at' => 'datetime', 'last_seen_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::deleting(function () {
            throw new \LogicException('Checkout drafts are archived, never deleted (Brief N item 5).');
        });
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function organizer(): BelongsTo
    {
        return $this->belongsTo(Organizer::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
